<?php

namespace DreamFactory\Core\Statistics;

/**
 * Typed accessors for config('df.stats.*').
 *
 * Every accessor carries the same literal default as config/df.php, so an install whose configuration was cached
 * before the 'stats' block existed behaves exactly like a fresh one.
 */
final class Config
{
    public const DEFAULT_ENVIRONMENT = 'unspecified';
    public const ENVIRONMENTS = ['production', 'non-production', 'unspecified'];
    public const INLINE_FLUSH = ['auto', 'always', 'never'];
    public const MIN_RETENTION_DAYS = 400;

    /** The df.stats block is read once per process (per request on php-fpm) and kept by Recorder. */
    public static function get(string $key, mixed $default = null): mixed
    {
        $v = Recorder::cfg();
        foreach (explode('.', $key) as $part) {
            if (!is_array($v) || !array_key_exists($part, $v)) {
                return $default;
            }
            $v = $v[$part];
        }

        return $v ?? $default;
    }

    /** Forget the values read so far (after a configuration change in tests or long-running workers). */
    public static function reset(): void
    {
        Recorder::forgetConfig();
    }

    public static function bool(string $key, bool $default): bool
    {
        return Recorder::toBool(self::get($key, $default), $default);
    }

    public static function string(string $key, string $default): string
    {
        $v = self::get($key, $default);

        return is_scalar($v) ? trim((string)$v) : $default;
    }

    public static function int(string $key, int $default): int
    {
        $v = self::get($key, $default);

        return is_numeric($v) ? (int)$v : $default;
    }

    public static function enabled(): bool
    {
        return Recorder::enabled();
    }

    public static function environment(): string
    {
        $v = strtolower(self::string('environment', self::DEFAULT_ENVIRONMENT));

        return in_array($v, self::ENVIRONMENTS, true) ? $v : self::DEFAULT_ENVIRONMENT;
    }

    /** Segment buffer root (without the node directory). */
    public static function path(): string
    {
        return Recorder::root();
    }

    public static function journal(): bool
    {
        return self::bool('journal', true);
    }

    public static function journalPath(): string
    {
        return self::resolveDir(self::string('journal_path', ''), 'framework/stats-journal');
    }

    /** 'auto', 'always' or 'never'. */
    public static function inlineFlush(): string
    {
        $v = strtolower(self::string('inline_flush', 'auto'));

        return in_array($v, self::INLINE_FLUSH, true) ? $v : 'auto';
    }

    public static function internalBaseUrl(): string
    {
        return self::string('internal_base_url', '');
    }

    public static function segmentCapMb(): int
    {
        return max(1, self::int('segment_cap_mb', 64));
    }

    public static function retentionDays(): int
    {
        return max(self::MIN_RETENTION_DAYS, self::int('retention_days', self::MIN_RETENTION_DAYS));
    }

    public static function checkinEnabled(): bool
    {
        return self::bool('checkin.enabled', false);
    }

    public static function checkinUrl(): string
    {
        return self::string('checkin.url', '');
    }

    public static function checkinProxy(): string
    {
        return self::string('checkin.proxy', '');
    }

    /** @return array<string,string> */
    public static function checkinKeys(): array
    {
        $v = self::get('checkin.keys', []);

        return is_array($v) ? $v : [];
    }

    /** @return array<string,string> */
    public static function ackKeys(): array
    {
        $v = self::get('checkin.ack_keys', []);

        return is_array($v) ? $v : [];
    }

    /**
     * Absolute values (/x, C:\x, C:/x, \\server\share) are used as they are; any other non-empty value is resolved
     * against the install root; an empty value means storage/<fallback>. Trailing separators are removed.
     */
    public static function resolveDir(string $value, string $storageRelative): string
    {
        return Recorder::resolveDir($value, $storageRelative);
    }
}
