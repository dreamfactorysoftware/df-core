<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * The flusher's side of the second place (see Recorder::append()): access to the storage without waiting for one that
 * does not answer, moving files from memory to the storage, and keeping every place within its limit.
 *
 * Every access of request statistics to the storage outside the recorder goes through withStorage(), which takes the
 * second of the two locks kept in memory. So at most two processes of the node ever wait for a storage that hangs, one
 * recorder and one run of maintenance; everything else goes on with memory and the database.
 *
 * What is kept in memory for this: whether there is a hold and since when, the size of each place, and (for a console
 * run as root) the user the storage belongs to.
 */
final class Standby
{
    /** Seconds by which maintenance sets its lock file's time ahead, so a long run does not count as stuck. */
    public const LEAD = 600;
    /** Seconds after which maintenance tries the storage itself, because no request has. */
    public const PROBE_AFTER = 60;
    /** Sets of facts per file up to which compact() keeps the user. */
    public const MAX_SETS = 8000;
    /** Seconds one run spends on compacting. */
    public const FIT_SECONDS = 1.0;
    /** Seconds a node without a clean stop counts as not having recorded, when its end is not known. */
    public const RESTART_SECONDS = 300;
    /** Seconds between two updates of a node's sign of life. */
    public const BEAT_EVERY = 240;
    /**
     * stat_state row of a node's sign of life: beat:<node id> = {"t": time, "b": start of its memory, "c": clean stop},
     * during a hold and for Rollup::HOP_WAIT seconds after it also "h": its start and "e": its end (0 while it lasts).
     */
    public const BEAT = 'beat:';

    private static int $depth = 0;
    /** @var array<string,array{0:int,1:int}> file name => user and group, as last found */
    private static array $owner = [];

    /** Test hook replacing the look at the owner of a directory: fn(string $path): array{0:int,1:int}. */
    public static ?\Closure $stat = null;
    /** Whether the storage is part of the container (see ephemeral()); null: not looked at yet. Tests set it. */
    public static ?bool $ephemeral = null;
    /** Test hook: called between the steps of moving and compacting a file, with their name (may throw). */
    public static ?\Closure $step = null;

    // ---- access to the storage ------------------------------------------------------------------------------------

    /** The current hold (of the private directory $mem) as [start, reason], or null while requests go to the storage. */
    public static function hold(?string $mem = null): ?array
    {
        $mem ??= Recorder::memory(false);
        if ($mem === null) {
            return null;
        }
        $f = $mem . DIRECTORY_SEPARATOR . Recorder::HOLD_FILE;
        clearstatcache(true, $f);
        $t = @filemtime($f);
        if ($t === false) {
            return null;
        }
        $since = $mem . DIRECTORY_SEPARATOR . Recorder::SINCE_FILE;
        clearstatcache(true, $since);
        $reason = trim((string)@file_get_contents($f));

        return [(int)(@filemtime($since) ?: $t), $reason === '' ? 'unknown' : $reason];
    }

    /**
     * Runs $fn, which works on the storage, and returns its result. Returns $default without touching the storage
     * during a hold and while another run of maintenance is at it ($wait: console only, seconds to wait for that run).
     * Runs may be nested. Without a private directory there is no lock, and $fn runs.
     *
     * @template T
     * @param callable():T $fn
     * @return T|mixed
     */
    public static function withStorage(callable $fn, mixed $default = null, float $wait = 0.0): mixed
    {
        if (self::$depth > 0) {
            return $fn();
        }
        $mem = Recorder::memory();
        if ($mem !== null && !self::answers($mem)) {
            return $default;
        }
        $slot = $mem === null ? null : self::enter($mem, $wait);
        if ($slot === false) {
            return $default;
        }
        if ($slot !== null) {
            @touch($mem . DIRECTORY_SEPARATOR . Recorder::SLOT . '1', time() + self::LEAD);
        }
        self::$depth++;
        try {
            return $fn();
        } finally {
            self::$depth--;
            if ($slot !== null) {
                @touch($mem . DIRECTORY_SEPARATOR . Recorder::SLOT . '1');
                @flock($slot, LOCK_UN);
                @fclose($slot);
            }
        }
    }

    /** Takes the lock of maintenance; false when another process has it. */
    private static function enter(string $mem, float $wait = 0.0)
    {
        $p = $mem . DIRECTORY_SEPARATOR . Recorder::SLOT . '1';
        $until = microtime(true) + (PHP_SAPI === 'cli' ? $wait : 0.0);
        while (true) {
            $s = @fopen($p, 'c');
            if ($s === false) {
                return false;
            }
            if (@flock($s, LOCK_EX | LOCK_NB)) {
                return $s;
            }
            @fclose($s);
            if (microtime(true) >= $until) {
                return false;
            }
            usleep(100000);
        }
    }

    /**
     * False during a hold. Requests end a hold themselves (see Recorder::append()); when none has tried the storage
     * for PROBE_AFTER seconds, this tries it with a small file.
     */
    private static function answers(string $mem): bool
    {
        $f = $mem . DIRECTORY_SEPARATOR . Recorder::HOLD_FILE;
        clearstatcache(true, $f);
        $t = @filemtime($f);
        if ($t === false) {
            return true;
        }
        if (abs(time() - $t) < self::PROBE_AFTER) {
            return false;
        }
        @touch($f);
        $slot = self::enter($mem);
        if ($slot === false) {
            return false;
        }
        @touch($mem . DIRECTORY_SEPARATOR . Recorder::SLOT . '1');
        $t0 = hrtime(true);
        $dir = Recorder::root() . DIRECTORY_SEPARATOR . Recorder::nodeKey();
        if (!@is_dir($dir) && @mkdir($dir, 0775, true)) {
            NodeFiles::giveToDirOwner($dir);
        }
        $p = $dir . DIRECTORY_SEPARATOR . '.probe';
        $ok = @file_put_contents($p, str_repeat('.', 4096)) === 4096;
        @unlink($p);
        $ok = $ok && (hrtime(true) - $t0) / 1e9 < Recorder::$slow;
        if ($ok) {
            Recorder::endHold($mem);
        }
        @flock($slot, LOCK_UN);
        @fclose($slot);

        return $ok;
    }

    /**
     * User and group the buffer root belongs to, for a console run as root, which works with that user's files: [0, 0]
     * when it belongs to root or cannot be told. Looking at the storage can hang, so only the holder of a lock in
     * root's own private directory does it; the others use what it found last.
     *
     * @return array{0:int,1:int}
     */
    public static function owner(): array
    {
        return self::ownerOf(Recorder::root(), '.owner');
    }

    /** The same for the storage directory of the installation (log, journal and sent copies). */
    public static function installOwner(): array
    {
        return self::ownerOf(storage_path(), '.owner-storage');
    }

    private static function ownerOf(string $path, string $file): array
    {
        if (isset(self::$owner[$file])) {
            return self::$owner[$file];
        }
        $uid = Recorder::asUser(0);
        try {
            $mem = Recorder::memory();
        } finally {
            Recorder::asUser($uid);
        }
        $look = function () use ($path): array {
            if (self::$stat !== null) {
                return (self::$stat)($path);
            }
            $p = @fileowner($path) === false ? dirname($path) : $path;
            $uid = @fileowner($p);
            $gid = @filegroup($p);

            return is_int($uid) && is_int($gid) ? [$uid, $gid] : [0, 0];
        };
        $h = $mem === null ? false : @fopen($mem . DIRECTORY_SEPARATOR . $file, 'c+');
        if ($h === false) {
            return self::$owner[$file] = $look();
        }
        if (@flock($h, LOCK_EX | LOCK_NB)) {
            $o = $look();
            @ftruncate($h, 0);
            @rewind($h);
            @fwrite($h, $o[0] . ':' . $o[1]);
            @fflush($h);
            @flock($h, LOCK_UN);
        } else {
            $p = array_map('intval', explode(':', (string)@stream_get_contents($h)));
            $o = count($p) === 2 ? $p : [0, 0];
        }
        @fclose($h);

        return self::$owner[$file] = $o;
    }

    /**
     * True when the storage lives in the container's own file system (no volume): it goes away with the container, so
     * buffered requests are stored in the database every minute. Call it inside withStorage().
     */
    public static function ephemeral(): bool
    {
        if (self::$ephemeral === null) {
            $type = self::mountType((string)(@realpath(Recorder::root()) ?: Recorder::root()),
                (string)@file_get_contents('/proc/self/mountinfo'));
            self::$ephemeral = in_array($type, ['overlay', 'aufs', 'tmpfs'], true);
        }

        return self::$ephemeral;
    }

    /** File system type of the mount that holds $path, by the lines of /proc/self/mountinfo; '' when not known. */
    public static function mountType(string $path, string $mountinfo): string
    {
        $best = -1;
        $type = '';
        foreach (explode("\n", $mountinfo) as $l) {
            $p = explode(' ', $l);
            $sep = array_search('-', $p, true);
            if ($sep === false || !isset($p[4], $p[$sep + 1])) {
                continue;
            }
            $m = rtrim(stripcslashes($p[4]), '/');
            if (strlen($m) >= $best && ($m === '' || $path === $m || str_starts_with($path, $m . '/'))) {
                $best = strlen($m);
                $type = $p[$sep + 1];
            }
        }

        return $type;
    }

    // ---- files ----------------------------------------------------------------------------------------------------

    /** The id line of a segment file (without the line break), or null when its first line is not one. */
    public static function idOf(string $line): ?string
    {
        return preg_match('/^#[0-9a-f]{16}$/', $line) ? $line : null;
    }

    /**
     * What tells a segment file from every other one, as '<name>:<sha1>': the values its stat_segment row has once it
     * is stored (see Flusher::readFile()).
     */
    private static function identity(string $path, string $base): string
    {
        $id = self::head($path)[0] ?? null;

        return $base . ':' . ($id !== null ? sha1($id) : (string)@sha1_file($path));
    }

    /** The id line of the file at $path, and the step it was compacted to (0-2); null without an id line. */
    private static function head(string $path): ?array
    {
        $raw = @file_get_contents($path, false, null, 0, 32);
        $l = explode("\n", (string)$raw);
        if (count($l) < 2 || self::idOf($l[0]) === null) {
            return null;
        }

        return [$l[0], count($l) > 2 && preg_match('/^#c([12])$/', $l[1], $m) ? (int)$m[1] : 0];
    }

    /** Opens a claimed file and locks it: false when a writer still holds it, null when it is gone. */
    private static function lock(string $path)
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        for ($try = 0; $try < 5; $try++) {
            $wouldBlock = 0;
            if (@flock($fh, LOCK_EX | LOCK_NB, $wouldBlock) || !$wouldBlock) {
                return $fh;
            }
            usleep(20000);
        }
        @fclose($fh);

        return false;
    }

    /**
     * Moves closed files of node $key from memory to its directory $to on the storage, under the same names and ids;
     * $items are Flusher::candidates() of the directory in memory. A file of the same name and id on the storage is an
     * earlier attempt and is replaced; one with another id is left alone, and the file stays in memory for the next
     * run. Call it inside withStorage(). Returns the number of files moved.
     *
     * Before the copy gets its name, the file in memory is renamed to .mov: from then on it may be on the storage as
     * well. It is stored once all the same (both have the same id), and fit() never counts it as given up.
     */
    public static function move(array $items, string $to, int $now): int
    {
        $n = 0;
        if (!@is_dir($to) && @mkdir($to, 0775, true)) {
            NodeFiles::giveToDirOwner($to);
        }
        foreach ($items as [$path, $base]) {
            $p = Flusher::claim($path, $base, $now);
            $fh = $p === null ? null : self::lock($p);
            if (!$fh) {
                continue;
            }
            $size = (int)(@fstat($fh)['size'] ?? -1);
            if ($size === 18) {   // only an id line: a successor that nobody wrote to (see Flusher::startSuccessor())
                @unlink($p);
                @fclose($fh);
                continue;
            }
            $target = $to . DIRECTORY_SEPARATOR . $base . '.seg';
            $tmp = $to . DIRECTORY_SEPARATOR . '.move-' . bin2hex(random_bytes(4)) . '.tmp';
            $head = self::head($p);
            $ok = !@is_file($target) || ($head !== null && (self::head($target)[0] ?? null) === $head[0]);
            if ($ok) {
                $out = @fopen($tmp, 'xb');
                $ok = $out !== false && @stream_copy_to_stream($fh, $out) === $size;
                $ok = $out !== false && @fclose($out) && $ok;
                self::step('copied');
                if (Recorder::$windows) {   // an open file cannot be renamed or removed there
                    @flock($fh, LOCK_UN);
                    @fclose($fh);
                    $fh = null;
                }
                $mov = substr($p, 0, -4) . '.mov';
                if ($ok && ($p === $mov || @rename($p, $mov))) {
                    $p = $mov;
                    NodeFiles::giveToDirOwner($tmp);
                    $ok = @rename($tmp, $target);
                } else {
                    $ok = false;
                }
                if (!$ok) {
                    @unlink($tmp);
                }
                self::step('moved');
            }
            if ($ok) {
                @unlink($p);
                $n++;
            }
            if ($fh !== null) {
                @flock($fh, LOCK_UN);
                @fclose($fh);
            }
            if (!$ok && $head !== null && !@is_file($target)) {
                break;   // the storage does not take it: the rest waits too
            }
        }

        return $n;
    }

    /**
     * Keeps the buffered files of a place within $limit bytes: over half of it closed files are compacted, oldest
     * first, without changing any figure; over three quarters with fewer facts per request (see compact()); and what
     * is still over the limit is counted, noted as a gap with its number and period, and removed, oldest first. At
     * most FIT_SECONDS per run. Needs no database. $dirs is place => node directory; the sizes found are kept for the
     * recorder (see Recorder::used()).
     */
    public static function fit(string $mem, array $dirs, string $key, int $limit, int $now): void
    {
        $used = [];
        $files = [];
        $offset = hexdec(substr($key, 0, 4)) % 60;
        foreach ($dirs as $place => $dir) {
            $used[$place] = 0;
            foreach (@scandir($dir) ?: [] as $f) {
                if (!preg_match('/^(\d{12})(-\d{1,2})?\.(?:(seg)|\d+-[0-9a-f]{4}\.(?:ing|mov)|\d+\.(?:bad|stale))$/',
                    $f, $m)) {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $f;
                $size = @is_link($path) || !@is_file($path) ? 0 : (int)@filesize($path);
                $used[$place] += $size;
                $start = (int)(Flusher::nameTime($m[1]) ?? 0) + $offset;
                if ($size > 0 && (!isset($m[3]) || $start + SegmentWriter::period() + Flusher::GRACE <= $now)) {
                    $files[] = [$start, $path, $m[1] . ($m[2] ?? ''), $size, $place, null];
                }
            }
        }
        $total = array_sum($used);
        if ($total > $limit / 2) {
            usort($files, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $end = microtime(true) + self::FIT_SECONDS;
            foreach ([1 => $limit / 2, 2 => $limit * 3 / 4] as $level => $target) {
                foreach ($files as &$f) {
                    if ($total <= $target || microtime(true) > $end) {
                        break;
                    }
                    $f[5] ??= preg_match('/\.(?:seg|ing|mov)$/', $f[1]) ? (self::head($f[1])[1] ?? 9) : 9;
                    if ($f[5] >= $level) {
                        continue;
                    }
                    $new = self::compact($f[1], $f[2], $level, $now);
                    if ($new !== null) {
                        [$f[1], $size, $f[5]] = $new;
                        $total += $size - $f[3];
                        $used[$f[4]] += $size - $f[3];
                        $f[3] = $size;
                    }
                }
                unset($f);
            }
            // only when compacting is through: the number of requests is given up last
            if (microtime(true) <= $end) {
                foreach ($files as $f) {
                    if ($total <= $limit || microtime(true) > $end + self::FIT_SECONDS) {
                        break;
                    }
                    if (!str_ends_with($f[1], '.mov') && self::giveUp($f[1], 'backlog', $f[0])) {
                        $total -= $f[3];
                        $used[$f[4]] -= $f[3];
                    }
                }
            }
        }
        foreach ($used as $place => $bytes) {
            Recorder::keepUsed($mem, $place, max(0, $bytes));
        }
    }

    /**
     * Counts what the file at $path holds, notes it as a gap and removes it. $start is the time its name stands for,
     * used when no line can be read. False when another run has the file or the gap could not be noted: the file then
     * stays.
     *
     * The file is renamed to .lost first, so it is not stored from now on; when this is interrupted, a later run finds
     * it and notes the gap again under the same id, which counts once. A file that was stored, but not removed, before
     * is no gap: the note is dropped when the database is asked (see Pauses::fold()).
     */
    public static function giveUp(string $path, string $reason, int $start): bool
    {
        $fh = self::lock($path);
        if (!$fh) {
            return false;
        }
        $base = explode('.', basename($path))[0];
        $lost = dirname($path) . DIRECTORY_SEPARATOR . $base . '.lost';
        if (Recorder::$windows) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
            $fh = null;
        }
        $ok = $path === $lost || (!@file_exists($lost) && @rename($path, $lost));
        if ($ok) {
            self::step('lost');
            [$n, $other, $from, $to] = self::count($lost);
            $known = $n + $other > 0;
            $size = (int)@filesize($lost);
            $id = self::identity($lost, $base);
            $ok = $size === 0 || Pauses::noteGap($reason, $known ? $from : $start,
                $known ? $to : $start + SegmentWriter::period(), $known ? $n : null, $other, $id);
            self::step('noted');
            if ($ok) {
                @unlink($lost);
            } elseif ($path !== $lost) {
                @rename($lost, $path);
            }
        }
        if ($fh !== null) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }

        return $ok;
    }

    /** [requests from outside, other entries, first time, last time] of a segment file. */
    public static function count(string $path): array
    {
        $r = [0, 0, PHP_INT_MAX, 0];
        $fh = @fopen($path, 'rb');
        while ($fh !== false && ($line = @fgets($fh)) !== false) {
            $line = rtrim($line, "\r\n");
            if (LineFormat::valid($line)) {
                $p = explode("\t", $line);
                $r[$p[2] === LineFormat::KIND_ENTRY && $p[4] === 'ext' ? 0 : 1] += (int)$p[21];
                $r[2] = min($r[2], (int)$p[1]);
                $r[3] = max($r[3], (int)$p[1]);
            }
        }
        if ($fh !== false) {
            @fclose($fh);
        }

        return $r;
    }

    /**
     * Rewrites a closed file with one line per set of facts, using the line's count, under the same name and id.
     *
     * Step 1 keeps every fact, the hour and whether requests were slow, so the rows stored from the file are the same.
     * A file with more than MAX_SETS sets loses the user. Step 2 keeps what counting needs: kind, channel, origin,
     * service, app, status (its class; 401, 403 and 429 exactly), where the request stopped, cache, admin, MCP method,
     * outcome, agent class, and the sums of requests, bytes and duration. Lines that lose facts are flagged
     * FALLBACK_SAMPLED, so the report says how many. Lines with a trace id stay single, because a request and the calls
     * it made are paired by it later; only in step 2, calls whose request is in the same file are counted as its calls
     * here and lose it. The request keeps it for calls in other files.
     *
     * The file is claimed first and stays locked until its replacement has its name: there is always exactly one
     * version. Returns [path, size, step], or null when nothing was changed; $path is the file's name in both cases.
     */
    public static function compact(string &$path, string $base, int $level, int $now): ?array
    {
        if (str_ends_with($path, '.seg')) {
            $claimed = Flusher::claim($path, $base, $now);
            if ($claimed === null) {
                return null;
            }
            $path = $claimed;
            self::step('claimed');
        }
        $fh = self::lock($path);
        if (!$fh) {
            return null;
        }
        $head = self::head($path);
        $tmp = dirname($path) . DIRECTORY_SEPARATOR . '.fold-' . bin2hex(random_bytes(4)) . '.tmp';
        $done = null;
        if ($head !== null) {
            // each attempt gives up a little more, until the sets of facts fit in memory
            foreach ([[1, true, true], [1, false, true], [2, false, true], [2, false, false]] as [$l, $users, $names]) {
                if ($l < $level) {
                    continue;
                }
                $r = self::rewrite($fh, $tmp, $head[0], $l, $users, $names);
                if ($r !== null) {
                    $done = $r ? $l : null;
                    break;
                }
            }
        }
        if ($done !== null) {
            clearstatcache(true, $tmp);
            $size = (int)@filesize($tmp);
            NodeFiles::giveToDirOwner($tmp);
            self::step('compacted');
            if (Recorder::$windows) {
                @flock($fh, LOCK_UN);
                @fclose($fh);
                $fh = null;
            }
            $done = @rename($tmp, $path) ? [$path, $size, $done] : null;
        }
        if ($done === null) {
            @unlink($tmp);
        }
        if ($fh !== null) {
            @flock($fh, LOCK_UN);
            @fclose($fh);
        }

        return $done;
    }

    /** One attempt of compact(): true when $tmp is complete, false when it could not be written, null: too many sets. */
    private static function rewrite($fh, string $tmp, string $id, int $level, bool $users, bool $names): ?bool
    {
        $pairs = $level === 2 ? self::pairs($fh) : [];
        $out = @fopen($tmp, 'wb');
        if ($out === false) {
            return false;
        }
        $ok = true;
        $write = function (string $s) use ($out, &$ok) {
            $ok = $ok && @fwrite($out, $s) === strlen($s);
        };
        $write($id . "\n#c" . $level . "\n");
        $sets = [];
        @rewind($fh);
        while ($ok && ($line = @fgets($fh)) !== false) {
            if ($line === "\n" || $line[0] === '#') {
                continue;
            }
            $raw = rtrim($line, "\r\n");
            if (!str_ends_with($line, "\n")) {
                $raw .= '#';   // an incomplete last line stays a bad line
            }
            if (!LineFormat::valid($raw)) {
                $write($raw . "\n");
                continue;
            }
            $p = explode("\t", $raw);
            if ($level === 1 && $p[26] !== '') {
                $write($raw . "\n");
                continue;
            }
            $m = [(int)$p[1], (int)$p[21], (int)$p[22], (int)$p[23], (int)$p[25]];
            $split = '';
            if ($level === 1) {
                $split = $m[3] >= Dims::SLOW_MS * max(1, $m[1]) ? 's' : 'f';
                if (!$users && (int)$p[15] > 0) {
                    $p[15] = '0';
                    $p[24] = (string)((int)$p[24] | LineFormat::FALLBACK_SAMPLED);
                }
            } else {
                $p = self::reduce($p, $p[2] === LineFormat::KIND_INNER && isset($pairs[$p[26]]), $names);
            }
            $p[1] = intdiv($m[0], 3600) . $split;
            $p[21] = $p[22] = $p[23] = $p[25] = '';
            $k = implode("\t", $p);
            if (!isset($sets[$k])) {
                if (count($sets) >= self::MAX_SETS && $names) {
                    @fclose($out);

                    return null;
                }
                $sets[$k] = $m;
                continue;
            }
            $s = &$sets[$k];
            $s[0] = max($s[0], $m[0]);
            for ($i = 1; $i < 5; $i++) {
                $s[$i] += $m[$i];
            }
            unset($s);
        }
        foreach ($sets as $k => $m) {
            $p = explode("\t", $k);
            [$p[1], $p[21], $p[22], $p[23], $p[25]] = $m;
            $write(implode("\t", $p) . "\n");
        }

        return @fclose($out) && $ok;
    }

    /** The fields of a line that step 2 keeps (see compact()). */
    private static function reduce(array $p, bool $paired, bool $names): array
    {
        $status = (int)$p[9];
        $p[8] = $p[8] === '' ? '' : '*';
        $p[9] = (string)(in_array($status, [401, 403, 429], true) ? $status : Dims::statusClass($status));
        $p[14] = $p[15] = $p[17] = '0';
        $p[19] = '';
        $flags = ((int)$p[24] & ~(LineFormat::HOST_MASK | LineFormat::CLIENT_MASK)) | LineFormat::FALLBACK_SAMPLED;
        if ($p[26] === '' || $paired) {
            $p[26] = '';
            $p[27] = '0';
        }
        if (!$names && (int)$p[5] === 0) {
            // names from the URL that belong to no known service can be of any number
            $p[6] = '';
            $flags |= LineFormat::UNRESOLVED_SERVICE;
        }
        $p[24] = (string)$flags;

        return $p;
    }

    /**
     * Trace ids whose request and internal calls are both in the file, with no more calls than the rollup would keep
     * as internal anyway (see Rollup::reconcileHops()).
     */
    private static function pairs($fh): array
    {
        $t = [];
        @rewind($fh);
        while (($line = @fgets($fh)) !== false) {
            $p = explode("\t", rtrim($line, "\r\n"));
            if (count($p) === LineFormat::FIELD_COUNT && $p[26] !== '') {
                $t[$p[26]] ??= [0, 0];
                if ($p[2] === LineFormat::KIND_ENTRY) {
                    $t[$p[26]][0] += max(1, (int)$p[25]);
                } elseif ($p[2] === LineFormat::KIND_INNER) {
                    $t[$p[26]][1] += (int)$p[21];
                }
            }
        }

        return array_filter($t, fn($v) => $v[0] > 0 && $v[1] > 0 &&
            $v[1] <= max(Rollup::HOP_MIN_ALLOWANCE, Rollup::HOP_UNITS_FACTOR * $v[0]));
    }

    private static function step(string $name): void
    {
        if (self::$step !== null) {
            (self::$step)($name);
        }
    }

    /** True when buffered files take more than half of the limit of their place, as last measured. */
    public static function halfFull(): bool
    {
        $mem = Recorder::memory(false);

        return $mem !== null && (Recorder::used($mem, Recorder::PART_MEMORY) > Recorder::memoryLimit($mem) / 2 ||
            Recorder::used($mem, Recorder::PART_STORAGE) + Recorder::used($mem, Recorder::PART_TEMP) >
            Recorder::storageLimit() / 2);
    }

    // ---- gap marker -----------------------------------------------------------------------------------------------

    /**
     * Takes the gap marker in $mem out of use when it has counted something, once the next one exists; processes that
     * have it open finish within microseconds, so it is stored by the next run or after a short wait (see
     * Pauses::fold()). While there is no room for the next one, it stays and goes on counting.
     */
    public static function takeMarker(string $mem): bool
    {
        $f = $mem . DIRECTORY_SEPARATOR . Recorder::GAP_FILE;
        $size = 16 * Recorder::GAP_CELLS;
        $raw = @file_get_contents($f);
        if ($raw === false || trim($raw, "\0") === '') {
            return false;
        }
        clearstatcache(true, $f);
        $linked = (int)(@stat($f)['nlink'] ?? 1) > 1;   // an earlier attempt stopped half way
        $new = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($new, str_repeat("\0", $size)) !== $size) {
            @unlink($new);

            return false;
        }
        NodeFiles::giveToDirOwner($new);
        $taken = $f . '.' . bin2hex(random_bytes(4)) . '.ing';
        // with a second name the marker is replaced in one step, so there is one at every moment
        if (!$linked && !(function_exists('link') && @link($f, $taken)) && !@rename($f, $taken)) {
            @unlink($new);

            return false;
        }

        return @rename($new, $f);
    }

    // ---- sign of life ---------------------------------------------------------------------------------------------

    /**
     * Keeps this node's sign of life, and counts a restart when its memory began after the last one without a clean
     * stop in between: what was only in memory then may be missing. A clean stop is a run of df:stats flush --all with
     * nothing after it. Memory that only moved to the node's other private directory (see Recorder::memory()) while
     * the earlier one is still there is no restart: nothing of it is missing.
     *
     * The sign of life also says when a hold began and ended, at once when that changes: what the node wrote to the
     * storage shortly before and during a hold is stored only after it, so the rollup waits with pairing internal calls
     * and their request (see heldSince()).
     */
    public static function beat(Connection $c, int $nodeId, int $now, bool $clean): void
    {
        $mem = Recorder::memory();
        if ($mem === null) {
            return;
        }
        $f = $mem . DIRECTORY_SEPARATOR . '.beat';
        clearstatcache(true, $f);
        $t = @filemtime($f);
        $hold = self::hold($mem);
        $mark = $hold === null ? '' : 'h' . $hold[0];
        $was = (string)@file_get_contents($f);
        if (!$clean && $t !== false && $now - $t < self::BEAT_EVERY && $was !== 'clean' && $was === $mark) {
            return;
        }
        $born = (int)(@filemtime($mem . DIRECTORY_SEPARATOR . Recorder::BORN_FILE) ?: 0);
        $c->transaction(function (Connection $c) use ($nodeId, $now, $clean, $born, $mem, $hold) {
            $v = json_decode((string)Sql::state($c, self::BEAT . $nodeId), true);
            $v = is_array($v) ? $v : null;
            if ($v !== null && Dims::int($v['b'] ?? 0) !== $born && empty($v['c']) &&
                !self::stillThere(Dims::int($v['b'] ?? 0), $mem)) {
                $last = Dims::int($v['t'] ?? 0);
                Pauses::addRestart($c, Sql::day($last), $nodeId, max(1, min(self::RESTART_SECONDS, $born - $last)), $now);
            }
            $row = ['t' => $now, 'b' => $born, 'c' => $clean ? 1 : 0];
            // an earlier hold stays in the row until HOP_WAIT after its end; one that ended since the last beat ends now
            $h = Dims::int($v['h'] ?? 0);
            $e = Dims::int($v['e'] ?? 0);
            $keep = $h > 0 && ($e === 0 || $e > $now - Rollup::HOP_WAIT);
            if ($hold !== null) {
                $row['h'] = $keep ? min($h, $hold[0]) : $hold[0];
                $row['e'] = 0;
            } elseif ($keep) {
                $row['h'] = $h;
                $row['e'] = $e > 0 ? $e : $now;
            }
            Sql::setState($c, self::BEAT . $nodeId, json_encode($row), $now);
        });
        @file_put_contents($f, $clean ? 'clean' : $mark);
        @touch($f, $now);
        NodeFiles::giveToDirOwner($f);
    }

    /**
     * Start of the earliest hold of any node that is still on or ended less than Rollup::HOP_WAIT ago, by the signs of
     * life of the last Rollup::HOP_CEILING seconds; null when there is none.
     */
    public static function heldSince(Connection $c, int $now): ?int
    {
        $from = null;
        foreach ($c->table('stat_state')->where('name', 'like', self::BEAT . '%')->pluck('value') as $v) {
            $v = json_decode((string)$v, true);
            if (!is_array($v)) {
                continue;
            }
            $h = Dims::int($v['h'] ?? 0);
            $e = Dims::int($v['e'] ?? 0);
            if ($h > 0 && ($e === 0 || $e > $now - Rollup::HOP_WAIT) &&
                Dims::int($v['t'] ?? 0) > $now - Rollup::HOP_CEILING) {
                $from = $from === null ? $h : min($from, $h);
            }
        }

        return $from;
    }

    /** True when another private directory of this node than $mem, begun at $born, is still there. */
    private static function stillThere(int $born, string $mem): bool
    {
        foreach (Recorder::places() as $root) {
            $dir = $root === null ? null : $root . DIRECTORY_SEPARATOR . Recorder::nodeKey();
            if ($dir !== null && $dir !== $mem) {
                $f = $dir . DIRECTORY_SEPARATOR . Recorder::BORN_FILE;
                clearstatcache(true, $f);
                if ((int)(@filemtime($f) ?: -1) === $born) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * True when the sign of life is due although there is nothing to store, a clean stop was noted and work goes on, or
     * a hold began or ended since it was last given.
     */
    public static function beatDue(string $mem, int $now): bool
    {
        $f = $mem . DIRECTORY_SEPARATOR . '.beat';
        clearstatcache(true, $f);
        $t = @filemtime($f);
        $was = (string)@file_get_contents($f);
        $hold = self::hold($mem);

        return $t === false || $now - $t >= 3600 || $was === 'clean' || $was !== ($hold === null ? '' : 'h' . $hold[0]);
    }

    /** The memory of node $nodeId was taken over and stored: nothing of it is missing. */
    public static function settled(Connection $c, int $nodeId): void
    {
        $c->table('stat_state')->where('name', self::BEAT . $nodeId)->delete();
    }

    /**
     * Nodes that gave their last sign of life on $day or before and have been gone since: [number without a clean stop,
     * names of the state rows of all of them].
     *
     * @return array{0:int,1:array}
     */
    public static function lost(Connection $c, int $day, int $now): array
    {
        $n = 0;
        $names = [];
        foreach ($c->table('stat_state')->where('name', 'like', self::BEAT . '%')->get(['name', 'value']) as $r) {
            $r = (array)$r;
            $v = (array)json_decode((string)$r['value'], true);
            $t = Dims::int($v['t'] ?? 0);
            if (Sql::day($t) <= $day && $t < $now - Flusher::ADOPT_IDLE) {
                $names[] = (string)$r['name'];
                $n += empty($v['c']) ? 1 : 0;
            }
        }

        return [$n, $names];
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$depth = 0;
        self::$owner = [];
        self::$ephemeral = null;
        self::$stat = null;
        self::$step = null;
    }
}
