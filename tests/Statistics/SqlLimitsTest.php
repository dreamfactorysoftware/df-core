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

    public function testStatementTimeoutDependsOnTheContext()
    {
        $this->assertSame(Sql::TIMEOUT_CONSOLE, Sql::timeout());
        $this->assertSame(7, Sql::withTimeout(7, fn() => Sql::timeout()));
        $this->assertSame(Sql::TIMEOUT_CONSOLE, Sql::timeout());
    }
}
