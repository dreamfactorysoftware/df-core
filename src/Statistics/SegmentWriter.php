<?php

namespace DreamFactory\Core\Statistics;

/**
 * Appends recorded lines to the node's current segment file: <root>/<node_key>/<name>.seg.
 *
 * One fopen('ab') + non-blocking flock + fstat + fwrite + fclose per request. No database, cache store or network,
 * and no waiting.
 * Segment names are gmdate('YmdHi') of the time shifted by the node offset and floored to the segment period
 * (60 s where the SAPI finishes the response early, 300 s otherwise). A segment that reaches 4 MB continues in
 * <name>-1.seg ... <name>-15.seg. While the configured root is slow, full or does not answer, lines go to the node's
 * private directory in memory (<name>-50.seg ...), and when that is full too, to one under the system temp directory
 * (<name>-30.seg ...); see Recorder::append(). The flusher keeps every place within its limit (see Standby::fit()).
 *
 * The append itself is Recorder::append() (the request path loads only the Recorder); this class names the places for
 * the flusher and the commands.
 */
final class SegmentWriter
{
    public const FAILED = Recorder::FAILED;
    public const APPENDED = Recorder::APPENDED;
    public const CREATED = Recorder::CREATED;
    public const COUNTED = Recorder::COUNTED;

    public const ROTATE_BYTES = Recorder::ROTATE_BYTES;
    public const PERIOD_EARLY_FINISH = Recorder::PERIOD_EARLY_FINISH;
    public const PERIOD_OTHER = Recorder::PERIOD_OTHER;

    /**
     * Test hooks: 'after_open' => fn(string $file) called between fopen and flock; 'lock' => fn($fh): bool|'busy'
     * replaces the non-blocking flock ('busy': another process holds the file); 'write' => fn($fh, string $lines):
     * int|false replaces fwrite; 'end' => fn($fh): int|false replaces the fwrite that ends a partial line (2 bytes).
     * Null in production.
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

    /** Roots of files on disk in order of preference: the configured path, then the private temp directory. */
    public static function roots(): array
    {
        $t = self::usableTempRoot(false);

        return $t === null ? [Recorder::root()] : [Recorder::root(), $t];
    }

    /** Path of the private directory under the system temp directory (see Recorder::places()). */
    public static function tempRoot(): string
    {
        return (string)Recorder::places()[1];
    }

    /** The private temp directory when it may be used (see Recorder::isPrivate()), else null. */
    public static function usableTempRoot(bool $create = true): ?string
    {
        $p = Recorder::places()[1];

        return $p !== null && Recorder::isPrivate($p, $create) ? $p : null;
    }
}
