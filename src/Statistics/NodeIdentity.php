<?php

namespace DreamFactory\Core\Statistics;

/**
 * Identity and basic facts of the node (web server host) that records requests.
 *
 * The node key is the first 16 hex characters of sha256('df-node-v1|host|machine|install root'), where machine
 * identifies /etc/machine-id by its device, inode, size and modification time (a stat, not a read: the key is
 * computed on every request). It changes when the machine id is regenerated, for example on a cloned VM. It does
 * not depend on APP_KEY, so rotating the application key keeps the same buffer directory. The key is computed by
 * Recorder (the request path loads only that class).
 */
final class NodeIdentity
{
    public static function key(): string
    {
        return Recorder::nodeKey();
    }

    public static function compute(string $host, string $machine, string $base): string
    {
        return Recorder::nodeKeyOf($host, $machine, $base);
    }

    /** Seconds (0-59) by which this node's segment boundaries are shifted, so nodes do not flush in step. */
    public static function offset(): int
    {
        return Recorder::nodeOffset();
    }

    public static function hostname(): string
    {
        return Recorder::hostname();
    }

    public static function machineId(): string
    {
        return Recorder::machineId();
    }

    public static function basePath(): string
    {
        return Recorder::basePath();
    }

    /**
     * True when the SAPI can finish the response before shutdown work runs (php-fpm, LiteSpeed), so that work is
     * not on the client's wait.
     */
    public static function finishesEarly(): bool
    {
        return Recorder::finishesEarly();
    }

    /** Facts stored per node with its statistics. Not on the request path. */
    public static function facts(): array
    {
        return [
            'sapi'    => PHP_SAPI,
            'os'      => PHP_OS_FAMILY,
            'php'     => PHP_VERSION,
            'install' => self::installType(),
            'cpus'    => self::cpuCount(),
            'mem_mb'  => self::memoryLimitMb(),
        ];
    }

    public static function installType(): string
    {
        if (getenv('KUBERNETES_SERVICE_HOST') !== false) {
            return 'kubernetes';
        }
        if (@is_file('/.dockerenv') || @is_file('/run/.containerenv')) {
            return 'docker';
        }
        if (PHP_OS_FAMILY === 'Windows') {
            return 'windows';
        }

        return strtolower(PHP_OS_FAMILY);
    }

    /** CPUs available to this node: the cgroup quota when set, else the processor count; 0 when unknown. */
    public static function cpuCount(): float
    {
        $max = @file_get_contents('/sys/fs/cgroup/cpu.max');
        if (is_string($max) && preg_match('/^(\d+)\s+(\d+)/', trim($max), $m) && (int)$m[2] > 0) {
            return round((int)$m[1] / (int)$m[2], 2);
        }
        $info = @file_get_contents('/proc/cpuinfo');
        if (is_string($info)) {
            return (float)preg_match_all('/^processor\s*:/m', $info);
        }
        $n = getenv('NUMBER_OF_PROCESSORS');

        return is_numeric($n) ? (float)$n : 0.0;
    }

    /** Memory limit of the node in MB: the cgroup limit when set, else total memory; 0 when unknown. */
    public static function memoryLimitMb(): int
    {
        $max = @file_get_contents('/sys/fs/cgroup/memory.max');
        if (is_string($max) && ctype_digit(trim($max))) {
            return (int)(((int)trim($max)) / 1048576);
        }
        $info = @file_get_contents('/proc/meminfo');
        if (is_string($info) && preg_match('/^MemTotal:\s+(\d+)\s+kB/m', $info, $m)) {
            return (int)((int)$m[1] / 1024);
        }

        return 0;
    }

    /** Testing hook. */
    public static function reset(): void
    {
        Recorder::forgetNode();
    }
}
