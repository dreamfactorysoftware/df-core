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

    /**
     * DreamFactory's X25519 public keys for licence reports (key id => base64): a report is sealed to the first one.
     * Kept for every key ever shipped by DreamFactory; a new key is added first.
     */
    public const REPORT_KEYS = ['df-stat-seal-2026-12' => 'C1RiSTTmXmK4H7GIyUUgZDjVs9Wr5GFIeHFe6MGOFiU='];

    /** DreamFactory's Ed25519 public keys for acknowledgements of licence reports (key id => base64). */
    public const ACK_KEYS = ['df-stat-ack-2026-12' => 'Fnsffic0uiW7pTgViJOsD8rzJNRUg6+R//NTGVa5ER8='];

    /** Test hooks: key id => base64 public key used instead of REPORT_KEYS and ACK_KEYS (null: the shipped keys). */
    public static ?array $testReportKeys = null;
    public static ?array $testAckKeys = null;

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

    /** Testing hook: the shipped report and acknowledgement keys apply again. */
    public static function resetKeys(): void
    {
        self::$testReportKeys = null;
        self::$testAckKeys = null;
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

    /** Always true: request statistics are always recorded (kept for packages that ask). */
    public static function enabled(): bool
    {
        return true;
    }

    /**
     * Accepted values of DF_STATS_ENVIRONMENT besides the canonical ones (compared without case, spaces, dashes and
     * underscores) => canonical value. dr and standby are production (only the alias says standby).
     */
    public const ENVIRONMENT_ALIASES = [
        'prod' => 'production', 'prd' => 'production', 'live' => 'production',
        'dr' => 'production', 'standby' => 'production',
        'nonprod' => 'non-production', 'dev' => 'non-production', 'development' => 'non-production',
        'test' => 'non-production', 'testing' => 'non-production', 'qa' => 'non-production', 'uat' => 'non-production',
        'sit' => 'non-production', 'staging' => 'non-production', 'stage' => 'non-production',
        'stg' => 'non-production', 'preprod' => 'non-production', 'sandbox' => 'non-production',
        'demo' => 'non-production', 'training' => 'non-production', 'trial' => 'non-production',
        'perf' => 'non-production', 'lab' => 'non-production', 'poc' => 'non-production',
    ];

    /** Declared environment of this node (canonical value; aliases are mapped, anything else is unspecified). */
    public static function environment(): string
    {
        return self::declaration()[0];
    }

    /**
     * The alias the declaration was given as ('' for a canonical value or no value, 'other' for a value that is not
     * recognised and therefore counts as unspecified). The value itself is never stored.
     */
    public static function environmentAlias(): string
    {
        return self::declaration()[1];
    }

    /**
     * [canonical value, alias] of a declared environment value (default: DF_STATS_ENVIRONMENT).
     *
     * @return array{0:string,1:string}
     */
    public static function declaration(?string $value = null): array
    {
        $raw = strtolower(trim($value ?? self::string('environment', self::DEFAULT_ENVIRONMENT)));
        if ($raw === '' || in_array($raw, self::ENVIRONMENTS, true)) {
            return [$raw === '' ? self::DEFAULT_ENVIRONMENT : $raw, ''];
        }
        $k = preg_replace('/[^a-z0-9]/', '', $raw);
        if ($k === 'nonproduction') {
            return ['non-production', ''];
        }
        if (isset(self::ENVIRONMENT_ALIASES[$k])) {
            return [self::ENVIRONMENT_ALIASES[$k], $k];
        }

        return [self::DEFAULT_ENVIRONMENT, 'other'];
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

    /** Limit of the buffered files on the storage and in the temp directory together, at least 64 (see Recorder). */
    public static function segmentCapMb(): int
    {
        return intdiv(Recorder::storageLimit(), 1048576);
    }

    public static function retentionDays(): int
    {
        return max(self::MIN_RETENTION_DAYS, self::int('retention_days', self::MIN_RETENTION_DAYS));
    }

    /** Outbound proxy for the licence report (DF_STATS_PROXY); empty means the standard proxy variables apply. */
    public static function checkinProxy(): string
    {
        return self::string('proxy', '');
    }

    /**
     * @return array<string,string> DreamFactory's report keys (REPORT_KEYS; never read from configuration, so a report
     *                              can only be sealed to DreamFactory)
     */
    public static function checkinKeys(): array
    {
        return self::$testReportKeys ?? self::REPORT_KEYS;
    }

    /** @return array<string,string> DreamFactory's acknowledgement keys (ACK_KEYS; never read from configuration) */
    public static function ackKeys(): array
    {
        return self::$testAckKeys ?? self::ACK_KEYS;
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
