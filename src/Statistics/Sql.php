<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Database helpers for request statistics, portable across MySQL/MariaDB, PostgreSQL, SQL Server and SQLite.
 *
 * All statistics work uses its own connection, 'df_stats', cloned at runtime from the default connection's
 * configuration. An open transaction on the default connection (left by the request) therefore never turns this work
 * into a savepoint that is later rolled back. The connection waits at most two seconds for a lock and is closed again
 * after each run (purge()).
 */
final class Sql
{
    public const CONNECTION = 'df_stats';
    public const LOCK_WAIT_MS = 2000;
    /** Seconds to wait for a connection on the dedicated statistics connection. */
    public const CONNECT_TIMEOUT = 5;
    /** Largest IN list and id list per statement. */
    public const IN_MAX = 1000;

    public const TABLES = [
        'stat_node', 'stat_segment', 'stat_bucket', 'stat_bucket_ids', 'stat_hop', 'stat_hour', 'stat_day',
        'stat_adjust', 'stat_chain', 'stat_snapshot', 'stat_distinct', 'stat_state',
    ];

    /** Testing hook: use this existing connection as it is and never purge it. */
    public static ?string $fixed = null;

    private static bool $configured = false;

    public static function name(): string
    {
        return self::$fixed ?? self::CONNECTION;
    }

    public static function connection(): Connection
    {
        if (self::$fixed !== null) {
            return DB::connection(self::$fixed);
        }
        if (!self::$configured) {
            $default = (string)config('database.default');
            $cfg = config('database.connections.' . $default);
            if (!is_array($cfg)) {
                throw new \RuntimeException('No default database connection is configured.');
            }
            config(['database.connections.' . self::CONNECTION => self::withConnectTimeout($cfg)]);
            self::$configured = true;
            $c = DB::connection(self::CONNECTION);
            self::setLockTimeout($c);

            return $c;
        }

        return DB::connection(self::CONNECTION);
    }

    /**
     * Connection settings with a short connect timeout (CONNECT_TIMEOUT seconds) unless one is configured, so an
     * unreachable database holds a statistics run for seconds rather than the driver default.
     */
    public static function withConnectTimeout(array $cfg): array
    {
        $driver = (string)($cfg['driver'] ?? '');
        if (in_array($driver, ['mysql', 'mariadb', 'pgsql'], true)) {
            $opts = is_array($cfg['options'] ?? null) ? $cfg['options'] : [];
            if (!array_key_exists(\PDO::ATTR_TIMEOUT, $opts)) {
                $opts[\PDO::ATTR_TIMEOUT] = self::CONNECT_TIMEOUT;
            }
            $cfg['options'] = $opts;
        } elseif ($driver === 'sqlsrv' && !isset($cfg['login_timeout'])) {
            $cfg['login_timeout'] = self::CONNECT_TIMEOUT;
        }

        return $cfg;
    }

    /** Closes the dedicated connection (one connect per run). */
    public static function purge(): void
    {
        if (self::$fixed !== null) {
            return;
        }
        if (self::$configured) {
            try {
                DB::purge(self::CONNECTION);
            } catch (\Throwable $e) {
            }
        }
        self::$configured = false;
    }

    public static function setLockTimeout(Connection $c): void
    {
        $ms = self::LOCK_WAIT_MS;
        try {
            switch ($c->getDriverName()) {
                case 'mysql':
                case 'mariadb':
                    $c->statement('SET SESSION innodb_lock_wait_timeout = ' . max(1, intdiv($ms, 1000)));
                    break;
                case 'pgsql':
                    $c->statement("SET lock_timeout = '" . $ms . "ms'");
                    break;
                case 'sqlsrv':
                    $c->statement('SET LOCK_TIMEOUT ' . $ms);
                    break;
                case 'sqlite':
                    $c->statement('PRAGMA busy_timeout = ' . $ms);
                    break;
            }
        } catch (\Throwable $e) {
            // a server that refuses the setting keeps its own default
        }
    }

    public static function driver(?Connection $c = null): string
    {
        $d = ($c ?? self::connection())->getDriverName();

        return $d === 'mariadb' ? 'mysql' : $d;
    }

    /** True when every statistics table exists (one schema query). */
    public static function ready(?Connection $c = null): bool
    {
        $c ??= self::connection();
        try {
            return $c->getSchemaBuilder()->hasTable('stat_state') && $c->getSchemaBuilder()->hasTable('stat_bucket');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Rows per multi-row statement for $cols columns: below every driver's bound-parameter limit. */
    public static function rowsPerStatement(int $cols, ?string $driver = null): int
    {
        $cols = max(1, $cols);
        $driver ??= self::driver();
        $n = match ($driver) {
            'sqlsrv' => intdiv(2000, $cols),
            'sqlite' => intdiv(999, $cols),
            default  => min(1000, intdiv(60000, $cols)),
        };

        return max(1, $n);
    }

    /** Splits rows (arrays of equal keys) into chunks for multi-row statements. */
    public static function chunkRows(array $rows, ?string $driver = null): array
    {
        if ($rows === []) {
            return [];
        }
        $first = reset($rows);

        return array_chunk(array_values($rows), self::rowsPerStatement(count((array)$first), $driver));
    }

    /** Splits a list of values for IN lists (at most 1000 each). */
    public static function inChunks(array $values): array
    {
        return array_chunk(array_values($values), self::IN_MAX);
    }

    /** Rows per fold batch: below SQL Server's lock escalation threshold and SQLite's limits. */
    public static function batchSize(?string $driver = null): int
    {
        $driver ??= self::driver();

        return ($driver === 'sqlsrv' || $driver === 'sqlite') ? 1000 : 5000;
    }

    public static function insert(Connection $c, string $table, array $rows): void
    {
        foreach (self::chunkRows($rows, self::driver($c)) as $chunk) {
            $c->table($table)->insert($chunk);
        }
    }

    /**
     * Inserts the rows that do not violate the unique key $unique; returns the number of rows inserted where the
     * driver reports it. MySQL: INSERT IGNORE; PostgreSQL: ON CONFLICT DO NOTHING; SQLite: INSERT OR IGNORE;
     * SQL Server: INSERT ... SELECT ... WHERE NOT EXISTS, retried row by row on a duplicate key error.
     */
    public static function insertIgnore(Connection $c, string $table, array $rows, array $unique): int
    {
        if ($rows === []) {
            return 0;
        }
        // duplicates inside the batch itself
        $seen = [];
        foreach ($rows as $r) {
            $k = '';
            foreach ($unique as $u) {
                $k .= $r[$u] . "\x1f";
            }
            $seen[$k] = $r;
        }
        $rows = array_values($seen);
        $driver = self::driver($c);
        $n = 0;
        if ($driver !== 'sqlsrv') {
            foreach (self::chunkRows($rows, $driver) as $chunk) {
                $n += (int)$c->table($table)->insertOrIgnore($chunk);
            }

            return $n;
        }
        foreach (self::chunkRows($rows, $driver) as $chunk) {
            try {
                $n += self::sqlsrvInsertMissing($c, $table, $chunk, $unique);
            } catch (QueryException $e) {
                if (!self::isDuplicate($e)) {
                    throw $e;
                }
                foreach ($chunk as $row) {
                    try {
                        $n += self::sqlsrvInsertMissing($c, $table, [$row], $unique);
                    } catch (QueryException $e2) {
                        if (!self::isDuplicate($e2)) {
                            throw $e2;
                        }
                    }
                }
            }
        }

        return $n;
    }

    private static function sqlsrvInsertMissing(Connection $c, string $table, array $rows, array $unique): int
    {
        $g = $c->getQueryGrammar();
        $cols = array_keys($rows[0]);
        $colList = implode(', ', array_map(fn($x) => $g->wrap($x), $cols));
        $values = [];
        $bindings = [];
        foreach ($rows as $r) {
            $values[] = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
            foreach ($cols as $col) {
                $bindings[] = $r[$col];
            }
        }
        $on = implode(' AND ', array_map(fn($u) => 't.' . $g->wrap($u) . ' = v.' . $g->wrap($u), $unique));
        $sql = 'INSERT INTO ' . $g->wrapTable($table) . ' (' . $colList . ') SELECT ' .
            implode(', ', array_map(fn($x) => 'v.' . $g->wrap($x), $cols)) .
            ' FROM (VALUES ' . implode(', ', $values) . ') AS v (' . $colList . ') WHERE NOT EXISTS (SELECT 1 FROM ' .
            $g->wrapTable($table) . ' t WHERE ' . $on . ')';

        return $c->affectingStatement($sql, $bindings);
    }

    /** Duplicate key error on any driver. */
    public static function isDuplicate(\Throwable $e): bool
    {
        $info = ($e instanceof \PDOException) ? ($e->errorInfo ?? null) : null;
        $state = is_array($info) ? (string)($info[0] ?? '') : (string)$e->getCode();
        $native = is_array($info) ? (string)($info[1] ?? '') : '';
        if ($state === '23505' || in_array($native, ['1062', '2627', '2601'], true)) {
            return true;
        }
        $m = $e->getMessage();

        return stripos($m, 'UNIQUE constraint failed') !== false || stripos($m, 'Duplicate entry') !== false ||
            stripos($m, 'duplicate key') !== false;
    }

    /**
     * True for errors that mean "try again later" rather than "this input is bad": connection loss, lock wait
     * timeouts, deadlocks, a busy SQLite database, a missing table.
     */
    public static function isTransient(\Throwable $e): bool
    {
        $info = ($e instanceof \PDOException) ? ($e->errorInfo ?? null) : null;
        $state = is_array($info) ? (string)($info[0] ?? '') : (string)$e->getCode();
        $native = is_array($info) ? (string)($info[1] ?? '') : '';
        if (str_starts_with($state, '08') || in_array($state, ['40001', '40P01', '55P03', 'HYT00', '57014', '42S02',
                '42P01'], true)) {
            return true;
        }
        if (in_array($native, ['1205', '1213', '2002', '2006', '2013', '1222', '208'], true)) {
            return true;
        }
        $m = strtolower($e->getMessage());
        foreach (['database is locked', 'busy', 'lock wait timeout', 'deadlock', 'no such table', 'gone away',
                     'connection refused', 'lost connection', 'could not connect', 'server has closed',
                     'lock request time out', 'invalid object name'] as $needle) {
            if (str_contains($m, $needle)) {
                return true;
            }
        }

        return $e instanceof \PDOException && !$e instanceof QueryException;
    }

    /** Current time according to the database server, in unix seconds. */
    public static function dbEpoch(?Connection $c = null): int
    {
        $c ??= self::connection();
        $sql = match (self::driver($c)) {
            'mysql'  => 'SELECT UNIX_TIMESTAMP() AS t',
            'pgsql'  => 'SELECT CAST(EXTRACT(EPOCH FROM NOW()) AS BIGINT) AS t',
            'sqlsrv' => "SELECT DATEDIFF_BIG(second, '1970-01-01', SYSUTCDATETIME()) AS t",
            default  => "SELECT CAST(strftime('%s','now') AS INTEGER) AS t",
        };
        $row = (array)$c->selectOne($sql);

        return Dims::int($row['t'] ?? 0);
    }

    /** Value of a stat_state row (null when missing or empty). */
    public static function state(Connection $c, string $name): ?string
    {
        $v = $c->table('stat_state')->where('name', $name)->value('value');

        return $v === null ? null : (string)$v;
    }

    /** Sets a stat_state value, inserting the row when missing. */
    public static function setState(Connection $c, string $name, ?string $value, ?int $now = null): void
    {
        $now ??= time();
        $n = $c->table('stat_state')->where('name', $name)->update(['value' => $value, 'updated_at' => $now]);
        if ($n === 0 && !$c->table('stat_state')->where('name', $name)->exists()) {
            try {
                $c->table('stat_state')->insert(['name' => $name, 'value' => $value, 'updated_at' => $now]);
            } catch (QueryException $e) {
                if (!self::isDuplicate($e)) {
                    throw $e;
                }
                $c->table('stat_state')->where('name', $name)->update(['value' => $value, 'updated_at' => $now]);
            }
        }
    }

    /** Adds $by to an integer stat_state value. */
    public static function addState(Connection $c, string $name, int $by, ?int $now = null): void
    {
        if ($by === 0) {
            return;
        }
        // the value column is text: the sum is computed here (callers hold the rollup lease or accept a lost update)
        $cur = self::state($c, $name);
        self::setState($c, $name, (string)(Dims::int($cur) + $by), $now ?? time());
    }

    /** Deletes rows by id in chunks; returns the number deleted. */
    public static function deleteIds(Connection $c, string $table, array $ids): int
    {
        $n = 0;
        foreach (self::inChunks($ids) as $chunk) {
            $n += $c->table($table)->whereIn('id', $chunk)->delete();
        }

        return $n;
    }

    /** YYYYMMDD of a unix time (UTC). */
    public static function day(int $t): int
    {
        return (int)gmdate('Ymd', $t);
    }

    /** Unix time of 00:00 UTC on day YYYYMMDD. */
    public static function dayStart(int $day): int
    {
        return gmmktime(0, 0, 0, intdiv($day, 100) % 100, $day % 100, intdiv($day, 10000));
    }

    /** The day after YYYYMMDD. */
    public static function nextDay(int $day): int
    {
        return self::day(self::dayStart($day) + 86400);
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::purge();
        self::$fixed = null;
    }
}
