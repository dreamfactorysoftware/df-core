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
 * into a savepoint that is later rolled back. The connection is opened once per run (no automatic reconnect), always
 * on the write server of a read/write split, and is closed again after the run (purge()). Every wait is bounded:
 * - connecting: CONNECT_TIMEOUT seconds (MySQL/MariaDB and PostgreSQL connect timeout, SQL Server login timeout);
 * - answers from the server: timeout() seconds (MySQL/MariaDB: client read timeout, including the handshake;
 *   MySQL: max_execution_time for reads; MariaDB: max_statement_time; PostgreSQL: statement_timeout; SQL Server:
 *   query timeout);
 * - locks: LOCK_WAIT_MS (row locks, and on MySQL/MariaDB also table, metadata and global read locks; SQLite: busy
 *   timeout of this connection only).
 */
final class Sql
{
    public const CONNECTION = 'df_stats';
    public const LOCK_WAIT_MS = 2000;
    /** Seconds to wait for a connection on the dedicated statistics connection. */
    public const CONNECT_TIMEOUT = 3;
    /** Seconds a statement may take in a web worker (after the response, the tick, an administrator's read refresh). */
    public const TIMEOUT_WEB = 5;
    /** Seconds a statement may take in a console process (df:stats, the scheduler entry). */
    public const TIMEOUT_CONSOLE = 30;
    /** stat_state row that says the tables are complete (written by Tables::install()). */
    public const SCHEMA_STATE = 'schema:version';
    /** Statistics rows waiting to be folded above which the flusher stops moving files into the database. */
    public static int $stagingCap = 500000;
    /** Largest IN list and id list per statement. */
    public const IN_MAX = 1000;

    public const TABLES = [
        'stat_node', 'stat_segment', 'stat_bucket', 'stat_bucket_ids', 'stat_hop', 'stat_hour', 'stat_day',
        'stat_adjust', 'stat_chain', 'stat_snapshot', 'stat_distinct', 'stat_state',
    ];

    /** Testing hook: use this existing connection as it is and never purge it. */
    public static ?string $fixed = null;

    /** Statement timeout in seconds for connections opened from now on (0: by context, see timeout()). */
    public static int $timeout = 0;

    /**
     * End of the current web-side run (microtime; 0: none): no statement starts on the statistics connection after it,
     * so many quick statements on a slow database cannot add up beyond the run's time (see withDeadline()).
     */
    public static float $deadline = 0.0;

    /** Seconds a run started from a web request (after its response, or the loopback tick) may take in all. */
    public const WEB_RUN_SECONDS = 3.0;

    /** @var \WeakMap<Connection,bool>|null connections that check the deadline */
    private static ?\WeakMap $checked = null;

    private static bool $configured = false;

    public static function name(): string
    {
        return self::$fixed ?? self::CONNECTION;
    }

    /**
     * The dedicated statistics connection, connected. Throws when the database cannot be reached; the next call
     * tries again from scratch.
     */
    public static function connection(): Connection
    {
        if (self::$fixed !== null) {
            return self::checkDeadline(DB::connection(self::$fixed));
        }
        if (self::$configured) {
            return self::checkDeadline(DB::connection(self::CONNECTION));
        }
        $default = (string)config('database.default');
        $cfg = config('database.connections.' . $default);
        if (!is_array($cfg)) {
            throw new \RuntimeException('No default database connection is configured.');
        }
        try {
            DB::purge(self::CONNECTION);
        } catch (\Throwable $e) {
        }
        config(['database.connections.' . self::CONNECTION => self::prepare($cfg)]);
        self::$configured = true;
        try {
            $c = DB::connection(self::CONNECTION);
            // one connection per run: a lost connection ends the run instead of being re-established
            $c->setReconnector(function () {
                throw new \RuntimeException('Lost connection to the statistics database; it is not re-established ' .
                    'within a run.');
            });
            self::checkDeadline($c);
            self::open($c);
            self::setLimits($c);

            return $c;
        } catch (\Throwable $e) {
            self::purge();
            throw $e;
        }
    }

    /** Statement timeout in seconds: $timeout when set, else TIMEOUT_CONSOLE in the console and TIMEOUT_WEB otherwise. */
    public static function timeout(): int
    {
        if (self::$timeout > 0) {
            return self::$timeout;
        }

        return PHP_SAPI === 'cli' ? self::TIMEOUT_CONSOLE : self::TIMEOUT_WEB;
    }

    /** Runs $fn with no statistics statement started more than $seconds from now (see $deadline). */
    public static function withDeadline(float $seconds, callable $fn): mixed
    {
        $prev = self::$deadline;
        self::$deadline = microtime(true) + $seconds;
        try {
            return $fn();
        } finally {
            self::$deadline = $prev;
        }
    }

    /** Makes $c refuse statements once the deadline has passed (registered once per connection). */
    private static function checkDeadline(Connection $c): Connection
    {
        self::$checked ??= new \WeakMap();
        if (!isset(self::$checked[$c])) {
            self::$checked[$c] = true;
            $c->beforeExecuting(function () {
                if (self::$deadline > 0 && microtime(true) > self::$deadline) {
                    throw new DeadlineReached('The statistics run reached its time limit; it continues with a ' .
                        'later run.');
                }
            });
        }

        return $c;
    }

    /** Runs $fn with connections opened inside it using a statement timeout of $seconds. */
    public static function withTimeout(int $seconds, callable $fn): mixed
    {
        $prev = self::$timeout;
        self::$timeout = $seconds;
        try {
            return $fn();
        } finally {
            self::$timeout = $prev;
        }
    }

    /**
     * Configuration of the dedicated connection: the write server of a read/write split (reads right after writes
     * must see them), a short connect timeout unless one is configured.
     */
    public static function prepare(array $cfg): array
    {
        if (array_key_exists('read', $cfg) || array_key_exists('write', $cfg)) {
            $w = $cfg['write'] ?? [];
            if (is_array($w) && isset($w[0]) && is_array($w[0])) {
                $w = $w[0];
            }
            unset($cfg['read'], $cfg['write'], $cfg['sticky']);
            if (is_array($w)) {
                $cfg = array_merge($cfg, $w);
            }
        }

        return self::withConnectTimeout($cfg);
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

    /**
     * Connects now. On MySQL/MariaDB the client read timeout (mysqlnd.net_read_timeout, read when connecting) is set to
     * timeout() for this connection only and restored right after, so neither the handshake nor a later answer can
     * hold the process longer.
     */
    private static function open(Connection $c): void
    {
        $prev = false;
        if (in_array($c->getDriverName(), ['mysql', 'mariadb'], true) && function_exists('ini_get')) {
            $prev = @ini_get('mysqlnd.net_read_timeout');
            if ($prev !== false) {
                @ini_set('mysqlnd.net_read_timeout', (string)self::timeout());
            }
        }
        try {
            $c->getPdo();
        } finally {
            if ($prev !== false) {
                @ini_set('mysqlnd.net_read_timeout', (string)$prev);
            }
        }
    }

    /** Closes the dedicated connection (one connect per run). */
    public static function purge(): void
    {
        Names::useConnection(null);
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

    /** Session limits of the dedicated connection (see the class description). A refused setting keeps the default. */
    public static function setLimits(Connection $c): void
    {
        $ms = self::LOCK_WAIT_MS;
        $sec = max(1, intdiv($ms, 1000));
        $stmt = self::timeout();
        $try = function (string $sql) use ($c): bool {
            try {
                $c->statement($sql);

                return true;
            } catch (\Throwable $e) {
                return false;
            }
        };
        switch ($c->getDriverName()) {
            case 'mysql':
            case 'mariadb':
                if (!$try('SET SESSION innodb_lock_wait_timeout = ' . $sec . ', lock_wait_timeout = ' . $sec)) {
                    $try('SET SESSION innodb_lock_wait_timeout = ' . $sec);
                }
                $maria = false;
                try {
                    $maria = stripos((string)$c->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
                } catch (\Throwable $e) {
                }
                $try($maria ? 'SET SESSION max_statement_time = ' . $stmt :
                    'SET SESSION max_execution_time = ' . ($stmt * 1000));
                break;
            case 'pgsql':
                $try("SET lock_timeout = '" . $ms . "ms'");
                $try("SET statement_timeout = '" . ($stmt * 1000) . "ms'");
                break;
            case 'sqlsrv':
                $try('SET LOCK_TIMEOUT ' . $ms);
                if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
                    try {
                        $c->getPdo()->setAttribute(constant('PDO::SQLSRV_ATTR_QUERY_TIMEOUT'), $stmt);
                    } catch (\Throwable $e) {
                    }
                }
                break;
            case 'sqlite':
                $try('PRAGMA busy_timeout = ' . $ms);
                // large enough that a statistics transaction does not spill to an exclusive lock early
                $try('PRAGMA cache_size = -16384');
                break;
        }
    }

    /** Lock timeout only (kept for callers that set up a connection themselves). */
    public static function setLockTimeout(Connection $c): void
    {
        self::setLimits($c);
    }

    public static function driver(?Connection $c = null): string
    {
        $d = ($c ?? self::connection())->getDriverName();

        return $d === 'mariadb' ? 'mysql' : $d;
    }

    /**
     * 'ok' when the statistics tables are installed completely, 'missing' when they are not (or not completely: see
     * Tables::install()). Throws when the database cannot be asked. One query.
     */
    public static function check(?Connection $c = null): string
    {
        $c ??= self::connection();
        try {
            $v = $c->table('stat_state')->where('name', self::SCHEMA_STATE)->value('value');
        } catch (QueryException $e) {
            if (self::isMissingTable($e)) {
                return 'missing';
            }
            throw $e;
        }

        return ((string)$v) === Tables::VERSION ? 'ok' : 'missing';
    }

    /** True when the statistics tables are installed completely; false also when the database cannot be asked. */
    public static function ready(?Connection $c = null): bool
    {
        try {
            return self::check($c) === 'ok';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** True for "this table does not exist" on any driver. */
    public static function isMissingTable(\Throwable $e): bool
    {
        $info = ($e instanceof \PDOException) ? ($e->errorInfo ?? null) : null;
        $state = is_array($info) ? (string)($info[0] ?? '') : (string)$e->getCode();
        if (in_array($state, ['42S02', '42P01'], true)) {
            return true;
        }
        $m = strtolower($e->getMessage());

        return str_contains($m, 'no such table') || str_contains($m, 'invalid object name') ||
            str_contains($m, "doesn't exist") || str_contains($m, 'does not exist');
    }

    /**
     * Rows waiting to be folded, estimated from the id range of the staging tables (two index lookups each, no
     * count): never below the real number.
     */
    public static function stagedEstimate(Connection $c): int
    {
        $n = 0;
        foreach (['stat_bucket', 'stat_hop'] as $t) {
            $max = $c->table($t)->max('id');
            if ($max !== null) {
                $n += Dims::int($max) - Dims::int($c->table($t)->min('id')) + 1;
            }
        }

        return $n;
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
        if ($e instanceof DeadlineReached) {
            return true;
        }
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
        self::$timeout = 0;
        self::$stagingCap = 500000;
    }
}
