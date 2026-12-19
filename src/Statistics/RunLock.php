<?php

namespace DreamFactory\Core\Statistics;

/**
 * At most one statistics database run per node at a time: a non-blocking exclusive lock on <node dir>/.run, held by
 * the process for the duration of a flush or rollup run (nested runs in the same process share it). A trigger that
 * finds the lock held does nothing; the operating system releases the lock when a process ends, however it ends.
 */
final class RunLock
{
    public const FILE = '.run';

    /** @var resource|null */
    private static $fh = null;
    private static int $depth = 0;

    /**
     * Takes the lock without waiting. Returns false when another process holds it. When no lock file can be used
     * (no writable node directory, a file system without locks), returns !$required: web triggers then skip the run,
     * console commands go ahead.
     */
    public static function acquire(bool $required = true, float $waitSeconds = 0.0): bool
    {
        if (self::$depth > 0) {
            self::$depth++;

            return true;
        }
        // only console commands wait (a few seconds, for a run of a web worker to end); web triggers never do
        $until = microtime(true) + (PHP_SAPI === 'cli' ? $waitSeconds : 0.0);
        do {
            $r = self::tryAcquire($required);
            if ($r !== null) {
                return $r;
            }
            if (microtime(true) >= $until) {
                return false;
            }
            usleep(100000);
        } while (true);
    }

    /** One attempt: true/false when decided, null when another process holds the lock. */
    private static function tryAcquire(bool $required): ?bool
    {
        try {
            $path = NodeFiles::path(self::FILE);
            $fh = $path === null ? false : NodeFiles::openForLock($path);
            if ($fh === false) {
                if ($required) {
                    return false;
                }
                self::$depth = 1;

                return true;
            }
            $wouldBlock = 0;
            if (!@flock($fh, LOCK_EX | LOCK_NB, $wouldBlock)) {
                @fclose($fh);
                if ($wouldBlock || PHP_OS_FAMILY === 'Windows') {
                    return null;
                }
                if ($required) {
                    return false;
                }
                self::$depth = 1;

                return true;
            }
            self::$fh = $fh;
            self::$depth = 1;

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function release(): void
    {
        if (self::$depth === 0) {
            return;
        }
        self::$depth--;
        if (self::$depth === 0 && self::$fh !== null) {
            @flock(self::$fh, LOCK_UN);
            @fclose(self::$fh);
            self::$fh = null;
        }
    }

    public static function held(): bool
    {
        return self::$depth > 0;
    }

    /** Testing hook. */
    public static function reset(): void
    {
        while (self::$depth > 0) {
            self::release();
        }
    }
}
