<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Support\Facades\Log;

/**
 * The boundary every statistics entry point runs behind: whatever goes wrong inside (an exception, an error, a
 * class or method missing after a partial upgrade) is caught, counted and logged at most once per kind per node and
 * hour, and the caller continues as if statistics did not exist.
 */
final class Guard
{
    /** Seconds between two log lines of the same kind on one node. */
    public const LOG_PERIOD = 3600;

    /** Failures caught in this process, by entry point. */
    public static array $caught = [];

    /** @var array<string,int> kind => time of the last log line written by this process */
    private static array $logged = [];

    /** Test hook: receives (string $message) instead of the application log. */
    public static ?\Closure $logger = null;

    /**
     * Runs $fn and returns its result; on any failure returns $default.
     *
     * @template T
     * @param callable():T $fn
     * @return T|mixed
     */
    public static function run(string $where, callable $fn, mixed $default = null): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            self::caught($where, $e);

            return $default;
        }
    }

    /** Counts a failure caught at entry point $where and logs it (throttled). Never throws. */
    public static function caught(string $where, \Throwable $e): void
    {
        try {
            self::$caught[$where] = (self::$caught[$where] ?? 0) + 1;
            self::log('error-' . $where, 'Request statistics: ' . $where . ' stopped: ' . self::describe($e) .
                '. Requests are not affected.');
        } catch (\Throwable $e2) {
        }
    }

    /** Short, single-line description of an error (class and the start of its message). */
    public static function describe(\Throwable $e): string
    {
        $m = preg_replace('/\s+/', ' ', $e->getMessage());

        return (new \ReflectionClass($e))->getShortName() . ': ' . substr((string)$m, 0, 200);
    }

    /**
     * Writes $message to the application log as a warning, at most once per $kind per node and LOG_PERIOD. The
     * throttle is a marker file in the node directory; a web request without a usable node directory does not log
     * (it could not keep the throttle). Never throws.
     */
    public static function log(string $kind, string $message, ?int $now = null): void
    {
        try {
            $now ??= time();
            if (isset(self::$logged[$kind]) && self::$logged[$kind] > $now - self::LOG_PERIOD) {
                return;
            }
            $marker = NodeFiles::path('.log-' . substr(md5($kind), 0, 12));
            if ($marker === null) {
                if (PHP_SAPI !== 'cli') {
                    return;
                }
            } else {
                clearstatcache(true, $marker);
                $mt = @filemtime($marker);
                if ($mt !== false && $mt > $now - self::LOG_PERIOD) {
                    self::$logged[$kind] = $now;

                    return;
                }
            }
            // the log is usually on the same storage as the buffer: while that does not answer nothing is logged, and
            // the message comes with a later run
            Standby::withStorage(function () use ($kind, $now, $marker, $message) {
                self::$logged[$kind] = $now;
                if ($marker !== null) {
                    NodeFiles::touch($marker);
                }
                self::$logger !== null ? (self::$logger)($message) : Log::warning($message);
            });
        } catch (\Throwable $e) {
        }
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$caught = [];
        self::$logged = [];
        self::$logger = null;
    }
}
