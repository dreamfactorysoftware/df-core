<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Environment facts of a node (stat_node.env): the declared environment and signals about the environment the node
 * runs in, each classified on this instance into a small class. Names (host names, the APP_URL host, the Kubernetes
 * namespace, database names) are never stored; where a value has to be comparable between copies of one
 * installation it is kept as a keyed hash (HMAC with the installation's name key, which never leaves it).
 *
 * The facts are refreshed at most hourly by a web process, after a flush has stored its segments: a separate UPDATE
 * outside any transaction. Any part that fails gives '' and the rest is kept; a failure of the whole refresh never
 * changes the flush's result and never starts the node's backoff. A console run fills the facts only for a node that
 * has none yet, so the web server's view (php-fpm sees .env, not the container's environment) is the one kept.
 *
 * Document (canonical JSON, version 1):
 *   v, at       format version, time computed
 *   declared    canonical DF_STATS_ENVIRONMENT value; alias: the alias it was given as ('' or 'other' when unknown)
 *   app_env     APP_ENV class: production, non-production, default (local), other, unset; debug: APP_DEBUG 0/1
 *   url, url_h  APP_URL host class: default (unset or localhost), address, internal, nonprod, prod, named; keyed hash
 *   host        host name class: opaque (container id), nonprod, prod, named
 *   ns, ns_h    Kubernetes namespace class (none, nonprod, prod, named) and keyed hash
 *   db_name     system database name class (nonprod, prod, named)
 *   db_host     system database host class (loopback, address, internal, nonprod, prod, named; '' for SQLite)
 *   platform    kubernetes, docker, windows or the operating system family
 *   site        keyed id of the system database the node writes to (see Names::siteIdentity()); never '' once known
 *   site_prev   the site this node wrote to before, site_at when it changed
 */
final class EnvFacts
{
    public const VERSION = 1;
    /** Marker file in the node directory: its modification time is the last refresh. */
    public const MARKER = '.env-facts';
    public const PERIOD = 3600;
    /** The only file read in the Kubernetes service account directory. */
    public const NAMESPACE_FILE = NodeIdentity::K8S_DIR . '/namespace';

    /** Last refresh attempt of this process (limits the refresh when the marker cannot be written). */
    private static int $lastAt = 0;

    /** Test hook: called before the UPDATE (may throw). */
    public static ?\Closure $beforeUpdate = null;

    /** Test hook: true = behave as a web process, false = as a console run (default: by PHP_SAPI). */
    public static ?bool $web = null;

    /**
     * Refreshes this node's facts when they are due. Never throws. Returns what happened: written, not_due,
     * no_node_dir, web_facts (console: the web server's facts are kept), busy (inside a transaction), off or failed.
     */
    public static function maybeRefresh(Connection $c, int $nodeId, int $now): string
    {
        try {
            if (!Config::enabled() || $nodeId <= 0) {
                return 'off';
            }
            if ($c->transactionLevel() > 0) {
                return 'busy';
            }
            if (self::$lastAt > $now - self::PERIOD) {
                return 'not_due';
            }
            $marker = NodeFiles::path(self::MARKER, false);
            if ($marker === null) {
                return 'no_node_dir';
            }
            $cli = !(self::$web ?? PHP_SAPI !== 'cli');
            if (!$cli) {
                clearstatcache(true, $marker);
                $mt = @filemtime($marker);
                if ($mt !== false && $mt > $now - self::PERIOD) {
                    return 'not_due';
                }
            }
            self::$lastAt = $now;
            if (!$cli) {
                // written before any part runs, so a failing part is retried hourly, not on every flush
                NodeFiles::touch($marker);
            }
            $prev = $c->table('stat_node')->where('id', $nodeId)->value('env');
            if ($cli && $prev !== null && $prev !== '') {
                return 'web_facts';
            }
            $prev = json_decode((string)$prev, true);
            $facts = self::compute($c, is_array($prev) ? $prev : null, $now);
            if (self::$beforeUpdate !== null) {
                (self::$beforeUpdate)($facts);
            }
            $c->table('stat_node')->where('id', $nodeId)->update(['env' => Canonical::encode($facts)]);

            return 'written';
        } catch (\Throwable $e) {
            Guard::log('env-facts', 'Request statistics: the environment facts of this node were not stored (' .
                Guard::describe($e) . '). If the stat_node.env column is missing, run php artisan df:stats repair. ' .
                'Requests are not affected.', $now);

            return 'failed';
        }
    }

    /** The facts document of this node; $prev is the stored one (for the site history). */
    public static function compute(Connection $c, ?array $prev, int $now): array
    {
        $part = function (callable $fn, mixed $default = '') {
            try {
                return $fn();
            } catch (\Throwable $e) {
                return $default;
            }
        };
        $nameKey = $part(function () use ($c) {
            $salt = Sql::state($c, 'name_salt');

            return ($salt === null || $salt === '') ? null : Keys::deriveNameKey($salt);
        }, null);
        [$declared, $alias] = $part(fn() => Config::declaration(), [Config::DEFAULT_ENVIRONMENT, '']);
        [$url, $urlH] = $part(fn() => self::urlFacts((string)config('app.url'), $nameKey), ['', '']);
        [$ns, $nsH] = $part(fn() => self::namespaceFacts($nameKey), ['', '']);
        $out = [
            'v'        => self::VERSION,
            'at'       => $now,
            'declared' => $declared,
            'alias'    => $alias,
            'app_env'  => $part(fn() => self::appEnvClass((string)config('app.env'))),
            'debug'    => $part(fn() => config('app.debug') ? 1 : 0, 0),
            'url'      => $url,
            'url_h'    => $urlH,
            'host'     => $part(fn() => self::hostNameClass(NodeIdentity::hostname())),
            'ns'       => $ns,
            'ns_h'     => $nsH,
            'db_name'  => $part(fn() => self::dbNameClass($c)),
            'db_host'  => $part(fn() => self::dbHostClass($c)),
            'platform' => $part(fn() => NodeIdentity::installType(true)),
        ];
        $site = $part(fn() => Names::siteIdentity($c, $nameKey));
        $known = (string)($prev['site'] ?? '');
        $out['site'] = $site !== '' ? $site : $known;
        $out['site_prev'] = (string)($prev['site_prev'] ?? '');
        $out['site_at'] = Dims::int($prev['site_at'] ?? 0);
        if ($site !== '' && $known !== '' && $site !== $known) {
            $out['site_prev'] = $known;
            $out['site_at'] = $now;
        }

        return $out;
    }

    /** APP_ENV class: production, non-production, default (local, the shipped value), other or unset. */
    public static function appEnvClass(string $v): string
    {
        $v = strtolower(trim($v));
        if ($v === '') {
            return 'unset';
        }
        if ($v === 'local') {
            return 'default';
        }
        [$canonical, $alias] = Config::declaration($v);
        if ($canonical !== Config::DEFAULT_ENVIRONMENT && !in_array($alias, ['dr', 'standby'], true)) {
            return $canonical;
        }

        return match (Recorder::nameClass($v)) {
            'nonprod' => 'non-production',
            'prod'    => 'production',
            default   => 'other',
        };
    }

    /** [class, keyed hash] of the APP_URL host. */
    public static function urlFacts(string $url, ?string $nameKey): array
    {
        $url = trim($url);
        $host = '';
        if ($url !== '') {
            $p = parse_url(str_contains($url, '://') ? $url : 'http://' . $url);
            $host = is_array($p) ? strtolower(rtrim((string)($p['host'] ?? ''), '.')) : '';
        }
        $h = trim($host, '[]');
        if ($h === '' || in_array($h, Names::LOOPBACK_HOSTS, true) || str_starts_with($h, '127.')) {
            return ['default', ''];
        }
        $class = self::dnsClass($host);
        if ($class === '') {
            return ['', ''];
        }

        return [$class, $nameKey === null ? '' : Names::hash($nameKey, 'url|' . $h)];
    }

    /**
     * Class of a DNS name or address: address, internal, nonprod, prod, named; '' when it is not a host name. Only
     * the labels left of the registrable domain are matched against the token lists.
     */
    public static function dnsClass(string $host): string
    {
        $c = Recorder::hostClass($host);
        if ($c === Recorder::HOST_INTERNAL) {
            return filter_var(trim(strtolower($host), '[]'), FILTER_VALIDATE_IP) !== false ? 'address' : 'internal';
        }
        if ($c === Recorder::HOST_NONPROD) {
            return 'nonprod';
        }
        if ($c === Recorder::HOST_NAMED) {
            return Names::envClass($host, true) === 'prod' ? 'prod' : 'named';
        }

        return '';
    }

    /** Host name (or pod name) class: opaque (container id or other hex), nonprod, prod or named. */
    public static function hostNameClass(string $host): string
    {
        $h = strtolower(trim($host));
        if ($h === '') {
            return '';
        }
        if (preg_match('/^[0-9a-f]{8,64}$/', $h) === 1) {
            return 'opaque';
        }

        return self::wholeName($h);
    }

    /** Class of a name matched as a whole (namespaces, host and database names): nonprod, prod or named. */
    public static function wholeName(string $name): string
    {
        $c = Recorder::nameClass($name);

        return $c === '' ? '' : $c;
    }

    /** [class, keyed hash] of the Kubernetes namespace (only the namespace file is read); none outside Kubernetes. */
    public static function namespaceFacts(?string $nameKey): array
    {
        $ns = @file_get_contents(NodeIdentity::$root . self::NAMESPACE_FILE, false, null, 0, 256);
        if (!is_string($ns) || trim($ns) === '') {
            return ['none', ''];
        }
        $ns = substr(strtolower(trim($ns)), 0, 64);

        return [self::wholeName($ns), $nameKey === null ? '' : Names::hash($nameKey, 'ns|' . $ns)];
    }

    /** Class of the system database name (SQLite: the file name without its extension). */
    public static function dbNameClass(Connection $c): string
    {
        $name = (string)$c->getDatabaseName();
        if (Sql::driver($c) === 'sqlite') {
            if ($name === '' || $name === ':memory:') {
                return '';
            }
            $name = pathinfo($name, PATHINFO_FILENAME);
        }

        return self::wholeName($name);
    }

    /** Class of the system database host: loopback, address, internal, nonprod, prod or named; '' for SQLite. */
    public static function dbHostClass(Connection $c): string
    {
        if (Sql::driver($c) === 'sqlite') {
            return '';
        }
        $host = $c->getConfig('host');
        if (is_array($host)) {
            $host = reset($host);
        }
        $host = strtolower(trim((string)$host));
        if ($host === '' || in_array(trim($host, '[]'), Names::LOOPBACK_HOSTS, true) || str_starts_with($host, '127.')
            || str_starts_with($host, '/')) {
            return 'loopback';
        }

        return self::dnsClass($host);
    }

    // ---- day and installation views (read at day close and by the status report; never on the request side) ----

    /** Keys of the per-node classes counted in the day facts (facts.env.classes). */
    public const CLASS_KEYS = ['app_env', 'url', 'host', 'ns', 'db_name', 'db_host', 'platform', 'debug'];
    /** Most distinct URL and namespace hashes and sites listed per day. */
    public const MAX_HASHES = 4;
    /** Keyed node ids listed per day in facts.nodes (the rest is 'other'). */
    public const MAX_DAY_NODES = 200;
    /** Share of entries above which a second declared value makes the combined environment 'mixed'. */
    public const MIXED_SHARE = 0.10;
    /** Gap between the last write under the old site and the first under the new one above which a copy is noted. */
    public const COPY_GAP = 3600;

    /**
     * Rows of $nodeIds from stat_node (id => row), with 'env' decoded (null when the node has no facts or the column
     * is missing).
     */
    public static function nodeRows(Connection $c, array $nodeIds): array
    {
        $out = [];
        foreach (Sql::inChunks(array_values(array_unique(array_map('intval', $nodeIds)))) as $chunk) {
            foreach ($c->table('stat_node')->whereIn('id', $chunk)->get() as $n) {
                $n = (array)$n;
                $env = array_key_exists('env', $n) ? json_decode((string)$n['env'], true) : null;
                $n['env'] = is_array($env) ? $env : null;
                $out[Dims::int($n['id'])] = $n;
            }
        }
        ksort($out);

        return $out;
    }

    /** Canonical declaration of a node ('unknown' when it has no facts yet). */
    public static function declared(array $node): string
    {
        $d = $node['env']['declared'] ?? null;

        return is_string($d) && in_array($d, Config::ENVIRONMENTS, true) ? $d : 'unknown';
    }

    /**
     * Combined environment of a set of nodes: the declared value covering the most entries ($weights: node id =>
     * entries; nodes without entries count once), or 'mixed' when production and non-production each cover more than
     * MIXED_SHARE of them. Nodes without facts count as unspecified. $fallback when there are no nodes.
     */
    public static function combined(array $nodes, array $weights, string $fallback): string
    {
        $by = [];
        $total = 0;
        foreach ($nodes as $id => $n) {
            $d = self::declared($n);
            $d = $d === 'unknown' ? Config::DEFAULT_ENVIRONMENT : $d;
            $w = max(1, Dims::int($weights[$id] ?? $weights[(string)$id] ?? 0));
            $by[$d] = ($by[$d] ?? 0) + $w;
            $total += $w;
        }
        if ($total === 0) {
            return $fallback;
        }
        if (($by['production'] ?? 0) > $total * self::MIXED_SHARE &&
            ($by['non-production'] ?? 0) > $total * self::MIXED_SHARE) {
            return 'mixed';
        }
        arsort($by);
        $top = array_key_first($by);
        // a declared value wins over unspecified at equal weight
        foreach ($by as $v => $w) {
            if ($w === $by[$top] && $v !== Config::DEFAULT_ENVIRONMENT) {
                return $v;
            }
        }

        return (string)$top;
    }

    /**
     * Sites a node wrote to on [$start, $end): its current site, the previous one instead when it changed after the
     * day, both when it changed during the day. '' is never a site.
     */
    public static function nodeSites(array $node, int $start, int $end): array
    {
        $e = $node['env'] ?? null;
        if (!is_array($e)) {
            return [];
        }
        $site = (string)($e['site'] ?? '');
        $prev = (string)($e['site_prev'] ?? '');
        $at = Dims::int($e['site_at'] ?? 0);
        if ($prev !== '' && $at >= $end) {
            $out = [$prev];
        } elseif ($prev !== '' && $at >= $start) {
            $out = [$prev, $site];
        } else {
            $out = [$site];
        }

        return array_values(array_unique(array_filter($out, fn($s) => $s !== '')));
    }

    /**
     * facts.env of a day. $nodes: the day's active nodes (nodeRows()), $nodeN: entries per node id (node_n:<day>),
     * $prevSites: sites of the previous closed day (null when unknown), $recent: stat_node rows of the last days for
     * the gap of a site switch.
     */
    public static function dayEnv(array $nodes, array $nodeN, ?array $prevSites, array $recent, int $day): array
    {
        $start = Sql::dayStart($day);
        $end = $start + 86400;
        $declared = [];
        $aliases = [];
        $classes = array_fill_keys(self::CLASS_KEYS, []);
        $urlH = [];
        $nsH = [];
        $sites = [];
        foreach ($nodes as $id => $n) {
            $d = self::declared($n);
            $declared[$d] ??= ['nodes' => 0, 'entries' => 0];
            $declared[$d]['nodes']++;
            $declared[$d]['entries'] += Dims::int($nodeN[(string)$id] ?? 0);
            $e = $n['env'];
            if (!is_array($e)) {
                continue;
            }
            $alias = (string)($e['alias'] ?? '');
            if ($alias !== '') {
                $aliases[$alias] = ($aliases[$alias] ?? 0) + 1;
            }
            foreach (self::CLASS_KEYS as $k) {
                $v = (string)($e[$k] ?? '');
                $v = $v === '' ? 'unknown' : $v;
                $classes[$k][$v] = ($classes[$k][$v] ?? 0) + 1;
            }
            foreach ([['url_h', &$urlH], ['ns_h', &$nsH]] as [$k, &$set]) {
                $h = (string)($e[$k] ?? '');
                if (preg_match('/^[0-9a-f]{16}$/', $h) === 1) {
                    $set[$h] = true;
                }
            }
            unset($set);
            foreach (self::nodeSites($n, $start, $end) as $site) {
                $sites[$site] = ($sites[$site] ?? 0) + 1;
            }
        }
        $canon = array_diff(array_keys($declared), [Config::DEFAULT_ENVIRONMENT, 'unknown']);
        $withFacts = array_diff(array_keys($declared), ['unknown']);
        ksort($declared);
        ksort($aliases);
        foreach ($classes as &$cl) {
            ksort($cl);
        }
        unset($cl);
        $urlH = array_keys($urlH);
        $nsH = array_keys($nsH);
        sort($urlH);
        sort($nsH);
        arsort($sites);
        $siteList = [];
        foreach (array_slice($sites, 0, self::MAX_HASHES, true) as $site => $count) {
            $siteList[] = ['site' => (string)$site, 'nodes' => $count];
        }
        [$switch, $continuity, $gap] = self::siteChange($nodes, array_map('strval', array_keys($sites)), $prevSites,
            $recent, $start, $end);

        return [
            'declared'        => $declared,
            'aliases'         => $aliases,
            'mixed'           => count($canon) > 1 ? 1 : 0,
            'partial'         => (in_array(Config::DEFAULT_ENVIRONMENT, $withFacts, true) && count($canon) > 0) ? 1 : 0,
            'classes'         => $classes,
            'url_h'           => array_slice($urlH, 0, self::MAX_HASHES),
            'ns_h'            => array_slice($nsH, 0, self::MAX_HASHES),
            'sites'           => $siteList,
            'site_switch'     => $switch,
            'site_continuity' => $continuity,
            'site_gap_s'      => $gap,
        ];
    }

    /**
     * [site_switch, site_continuity, site_gap_s] of a day: a switch is a site of the day not among the previous
     * closed day's sites; continuity means a node that wrote to an old site writes to a new one (a failover of the
     * database under running nodes); the gap is the time between the last write under an old site and the first
     * under a new one (null when it cannot be told).
     */
    public static function siteChange(array $nodes, array $sites, ?array $prevSites, array $recent, int $start,
                                      int $end): array
    {
        if ($prevSites === null || $prevSites === [] || $sites === []) {
            return [0, 0, null];
        }
        $new = array_values(array_diff($sites, $prevSites));
        if ($new === []) {
            return [0, 0, null];
        }
        $continuity = 0;
        $newStart = null;
        foreach ($nodes as $n) {
            $e = $n['env'] ?? null;
            if (!is_array($e) || !in_array((string)($e['site'] ?? ''), $new, true)) {
                continue;
            }
            $moved = in_array((string)($e['site_prev'] ?? ''), $prevSites, true);
            if ($moved) {
                $continuity = 1;
            }
            $t = $moved ? Dims::int($e['site_at'] ?? 0) : Dims::int($n['first_seen'] ?? 0);
            if ($t > 0) {
                $newStart = $newStart === null ? $t : min($newStart, $t);
            }
        }
        $oldEnd = null;
        foreach ($recent as $n) {
            $e = $n['env'] ?? null;
            if (!is_array($e)) {
                continue;
            }
            $site = (string)($e['site'] ?? '');
            $t = null;
            if (in_array($site, $prevSites, true) && !in_array($site, $new, true)) {
                $t = Dims::int($n['last_seen'] ?? 0);
            } elseif (in_array($site, $new, true) && in_array((string)($e['site_prev'] ?? ''), $prevSites, true)) {
                $t = Dims::int($e['site_at'] ?? 0);
            }
            if ($t !== null && $t > 0) {
                $oldEnd = $oldEnd === null ? $t : max($oldEnd, $t);
            }
        }
        $gap = ($newStart === null || $oldEnd === null) ? null : max(0, $newStart - $oldEnd);

        return [1, $continuity, $gap];
    }

    /** True when a day's facts.env says the system database was restored, moved or copied (see COPY_GAP). */
    public static function copyNotice(?array $env): bool
    {
        return is_array($env) && Dims::int($env['site_switch'] ?? 0) === 1 &&
            Dims::int($env['site_continuity'] ?? 0) === 0 && Dims::int($env['site_gap_s'] ?? 0) > self::COPY_GAP;
    }

    /**
     * facts.nodes: entries per keyed node id (first 12 hex characters of HMAC(k_name, 'node|' . node key)), the
     * MAX_DAY_NODES nodes with the most entries plus 'other'. Copies of one installation share the key, so the same
     * node has the same id in both.
     */
    public static function keyedNodes(array $nodes, array $nodeN, string $nameKey): array
    {
        $out = [];
        $other = Dims::int($nodeN['other'] ?? 0);
        foreach ($nodeN as $id => $n) {
            if ((string)$id === 'other') {
                continue;
            }
            $key = (string)($nodes[(int)$id]['node_key'] ?? '');
            if ($key === '') {
                $other += Dims::int($n);
                continue;
            }
            $nh = Names::hash($nameKey, 'node|' . $key, 12);
            $out[$nh] = ($out[$nh] ?? 0) + Dims::int($n);
        }
        uksort($out, fn($a, $b) => [$out[$b], $a] <=> [$out[$a], $b]);
        foreach (array_slice($out, self::MAX_DAY_NODES, null, true) as $nh => $n) {
            $other += $n;
            unset($out[$nh]);
        }
        ksort($out, SORT_STRING);
        if ($other > 0) {
            $out['other'] = $other;
        }

        return $out;
    }

    /**
     * facts.capacity from the node-hours with a recorded line (stat_distinct node_h): active node-hours, CPU hours of
     * the nodes that have a CPU quota (a string with two decimals), node-hours of nodes without a quota by their
     * cpu_count (a pod without a limit sees every core of its host, so those are never multiplied), and the most
     * nodes in one hour.
     */
    public static function capacity(array $nodeHours, array $nodes): array
    {
        $active = 0;
        $cpu = 0.0;
        $noQuota = 0;
        $byCount = [];
        $perHour = [];
        foreach ($nodeHours as $ref) {
            $ref = Dims::int($ref);
            $id = intdiv($ref, 100);
            $h = $ref % 100;
            $perHour[$h] = ($perHour[$h] ?? 0) + 1;
            $active++;
            $q = $nodes[$id]['cpu_quota'] ?? null;
            $q = ($q === null || $q === '') ? 0.0 : (float)$q;
            if ($q > 0) {
                $cpu += $q;
            } else {
                $noQuota++;
                $k = (string)Dims::int($nodes[$id]['cpu_count'] ?? 0);
                $byCount[$k] = ($byCount[$k] ?? 0) + 1;
            }
        }
        ksort($byCount, SORT_NATURAL);

        return [
            'active_node_hours'          => $active,
            'cpu_hours'                  => number_format($cpu, 2, '.', ''),
            'node_hours_no_quota'        => $noQuota,
            'no_quota_by_cpu_count'      => $byCount,
            'max_nodes_per_hour'         => $perHour === [] ? 0 : max($perHour),
        ];
    }

    /** Sample databases named in connector settings (matched on the database or file name, trailing digits ignored). */
    public const SAMPLE_DATABASES = ['sakila', 'world', 'northwind', 'adventureworks', 'adventureworkslt',
        'adventureworksdw', 'dellstore', 'pagila', 'chinook', 'classicmodels', 'employees', 'sportsdb'];

    /**
     * Class of a connector target (Names::connectorCanonical()): sample (a sample database), nonprod (a host or
     * database name with a non-production token), loopback (a database on the same host), other; unknown when the
     * target cannot be determined.
     */
    public static function connectorClass(?string $canon): string
    {
        if ($canon === null || $canon === '') {
            return 'unknown';
        }
        $parts = explode('|', strtolower($canon));
        array_shift($parts);
        $loopback = false;
        $nonprod = false;
        foreach ($parts as $part) {
            foreach (explode(',', $part) as $p) {
                $p = trim($p);
                if ($p === '') {
                    continue;
                }
                // host:port, host\instance, service:name, sid:name, db:name, /path/file.ext
                if (preg_match('/^(service|sid|db):(.*)$/', $p, $m)) {
                    $p = $m[2];
                }
                $host = preg_replace('/(:\d+|\\\\.*)$/', '', $p);
                if ($host === 'loopback') {
                    $loopback = true;
                    continue;
                }
                $base = rtrim((string)preg_replace('/\.[a-z0-9]{1,8}$/', '', basename(str_replace('\\', '/', $p))),
                    '0123456789');
                if (in_array($base, self::SAMPLE_DATABASES, true)) {
                    return 'sample';
                }
                $cls = str_contains($host, '.') && !str_contains($p, '/') ? Names::envClass($host, true) :
                    Names::envClass($p);
                if ($cls === 'nonprod') {
                    $nonprod = true;
                }
            }
        }

        return $nonprod ? 'nonprod' : ($loopback ? 'loopback' : 'other');
    }

    /** Testing / long-running worker hook. */
    public static function reset(): void
    {
        self::$lastAt = 0;
        self::$beforeUpdate = null;
        self::$web = null;
    }
}
