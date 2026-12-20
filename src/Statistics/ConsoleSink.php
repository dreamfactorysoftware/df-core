<?php

namespace DreamFactory\Core\Statistics;

/**
 * Stores lines of console-started service calls (scheduler, subscriptions, artisan, queue workers).
 *
 * Console processes may run as root (cron, sudo artisan), so they never create directories: lines are aggregated in
 * memory and written directly as stat_bucket rows under a synthetic stat_segment row ('console-<pid>-<rand>'), when
 * 500 lines or 60 seconds have accumulated, after each queued job, and at shutdown.
 *
 * A write waits at most CONNECT_TIMEOUT/TIMEOUT seconds and never retries. If the database cannot be written, or the
 * node's database backoff is active, the lines are dropped and counted: in stat_state['console_dropped'] with the next
 * successful write of the process, else at exit in the node's "dropped" file when that directory exists.
 */
final class ConsoleSink
{
    public const MAX_LINES = 500;
    public const MAX_AGE = 60;
    /** Statement timeout (seconds) of a console write. */
    public const TIMEOUT = 5;

    /**
     * Seconds after which a console write starts no further statement (see Sql::withDeadline()): a scheduled task or
     * a queued job is held at most this long plus Sql::DEADLINE_GRACE (the connect and statement limits come from the
     * time left); the lines are counted as dropped and the node pauses its database work.
     */
    public const RUN_SECONDS = 3.0;

    /** Lines dropped by this process and not counted anywhere yet. */
    private static int $dropped = 0;

    private static string $buffer = '';
    private static int $lines = 0;
    private static int $since = 0;
    private static bool $shutdownRegistered = false;

    /** Test hook: when true, add() never writes by itself (tests call flush()). */
    public static bool $manual = false;

    public static function add(string $lines, int $now): void
    {
        if ($lines === '') {
            return;
        }
        if (self::$lines === 0) {
            self::$since = $now;
        }
        self::$buffer .= $lines;
        self::$lines += substr_count($lines, "\n");
        if (!self::$shutdownRegistered && !self::$manual) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'atExit']);
        }
        if (!self::$manual && (self::$lines >= self::MAX_LINES || $now - self::$since >= self::MAX_AGE)) {
            self::flush();
        }
    }

    public static function pending(): int
    {
        return self::$lines;
    }

    /** Lines this process dropped and has not counted yet. */
    public static function droppedPending(): int
    {
        return self::$dropped;
    }

    /** Shutdown: last write, then the count of what could not be written. Never throws. */
    public static function atExit(): void
    {
        self::flush();
        if (self::$dropped > 0) {
            try {
                $dir = NodeFiles::dir();
                if ($dir !== null && SegmentWriter::countDrop($dir, self::$dropped)) {
                    self::$dropped = 0;
                }
            } catch (\Throwable $e) {
            }
        }
    }

    /** Writes the buffered lines. Never throws. */
    public static function flush(): void
    {
        if (self::$lines === 0) {
            return;
        }
        $lines = self::$buffer;
        $count = self::$lines;
        self::$buffer = '';
        self::$lines = 0;
        $now = time();
        try {
            if (!Config::enabled()) {
                return;
            }
            if (Backoff::active('db', $now) !== null) {
                self::$dropped += $count;

                return;
            }
            $stored = Sql::withTimeout(
                self::TIMEOUT,
                fn() => Sql::withDeadline(self::RUN_SECONDS, fn() => self::store($lines, $count, $now))
            );
            if (!$stored) {
                self::$dropped += $count;
                Backoff::failed('db', 'tables_missing', null, $now);
            }
        } catch (\Throwable $e) {
            self::$dropped += $count;
            Backoff::failed('db', Sql::isTransient($e) ? 'db_busy' : 'db_unavailable', $e, $now);
        } finally {
            Sql::purge();
        }
    }

    /** False when the statistics tables are missing. */
    private static function store(string $lines, int $count, int $now): bool
    {
        $c = Sql::connection();
        if (Sql::check($c) !== 'ok') {
            return false;
        }
        $nodeId = Flusher::nodeId($c, NodeIdentity::key(), $now, false);
        $agg = Flusher::newAggregate($nodeId);
        $services = Flusher::services($c, true);
        $bad = 0;
        foreach (explode("\n", $lines) as $line) {
            if ($line === '') {
                continue;
            }
            $l = LineFormat::decode($line);
            if ($l === null) {
                $bad++;
                continue;
            }
            Flusher::addLine($agg, Flusher::resolve($l, $services));
        }
        $dropped = self::$dropped;
        $c->transaction(function () use ($c, $nodeId, $agg, $now, $lines, $count, $bad, $dropped) {
            $name = substr('console-' . getmypid() . '-' . bin2hex(random_bytes(4)), 0, 32);
            $id = (int)$c->table('stat_segment')->insertGetId([
                'node_id'     => $nodeId,
                'name'        => $name,
                'sha1'        => sha1($name . $lines),
                'lines'       => $count - $bad,
                'bytes'       => strlen($lines),
                'bad_lines'   => $bad,
                'ingested_at' => $now,
            ]);
            $c->table('stat_segment')->where('id', $id)->update(['batch_id' => $id]);
            Flusher::writeAggregate($c, $id, $agg);
            if ($dropped > 0) {
                Sql::addState($c, 'console_dropped', $dropped, $now);
            }
        });
        self::$dropped -= $dropped;
        Backoff::succeeded('db');

        return true;
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$buffer = '';
        self::$lines = 0;
        self::$since = 0;
        self::$dropped = 0;
        self::$manual = false;
    }
}
