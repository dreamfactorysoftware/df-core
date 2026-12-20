<?php

namespace DreamFactory\Core\Statistics;

/**
 * Appends recorded lines to the node's current segment file: <root>/<node_key>/<name>.seg.
 *
 * One fopen('ab') + non-blocking flock + fstat + fwrite + fclose per request. No database, cache store or network,
 * and no waiting.
 * Segment names are gmdate('YmdHi') of the time shifted by the node offset and floored to the segment period
 * (60 s where the SAPI finishes the response early, 300 s otherwise). A segment that reaches 4 MB continues in
 * <name>-1.seg ... <name>-15.seg. When the configured root cannot be written, a private directory under the system
 * temp directory is used instead (see usableTempRoot()). While the flusher's backlog marker (.full) exists, no new segment is started and each
 * request is counted in the "dropped" file instead (bounded, see countDrop()); at most once a minute such a request
 * also asks the caller to start flush work (DROPPED_FLUSH), which is what removes the marker once the backlog is back
 * under the cap.
 *
 * The append itself is Recorder::append() (the request path loads only the Recorder); this class holds the parts
 * used elsewhere and on rare paths.
 */
final class SegmentWriter
{
    public const FAILED = Recorder::FAILED;
    public const APPENDED = Recorder::APPENDED;
    public const CREATED = Recorder::CREATED;
    public const DROPPED = Recorder::DROPPED;
    /** Like DROPPED, and the backlog marker is old enough that the caller should start flush work (see appendIn). */
    public const DROPPED_FLUSH = Recorder::DROPPED_FLUSH;

    public const ROTATE_BYTES = Recorder::ROTATE_BYTES;
    public const MAX_PARTS = Recorder::MAX_PARTS;
    public const PERIOD_EARLY_FINISH = Recorder::PERIOD_EARLY_FINISH;
    public const PERIOD_OTHER = Recorder::PERIOD_OTHER;

    /** Name of the marker file the flusher writes when the node directory exceeds the backlog cap. */
    public const FULL_MARKER = Recorder::FULL_MARKER;
    /** File that counts requests not recorded (while the marker exists, or when nothing could be written). */
    public const DROPPED_FILE = Recorder::DROPPED_FILE;
    /** Size of the "dropped" file up to which every request adds one byte. */
    public const DROPPED_EXACT = 1048576;
    /** Size of the "dropped" file from which nothing more is added. */
    public const DROPPED_SATURATED = 2097152;
    /** Requests one byte "\1" stands for. */
    public const DROPPED_WEIGHT = 1024;

    /**
     * Test hooks: 'after_open' => fn(string $file) called between fopen and flock; 'lock' => fn($fh): bool|'busy'
     * replaces the non-blocking flock ('busy': another process holds the file); 'write' => fn($fh, string $lines):
     * int|false replaces fwrite; 'end' => fn($fh): int|false replaces the fwrite that ends a partial line. Null in
     * production.
     *
     * @var array<string,\Closure>|null
     */
    public static ?array $hooks = null;

    /**
     * @return array{0:int,1:string,2:string} [status, directory, segment file name]
     */
    public static function append(string $lines, int $now): array
    {
        return Recorder::append($lines, $now);
    }

    /** Segment base name (12 characters, YmdHi) for time $t. */
    public static function segmentName(int $t, int $offset, int $period): string
    {
        return Recorder::segmentName($t, $offset, $period);
    }

    public static function period(): int
    {
        return Recorder::period();
    }

    /** File roots in order of preference: the configured path, then a per-install directory under the temp dir. */
    public static function roots(): array
    {
        $t = self::usableTempRoot(false);

        return $t === null ? [Recorder::root()] : [Recorder::root(), $t];
    }

    /**
     * Path of the temp-dir root: private to this install and to the user the process runs as
     * (<temp>/df-stat-<install hash>-<user id>).
     */
    public static function tempRoot(): string
    {
        $uid = function_exists('posix_geteuid') ? '-' . posix_geteuid() : '';

        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'df-stat-' .
            substr(sha1(Recorder::basePath()), 0, 8) . $uid;
    }

    /**
     * The temp-dir root when it may be used, else null: a real directory (not a link) owned by this process's user
     * and closed to everyone else (mode 0700), created so when missing and $create is true. Never on Windows, where
     * the temp directory may be shared and these properties cannot be checked: lines that cannot be written to the
     * configured root are counted as dropped there.
     */
    public static function usableTempRoot(bool $create = true): ?string
    {
        if (Recorder::$windows) {
            return null;
        }
        $p = self::tempRoot();
        $st = @lstat($p);
        if ($st === false) {
            if (!$create) {
                return null;
            }
            // the process umask is left as it is, since every thread of a threaded server shares it: mkdir() can only
            // narrow 0700, and chmod() restores the owner's bits that a strict umask removed
            if (@mkdir($p, 0700)) {
                @chmod($p, 0700);
            }
            clearstatcache(true, $p);
            $st = @lstat($p);
            if ($st === false) {
                return null;
            }
        }
        if (($st['mode'] & 0170000) !== 0040000 || ($st['mode'] & 0077) !== 0) {
            return null;
        }
        if (function_exists('posix_geteuid') && $st['uid'] !== posix_geteuid()) {
            return null;
        }

        return $p;
    }

    /** Roots that may hold this node's files, in order of preference. */
    public static function usableRoots(): array
    {
        return self::roots();
    }

    /**
     * A request's lines could not be written anywhere: count one dropped request in the first node directory that
     * takes it (none when the file system refuses everything).
     */
    public static function countFailed(): void
    {
        try {
            $key = Recorder::nodeKey();
            foreach (self::usableRoots() as $root) {
                $dir = $root . DIRECTORY_SEPARATOR . $key;
                if (@is_dir($dir) && self::countDrop($dir, 1)) {
                    return;
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Adds $n dropped requests to the node directory's "dropped" file, which stays small: each byte "\0" counts one
     * request until the file reaches 1 MB, then one request in 1024 adds a byte "\1" that counts 1024, and from 2 MB
     * on nothing is added (the count is then a lower bound). Returns false when the file cannot be written.
     */
    public static function countDrop(string $dir, int $n = 1): bool
    {
        $file = $dir . DIRECTORY_SEPARATOR . self::DROPPED_FILE;
        clearstatcache(true, $file);
        $size = @filesize($file);
        $size = $size === false ? 0 : $size;
        if ($size >= self::DROPPED_SATURATED) {
            return true;
        }
        if ($size < self::DROPPED_EXACT) {
            $bytes = str_repeat("\0", min($n, self::DROPPED_EXACT - $size));
        } else {
            $bytes = '';
            for ($i = 0; $i < $n; $i++) {
                if (mt_rand(1, self::DROPPED_WEIGHT) === 1) {
                    $bytes .= "\1";
                }
            }
            if ($bytes === '') {
                return true;
            }
        }
        $existed = $size > 0 || @is_file($file);
        $ok = @file_put_contents($file, $bytes, FILE_APPEND) !== false;
        if ($ok && !$existed) {
            NodeFiles::giveToDirOwner($file);
        }

        return $ok;
    }

    /** Requests counted by the content of a "dropped" file (see countDrop()). */
    public static function droppedCount(string $content): int
    {
        return substr_count($content, "\0") + self::DROPPED_WEIGHT * substr_count($content, "\1");
    }

    /**
     * A new segment would start while the backlog marker exists: remove the empty file just opened (handle $fh,
     * locked or not) and count the request in the "dropped" file instead.
     *
     * @param resource $fh
     *
     * @return array{0:int,1:string,2:string}
     */
    public static function dropInstead($fh, string $dir, string $path, string $file, $locked = false): array
    {
        @unlink($path);
        if ($locked && Recorder::$windows) {
            @flock($fh, LOCK_UN);
        }
        @fclose($fh);
        if (!self::countDrop($dir, 1)) {
            return [self::FAILED, $dir, ''];
        }

        return [self::markerDue($dir) ? self::DROPPED_FLUSH : self::DROPPED, $dir, $file];
    }

    /**
     * True when the backlog marker was last touched a minute ago or more; touches it, so that across the workers of
     * a node about one dropped request per minute starts flush work.
     */
    private static function markerDue(string $dir): bool
    {
        $marker = $dir . DIRECTORY_SEPARATOR . self::FULL_MARKER;
        clearstatcache(true, $marker);
        $mt = @filemtime($marker);
        if ($mt === false || $mt > time() - self::PERIOD_EARLY_FINISH) {
            return false;
        }
        @touch($marker);

        return true;
    }
}
