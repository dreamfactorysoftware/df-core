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
 *   db, dbhost  system database name class; system database host class (loopback, address, internal, nonprod, prod,
 *               named)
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
            'db'       => $part(fn() => self::dbNameClass($c)),
            'dbhost'   => $part(fn() => self::dbHostClass($c)),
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

    /** Testing / long-running worker hook. */
    public static function reset(): void
    {
        self::$lastAt = 0;
        self::$beforeUpdate = null;
        self::$web = null;
    }
}
