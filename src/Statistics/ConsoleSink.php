<?php

namespace DreamFactory\Core\Statistics;

/**
 * Stores lines of console-started service calls (scheduler, subscriptions, artisan, queue workers).
 *
 * Console processes may run as root (cron, sudo artisan), so they never create directories: lines are aggregated in
 * memory and written directly as stat_bucket rows, when 500 lines or 60 seconds have accumulated, after each queued
 * job, and at shutdown. Each write gets a stat_segment row under the name and id its buffered file would have (see
 * keep()), so lines whose commit was not confirmed are stored once.
 *
 * A write waits at most CONNECT_TIMEOUT/TIMEOUT seconds and never retries. If the database cannot be written, or the
 * node's database backoff is active, the lines become a buffered file of their own in the node's private directory
 * (see keep()), which the next flush stores; without room there they are counted in the gap marker, and without such a
 * directory in stat_state['console_dropped'] with the next successful write of the process.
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
     * time left); the lines are kept in memory and the node pauses its database work.
     */
    public const RUN_SECONDS = 3.0;

    /** Part numbers of the files written by keep(); recorders use lower ones (see Recorder::PARTS). */
    public const PART_FIRST = 70;
    public const PART_LAST = 95;

    /** Lines this process could keep nowhere and has not counted yet. */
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

    /** Lines this process could keep nowhere and has not counted yet. */
    public static function droppedPending(): int
    {
        return self::$dropped;
    }

    /** Shutdown: last write. Never throws. */
    public static function atExit(): void
    {
        self::flush();
    }

    /**
     * Keeps lines that the database did not take as a closed file of their own in the node's private directory. It is
     * created with a name nobody else uses, $name when it is free, so no lock is needed; the next flush stores it.
     */
    private static function keep(string $lines, int $count, int $now, string $name, string $id): void
    {
        try {
            $dir = Recorder::memory();
            if ($dir !== null && Recorder::hasRoom($dir, $dir, Recorder::PART_MEMORY, $now)) {
                $data = $id . "\n" . $lines;
                for ($i = 0, $n = self::PART_LAST - self::PART_FIRST + 1; $i < $n; $i++) {
                    $part = self::PART_FIRST + ((int)substr($name, 13) - self::PART_FIRST + $i) % $n;
                    $path = $dir . DIRECTORY_SEPARATOR . substr($name, 0, 13) . $part . '.seg';
                    $fh = @fopen($path, 'xb');
                    if ($fh === false) {
                        continue;
                    }
                    $ok = @fwrite($fh, $data) === strlen($data);
                    if (@fclose($fh) && $ok) {
                        NodeFiles::giveToDirOwner($path);

                        return;
                    }
                    @unlink($path);
                    break;
                }
            }
            if ($dir !== null && Recorder::countGap($dir, $lines, $now)) {
                return;
            }
        } catch (\Throwable $e) {
        }
        self::$dropped += $count;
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
        $id = '#' . bin2hex(random_bytes(8));
        $name = Recorder::segmentName($now, Recorder::nodeOffset(), Recorder::period()) . '-' .
            random_int(self::PART_FIRST, self::PART_LAST);
        try {
            if (Backoff::active('db', $now) !== null) {
                self::keep($lines, $count, $now, $name, $id);

                return;
            }
            $stored = Sql::withTimeout(
                self::TIMEOUT,
                fn() => Sql::withDeadline(self::RUN_SECONDS, fn() => self::store($lines, $count, $now, $name, $id))
            );
            if (!$stored) {
                self::keep($lines, $count, $now, $name, $id);
                Backoff::failed('db', 'tables_missing', null, $now);
            }
        } catch (\Throwable $e) {
            self::keep($lines, $count, $now, $name, $id);
            Backoff::failed('db', Sql::isTransient($e) ? 'db_busy' : 'db_unavailable', $e, $now);
        } finally {
            Sql::purge();
        }
    }

    /** False when the statistics tables are missing. */
    private static function store(string $lines, int $count, int $now, string $name, string $id): bool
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
        $c->transaction(function () use ($c, $nodeId, $agg, $now, $lines, $count, $bad, $dropped, $name, $id) {
            $row = (int)$c->table('stat_segment')->insertGetId([
                'node_id'     => $nodeId,
                'name'        => $name,
                'sha1'        => sha1($id),
                'lines'       => $count - $bad,
                'bytes'       => strlen($lines),
                'bad_lines'   => $bad,
                'ingested_at' => $now,
            ]);
            $c->table('stat_segment')->where('id', $row)->update(['batch_id' => $row]);
            Flusher::writeAggregate($c, $row, $agg);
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
