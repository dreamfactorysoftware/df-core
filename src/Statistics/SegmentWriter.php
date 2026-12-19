<?php

namespace DreamFactory\Core\Statistics;

/**
 * Appends recorded lines to the node's current segment file: <root>/<node_key>/<name>.seg.
 *
 * One fopen('ab') + flock + fstat + fwrite + fclose per request. No database, cache store or network.
 * Segment names are gmdate('YmdHi') of the time shifted by the node offset and floored to the segment period
 * (60 s where the SAPI finishes the response early, 300 s otherwise). A segment that reaches 4 MB continues in
 * <name>-1.seg ... <name>-15.seg. When the configured root cannot be written, a directory under the system temp
 * directory is used instead. While the flusher's backlog marker (.full) exists, no new segment is started and each
 * request adds one byte to the "dropped" file instead; at most once a minute such a request also asks the caller to
 * start flush work (DROPPED_FLUSH), which is what removes the marker once the backlog is back under the cap.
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
    /** File that receives one byte per request not recorded while the marker exists. */
    public const DROPPED_FILE = Recorder::DROPPED_FILE;

    /**
     * Test hooks: 'after_open' => fn(string $file) called between fopen and flock; 'lock' => fn($fh): bool replaces
     * flock(LOCK_EX); 'write' => fn($fh, string $lines): int|false replaces fwrite. Null in production.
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
        return [Recorder::root(), self::tempRoot()];
    }

    public static function tempRoot(): string
    {
        return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'df-stat-' .
            substr(sha1(Recorder::basePath()), 0, 8);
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
        if ($locked && PHP_OS_FAMILY === 'Windows') {
            @flock($fh, LOCK_UN);
        }
        @fclose($fh);
        $ok = @file_put_contents($dir . DIRECTORY_SEPARATOR . self::DROPPED_FILE, "\0", FILE_APPEND);
        if ($ok === false) {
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
