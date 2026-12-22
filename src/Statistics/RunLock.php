<?php

namespace DreamFactory\Core\Statistics;

/**
 * At most one statistics run of a kind per node at a time: a non-blocking exclusive lock on a file in the node's
 * private directory, held by the process for the duration of the run (nested runs in the same process share it). FILE
 * is for runs that need only memory and the database (the first pass of a flush, a rollup), DISK for the pass of a
 * flush that works on the storage, so a storage that hangs never stops the others. A trigger that finds the lock held
 * does nothing; the operating system releases the lock when a process ends, however it ends.
 */
final class RunLock
{
    public const FILE = '.run';
    public const DISK = '.run-disk';

    /** @var array<string,resource|null> file name => handle */
    private static array $fh = [];
    /** @var array<string,int> file name => nesting depth */
    private static array $depth = [];

    /**
     * Takes the lock without waiting. Returns false when another process holds it. When no lock file can be used
     * (no writable node directory, a file system without locks), returns !$required: web triggers then skip the run,
     * console commands go ahead.
     */
    public static function acquire(bool $required = true, float $waitSeconds = 0.0, string $file = self::FILE): bool
    {
        if (self::held($file)) {
            self::$depth[$file]++;

            return true;
        }
        // only console commands wait (a few seconds, for a run of a web worker to end); web triggers never do
        $until = microtime(true) + (PHP_SAPI === 'cli' ? $waitSeconds : 0.0);
        do {
            $r = self::tryAcquire($required, $file);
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
    private static function tryAcquire(bool $required, string $file): ?bool
    {
        try {
            $path = NodeFiles::path($file);
            $fh = $path === null ? false : NodeFiles::openForLock($path);
            if ($fh === false) {
                if ($required) {
                    return false;
                }
                self::$depth[$file] = 1;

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
                self::$depth[$file] = 1;

                return true;
            }
            self::$fh[$file] = $fh;
            self::$depth[$file] = 1;

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function release(string $file = self::FILE): void
    {
        if (!self::held($file)) {
            return;
        }
        self::$depth[$file]--;
        if (self::$depth[$file] === 0 && isset(self::$fh[$file])) {
            @flock(self::$fh[$file], LOCK_UN);
            @fclose(self::$fh[$file]);
            unset(self::$fh[$file]);
        }
    }

    public static function held(string $file = self::FILE): bool
    {
        return (self::$depth[$file] ?? 0) > 0;
    }

    /** Testing hook. */
    public static function reset(): void
    {
        foreach ([self::FILE, self::DISK] as $file) {
            while (self::held($file)) {
                self::release($file);
            }
        }
    }
}
