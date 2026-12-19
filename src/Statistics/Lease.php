<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * The rollup runner's lease: one row in stat_state, taken with a conditional UPDATE and checked by a fence at the start
 * of every write transaction.
 *
 * The fence increments fence_n, so the row always changes and MySQL reports one affected row even for several fences
 * within the same second. Zero affected rows means the lease expired and another runner may hold it: the transaction
 * is abandoned (LeaseLost). Cache locks are not used.
 */
final class Lease
{
    public const NAME = 'lease:rollup';
    public const NEXT_AT = 'rollup:next_at';
    public const TTL = 120;
    public const RENEW_BEFORE = 60;
    /**
     * A next_at or lease_until further ahead than this was written by a runner whose clock is ahead of ours (a normal
     * run never sets either more than Rollup::NEXT_IDLE or TTL seconds ahead). It is treated as due or expired, so a
     * node with a fast clock that stopped cannot hold up the rollup on the other nodes until real time catches up.
     */
    public const AHEAD_LIMIT = 600;

    private function __construct(
        private Connection $c,
        public readonly string $owner,
        public readonly int $gen,
        public int $until
    ) {
    }

    /** Owner id: node key, process id and a random part (at most 64 characters). */
    public static function ownerId(): string
    {
        return substr(NodeIdentity::key() . ':' . getmypid() . ':' . bin2hex(random_bytes(6)), 0, 64);
    }

    /**
     * Non-blocking check: true when no runner is due before now (reads rollup:next_at without locking).
     */
    public static function due(Connection $c, ?int $now = null): bool
    {
        return self::dueAt(Dims::int(Sql::state($c, self::NEXT_AT)), $now ?? time());
    }

    /** True when a run scheduled for $next (rollup:next_at) is due at $now; a time far ahead counts as due. */
    public static function dueAt(int $next, int $now): bool
    {
        return $next <= $now || $next > $now + self::AHEAD_LIMIT;
    }

    /** Takes the lease when it is free or expired; null when another runner holds it. */
    public static function acquire(Connection $c, ?int $now = null, ?string $owner = null): ?self
    {
        $now ??= time();
        $owner ??= self::ownerId();
        $until = $now + self::TTL;
        $n = $c->table('stat_state')
            ->where('name', self::NAME)
            ->where(function ($q) use ($now) {
                $q->where('lease_until', '<', $now)->orWhere('lease_until', '>', $now + self::AHEAD_LIMIT);
            })
            ->update([
                'lease_owner' => $owner,
                'lease_gen'   => $c->raw($c->getQueryGrammar()->wrap('lease_gen') . ' + 1'),
                'lease_until' => $until,
                'fence_n'     => $c->raw($c->getQueryGrammar()->wrap('fence_n') . ' + 1'),
                'updated_at'  => $now,
            ]);
        if ($n !== 1) {
            if ($n === 0 && !$c->table('stat_state')->where('name', self::NAME)->exists()) {
                // state row missing (tables created by an older build): create it free and let the next trigger take it
                try {
                    $c->table('stat_state')->insert(['name' => self::NAME, 'updated_at' => $now]);
                } catch (\Throwable $e) {
                }
            }

            return null;
        }
        $row = (array)$c->table('stat_state')->where('name', self::NAME)->where('lease_owner', $owner)
            ->first(['lease_gen']);
        if ($row === []) {
            return null;
        }
        $lease = new self($c, $owner, Dims::int($row['lease_gen']), $until);
        Sql::setState($c, self::NEXT_AT, (string)$until, $now);

        return $lease;
    }

    /**
     * First statement of every rollup write transaction. Throws LeaseLost when the lease is no longer ours.
     */
    public function fence(?int $now = null): void
    {
        $n = $this->c->table('stat_state')
            ->where('name', self::NAME)
            ->where('lease_owner', $this->owner)
            ->where('lease_gen', $this->gen)
            ->update([
                'fence_n'    => $this->c->raw($this->c->getQueryGrammar()->wrap('fence_n') . ' + 1'),
                'updated_at' => $now ?? time(),
            ]);
        if ($n !== 1) {
            throw new LeaseLost('The rollup lease is held by another runner.');
        }
    }

    /** Extends the lease when it is close to expiry. */
    public function renew(?int $now = null): void
    {
        $now ??= time();
        if ($now <= $this->until - self::RENEW_BEFORE) {
            return;
        }
        $until = $now + self::TTL;
        $n = $this->c->table('stat_state')
            ->where('name', self::NAME)
            ->where('lease_owner', $this->owner)
            ->where('lease_gen', $this->gen)
            ->update(['lease_until' => $until, 'updated_at' => $now]);
        if ($n !== 1) {
            throw new LeaseLost('The rollup lease expired.');
        }
        $this->until = $until;
        Sql::setState($this->c, self::NEXT_AT, (string)$until, $now);
    }

    /** Frees the lease and schedules the next run. */
    public function release(int $nextAt, ?int $now = null): void
    {
        $now ??= time();
        $this->c->table('stat_state')
            ->where('name', self::NAME)
            ->where('lease_owner', $this->owner)
            ->where('lease_gen', $this->gen)
            ->update(['lease_until' => 0, 'updated_at' => $now]);
        Sql::setState($this->c, self::NEXT_AT, (string)$nextAt, $now);
    }

    /**
     * Runs $fn in a transaction that starts with the fence.
     */
    public function transaction(callable $fn, ?int $now = null): mixed
    {
        return $this->c->transaction(function () use ($fn, $now) {
            $this->fence($now);

            return $fn($this->c);
        });
    }

    public function connection(): Connection
    {
        return $this->c;
    }
}
