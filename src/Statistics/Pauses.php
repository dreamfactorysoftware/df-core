<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Times when a part of request statistics paused itself after repeated failures or overruns, so that each closed day
 * says what was missing and why (quality.paused, see DayCloser).
 *
 * Parts: record (writing requests to the buffer), db (storing buffered requests and every other database run of the
 * node), rollup, close (closing days) and send (the licence report). A pause is noted when it starts, as one line
 * in this node's PAUSED_FILE: {"c": part, "r": reason, "f": from, "u": until}. The flusher moves the lines into
 * stat_state rows (one per day, node, part and reason, see fold()), and the next day close takes every row of that day
 * or earlier into its quality block and deletes it. Nothing here ever throws.
 */
final class Pauses
{
    public const FILE = '.paused';
    /** The file stops growing at this size until the flusher takes it. */
    public const MAX_BYTES = 262144;
    public const PARTS = ['record', 'db', 'rollup', 'close', 'send'];
    /** stat_state row prefix: paused:<day>:<node id>:<part>:<8 hex of the reason>. */
    public const PREFIX = 'paused:';

    /** Test hook: the node directory to note pauses in (default: NodeFiles::dir()). */
    public static ?string $dir = null;

    /** Notes a pause of $part from $from to $until in $dir (default: this node's directory). */
    public static function note(string $part, string $reason, int $from, int $until, ?string $dir = null): void
    {
        try {
            if (!in_array($part, self::PARTS, true) || $until <= $from) {
                return;
            }
            $dir ??= self::$dir ?? NodeFiles::dir();
            if ($dir === null) {
                return;
            }
            $file = $dir . DIRECTORY_SEPARATOR . self::FILE;
            clearstatcache(true, $file);
            if ((int)@filesize($file) >= self::MAX_BYTES) {
                return;
            }
            $existed = @is_file($file);
            $line = json_encode(['c' => $part, 'r' => self::reason($reason), 'f' => $from, 'u' => $until]) . "\n";
            if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) !== false && !$existed) {
                NodeFiles::giveToDirOwner($file);
            }
        } catch (\Throwable $e) {
        }
    }

    /** True when node $key has pauses to store. */
    public static function pending(string $key): bool
    {
        foreach (self::dirs($key) as $dir) {
            if (@is_file($dir . DIRECTORY_SEPARATOR . self::FILE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Moves the pauses of node $key into stat_state rows of node $nodeId: per UTC day, part and reason the seconds
     * paused (s, as set when each pause started) and the number of pauses (n). A file that cannot be stored is put
     * back. $dirs replaces the node's own directories (an adopted directory, see Flusher).
     */
    public static function fold(Connection $c, string $key, int $nodeId, int $now, ?array $dirs = null): int
    {
        $n = 0;
        foreach ($dirs ?? self::dirs($key) as $dir) {
            $file = $dir . DIRECTORY_SEPARATOR . self::FILE;
            if (!@is_file($file)) {
                continue;
            }
            $taken = $file . '.' . bin2hex(random_bytes(3)) . '.ing';
            if (!@rename($file, $taken)) {
                continue;
            }
            $raw = (string)@file_get_contents($taken);
            try {
                $rows = self::byDay($raw, $now);
                if ($rows !== []) {
                    $c->transaction(function (Connection $c) use ($rows, $nodeId, $now) {
                        foreach ($rows as $k => $v) {
                            [$day, $part, $reason] = explode('|', $k, 3);
                            $name = self::PREFIX . $day . ':' . $nodeId . ':' . $part . ':' .
                                substr(md5($reason), 0, 8);
                            $old = json_decode((string)Sql::state($c, $name), true);
                            $s = $v['s'] + (is_array($old) ? Dims::int($old['s'] ?? 0) : 0);
                            $cnt = $v['n'] + (is_array($old) ? Dims::int($old['n'] ?? 0) : 0);
                            Sql::setState($c, $name, Canonical::encode(['path' => $part, 'reason' => $reason,
                                's' => $s, 'n' => $cnt]), $now);
                        }
                    });
                    $n += count($rows);
                }
                @unlink($taken);
            } catch (\Throwable $e) {
                // stored later: the lines go back in front of any written meanwhile
                $later = (string)@file_get_contents($file);
                if (NodeFiles::put($file, $raw . $later)) {
                    @unlink($taken);
                }
                throw $e;
            }
        }

        return $n;
    }

    /**
     * Pauses stored for $day or earlier days, for the quality block of $day: a list of {day, path, reason, s, n,
     * nodes} sorted by day, path and reason, and the names of the rows it came from.
     *
     * @return array{0:array,1:array}
     */
    public static function forDay(Connection $c, int $day): array
    {
        $groups = [];
        $names = [];
        foreach ($c->table('stat_state')->where('name', 'like', self::PREFIX . '%')->get(['name', 'value']) as $r) {
            $r = (array)$r;
            $parts = explode(':', (string)$r['name']);
            if (count($parts) !== 5 || !ctype_digit($parts[1]) || (int)$parts[1] > $day) {
                continue;
            }
            $names[] = (string)$r['name'];
            $v = json_decode((string)$r['value'], true);
            if (!is_array($v) || !in_array($v['path'] ?? null, self::PARTS, true)) {
                continue;
            }
            $reason = self::reason((string)($v['reason'] ?? ''));
            $k = $parts[1] . '|' . $v['path'] . '|' . $reason;
            $g = $groups[$k] ?? ['day' => (int)$parts[1], 'path' => $v['path'], 'reason' => $reason, 's' => 0,
                                 'n' => 0, 'nodes' => []];
            $g['s'] += Dims::int($v['s'] ?? 0);
            $g['n'] += Dims::int($v['n'] ?? 0);
            $g['nodes'][$parts[2]] = true;
            $groups[$k] = $g;
        }
        ksort($groups, SORT_STRING);
        $out = [];
        foreach ($groups as $g) {
            $g['s'] = min(86400 * max(1, count($g['nodes'])), $g['s']);
            $g['nodes'] = count($g['nodes']);
            $out[] = $g;
        }

        return [$out, $names];
    }

    /**
     * Lines of a pause file as day|part|reason => {s, n}: the seconds each pause was set to last (at most a day), split
     * at UTC midnight. Lines dated more than 400 days before $now or after it are ignored.
     */
    public static function byDay(string $raw, int $now): array
    {
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            $v = json_decode($line, true);
            if (!is_array($v) || !in_array($v['c'] ?? null, self::PARTS, true) || !is_int($v['f'] ?? null) ||
                !is_int($v['u'] ?? null) || $v['f'] > $now + 300 || $v['f'] < $now - 400 * 86400) {
                continue;
            }
            $t = $v['f'];
            $until = min($v['u'], $t + 86400);
            $reason = self::reason((string)($v['r'] ?? ''));
            $first = true;
            while ($t < $until) {
                $end = min($until, Sql::dayStart(Sql::day($t)) + 86400);
                $k = Sql::day($t) . '|' . $v['c'] . '|' . $reason;
                $out[$k] ??= ['s' => 0, 'n' => 0];
                $out[$k]['s'] += $end - $t;
                $out[$k]['n'] += $first ? 1 : 0;
                $first = false;
                $t = $end;
            }
        }

        return $out;
    }

    /** A reason as stored: lower case letters, digits and _ only, at most 32 characters. */
    public static function reason(string $r): string
    {
        $r = substr(preg_replace('/[^a-z0-9_]+/', '_', strtolower($r)), 0, 32);

        return $r === '' ? 'unknown' : $r;
    }

    /** This node's directories that may hold a pause file (one per segment root). */
    private static function dirs(string $key): array
    {
        if (self::$dir !== null) {
            return [self::$dir];
        }
        $out = [];
        foreach (SegmentWriter::roots() as $root) {
            $out[] = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $key;
        }

        return array_values(array_unique($out));
    }
}
