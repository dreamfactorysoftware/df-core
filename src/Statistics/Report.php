<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Reading request statistics: the standard views over daily rows, daily and hourly tables for administrators (local
 * names included), the summary, the attestation line, and the report document (the export file and the admin API
 * "report"), which holds the closed days in export form only: keyed hashes instead of names, no ids of apps, roles or
 * users, no host names.
 *
 * Closed days are read from stat_day (plus late adjustments for local tables); open days from stat_hour and the rows
 * still staged in stat_bucket, with the derived columns computed on the fly.
 */
final class Report
{
    /** Days whose rows eachDay() reads at once. */
    public const WINDOW_DAYS = 31;

    /** Views available to daily(); their definitions are in DayFacts::amount(). */
    public const VIEWS = [
        'requests', 'requests_incl_admin_ui', 'calls', 'requests_uncached', 'calls_uncached', 'failed', 'internal',
        'scripts', 'console', 'unique_apis', 'agents',
    ];
    public const GROUP_BY = ['service', 'channel', 'origin', 'status', 'cache_hit', 'app_class', 'verb', 'tool', 'agent'];

    /** Views shown in the summary. */
    public const SUMMARY_VIEWS = ['requests', 'calls', 'failed', 'internal'];

    /** Keys of the report summary. */
    public const SUMMARY_KEYS = [
        'requests', 'calls', 'requests_uncached', 'failed', 'mcp_tool_calls', 'system_mcp_tool_calls', 'ai_gw',
        'unique_apis', 'max_active_connectors', 'max_nodes',
    ];

    // ---- rows ---------------------------------------------------------------------------------------------------

    /**
     * Daily rows (stat_day form with derived columns and local names) of each day in [$from, $to].
     *
     * @return array<int,array> day => rows
     */
    public static function dayRows(Connection $c, int $from, int $to): array
    {
        $closed = [];
        foreach ($c->table('stat_chain')->whereBetween('day', [$from, $to])->pluck('day') as $d) {
            $closed[Dims::int($d)] = true;
        }
        $out = [];
        for ($d = $from; $d <= $to; $d = Sql::nextDay($d)) {
            $out[$d] = [];
        }
        foreach ($c->table('stat_day')->whereBetween('day', [$from, $to])->orderBy('id')->get() as $r) {
            $r = (array)$r;
            $out[Dims::int($r['day'])][] = $r;
        }
        // late adjustments count on their original day (local view)
        foreach ($c->table('stat_adjust')->whereBetween('day', [$from, $to])->orderBy('id')->get() as $r) {
            $r = (array)$r;
            $out[Dims::int($r['day'])][] = $r;
        }
        $open = array_values(array_filter(array_keys($out), fn($d) => !isset($closed[$d])));
        if ($open !== []) {
            $derive = self::deriver($c);
            foreach (['stat_hour', 'stat_bucket'] as $t) {
                foreach (Sql::inChunks($open) as $chunk) {
                    foreach ($c->table($t)->whereIn('day', $chunk)->get() as $r) {
                        $r = (array)$r;
                        $dims = Dims::normalize($r);
                        $out[Dims::int($r['day'])][] = ['day' => Dims::int($r['day']), 'hour' => Dims::int($r['hour'])]
                            + $dims + $derive($dims) + Dims::measures($r);
                    }
                }
            }
        }

        return $out;
    }

    /**
     * dayRows() of [$from, $to], read a month at most at a time, so a long range never holds all its rows in memory.
     *
     * @return \Generator<int,array> day => rows
     */
    public static function eachDay(Connection $c, int $from, int $to): \Generator
    {
        $d = $from;
        while ($d <= $to) {
            $end = $d;
            for ($i = 1; $i < self::WINDOW_DAYS && $end < $to; $i++) {
                $end = Sql::nextDay($end);
            }
            foreach (self::dayRows($c, $d, $end) as $day => $rows) {
                yield $day => $rows;
            }
            $d = Sql::nextDay($end);
        }
    }

    /**
     * A memoising derive() for rows of open days. Without the name salt (see dayClose()) the rows of open days are
     * still shown: their keyed names then use a key that lives only for this read, which is enough to count and
     * group them in it; nothing derived with it is stored.
     */
    private static function deriver(Connection $c): \Closure
    {
        try {
            $nameKey = DayCloser::nameKey($c);
        } catch (\RuntimeException $e) {
            if (self::dayClose($c)['status'] === 'ok') {
                throw $e;
            }
            $nameKey = Keys::deriveNameKey(base64_encode(random_bytes(32)));
        }
        $apps = DayCloser::builtinApps($c);
        $memo = [];

        return function (array $dims) use ($nameKey, $apps, &$memo) {
            $k = $dims['service_type'] . '|' . $dims['service_id'] . '|' . $dims['app_id'] . '|' . $dims['admin'] .
                '|' . $dims['tool'];

            return $memo[$k] ??= DayCloser::derive($dims, $nameKey, $apps);
        };
    }

    /** Amount of one row in a view (unique_apis: 1 per row with requests; agents: calls with agent = 1). */
    public static function amount(string $view, array $r): int
    {
        if ($view === 'unique_apis') {
            return DayFacts::amount('requests', $r) > 0 ? 1 : 0;
        }
        if ($view === 'agents') {
            return Dims::int($r['agent'] ?? 0) === 1 ? DayFacts::amount('calls', $r) : 0;
        }

        return DayFacts::amount($view, $r);
    }

    /** Totals of several views over rows (unique_apis counts distinct services). */
    public static function totals(array $rows, array $views): array
    {
        $out = array_fill_keys($views, 0);
        $apis = [];
        foreach ($rows as $r) {
            foreach ($views as $v) {
                if ($v === 'unique_apis') {
                    if (self::amount($v, $r) > 0) {
                        $apis[self::serviceKey($r)] = true;
                    }
                } else {
                    $out[$v] += self::amount($v, $r);
                }
            }
        }
        if (in_array('unique_apis', $views, true)) {
            $out['unique_apis'] = count($apis);
        }

        return $out;
    }

    private static function serviceKey(array $r): string
    {
        $id = Dims::int($r['service_id'] ?? 0);

        return $id > 0 ? 'id:' . $id : 'h:' . ($r['service_hash'] ?? '');
    }

    /**
     * Rows of a view per day, grouped by the given dimensions (local names included).
     *
     * @return array list of ['day' => D, <group columns>, 'value' => n]
     */
    public static function daily(Connection $c, int $from, int $to, string $view, array $groupBy = []): array
    {
        if (!in_array($view, self::VIEWS, true)) {
            throw new \InvalidArgumentException('Unknown view.');
        }
        $groupBy = array_values(array_intersect(self::GROUP_BY, $groupBy));
        $out = [];
        foreach (self::eachDay($c, $from, $to) as $day => $rows) {
            $groups = [];
            foreach ($rows as $r) {
                $v = self::amount($view, $r);
                if ($v === 0) {
                    continue;
                }
                $cols = ['day' => $day];
                foreach ($groupBy as $g) {
                    switch ($g) {
                        case 'service':
                            $cols['service_id'] = Dims::int($r['service_id'] ?? 0);
                            $cols['service_name'] = (string)($r['service_name'] ?? '');
                            $cols['service_type'] = (string)($r['service_type'] ?? '') !== '' ?
                                (string)$r['service_type'] : (string)($r['type_x'] ?? '');
                            if ($cols['service_id'] === 0 && ($r['service_hash'] ?? '') !== '') {
                                $cols['service_hash'] = (string)$r['service_hash'];
                            }
                            break;
                        case 'status':
                        case 'cache_hit':
                        case 'agent':
                            $cols[$g] = Dims::int($r[$g] ?? 0);
                            break;
                        case 'tool':
                            $cols['tool'] = (string)($r['tool'] ?? '') !== '' ? (string)$r['tool'] :
                                (string)($r['tool_hash'] ?? '');
                            break;
                        default:
                            $cols[$g] = (string)($r[$g] ?? '');
                    }
                }
                $k = json_encode($cols);
                if ($view === 'unique_apis') {
                    $groups[$k]['cols'] = $cols;
                    $groups[$k]['apis'][self::serviceKey($r)] = true;
                } else {
                    $groups[$k]['cols'] = $cols;
                    $groups[$k]['value'] = ($groups[$k]['value'] ?? 0) + $v;
                }
            }
            ksort($groups, SORT_STRING);
            foreach ($groups as $g) {
                $out[] = $g['cols'] + ['value' => $view === 'unique_apis' ? count($g['apis']) : $g['value']];
            }
        }

        return $out;
    }

    /** Hourly totals of one day (from stat_hour, kept 35 days). */
    public static function hourly(Connection $c, int $day): array
    {
        $derive = self::deriver($c);
        $hours = [];
        foreach ($c->table('stat_hour')->where('day', $day)->get() as $r) {
            $r = (array)$r;
            $h = Dims::int($r['hour']);
            $dims = Dims::normalize($r);
            $row = $dims + $derive($dims) + Dims::measures($r);
            $hours[$h] ??= ['hour' => $h, 'entries' => 0] + array_fill_keys(self::SUMMARY_VIEWS, 0);
            $hours[$h]['entries'] += DayFacts::amount('entries', $row);
            foreach (self::SUMMARY_VIEWS as $v) {
                $hours[$h][$v] += self::amount($v, $row);
            }
        }
        ksort($hours);

        return array_values($hours);
    }

    /** The administrator summary: today, the last 7 days, month to date, integrity, last month's attestation. */
    public static function summary(Connection $c, int $now): array
    {
        $today = Sql::day($now);
        $from7 = Sql::day($now - 7 * 86400);
        $monthStart = intdiv($today, 100) * 100 + 1;
        $from = min($from7, $monthStart);
        $rows = self::dayRows($c, $from, $today);
        $closed = [];
        foreach ($c->table('stat_chain')->whereBetween('day', [$from, $today])->pluck('day') as $d) {
            $closed[Dims::int($d)] = true;
        }
        $views = array_merge(self::SUMMARY_VIEWS, ['unique_apis']);
        $days = [];
        $month = array_fill_keys($views, 0);
        $monthRows = [];
        foreach ($rows as $d => $list) {
            if ($d >= $from7 && $d < $today) {
                $days[] = ['day' => $d, 'closed' => isset($closed[$d]) ? 1 : 0] + self::totals($list, $views);
            }
            if ($d >= $monthStart) {
                foreach ($list as $r) {
                    $monthRows[] = $r;
                }
            }
        }
        $month = self::totals($monthRows, $views);
        $lastHead = $c->table('stat_chain')->orderBy('day', 'desc')->first(['day', 'head']);
        $lastHead = $lastHead === null ? null : (array)$lastHead;
        $prevMonth = intdiv(Sql::day(Sql::dayStart($monthStart) - 86400), 100);

        return [
            'environment'   => Config::environment(),
            'today'         => ['day' => $today, 'closed' => 0] + self::totals($rows[$today] ?? [], $views),
            'last_7_days'   => $days,
            'month_to_date' => ['month' => sprintf('%04d-%02d', intdiv($today, 10000), intdiv($today, 100) % 100)]
                + $month,
            'integrity'     => [
                'last_closed_day' => $lastHead === null ? null : Dims::int($lastHead['day']),
                'head'            => $lastHead === null ? null : (string)$lastHead['head'],
                'journal'         => (string)(Sql::state($c, Journal::STATUS) ?? (Config::journal() ? 'on' : 'off')),
                'last_verify'     => json_decode((string)Sql::state($c, 'verify:last'), true),
            ],
            'environments'  => self::environment($c, $now),
            'storage'       => self::storage($c, $now),
            'day_close'     => self::dayClose($c),
            'attestation'   => self::attestation($c, sprintf('%04d-%02d', intdiv($prevMonth, 100), $prevMonth % 100),
                true, $now)['line'] ?? null,
        ];
    }

    /**
     * Whether days can be closed: 'ok'; 'pending' (reason identity_pending) before the first rollup has created the
     * installation identity; or 'stopped' with the reason. The name salt row keys the service and connector names of
     * every closed day; once a day has been closed it is never recreated, because a new salt would make the names of
     * later days unrelated to earlier ones, so without it no day closes until it is restored.
     *
     * @return array{status:string,reason:?string}
     */
    public static function dayClose(Connection $c): array
    {
        $salt = Sql::state($c, 'name_salt');
        if ($salt === null || $salt === '') {
            if (!$c->table('stat_chain')->exists()) {
                return ['status' => 'pending', 'reason' => 'identity_pending'];
            }

            return ['status' => 'stopped', 'reason' => 'name_salt_missing'];
        }

        return ['status' => 'ok', 'reason' => null];
    }

    /** Most nodes listed by environment(). */
    public const ENV_NODES = 50;
    /** Closed days looked at for the restored, moved or copied database notice. */
    public const COPY_NOTICE_DAYS = 7;

    /**
     * Declared environments for the status and the summary: this node's declaration, the combined declaration of
     * the nodes seen in the last 24 hours, each of those nodes (up to ENV_NODES; '?' when its facts are not known)
     * and warnings:
     * - nodes_disagree: nodes declare production and non-production;
     * - nodes_undeclared: some nodes declare an environment and others do not;
     * - value_not_recognised: a node was given a DF_STATS_ENVIRONMENT value that is not recognised;
     * - database_copied: on a recent closed day the nodes wrote to another database (site) than the day before, none
     *   of them had written to the previous one, and more than an hour passed in between, as after a restore, a move
     *   or a copy of the system database. If this is a separate installation (for example a test copy),
     *   df:stats new-env gives it its own id; for a restore or move of this installation nothing is needed. Not shown
     *   when df:stats new-env was run since.
     */
    public static function environment(Connection $c, int $now): array
    {
        [$declared, $alias] = Config::declaration();
        $out = [
            'this_node' => ['declared' => $declared, 'alias' => $alias],
            'combined'  => null,
            'nodes'     => [],
            'warnings'  => [],
            'copy'      => null,
        ];
        $warn = [];
        if ($alias === 'other') {
            $warn['value_not_recognised'] = true;
        }
        try {
            $rows = [];
            $ids = $c->table('stat_node')->where('last_seen', '>=', $now - 86400)->orderBy('last_seen', 'desc')
                ->limit(self::ENV_NODES)->pluck('id')->all();
            $rows = EnvFacts::nodeRows($c, $ids);
            $out['combined'] = Snapshot::environment($c, $now);
            $values = [];
            foreach ($rows as $id => $n) {
                $e = $n['env'];
                $d = EnvFacts::declared($n);
                $out['nodes'][] = [
                    'node'      => $id,
                    'hostname'  => (string)($n['hostname'] ?? ''),
                    'declared'  => $d === 'unknown' ? '?' : $d,
                    'alias'     => is_array($e) ? (string)($e['alias'] ?? '') : '?',
                    'platform'  => is_array($e) ? (string)($e['platform'] ?? '') : '?',
                    'last_seen' => Dims::int($n['last_seen'] ?? 0),
                ];
                if ($d !== 'unknown') {
                    $values[$d] = true;
                }
                if (is_array($e) && ($e['alias'] ?? '') === 'other') {
                    $warn['value_not_recognised'] = true;
                }
            }
            if (isset($values['production'], $values['non-production'])) {
                $warn['nodes_disagree'] = true;
            }
            if (isset($values[Config::DEFAULT_ENVIRONMENT]) && count($values) > 1) {
                $warn['nodes_undeclared'] = true;
            }
        } catch (\Throwable $e) {
            // stat_node without the env column or unreadable: the declarations show as unknown
        }
        try {
            $out['copy'] = self::copyNotice($c);
            if ($out['copy'] !== null) {
                $warn['database_copied'] = true;
            }
        } catch (\Throwable $e) {
        }
        $out['warnings'] = array_keys($warn);
        sort($out['warnings']);

        return $out;
    }

    /** The latest of the last COPY_NOTICE_DAYS closed days whose facts say the system database was copied, or null. */
    public static function copyNotice(Connection $c): ?array
    {
        $since = Dims::int($c->table('stat_state')->where('name', 'parent_env_id')->value('updated_at'));
        foreach ($c->table('stat_chain')->orderBy('day', 'desc')->limit(self::COPY_NOTICE_DAYS)
                     ->get(['day', 'day_facts']) as $r) {
            $r = (array)$r;
            $f = json_decode((string)$r['day_facts'], true);
            $env = is_array($f) ? ($f['env'] ?? null) : null;
            if (EnvFacts::copyNotice(is_array($env) ? $env : null)) {
                $day = Dims::int($r['day']);
                if ($since >= Sql::dayStart($day)) {
                    return null;
                }

                return ['day' => $day, 'gap_s' => Dims::int($env['site_gap_s'] ?? 0)];
            }
        }

        return null;
    }

    /**
     * The installation identity: its id (null until the first rollup creates it), the parent id after
     * df:stats new-env, and the first day.
     */
    public static function identity(Connection $c): array
    {
        $env = Sql::state($c, 'env_id');
        $parent = Sql::state($c, 'parent_env_id');

        return [
            'env_id'        => ($env === null || $env === '') ? null : $env,
            'parent_env_id' => ($parent === null || $parent === '') ? null : $parent,
            'first_day'     => Dims::int(Sql::state($c, 'first_day')) ?: null,
            'status'        => Keys::hasIdentity($c) ? 'ok' : 'pending',
        ];
    }

    /**
     * Buffer storage health: nodes seen in the last day whose storage was slow or not writable at their last flush
     * (their requests go to memory and are stored from there), and where this node records: 'ok' (its configured
     * directory) or 'memory'; without a private directory (see Recorder::memory()) 'ok', 'temp_dir' or 'none'.
     */
    public static function storage(Connection $c, int $now): array
    {
        $configured = Config::path();
        if (Recorder::memory(false) !== null) {
            $local = Standby::hold() === null &&
                Standby::withStorage(fn() => Flusher::writableDir($configured), true) ? 'ok' : 'memory';
        } else {
            $local = Flusher::writableDir($configured) ? 'ok' : (Flusher::storageOk() ? 'temp_dir' : 'none');
        }

        return [
            'this_node'        => $local,
            'path'             => $configured,
            'unwritable_nodes' => Dims::int($c->table('stat_node')->where('storage_ok', 0)
                ->where('last_seen', '>=', $now - 86400)->count()),
        ];
    }

    // ---- report document ----------------------------------------------------------------------------------------

    /** The export form of one closed day as it appears in the report. */
    public static function exportDay(Connection $c, array $chain): array
    {
        $doc = Verifier::document($c, $chain);
        $day = Dims::int($chain['day']);
        $snap = $c->table('stat_snapshot')->where('day', $day)->value('doc');
        $out = [
            'day'       => $day,
            'rows'      => $doc['rows'],
            'adjust'    => $doc['adjust'],
            'snapshot'  => ($snap === null || $snap === '') ? null : json_decode((string)$snap, true),
            'facts'     => $doc['facts'],
            'quality'   => $doc['quality'],
            'digest'    => (string)$chain['digest'],
            'prev_head' => (string)$chain['prev_head'],
            'head'      => (string)$chain['head'],
        ];
        if ($doc['env'] !== (string)Sql::state($c, 'env_id')) {
            $out['env'] = $doc['env'];   // closed before df:stats new-env
        }
        if ($out['snapshot'] === null && (string)$chain['snapshot_digest'] !== '') {
            $out['snapshot_digest'] = (string)$chain['snapshot_digest'];
        }

        return $out;
    }

    /**
     * First day of the retention period at $now: the rows of earlier days are removed (Rollup::prune()), while their
     * chain rows stay, so such a day could no longer be exported as it was closed.
     */
    public static function keptFrom(int $now): int
    {
        return Sql::day($now - Config::retentionDays() * 86400);
    }

    /** Closed days in [$from, $to] in export form, oldest first. */
    public static function exportDays(Connection $c, int $from, int $to): array
    {
        $out = [];
        foreach ($c->table('stat_chain')->whereBetween('day', [$from, $to])->orderBy('day')->get() as $ch) {
            $out[] = self::exportDay($c, (array)$ch);
        }

        return $out;
    }

    /** Report summary recomputed from exported days (rows and adjustments). */
    public static function summaryOfDays(array $days): array
    {
        $out = array_fill_keys(self::SUMMARY_KEYS, 0);
        $apis = [];
        foreach ($days as $d) {
            $list = [];
            foreach ((array)($d['rows'] ?? []) as $r) {
                $list[] = Verifier::fromCanonical((array)$r, 0);
            }
            foreach ((array)($d['adjust'] ?? []) as $r) {
                $list[] = Verifier::fromCanonical((array)$r, 1);
            }
            foreach ($list as $r) {
                foreach (['requests', 'calls', 'requests_uncached', 'failed', 'mcp_tool_calls', 'system_mcp_tool_calls',
                             'ai_gw'] as $v) {
                    $out[$v] += DayFacts::amount($v, $r);
                }
                if (DayFacts::amount('requests', $r) > 0 && $r['service_hash'] !== '') {
                    $apis[$r['service_hash']] = true;
                }
            }
            $f = (array)($d['facts'] ?? []);
            $out['max_active_connectors'] = max($out['max_active_connectors'], Dims::int($f['active_connectors'] ?? 0));
            $out['max_nodes'] = max($out['max_nodes'], Dims::int($f['nodes_seen'] ?? 0));
        }
        $out['unique_apis'] = count($apis);

        return $out;
    }

    /**
     * The report document for closed days in [$from, $to] (the export file, the admin API "report" and the body of
     * the licence report submission). Signed with the install key when ext-sodium is available. Days before the
     * retention period (keptFrom()) are left out: their rows are no longer kept.
     */
    public static function payload(Connection $c, int $from, int $to, ?int $now = null, ?array $days = null): array
    {
        $now ??= time();
        $days ??= self::exportDays($c, max($from, self::keptFrom($now)), $to);
        $edition = null;
        try {
            $edition = Snapshot::edition();
        } catch (\Throwable $e) {
        }
        $ack = self::ack($c);
        $verify = Verifier::verify($c, ['from' => $from, 'to' => $to]);
        $last = $days === [] ? null : $days[count($days) - 1];
        $p = [
            'payload'         => 'df-stat',
            'payload_version' => 1,
            'env_id'          => (($v = Sql::state($c, 'env_id')) === null || $v === '') ? null : $v,
            'parent_env_id'   => (($v = Sql::state($c, 'parent_env_id')) === null || $v === '') ? null : $v,
            'install_pk'      => Keys::installPublicKey($c),
            'install_ref'     => Keys::installRef($c),
            'product'         => [
                'version'            => (string)(config('app.version') ?: config('df.version') ?: ''),
                'edition'            => $edition['level'] ?? null,
                'is_trial'           => (bool)($edition['is_trial'] ?? false),
                'license_key_sha256' => $edition['license_key_sha256'] ?? null,
            ],
            'environment'     => self::periodEnvironment($days) ?? Config::environment(),
            'generated_at'    => $now,
            'period'          => ['from' => $from, 'to' => $to],
            'days'            => $days,
            'summary'         => self::summaryOfDays($days),
            'integrity'       => [
                'first_day' => Dims::int(Sql::state($c, 'first_day')),
                'head'      => $last === null ? null : $last['head'],
                'ack_head'  => $ack['ack_head'] ?? null,
                'ack_day'   => $ack['ack_day'] ?? null,
                'journal'   => $verify['journal'],
                'verify'    => Verifier::word($verify),
            ],
            'attestation'     => null,
        ];
        if (intdiv($from, 100) === intdiv($to, 100)) {
            $att = self::attestationFor((string)$p['env_id'], intdiv($to, 100), $days, true, $c, $now);
            $p['attestation'] = $att['line'];
        }
        // after df:stats rekey: the previous key's statement for the current key, until a report with it is
        // acknowledged (Keys::rekey())
        $change = Keys::changeStatement($c);
        if ($change !== null && $change['new_pk'] === $p['install_pk']) {
            $p['install_pk_change'] = $change;
        }
        $sig = Keys::sign($c, self::signedMessage($p));
        if ($sig !== null) {
            $p['signature'] = $sig;
        }

        return $p;
    }

    /** The bytes the report signature is computed over: sha256 of the canonical document without the signature. */
    public static function signedMessage(array $p): string
    {
        unset($p['signature']);

        return hash('sha256', Canonical::encode($p), true);
    }

    /** The latest acknowledgement (imported or received), or null. */
    public static function ack(Connection $c): ?array
    {
        $best = null;
        foreach ([json_decode((string)Sql::state($c, 'ack:last'), true),
                     json_decode((string)Sql::state($c, 'checkin:state'), true)] as $a) {
            if (is_array($a) && !empty($a['ack_head']) && Dims::int($a['ack_day'] ?? 0) > 0 &&
                ($best === null || Dims::int($a['ack_day']) > $best['ack_day'])) {
                $best = ['ack_day' => Dims::int($a['ack_day']), 'ack_head' => (string)$a['ack_head']];
            }
        }

        return $best;
    }

    // ---- attestation ------------------------------------------------------------------------------------------

    /**
     * The attestation line of a month ('YYYY-MM'):
     * DF-STAT v2 <env id, 12 hex> <YYYY-MM> rv=<view version> days=<closed>/<in month> requests=<n> calls=<n>
     * env=<p|n|u|m> site=<6 hex|-> head=<16 hex> [open=<n>] chk=<4 hex>
     * env is the declared environment covering the most entries of the month (periodEnvironment(): production,
     * non-production, unspecified or mixed), site the start of the site id with the most node-days (periodSite()).
     * A month with open days is refused unless $partial. Lines of version 1 (without env= and site=) still validate.
     *
     * @return array ['line' => string|null, 'open' => int, 'error' => string|null]
     */
    public static function attestation(Connection $c, string $month, bool $partial = false, ?int $now = null): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $m) || (int)$m[2] < 1 || (int)$m[2] > 12) {
            return ['line' => null, 'open' => 0, 'error' => 'invalid_month'];
        }
        $ym = (int)($m[1] . $m[2]);
        // a fully closed month never changes: its line is kept in stat_state
        $last = json_decode((string)Sql::state($c, 'attest:last'), true);
        // a line kept in an older format is computed again
        if (is_array($last) && ($last['month'] ?? '') === $month && is_string($last['line'] ?? null) &&
            str_starts_with($last['line'], self::ATTESTATION_PREFIX . ' ') &&
            ($last['head'] ?? '') === (string)$c->table('stat_chain')->whereBetween('day', [$ym * 100 + 1, $ym * 100 + 31])
                ->orderBy('day', 'desc')->value('head')) {
            return ['line' => $last['line'], 'open' => 0, 'error' => null];
        }
        $days = self::exportDays($c, $ym * 100 + 1, $ym * 100 + 31);
        $r = self::attestationFor((string)Sql::state($c, 'env_id'), $ym, $days, $partial, $c, $now ?? time());
        if ($r['line'] !== null && $r['open'] === 0) {
            try {
                Sql::setState($c, 'attest:last', Canonical::encode(['month' => $month, 'line' => $r['line'],
                    'head' => (string)$days[count($days) - 1]['head']]));
            } catch (\Throwable $e) {
            }
        }

        return $r;
    }

    private static function attestationFor(string $envId, int $ym, array $days, bool $partial, Connection $c,
        int $now): array
    {
        $inMonth = (int)gmdate('t', gmmktime(0, 0, 0, $ym % 100, 1, intdiv($ym, 100)));
        $first = Dims::int(Sql::state($c, 'first_day'));
        // days before statistics started are not open: they can never be closed
        $expected = 0;
        for ($d = 1; $d <= $inMonth; $d++) {
            if ($ym * 100 + $d >= $first) {
                $expected++;
            }
        }
        $closed = count($days);
        $open = max(0, $expected - $closed);
        if ($open > 0 && !$partial) {
            return ['line' => null, 'open' => $open, 'error' => 'open_days'];
        }
        if ($closed === 0) {
            return ['line' => null, 'open' => $open, 'error' => 'no_closed_days'];
        }
        $sum = self::summaryOfDays($days);
        $head = (string)$days[$closed - 1]['head'];
        $env = self::periodEnvironment($days) ?? Config::DEFAULT_ENVIRONMENT;
        $site = self::periodSite($days);
        $line = sprintf(self::ATTESTATION_PREFIX . ' %s %04d-%02d rv=%d days=%d/%d requests=%d calls=%d env=%s ' .
            'site=%s head=%s', substr(str_replace('-', '', $envId), 0, 12), intdiv($ym, 100), $ym % 100,
            DayFacts::VIEW_VERSION, $closed, $inMonth, $sum['requests'], $sum['calls'], self::ENV_LETTERS[$env] ?? 'u',
            $site === '' ? '-' : substr($site, 0, 6), substr($head, 0, 16));
        if ($open > 0) {
            $line .= ' open=' . $open;
        }
        $line .= ' chk=' . substr(hash('sha256', $line), 0, 4);

        return ['line' => $line, 'open' => $open, 'error' => null];
    }

    /** Format of the attestation lines written now (lines of version 1 still validate). */
    public const ATTESTATION_PREFIX = 'DF-STAT v2';
    /** env= letter of a combined environment. */
    public const ENV_LETTERS = ['production' => 'p', 'non-production' => 'n', 'unspecified' => 'u', 'mixed' => 'm'];

    /**
     * Declared environment of a set of closed days: the declaration covering the most entries (facts.env.declared;
     * nodes without facts count as unspecified), or mixed when production and non-production each cover more than a
     * tenth of them. Days closed without facts.env count with their facts.environment. Null when no day says.
     */
    public static function periodEnvironment(array $days): ?string
    {
        $by = [];
        foreach ($days as $d) {
            $f = $d['facts'] ?? null;
            if (!is_array($f)) {
                continue;
            }
            $declared = $f['env']['declared'] ?? null;
            if (is_array($declared) && $declared !== []) {
                foreach ($declared as $value => $v) {
                    $value = in_array($value, Config::ENVIRONMENTS, true) ? $value : Config::DEFAULT_ENVIRONMENT;
                    $by[$value] = ($by[$value] ?? 0) + max(1, Dims::int(is_array($v) ? ($v['entries'] ?? 0) : 0));
                }
            } elseif (is_string($f['environment'] ?? null) &&
                in_array($f['environment'], Config::ENVIRONMENTS, true)) {
                $by[$f['environment']] = ($by[$f['environment']] ?? 0) +
                    max(1, Dims::int($f['sum']['requests'] ?? 0));
            }
        }
        $total = array_sum($by);
        if ($total === 0) {
            return null;
        }
        if (($by['production'] ?? 0) > $total * EnvFacts::MIXED_SHARE &&
            ($by['non-production'] ?? 0) > $total * EnvFacts::MIXED_SHARE) {
            return 'mixed';
        }
        $max = max($by);
        foreach (['production', 'non-production', Config::DEFAULT_ENVIRONMENT] as $v) {
            if (($by[$v] ?? -1) === $max) {
                return $v;
            }
        }

        return Config::DEFAULT_ENVIRONMENT;
    }

    /** The site with the most node-days over a set of closed days (facts.env.sites); '' when none is known. */
    public static function periodSite(array $days): string
    {
        $by = [];
        foreach ($days as $d) {
            foreach ((array)($d['facts']['env']['sites'] ?? []) as $s) {
                $site = is_array($s) ? (string)($s['site'] ?? '') : '';
                if (preg_match('/^[0-9a-f]{16}$/', $site) === 1) {
                    $by[$site] = ($by[$site] ?? 0) + max(1, Dims::int($s['nodes'] ?? 0));
                }
            }
        }
        if ($by === []) {
            return '';
        }
        uksort($by, fn($a, $b) => [$by[$b], $a] <=> [$by[$a], $b]);

        return (string)array_key_first($by);
    }

    /** True when an attestation line (version 1 or 2) is well formed and its check characters match. */
    public static function attestationLineValid(string $line): bool
    {
        if (!preg_match('/^(DF-STAT v1 [0-9a-f]{12} \d{4}-\d{2} rv=\d+ days=\d+\/\d+ requests=\d+ calls=\d+ ' .
                'head=[0-9a-f]{16}(?: open=\d+)?) chk=([0-9a-f]{4})$/', trim($line), $m) &&
            !preg_match('/^(DF-STAT v2 [0-9a-f]{12} \d{4}-\d{2} rv=\d+ days=\d+\/\d+ requests=\d+ calls=\d+ ' .
                'env=[pnum] site=(?:[0-9a-f]{6}|-) head=[0-9a-f]{16}(?: open=\d+)?) chk=([0-9a-f]{4})$/', trim($line),
                $m)) {
            return false;
        }

        return substr(hash('sha256', $m[1]), 0, 4) === $m[2];
    }
}
