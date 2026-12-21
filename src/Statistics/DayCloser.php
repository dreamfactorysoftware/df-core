<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Closes one UTC day: aggregates its hourly rows into immutable daily rows with derived columns, takes the pending
 * late adjustments, computes the day facts and the quality block, and appends one row to the hash chain
 * (digest over the canonical export form, head = sha256(previous head || digest), MAC with an APP_KEY-derived key).
 * Reads and computation happen before the fenced transaction, which only writes; stat_chain is unique per day, so a
 * day closes once.
 */
final class DayCloser
{
    /** A day closes when both the PHP clock and the database clock are this far past its end. */
    public const CLOSE_AFTER = 172800;

    public const SYSTEM_TYPES = ['system', 'user', 'api_docs', 'logs', 'cache', 'email', 'mcp', 'system_mcp', 'agents'];
    public const AUTH_GROUPS = ['OAuth', 'LDAP', 'SSO'];
    public const AUTH_TYPES = ['saml', 'oidc', 'azure_ad', 'adldap'];
    public const SYSTEM_GROUPS = ['System', 'User', 'Email', 'Log', 'Cache', 'API Doc', 'Limit', 'Event'];
    public const DATA_GROUPS = ['Database', 'Big Data', 'Remote Service', 'IoT', 'Notification', 'Source Control'];
    public const BUILTIN_APPS = ['admin' => 'admin_ui', 'api_docs' => 'api_docs', 'file_manager' => 'file_manager'];

    public const QUALITY_FLAGS = [
        'hop_invalid'        => LineFormat::HOP_INVALID,
        'hop_orphan'         => LineFormat::HOP_ORPHAN,
        'hop_untrusted_base' => LineFormat::HOP_UNTRUSTED_BASE,
        'unmarked_loopback'  => LineFormat::UNMARKED_LOOPBACK,
        'no_request_handled' => LineFormat::NO_REQUEST_HANDLED,
        'unresolved_service' => LineFormat::UNRESOLVED_SERVICE,
        'fallback_rows'      => LineFormat::FALLBACK_SAMPLED,
    ];

    /** Node counters whose growth since the previous close is reported in the quality block. */
    public const NODE_COUNTERS = ['bad_segments', 'stale_segments', 'adopted_segments', 'dropped_lines'];

    /** Test hook: called with the day at the start of close(). */
    public static ?\Closure $beforeClose = null;

    /** True when day $day may close at PHP time $now and database time $dbNow. */
    public static function due(int $day, int $now, int $dbNow): bool
    {
        $end = Sql::dayStart($day) + 86400;

        return $now >= $end + self::CLOSE_AFTER && $dbNow >= $end + self::CLOSE_AFTER;
    }

    /** True when rows for $day or earlier are still staged (buckets, hop rows, distinct ids). */
    public static function staged(Connection $c, int $day): bool
    {
        foreach (['stat_bucket', 'stat_hop', 'stat_bucket_ids'] as $t) {
            if ($c->table($t)->where('day', '<=', $day)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Derived columns of a row (computed at close and for adjustments).
     *
     * @param array $appNames app id => name of the built-in apps
     */
    public static function derive(array $r, string $nameKey, array $appNames): array
    {
        $type = (string)$r['service_type'];
        $group = $type === '' ? '' : Names::groupOf($type);
        $sid = Dims::int($r['service_id']);
        if ($type === '') {
            $class = '';
            $connector = '';
        } else {
            if (in_array($group, self::AUTH_GROUPS, true) || in_array($type, self::AUTH_TYPES, true)) {
                $class = 'auth';
            } elseif (in_array($group, self::SYSTEM_GROUPS, true)) {
                $class = 'system';
            } elseif ($group === 'MCP') {
                $class = 'mcp';
            } elseif ($group === 'AI' || $group === 'AI Chat') {
                $class = 'ai';
            } elseif ($group === 'Script') {
                $class = 'script';
            } elseif ($group === 'File') {
                $class = 'file';
            } elseif (in_array($group, self::DATA_GROUPS, true)) {
                $class = 'data';
            } else {
                $class = 'other';
            }
            if ($group === 'Database' || $group === 'Big Data') {
                $connector = 'database';
            } elseif ($group === 'File' && $type !== 'local_file') {
                $connector = 'file_remote';
            } elseif ($type === 'rws' || $type === 'soap') {
                $connector = 'remote_api';
            } elseif ($group === 'AI' || $group === 'AI Chat') {
                $connector = 'ai';
            } elseif ($group === 'Script') {
                $connector = 'script';
            } else {
                $connector = 'other';
            }
        }
        $isSystem = in_array($class, ['system', 'auth', 'mcp'], true) || in_array($type, self::SYSTEM_TYPES, true);

        $app = Dims::int($r['app_id']);
        $admin = Dims::int($r['admin']) === 1;
        if ($app === 0) {
            $appClass = 'none';
        } elseif (isset($appNames[$app], self::BUILTIN_APPS[$appNames[$app]])) {
            $appClass = $admin ? self::BUILTIN_APPS[$appNames[$app]] : 'builtin_key';
        } else {
            $appClass = 'user_app';
        }

        return [
            'service_group'   => substr($group, 0, 24),
            'service_class'   => $class,
            'service_hash'    => Names::serviceHash($nameKey, $sid),
            'tool_hash'       => Names::toolHash($nameKey, $sid, (string)$r['tool']),
            'app_class'       => $appClass,
            'is_system'       => $isSystem ? 1 : 0,
            'connector_class' => $connector,
            'type_x'          => substr(Names::typeX($nameKey, $type), 0, 40),
            'group_x'         => substr(Names::groupX($nameKey, $group), 0, 24),
        ];
    }

    /** app id => name of the built-in apps (admin, api_docs, file_manager). */
    public static function builtinApps(Connection $c): array
    {
        $out = [];
        try {
            foreach ($c->table('app')->whereIn('name', array_keys(self::BUILTIN_APPS))->get(['id', 'name']) as $r) {
                $r = (array)$r;
                $out[Dims::int($r['id'])] = (string)$r['name'];
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    public static function nameKey(Connection $c): string
    {
        $salt = Sql::state($c, 'name_salt');
        if ($salt === null || $salt === '') {
            throw new \RuntimeException('Request statistics name salt is missing.');
        }

        return Keys::deriveNameKey($salt);
    }

    /**
     * Closes $day (the caller checked due() and staged()). Returns the chain row.
     *
     * Everything is read and computed first, outside any transaction (this includes reads of DreamFactory tables on
     * the default connection, which must not run while a statistics transaction holds a lock, and optional reads
     * whose failure on PostgreSQL would abort a transaction). The fenced transaction then only writes: the daily rows,
     * the adjustments' close day, the chain row and the counters snapshot. The lease makes this run the only writer of
     * these tables meanwhile.
     */
    public static function close(Lease $lease, int $day, ?int $now = null): array
    {
        $now ??= time();
        $c = $lease->connection();
        if ($c->table('stat_chain')->where('day', $day)->exists()) {
            return (array)$c->table('stat_chain')->where('day', $day)->first();
        }
        if (self::$beforeClose !== null) {
            (self::$beforeClose)($day);
        }
        $nameKey = self::nameKey($c);
        $apps = self::builtinApps($c);

        // 1. hourly rows -> daily rows, and the requests of each hour (the 'requests' view)
        $groups = [];
        $derived = [];
        $requestHours = array_fill(0, 24, 0);
        $lastId = 0;
        do {
            $batch = $c->table('stat_hour')->where('day', $day)->where('id', '>', $lastId)->orderBy('id')
                ->limit(5000)->get();
            foreach ($batch as $r) {
                $r = (array)$r;
                $lastId = Dims::int($r['id']);
                $dims = Dims::normalize($r);
                $k = Dims::int($r['day']) . '|' . md5(Canonical::encode($dims));
                $m = Dims::measures($r);
                $groups[$k] = isset($groups[$k]) ? Dims::add($groups[$k], $m) : $dims + $m;
                $derived[$k] ??= self::derive($dims, $nameKey, $apps);
                $h = Dims::int($r['hour']);
                if ($h >= 0 && $h < 24) {
                    $requestHours[$h] += DayFacts::amount('requests', $dims + $derived[$k] + $m);
                }
            }
        } while (count($batch) === 5000);
        $rows = [];
        foreach ($groups as $k => $g) {
            $dims = Dims::normalize($g);
            $rows[] = ['day' => $day] + $dims + ['dims_key' => md5(Canonical::encode($dims))] + $derived[$k] +
                Dims::measures($g);
        }
        unset($groups, $derived);

        // 2. pending adjustments
        $adjust = array_map(fn($r) => (array)$r,
            $c->table('stat_adjust')->where('closed_in_day', 0)->orderBy('id')->get()->all());
        $ids = array_map(fn($r) => Dims::int($r['id']), $adjust);

        // 3. facts, 4. canonical rows, quality
        $facts = DayFacts::compute($c, $day, $rows, $requestHours, self::openDays($c, $day, $now, $nameKey, $apps));
        $canon = Canonical::rows($rows);
        $canonAdjust = Canonical::adjustRows($adjust);
        $counters = self::counters($c);
        [$paused, $pausedRows] = Pauses::forDay($c, $day);
        [$lost, $lostRows] = Standby::lost($c, $day, $now);
        [$recording, $gaps, $recordingRows] = Pauses::recording($c, $day, $lost);
        $pausedRows = array_merge($pausedRows, $recordingRows, $lostRows);
        $quality = self::quality($c, $day, $rows, $adjust, $now, $counters, array_merge($gaps, $paused), $recording);
        $snapshot = $c->table('stat_snapshot')->where('day', $day)->value('digest');
        $snapshot = ($snapshot === null || $snapshot === '') ? null : (string)$snapshot;
        $envId = Keys::envFor($c, $day);

        // 5. digest
        $doc = Canonical::dayDocument($envId, $day, $canon, $canonAdjust, $snapshot, $facts, $quality);
        $digest = Canonical::digest($doc);
        unset($doc);
        $entries = 0;
        foreach ($rows as $r) {
            if ($r['kind'] === 'e') {
                $entries += $r['n'];
            }
        }
        $chain = [
            'day'             => $day,
            'rows'            => count($canon),
            'entries'         => $entries,
            'digest'          => $digest,
            'snapshot_digest' => $snapshot ?? '',
            'facts_digest'    => hash('sha256', Canonical::encode($facts)),
            'adjust_digest'   => hash('sha256', Canonical::encode($canonAdjust)),
            'quality'         => Canonical::encode($quality),
            'day_facts'       => Canonical::encode($facts),
            'version'         => substr((string)(config('app.version') ?: config('df.version') ?: ''), 0, 32),
            'closed_at'       => $now,
        ];
        unset($canon, $canonAdjust);

        // 6. writes only: head and MAC link to the previous day, one chain row per day
        return $lease->transaction(function (Connection $c) use ($day, $now, $rows, $ids, $chain, $envId, $counters,
            $pausedRows) {
            if ($c->table('stat_chain')->where('day', $day)->exists()) {
                return (array)$c->table('stat_chain')->where('day', $day)->first();
            }
            $prev = $c->table('stat_chain')->where('day', '<', $day)->orderBy('day', 'desc')->value('head');
            $prev = ($prev === null || $prev === '') ? Canonical::genesis($envId) : (string)$prev;
            $head = Canonical::head($prev, $chain['digest']);
            $chain = array_merge($chain, [
                'prev_head' => $prev,
                'head'      => $head,
                'mac'       => Canonical::mac($head, Keys::statKey()),
            ]);
            Sql::insert($c, 'stat_day', $rows);
            foreach (Sql::inChunks($ids) as $chunk) {
                $c->table('stat_adjust')->whereIn('id', $chunk)->update(['closed_in_day' => $day]);
            }
            $c->table('stat_chain')->insert($chain);
            Sql::setState($c, 'quality:counters', Canonical::encode($counters), $now);
            foreach (Sql::inChunks($pausedRows) as $chunk) {
                $c->table('stat_state')->whereIn('name', $chunk)->delete();
            }

            return $chain;
        }, $now);
    }

    /**
     * Quality block of a closed day. Counters kept per node (bad, stale, adopted segments, dropped lines, console
     * drops) are reported as their growth since the previous close. $paused (Pauses::forDay()) lists the self-pauses
     * of this day and of earlier days stored after those closed, as "paused" (only when there are any);
     * enabled_all_day is 0 when requests of the day could not be recorded. $recording (Pauses::recording()) says how
     * requests were recorded while the storage was in trouble, as "recording" (only when there is something to say);
     * its part "reduced" is the number of requests counted with fewer facts, the same as fallback_rows.
     */
    public static function quality(Connection $c, int $day, array $rows, array $adjust, int $now,
                                   ?array $counters = null, array $paused = [], array $recording = []): array
    {
        $q = array_fill_keys(array_keys(self::QUALITY_FLAGS), 0);
        $noData = true;
        foreach ($rows as $r) {
            $noData = false;
            if ($r['kind'] !== 'e') {
                continue;
            }
            foreach (self::QUALITY_FLAGS as $k => $bit) {
                if (Dims::int($r['flags']) & $bit) {
                    $q[$k] += Dims::int($r['n']);
                }
            }
        }
        $start = Sql::dayStart($day);
        $segments = (array)$c->table('stat_segment')->whereBetween('ingested_at', [$start, $start + 86399])
            ->selectRaw('COUNT(*) AS c, SUM(' . $c->getQueryGrammar()->wrap('bad_lines') . ') AS b')->first();

        $nodeIds = array_map('intval',
            $c->table('stat_distinct')->where('day', $day)->where('kind', 'node')->pluck('ref_id')->all());
        $nodes = [];
        foreach (Sql::inChunks($nodeIds) as $chunk) {
            foreach ($c->table('stat_node')->whereIn('id', $chunk)->get() as $n) {
                $nodes[] = (array)$n;
            }
        }
        $sapis = [];
        $versions = [];
        $keys = [];
        $skewNodes = 0;
        $maxSkew = 0;
        $unwritable = 0;
        foreach ($nodes as $n) {
            $sapis[(string)$n['sapi']] = true;
            $versions[(string)$n['version']] = true;
            $keys[] = (string)$n['node_key'];
            $skew = abs(Dims::int($n['skew_s']));
            if ($skew > 60) {
                $skewNodes++;
            }
            $maxSkew = max($maxSkew, $skew);
            if (Dims::int($n['storage_ok']) === 0) {
                $unwritable++;
            }
        }
        sort($keys, SORT_STRING);
        $sapis = array_keys($sapis);
        sort($sapis, SORT_STRING);
        $versions = array_values(array_filter(array_keys($versions), fn($v) => $v !== ''));
        sort($versions, SORT_STRING);

        $perHour = [];
        foreach ($c->table('stat_distinct')->where('day', $day)->where('kind', 'node_h')->pluck('ref_id') as $ref) {
            $h = Dims::int($ref) % 100;
            $perHour[$h] = ($perHour[$h] ?? 0) + 1;
        }
        if ($q['fallback_rows'] > 0) {
            $recording['reduced'] = ['n' => $q['fallback_rows']];
        }
        foreach ($recording['gaps'] ?? [] as $i => $g) {
            $recording['gaps'][$i]['nodes'] = max($g['nodes'], count($nodes));
        }
        $delta = self::counterDelta($c, $counters);
        $collapse = json_decode((string)Sql::state($c, 'collapse:' . $day), true);
        $journal = Sql::state($c, 'journal:status');

        return $q + [
                'nodes_seen'               => count($nodes),
                'max_nodes_per_hour'       => $perHour === [] ? 0 : max($perHour),
                'segments'                 => Dims::int($segments['c'] ?? 0),
                'bad_lines'                => Dims::int($segments['b'] ?? 0),
                'bad_segments'             => $delta['bad_segments'],
                'stale_segments'           => $delta['stale_segments'],
                'adopted_segments'         => $delta['adopted_segments'],
                'dropped_lines'            => $delta['dropped_lines'],
                'console_dropped'          => $delta['console_dropped'],
                'late_rows'                => count($adjust),
                'collapsed_rows'           => is_array($collapse) ? Dims::int($collapse['rows'] ?? 0) : 0,
                'collapse_level'           => is_array($collapse) ? Dims::int($collapse['level'] ?? 0) : 0,
                'bucket_backlog_max'       => Dims::int(Sql::state($c, 'backlog:' . $day)),
                'skew_nodes'               => $skewNodes,
                'max_skew_s'               => $maxSkew,
                'storage_unwritable_nodes' => $unwritable,
                'overflow_user'            => Dims::int(Sql::state($c, 'overflow_user:' . $day)),
                'sapis'                    => $sapis,
                'cache_store'              => (string)config('cache.default', ''),
                'db_driver'                => Sql::driver($c),
                'enabled_all_day'          => self::recordedAllDay($day, $paused) ? 1 : 0,
                'journal'                  => ($journal !== null && $journal !== '') ? $journal :
                    (Config::journal() ? 'on' : 'off'),
                'no_data'                  => ($noData && $adjust === []) ? 1 : 0,
                'version_changes'          => $versions,
                'clone_hint'               => substr(hash('sha256', implode(',', $keys)), 0, 16),
            ] + ($paused === [] ? [] : ['paused' => array_values($paused)]) +
            ($recording === [] ? [] : ['recording' => $recording]);
    }

    /**
     * Totals so far of the days after $day that are not due to close yet: [{day, requests, calls, entries}], oldest
     * first. An installation that is shut down before they close has at least reported these figures.
     */
    private static function openDays(Connection $c, int $day, int $now, string $nameKey, array $apps): array
    {
        $by = ['day', 'kind', 'channel', 'origin', 'service_id', 'service_type', 'status', 'stop', 'app_id', 'admin',
            'mcp_method'];
        $g = $c->getQueryGrammar();
        $sel = implode(', ', array_map([$g, 'wrap'], $by)) . ', SUM(' . $g->wrap('n') . ') AS s, SUM(' .
            $g->wrap('units') . ') AS u';
        $out = [];
        foreach ($c->table('stat_hour')->where('day', '>', $day)->where('kind', LineFormat::KIND_ENTRY)->groupBy($by)
                     ->selectRaw($sel)->get() as $r) {
            $r = (array)$r;
            $d = Dims::int($r['day']);
            if (self::due($d, $now, $now)) {
                continue;   // closes in this run or the next one
            }
            $r = ['n' => $r['s'], 'units' => $r['u'], 'tool' => ''] + $r;
            $r += self::derive($r, $nameKey, $apps);
            $out[$d] ??= ['day' => $d, 'requests' => 0, 'calls' => 0, 'entries' => 0];
            foreach (['requests', 'calls', 'entries'] as $view) {
                $out[$d][$view] += DayFacts::amount($view, $r);
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** False when requests of $day could not be recorded on some node. */
    private static function recordedAllDay(int $day, array $paused): bool
    {
        foreach ($paused as $p) {
            if ($p['path'] === 'record' && $p['day'] === $day) {
                return false;
            }
        }

        return true;
    }

    /** Current totals of the per-node counters and console drops. */
    private static function counters(Connection $c): array
    {
        $g = $c->getQueryGrammar();
        $sel = implode(', ', array_map(fn($k) => 'SUM(' . $g->wrap($k) . ') AS ' . $g->wrap($k),
            self::NODE_COUNTERS));
        $r = (array)$c->table('stat_node')->selectRaw($sel)->first();
        $out = [];
        foreach (self::NODE_COUNTERS as $k) {
            $out[$k] = Dims::int($r[$k] ?? 0);
        }
        $out['console_dropped'] = Dims::int(Sql::state($c, 'console_dropped'));

        return $out;
    }

    private static function counterDelta(Connection $c, ?array $cur = null): array
    {
        $cur ??= self::counters($c);
        $prev = json_decode((string)Sql::state($c, 'quality:counters'), true);
        $out = [];
        foreach ($cur as $k => $v) {
            $out[$k] = max(0, $v - (is_array($prev) ? Dims::int($prev[$k] ?? 0) : 0));
        }

        return $out;
    }

}
