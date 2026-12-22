<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Moves recorded lines from the node's segment files into the database (stat_bucket and its staging tables).
 *
 * A segment is claimed by renaming it to <name>.<claim time>-<rand>.ing before it is read, so a line lives in exactly
 * one file; writers that open the name afterwards start a new file. The claimed file is streamed line by line and
 * aggregated per (day, hour, dimensions); segments of the same hour are stored together in one transaction on the
 * dedicated connection. A file is known by its id line (see Recorder::appendIn()), whatever happens to its content:
 * stat_segment is unique on (node, name, sha1 of the id), so a file that was stored but not yet removed (crash after
 * commit) is recognised and only removed. Files never expire by age. When a file cannot be stored, the next one is
 * tried: two in a row mean that the database is at fault, and everything waits; a file that failed three times while
 * others were stored after it is renamed .bad and tried again once a day. Directories of nodes that stopped writing
 * (a recreated container on a persistent volume, a replaced VM) are adopted and stored under their original node key.
 *
 * A run has two passes, so a storage that does not answer never stops the storing: the first needs only memory and
 * the database, the second works on the storage behind Standby::withStorage().
 */
final class Flusher
{
    public const GRACE = 5;
    public const MIN_CLOSED = 5;
    public const MIN_AGE = 300;
    /** Days after which a .bad file is counted, noted as a gap and removed. */
    public const KEEP_DAYS = 14;
    /** Seconds between two attempts to store a .bad file. */
    public const RETRY_BAD = 86400;
    public const ADOPT_IDLE = 900;
    public const ADOPT_RETRY = 3600;
    public const MAX_TRIES = 3;
    public const ING_RECOVER_AFTER = 120;
    public const CLAIM_FILE = '.claim';
    public const TICK_FILE = '.tick';

    /**
     * When true, no new files are created (no .try sidecars, .claim files): a console run as root on a storage tree
     * owned by the web server user. Null: decided per run.
     */
    public static ?bool $noNewFiles = null;

    /** Test hook: called with (claimed path, original path) after each claim, before reading. */
    public static ?\Closure $afterClaim = null;

    /** Test hook: called with the segment base names of a batch before it is stored (may throw). */
    public static ?\Closure $beforeStore = null;

    /** Test hook: overrides whether the SAPI finishes responses early (php-fpm). */
    public static ?bool $early = null;

    /** Test hook replacing the change of user in becomeStorageOwner(): fn(int $uid, int $gid): bool. */
    public static ?\Closure $setUser = null;

    /** Test hook: replaces the flusher's non-blocking flock on a claimed file; returns bool or 'busy'. */
    public static ?\Closure $lock = null;

    /** Attempts to lock a claimed file that a writer still holds, and the pause between them (not on a client's wait). */
    public const LOCK_TRIES = 5;
    public const LOCK_PAUSE_US = 20000;

    /** @var array<string,int> node_key => stat_node.id */
    private static array $nodeIds = [];
    private static ?array $services = null;

    /**
     * Stores closed segments of this node (and at most one adopted directory).
     *
     * Options: 'current' => also claim the segment still being written (admin reads, preStop), 'all' => also drain
     * every other node directory, 'force' => ignore the "enough closed segments" threshold, 'now' => clock (tests),
     * 'wait_ms' => pause after claiming an open segment so writers that already opened it finish (default 200,
     * 1000 with 'all'), 'ignore_backoff' => run although the node's database backoff is active (administrator
     * commands), 'lock_required' => skip when the node's run lock cannot be used (default: true in web workers, false
     * in the console), 'lock_wait' => console only: seconds to wait for the run lock.
     *
     * A run that cannot reach the database, finds the tables missing or fails starts or extends the node's backoff (see
     * Backoff); a run that works ends it.
     *
     * @return array report: segments, lines, bad_lines, duplicates, bad, moved (from memory to the storage), adopted,
     *               locked, stopped (null, budget, backoff, busy, db_unavailable, tables_missing, staging_full,
     *               db_busy, error), storage (only when it was left alone: 'waiting' because it does not answer,
     *               'busy' because another run is at it)
     */
    public static function run(?Budget $b = null, array $opts = []): array
    {
        $b ??= Budget::unlimited();
        $now = (int)($opts['now'] ?? time());
        $rep = [
            'segments' => 0, 'lines' => 0, 'bad_lines' => 0, 'duplicates' => 0, 'bad' => 0, 'moved' => 0,
            'adopted' => 0, 'locked' => 0, 'stopped' => null,
        ];
        $required = (bool)($opts['lock_required'] ?? PHP_SAPI !== 'cli');
        $wait = (float)($opts['lock_wait'] ?? 0);
        $backoff = empty($opts['ignore_backoff']) && Backoff::active('db', $now) !== null;
        self::$services = null;
        $db = [];   // what the work on the database needs beyond the report
        if (!RunLock::acquire($required, $wait)) {
            $rep['stopped'] = 'busy';

            return $rep;
        }
        try {
            self::memoryPass($b, $opts, $now, $backoff, $db, $rep);
        } finally {
            RunLock::release();
        }
        if (RunLock::acquire($required, $wait, RunLock::DISK)) {
            try {
                $done = Standby::withStorage(function () use ($b, $opts, $now, $backoff, &$db, &$rep) {
                    self::diskPass($b, $opts, $now, $backoff, $db, $rep);

                    return true;
                }, false, $wait);
                if (!$done) {
                    $rep['storage'] = 'waiting';   // during a hold; what is on the storage is stored later
                }
            } finally {
                RunLock::release(RunLock::DISK);
            }
        } else {
            $rep['storage'] = 'busy';   // another run is at it; what was in memory is stored
        }
        if (!empty($db['failing'])) {
            // the last file stored failed and nothing was stored after it: that may be the database
            $rep['stopped'] ??= 'error';
        }
        if ($backoff) {
            $rep['stopped'] = 'backoff';
        }
        match ($rep['stopped']) {
            'db_unavailable', 'tables_missing', 'db_busy', 'error' => Backoff::failed('db', $rep['stopped'],
                $db['exception'] ?? null, $now),
            default => isset($db['ok']) ? Backoff::succeeded('db') : null,
        };

        return $rep;
    }

    /** Why a run stopped on $e: tables_missing, db_busy (lock waits, timeouts, lost connections) or error. */
    private static function stopReason(\Throwable $e): string
    {
        if (Sql::isMissingTable($e)) {
            return 'tables_missing';
        }

        return Sql::isTransient($e) ? 'db_busy' : 'error';
    }

    /**
     * First pass: memory only, so it runs whatever the storage does. Keeps the files in memory within their limit, and
     * stores the notes for the day's report and what directories next to this node's left behind (a container that
     * was started again). During a hold, and for a run that wants the current requests, the files in memory are stored
     * from here; otherwise the second pass moves them to the storage.
     */
    private static function memoryPass(Budget $b, array $opts, int $now, bool $backoff, array &$db, array &$rep): void
    {
        $mem = Recorder::memory();
        $myKey = NodeIdentity::key();
        $all = !empty($opts['all']);
        $current = $all || !empty($opts['current']);
        $groups = [];
        $others = [];
        if ($mem !== null) {
            NodeFiles::touch($mem . DIRECTORY_SEPARATOR . self::CLAIM_FILE);
            if ($all) {
                Recorder::noteHold($mem);   // a stop: a hold still going on is noted so far
            }
            Standby::fit($mem, [Recorder::PART_MEMORY => $mem], $myKey, Recorder::memoryLimit($mem), $now);
            $taken = Standby::takeMarker($mem);
            // the other private directory of this node had the role of memory while this one could not be used, or
            // the other way round: its hold ends, and its notes and gap marker are stored too (its files are stored
            // with the temp directory)
            foreach (Recorder::places() as $root) {
                $other = $root === null ? null : $root . DIRECTORY_SEPARATOR . $myKey;
                if ($other !== null && $other !== $mem && @is_file($other . DIRECTORY_SEPARATOR . Recorder::GAP_FILE)) {
                    Recorder::endHold($other);
                    $taken = Standby::takeMarker($other) || $taken;
                    $others[] = $other;
                }
            }
            if ($taken && $all) {
                usleep(self::LOCK_PAUSE_US);
            }
        }
        $others = array_values(array_filter($others, fn($d) => Pauses::pending($d, $all)));
        if ($backoff) {
            return;
        }
        if ($mem !== null) {
            if ($current || Standby::hold() !== null) {
                $items = self::candidates($mem, $myKey, $now, $current, $rep);
                if ($items !== []) {
                    $groups[] = [$myKey, $mem, $items, null];
                }
            }
            $groups = array_merge($groups, self::siblingGroups(dirname($mem), $myKey, $now, $all, $rep));
        }
        if ($groups !== [] || $others !== [] || Pauses::pending(null, $all) ||
            ($mem !== null && Standby::beatDue($mem, $now))) {
            self::ingest($b, $opts, $now, $groups, true, false, $db, $rep, $others);
        }
    }

    /**
     * Second pass, inside Standby::withStorage(): moves closed files from memory to the storage, keeps the storage and
     * the temp directory within their limit, and stores their closed files. The first two need no database.
     */
    private static function diskPass(Budget $b, array $opts, int $now, bool $backoff, array &$db, array &$rep): void
    {
        $mem = Recorder::memory();
        $myKey = NodeIdentity::key();
        $noFiles = self::noNewFiles();
        $all = !empty($opts['all']);
        $current = $all || !empty($opts['current']);
        $force = $current || !empty($opts['force']);
        if ($mem !== null) {
            // at a stop everything is moved that the first pass could not store: memory ends with the container
            $items = self::candidates($mem, $myKey, $now, $all, $rep, $all);
            if ($items !== []) {
                $rep['moved'] = Standby::move($items, Recorder::root() . DIRECTORY_SEPARATOR . $myKey, $now);
            }
        }
        $roots = array_filter(self::roots(), fn($r) => $mem === null || dirname($mem) !== $r);
        $groups = [];
        $dirs = [];
        foreach ($roots as $root) {
            $dir = $root . DIRECTORY_SEPARATOR . $myKey;
            if (@is_dir($dir)) {
                $dirs[$root === rtrim(Recorder::root(), '/\\') ? Recorder::PART_STORAGE : Recorder::PART_TEMP] = $dir;
            }
        }
        if ($mem !== null) {
            Standby::fit($mem, $dirs, $myKey, Recorder::storageLimit(), $now);
        }
        if ($backoff || $rep['stopped'] !== null) {
            return;
        }
        foreach ($dirs as $dir) {
            $items = self::candidates($dir, $myKey, $now, $current, $rep);
            if ($items !== [] && ($force || self::thresholdMet($items, $now))) {
                $groups[] = [$myKey, $dir, $items, null];
            }
        }
        foreach ($roots as $root) {
            $more = self::siblingGroups($root, $myKey, $now, $all, $rep);
            $groups = array_merge($groups, $more);
            if ($more !== [] && !$all) {
                break;   // one adopted directory per trigger
            }
        }
        if ($groups !== []) {
            self::ingest($b, $opts, $now, $groups, false, $noFiles, $db, $rep);
        }
        self::touchClaim($myKey, $noFiles);
    }

    /** Work lists of other node directories in $root: [node key, directory, files, adopted directory or null]. */
    private static function siblingGroups(string $root, string $myKey, int $now, bool $all, array &$rep): array
    {
        $out = [];
        foreach (self::siblings($root, $myKey, $now, $all) as [$key, $dir, $adopted]) {
            $out[] = [$key, $dir, self::candidates($dir, $key, $now, $all || $adopted !== null, $rep,
                $adopted !== null), $adopted];
            if (!$all) {
                break;   // one adopted directory per trigger
            }
        }

        return $out;
    }

    /** Stores the files of $groups; the first pass also stores the notes for the day's report. */
    private static function ingest(Budget $b, array $opts, int $now, array $groups, bool $memory, bool $noFiles,
        array &$db, array &$rep, array $notes = []): void
    {
        $myKey = NodeIdentity::key();
        $all = !empty($opts['all']);
        $current = $all || !empty($opts['current']);
        try {
            $c = Sql::connection();
        } catch (\Throwable $e) {
            $rep['stopped'] = $e instanceof DeadlineReached ? 'db_busy' : 'db_unavailable';
            $db['exception'] = $e;

            return;
        }
        try {
            if (Sql::check($c) !== 'ok') {
                $rep['stopped'] = 'tables_missing';

                return;
            }
            if (Sql::stagedEstimate($c) > Sql::$stagingCap) {
                // the rollup is behind (or failing): the files stay, within their limit, instead of the database
                $rep['stopped'] = 'staging_full';
                Guard::log('staging-full', 'Request statistics: more than ' . Sql::$stagingCap . ' rows wait to be ' .
                    'folded; buffered requests stay in files until the rollup catches up.', $now);

                return;
            }
            $skew = $now - Sql::dbEpoch($c);
            $myId = self::nodeId($c, $myKey, $now, true, $skew);
        } catch (\Throwable $e) {
            $rep['stopped'] = self::stopReason($e);
            $db['exception'] = $e;

            return;
        }
        $db['ok'] = true;
        $bad = $rep['bad'];

        try {
            foreach ($groups as [$key, $dir, $items, $adopted]) {
                $nodeId = $key === $myKey ? $myId : self::nodeId($c, $key, $now, false);
                $wait = $current ? (int)($opts['wait_ms'] ?? ($all ? 1000 : 200)) : 0;
                self::ingestItems($c, $b, $key, $nodeId, $dir, $items, $now, $wait, $db, $rep, $noFiles, $all);
                if ($rep['stopped'] !== null) {
                    break;
                }
                if ($adopted !== null) {
                    $rep['adopted'] += count($items);
                    if ($items !== []) {
                        self::bumpNode($c, $nodeId, ['adopted_segments' => count($items)]);
                    }
                    self::finishAdopted($c, $nodeId, $dir, $memory);
                }
            }
            if ($memory && Pauses::pending(null, $all)) {
                $rep['notes'] = Pauses::fold($c, $myId, $now, null, $all);
            }
            foreach ($notes as $dir) {
                $rep['notes'] = ($rep['notes'] ?? 0) + Pauses::fold($c, $myId, $now, $dir, $all);
            }
            if ($rep['bad'] > $bad) {
                self::bumpNode($c, $myId, ['bad_segments' => $rep['bad'] - $bad]);
            }
            // a clean stop is noted by the last pass; the first one of the next run takes it back
            Standby::beat($c, $myId, $now, false);
        } catch (\Throwable $e) {
            $rep['stopped'] = self::stopReason($e);
            $db['exception'] = $e;
        }
        if ($rep['stopped'] === null && !$b->spent()) {
            // after every write above has committed; its outcome never changes this run's result or the backoff
            $rep['env_facts'] ??= EnvFacts::maybeRefresh($c, $myId, $now);
        }
    }

    /**
     * Notes that this node stopped cleanly, after a run with 'all' (df:stats flush --all): nothing is left in memory,
     * so the end of the node is no gap. The next run of the node takes the note back.
     */
    public static function noteCleanStop(): void
    {
        try {
            $c = Sql::connection();
            if (Sql::check($c) === 'ok') {
                Standby::beat($c, self::nodeId($c, NodeIdentity::key(), time(), false), time(), true);
            }
        } catch (\Throwable $e) {
            Guard::caught('clean-stop', $e);
        }
    }

    // ---- file side --------------------------------------------------------------------------------------------

    /** True for a regular file that is not a symbolic link. */
    private static function regularFile(string $path): bool
    {
        return !@is_link($path) && @is_file($path);
    }

    /** Existing, distinct segment roots. */
    public static function roots(): array
    {
        $out = [];
        foreach (SegmentWriter::roots() as $r) {
            $r = rtrim($r, '/\\');
            if (!in_array($r, $out, true) && is_dir($r)) {
                $out[] = $r;
            }
        }

        return $out;
    }

    /**
     * @internal Files to store from one node directory, oldest first: [path, base name, is_open, start]. A .bad file is
     * among them once a day; after KEEP_DAYS it is counted, noted as a gap and removed. Removes what interrupted runs
     * left behind.
     */
    public static function candidates(
        string $dir,
        string $key,
        int $now,
        bool $claimOpen,
        array &$rep,
        bool $everything = false
    ): array {
        $list = @scandir($dir);
        if ($list === false) {
            return [];
        }
        $offset = hexdec(substr($key, 0, 4)) % 60;
        $period = SegmentWriter::period();
        $items = [];
        $present = [];
        // newest modification time per segment name: a name is closed once a different name was written after it
        // (the period of this process can differ from the writers', and the clock can step back)
        $mtimes = [];
        foreach ($list as $f) {
            if (preg_match('/^(\d{12})(-\d{1,2})?\.seg$/', $f, $m)) {
                $mt = (int)@filemtime($dir . DIRECTORY_SEPARATOR . $f);
                $mtimes[$m[1]] = max($mtimes[$m[1]] ?? 0, $mt);
            }
        }
        $newest = $mtimes === [] ? 0 : max($mtimes);
        foreach ($list as $f) {
            if (preg_match('/^\d{12}(?:-\d{1,2})?\.(?:seg|\d{9,11}-[0-9a-f]{4}\.(?:ing|mov))$/', $f) &&
                !self::regularFile($dir . DIRECTORY_SEPARATOR . $f)) {
                continue;   // a directory or link with a segment name is never read or renamed
            }
            if (preg_match('/^(\d{12})(-\d{1,2})?\.seg$/', $f, $m)) {
                $present[$m[1] . ($m[2] ?? '')] = true;
                $start = self::nameTime($m[1]);
                if ($start === null) {
                    continue;
                }
                $start += $offset;
                $open = $start + $period + self::GRACE > $now;
                if ($open && $mtimes[$m[1]] < $newest && $mtimes[$m[1]] <= $now - self::GRACE) {
                    $open = false;
                }
                if ($open && !$claimOpen && !$everything) {
                    continue;
                }
                $items[] = [$dir . DIRECTORY_SEPARATOR . $f, $m[1] . ($m[2] ?? ''), $open && !$everything, $start];
            } elseif (preg_match('/^(\d{12}(?:-\d{1,2})?)\.(\d{9,11})-[0-9a-f]{4}\.(?:ing|mov)$/', $f, $m)) {
                $present[$m[1]] = true;
                $start = (int)(self::nameTime(substr($m[1], 0, 12)) ?? 0) + $offset;
                if ($everything || (int)$m[2] < $now - self::ING_RECOVER_AFTER) {
                    $items[] = [$dir . DIRECTORY_SEPARATOR . $f, $m[1], false, $start];
                }
            } elseif (preg_match('/^(\d{12}(?:-\d{1,2})?)\.(\d{9,11})\.(?:bad|stale)$/', $f, $m)) {
                // the name holds the time of the last attempt, the file's own time that of its content
                $path = $dir . DIRECTORY_SEPARATOR . $f;
                $start = (int)(self::nameTime(substr($m[1], 0, 12)) ?? 0) + $offset;
                $mt = @filemtime($path);
                if ($mt !== false && $mt < $now - self::KEEP_DAYS * 86400) {
                    Standby::giveUp($path, 'unreadable', $start);
                } elseif ($everything || (int)$m[2] <= $now - self::RETRY_BAD) {
                    $present[$m[1]] = true;
                    $items[] = [$path, $m[1], false, $start];
                }
            } elseif (preg_match('/^(\d{12}(?:-\d{1,2})?)\.lost$/', $f, $m)) {
                // counted and noted, but not removed yet (see Standby::giveUp())
                Standby::giveUp($dir . DIRECTORY_SEPARATOR . $f, 'backlog',
                    (int)(self::nameTime(substr($m[1], 0, 12)) ?? 0) + $offset);
            } elseif (preg_match('/^\.(?:(?:fold|move|gap)[.-][0-9a-f]+\.tmp|hold\.\d+)$/', $f)) {
                $mt = @filemtime($dir . DIRECTORY_SEPARATOR . $f);
                if ($mt !== false && $mt < $now - self::ADOPT_RETRY) {
                    @unlink($dir . DIRECTORY_SEPARATOR . $f);
                }
            }
        }
        foreach ($list as $f) {
            if (preg_match('/^(\d{12}(?:-\d{1,2})?)\.try$/', $f, $m) && !isset($present[$m[1]])) {
                $mt = @filemtime($dir . DIRECTORY_SEPARATOR . $f);
                if ($mt !== false && $mt < $now - self::KEEP_DAYS * 86400) {
                    @unlink($dir . DIRECTORY_SEPARATOR . $f);
                }
            }
        }
        usort($items, function ($a, $b) {
            return [$a[3], $a[1], $a[0]] <=> [$b[3], $b[1], $b[0]];
        });

        return $items;
    }

    /**
     * php-fpm policy: act only when at least 5 closed segments exist or the oldest closed one is 300 s old; at once
     * where the storage goes away with the container.
     */
    private static function thresholdMet(array $items, int $now): bool
    {
        $closed = 0;
        $oldest = null;
        foreach ($items as $it) {
            if (str_ends_with($it[0], '.ing') || str_ends_with($it[0], '.mov')) {
                return true;   // recovery of an interrupted run
            }
            if (!$it[2]) {
                $closed++;
                $oldest = $oldest === null ? $it[3] : min($oldest, $it[3]);
            }
        }

        return $closed >= self::MIN_CLOSED || ($closed > 0 && Standby::ephemeral()) ||
            ($oldest !== null && $oldest + SegmentWriter::period() <= $now - self::MIN_AGE);
    }

    /** Unix time of a YmdHi segment name, null when it is not a valid time. */
    public static function nameTime(string $name): ?int
    {
        if (!preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})$/', $name, $m)) {
            return null;
        }
        $t = gmmktime((int)$m[4], (int)$m[5], 0, (int)$m[2], (int)$m[3], (int)$m[1]);

        return gmdate('YmdHi', $t) === $name ? $t : null;
    }

    /**
     * Other node directories to work on: with 'all' every one of them; otherwise directories whose newest file is
     * older than 15 minutes (renamed <key>.adopt.<my key> first), plus this node's unfinished adoptions and
     * adoptions abandoned for an hour. Removes empty node directories older than 14 days.
     *
     * @return array<int,array{0:string,1:string,2:?string}> [node_key, dir, adopted dir or null]
     */
    private static function siblings(string $root, string $myKey, int $now, bool $all): array
    {
        $list = @scandir($root);
        if ($list === false) {
            return [];
        }
        $out = [];
        foreach ($list as $f) {
            if (preg_match('/^([0-9a-f]{16})\.adopt\.([0-9a-f]{16})$/', $f, $m)) {
                $dir = $root . DIRECTORY_SEPARATOR . $f;
                if ($m[2] === $myKey) {
                    array_unshift($out, [$m[1], $dir, $dir]);
                    continue;
                }
                if (self::newest($dir) < $now - self::ADOPT_RETRY) {
                    $to = $root . DIRECTORY_SEPARATOR . $m[1] . '.adopt.' . $myKey;
                    if (@rename($dir, $to)) {
                        @touch($to);
                        $out[] = [$m[1], $to, $to];
                    }
                }
                continue;
            }
            if (!preg_match('/^[0-9a-f]{16}$/', $f) || $f === $myKey) {
                continue;
            }
            $dir = $root . DIRECTORY_SEPARATOR . $f;
            if (!is_dir($dir)) {
                continue;
            }
            $newest = self::newest($dir, $empty);
            if ($empty) {
                if ($newest < $now - self::KEEP_DAYS * 86400) {
                    @rmdir($dir);
                }
                continue;
            }
            if ($all) {
                $out[] = [$f, $dir, null];
                continue;
            }
            if ($newest >= $now - self::ADOPT_IDLE) {
                continue;
            }
            $to = $root . DIRECTORY_SEPARATOR . $f . '.adopt.' . $myKey;
            if (@rename($dir, $to)) {
                @touch($to);
                $out[] = [$f, $to, $to];
            }
        }

        return $out;
    }

    /** Newest modification time of a directory and its files. */
    private static function newest(string $dir, ?bool &$empty = null): int
    {
        $t = (int)@filemtime($dir);
        $empty = true;
        foreach ((@scandir($dir) ?: []) as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $empty = false;
            $mt = @filemtime($dir . DIRECTORY_SEPARATOR . $f);
            if ($mt !== false && $mt > $t) {
                $t = $mt;
            }
        }

        return $t;
    }

    /**
     * Removes an adopted directory once nothing is left to store in it; its notes for the day's report and its gap
     * marker are stored first, under its own node, as this node's are.
     */
    private static function finishAdopted(Connection $c, int $nodeId, string $dir, bool $memory): void
    {
        foreach ((@scandir($dir) ?: []) as $f) {
            if (preg_match('/^\d{12}.*\.(?:seg|ing|mov|bad)$/', $f)) {
                @touch($dir);

                return;
            }
        }
        $gap = $dir . DIRECTORY_SEPARATOR . Recorder::GAP_FILE;
        if (@is_file($gap)) {
            @rename($gap, $gap . '.' . bin2hex(random_bytes(4)) . '.ing');
        }
        if (Pauses::pending($dir, true)) {
            Pauses::fold($c, $nodeId, time(), $dir, true);
        }
        if ($memory) {
            Standby::settled($c, $nodeId);
        }
        foreach ((@scandir($dir) ?: []) as $f) {
            if ($f !== '.' && $f !== '..') {
                @unlink($dir . DIRECTORY_SEPARATOR . $f);
            }
        }
        @rmdir($dir);
    }

    /**
     * @internal Claims a segment, or a claimed file left by an interrupted run: renames it to
     * <base>.<now>-<rand4>.ing, so that only one run reads it. Returns the new path or null. The extension .mov (see
     * Standby::move()) stays.
     */
    public static function claim(string $path, string $base, int $now): ?string
    {
        $to = dirname($path) . DIRECTORY_SEPARATOR . $base . '.' . $now . '-' . bin2hex(random_bytes(2)) .
            (str_ends_with($path, '.mov') ? '.mov' : '.ing');

        return @rename($path, $to) ? $to : null;
    }

    /**
     * After claiming a segment that is still being written, start its successor with its id line: the next writer then
     * does not take it for a new segment that asks for another run. Not with 'all': when requests go on after
     * df:stats flush --all, the first one starts a run, which takes back the note of a clean stop.
     */
    private static function startSuccessor(string $path): void
    {
        $fh = @fopen($path, 'xb');
        if ($fh !== false) {
            @fwrite($fh, '#' . bin2hex(random_bytes(8)) . "\n");
            @fclose($fh);
        }
    }

    // ---- storing ----------------------------------------------------------------------------------------------

    private static function ingestItems(
        Connection $c,
        Budget $b,
        string $key,
        int $nodeId,
        string $dir,
        array $items,
        int $now,
        int $waitMs,
        array &$db,
        array &$rep,
        bool $noFiles,
        bool $all
    ): void {
        $claimedOpen = false;
        $claims = [];
        foreach ($items as [$path, $base, $open]) {
            if ($b->maxSegments > 0 && count($claims) >= $b->maxSegments) {
                break;
            }
            $p = self::claim($path, $base, $now);
            if ($p === null) {
                continue;   // taken by another run, or still open on Windows
            }
            if ($open) {
                $claimedOpen = true;
                if (!$noFiles && !$all) {
                    self::startSuccessor($path);
                }
            } elseif (str_ends_with($path, '.bad') && !$noFiles) {
                // one more attempt a day, not three
                @file_put_contents($dir . DIRECTORY_SEPARATOR . $base . '.try', (string)(self::MAX_TRIES - 1));
            }
            if (self::$afterClaim !== null) {
                (self::$afterClaim)($p, $path);
            }
            $claims[] = [$p, $base];
        }
        if ($claimedOpen && $waitMs > 0) {
            usleep($waitMs * 1000);
        }

        // same-hour segments go into one transaction
        $batches = [];
        $cur = [];
        $curHour = null;
        $curBytes = 0;
        $maxBatchBytes = $b->maxBytes > 0 ? $b->maxBytes : 8388608;
        foreach ($claims as $cl) {
            $hour = substr($cl[1], 0, 10);
            $size = (int)@filesize($cl[0]);
            if ($cur !== [] && ($hour !== $curHour || $curBytes + $size > $maxBatchBytes)) {
                $batches[] = $cur;
                $cur = [];
                $curBytes = 0;
            }
            $cur[] = $cl;
            $curHour = $hour;
            $curBytes += $size;
        }
        if ($cur !== []) {
            $batches[] = $cur;
        }

        foreach ($batches as $i => $batch) {
            if ($rep['stopped'] !== null || $b->spent() || !self::memoryOk()) {
                $rep['stopped'] ??= 'budget';
                // unprocessed claims stay as .ing and are recovered by a later run
                break;
            }
            self::ingestBatch($c, $b, $nodeId, $dir, $batch, $now, $db, $rep, $noFiles);
        }
    }

    private static function memoryOk(): bool
    {
        $limit = self::bytes((string)ini_get('memory_limit'));

        return $limit <= 0 || memory_get_usage() < 0.5 * $limit;
    }

    private static function bytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int)$v;

        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /**
     * Reads, aggregates and stores one batch of claimed files. A batch that fails is retried file by file (see
     * storeOne()).
     */
    private static function ingestBatch(
        Connection $c,
        Budget $b,
        int $nodeId,
        string $dir,
        array $batch,
        int $now,
        array &$db,
        array &$rep,
        bool $noFiles
    ): void {
        $parts = [];
        $held = [];
        try {
            self::services($c);   // database reads stay outside the per-file error handling below
            foreach ($batch as [$path, $base]) {
                $agg = self::newAggregate($nodeId);
                try {
                    $meta = self::readFile($c, $path, $agg, $held);
                } catch (\Throwable $e) {
                    if ($e instanceof \PDOException || $e instanceof QueryException || Sql::isTransient($e)) {
                        throw $e;
                    }
                    // a file that cannot be read never stops the others: it counts as a failed try (see failed())
                    self::release($path, $held);
                    self::failed($dir, $path, $base, $now, $rep, $noFiles);
                    continue;
                }
                if ($meta === null) {
                    continue;   // vanished
                }
                if ($meta === false) {
                    $rep['locked']++;
                    continue;   // a writer holds it: taken again after ING_RECOVER_AFTER
                }
                $b->bytes += $meta['bytes'];
                $parts[] = [$path, $base, $agg, $meta];
            }
            if (count($parts) > 1) {
                try {
                    self::store($c, $nodeId, $parts, $now, $rep);
                    self::stored($db, $now, $rep, $noFiles);
                    foreach ($parts as [$path, $base]) {
                        self::done($path, $dir, $base, $held);
                    }

                    return;
                } catch (\Throwable $e) {
                    if (Sql::isTransient($e)) {
                        $rep['stopped'] = self::stopReason($e);
                        $db['exception'] = $e;

                        return;
                    }
                }
            }
            foreach ($parts as $p) {
                if (!self::storeOne($c, $nodeId, $dir, $p, $now, $db, $rep, $noFiles, $held)) {
                    return;
                }
            }
        } finally {
            foreach (array_keys($held) as $path) {
                self::release($path, $held);
            }
        }
    }

    /**
     * Stores one file; false when the run stops. A file that fails waits until another one was stored after it: only
     * then the failure counts as the file's own (see stored()). Two different files in a row that fail mean that the
     * database is at fault: the run stops, and every file stays.
     */
    private static function storeOne(Connection $c, int $nodeId, string $dir, array $p, int $now, array &$db,
        array &$rep, bool $noFiles, array &$held): bool
    {
        [$path, $base] = $p;
        for ($again = false; ; $again = true) {
            try {
                self::store($c, $nodeId, [$p], $now, $rep);
                self::done($path, $dir, $base, $held);
                self::stored($db, $now, $rep, $noFiles);

                return true;
            } catch (\Throwable $e) {
                if (Sql::isTransient($e)) {
                    $rep['stopped'] = self::stopReason($e);
                    $db['exception'] = $e;

                    return false;
                }
                if (Sql::isDuplicate($e) && !$again) {
                    continue;   // another run stored the same file at the same time: now it is found
                }
                self::release($path, $held);
                $db['failing'][] = [$dir, $path, $base];
                $db['exception'] = $e;
                if (count($db['failing']) > 1) {
                    $rep['stopped'] = 'error';

                    return false;
                }

                return true;
            }
        }
    }

    /** The database took a file: one that failed before it is at fault itself. */
    private static function stored(array &$db, int $now, array &$rep, bool $noFiles): void
    {
        foreach ($db['failing'] ?? [] as [$dir, $path, $base]) {
            self::failed($dir, $path, $base, $now, $rep, $noFiles);
        }
        $db['failing'] = [];
    }

    /**
     * Removes a stored file. The read lock is held until after the unlink, so a writer that opened the file before
     * it was claimed sees it unlinked when it gets the lock, and writes to a new file instead.
     */
    private static function done(string $path, string $dir, string $base, array &$held): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::release($path, $held);
        }
        @unlink($path);
        self::release($path, $held);
        @unlink($dir . DIRECTORY_SEPARATOR . $base . '.try');
    }

    private static function release(string $path, array &$held): void
    {
        if (isset($held[$path])) {
            @flock($held[$path], LOCK_UN);
            @fclose($held[$path]);
            unset($held[$path]);
        }
    }

    /** Counts a failure of one file in <base>.try; the third renames the file to .bad (see candidates()). */
    private static function failed(string $dir, string $path, string $base, int $now, array &$rep, bool $noFiles): void
    {
        $try = $dir . DIRECTORY_SEPARATOR . $base . '.try';
        $n = is_file($try) ? (int)@file_get_contents($try) : 0;
        $n++;
        if ($n >= self::MAX_TRIES) {
            if (@rename($path, $dir . DIRECTORY_SEPARATOR . $base . '.' . $now . '.bad')) {
                @unlink($try);
                $rep['bad']++;
            }

            return;
        }
        if (!$noFiles || is_file($try)) {
            @file_put_contents($try, (string)$n);
        }
    }

    /**
     * Streams one file into $agg (1 MB reads) under an exclusive lock, which stays held (in $held) until the file is
     * removed or released. Returns [sha1 (of the id line; of the content for a file without one), lines, bytes,
     * bad_lines], null when it is gone, or false when a writer still holds it after a few short attempts (it stays
     * claimed and is taken again later; writers never wait for it).
     */
    private static function readFile(Connection $c, string $path, array &$agg, array &$held = []): array|null|false
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        // a writer that opened the file before the claim finishes its line within microseconds; a false return
        // without "would block" (some network file systems) is tolerated
        for ($try = 0; ; $try++) {
            $wouldBlock = 0;
            $ok = self::$lock !== null ? (self::$lock)($fh) : @flock($fh, LOCK_EX | LOCK_NB, $wouldBlock);
            if ($ok === 'busy') {
                $ok = false;
                $wouldBlock = 1;
            }
            if ($ok || !$wouldBlock) {
                break;
            }
            if ($try >= self::LOCK_TRIES) {
                @fclose($fh);

                return false;
            }
            usleep(self::LOCK_PAUSE_US);
        }
        $h = hash_init('sha1');
        $id = null;
        $lines = 0;
        $bad = 0;
        $bytes = 0;
        $services = self::services($c);
        $rest = '';
        while (!feof($fh)) {
            $chunk = @fread($fh, 1048576);
            if ($chunk === false || $chunk === '') {
                break;
            }
            if ($bytes === 0) {
                $id = Standby::idOf(substr($chunk, 0, (int)strpos($chunk, "\n")));
            }
            hash_update($h, $chunk);
            $bytes += strlen($chunk);
            $parts = explode("\n", $rest . $chunk);
            $rest = array_pop($parts);
            foreach ($parts as $line) {
                if ($line === '' || $line[0] === '#') {
                    continue;
                }
                if (!self::addRaw($agg, rtrim($line, "\r"), $services)) {
                    $bad++;
                    continue;
                }
                $lines++;
            }
        }
        $held[$path] = $fh;
        if ($rest !== '') {
            $bad++;   // incomplete last line
        }

        return ['sha1' => $id !== null ? sha1($id) : hash_final($h), 'lines' => $lines, 'bytes' => $bytes,
            'bad_lines' => $bad];
    }

    /**
     * Service names and types by id, and ids by lower-case name, read once per run with a direct query.
     */
    public static function services(Connection $c, bool $fresh = false): array
    {
        Names::useConnection($c);
        if (self::$services !== null && !$fresh) {
            return self::$services;
        }
        $byId = [];
        $byName = [];
        try {
            foreach ($c->table('service')->get(['id', 'name', 'type']) as $r) {
                $r = (array)$r;
                $id = Dims::int($r['id']);
                $byId[$id] = [(string)$r['name'], (string)$r['type']];
                $byName[strtolower((string)$r['name'])] = $id;
            }
        } catch (\Throwable $e) {
            // no service table (unusual): every name stays unresolved
        }

        return self::$services = ['id' => $byId, 'name' => $byName];
    }

    /**
     * Resolves the service of a line against the service table: names taken from the URL are kept only when they
     * name a service (else svc_id 0, no name, UNRESOLVED_SERVICE); tool names only when the service has that tool.
     */
    public static function resolve(array $l, array $services): array
    {
        $id = (int)$l['svc_id'];
        if ($id > 0) {
            if (isset($services['id'][$id])) {
                [$name, $type] = $services['id'][$id];
                $l['svc_name'] = $name;
                if ($l['svc_type'] === '' && $l['kind'] !== LineFormat::KIND_SCRIPT) {
                    $l['svc_type'] = $type;
                }
            } else {
                $l['svc_name'] = '';   // deleted service: the id is kept
            }
        } elseif ($l['svc_name'] !== '') {
            $nid = $services['name'][strtolower($l['svc_name'])] ?? 0;
            if ($nid > 0) {
                $l['svc_id'] = $nid;
                [$l['svc_name'], $l['svc_type']] = $services['id'][$nid];
            } else {
                $l['svc_name'] = '';
                $l['flags'] = (int)$l['flags'] | LineFormat::UNRESOLVED_SERVICE;
            }
        }
        if ($l['tool'] !== '') {
            $l['tool'] = Names::tool((int)$l['svc_id'], $l['tool']);
        }

        return $l;
    }

    // ---- aggregation (shared with the console sink) -----------------------------------------------------------

    /** @internal */
    public static function newAggregate(int $nodeId): array
    {
        return [
            'node' => $nodeId, 'buckets' => [], 'ids' => [], 'hops' => [], 'max_ts' => 0, 'hours' => [], 'dk' => [],
            'raw' => [], 'last_sig' => '', 'last_ids' => [],
        ];
    }

    /**
     * Adds one raw line (without newline); false when it is not a valid line. Name resolution, dimensions and their
     * key depend only on the dimension fields, so they are computed once per distinct set of those fields; other
     * lines with the same set only add their numbers.
     */
    private static function addRaw(array &$agg, string $line, array $services): bool
    {
        if (!LineFormat::valid($line)) {
            return false;
        }
        $p = explode("\t", $line);
        // fields without per-request numbers: kind .. role_id (2-14), admin .. outcome (16-20), flags (24)
        $sig = $p[2] . "\t" . $p[3] . "\t" . $p[4] . "\t" . $p[5] . "\t" . $p[6] . "\t" . $p[7] . "\t" . $p[8] . "\t" .
            $p[9] . "\t" . $p[10] . "\t" . $p[11] . "\t" . $p[12] . "\t" . $p[13] . "\t" . $p[14] . "\t" . $p[16] . "\t" .
            $p[17] . "\t" . $p[18] . "\t" . $p[19] . "\t" . $p[20] . "\t" . $p[24];
        $trace = $p[26];
        if ($trace !== '' || !isset($agg['raw'][$sig])) {
            // first line of this kind, or a line with a trace (rare): the general path
            $l = self::resolve(LineFormat::decode($line), $services);
            self::addLine($agg, $l);
            if ($trace === '') {
                $agg['raw'][$sig] = [
                    $agg['dk'][$agg['last_sig']],
                    $l['kind'],
                    (int)$l['status'],
                    $l['kind'] === LineFormat::KIND_ENTRY ? $agg['last_ids'] : [],
                ];
            }

            return true;
        }
        [[$dims, $dk], $kind, $status, $ids] = $agg['raw'][$sig];
        $ts = (int)$p[1];
        $hourTs = $ts - $ts % 3600;
        if (!isset($agg['hours'][$hourTs])) {
            self::addLine($agg, self::resolve(LineFormat::decode($line), $services));

            return true;
        }
        [$day, $hour] = $agg['hours'][$hourTs];
        if ($ts > $agg['max_ts']) {
            $agg['max_ts'] = $ts;
        }
        $m = Dims::measuresOf($kind, $status, (int)$p[21], (int)$p[25], (int)$p[22], (int)$p[23]);
        $k = $day . '|' . $hour . '|' . $dk;
        if (isset($agg['buckets'][$k])) {
            $b = &$agg['buckets'][$k];
            $b['n'] += $m['n'];
            $b['units'] += $m['units'];
            $b['bytes'] += $m['bytes'];
            $b['dur_ms'] += $m['dur_ms'];
            $b['slow'] += $m['slow'];
            $b['n_err'] += $m['n_err'];
            unset($b);
        } else {
            $agg['buckets'][$k] = ['day' => $day, 'hour' => $hour] + $dims + ['dims_key' => $dk] + $m;
        }
        foreach ($ids as $id) {
            $agg['ids'][$day . $id] = true;
        }
        if ($kind === LineFormat::KIND_ENTRY && ($u = (int)$p[15]) > 0) {
            $agg['ids'][$day . '|user|' . $u] = true;
        }

        return true;
    }

    /** @internal Adds one decoded, resolved line. */
    public static function addLine(array &$agg, array $l): void
    {
        $ts = (int)$l['ts'];
        $hourTs = $ts - $ts % 3600;
        if (!isset($agg['hours'][$hourTs])) {
            $agg['hours'][$hourTs] = [(int)gmdate('Ymd', $ts), (int)gmdate('G', $ts)];
            if ($agg['node'] > 0) {
                [$d, $h] = $agg['hours'][$hourTs];
                $agg['ids'][$d . '|node|' . $agg['node']] = true;
                $agg['ids'][$d . '|node_h|' . ($agg['node'] * 100 + $h)] = true;
            }
        }
        [$day, $hour] = $agg['hours'][$hourTs];
        // the dimensions and their key are computed once per distinct tuple of the run
        $sig = $l['kind'] . "\t" . $l['channel'] . "\t" . $l['origin'] . "\t" . $l['svc_id'] . "\t" . $l['svc_name'] .
            "\t" . $l['svc_type'] . "\t" . $l['verb'] . "\t" . $l['status'] . "\t" . $l['stop'] . "\t" . $l['cache'] .
            "\t" . $l['requestor'] . "\t" . $l['app_id'] . "\t" . $l['role_id'] . "\t" . $l['admin'] . "\t" .
            ($l['agent_id'] > 0 ? 1 : 0) . "\t" . $l['mcp_method'] . "\t" . $l['tool'] . "\t" . $l['outcome'] . "\t" .
            $l['flags'];
        if (!isset($agg['dk'][$sig])) {
            $dims = Dims::normalize(Dims::fromLine($l));
            $agg['dk'][$sig] = [$dims, md5(Canonical::encode($dims))];
        }
        $agg['last_sig'] = $sig;
        [$dims, $dk] = $agg['dk'][$sig];
        $m = Dims::lineMeasures($l);
        if ($ts > $agg['max_ts']) {
            $agg['max_ts'] = $ts;
        }
        $trace = $l['trace8'];
        $hopInner = $trace !== '' && $l['kind'] === LineFormat::KIND_INNER;
        if (!$hopInner) {
            $k = $day . '|' . $hour . '|' . $dk;
            if (isset($agg['buckets'][$k])) {
                $b = &$agg['buckets'][$k];
                $b['n'] += $m['n'];
                $b['units'] += $m['units'];
                $b['bytes'] += $m['bytes'];
                $b['dur_ms'] += $m['dur_ms'];
                $b['slow'] += $m['slow'];
                $b['n_err'] += $m['n_err'];
                unset($b);
            } else {
                $agg['buckets'][$k] = ['day' => $day, 'hour' => $hour] + $dims + ['dims_key' => $dk] + $m;
            }
        }
        if ($trace !== '' && preg_match('/^[0-9a-f]{8}$/', $trace)) {
            $role = $hopInner ? 'i' : 'e';
            if ($hopInner || $l['kind'] === LineFormat::KIND_ENTRY) {
                $k = $trace . '|' . $role . '|' . $day . '|' . $hour . '|' . $dk;
                if (isset($agg['hops'][$k])) {
                    $agg['hops'][$k] = Dims::add($agg['hops'][$k], $m);
                    $agg['hops'][$k]['ts'] = max($agg['hops'][$k]['ts'], $ts);
                } else {
                    $agg['hops'][$k] = [
                            'trace8'     => $trace,
                            'role'       => $role,
                            'ts'         => $ts,
                            'day'        => $day,
                            'hour'       => $hour,
                            'parent_svc' => (int)$l['parent_svc'],
                        ] + $dims + ['dims_key' => $dk] + $m;
                }
            }
        }
        $ids = [];
        if ($l['kind'] === LineFormat::KIND_ENTRY) {
            // ids that follow from the dimension fields (the user id does not)
            if ($l['app_id'] > 0) {
                $ids[] = '|app|' . $l['app_id'];
            }
            if ($l['role_id'] > 0) {
                $ids[] = '|role|' . $l['role_id'];
            }
            if ($l['agent_id'] > 0) {
                $ids[] = '|agent|' . $l['agent_id'];
            }
            if ($l['svc_id'] > 0) {
                if ($l['stop'] === 'service') {
                    $ids[] = '|service|' . $l['svc_id'];
                }
                $tool = $dims['tool'];
                if ($tool !== '' && $tool[0] !== '~') {
                    $ids[] = '|tool|' . self::toolRef((int)$l['svc_id'], $tool);
                }
            }
            foreach ($ids as $id) {
                $agg['ids'][$day . $id] = true;
            }
            if ($l['user_id'] > 0) {
                $agg['ids'][$day . '|user|' . $l['user_id']] = true;
            }
        }
        $agg['last_ids'] = $ids;
    }

    /** Numeric id of a (service, tool) pair for distinct counts. */
    public static function toolRef(int $serviceId, string $tool): int
    {
        return (int)hexdec(substr(sha1($serviceId . ':' . $tool), 0, 15));
    }

    private static function mergeAggregate(array $into, array $agg): array
    {
        foreach ($agg['buckets'] as $k => $r) {
            $into['buckets'][$k] = isset($into['buckets'][$k]) ? Dims::add($into['buckets'][$k], $r) : $r;
        }
        foreach ($agg['hops'] as $k => $r) {
            if (isset($into['hops'][$k])) {
                $ts = max($into['hops'][$k]['ts'], $r['ts']);
                $into['hops'][$k] = Dims::add($into['hops'][$k], $r);
                $into['hops'][$k]['ts'] = $ts;
            } else {
                $into['hops'][$k] = $r;
            }
        }
        $into['ids'] += $agg['ids'];
        $into['max_ts'] = max($into['max_ts'], $agg['max_ts']);

        return $into;
    }

    /**
     * One transaction: stat_segment rows (duplicates of already stored files are skipped), then the batch's buckets,
     * staged ids and hop rows under the batch's first segment id, then the node's last_seen.
     *
     * @param array $parts list of [path, base name, aggregate, meta]
     */
    private static function store(Connection $c, int $nodeId, array $parts, int $now, array &$rep): void
    {
        $n = ['duplicates' => 0, 'segments' => 0, 'lines' => 0, 'bad_lines' => 0];
        $c->transaction(function () use ($c, $nodeId, $parts, $now, &$n) {
            $names = array_map(fn($p) => $p[1], $parts);
            if (self::$beforeStore !== null) {
                (self::$beforeStore)($names);
            }
            $existing = [];
            foreach ($c->table('stat_segment')->where('node_id', $nodeId)->whereIn('name', $names)
                         ->get(['name', 'sha1']) as $r) {
                $r = (array)$r;
                $existing[$r['name'] . ':' . trim((string)$r['sha1'])] = true;
            }
            $existing += Pauses::givenUp($c);
            $agg = self::newAggregate($nodeId);
            $segId = 0;
            $stored = 0;
            $seen = [];
            foreach ($parts as [$path, $base, $a, $meta]) {
                $k = $base . ':' . $meta['sha1'];
                if (isset($existing[$k]) || isset($seen[$k])) {
                    // stored before: the row is kept as long as the file can still be found (see Rollup::prune())
                    $c->table('stat_segment')->where('node_id', $nodeId)->where('name', $base)
                        ->where('sha1', $meta['sha1'])->update(['ingested_at' => $now]);
                    $n['duplicates']++;
                    continue;
                }
                $seen[$k] = true;
                $id = (int)$c->table('stat_segment')->insertGetId([
                    'node_id'     => $nodeId,
                    'name'        => $base,
                    'sha1'        => $meta['sha1'],
                    'lines'       => $meta['lines'],
                    'bytes'       => $meta['bytes'],
                    'bad_lines'   => $meta['bad_lines'],
                    'batch_id'    => $segId,
                    'ingested_at' => $now,
                ]);
                if ($segId === 0) {
                    $segId = $id;
                    $c->table('stat_segment')->where('id', $id)->update(['batch_id' => $id]);
                }
                foreach (self::backup($base, $a) as $day => $requests) {
                    Pauses::addBackup($c, $day, $nodeId, $requests, $now);
                }
                $agg = self::mergeAggregate($agg, $a);
                $stored++;
                $n['segments']++;
                $n['lines'] += $meta['lines'];
                $n['bad_lines'] += $meta['bad_lines'];
            }
            if ($stored === 0) {
                return;
            }
            self::writeAggregate($c, $segId, $agg);
            if ($agg['max_ts'] > 0) {
                $c->table('stat_node')->where('id', $nodeId)->where('last_seen', '<', $agg['max_ts'])
                    ->update(['last_seen' => $agg['max_ts']]);
            }
        });
        foreach ($n as $k => $v) {
            $rep[$k] += $v;
        }
    }

    /**
     * Requests from outside per day in a file that was written to a second place because of trouble with the storage
     * (its part number tells, see Recorder::PARTS).
     */
    private static function backup(string $base, array $agg): array
    {
        $part = (int)substr((string)strrchr($base, '-'), 1);
        $out = [];
        $hold = $part >= Recorder::PART_HOLD && $part < Recorder::PART_HOLD + Recorder::PARTS[Recorder::PART_HOLD];
        if ($hold || ($part >= Recorder::PART_TEMP && $part < Recorder::PART_MEMORY)) {
            foreach ($agg['buckets'] as $r) {
                if ($r['kind'] === LineFormat::KIND_ENTRY && $r['origin'] === 'ext') {
                    $out[$r['day']] = ($out[$r['day']] ?? 0) + $r['n'];
                }
            }
        }

        return $out;
    }

    /** @internal Inserts an aggregate's buckets, staged ids and hop rows under one segment id. */
    public static function writeAggregate(Connection $c, int $segId, array $agg): void
    {
        $node = (int)$agg['node'];
        $rows = [];
        foreach ($agg['buckets'] as $r) {
            $rows[] = ['segment_id' => $segId, 'node_id' => $node] + $r;
        }
        Sql::insert($c, 'stat_bucket', $rows);
        $rows = [];
        foreach (array_keys($agg['ids']) as $k) {
            [$day, $kind, $ref] = explode('|', $k, 3);
            $rows[] = ['segment_id' => $segId, 'day' => (int)$day, 'kind' => $kind, 'ref_id' => (int)$ref];
        }
        Sql::insert($c, 'stat_bucket_ids', $rows);
        $rows = [];
        foreach ($agg['hops'] as $r) {
            $rows[] = ['segment_id' => $segId, 'node_id' => $node] + $r;
        }
        Sql::insert($c, 'stat_hop', $rows);
    }

    // ---- nodes ------------------------------------------------------------------------------------------------

    /**
     * stat_node id for a node key; inserts the row when missing. For this node, also refreshes its facts.
     */
    public static function nodeId(Connection $c, string $key, int $now, bool $self, ?int $skew = null): int
    {
        $facts = [];
        if ($self) {
            $f = NodeIdentity::facts();
            $facts = [
                'hostname'     => substr(NodeIdentity::hostname(), 0, 255),
                'version'      => substr(self::version(), 0, 32),
                'sapi'         => substr((string)$f['sapi'], 0, 24),
                'os_family'    => substr((string)$f['os'], 0, 16),
                'install'      => substr((string)$f['install'], 0, 32),
                'php'          => substr((string)$f['php'], 0, 16),
                'db_driver'    => substr(Sql::driver($c), 0, 16),
                'cpu_count'    => min(32767, (int)ceil((float)$f['cpus'])),
                'cpu_quota'    => $f['quota'],
                'mem_limit_mb' => (int)$f['mem_mb'] > 0 ? (int)$f['mem_mb'] : null,
                'storage_ok'   => self::storageOk() ? 1 : 0,
                'skew_s'       => (int)max(-2147483647, min(2147483647, (int)$skew)),
            ];
        }
        if (!$self && isset(self::$nodeIds[$key])) {
            return self::$nodeIds[$key];
        }
        $id = $c->table('stat_node')->where('node_key', $key)->value('id');
        if ($id === null) {
            try {
                $id = $c->table('stat_node')->insertGetId(['node_key' => $key, 'first_seen' => $now] + $facts);
            } catch (\Throwable $e) {
                if (!Sql::isDuplicate($e)) {
                    throw $e;
                }
                $id = $c->table('stat_node')->where('node_key', $key)->value('id');
            }
        } elseif ($facts !== []) {
            if (PHP_SAPI === 'cli') {
                // a console run (df:stats, the scheduler) keeps the server API, memory limit and install type the web
                // server reported
                unset($facts['sapi'], $facts['mem_limit_mb'], $facts['install']);
            }
            $c->table('stat_node')->where('id', $id)->update($facts);
        }

        return self::$nodeIds[$key] = (int)$id;
    }

    private static function bumpNode(Connection $c, int $nodeId, array $counters): void
    {
        $g = $c->getQueryGrammar();
        $set = [];
        foreach ($counters as $col => $n) {
            $set[$col] = $c->raw($g->wrap($col) . ' + ' . (int)$n);
        }
        $c->table('stat_node')->where('id', $nodeId)->update($set);
    }

    private static function version(): string
    {
        try {
            $v = config('app.version') ?: config('df.version');
            if (is_string($v) && $v !== '') {
                return $v;
            }
        } catch (\Throwable $e) {
        }

        return '';
    }

    /**
     * True when requests go to the storage: there is no hold. Without a private directory (then there are no holds),
     * when a segment root (configured or temporary) can be written.
     */
    public static function storageOk(): bool
    {
        if (Recorder::memory(false) !== null) {
            return Standby::hold() === null;
        }
        if (self::writableDir(Recorder::root())) {
            return true;
        }
        $t = SegmentWriter::usableTempRoot(false);
        if ($t !== null) {
            return self::writableDir($t);
        }

        // the private temp-dir root does not exist yet: it can be created where the temp directory can be written
        return SegmentWriter::tempRoot() !== '' && !@file_exists(SegmentWriter::tempRoot()) &&
            @is_writable(sys_get_temp_dir()) && self::hasSpace(sys_get_temp_dir());
    }

    /** Free bytes below which a buffer directory counts as not writable (its file system is full). */
    public const MIN_FREE_BYTES = 65536;

    /** Test hook: replaces disk_free_space() for writableDir(). */
    public static ?\Closure $freeSpace = null;

    /**
     * True when this process can write a node directory under $root: the root itself when it exists, else its nearest
     * existing parent (the writer creates the rest), and this node's directory when it exists; and its file system
     * has at least MIN_FREE_BYTES free (unknown free space counts as enough).
     */
    public static function writableDir(string $root): bool
    {
        $node = $root . DIRECTORY_SEPARATOR . NodeIdentity::key();
        if (@is_dir($node)) {
            $d = $node;
        } else {
            $d = $root;
            while (!@is_dir($d)) {
                $p = dirname($d);
                if ($p === $d) {
                    break;
                }
                $d = $p;
            }
            if (!@is_dir($d)) {
                return false;
            }
        }
        return is_writable($d) && self::hasSpace($d);
    }

    /** False when the file system of $dir has less than MIN_FREE_BYTES free; unknown free space counts as enough. */
    private static function hasSpace(string $dir): bool
    {
        $free = self::$freeSpace !== null ? (self::$freeSpace)($dir) : @disk_free_space($dir);

        return !is_numeric($free) || $free >= self::MIN_FREE_BYTES;
    }

    /** Shows other nodes that this one is alive although it has nothing to store (see siblings()). */
    private static function touchClaim(string $key, bool $noFiles): void
    {
        if ($noFiles) {
            return;
        }
        foreach (self::roots() as $root) {
            $dir = $root . DIRECTORY_SEPARATOR . $key;
            if (is_dir($dir)) {
                @touch($dir . DIRECTORY_SEPARATOR . self::CLAIM_FILE);
            }
        }
    }

    /**
     * True for a console run as root on a storage tree that belongs to another user: such a run must not leave
     * root-owned files that the web server cannot open later.
     */
    public static function noNewFiles(): bool
    {
        if (self::$noNewFiles !== null) {
            return self::$noNewFiles;
        }
        if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return false;
        }

        return Standby::owner()[0] !== 0;
    }

    /**
     * Continues this console process as the owner (user and group) of the storage tree when it runs as root on a tree
     * that belongs to another user (see noNewFiles()), as cron runs the scheduler in the Docker image. The run can then
     * create the files it needs (segments, journal, the sent copy of the licence report) with the web server's owner,
     * and send a due report itself instead of waiting for a web request. The change cannot be undone, so it is only
     * for a process started for one scheduled run (df:stats rollup --scheduled). The user needs an entry in the user
     * database (for its groups); otherwise, and where the POSIX functions are missing, the process stays as it is.
     * Returns true when the user was changed. Never throws.
     */
    public static function becomeStorageOwner(): bool
    {
        try {
            if (!self::noNewFiles()) {
                return false;
            }
            [$uid, $gid] = Standby::owner();
            if ($uid === 0) {
                return false;
            }
            $ok = self::$setUser !== null ? (bool)(self::$setUser)($uid, $gid) : self::setUser($uid, $gid);
            if ($ok) {
                self::$noNewFiles = null;
                Recorder::asUser(null);
                NodeFiles::reset();
            }

            return $ok;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Sets group, supplementary groups and user; back to group 0 when the user cannot be set. */
    private static function setUser(int $uid, int $gid): bool
    {
        if (!function_exists('posix_setuid') || !function_exists('posix_setgid') ||
            !function_exists('posix_initgroups') || !function_exists('posix_getpwuid')) {
            return false;
        }
        $pw = @posix_getpwuid($uid);
        if (!is_array($pw) || !isset($pw['name']) || !@posix_setgid($gid)) {
            return false;
        }
        if (!@posix_initgroups((string)$pw['name'], $gid) || !@posix_setuid($uid)) {
            @posix_initgroups('root', 0);
            @posix_setgid(0);

            return false;
        }

        return posix_geteuid() === $uid && posix_getegid() === $gid;
    }

    // ---- request-path triggers --------------------------------------------------------------------------------

    /**
     * Called by the recorder after a write that started a new segment, and once a minute while requests can only be
     * counted.
     *
     * On php-fpm and LiteSpeed, once the response has been sent: store closed segments and run the rollup, each with a
     * small budget, behind the node's run lock and backoff, with bounded database waits (see Sql). Elsewhere (IIS
     * php-cgi, Apache mod_php, the PHP built-in server) the client would wait for that work, so only a loopback tick
     * is sent; the tick request, the scheduled task, df:stats and administrator reads store the segments. With
     * DF_STATS_INLINE_FLUSH=never a tick is sent on every server API; with always the segments are stored here on every
     * server API, and where the client still waits the rollup and the licence report are left to a tick. A request
     * whose response was not sent the usual way (it ended with exit) does nothing.
     */
    public static function onSegmentCreated(string $file, int $now, bool $responseSent = true): void
    {
        try {
            $mode = Config::inlineFlush();
            $early = self::$early ?? NodeIdentity::finishesEarly();
            if ($mode === 'never' || (!$early && $mode !== 'always')) {
                Tick::spawn(substr($file, 0, 12));

                return;
            }
            if (!$responseSent) {
                return;
            }
            try {
                if (DB::connection()->transactionLevel() > 0) {
                    return;
                }
            } catch (\Throwable $e) {
            }
            // the budgets are checked between steps; the deadline also stops a slow database from adding up many
            // quick statements, so the worker is free again after a few seconds whatever the database does
            Sql::withDeadline(Sql::WEB_RUN_SECONDS, function () use ($now, $file, $early) {
                $rep = self::run(new Budget(500, 2097152), ['now' => $now]);
                if ($rep['stopped'] !== null && $rep['stopped'] !== 'budget' && $rep['stopped'] !== 'staging_full') {
                    return;
                }
                // a client still waits here (always, without early finish): the rollup and the licence report go to
                // the tick request, or, when no tick can be sent, the rollup runs here without the report
                if (!$early && Tick::spawn(substr($file, 0, 12))) {
                    return;
                }
                // the node's private directory keeps the next due time, so most minutes need no database connection
                Rollup::maybeRun(new Budget(2000), ['now' => $now, 'hint_dir' => NodeFiles::dir(), 'inline' => true,
                    'no_send' => !$early]);
            });
        } catch (\Throwable $e) {
            Guard::caught('inline', $e);
        } finally {
            Sql::purge();
        }
    }

    /** Testing / long-running worker hook. */
    public static function reset(): void
    {
        self::$nodeIds = [];
        self::$services = null;
        self::$noNewFiles = null;
        self::$afterClaim = null;
        self::$beforeStore = null;
        self::$early = null;
        self::$setUser = null;
        self::$lock = null;
        self::$freeSpace = null;
    }
}
