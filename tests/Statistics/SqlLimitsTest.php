<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\DB;

/**
 * The statistics connection never waits longer than its limits, whatever the database does, and never reconnects
 * within a run.
 */
class SqlLimitsTest extends StatsTestCase
{
    /** @var resource|null a listening socket that accepts connections and never answers */
    private $silent = null;
    private string $sqliteFile = '';

    public function tearDown(): void
    {
        if ($this->silent !== null) {
            @fclose($this->silent);
        }
        if ($this->sqliteFile !== '') {
            @unlink($this->sqliteFile);
        }
        parent::tearDown();
    }

    /** A server that completes the TCP handshake (kernel backlog) and then never sends a byte. */
    private function silentPort(): int
    {
        $this->silent = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($this->silent, $errstr);

        return (int)substr(strrchr(stream_socket_get_name($this->silent, false), ':'), 1);
    }

    private function useDefault(array $cfg): void
    {
        config(['database.connections.sys_under_test' => $cfg + ['prefix' => ''],
                'database.default'                    => 'sys_under_test']);
        Sql::reset();
    }

    private function seedSegments(): void
    {
        $key = NodeIdentity::key();
        $dir = $this->dir . '/' . $key;
        @mkdir($dir, 0775, true);
        $t = time() - 3600;
        for ($i = 0; $i < 3; $i++) {
            $name = SegmentWriter::segmentName($t + $i * 60, 0, 60);
            file_put_contents("$dir/$name.seg", LineFormat::encode(['ts' => $t + $i * 60, 'kind' => 'e',
                'channel' => 'api', 'origin' => 'ext', 'svc_id' => 5, 'verb' => 'GET', 'status' => 200,
                'stop' => 'service', 'n' => 1, 'units' => 1]) . "\n");
        }
    }

    public function testMysqlServerThatNeverAnswersIsGivenUpWithinTheTimeout()
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql is not loaded');
        }
        $this->useDefault(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $this->silentPort(),
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8mb4']);
        $before = ini_get('mysqlnd.net_read_timeout');
        Sql::$timeout = 1;
        $t = microtime(true);
        try {
            Sql::connection();
            $this->fail('connected to a server that never answers');
        } catch (\Throwable $e) {
        }
        $this->assertLessThan(3.0, microtime(true) - $t);
        // the client read timeout is changed for the statistics connection only
        $this->assertSame($before, ini_get('mysqlnd.net_read_timeout'));
    }

    public function testRequestPathRunsAgainstASilentServerEndQuicklyAndPauseTheNode()
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql is not loaded');
        }
        $this->useDefault(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $this->silentPort(),
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8mb4']);
        $this->seedSegments();
        Sql::$timeout = 1;
        $t = microtime(true);
        $rep = Flusher::run(new Budget(500, 2097152), ['lock_required' => false]);
        $this->assertSame('db_unavailable', $rep['stopped']);
        $this->assertNull(Rollup::maybeRun(new Budget(2000), ['force' => true]));
        $this->assertLessThan(3.0, microtime(true) - $t);
        // the next triggers do not try again while the node is paused
        $this->assertNotNull(Backoff::active('db'));
        $t = microtime(true);
        $this->assertSame('backoff', Flusher::run(new Budget(500))['stopped']);
        $this->assertNull(Rollup::maybeRun(new Budget(2000), ['force' => true]));
        $this->assertLessThan(0.2, microtime(true) - $t);
        // the segments stay for later
        $this->assertCount(3, glob($this->dir . '/' . NodeIdentity::key() . '/*.seg'));
    }

    public function testPostgresServerThatNeverAnswersIsGivenUpWithinTheConnectTimeout()
    {
        if (!extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql is not loaded');
        }
        $this->useDefault(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $this->silentPort(),
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8']);
        $t = microtime(true);
        try {
            Sql::connection();
            $this->fail('connected to a server that never answers');
        } catch (\Throwable $e) {
        }
        $this->assertLessThan(Sql::CONNECT_TIMEOUT + 2.0, microtime(true) - $t);
    }

    public function testALostConnectionIsNotReestablishedWithinARun()
    {
        $this->sqliteFile = $this->dir . '/sys.sqlite';
        touch($this->sqliteFile);
        $this->useDefault(['driver' => 'sqlite', 'database' => $this->sqliteFile]);
        $c = Sql::connection();
        $this->assertSame(1, (int)$c->selectOne('select 1 as x')->x);
        $c->disconnect();
        try {
            $c->selectOne('select 1 as x');
            $this->fail('the statistics connection was opened again');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not re-established', $e->getMessage());
        }
        // the next run starts from scratch
        Sql::purge();
        $this->assertSame(1, (int)Sql::connection()->selectOne('select 1 as x')->x);
    }

    public function testSqliteStatisticsConnectionHasItsOwnShortBusyTimeout()
    {
        $this->sqliteFile = $this->dir . '/sys.sqlite';
        touch($this->sqliteFile);
        $this->useDefault(['driver' => 'sqlite', 'database' => $this->sqliteFile]);
        $c = Sql::connection();
        $this->assertSame(Sql::LOCK_WAIT_MS, (int)array_values((array)$c->selectOne('PRAGMA busy_timeout'))[0]);
        $this->assertSame(-16384, (int)array_values((array)$c->selectOne('PRAGMA cache_size'))[0]);
        // the default connection keeps its own settings
        $this->assertNotSame(-16384, (int)array_values((array)DB::connection()->selectOne('PRAGMA cache_size'))[0]);
    }

    public function testReadWriteSplitUsesTheWriteServerOnly()
    {
        $cfg = Sql::prepare(['driver' => 'mysql', 'host' => 'x', 'read' => ['host' => ['replica1', 'replica2']],
            'write' => ['host' => ['primary']], 'sticky' => true, 'database' => 'df']);
        $this->assertArrayNotHasKey('read', $cfg);
        $this->assertArrayNotHasKey('write', $cfg);
        $this->assertArrayNotHasKey('sticky', $cfg);
        $this->assertSame(['primary'], $cfg['host']);
        $this->assertSame(Sql::CONNECT_TIMEOUT, $cfg['options'][\PDO::ATTR_TIMEOUT]);
        $plain = Sql::prepare(['driver' => 'pgsql', 'host' => 'db']);
        $this->assertSame('db', $plain['host']);
    }

    /** Marks the statement limit of $c as one that cannot be lowered (as the MySQL/MariaDB client read timeout). */
    private function markFixed(\Illuminate\Database\Connection $c, float $limit): void
    {
        $p = new \ReflectionProperty(Sql::class, 'limits');
        $map = $p->getValue();
        $map[$c] = ['limit' => $limit, 'fixed' => true];
    }

    private function sqliteDefault(): void
    {
        $this->sqliteFile = $this->dir . '/sys.sqlite';
        touch($this->sqliteFile);
        $this->useDefault(['driver' => 'sqlite', 'database' => $this->sqliteFile]);
    }

    private function busyTimeout(\Illuminate\Database\Connection $c): int
    {
        return (int)array_values((array)$c->selectOne('PRAGMA busy_timeout'))[0];
    }

    public function testLimitsInsideARunComeFromTheTimeLeft()
    {
        // outside a run: the fixed limits
        $this->assertSame(['connect' => Sql::CONNECT_TIMEOUT, 'statement' => (float)Sql::TIMEOUT_CONSOLE],
            Sql::runLimits('mysql'));
        $this->assertSame((float)(Sql::LOCK_WAIT_MS / 1000), Sql::runLimits('sqlite')['statement']);
        // a 3 s run: 3.5 s until every wait has ended; the first statement limit is half of it, connecting a quarter
        $now = microtime(true);
        Sql::withDeadline(3.0, function () use ($now) {
            $this->assertSame(['connect' => 1, 'statement' => 1.0], Sql::runLimits('mysql', $now));
            $this->assertSame(['connect' => 1, 'statement' => 1.0], Sql::runLimits('sqlsrv', $now));
            $pg = Sql::runLimits('pgsql', $now);
            $this->assertSame(1, $pg['connect']);
            $this->assertEqualsWithDelta(1.75, $pg['statement'], 0.01);
            $this->assertEqualsWithDelta(1.75, Sql::runLimits('sqlite', $now)['statement'], 0.01);
            // never longer than the time left, whatever the time
            for ($t = $now; $t < Sql::$deadline; $t += 0.05) {
                foreach (['mysql', 'mariadb', 'pgsql', 'sqlsrv', 'sqlite'] as $d) {
                    $l = Sql::runLimits($d, $t);
                    if ($l === null) {
                        continue;
                    }
                    $this->assertLessThanOrEqual(Sql::end() + 1e-6, $t + $l['statement'], "$d at $t");
                    if ($d === 'mysql' || $d === 'mariadb') {
                        // two connect attempts, each waiting for the handshake at most the read timeout
                        $this->assertLessThanOrEqual(Sql::end() + 1e-6, $t + 2 * max($l['connect'], $l['statement']),
                            "$d at $t");
                    } elseif ($d === 'pgsql') {
                        $this->assertLessThanOrEqual(Sql::end() + 1e-6, $t + max(2, $l['connect']), "$d at $t");
                    } elseif ($d === 'sqlsrv') {
                        $this->assertLessThanOrEqual(Sql::end() + 1e-6, $t + $l['connect'], "$d at $t");
                    }
                }
            }
        });
        // too little time left: no connection starts
        Sql::withDeadline(0.3, function () use ($now) {
            $this->assertNull(Sql::runLimits('mysql', $now));
            $this->assertNull(Sql::runLimits('sqlsrv', $now));
            $this->assertNull(Sql::runLimits('pgsql', $now));
            $this->assertSame(Sql::MIN_STATEMENT, Sql::runLimits('sqlite', $now)['statement']);
        });
        Sql::withDeadline(1.2, function () use ($now) {
            $this->assertNull(Sql::runLimits('mysql', $now));
            $this->assertSame(['connect' => 1, 'statement' => 1.0], Sql::runLimits('sqlsrv', $now));
        });
        Sql::withDeadline(-0.1, fn() => $this->assertNull(Sql::runLimits('pgsql')));
        // a long run keeps the usual caps
        Sql::withDeadline(60.0, function () use ($now) {
            $this->assertSame(['connect' => Sql::CONNECT_TIMEOUT, 'statement' => (float)Sql::TIMEOUT_CONSOLE],
                Sql::runLimits('mysql', $now));
        });
    }

    public function testConnectTimeoutInsideARunCapsAConfiguredOne()
    {
        $cfg = ['driver' => 'mysql', 'options' => [\PDO::ATTR_TIMEOUT => 10]];
        $this->assertSame(10, Sql::withConnectTimeout($cfg)['options'][\PDO::ATTR_TIMEOUT]);
        $this->assertSame(1, Sql::withConnectTimeout($cfg, 1)['options'][\PDO::ATTR_TIMEOUT]);
        $this->assertSame(1, Sql::withConnectTimeout(['driver' => 'sqlsrv', 'login_timeout' => 15], 1)['login_timeout']);
        $this->assertSame(Sql::CONNECT_TIMEOUT, Sql::withConnectTimeout(['driver' => 'pgsql'])['options'][\PDO::ATTR_TIMEOUT]);
    }

    public function testNoConnectionStartsWhenTooLittleTimeIsLeft()
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql is not loaded');
        }
        $port = $this->silentPort();
        $this->useDefault(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port,
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8mb4']);
        $t = microtime(true);
        try {
            Sql::withDeadline(0.2, fn() => Sql::connection());
            $this->fail('connected with too little time left');
        } catch (\DreamFactory\Core\Statistics\DeadlineReached $e) {
            $this->assertTrue(Sql::isTransient($e));
        }
        $this->assertLessThan(0.1, microtime(true) - $t);
        // nothing knocked on the server's door
        $this->assertFalse(@stream_socket_accept($this->silent, 0));
    }

    public function testMysqlServerThatNeverAnswersInsideARunIsGivenUpBeforeTheRunsEnd()
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql is not loaded');
        }
        $this->useDefault(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $this->silentPort(),
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8mb4']);
        $before = ini_get('mysqlnd.net_read_timeout');
        $t = microtime(true);
        try {
            // the default (web) statement limit is 5 s; inside a 3 s run the handshake may take 1 s
            Sql::withTimeout(Sql::TIMEOUT_WEB, fn() => Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Sql::connection()));
            $this->fail('connected to a server that never answers');
        } catch (\Throwable $e) {
        }
        // two attempts (the framework retries a lost handshake once) of 1 s each
        $this->assertLessThan(2.5, microtime(true) - $t);
        $this->assertSame($before, ini_get('mysqlnd.net_read_timeout'));
    }

    public function testPostgresServerThatNeverAnswersInsideARunIsGivenUpByTheRunsEnd()
    {
        if (!extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql is not loaded');
        }
        $this->useDefault(['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => $this->silentPort(),
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8']);
        $t = microtime(true);
        try {
            Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Sql::connection());
            $this->fail('connected to a server that never answers');
        } catch (\Throwable $e) {
        }
        // libpq takes 2 s as its shortest connect timeout
        $this->assertLessThan(Sql::WEB_RUN_SECONDS + Sql::DEADLINE_GRACE, microtime(true) - $t);
    }

    public function testRunOnAnUnreachableDatabaseWithNoTimeLeftStopsAsBusy()
    {
        if (!extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('pdo_mysql is not loaded');
        }
        $this->useDefault(['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $this->silentPort(),
            'database' => 'df', 'username' => 'df', 'password' => 'x', 'charset' => 'utf8mb4']);
        $this->seedSegments();
        $t = microtime(true);
        $rep = Sql::withDeadline(0.2, fn() => Flusher::run(new Budget(500, 2097152), ['lock_required' => false]));
        $this->assertSame('db_busy', $rep['stopped']);
        $this->assertLessThan(0.5, microtime(true) - $t);
        $this->assertCount(3, glob($this->dir . '/' . NodeIdentity::key() . '/*.seg'));
    }

    public function testSqliteBusyTimeoutInsideARunIsLoweredAsTheRunEnds()
    {
        $this->sqliteDefault();
        Sql::withDeadline(1.0, function () {
            $c = Sql::connection();
            // 1.5 s until the run's end: half of it
            $first = $this->busyTimeout($c);
            $this->assertGreaterThan(600, $first);
            $this->assertLessThanOrEqual(750, $first);
            usleep(850000);
            // the limit in force would end after the run: lowered to what is left (at least MIN_STATEMENT)
            $second = $this->busyTimeout($c);
            $this->assertLessThan($first, $second);
            $this->assertGreaterThanOrEqual((int)(Sql::MIN_STATEMENT * 1000), $second);
            $this->assertLessThanOrEqual(Sql::end(), microtime(true) + Sql::limitOf($c));
        });
        Sql::purge();
        // outside a run the usual lock wait
        $this->assertSame(Sql::LOCK_WAIT_MS, $this->busyTimeout(Sql::connection()));
    }

    public function testStatementWhoseFixedLimitWouldEndAfterTheRunDoesNotStart()
    {
        $this->sqliteDefault();
        Sql::withDeadline(0.6, function () {
            $c = Sql::connection();
            $this->markFixed($c, 1.0);
            // 1.1 s left: a 1 s limit ends in time
            $this->assertCount(1, $c->select('select 1'));
            usleep(200000);
            try {
                $c->select('select 1');
                $this->fail('a statement started whose limit ends after the run');
            } catch (\DreamFactory\Core\Statistics\DeadlineReached $e) {
                $this->assertTrue(Sql::isTransient($e));
            }
        });
    }

    public function testConnectionWithALongFixedLimitIsOpenedAgainForARun()
    {
        $this->sqliteDefault();
        $outside = Sql::connection();
        $this->markFixed($outside, (float)Sql::TIMEOUT_CONSOLE);
        $this->assertSame($outside, Sql::connection());
        Sql::withDeadline(Sql::WEB_RUN_SECONDS, function () use ($outside) {
            $inside = Sql::connection();
            $this->assertNotSame($outside, $inside);
            $this->assertLessThanOrEqual(Sql::end(), microtime(true) + Sql::limitOf($inside));
            $this->assertCount(1, $inside->select('select 1'));
        });
    }

    public function testStatementTimeoutDependsOnTheContext()
    {
        $this->assertSame(Sql::TIMEOUT_CONSOLE, Sql::timeout());
        $this->assertSame(7, Sql::withTimeout(7, fn() => Sql::timeout()));
        $this->assertSame(Sql::TIMEOUT_CONSOLE, Sql::timeout());
    }
}
