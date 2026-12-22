<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * What each day's report says about the work of request statistics itself: pauses of a part after repeated failures
 * (quality.paused), and how requests were recorded while the storage was in trouble (quality.recording).
 *
 * Pausing parts: db (storing buffered requests and every other database run of the node), rollup, close (closing
 * days) and send (the licence report). Recording never pauses; it notes holds, during which requests went to a second
 * place (nothing is missing then), and gaps, the requests that no place could take, with their number and period.
 *
 * Notes are JSON lines in this node's FILE: {"c": part, "r": reason, "f": from, "u": until}, a gap also with n
 * (requests, null when not known), o (other entries) and i (id). The flusher moves them into stat_state rows, one per
 * day and node (and part and reason), see fold(); the next day close takes every row of that day or earlier into its
 * quality block and deletes it. Notes and rows are taken once, whatever is interrupted. Noting never throws.
 */
final class Pauses
{
    public const FILE = Recorder::NOTES_FILE;
    /** The file stops growing at this size until the flusher takes it. */
    public const MAX_BYTES = Recorder::NOTES_MAX;
    /** 'record' appears in quality.paused for a day with gaps, so readers that know only that list see them. */
    public const PARTS = ['record', 'db', 'rollup', 'close', 'send'];
    /** stat_state row prefix: paused:<day>:<node id>:<part>:<8 hex of the reason>. */
    public const PREFIX = 'paused:';
    /** stat_state row prefixes: recording:<day>:<node id>, backup:<day>:<node id>, taken:<node id>. */
    public const RECORDING = 'recording:';
    public const BACKUP = 'backup:';
    public const TAKEN = 'taken:';
    public const HOLD_REASONS = ['slow', 'failed', 'hung', 'unknown'];
    public const GAP_REASONS = ['no_place', 'backlog', 'unreadable'];
    /** Periods less than this many seconds apart are one. */
    public const JOIN = 60;
    /** Most periods and gaps kept per node and day, and most in the report of a day. */
    public const KEEP = 40;
    public const REPORT = 20;

    /** Test hook: the node directory to note pauses in (default: NodeFiles::dir()). */
    public static ?string $dir = null;

    /** Notes a pause of $part from $from to $until in $dir (default: this node's directory). */
    public static function note(string $part, string $reason, int $from, int $until, ?string $dir = null): void
    {
        if (in_array($part, self::PARTS, true) && $until > $from) {
            self::write(['c' => $part, 'r' => self::reason($reason), 'f' => $from, 'u' => $until], $dir);
        }
    }

    /**
     * Notes requests that will not be stored: $n of them (null: not known) and $other other entries, first and last at
     * $from and $to. $id is the identity of the file they were in (see Standby::identity()): a gap is counted once, and
     * not at all when that file is stored. False when it could not be noted.
     */
    public static function noteGap(string $reason, int $from, int $to, ?int $n, int $other, string $id): bool
    {
        return self::write(['c' => 'gap', 'r' => $reason, 'f' => $from, 'u' => max($from, $to), 'n' => $n,
            'o' => $other, 'i' => $id]);
    }

    private static function write(array $note, ?string $dir = null): bool
    {
        try {
            $dir ??= self::$dir ?? NodeFiles::dir();
            if ($dir === null) {
                return false;
            }
            $file = $dir . DIRECTORY_SEPARATOR . self::FILE;
            clearstatcache(true, $file);
            if ((int)@filesize($file) >= self::MAX_BYTES) {
                return false;
            }
            $existed = @is_file($file);
            $line = json_encode($note) . "\n";
            if (@file_put_contents($file, $line, FILE_APPEND) !== strlen($line)) {
                return false;
            }
            if (!$existed) {
                NodeFiles::giveToDirOwner($file);
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** True when notes or taken gap markers in $dir (default: this node's directory) wait to be stored. */
    public static function pending(?string $dir = null, bool $all = false): bool
    {
        $dir ??= self::$dir ?? NodeFiles::dir(false);

        return $dir !== null && (@is_file($dir . DIRECTORY_SEPARATOR . self::FILE) || self::taken($dir, $all) !== []);
    }

    /**
     * Notes and gap markers taken out of use and not stored yet: file => id. A marker changed within the last 2 seconds
     * (a request may still be writing to it) or still in use is left out; $all takes the first kind too.
     *
     * @return array<string,string>
     */
    private static function taken(string $dir, bool $all): array
    {
        $out = [];
        foreach (@scandir($dir) ?: [] as $f) {
            if (!preg_match('/^\.(paused|gap)\.([0-9a-f]{8})\.ing$/', $f, $m)) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $f;
            clearstatcache(true, $path);
            $st = @stat($path);
            if ($m[1] === 'gap' && $st !== false && ($st['nlink'] > 1 || (!$all && $st['mtime'] > time() - 2))) {
                continue;
            }
            $out[$path] = $m[2];
        }

        return $out;
    }

    /**
     * Moves the notes and taken gap markers in $dir (default: this node's directory) into stat_state rows of node
     * $nodeId. Returns the number of rows written. A file that cannot be stored stays and is stored by a later run;
     * one whose id is among those already stored is only removed.
     */
    public static function fold(Connection $c, int $nodeId, int $now, ?string $dir = null, bool $all = false): int
    {
        $dir ??= self::$dir ?? NodeFiles::dir(false);
        if ($dir === null) {
            return 0;
        }
        $file = $dir . DIRECTORY_SEPARATOR . self::FILE;
        if (@is_file($file) && @rename($file, $file . '.' . bin2hex(random_bytes(4)) . '.ing')) {
            usleep(Flusher::LOCK_PAUSE_US);   // a process that has it open finishes its line meanwhile
        }
        $rows = 0;
        foreach (self::taken($dir, $all) as $path => $id) {
            $raw = @file_get_contents($path);
            if ($raw === false) {
                continue;
            }
            $marker = str_starts_with(basename($path), Recorder::GAP_FILE);
            $days = $marker ? self::markerDays($raw, $now) : self::noteDays($raw, $now);
            $paused = $marker ? [] : self::byDay($raw, $now);
            $c->transaction(function (Connection $c) use ($id, $days, $paused, $nodeId, $now, &$rows) {
                $name = self::TAKEN . $nodeId;
                $seen = json_decode((string)self::locked($c, $name), true);
                $seen = is_array($seen) ? $seen : [];
                if (in_array($id, $seen, true)) {
                    return;
                }
                $ids = [$id];
                $seen = array_merge($seen, self::storedFiles($c, $days));
                foreach ($days as $day => $d) {
                    // a gap noted again after an interruption has the same id (its days differ only by the split)
                    $own = [];
                    $d['gaps'] = array_filter($d['gaps'], function ($g) use ($seen, &$own) {
                        $new = $g['i'] === '' || (!in_array($g['i'], $seen, true) && !isset($own[$g['i']]));
                        $own[$g['i']] = true;

                        return $new;
                    });
                    $ids = array_merge($ids, array_column($d['gaps'], 'i'));
                    if (self::addRecording($c, (int)$day, $nodeId, $d['holds'], $d['gaps'], $now)) {
                        $rows++;
                    }
                }
                foreach ($paused as $k => $v) {
                    [$day, $part, $reason] = explode('|', $k, 3);
                    $row = self::PREFIX . $day . ':' . $nodeId . ':' . $part . ':' . substr(md5($reason), 0, 8);
                    $old = json_decode((string)Sql::state($c, $row), true);
                    Sql::setState($c, $row, Canonical::encode(['path' => $part, 'reason' => $reason,
                        's' => $v['s'] + (is_array($old) ? Dims::int($old['s'] ?? 0) : 0),
                        'n' => $v['n'] + (is_array($old) ? Dims::int($old['n'] ?? 0) : 0)]), $now);
                    $rows++;
                }
                $ids = array_values(array_unique(array_filter($ids, fn($i) => $i !== '')));
                Sql::setState($c, $name, json_encode(array_slice(array_merge($seen, $ids), -100)), $now);
            });
            @unlink($path);
        }

        return $rows;
    }

    /** The gaps in $days whose file is stored: a run ended after its commit and before the file was removed. */
    private static function storedFiles(Connection $c, array $days): array
    {
        $names = [];
        foreach ($days as $d) {
            foreach ($d['gaps'] as $g) {
                if (str_contains($g['i'], ':')) {
                    $names[$g['i']] = strstr($g['i'], ':', true);
                }
            }
        }
        $out = [];
        foreach (Sql::inChunks(array_values(array_unique($names))) as $chunk) {
            foreach ($c->table('stat_segment')->whereIn('name', $chunk)->get(['name', 'sha1']) as $r) {
                $r = (array)$r;
                $k = $r['name'] . ':' . trim((string)$r['sha1']);
                if (isset($names[$k])) {
                    $out[] = $k;
                }
            }
        }

        return $out;
    }

    /** The files counted as gaps lately: one that turns up again (a copy made before) is not stored as well. */
    public static function givenUp(Connection $c): array
    {
        $out = [];
        foreach ($c->table('stat_state')->where('name', 'like', self::TAKEN . '%')->pluck('value') as $v) {
            $out += array_fill_keys(array_filter((array)json_decode((string)$v, true), 'is_string'), true);
        }

        return $out;
    }

    /** A state value read for a change in the same transaction. */
    private static function locked(Connection $c, string $name): ?string
    {
        $v = $c->table('stat_state')->where('name', $name)->lockForUpdate()->value('value');

        return $v === null ? null : (string)$v;
    }

    // ---- recording: holds, gaps, restarts -------------------------------------------------------------------------

    /** Holds and gaps of a note file by UTC day: [day => ['holds' => [[from, to, reason]], 'gaps' => [...]]]. */
    private static function noteDays(string $raw, int $now): array
    {
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            $v = json_decode($line, true);
            if (!is_array($v) || !is_int($v['f'] ?? null) || !is_int($v['u'] ?? null) || !self::sane($v['f'], $now)) {
                continue;
            }
            if (($v['c'] ?? null) === 'hold') {
                $reason = in_array($v['r'] ?? null, self::HOLD_REASONS, true) ? $v['r'] : 'unknown';
                foreach (self::split($v['f'], $v['u']) as [$day, $f, $t]) {
                    $out[$day] ??= ['holds' => [], 'gaps' => []];
                    $out[$day]['holds'][] = [$f, $t, $reason];
                }
            } elseif (($v['c'] ?? null) === 'gap' && in_array($v['r'] ?? null, self::GAP_REASONS, true)) {
                self::addGapDays($out, $v['f'], $v['u'], is_int($v['n'] ?? null) ? $v['n'] : null,
                    Dims::int($v['o'] ?? 0), $v['r'], (string)($v['i'] ?? ''));
            }
        }

        return $out;
    }

    /** The cells of a gap marker (see Recorder::addGap()) as gaps by UTC day, cells less than JOIN apart as one. */
    private static function markerDays(string $raw, int $now): array
    {
        $cells = [];
        foreach (str_split($raw, 16) as $cell) {
            if (strlen($cell) === 16) {
                [, $f, $t, $n, $o] = unpack('V4', $cell);
                if ($f > 0 && $n + $o > 0) {
                    // a clock that was wrong for a moment does not lose the number
                    $f = self::sane($f, $now) ? $f : $now;
                    $cells[] = [$f, max($f, min($t, $now + 300)), $n, $o, 'no_place'];
                }
            }
        }
        $out = [];
        foreach (self::joinGaps($cells) as [$f, $t, $n, $o, $reason]) {
            self::addGapDays($out, $f, $t, $n, $o, $reason, '');
        }

        return $out;
    }

    private static function sane(int $t, int $now): bool
    {
        return $t <= $now + 300 && $t >= $now - 400 * 86400;
    }

    /** Adds a gap, split at UTC midnight; its number is divided by time. */
    private static function addGapDays(array &$out, int $from, int $to, ?int $n, int $other, string $reason,
        string $id): void
    {
        $left = max(1, $to - $from + 1);
        foreach (self::split($from, $to + 1) as [$day, $f, $t]) {
            $s = $t - $f;
            $a = $n === null ? null : intdiv($n * $s, $left);
            $b = intdiv($other * $s, $left);
            $out[$day] ??= ['holds' => [], 'gaps' => []];
            $out[$day]['gaps'][] = ['i' => $id, 'v' => [$f, $t - 1, $a, $b, $reason]];
            $n = $n === null ? null : $n - $a;
            $other -= $b;
            $left -= $s;
        }
    }

    /** [day, from, to] of each UTC day in [$from, $to). */
    private static function split(int $from, int $to): array
    {
        $out = [];
        while ($from < $to) {
            $day = Sql::day($from);
            $end = min($to, Sql::dayStart($day) + 86400);
            $out[] = [$day, $from, $end];
            $from = $end;
        }

        return $out;
    }

    /** Adds holds and gaps to the recording row of a day and node; false when there is nothing to add. */
    private static function addRecording(Connection $c, int $day, int $nodeId, array $holds, array $gaps, int $now): bool
    {
        if ($holds === [] && $gaps === []) {
            return false;
        }
        self::changeRecording($c, $day, $nodeId, $now, function (array $r) use ($holds, $gaps) {
            foreach ($holds as $h) {
                $r['s'] += $h[1] - $h[0];
            }
            $r['holds'] = self::joinHolds(array_merge($r['holds'], $holds));
            $r['gaps'] = self::joinGaps(array_merge($r['gaps'], array_column($gaps, 'v')));

            return $r;
        });

        return true;
    }

    /** Counts a node that ended without a clean stop, $seconds after what it had stored last. */
    public static function addRestart(Connection $c, int $day, int $nodeId, int $seconds, int $now): void
    {
        self::changeRecording($c, $day, $nodeId, $now, function (array $r) use ($seconds) {
            $r['restarts'] = [$r['restarts'][0] + 1, $r['restarts'][1] + $seconds];

            return $r;
        });
    }

    private static function changeRecording(Connection $c, int $day, int $nodeId, int $now, \Closure $change): void
    {
        $c->transaction(function (Connection $c) use ($day, $nodeId, $now, $change) {
            $name = self::RECORDING . $day . ':' . $nodeId;
            $r = json_decode((string)self::locked($c, $name), true);
            $r = (is_array($r) ? $r : []) + ['s' => 0, 'holds' => [], 'gaps' => [], 'restarts' => [0, 0]];
            Sql::setState($c, $name, json_encode($change($r)), $now);
        });
    }

    /** Counts requests stored from a second place during a hold; called inside the transaction that stores them. */
    public static function addBackup(Connection $c, int $day, int $nodeId, int $n, int $now): void
    {
        if ($n > 0) {
            $name = self::BACKUP . $day . ':' . $nodeId;
            Sql::setState($c, $name, (string)(Dims::int(self::locked($c, $name)) + $n), $now);
        }
    }

    /** Holds [from, to, reason] in order, those less than JOIN seconds apart as one with the reason of the longer. */
    private static function joinHolds(array $list): array
    {
        return self::join($list, fn($a, $b) => true, function (array $a, array $b) {
            return [$a[0], max($a[1], $b[1]), $b[1] - $b[0] > $a[1] - $a[0] ? $b[2] : $a[2]];
        });
    }

    /** Gaps [from, to, requests, other, reason] in order, those of one reason less than JOIN seconds apart as one. */
    private static function joinGaps(array $list): array
    {
        return self::join($list, fn($a, $b) => $a[4] === $b[4] && ($a[2] === null) === ($b[2] === null),
            fn(array $a, array $b) => [$a[0], max($a[1], $b[1]), $a[2] === null ? null : $a[2] + $b[2],
                $a[3] + $b[3], $a[4]]);
    }

    /** Joins entries that $may join when they are less than JOIN apart, then the closest ones down to KEEP. */
    private static function join(array $list, \Closure $may, \Closure $join): array
    {
        usort($list, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        for ($apart = self::JOIN; ; $apart *= 4) {
            $out = [];
            foreach ($list as $e) {
                $i = count($out) - 1;
                if ($i >= 0 && $e[0] - $out[$i][1] < $apart && $may($out[$i], $e)) {
                    $out[$i] = $join($out[$i], $e);
                } else {
                    $out[] = $e;
                }
            }
            if (count($out) <= self::KEEP || $apart > 86400) {
                return $out;
            }
            $list = $out;
        }
    }

    /**
     * How requests of $day (and of earlier days noted since the last close) were recorded: the quality.recording block
     * without its 'reduced' part, the entries its gaps add to quality.paused, and the names of the state rows used.
     * $lost is the number of nodes that ended without a clean stop and did not come back (see Standby::lost()). "node"
     * numbers the nodes within the block; "nodes" is the number of nodes that recorded (completed by
     * DayCloser::quality()).
     *
     * @return array{0:array,1:array,2:array}
     */
    public static function recording(Connection $c, int $day, int $lost = 0): array
    {
        $rows = [];
        $names = [];
        foreach ($c->table('stat_state')->where(function ($q) {
            $q->where('name', 'like', self::RECORDING . '%')->orWhere('name', 'like', self::BACKUP . '%');
        })->get(['name', 'value']) as $r) {
            $r = (array)$r;
            $p = explode(':', (string)$r['name']);
            if (count($p) !== 3 || !ctype_digit($p[1]) || (int)$p[1] > $day) {
                continue;
            }
            $names[] = (string)$r['name'];
            if ($p[0] . ':' === self::BACKUP) {
                $rows[(int)$p[2]]['n'] = ($rows[(int)$p[2]]['n'] ?? 0) + Dims::int($r['value']);
            } else {
                $rows[(int)$p[2]]['days'][(int)$p[1]] = (array)json_decode((string)$r['value'], true);
            }
        }
        ksort($rows);
        $n = 0;
        $s = 0;
        $periods = [];
        $gaps = [];
        $restarts = [$lost, $lost * Standby::RESTART_SECONDS];
        $paused = [];
        $no = 0;
        $nodes = count($rows);
        foreach ($rows as $r) {
            $no++;
            $n += $r['n'] ?? 0;
            $days = $r['days'] ?? [];
            ksort($days);
            foreach ($days as $d => $v) {
                $s += Dims::int($v['s'] ?? 0);
                foreach ((array)($v['holds'] ?? []) as [$f, $t, $reason]) {
                    $periods[] = ['from' => $f, 'to' => $t, 'node' => $no, 'reason' => $reason];
                }
                foreach ((array)($v['gaps'] ?? []) as [$f, $t, $x, $o, $reason]) {
                    $gaps[] = ['from' => $f, 'to' => $t, 'node' => $no, 'nodes' => $nodes, 'n' => $x, 'other' => $o,
                        'reason' => $reason];
                    $k = $d . '|' . $reason;
                    $paused[$k] ??= ['day' => $d, 'path' => 'record', 'reason' => $reason, 's' => 0, 'n' => 0,
                        'nodes' => []];
                    $paused[$k]['s'] += $t - $f + 1;
                    $paused[$k]['n']++;
                    $paused[$k]['nodes'][$no] = true;
                }
                $restarts[0] += Dims::int($v['restarts'][0] ?? 0);
                $restarts[1] += Dims::int($v['restarts'][1] ?? 0);
            }
        }
        ksort($paused, SORT_STRING);
        $paused = array_values(array_map(fn($p) => array_merge($p, ['nodes' => count($p['nodes'])]), $paused));
        $out = [];
        if ($n > 0) {
            $out['backup'] = ['n' => $n, 's' => $s];
            if ($periods !== []) {
                $out['backup']['periods'] = self::largest($periods, fn($p) => $p['to'] - $p['from']);
            }
        }
        if ($gaps !== []) {
            $out['gaps'] = self::largest($gaps, fn($g) => [$g['n'] === null ? PHP_INT_MAX : $g['n'],
                $g['to'] - $g['from']]);
        }
        if ($restarts[0] > 0) {
            $out['restarts'] = ['n' => $restarts[0], 's' => $restarts[1]];
        }

        return [$out, $paused, $names];
    }

    /**
     * At most REPORT entries: the largest ones by $size, the rest joined into one (node 0 when they are of several
     * nodes, the reason of its largest entry), in order of time.
     */
    private static function largest(array $list, \Closure $size): array
    {
        if (count($list) > self::REPORT) {
            usort($list, fn($a, $b) => $size($b) <=> $size($a));
            $rest = array_splice($list, self::REPORT - 1);
            $one = $rest[0];
            foreach (array_slice($rest, 1) as $e) {
                $one['from'] = min($one['from'], $e['from']);
                $one['to'] = max($one['to'], $e['to']);
                $one['node'] = $one['node'] === $e['node'] ? $one['node'] : 0;
                if (array_key_exists('n', $one)) {
                    $one['n'] = $one['n'] === null || $e['n'] === null ? null : $one['n'] + $e['n'];
                    $one['other'] += $e['other'];
                }
            }
            $list[] = $one;
        }
        usort($list, fn($a, $b) => [$a['from'], $a['node'], $a['to']] <=> [$b['from'], $b['node'], $b['to']]);

        return $list;
    }

    // ---- pauses ---------------------------------------------------------------------------------------------------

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
}
