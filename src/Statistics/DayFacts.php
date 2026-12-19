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
     * Facts for day $day. $rows are the day's stat_day rows (with derived columns).
     */
    public static function compute(Connection $c, int $day, array $rows): array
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
        [$peak, $maxNodesHour] = self::hourly($c, $day);
        $connectors = self::activeConnectors($c, $rows);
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
            'environment'        => Config::environment(),
            'ai'                 => self::ai($c, $day),
            'peak_hour_n'        => $peak,
            'max_nodes_per_hour' => $maxNodesHour,
            'nodes_seen'         => $distinct['node'],
            'month'              => null,
        ];
        if (Sql::day(Sql::dayStart($day) + 86400) % 100 === 1) {
            $facts['month'] = self::month($c, $day, $facts);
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
        try {
            // the recorded type is used for services deleted since (their target is then unknown)
            $keys = Snapshot::connectorKeys($c, array_keys($ids), DayCloser::nameKey($c),
                Snapshot::services($c) + $ids);
        } catch (\Throwable $e) {
            return null;
        }
        $distinct = [];
        $out = ['active' => 0, 'builtin' => 0, 'unresolved' => 0];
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

    /** [busiest hour's entry count, most nodes seen in one hour]. */
    private static function hourly(Connection $c, int $day): array
    {
        $g = $c->getQueryGrammar();
        $peak = 0;
        foreach ($c->table('stat_hour')->where('day', $day)->where('kind', 'e')->groupBy('hour')
                     ->selectRaw($g->wrap('hour') . ', SUM(' . $g->wrap('n') . ') AS s')->get() as $r) {
            $peak = max($peak, Dims::int(((array)$r)['s']));
        }
        $perHour = [];
        foreach ($c->table('stat_distinct')->where('day', $day)->where('kind', 'node_h')->pluck('ref_id') as $ref) {
            $h = Dims::int($ref) % 100;
            $perHour[$h] = ($perHour[$h] ?? 0) + 1;
        }

        return [$peak, $perHour === [] ? 0 : max($perHour)];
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
