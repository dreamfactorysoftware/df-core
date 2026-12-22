<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Activity facts of one day, computed when the day closes (from complete data) and included in its digest: the
 * standard view totals, distinct counts, the busiest hour and node counts, and on the last day of a month the month's
 * figures.
 *
 * The standard views are definitions over the recorded dimensions; nothing is decided when a request is recorded.
 */
final class DayFacts
{
    /** Version of the view definitions below (printed with attestation lines). */
    public const VIEW_VERSION = 1;

    public const REQUEST_CHANNELS = ['api', 'graphql', 'storage'];
    public const CONSOLE_ORIGINS = ['scheduler', 'subscription', 'console'];

    /** Distinct id kinds staged by the flusher (stat_distinct.kind). */
    public const ID_KINDS = ['app', 'role', 'user', 'agent', 'service', 'tool', 'node'];

    /** Entry from outside, reached its service, not a system service. */
    public static function billableBase(array $r): bool
    {
        return $r['kind'] === 'e' && $r['origin'] === 'ext' && $r['stop'] === 'service' &&
            Dims::int($r['is_system']) === 0;
    }

    /**
     * Service request of the REST, GraphQL or storage channel that reached a known service (a service id, or a
     * service hash on rows restored from the journal, which carry the export form only).
     */
    private static function serviceRequest(array $r): bool
    {
        return self::billableBase($r) && in_array($r['channel'], self::REQUEST_CHANNELS, true) &&
            (Dims::int($r['service_id'] ?? 0) > 0 || ($r['service_hash'] ?? '') !== '' || $r['channel'] === 'graphql');
    }

    /**
     * Amount a daily row (stat_day form, with derived columns) contributes to a view; 0 when it is not part of it.
     */
    public static function amount(string $view, array $r): int
    {
        $n = Dims::int($r['n'] ?? 0);
        $status = Dims::int($r['status'] ?? 0);
        $adminUi = ($r['app_class'] ?? '') === 'admin_ui';
        $cached = Dims::int($r['cache_hit'] ?? 0) === 1;

        switch ($view) {
            case 'requests':
            case 'requests_uncached':
                if ($view === 'requests_uncached' && $cached) {
                    return 0;
                }

                return (self::serviceRequest($r) && !in_array($status, [401, 403, 429], true) && !$adminUi) ? $n : 0;
            case 'requests_incl_admin_ui':
                return (self::serviceRequest($r) && !in_array($status, [401, 403, 429], true)) ? $n : 0;
            case 'calls_rest':
            case 'calls_rest_uncached':
                if ($view === 'calls_rest_uncached' && $cached) {
                    return 0;
                }

                return (self::serviceRequest($r) && !$adminUi) ? $n : 0;
            case 'mcp_tool_calls':
            case 'mcp_tool_calls_uncached':
            case 'system_mcp_tool_calls':
                if ($view === 'mcp_tool_calls_uncached' && $cached) {
                    return 0;
                }
                if ($r['channel'] !== 'mcp' || $r['kind'] !== 'e' || $r['origin'] !== 'ext' ||
                    $r['mcp_method'] !== 'tools/call' || $r['stop'] !== 'service') {
                    return 0;
                }
                $isSystemMcp = ($r['service_type'] ?? '') === 'system_mcp' || ($r['type_x'] ?? '') === 'system_mcp';

                return ($view === 'system_mcp_tool_calls') === $isSystemMcp ? Dims::int($r['units'] ?? 0) : 0;
            case 'calls':
                return self::amount('calls_rest', $r) + self::amount('mcp_tool_calls', $r);
            case 'calls_uncached':
                return self::amount('calls_rest_uncached', $r) + self::amount('mcp_tool_calls_uncached', $r);
            case 'ai_gw':
                return ($r['channel'] === 'ai_gw' && $r['kind'] === 'e' && $r['stop'] === 'service') ? $n : 0;
            case 'failed':
                return ($r['kind'] === 'e' && ($status >= 400 || $r['stop'] !== 'service')) ? $n : 0;
            case 'internal':
                return $r['kind'] === 'i' ? $n : 0;
            case 'scripts':
                return $r['kind'] === 'x' ? $n : 0;
            case 'console':
                return ($r['kind'] === 'e' && in_array($r['origin'], self::CONSOLE_ORIGINS, true)) ? $n : 0;
            case 'entries':
                return $r['kind'] === 'e' ? $n : 0;
        }

        return 0;
    }

    public const SUM_VIEWS = [
        'requests', 'requests_incl_admin_ui', 'requests_uncached', 'calls', 'calls_uncached', 'mcp_tool_calls',
        'system_mcp_tool_calls', 'ai_gw', 'failed', 'internal', 'scripts', 'console',
    ];

    /** View totals over daily rows. */
    public static function sums(array $rows): array
    {
        $out = array_fill_keys(self::SUM_VIEWS, 0);
        foreach ($rows as $r) {
            foreach (self::SUM_VIEWS as $v) {
                $out[$v] += self::amount($v, $r);
            }
        }

        return $out;
    }

    /**
     * Facts for day $day. $rows are the day's stat_day rows (with derived columns); $requestHours are its requests per
     * UTC hour and $openDays the totals so far of later days (see DayCloser::openDays()), left out when there are none.
     */
    public static function compute(Connection $c, int $day, array $rows, ?array $requestHours = null,
                                   array $openDays = []): array
    {
        $sum = self::sums($rows);
        $apis = [];
        $tools = [];
        foreach ($rows as $r) {
            if (self::amount('requests', $r) > 0 && ($r['service_hash'] ?? '') !== '') {
                $apis[$r['service_hash']] = true;
            }
            $th = (string)($r['tool_hash'] ?? '');
            if ($th !== '' && $th[0] !== '~' && $r['kind'] === 'e' && $r['channel'] === 'mcp') {
                $tools[$th] = true;
            }
        }
        $distinct = self::distinctCounts($c, $day, $day);
        [$peak, $maxNodesHour, $hours] = self::hourly($c, $day);
        $connectors = self::activeConnectors($c, $rows);
        $node = self::safe(fn() => self::nodeFacts($c, $day));
        $facts = [
            'sum'                => $sum,
            'unique_apis'        => count($apis),
            'tools_used'         => count($tools),
            'active_apps'        => $distinct['app'],
            'active_roles'       => $distinct['role'],
            'active_users'       => $distinct['user'],
            'active_agents'      => $distinct['agent'],
            'active_connectors'  => $connectors === null ? null : $connectors['active'],
            'connectors'         => $connectors,
            'environment'        => $node['environment'] ?? Config::environment(),
            'env'                => $node['env'] ?? null,
            'nodes'              => $node['nodes'] ?? null,
            'traffic'            => self::safe(fn() => self::traffic($c, $day)),
            'capacity'           => $node['capacity'] ?? null,
            'hours'              => $hours,
            'ai'                 => self::ai($c, $day),
            'peak_hour_n'        => $peak,
            'max_nodes_per_hour' => $maxNodesHour,
            'nodes_seen'         => $distinct['node'],
            'month'              => null,
        ];
        if (Sql::day(Sql::dayStart($day) + 86400) % 100 === 1) {
            $facts['month'] = self::month($c, $day, $facts);
        }
        if ($requestHours !== null) {
            $facts['request_hours'] = $requestHours;
        }
        if ($openDays !== []) {
            $facts['open_days'] = $openDays;
        }

        return $facts;
    }

    /**
     * Distinct connectors used on the day: connector keys of the services with requests or calls. The built-in
     * database and services whose target cannot be determined are counted separately. Null when the keys cannot be
     * computed.
     */
    public static function activeConnectors(Connection $c, array $rows): ?array
    {
        $ids = [];
        foreach ($rows as $r) {
            $sid = Dims::int($r['service_id'] ?? 0);
            if ($sid > 0 && (self::amount('requests_incl_admin_ui', $r) > 0 || self::amount('calls', $r) > 0)) {
                $ids[$sid] = ['id' => $sid, 'type' => (string)($r['service_type'] ?? ''), 'active' => 1];
            }
        }
        $classes = [];
        try {
            // the recorded type is used for services deleted since (their target is then unknown)
            $keys = Snapshot::connectorKeys($c, array_keys($ids), DayCloser::nameKey($c),
                Snapshot::services($c) + $ids, $classes);
        } catch (\Throwable $e) {
            return null;
        }
        // classes of the distinct connectors (a target used by two services counts once), unknown per service
        $env = array_fill_keys(['sample', 'nonprod', 'loopback', 'other', 'unknown'], 0);
        $seen = [];
        foreach ($keys as $id => $k) {
            if ($k === null) {
                $env['unknown']++;
            } elseif ($k !== 'builtin' && !isset($seen[$k])) {
                $seen[$k] = true;
                $cls = $classes[$id] ?? 'unknown';
                $env[$cls] = ($env[$cls] ?? 0) + 1;
            }
        }
        $distinct = [];
        $out = ['active' => 0, 'builtin' => 0, 'unresolved' => 0, 'env' => $env];
        foreach ($keys as $k) {
            if ($k === null) {
                $out['unresolved']++;
            } elseif ($k === 'builtin') {
                $out['builtin'] = 1;
            } else {
                $distinct[$k] = true;
            }
        }
        $out['active'] = count($distinct);

        return $out;
    }

    /**
     * AI calls of the day from the AI usage log, by provider type and model (model ids in export form): calls, input
     * and output tokens, errors and cost in millionths of a dollar when the log has a cost column. Null when there is
     * no AI usage log.
     */
    public static function ai(Connection $c, int $day): ?array
    {
        try {
            $schema = $c->getSchemaBuilder();
            if (!$schema->hasTable('ai_usage_log')) {
                return null;
            }
            $hasCost = $schema->hasColumn('ai_usage_log', 'cost_usd');
            $nameKey = DayCloser::nameKey($c);
            $aliases = $schema->hasTable('ai_model_alias') ?
                array_map('strval', $c->table('ai_model_alias')->pluck('name')->all()) : [];
            $types = [];
            foreach ($c->table('service')->get(['id', 'type']) as $s) {
                $s = (array)$s;
                $types[Dims::int($s['id'])] = (string)$s['type'];
            }
            $start = Sql::dayStart($day);
            $g = $c->getQueryGrammar();
            $sel = $g->wrap('service_id') . ' AS sid, ' . $g->wrap('model') . ' AS model, COUNT(*) AS calls, SUM(' .
                $g->wrap('input_tokens') . ') AS tin, SUM(' . $g->wrap('output_tokens') . ') AS tout, SUM(CASE WHEN ' .
                $g->wrap('status') . " <> 'success' THEN 1 ELSE 0 END) AS errs" .
                ($hasCost ? ', SUM(' . $g->wrap('cost_usd') . ') AS cost' : '');
            $rows = $c->table('ai_usage_log')
                ->where('created_at', '>=', gmdate('Y-m-d H:i:s', $start))
                ->where('created_at', '<', gmdate('Y-m-d H:i:s', $start + 86400))
                ->groupBy('service_id', 'model')->selectRaw($sel)->get();
            $out = [];
            foreach ($rows as $r) {
                $r = (array)$r;
                $type = Names::typeX($nameKey, $types[Dims::int($r['sid'])] ?? '');
                $model = Names::modelX($nameKey, (string)$r['model'], $aliases);
                $k = $type . '|' . $model;
                $out[$k] ??= ['type' => $type, 'model' => $model, 'calls' => 0, 'input_tokens' => 0,
                    'output_tokens' => 0, 'errors' => 0, 'cost_musd' => $hasCost ? 0 : null];
                $out[$k]['calls'] += Dims::int($r['calls']);
                $out[$k]['input_tokens'] += Dims::int($r['tin']);
                $out[$k]['output_tokens'] += Dims::int($r['tout']);
                $out[$k]['errors'] += Dims::int($r['errs']);
                if ($hasCost) {
                    $out[$k]['cost_musd'] += (int)round(((float)($r['cost'] ?? 0)) * 1000000);
                }
            }
            ksort($out, SORT_STRING);

            return array_values($out);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** @return array<string,int> distinct ids per kind over [$from, $to] */
    public static function distinctCounts(Connection $c, int $from, int $to): array
    {
        $out = array_fill_keys(self::ID_KINDS, 0);
        $q = $c->table('stat_distinct')->whereBetween('day', [$from, $to]);
        if ($from === $to) {
            foreach ($q->groupBy('kind')->selectRaw($c->getQueryGrammar()->wrap('kind') . ', COUNT(*) AS c')->get()
                     as $r) {
                $r = (array)$r;
                if (isset($out[$r['kind']])) {
                    $out[$r['kind']] = Dims::int($r['c']);
                }
            }

            return $out;
        }
        foreach (self::ID_KINDS as $kind) {
            $out[$kind] = Dims::int($c->table('stat_distinct')->whereBetween('day', [$from, $to])
                ->where('kind', $kind)->distinct()->count('ref_id'));
        }

        return $out;
    }

    /** [busiest hour's entry count, most nodes seen in one hour, entries per UTC hour (24 integers)]. */
    private static function hourly(Connection $c, int $day): array
    {
        $g = $c->getQueryGrammar();
        $hours = array_fill(0, 24, 0);
        foreach ($c->table('stat_hour')->where('day', $day)->where('kind', 'e')->groupBy('hour')
                     ->selectRaw($g->wrap('hour') . ', SUM(' . $g->wrap('n') . ') AS s')->get() as $r) {
            $r = (array)$r;
            $h = Dims::int($r['hour']);
            if ($h >= 0 && $h < 24) {
                $hours[$h] += Dims::int($r['s']);
            }
        }
        $perHour = [];
        foreach ($c->table('stat_distinct')->where('day', $day)->where('kind', 'node_h')->pluck('ref_id') as $ref) {
            $h = Dims::int($ref) % 100;
            $perHour[$h] = ($perHour[$h] ?? 0) + 1;
        }

        return [max($hours), $perHour === [] ? 0 : max($perHour), $hours];
    }

    /** $fn(), or null when it throws (a part of the facts that fails is null and the day still closes). */
    private static function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Guard::caught('day-facts', $e);

            return null;
        }
    }

    /** Test hook: called with the part name before each node part is computed (may throw). */
    public static ?\Closure $beforePart = null;

    /**
     * Facts from the day's nodes: the combined environment, facts.env, facts.nodes and facts.capacity. Each part is
     * null when it fails.
     */
    public static function nodeFacts(Connection $c, int $day): array
    {
        // active nodes: those with a recorded line on the day (stat_distinct node), with entries or with node-hours
        $active = [];
        foreach ($c->table('stat_distinct')->where('day', $day)->where('kind', 'node')->pluck('ref_id') as $id) {
            $active[Dims::int($id)] = true;
        }
        $nodeN = json_decode((string)Sql::state($c, 'node_n:' . $day), true);
        $nodeN = is_array($nodeN) ? $nodeN : [];
        foreach (array_keys($nodeN) as $k) {
            if ((string)$k !== 'other') {
                $active[(int)$k] = true;
            }
        }
        $nodeHours = array_map('intval',
            $c->table('stat_distinct')->where('day', $day)->where('kind', 'node_h')->pluck('ref_id')->all());
        foreach ($nodeHours as $ref) {
            $active[intdiv($ref, 100)] = true;
        }
        unset($active[0]);
        $nodes = EnvFacts::nodeRows($c, array_keys($active));
        $part = function (string $name, callable $fn) {
            return self::safe(function () use ($name, $fn) {
                if (self::$beforePart !== null) {
                    (self::$beforePart)($name);
                }

                return $fn();
            });
        };

        return [
            'environment' => $part('environment', fn() => EnvFacts::combined($nodes, $nodeN, Config::environment())),
            'env'         => $part('env', fn() => EnvFacts::dayEnv($nodes, $nodeN, self::previousSites($c, $day),
                self::recentNodes($c, $day), $day)),
            'nodes'       => $part('nodes', fn() => EnvFacts::keyedNodes($nodes, $nodeN, DayCloser::nameKey($c))),
            'capacity'    => $part('capacity', fn() => EnvFacts::capacity($nodeHours, $nodes)),
        ];
    }

    /** Sites of the latest closed day before $day (null when there is none or it has no site facts). */
    private static function previousSites(Connection $c, int $day): ?array
    {
        $json = $c->table('stat_chain')->where('day', '<', $day)->orderBy('day', 'desc')->value('day_facts');
        $f = json_decode((string)$json, true);
        $sites = $f['env']['sites'] ?? null;
        if (!is_array($sites)) {
            return null;
        }
        $out = [];
        foreach ($sites as $s) {
            if (is_array($s) && ($s['site'] ?? '') !== '') {
                $out[] = (string)$s['site'];
            }
        }

        return $out;
    }

    /**
     * The 1,000 nodes seen last up to the end of $day, for the gap of a site switch (a copy restored from an old
     * backup has old nodes last seen long before).
     */
    private static function recentNodes(Connection $c, int $day): array
    {
        $ids = $c->table('stat_node')->where('last_seen', '<', Sql::dayStart($day) + 86400)
            ->orderBy('last_seen', 'desc')->limit(1000)->pluck('id')->all();

        return EnvFacts::nodeRows($c, $ids);
    }

    /** facts.traffic: the request class histogram and the organic entries per hour of the day (from the fold). */
    public static function traffic(Connection $c, int $day): ?array
    {
        $cls = json_decode((string)Sql::state($c, 'cls:' . $day), true);
        $org = json_decode((string)Sql::state($c, 'org:' . $day), true);
        if (!is_array($cls) && !is_array($org)) {
            return null;
        }
        $classes = [];
        foreach (is_array($cls) ? $cls : [] as $k => $n) {
            if (preg_match('/^a[0-7]h[0-3]c[0-3]k[01]m[01]$/', (string)$k) === 1) {
                $classes[(string)$k] = Dims::int($n);
            }
        }
        ksort($classes, SORT_STRING);
        $hours = (is_array($org) && count($org) === 24) ? array_map([Dims::class, 'int'], array_values($org)) :
            array_fill(0, 24, 0);

        return ['classes' => $classes, 'organic_hours' => $hours];
    }

    /** Month figures, on the close of the month's last day. */
    private static function month(Connection $c, int $day, array $today): array
    {
        $first = intdiv($day, 100) * 100 + 1;
        $distinct = self::distinctCounts($c, $first, $day);
        $requests = $today['sum']['requests'];
        $calls = $today['sum']['calls'];
        $maxNodes = $today['nodes_seen'];
        $maxConnectors = $today['active_connectors'];
        foreach ($c->table('stat_chain')->whereBetween('day', [$first, $day - 1])->pluck('day_facts') as $json) {
            $f = json_decode((string)$json, true);
            if (!is_array($f)) {
                continue;
            }
            $requests += Dims::int($f['sum']['requests'] ?? 0);
            $calls += Dims::int($f['sum']['calls'] ?? 0);
            $maxNodes = max($maxNodes, Dims::int($f['nodes_seen'] ?? 0));
            if (isset($f['active_connectors']) && is_int($f['active_connectors'])) {
                $maxConnectors = max((int)$maxConnectors, $f['active_connectors']);
            }
        }
        $apis = [];
        $q = $c->table('stat_day')->whereBetween('day', [$first, $day])->where('kind', 'e')->where('origin', 'ext')
            ->where('stop', 'service')->where('is_system', 0)->whereIn('channel', self::REQUEST_CHANNELS)
            ->where('service_hash', '<>', '')->where('n', '>', 0)
            ->whereNotIn('status', [401, 403, 429])->where('app_class', '<>', 'admin_ui');
        foreach ($q->distinct()->pluck('service_hash') as $h) {
            $apis[(string)$h] = true;
        }

        return [
            'mau'                   => $distinct['user'],
            'active_apps'           => $distinct['app'],
            'max_active_connectors' => $maxConnectors,
            'unique_apis_month'     => count($apis),
            'max_nodes'             => $maxNodes,
            'requests'              => $requests,
            'calls'                 => $calls,
        ];
    }
}
