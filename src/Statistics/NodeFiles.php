<?php

namespace DreamFactory\Core\Statistics;

/**
 * Small files that belong to this node: the run locks, the backoff state, log throttle markers and the notes for the
 * day's report. They live in the node's private directory in memory (see Recorder::memory()), so they can be used
 * while the storage does not answer; if they are lost, each costs one attempt more. Without such a directory they live
 * in the node's directory under the first segment root that can be written.
 *
 * A console run as root never leaves root-owned files there: a directory or file it creates is given the owner and
 * group of the directory it is created in. Every function here returns quietly when the file system refuses.
 */
final class NodeFiles
{
    private static ?string $dir = null;

    /**
     * This node's directory for small files, or null when there is none. With $create false a missing directory is not
     * created (readers: there is nothing to read yet).
     */
    public static function dir(bool $create = true): ?string
    {
        try {
            $mem = Recorder::memory($create);
            if ($mem !== null) {
                return $mem;
            }
            if (self::$dir !== null) {
                return self::$dir;
            }
            $key = NodeIdentity::key();
            foreach (SegmentWriter::roots() as $root) {
                $d = $root . DIRECTORY_SEPARATOR . $key;
                if (@is_dir($d)) {
                    if (@is_writable($d)) {
                        return self::$dir = $d;
                    }
                    continue;
                }
                if (!$create || !@is_dir($root) || !@is_writable($root)) {
                    continue;
                }
                if (@mkdir($d, 0775)) {
                    self::giveToDirOwner($d);
                }
                if (@is_dir($d) && @is_writable($d)) {
                    return self::$dir = $d;
                }
            }
        } catch (\Throwable $e) {
        }

        return null;
    }

    /** Path of a file in the node directory, or null when there is no usable node directory. */
    public static function path(string $name, bool $create = true): ?string
    {
        $d = self::dir($create);

        return $d === null ? null : $d . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Writes a small file in one step (temporary file + rename), so readers never see a partial file. Returns false
     * when it could not be written.
     */
    public static function put(string $path, string $content): bool
    {
        try {
            $tmp = $path . '.' . bin2hex(random_bytes(3)) . '.tmp';
            if (@file_put_contents($tmp, $content) !== strlen($content)) {
                @unlink($tmp);

                return false;
            }
            self::giveToDirOwner($tmp);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);

                return false;
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Opens (creating when missing) a file to hold a lock on; false when it cannot be opened. */
    public static function openForLock(string $path)
    {
        $existed = @is_file($path);
        $fh = @fopen($path, 'c');
        if ($fh !== false && !$existed) {
            self::giveToDirOwner($path);
        }

        return $fh;
    }

    /** Sets the modification time of a file to now, creating it when missing. */
    public static function touch(string $path): bool
    {
        $existed = @is_file($path);
        if (!@touch($path)) {
            return false;
        }
        if (!$existed) {
            self::giveToDirOwner($path);
        }

        return true;
    }

    /** True when running as root (POSIX): files then get the owner of their directory. */
    public static function asRoot(): bool
    {
        return function_exists('posix_geteuid') && @posix_geteuid() === 0;
    }

    /** A file created by a root process gets the owner and group of its directory (no-op otherwise). */
    public static function giveToDirOwner(string $path): void
    {
        if (!self::asRoot()) {
            return;
        }
        $dir = dirname($path);
        $uid = @fileowner($dir);
        $gid = @filegroup($dir);
        if ($uid !== false && $uid !== 0) {
            @chown($path, $uid);
        }
        if ($gid !== false && $gid !== 0) {
            @chgrp($path, $gid);
        }
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$dir = null;
    }
}
