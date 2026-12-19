<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Names in request statistics: keyed hashes used by the export form, the public type check, the public AI model
 * check, the connector key normaliser, and the tool resolver that tells which tool names a service really has (tool
 * names come from request bodies, so only known names are kept).
 */
final class Names
{
    /**
     * AI model ids that are reported in clear in the export form: published vendor model names. Anything else
     * (fine-tuned models, deployment or account specific ids, aliases) is reported as 'm:' plus a keyed hash.
     * Reviewed with every release.
     */
    public const PUBLIC_MODEL_PATTERNS = [
        '/^gpt-[0-9][a-z0-9.\-]*$/',
        '/^chatgpt-[a-z0-9.\-]+$/',
        '/^o[1-9](-[a-z0-9.\-]+)?$/',
        '/^text-embedding-[a-z0-9.\-]+$/',
        '/^claude-[a-z0-9.\-]+$/',
        '/^gemini-[a-z0-9.\-]+$/',
        '/^llama[a-z0-9.\-]*$/',
        '/^mistral-[a-z0-9.\-]+$/',
        '/^mixtral-[a-z0-9.\-]+$/',
        '/^codestral-[a-z0-9.\-]+$/',
        '/^command(-[a-z0-9.\-]+)?$/',
    ];
    public const MODEL_MAX = 48;

    /** Default ports filled in by the connector key normaliser, by service type. */
    public const DEFAULT_PORTS = [
        'mysql'        => 3306,
        'mariadb'      => 3306,
        'memsql'       => 3306,
        'singlestore'  => 3306,
        'pgsql'        => 5432,
        'alloydb'      => 5432,
        'redshift'     => 5439,
        'sqlsrv'       => 1433,
        'oracle'       => 1521,
        'ibmdb2'       => 50000,
        'informix'     => 9088,
        'firebird'     => 3050,
        'sqlanywhere'  => 2638,
        'hana'         => 30015,
        'mongodb'      => 27017,
        'cassandra'    => 9042,
        'couchdb'      => 5984,
        'trino'        => 8080,
        'dremio'       => 31010,
        'databricks'   => 443,
        'snowflake'    => 443,
        'ftp_file'     => 21,
        'sftp_file'    => 22,
        'webdav_file'  => 443,
    ];

    /** Host forms that all mean "this machine". */
    public const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1', '0:0:0:0:0:0:0:1'];

    /** @var callable|null fn(int $serviceId, ?Connection $statistics): string[] */
    private static $toolResolver = null;
    /** The statistics connection of the running flush, passed to the tool resolver for its lookups. */
    private static ?Connection $connection = null;
    /** @var array<int,array<string,true>> */
    private static array $tools = [];
    /** @var array<string,string>|null type => group, for tests */
    private static ?array $typeGroups = null;
    /** @var array<string,bool> */
    private static array $public = [];

    /** Registered by the package that provides tools (df-mcp-server). */
    public static function registerToolResolver(callable $resolver): void
    {
        self::$toolResolver = $resolver;
        self::$tools = [];
    }

    /**
     * The statistics connection the tool resolver reads through (set by each flush, cleared when the connection is
     * closed), so its lookups have the same time limits as the rest of the statistics work.
     */
    public static function useConnection(?Connection $c): void
    {
        self::$connection = $c;
    }

    /**
     * The recorded tool value for $tool on service $serviceId: the name when the resolver knows it, else '~unknown'.
     * The resolver gets the statistics connection (null when there is none). Results are kept for the life of the
     * process.
     */
    public static function tool(int $serviceId, string $tool): string
    {
        if ($tool === '' || $tool === Dims::TOOL_UNKNOWN || $tool === Dims::TOOL_OTHER) {
            return $tool;
        }
        if ($serviceId <= 0 || self::$toolResolver === null) {
            return Dims::TOOL_UNKNOWN;
        }
        if (!isset(self::$tools[$serviceId])) {
            $known = [];
            try {
                foreach ((array)(self::$toolResolver)($serviceId, self::$connection) as $name) {
                    if (is_string($name) && $name !== '') {
                        $known[$name] = true;
                    }
                }
            } catch (\Throwable $e) {
            }
            self::$tools[$serviceId] = $known;
        }

        return isset(self::$tools[$serviceId][$tool]) ? $tool : Dims::TOOL_UNKNOWN;
    }

    /**
     * Environment class of a name by its tokens: 'nonprod', 'prod', 'named' or '' (see Recorder::nameClass(), the one
     * classifier shared by request host names and node facts). For DNS names ($dns) only the labels left of the
     * registrable domain count.
     */
    public static function envClass(string $name, bool $dns = false): string
    {
        $name = strtolower(trim($name));

        return Recorder::nameClass($dns ? Recorder::belowRegistrable(rtrim($name, '.')) : $name);
    }

    /**
     * Site id: a keyed id of the database the installation currently runs on, so a copy of the system database
     * (restored into another environment, a cloned VM) can be told from the original. First 16 hex characters of
     * HMAC-SHA256(k_name, 'site-v1|driver|server identity|database name|database instance'), from one catalog query
     * on the statistics connection:
     * - MySQL: @@server_uuid and DATABASE(); MariaDB (no server uuid): the database name only;
     * - PostgreSQL: pg_control_system().system_identifier, current_database() and the database oid;
     * - SQL Server: database_guid of sys.database_recovery_status for DB_ID() (new when a backup is restored as a
     *   copy), DB_NAME();
     * - SQLite: the real path of the file and its inode (Windows: its creation time); the device is left out, so the
     *   same volume mounted on another host keeps its site.
     * '' (unknown) on any error, without a name key, or for an in-memory database.
     */
    public static function siteIdentity(Connection $c, ?string $nameKey): string
    {
        if ($nameKey === null || $nameKey === '') {
            return '';
        }
        try {
            $driver = Sql::driver($c);
            [$server, $name, $instance] = self::siteParts($c, $driver);
            if ($server === '' && $name === '') {
                return '';
            }

            return self::hash($nameKey, 'site-v1|' . $driver . '|' . $server . '|' . $name . '|' . $instance);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** [server identity, database name, database instance] of the connection's database (see siteIdentity()). */
    public static function siteParts(Connection $c, string $driver): array
    {
        $row = fn(string $sql) => array_map(fn($v) => $v === null ? '' : (string)$v, (array)$c->selectOne($sql));
        switch ($driver) {
            case 'mysql':
            case 'mariadb':
                $version = (string)$c->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
                if ($driver === 'mariadb' || stripos($version, 'mariadb') !== false) {
                    return ['', $row('SELECT DATABASE() AS d')['d'] ?? '', ''];
                }
                $r = $row('SELECT @@server_uuid AS u, DATABASE() AS d');

                return [$r['u'] ?? '', $r['d'] ?? '', ''];
            case 'pgsql':
                $oid = '(SELECT oid FROM pg_database WHERE datname = current_database()) AS o';
                try {
                    $r = $row('SELECT (SELECT system_identifier FROM pg_control_system()) AS u, ' .
                        'current_database() AS d, ' . $oid);
                } catch (\Throwable $e) {
                    // a role without access to the control data: the database name and oid only
                    $r = $row('SELECT current_database() AS d, ' . $oid);
                }

                return [$r['u'] ?? '', $r['d'] ?? '', $r['o'] ?? ''];
            case 'sqlsrv':
                try {
                    $r = $row('SELECT DB_NAME() AS d, (SELECT CONVERT(varchar(36), database_guid) FROM ' .
                        'sys.database_recovery_status WHERE database_id = DB_ID()) AS u');
                } catch (\Throwable $e) {
                    $r = $row('SELECT DB_NAME() AS d');
                }

                return [$r['u'] ?? '', $r['d'] ?? '', ''];
            case 'sqlite':
                $db = (string)$c->getDatabaseName();
                if ($db === '' || $db === ':memory:' || str_contains($db, 'mode=memory')) {
                    return ['', '', ''];
                }
                $real = @realpath($db);
                if ($real === false) {
                    return ['', '', ''];
                }
                if (PHP_OS_FAMILY === 'Windows') {
                    return ['', $real, (string)@filectime($real)];
                }
                clearstatcache(true, $real);
                $st = @stat($real);

                return ['', $real, is_array($st) ? (string)$st['ino'] : ''];
        }

        return ['', '', ''];
    }

    /** First $len hex characters of HMAC-SHA256(k_name, $msg). */
    public static function hash(string $nameKey, string $msg, int $len = 16): string
    {
        return substr(hash_hmac('sha256', $msg, $nameKey), 0, $len);
    }

    public static function serviceHash(string $nameKey, int $serviceId): string
    {
        return $serviceId > 0 ? self::hash($nameKey, 'svc:' . $serviceId) : '';
    }

    /** Tool hash; '' and the placeholder values ('~unknown', '~other') are kept as they are. */
    public static function toolHash(string $nameKey, int $serviceId, string $tool): string
    {
        if ($tool === '' || $tool[0] === '~') {
            return $tool;
        }

        return self::hash($nameKey, 'tool:' . $serviceId . ':' . $tool);
    }

    /** Export form of a service type: in clear when registered by a DreamFactory package, else custom:<hash8>. */
    public static function typeX(string $nameKey, string $type): string
    {
        if ($type === '') {
            return '';
        }

        return self::isPublicType($type) ? $type : 'custom:' . self::hash($nameKey, 'type:' . $type, 8);
    }

    /** Export form of a service group: in clear when it is a group of a DreamFactory-registered type. */
    public static function groupX(string $nameKey, string $group): string
    {
        if ($group === '') {
            return '';
        }
        foreach (self::typeGroups() as $type => $g) {
            if ($g === $group && self::isPublicType($type)) {
                return $group;
            }
        }

        return 'custom:' . self::hash($nameKey, 'group:' . $group, 8);
    }

    /** The group of a service type, '' when the type is not registered. */
    public static function groupOf(string $type): string
    {
        return (string)(self::typeGroups()[$type] ?? '');
    }

    /** True when the type is registered by a class in the DreamFactory namespace. */
    public static function isPublicType(string $type): bool
    {
        if (isset(self::$public[$type])) {
            return self::$public[$type];
        }
        if (self::$typeGroups !== null) {
            return self::$public[$type] = isset(self::$typeGroups[$type]);
        }
        $public = false;
        try {
            $t = app('df.service')->getServiceType($type);
            if ($t !== null) {
                $public = self::isDreamFactoryClass(self::providerClass($t));
            }
        } catch (\Throwable $e) {
        }

        return self::$public[$type] = $public;
    }

    /**
     * The class that registered a type: its config handler, else the class the factory closure was defined in,
     * else the class of the type object itself when it is not the generic ServiceType.
     */
    private static function providerClass(object $t): string
    {
        $h = method_exists($t, 'getConfigHandler') ? $t->getConfigHandler() : null;
        if (is_string($h) && $h !== '') {
            return $h;
        }
        try {
            $p = (new \ReflectionObject($t));
            if ($p->hasProperty('factory')) {
                $factory = $p->getProperty('factory')->getValue($t);
                if ($factory instanceof \Closure) {
                    $scope = (new \ReflectionFunction($factory))->getClosureScopeClass();
                    if ($scope !== null) {
                        return $scope->getName();
                    }
                }
            }
        } catch (\Throwable $e) {
        }

        return get_class($t) === \DreamFactory\Core\Services\ServiceType::class ? '' : get_class($t);
    }

    private static function isDreamFactoryClass(string $class): bool
    {
        return str_starts_with(ltrim($class, '\\'), 'DreamFactory\\');
    }

    /** @return array<string,string> type => group of every registered type */
    public static function typeGroups(): array
    {
        if (self::$typeGroups !== null) {
            return self::$typeGroups;
        }
        $out = [];
        try {
            foreach (app('df.service')->getServiceTypes() as $name => $t) {
                $out[(string)$t->getName()] = (string)$t->getGroup();
            }
        } catch (\Throwable $e) {
        }

        return $out;
    }

    // ---- AI models -------------------------------------------------------------------------------------------

    /** True when $model is a published vendor model id (PUBLIC_MODEL_PATTERNS, at most 48 characters). */
    public static function publicModel(string $model): bool
    {
        $m = strtolower($model);
        if ($m === '' || strlen($m) > self::MODEL_MAX || strpbrk($m, ':/@ ') !== false) {
            return false;
        }
        foreach (self::PUBLIC_MODEL_PATTERNS as $re) {
            if (preg_match($re, $m)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Export form of an AI model id: in clear (lower case) when public and not an alias name defined on this
     * instance, else 'm:' + 16 hex of HMAC(k_name, 'model:' . id).
     *
     * @param string[] $aliases alias names defined on this instance
     */
    public static function modelX(string $nameKey, string $model, array $aliases = []): string
    {
        if ($model === '') {
            return '';
        }
        if (!in_array($model, $aliases, true) && self::publicModel($model)) {
            return strtolower($model);
        }

        return 'm:' . self::hash($nameKey, 'model:' . $model);
    }

    // ---- connectors -------------------------------------------------------------------------------------------

    /**
     * Connector key of a configured service: the first 16 hex of HMAC(k_name, 'conn:' . canonical form), the literal
     * 'builtin' for the seeded SQLite database, or null when the target cannot be determined (for example a lookup
     * that cannot be resolved).
     *
     * @param array<string,string> $lookups lookup name => value used to resolve {name} references
     */
    public static function connectorKey(string $type, array $config, string $nameKey, array $lookups = []): ?string
    {
        $canon = self::connectorCanonical($type, $config, $lookups);
        if ($canon === null || $canon === 'builtin') {
            return $canon;
        }

        return self::hash($nameKey, 'conn:' . $canon);
    }

    /**
     * Canonical form of a service's target, so services that reach the same database or system get the same key:
     * - host names lower case, a trailing dot removed, localhost / 127.0.0.1 / ::1 mapped to 'loopback', the type's
     *   default port filled in, multi-host lists (MongoDB) sorted
     * - SQL Server 'host\instance' kept with its instance; Oracle service name or SID; Snowflake account; MongoDB
     *   database; file services bucket or container; remote web and SOAP services URL host and port
     * - {lookup} references resolved from $lookups, else null
     * - the seeded SQLite database: 'builtin'
     */
    public static function connectorCanonical(string $type, array $config, array $lookups = []): ?string
    {
        $type = strtolower($type);
        $get = function (string ...$keys) use ($config, $lookups): ?string {
            foreach ($keys as $k) {
                $v = $config[$k] ?? null;
                if (is_array($v) || is_object($v)) {
                    continue;
                }
                $v = trim((string)$v);
                if ($v === '') {
                    continue;
                }

                return self::resolveLookups($v, $lookups);
            }

            return '';
        };
        // a lookup reference that cannot be resolved makes the key unknown
        $unresolved = false;
        $val = function (string ...$keys) use ($get, &$unresolved): string {
            $v = $get(...$keys);
            if ($v === null) {
                $unresolved = true;

                return '';
            }

            return $v;
        };

        switch ($type) {
            case 'sqlite':
                $db = $val('database');
                if ($unresolved || $db === '') {
                    return null;
                }
                $norm = str_replace('\\', '/', $db);
                if ($norm === 'db.sqlite' || str_ends_with($norm, '/databases/db.sqlite')) {
                    return 'builtin';
                }

                return 'file|' . $norm;
            case 'mongodb':
                $dsn = $val('dsn');
                $hosts = [];
                $db = '';
                if ($dsn !== '') {
                    $p = self::parseMongoDsn($dsn, self::DEFAULT_PORTS['mongodb']);
                    if ($p === null) {
                        return null;
                    }
                    [$hosts, $db] = $p;
                } else {
                    $h = $val('host');
                    foreach (explode(',', $h) as $one) {
                        if (trim($one) !== '') {
                            $hosts[] = self::hostPort(trim($one), (int)$val('port'), 27017);
                        }
                    }
                }
                $cfgDb = $val('database', 'db');
                if ($cfgDb !== '') {
                    $db = $cfgDb;
                }
                if ($unresolved || $hosts === []) {
                    return null;
                }
                sort($hosts, SORT_STRING);

                return 'mongo|' . implode(',', $hosts) . '|' . $db;
            case 'snowflake':
                $acct = strtolower($val('account', 'hostname', 'host'));
                if ($unresolved || $acct === '') {
                    return null;
                }
                $acct = preg_replace('/\.snowflakecomputing\.com$/', '', $acct);

                return 'snowflake|' . $acct . '|' . strtolower($val('database'));
            case 'oracle':
                $host = $val('host');
                if ($host === '' && ($cs = $val('connection_string', 'tns')) !== '') {
                    if (preg_match('/HOST\s*=\s*([^)\s]+)/i', $cs, $mh)) {
                        $host = $mh[1];
                    }
                    if (preg_match('/PORT\s*=\s*(\d+)/i', $cs, $mp)) {
                        $config['port'] = $mp[1];
                    }
                    if (preg_match('/SERVICE_NAME\s*=\s*([^)\s]+)/i', $cs, $ms)) {
                        $config['service_name'] = $ms[1];
                    } elseif (preg_match('/SID\s*=\s*([^)\s]+)/i', $cs, $ms)) {
                        $config['sid'] = $ms[1];
                    }
                }
                $svc = trim((string)($config['service_name'] ?? ''));
                $sid = trim((string)($config['sid'] ?? ''));
                $target = $svc !== '' ? 'service:' . strtolower($svc) :
                    ($sid !== '' ? 'sid:' . strtolower($sid) : 'db:' . strtolower($val('database')));
                if ($unresolved || $host === '') {
                    return null;
                }

                return 'db|' . self::hostPort($host, (int)($config['port'] ?? 0), 1521) . '|' . $target;
            case 'sqlsrv':
                $host = $val('host', 'server');
                if ($unresolved || $host === '') {
                    return null;
                }
                $port = (int)$val('port');
                if (preg_match('/^(.+),(\d+)$/', $host, $m)) {
                    $host = $m[1];
                    $port = (int)$m[2];
                }
                if (str_contains($host, '\\')) {
                    [$h, $inst] = explode('\\', $host, 2);
                    // a named instance: the instance identifies the server, the port is assigned by the browser
                    $hp = self::normHost($h) . '\\' . strtolower($inst);
                } else {
                    $hp = self::hostPort($host, $port, 1433);
                }

                return 'db|' . $hp . '|' . $val('database');
            case 'aws_s3':
            case 's3':
            case 'gcs':
            case 'google_cloud_storage':
            case 'rackspace_cloud_files':
            case 'openstack_object_storage':
                $bucket = $val('container', 'bucket');
                if ($unresolved || $bucket === '') {
                    return null;
                }

                return 'bucket|' . $type . '|' . strtolower($bucket);
            case 'azure_blob':
                $acct = strtolower($val('account_name', 'account'));
                $cont = strtolower($val('container'));
                if ($unresolved || ($acct === '' && $cont === '')) {
                    return null;
                }

                return 'azure_blob|' . $acct . '|' . $cont;
            case 'rws':
            case 'soap':
                $url = $val('base_url', 'wsdl', 'url');
                if ($unresolved || $url === '') {
                    return null;
                }

                return self::urlKey($url);
        }
        // remote file systems by host
        if (in_array($type, ['ftp_file', 'sftp_file', 'webdav_file'], true)) {
            $host = $val('host', 'base_uri', 'baseUri');
            if ($unresolved || $host === '') {
                return null;
            }
            if (str_contains($host, '://')) {
                return self::urlKey($host);
            }

            return 'host|' . self::hostPort($host, (int)$val('port'), self::DEFAULT_PORTS[$type]);
        }
        // generic host/port/database services (MySQL, PostgreSQL, DB2, ...)
        $host = $val('host', 'hostname', 'server');
        $dsn = $host === '' ? $val('dsn') : '';
        if ($unresolved) {
            return null;
        }
        if ($host === '' && $dsn !== '') {
            if (preg_match('/host=([^;]+)/i', $dsn, $m)) {
                $host = $m[1];
            }
            if (preg_match('/port=(\d+)/i', $dsn, $m)) {
                $config['port'] = $m[1];
            }
            if (preg_match('/dbname=([^;]+)/i', $dsn, $m)) {
                $config['database'] = $m[1];
            }
        }
        if ($host === '') {
            if (($url = $val('url', 'base_url', 'endpoint')) !== '' && !$unresolved) {
                return self::urlKey($url);
            }

            return null;
        }
        $db = $get('database', 'dbname', 'catalog');
        if ($db === null) {
            return null;
        }

        return 'db|' . self::hostPort($host, (int)($config['port'] ?? 0), self::DEFAULT_PORTS[$type] ?? 0) . '|' . $db;
    }

    /** Replaces {name} references; null when one cannot be resolved. */
    public static function resolveLookups(string $v, array $lookups): ?string
    {
        if (!str_contains($v, '{')) {
            return $v;
        }
        $ok = true;
        $out = preg_replace_callback('/\{([^{}]+)\}/', function ($m) use ($lookups, &$ok) {
            $k = trim($m[1]);
            if (array_key_exists($k, $lookups) && is_scalar($lookups[$k])) {
                return (string)$lookups[$k];
            }
            $ok = false;

            return $m[0];
        }, $v);

        return ($ok && is_string($out)) ? trim($out) : null;
    }

    /** Lower case host without a trailing dot or IPv6 brackets; local addresses become 'loopback'. */
    public static function normHost(string $host): string
    {
        $h = strtolower(trim($host));
        $h = rtrim($h, '.');
        if (str_starts_with($h, '[') && str_ends_with($h, ']')) {
            $h = substr($h, 1, -1);
        }

        return in_array($h, self::LOOPBACK_HOSTS, true) ? 'loopback' : $h;
    }

    /** 'host:port' with the default port filled in ('host:port' and '[v6]:port' inputs are split). */
    public static function hostPort(string $host, int $port, int $default): string
    {
        $host = trim($host);
        if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $host, $m)) {
            $host = $m[1];
            if (!empty($m[2])) {
                $port = (int)$m[2];
            }
        } elseif (substr_count($host, ':') === 1) {
            [$h, $p] = explode(':', $host, 2);
            if (ctype_digit($p)) {
                $host = $h;
                $port = (int)$p;
            }
        }
        if ($port <= 0) {
            $port = $default;
        }

        return self::normHost($host) . ':' . $port;
    }

    /** 'url|scheme|host:port' of a URL (default ports by scheme). */
    public static function urlKey(string $url): ?string
    {
        $p = parse_url(str_contains($url, '://') ? $url : 'https://' . $url);
        if (!is_array($p) || empty($p['host'])) {
            return null;
        }
        $scheme = strtolower($p['scheme'] ?? 'https');
        $default = ['http' => 80, 'https' => 443, 'ftp' => 21, 'sftp' => 22][$scheme] ?? 0;

        return 'url|' . $scheme . '|' . self::hostPort((string)$p['host'], (int)($p['port'] ?? 0), $default);
    }

    /** [sorted host:port list, database] of a mongodb:// or mongodb+srv:// DSN, or null. */
    public static function parseMongoDsn(string $dsn, int $defaultPort): ?array
    {
        if (!preg_match('#^mongodb(\+srv)?://(?:[^@/]*@)?([^/?]+)(?:/([^?]*))?#i', $dsn, $m)) {
            return null;
        }
        $hosts = [];
        foreach (explode(',', $m[2]) as $h) {
            if (trim($h) !== '') {
                $hosts[] = $m[1] !== '' ? self::normHost($h) . ':srv' : self::hostPort($h, 0, $defaultPort);
            }
        }
        sort($hosts, SORT_STRING);

        return [$hosts, urldecode($m[3] ?? '')];
    }

    /** Testing hook: a fixed type => group registry (all of them treated as DreamFactory types). */
    public static function useTypes(?array $typeGroups): void
    {
        self::$typeGroups = $typeGroups;
        self::$public = [];
    }

    /** Testing / long-running worker hook. */
    public static function reset(): void
    {
        self::$toolResolver = null;
        self::$connection = null;
        self::$tools = [];
        self::$typeGroups = null;
        self::$public = [];
    }
}
