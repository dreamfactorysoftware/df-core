<?php

namespace DreamFactory\Core\Statistics;

/**
 * Stores lines of console-started service calls (scheduler, subscriptions, artisan, queue workers).
 *
 * Console processes may run as root (cron, sudo artisan), so they never create files: lines are aggregated in memory
 * and written directly as stat_bucket rows under a synthetic stat_segment row ('console-<pid>-<rand>'), when 500 lines
 * or 60 seconds have accumulated, after each queued job, and at shutdown. If the database cannot be written, the
 * lines are dropped and counted in stat_state['console_dropped'].
 */
final class ConsoleSink
{
    public const MAX_LINES = 500;
    public const MAX_AGE = 60;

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
            register_shutdown_function([self::class, 'flush']);
        }
        if (!self::$manual && (self::$lines >= self::MAX_LINES || $now - self::$since >= self::MAX_AGE)) {
            self::flush();
        }
    }

    public static function pending(): int
    {
        return self::$lines;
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
            $c = Sql::connection();
            if (!Sql::ready($c)) {
                throw new \RuntimeException('statistics tables missing');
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
            $c->transaction(function () use ($c, $nodeId, $agg, $now, $lines, $count, $bad) {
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
            });
        } catch (\Throwable $e) {
            try {
                Sql::addState(Sql::connection(), 'console_dropped', $count);
            } catch (\Throwable $e2) {
            }
        } finally {
            Sql::purge();
        }
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$buffer = '';
        self::$lines = 0;
        self::$since = 0;
        self::$manual = false;
    }
}
