<?php

namespace DreamFactory\Core\Statistics;

use DreamFactory\Core\Utility\Environment;
use Illuminate\Database\Connection;

/**
 * The daily inventory document: configuration-state facts of the instance taken at the first rollup of a UTC day
 * (edition, versions, platform, nodes, services, connectors, users, apps, roles, scripts and feature counts, table
 * sizes). It holds counts and keyed hashes only, never names, and is stored as canonical JSON in stat_snapshot with
 * its sha256, which is part of that day's digest.
 *
 * Every section degrades on its own: a missing table or package gives null, never an error.
 */
final class Snapshot
{
    public const VERSION = 1;

    /** Connector classes that count as connectors. */
    public const CONNECTOR_CLASSES = ['database', 'file_remote', 'remote_api'];

    /**
     * Test hook: fn(int $serviceId): ?array returning a service's configuration. The default reads it through the
     * Service model (which knows each type's configuration table).
     */
    public static ?\Closure $configs = null;

    /** @var array<string,bool> table => exists, per run */
    private static array $tables = [];

    /** Takes today's snapshot when there is none yet. Returns true when one was written. */
    public static function takeIfMissing(Lease $lease, int $now): bool
    {
        $c = $lease->connection();
        $day = Sql::day($now);
        if ($c->table('stat_snapshot')->where('day', $day)->exists()) {
            return false;
        }
        $doc = self::build($c, $now);
        $json = Canonical::encode($doc);
        $digest = hash('sha256', $json);

        return (bool)$lease->transaction(function (Connection $c) use ($day, $json, $digest, $now) {
            return Sql::insertIgnore($c, 'stat_snapshot',
                    [['day' => $day, 'doc' => $json, 'digest' => $digest, 'taken_at' => $now]], ['day']) > 0;
        }, $now);
    }

    /** The inventory document (export form). */
    public static function build(Connection $c, int $now): array
    {
        self::$tables = [];
        $nameKey = DayCloser::nameKey($c);
        $services = self::services($c);
        $doc = [
            'v'           => self::VERSION,
            'day'         => Sql::day($now),
            'edition'     => self::safe(fn() => self::edition()),
            'version'     => self::safe(fn() => (string)(config('app.version') ?: config('df.version') ?: '')),
            'packages'    => self::safe(fn() => self::packages()),
            'install'     => self::safe(fn() => self::install($c, $now)),
            'environment' => self::safe(fn() => self::environment($c, $now)) ?? Config::environment(),
            'nodes'       => self::safe(fn() => self::nodes($c, $now)),
            'services'    => self::safe(fn() => self::serviceCounts($services, $nameKey)),
            'connectors'  => self::safe(fn() => self::connectors($c, $services, $nameKey)),
            'users'       => self::safe(fn() => self::users($c)),
            'apps'        => self::safe(fn() => self::apps($c)),
            'roles'       => self::safe(fn() => self::roles($c)),
            'scripts'     => self::safe(fn() => self::scripts($c, $services)),
            'scheduler'   => self::safe(fn() => self::activeCount($c, 'scheduler_tasks')),
            'limits'      => self::safe(fn() => self::activeCount($c, 'limits')),
            'compliance'  => self::safe(fn() => self::counts($c, ['settings' => ['compliance_settings', null]])),
            'masking'     => self::safe(fn() => self::counts($c, [
                'rules' => ['dm_rule', null], 'role_access' => ['dm_role_access', null],
            ])),
            'aauth'       => self::safe(fn() => self::counts($c, [
                'agents' => ['aauth_agents', null], 'person_servers' => ['aauth_person_servers', null],
            ])),
            'semantic'    => self::safe(fn() => self::counts($c, [
                'entries' => ['semantic_entry', null], 'approved' => ['semantic_entry', ['status', 'approved']],
            ])),
            'api_builder' => self::safe(fn() => self::counts($c, [
                'apis' => ['api_builder_api', null], 'published' => ['api_builder_api', ['status', 'published']],
            ])),
            'graphql'     => self::safe(fn() => self::typeCount($services, ['graphql'])),
            'mcp'         => self::safe(fn() => self::mcp($c, $services)),
            'ai'          => self::safe(fn() => self::ai($c, $services, $nameKey)),
            'agents'      => self::safe(fn() => self::activeCount($c, 'agents')),
            'storage'     => self::safe(fn() => self::storage($c)),
        ];
        self::$tables = [];

        return $doc;
    }

    private static function safe(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function hasTable(Connection $c, string $t): bool
    {
        if (!isset(self::$tables[$t])) {
            try {
                self::$tables[$t] = $c->getSchemaBuilder()->hasTable($t);
            } catch (\Throwable $e) {
                self::$tables[$t] = false;
            }
        }

        return self::$tables[$t];
    }

    private static function hasColumn(Connection $c, string $t, string $col): bool
    {
        $k = $t . '.' . $col;
        if (!isset(self::$tables[$k])) {
            try {
                self::$tables[$k] = $c->getSchemaBuilder()->hasColumn($t, $col);
            } catch (\Throwable $e) {
                self::$tables[$k] = false;
            }
        }

        return self::$tables[$k];
    }

    // ---- sections ---------------------------------------------------------------------------------------------

    /**
     * Edition, trial and the sha256 of the licence key. The key is read through the application configuration
     * (app.license_key, so it holds when the configuration is cached), false counting as empty, with the environment
     * as the fallback.
     */
    public static function edition(): array
    {
        $key = config('app.license_key');
        $key = is_string($key) ? trim($key) : '';
        if ($key === '') {
            $key = trim((string)env('DF_LICENSE_KEY', ''));
        }

        return [
            'level'              => (string)Environment::getLicenseLevel(),
            'is_trial'           => trim((string)env('DF_TRIAL_TOKEN', '')) !== '' ? 1 : 0,
            'license_key_sha256' => ($key === '' || $key === 'unknown') ? null : hash('sha256', $key),
        ];
    }

    /** Installed dreamfactory/df-* packages and their versions. */
    public static function packages(): array
    {
        $out = [];
        if (class_exists(\Composer\InstalledVersions::class)) {
            foreach (\Composer\InstalledVersions::getInstalledPackages() as $name) {
                if (str_starts_with($name, 'dreamfactory/df-')) {
                    $out[$name] = (string)\Composer\InstalledVersions::getPrettyVersion($name);
                }
            }
        }
        if ($out === []) {
            $lock = json_decode((string)@file_get_contents(base_path('composer.lock')), true);
            foreach ((array)($lock['packages'] ?? []) as $p) {
                $name = (string)($p['name'] ?? '');
                if (str_starts_with($name, 'dreamfactory/df-')) {
                    $out[$name] = (string)($p['version'] ?? '');
                }
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    public static function install(Connection $c, int $now): array
    {
        $server = '';
        try {
            $server = (string)$c->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable $e) {
        }
        $server = preg_match('/\d+(\.\d+){0,2}/', $server, $m) ? $m[0] : '';
        $sched = Dims::int(Sql::state($c, 'schedule:last_at'));

        return [
            'df_install'     => substr(trim((string)env('DF_INSTALL', '')), 0, 32),
            'type'           => NodeIdentity::installType(),
            'docker'         => @is_file('/.dockerenv') ? 1 : 0,
            'kubernetes'     => @is_dir('/var/run/secrets/kubernetes.io/serviceaccount') ? 1 : 0,
            'os_family'      => PHP_OS_FAMILY,
            'sapi'           => PHP_SAPI,
            'php'            => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
            'db_driver'      => Sql::driver($c),
            'db_server'      => $server,
            'cache_store'    => (string)config('cache.default', ''),
            'queue'          => (string)config('queue.default', ''),
            'scheduler_cron' => ($sched > 0 && $sched >= $now - 86400) ? 1 : 0,
        ];
    }

    /** Nodes seen in the last 24 hours (no host names). */
    /** Node environment facts kept in the snapshot's nodes[] entries (classes only; no hashes, no site). */
    public const NODE_ENV_KEYS = ['declared', 'alias', 'app_env', 'debug', 'url', 'host', 'ns', 'db_name', 'db_host',
        'platform'];

    /**
     * Environment of the nodes seen in the last 24 hours, combined as in the day facts (EnvFacts::combined()) with
     * the entries of today and yesterday as weights.
     */
    public static function environment(Connection $c, int $now): string
    {
        $ids = $c->table('stat_node')->where('last_seen', '>=', $now - 86400)->orderBy('id')->limit(1000)->pluck('id')
            ->all();
        $weights = [];
        foreach ([Sql::day($now), Sql::day($now - 86400)] as $day) {
            $n = json_decode((string)Sql::state($c, 'node_n:' . $day), true);
            foreach (is_array($n) ? $n : [] as $id => $count) {
                $weights[(string)$id] = ($weights[(string)$id] ?? 0) + Dims::int($count);
            }
        }

        return EnvFacts::combined(EnvFacts::nodeRows($c, $ids), $weights, Config::environment());
    }

    public static function nodes(Connection $c, int $now): array
    {
        $out = [];
        foreach ($c->table('stat_node')->where('last_seen', '>=', $now - 86400)->get() as $n) {
            $n = (array)$n;
            $quota = $n['cpu_quota'] ?? null;
            $env = array_key_exists('env', $n) ? json_decode((string)$n['env'], true) : null;
            $env = is_array($env) ? $env : null;
            $out[] = [
                'cpu_count'    => Dims::int($n['cpu_count'] ?? 0),
                'cpu_quota'    => ($quota === null || $quota === '') ? null : number_format((float)$quota, 2, '.', ''),
                'mem_limit_mb' => ($n['mem_limit_mb'] ?? null) === null ? null : Dims::int($n['mem_limit_mb']),
                'sapi'         => (string)($n['sapi'] ?? ''),
                'os_family'    => (string)($n['os_family'] ?? ''),
                'install'      => (string)($n['install'] ?? ''),
                'php'          => (string)($n['php'] ?? ''),
                'version'      => (string)($n['version'] ?? ''),
                'env'          => $env === null ? null : array_map(fn($v) => is_int($v) || is_string($v) ? $v : '',
                    array_intersect_key($env, array_flip(self::NODE_ENV_KEYS))),
            ];
        }
        usort($out, fn($a, $b) => strcmp(Canonical::encode($a), Canonical::encode($b)));

        return $out;
    }

    /** @return array<int,array{id:int,type:string,active:int}> configured services */
    public static function services(Connection $c): array
    {
        $out = [];
        try {
            $cols = ['id', 'type'];
            $active = self::hasColumn($c, 'service', 'is_active');
            if ($active) {
                $cols[] = 'is_active';
            }
            foreach ($c->table('service')->get($cols) as $r) {
                $r = (array)$r;
                $out[Dims::int($r['id'])] = [
                    'id'     => Dims::int($r['id']),
                    'type'   => (string)$r['type'],
                    'active' => $active ? Dims::int($r['is_active']) : 1,
                ];
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** [service_class, connector_class] of a service type. */
    public static function classes(string $type): array
    {
        $d = DayCloser::derive(['service_type' => $type, 'service_id' => 0, 'app_id' => 0, 'admin' => 0, 'tool' => ''],
            '', []);

        return [$d['service_class'], $d['connector_class']];
    }

    /** Services by export type and connector class, active and inactive. */
    public static function serviceCounts(array $services, string $nameKey): array
    {
        $g = [];
        foreach ($services as $s) {
            $tx = Names::typeX($nameKey, $s['type']);
            $cc = self::classes($s['type'])[1];
            $k = $tx . '|' . $cc;
            $g[$k] ??= ['type_x' => $tx, 'connector_class' => $cc, 'active' => 0, 'inactive' => 0];
            $g[$k][$s['active'] ? 'active' : 'inactive']++;
        }
        ksort($g, SORT_STRING);

        return ['total' => count($services), 'by_type' => array_values($g)];
    }

    /** Configured connectors: totals, distinct connector keys, unresolved targets, the built-in database. */
    public static function connectors(Connection $c, array $services, string $nameKey): array
    {
        $ids = [];
        foreach ($services as $s) {
            if (in_array(self::classes($s['type'])[1], self::CONNECTOR_CLASSES, true)) {
                $ids[] = $s['id'];
            }
        }
        $keys = self::connectorKeys($c, $ids, $nameKey, $services);
        $out = ['total' => count($ids), 'distinct' => 0, 'unresolved' => 0, 'builtin' => 0, 'by_class' => []];
        $distinct = [];
        foreach ($keys as $id => $k) {
            $cc = self::classes($services[$id]['type'] ?? '')[1];
            $out['by_class'][$cc] ??= ['total' => 0, 'distinct' => 0];
            $out['by_class'][$cc]['total']++;
            if ($k === null) {
                $out['unresolved']++;
            } elseif ($k === 'builtin') {
                $out['builtin']++;
            } elseif (!isset($distinct[$k])) {
                $distinct[$k] = true;
                $out['by_class'][$cc]['distinct']++;
            }
        }
        $out['distinct'] = count($distinct);
        ksort($out['by_class'], SORT_STRING);

        return $out;
    }

    /**
     * Connector keys of the given services (id => key, 'builtin' or null). Services that are not connectors are left
     * out.
     *
     * @param array|null $services id => ['type' => ...] (read from the service table when null)
     * @param array|null $classes   filled with id => class of the target (EnvFacts::connectorClass()) when given
     */
    public static function connectorKeys(Connection $c, array $ids, string $nameKey, ?array $services = null,
                                         ?array &$classes = null): array
    {
        $want = $classes !== null;
        $services ??= self::services($c);
        $lookups = self::lookups($c);
        $out = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            $type = $services[$id]['type'] ?? null;
            if ($type === null || !in_array(self::classes($type)[1], self::CONNECTOR_CLASSES, true)) {
                continue;
            }
            $cfg = null;
            try {
                $cfg = self::$configs !== null ? (self::$configs)($id) : self::serviceConfig($id);
            } catch (\Throwable $e) {
            }
            $canon = is_array($cfg) ? Names::connectorCanonical($type, $cfg, $lookups) : null;
            $out[$id] = ($canon === null || $canon === 'builtin') ? $canon : Names::hash($nameKey, 'conn:' . $canon);
            if ($want && $canon !== 'builtin') {
                try {
                    $classes[$id] = EnvFacts::connectorClass($canon);
                } catch (\Throwable $e) {
                    $classes[$id] = 'unknown';
                }
            }
        }

        return $out;
    }

    /** A service's configuration through the Service model, or null. */
    public static function serviceConfig(int $id): ?array
    {
        $svc = \DreamFactory\Core\Models\Service::find($id);
        if ($svc === null) {
            return null;
        }
        $cfg = $svc->getConfigAttribute();

        return is_array($cfg) ? $cfg : null;
    }

    /** Global lookups that are not private (name => value), used to resolve {name} in connection settings. */
    public static function lookups(Connection $c): array
    {
        if (!self::hasTable($c, 'lookup')) {
            return [];
        }
        $out = [];
        try {
            $q = $c->table('lookup')->where('private', 0);
            foreach (['app_id', 'role_id', 'user_id'] as $col) {
                if (self::hasColumn($c, 'lookup', $col)) {
                    $q->whereNull($col);
                }
            }
            foreach ($q->get(['name', 'value']) as $r) {
                $r = (array)$r;
                $out[(string)$r['name']] = (string)$r['value'];
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    public static function users(Connection $c): ?array
    {
        if (!self::hasTable($c, 'user')) {
            return null;
        }
        $admins = $c->table('user')->where('is_sys_admin', 1);
        $restricted = 0;
        if (self::hasTable($c, 'user_to_app_to_role')) {
            $ids = $c->table('user')->where('is_sys_admin', 1)->pluck('id')->all();
            foreach (Sql::inChunks($ids) as $chunk) {
                $restricted += Dims::int($c->table('user_to_app_to_role')->whereIn('user_id', $chunk)->distinct()
                    ->count('user_id'));
            }
        }

        return [
            'total'             => Dims::int($c->table('user')->count()),
            'active'            => Dims::int($c->table('user')->where('is_active', 1)->count()),
            'sys_admins'        => Dims::int($admins->count()),
            'restricted_admins' => $restricted,
        ];
    }

    public static function apps(Connection $c): ?array
    {
        if (!self::hasTable($c, 'app')) {
            return null;
        }
        $total = Dims::int($c->table('app')->count());
        $builtin = Dims::int($c->table('app')->whereIn('name', array_keys(DayCloser::BUILTIN_APPS))->count());

        return [
            'total'        => $total,
            'active'       => self::hasColumn($c, 'app', 'is_active') ?
                Dims::int($c->table('app')->where('is_active', 1)->count()) : null,
            'with_api_key' => self::hasColumn($c, 'app', 'api_key') ?
                Dims::int($c->table('app')->whereNotNull('api_key')->where('api_key', '<>', '')->count()) : null,
            'builtin'      => $builtin,
            'user_apps'    => $total - $builtin,
        ];
    }

    public static function roles(Connection $c): ?array
    {
        if (!self::hasTable($c, 'role')) {
            return null;
        }

        return [
            'total'               => Dims::int($c->table('role')->count()),
            'active'              => self::hasColumn($c, 'role', 'is_active') ?
                Dims::int($c->table('role')->where('is_active', 1)->count()) : null,
            'with_service_access' => self::hasTable($c, 'role_service_access') ?
                Dims::int($c->table('role_service_access')->distinct()->count('role_id')) : null,
        ];
    }

    public static function scripts(Connection $c, array $services): array
    {
        $events = null;
        if (self::hasTable($c, 'event_script')) {
            $events = ['total' => Dims::int($c->table('event_script')->count()), 'active_by_engine' => []];
            $g = $c->getQueryGrammar();
            foreach ($c->table('event_script')->where('is_active', 1)->groupBy('type')
                         ->selectRaw($g->wrap('type') . ' AS t, COUNT(*) AS n')->get() as $r) {
                $r = (array)$r;
                $events['active_by_engine'][substr((string)$r['t'], 0, 24)] = Dims::int($r['n']);
            }
            ksort($events['active_by_engine'], SORT_STRING);
        }
        $svc = [];
        foreach ($services as $s) {
            if (self::classes($s['type'])[0] === 'script') {
                $svc[$s['type']] = ($svc[$s['type']] ?? 0) + 1;
            }
        }
        ksort($svc, SORT_STRING);

        return ['event_scripts' => $events, 'scripted_services' => $svc];
    }

    /** total and active rows of a table with an is_active column, or null. */
    public static function activeCount(Connection $c, string $table): ?array
    {
        if (!self::hasTable($c, $table)) {
            return null;
        }

        return [
            'total'  => Dims::int($c->table($table)->count()),
            'active' => self::hasColumn($c, $table, 'is_active') ?
                Dims::int($c->table($table)->where('is_active', 1)->count()) : null,
        ];
    }

    /** @param array<string,array{0:string,1:?array}> $spec key => [table, [column, value] filter or null] */
    public static function counts(Connection $c, array $spec): ?array
    {
        $out = [];
        $any = false;
        foreach ($spec as $k => [$table, $where]) {
            if (!self::hasTable($c, $table)) {
                $out[$k] = null;
                continue;
            }
            $any = true;
            $q = $c->table($table);
            if ($where !== null) {
                $q->where($where[0], $where[1]);
            }
            $out[$k] = Dims::int($q->count());
        }

        return $any ? $out : null;
    }

    /** Services of the given types, by type. */
    public static function typeCount(array $services, array $types): array
    {
        $out = array_fill_keys($types, 0);
        foreach ($services as $s) {
            if (isset($out[$s['type']])) {
                $out[$s['type']]++;
            }
        }

        return $out;
    }

    public static function mcp(Connection $c, array $services): array
    {
        $out = self::typeCount($services, ['mcp', 'system_mcp']);
        $out['custom_tools'] = null;
        if (self::hasTable($c, 'mcp_custom_tools')) {
            $q = $c->table('mcp_custom_tools');
            if (self::hasColumn($c, 'mcp_custom_tools', 'deleted_at')) {
                $q->whereNull('deleted_at');
            }
            $out['custom_tools'] = Dims::int($q->count());
        }

        return $out;
    }

    /** AI services by export type and the number of model aliases. */
    public static function ai(Connection $c, array $services, string $nameKey): array
    {
        $by = [];
        foreach ($services as $s) {
            if (self::classes($s['type'])[0] === 'ai') {
                $tx = Names::typeX($nameKey, $s['type']);
                $by[$tx] = ($by[$tx] ?? 0) + 1;
            }
        }
        ksort($by, SORT_STRING);

        return [
            'services_by_type' => $by,
            'model_aliases'    => self::hasTable($c, 'ai_model_alias') ?
                Dims::int($c->table('ai_model_alias')->count()) : null,
        ];
    }

    /** Row count and approximate size in bytes of each statistics table. */
    public static function storage(Connection $c): array
    {
        $out = [];
        $sizes = self::tableSizes($c);
        foreach (Sql::TABLES as $t) {
            $out[$t] = ['rows' => Dims::int($c->table($t)->count()), 'bytes' => $sizes[$t] ?? null];
        }

        return $out;
    }

    /** @return array<string,int> table => approximate bytes (driver permitting) */
    private static function tableSizes(Connection $c): array
    {
        $out = [];
        try {
            $prefix = (string)$c->getTablePrefix();
            switch (Sql::driver($c)) {
                case 'mysql':
                    foreach ($c->select('SELECT TABLE_NAME AS t, DATA_LENGTH + INDEX_LENGTH AS b FROM ' .
                        'information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
                        [$prefix . 'stat\_%']) as $r) {
                        $r = (array)$r;
                        $out[substr((string)$r['t'], strlen($prefix))] = Dims::int($r['b']);
                    }
                    break;
                case 'pgsql':
                    foreach (Sql::TABLES as $t) {
                        $r = (array)$c->selectOne('SELECT pg_total_relation_size(?) AS b', [$prefix . $t]);
                        $out[$t] = Dims::int($r['b'] ?? 0);
                    }
                    break;
                case 'sqlsrv':
                    foreach (Sql::TABLES as $t) {
                        $r = (array)$c->selectOne('SELECT SUM(used_page_count) * 8192 AS b FROM ' .
                            'sys.dm_db_partition_stats WHERE object_id = OBJECT_ID(?)', [$prefix . $t]);
                        $out[$t] = Dims::int($r['b'] ?? 0);
                    }
                    break;
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$configs = null;
        self::$tables = [];
    }
}
