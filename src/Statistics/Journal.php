<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/**
 * Second copy of the closed daily records: <journal_path>/journal-YYYYMM.jsonl, one canonical JSON line per closed
 * day with the export form the day's digest was computed over, the digest, the chain head and the MAC, and the day's
 * inventory document. It lets `df:stats verify` detect a divergence between the system database and storage, and
 * `df:stats rebuild --from-journal` restore missing or damaged days.
 *
 * The default location, storage/framework/stats-journal, is outside the storage/app root of the default file service;
 * no file service should be pointed at storage/framework.
 *
 * Files are written by the rollup runner after the day closed. A console run as root never creates files (it would
 * leave root-owned files the web server cannot append to later); the journal is then marked pending and the next
 * rollup that may create files appends the missing days.
 */
final class Journal
{
    /** Days before the days just closed that each close compares with the chain. */
    public const COMPARE_BEFORE = 7;

    public const VERSION = 1;
    public const STATUS = 'journal:status';
    public const LAST_DAY = 'journal:last_day';
    public const WARNED = 'journal:warned';

    /** Test hook: overrides whether this process may create journal files. */
    public static ?bool $mayCreate = null;

    public static function dir(): string
    {
        return Config::journalPath();
    }

    /** File holding the line of $day. */
    public static function file(int $day): string
    {
        return self::dir() . DIRECTORY_SEPARATOR . 'journal-' . intdiv($day, 100) . '.jsonl';
    }

    /** Web requests and non-root console runs may create files; a root console run may only append. */
    public static function mayCreate(): bool
    {
        if (self::$mayCreate !== null) {
            return self::$mayCreate;
        }
        if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid')) {
            return true;
        }

        return posix_geteuid() !== 0;
    }

    /** The journal line of a closed day (canonical JSON). */
    public static function line(Connection $c, array $chain): string
    {
        $chain = (array)$chain;
        $day = Dims::int($chain['day']);
        $snap = $c->table('stat_snapshot')->where('day', $day)->value('doc');
        $snapDoc = ($snap === null || $snap === '') ? null : json_decode((string)$snap, true);

        return Canonical::encode([
            'v'           => self::VERSION,
            'day'         => $day,
            'doc'         => Verifier::document($c, $chain),
            'digest'      => (string)$chain['digest'],
            'prev_head'   => (string)$chain['prev_head'],
            'head'        => (string)$chain['head'],
            'mac'         => (string)$chain['mac'],
            'chain'       => [
                'rows'            => Dims::int($chain['rows']),
                'entries'         => Dims::int($chain['entries']),
                'snapshot_digest' => (string)$chain['snapshot_digest'],
                'facts_digest'    => (string)$chain['facts_digest'],
                'adjust_digest'   => (string)$chain['adjust_digest'],
                'version'         => (string)$chain['version'],
                'closed_at'       => Dims::int($chain['closed_at']),
            ],
            'snapshot_doc' => is_array($snapDoc) ? $snapDoc : null,
        ]);
    }

    /**
     * Appends every closed day not yet in the journal (oldest first). Called by the rollup after closing days.
     * Returns the journal status (on, off, pending, unwritable, mismatch).
     */
    public static function appendClosed(Lease $lease, array $closed = [], ?int $now = null): string
    {
        $now ??= time();
        $c = $lease->connection();
        $status = (string)(Sql::state($c, self::STATUS) ?? '');
        if (!Config::journal()) {
            if ($status !== 'off') {
                self::setStatus($lease, 'off', $now);
            }

            return 'off';
        }
        $last = Dims::int(Sql::state($c, self::LAST_DAY));
        $days = $c->table('stat_chain')->where('day', '>', $last)->orderBy('day')->limit(400)->pluck('day')->all();
        $written = $last;
        $result = $status === 'mismatch' ? 'mismatch' : 'on';
        foreach ($days as $d) {
            $d = Dims::int($d);
            $chain = (array)$c->table('stat_chain')->where('day', $d)->first();
            $r = self::append($d, self::line($c, $chain));
            if ($r !== 'on') {
                $result = $r;
                break;
            }
            $written = $d;
        }
        if ($written !== $last) {
            $lease->transaction(fn(Connection $c) => Sql::setState($c, self::LAST_DAY, (string)$written, $now), $now);
        }
        if ($result === 'on' && $closed !== []) {
            // every close compares the journal with the chain: the days just closed and the week before them (the
            // whole journal is compared by df:stats verify and the integrity read)
            $from = min(array_map('intval', $closed));
            $problems = self::compare($c, Sql::day(Sql::dayStart($from) - self::COMPARE_BEFORE * 86400), null);
            if ($problems !== []) {
                $result = 'mismatch';
                $day = Sql::day($now);
                if (Dims::int(Sql::state($c, self::WARNED)) !== $day) {
                    try {
                        Log::warning('Request statistics journal does not match the daily records for day ' .
                            $problems[0]['day'] . ' (' . $problems[0]['code'] . ').');
                    } catch (\Throwable $e) {
                    }
                    $lease->transaction(fn(Connection $c) => Sql::setState($c, self::WARNED, (string)$day, $now),
                        $now);
                }
            }
        }
        if ($result !== $status) {
            self::setStatus($lease, $result, $now);
        }
        if ($result === 'on' || $result === 'mismatch') {
            self::prune($now);
        }

        return $result;
    }

    private static function setStatus(Lease $lease, string $status, int $now): void
    {
        $lease->transaction(fn(Connection $c) => Sql::setState($c, self::STATUS, $status, $now), $now);
    }

    /**
     * Appends one line; returns on, pending (may not create the file, or another process holds it: the day is
     * appended by a later run) or unwritable. Never waits for a lock.
     */
    public static function append(int $day, string $line): string
    {
        $file = self::file($day);
        $dir = dirname($file);
        if (!is_file($file)) {
            if (!self::mayCreate()) {
                return 'pending';
            }
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return 'unwritable';
            }
        } elseif (!is_writable($file)) {
            return 'unwritable';
        }
        $h = @fopen($file, 'ab');
        if ($h === false) {
            return 'unwritable';
        }
        $wouldBlock = 0;
        if (!@flock($h, LOCK_EX | LOCK_NB, $wouldBlock) && $wouldBlock) {
            @fclose($h);

            return 'pending';
        }
        $ok = @fwrite($h, $line . "\n") === strlen($line) + 1;
        @fflush($h);
        @flock($h, LOCK_UN);
        @fclose($h);

        return $ok ? 'on' : 'unwritable';
    }

    /**
     * The digest, head and MAC of each journalled day in [$from, $to] (the last line of a day wins), read line by line:
     * memory grows with the number of days, not with the size of their lines.
     *
     * @return array<int,array{digest:string,head:string,mac:string}>
     */
    public static function heads(?int $from = null, ?int $to = null): array
    {
        $out = [];
        foreach (self::months($from, $to) as $f) {
            $h = @fopen($f, 'rb');
            if ($h === false) {
                continue;
            }
            while (($line = fgets($h)) !== false) {
                $e = json_decode($line, true);
                unset($line);
                if (!is_array($e) || !isset($e['day'])) {
                    continue;
                }
                $d = Dims::int($e['day']);
                if (($from === null || $d >= $from) && ($to === null || $d <= $to)) {
                    $out[$d] = ['digest' => (string)($e['digest'] ?? ''), 'head' => (string)($e['head'] ?? ''),
                                'mac'    => (string)($e['mac'] ?? '')];
                }
                unset($e);
            }
            fclose($h);
        }
        ksort($out);

        return $out;
    }

    /** Journal files of the months that overlap [$from, $to], oldest first. */
    public static function months(?int $from = null, ?int $to = null): array
    {
        $out = [];
        $files = @glob(self::dir() . DIRECTORY_SEPARATOR . 'journal-*.jsonl') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $f) {
            if (!preg_match('/journal-(\d{6})\.jsonl$/', $f, $m)) {
                continue;
            }
            $month = (int)$m[1];
            if (($from !== null && $month < intdiv($from, 100)) || ($to !== null && $month > intdiv($to, 100))) {
                continue;
            }
            $out[] = $f;
        }

        return $out;
    }

    /**
     * Journal entries by day (the last line of a day wins), for days in [$from, $to]. Whole lines are kept: use a
     * range of at most a month (see Verifier::rebuild()).
     *
     * @return array<int,array>
     */
    public static function entries(?int $from = null, ?int $to = null): array
    {
        $out = [];
        $files = @glob(self::dir() . DIRECTORY_SEPARATOR . 'journal-*.jsonl') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $f) {
            if (!preg_match('/journal-(\d{6})\.jsonl$/', $f, $m)) {
                continue;
            }
            $month = (int)$m[1];
            if (($from !== null && $month < intdiv($from, 100)) || ($to !== null && $month > intdiv($to, 100))) {
                continue;
            }
            $h = @fopen($f, 'rb');
            if ($h === false) {
                continue;
            }
            while (($line = fgets($h)) !== false) {
                $e = json_decode(trim($line), true);
                if (!is_array($e) || !isset($e['day'])) {
                    continue;
                }
                $d = Dims::int($e['day']);
                if (($from === null || $d >= $from) && ($to === null || $d <= $to)) {
                    $out[$d] = $e;
                }
            }
            fclose($h);
        }
        ksort($out);

        return $out;
    }

    /**
     * Compares the journal with stat_chain for days in [$from, $to] that were journalled (days after the journal's
     * last written day are pending, not missing). Returns problems as ['day' => D, 'code' => ...].
     */
    public static function compare(Connection $c, ?int $from, ?int $to): array
    {
        $entries = self::heads($from, $to);
        $last = Dims::int(Sql::state($c, self::LAST_DAY));
        $q = $c->table('stat_chain')->orderBy('day');
        if ($from !== null) {
            $q->where('day', '>=', $from);
        }
        if ($to !== null) {
            $q->where('day', '<=', $to);
        }
        $problems = [];
        $chainDays = [];
        foreach ($q->get(['day', 'digest', 'head', 'mac']) as $r) {
            $r = (array)$r;
            $d = Dims::int($r['day']);
            $chainDays[$d] = true;
            $e = $entries[$d] ?? null;
            if ($e === null) {
                if ($d <= $last) {
                    $problems[] = ['day' => $d, 'code' => 'journal_missing'];
                }
                continue;
            }
            if (($e['head'] ?? '') !== (string)$r['head'] || ($e['digest'] ?? '') !== (string)$r['digest'] ||
                ($e['mac'] ?? '') !== (string)$r['mac']) {
                $problems[] = ['day' => $d, 'code' => 'journal_mismatch'];
            }
        }
        $minChain = $chainDays === [] ? null : min(array_keys($chainDays));
        foreach ($entries as $d => $e) {
            // a journalled day missing from the chain (days pruned by retention are older than the oldest chain row)
            if (!isset($chainDays[$d]) && $minChain !== null && $d > $minChain) {
                $problems[] = ['day' => $d, 'code' => 'chain_day_missing'];
            }
        }
        usort($problems, fn($a, $b) => $a['day'] <=> $b['day']);

        return $problems;
    }

    /** Deletes journal files of months that ended more than the retention period ago. */
    public static function prune(int $now): void
    {
        $cut = intdiv(Sql::day($now - Config::retentionDays() * 86400), 100);
        foreach (@glob(self::dir() . DIRECTORY_SEPARATOR . 'journal-*.jsonl') ?: [] as $f) {
            if (preg_match('/journal-(\d{6})\.jsonl$/', $f, $m) && (int)$m[1] < $cut) {
                @unlink($f);
            }
        }
    }

    // ---- file service roots -----------------------------------------------------------------------------------

    /**
     * Root directories of the configured local file services, resolved the way the local file service does: an
     * empty or 'local' container means <storage>/app, a relative container is relative to the storage path.
     *
     * @return array<int,string> service id => absolute root
     */
    public static function fileServiceRoots(Connection $c): array
    {
        $out = [];
        try {
            if (!$c->getSchemaBuilder()->hasTable('file_service_config')) {
                return [];
            }
            $ids = $c->table('service')->where('type', 'local_file')->pluck('id')->all();
            $containers = [];
            foreach ($c->table('file_service_config')->whereIn('service_id', $ids)->get(['service_id', 'container'])
                     as $r) {
                $r = (array)$r;
                $containers[Dims::int($r['service_id'])] = (string)($r['container'] ?? '');
            }
            foreach ($ids as $id) {
                $out[Dims::int($id)] = self::resolveRoot($containers[Dims::int($id)] ?? '');
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    public static function resolveRoot(string $container): string
    {
        $storage = rtrim((string)(config('df.storage_path') ?: storage_path()), '/\\');
        if ($container === '' || $container === 'local') {
            return $storage . DIRECTORY_SEPARATOR . 'app';
        }
        if (!preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/])#', $container)) {
            return $storage . DIRECTORY_SEPARATOR . ltrim($container, '/');
        }

        return $container;
    }

    /** Ids of the local file services whose root contains $path (empty when none). */
    public static function exposedBy(string $path, array $roots): array
    {
        $norm = fn(string $p) => rtrim(str_replace('\\', '/', self::canonicalPath($p)), '/') . '/';
        $p = $norm($path);
        $out = [];
        foreach ($roots as $id => $root) {
            if (str_starts_with($p, $norm($root))) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** Resolves '.', '..' and symbolic links of the existing part of a path. */
    private static function canonicalPath(string $p): string
    {
        $rest = [];
        $cur = $p;
        while ($cur !== '' && $cur !== '/' && $cur !== '.' && !file_exists($cur)) {
            array_unshift($rest, basename($cur));
            $cur = dirname($cur);
        }
        $real = @realpath($cur);
        $base = $real === false ? $cur : $real;
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $base . '/' . implode('/', $rest))) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $lead = preg_match('#^[A-Za-z]:#', $base) ? '' : '/';

        return $lead . implode('/', $parts);
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$mayCreate = null;
    }
}
