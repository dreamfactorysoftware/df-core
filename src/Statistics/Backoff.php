<?php

namespace DreamFactory\Core\Statistics;

/**
 * Per-node pause after a failure, so a database or file system in trouble is not retried by every trigger.
 *
 * Channels: 'db' (connecting, missing tables, timeouts, any failed write) stops every statistics database run of the
 * node; 'rollup' (a rollup that failed for another reason) stops only the rollup; 'close' (closing a day failed)
 * stops only closing days, so the rollup still stores, keeps the journal and sends reports of days already closed;
 * 'send' (a licence report attempt that ended without storing its outcome) stops only sending; 'interim' (building
 * the interim report failed) stops only the interim report, is never noted for a day and pauses at least an hour
 * (see Interim). The first failure pauses the channel for one minute, each further failure after the pause ended
 * doubles it, up to one hour. The first run that works again clears it. Each pause of the other channels is noted for
 * the quality block of its day (see Pauses). The state is
 * a small JSON file in the node directory (.backoff), read at most every few seconds, and also kept in memory for
 * processes that cannot write it.
 *
 * Recording requests into the buffer never looks at the backoff and never pauses: it does not use the database, and
 * has a second place for a storage that is slow or fails (see Recorder::append()).
 */
final class Backoff
{
    public const FILE = '.backoff';
    public const FIRST = 60;
    public const MAX = 3600;
    /** Seconds a process trusts the state it read last. */
    public const REREAD = 5;

    /** @var array<string,array>|null channel => state, as last read or written */
    private static ?array $state = null;
    private static int $readAt = 0;
    /** True when the last change could not be written to the file (the process then keeps its own state). */
    private static bool $unsaved = false;

    /**
     * The state of $channel while it is paused (until, level, reason, since, failures, at), else null.
     */
    public static function active(string $channel = 'db', ?int $now = null): ?array
    {
        $now ??= time();
        $s = self::load($now)[$channel] ?? null;

        return (is_array($s) && (int)($s['until'] ?? 0) > $now) ? $s : null;
    }

    /**
     * Records a failure on $channel and returns the new state. Never throws. With $note false the pause is not noted
     * for the day's quality block (see Pauses); $minPause is the shortest pause in seconds.
     */
    public static function failed(string $channel, string $reason, ?\Throwable $e = null, ?int $now = null,
                                  bool $note = true, int $minPause = 0): array
    {
        $now ??= time();
        try {
            $all = self::load($now, true);
            $prev = is_array($all[$channel] ?? null) ? $all[$channel] : null;
            $started = false;
            if ($prev !== null && (int)$prev['until'] > $now) {
                // another process recorded a failure during the current pause: keep its length
                $level = (int)$prev['level'];
                $until = (int)$prev['until'];
            } else {
                $level = min(7, (int)($prev['level'] ?? 0) + 1);
                $until = $now + max($minPause, min(self::MAX, self::FIRST * (2 ** ($level - 1))));
                $started = true;
            }
            $s = [
                'until'    => $until,
                'level'    => $level,
                'reason'   => substr($reason, 0, 32),
                'since'    => (int)($prev['since'] ?? $now),
                'failures' => (int)($prev['failures'] ?? 0) + 1,
                'at'       => $now,
            ];
            $all[$channel] = $s;
            self::save($all);
            if ($started && $note) {
                // the day's quality block shows the pause (see Pauses)
                Pauses::note($channel, $reason, $now, $until);
            }
            Guard::log('backoff-' . $channel . '-' . $reason, 'Request statistics: ' . $channel . ' work paused until ' .
                gmdate('Y-m-d H:i:s', $until) . 'Z (' . $reason . ($e !== null ? ', ' . Guard::describe($e) : '') .
                '). Requests are recorded in the buffer meanwhile.', $now);

            return $s;
        } catch (\Throwable $e2) {
            return ['until' => $now + max($minPause, self::FIRST), 'level' => 1, 'reason' => $reason, 'since' => $now,
                    'failures' => 1,
                    'at' => $now];
        }
    }

    /** A run on $channel worked: the pause ends. Never throws. */
    public static function succeeded(string $channel): void
    {
        try {
            $all = self::load(time());
            if (!isset($all[$channel])) {
                return;
            }
            $all = self::load(time(), true);
            unset($all[$channel]);
            self::save($all);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Every channel with a recorded failure, for status displays: channel => state plus 'active' (bool) and the times
     * in ISO form.
     */
    public static function status(?int $now = null): array
    {
        $now ??= time();
        $out = [];
        foreach (self::load($now, true) as $ch => $s) {
            if (!is_array($s)) {
                continue;
            }
            $out[$ch] = [
                'active'   => (int)$s['until'] > $now,
                'until'    => gmdate('Y-m-d\TH:i:s\Z', (int)$s['until']),
                'since'    => gmdate('Y-m-d\TH:i:s\Z', (int)($s['since'] ?? $s['until'])),
                'level'    => (int)$s['level'],
                'reason'   => (string)$s['reason'],
                'failures' => (int)($s['failures'] ?? 1),
            ];
        }
        ksort($out);

        return $out;
    }

    private static function load(int $now, bool $fresh = false): array
    {
        if (self::$state !== null && !$fresh && $now - self::$readAt < self::REREAD) {
            return self::$state;
        }
        $file = NodeFiles::path(self::FILE, false);
        if ($file !== null && !self::$unsaved) {
            clearstatcache(true, $file);
            $raw = @file_get_contents($file);
            $v = is_string($raw) ? json_decode($raw, true) : null;
            self::$state = is_array($v) ? $v : [];
            self::$readAt = $now;
        }

        // without a node directory (or after a failed write) the state lives in this process only
        return self::$state ??= [];
    }

    private static function save(array $all): void
    {
        self::$state = $all;
        self::$readAt = time();
        $file = NodeFiles::path(self::FILE);
        if ($file === null) {
            return;
        }
        if ($all === []) {
            self::$unsaved = @is_file($file) && !@unlink($file);

            return;
        }
        self::$unsaved = !NodeFiles::put($file, json_encode($all));
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$state = null;
        self::$readAt = 0;
        self::$unsaved = false;
    }
}
