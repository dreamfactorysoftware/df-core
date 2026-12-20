<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Tick;
use Illuminate\Http\Request;

class TickTest extends StatsDbTestCase
{
    private array $server = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
    }

    public function tearDown(): void
    {
        $_SERVER = $this->server;
        Tick::$sender = null;
        parent::tearDown();
    }

    public function testHeaderIsBoundToTheNameAndRecent()
    {
        $name = gmdate('YmdHi');
        $v = Tick::headerValue($name);
        $this->assertMatchesRegularExpression('/^\d{12}\.[0-9a-f]{16}$/', $v);
        $this->assertTrue(Tick::valid($v));
        $this->assertFalse(Tick::valid($v, time() + 1000));
        $this->assertFalse(Tick::valid(substr($v, 0, -1) . (substr($v, -1) === '0' ? '1' : '0')));
        $other = gmdate('YmdHi', time() - 60);
        $this->assertFalse(Tick::valid($other . substr($v, 12)));
        $this->assertFalse(Tick::valid('garbage'));
        // the key follows APP_KEY
        config(['app.key' => 'base64:' . base64_encode(str_repeat("\x02", 32))]);
        \DreamFactory\Core\Statistics\Keys::reset();
        $this->assertFalse(Tick::valid($v));
    }

    public function testSpawnWritesOneRequestToTheLocalServer()
    {
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '8080';
        $_SERVER['HTTP_HOST'] = 'df.example:8080';
        $_SERVER['SCRIPT_NAME'] = '/df/public/index.php';
        unset($_SERVER['HTTPS']);
        $sent = [];
        Tick::$sender = function ($addr, $req) use (&$sent) {
            $sent[] = [$addr, $req];
        };
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame('tcp://127.0.0.1:8080', $sent[0][0]);
        $this->assertStringStartsWith("POST /df/public/_internal/stats/tick HTTP/1.1\r\nHost: df.example:8080\r\n",
            $sent[0][1]);
        $this->assertStringContainsString(Tick::HEADER . ': ' . Tick::headerValue('202612191200') . "\r\n", $sent[0][1]);
        $this->assertStringEndsWith("Content-Length: 0\r\nConnection: close\r\n\r\n", $sent[0][1]);

        $_SERVER['HTTPS'] = 'on';
        $this->assertFalse(Tick::spawn('202612191200'));
        unset($_SERVER['HTTPS'], $_SERVER['SERVER_ADDR']);
        // no SERVER_ADDR (PHP built-in server): the loopback address
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame('tcp://127.0.0.1:8080', $sent[1][0]);
    }

    public function testTickTargetFallsBackToLocalAddrThenTheInternalBaseUrl()
    {
        $this->assertSame(['10.0.0.5', 80], Tick::target(['SERVER_ADDR' => '10.0.0.5', 'LOCAL_ADDR' => '10.0.0.6',
                                                          'SERVER_PORT' => '80']));
        // IIS FastCGI
        $this->assertSame(['10.0.0.6', 8080], Tick::target(['LOCAL_ADDR' => '10.0.0.6', 'SERVER_PORT' => '8080']));
        $this->assertSame(['127.0.0.1', 8080], Tick::target(['SERVER_PORT' => '8080']));
        $this->setConfig(['df.stats.internal_base_url' => 'http://10.1.2.3:8081']);
        $this->assertSame(['10.1.2.3', 8081], Tick::target(['SERVER_PORT' => '8080']));
        $this->setConfig(['df.stats.internal_base_url' => 'http://[fd00::5]:8081']);
        $this->assertSame(['fd00::5', 8081], Tick::target(['SERVER_PORT' => '8080']));
        $this->setConfig(['df.stats.internal_base_url' => 'https://10.1.2.3']);
        $this->assertSame(['127.0.0.1', 8080], Tick::target(['SERVER_PORT' => '8080']));
    }

    public function testTickNeverLooksUpAHostName()
    {
        // a host name could wait on DNS while the client waits: only IP addresses are used
        $this->setConfig(['df.stats.internal_base_url' => 'http://df-internal:8081']);
        $this->assertSame(['127.0.0.1', 8080], Tick::target(['SERVER_PORT' => '8080']));
        $sent = [];
        Tick::$sender = function (string $address) use (&$sent) {
            $sent[] = $address;
        };
        $_SERVER['SERVER_ADDR'] = 'web-1.internal';
        $_SERVER['SERVER_PORT'] = '80';
        try {
            $this->assertFalse(Tick::spawn('202612191200'));
            $this->assertSame([], $sent);
        } finally {
            unset($_SERVER['SERVER_ADDR'], $_SERVER['SERVER_PORT']);
        }
    }

    public function testHandlerRejectsBadHeadersAndRunsTheFlushOtherwise()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $bad = Request::create('/_internal/stats/tick', 'POST', [], [], [], ['HTTP_X_DF_STAT_TICK' => 'x']);
        $this->assertSame(404, Tick::handle($bad)->getStatusCode());
        $this->assertSame(0, $this->rows('stat_bucket'));

        $ok = Request::create('/_internal/stats/tick', 'POST', [], [], [],
            ['HTTP_X_DF_STAT_TICK' => Tick::headerValue(gmdate('YmdHi'))]);
        $this->assertSame(204, Tick::handle($ok)->getStatusCode());
        $this->assertFileExists($this->nodeDir() . '/' . Flusher::TICK_FILE);
        $this->assertSame(1, $this->rows('stat_segment'));
        $this->assertSame(1, $this->sum('stat_hour', 'n'));      // the rollup ran as well
    }

    public function testTheTickRouteIsRegistered()
    {
        $route = app('router')->getRoutes()->match(Request::create('/_internal/stats/tick', 'POST'));
        $this->assertSame([Tick::class, 'handle'], [$route->getControllerClass(), $route->getActionMethod()]);
    }

    public function testNonEarlyFinishSapiOnlySpawnsATickEvenWhenTicksFail()
    {
        Flusher::$early = false;
        $sent = 0;
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '80';
        Tick::$sender = function () use (&$sent) {
            $sent++;
        };
        $queries = 0;
        $this->c->listen(function () use (&$queries) {
            $queries++;
        });
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $dir = $this->nodeDir();
        Flusher::onSegmentCreated($dir, gmdate('YmdHi') . '.seg', time());
        $this->assertSame(1, $sent);
        // no tick has worked for a long time: the client's request still does no database work
        touch($dir . '/' . Flusher::TICK_FILE, time() - 86400);
        Flusher::onSegmentCreated($dir, gmdate('YmdHi') . '.seg', time());
        $this->assertSame(2, $sent);
        $this->assertSame(0, $queries);
        $this->assertSame(0, $this->rows('stat_segment'));
    }

    public function testNoTickWhileTheDatabaseIsPaused()
    {
        Flusher::$early = false;
        $sent = 0;
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '80';
        Tick::$sender = function () use (&$sent) {
            $sent++;
        };
        Backoff::failed('db', 'db_unavailable');
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', time());
        $this->assertSame(0, $sent);
    }

    public function testEarlyFinishSapiStoresAndRollsUpOnTheRequest()
    {
        Flusher::$early = true;
        $now = time();
        for ($i = 0; $i < Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now);
        $this->assertSame(Flusher::MIN_CLOSED, $this->sum('stat_hour', 'n'));
        // never: nothing on the request, a tick instead (so storing and the licence report still happen)
        $this->setConfig(['df.stats.inline_flush' => 'never']);
        $sent = 0;
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '80';
        Tick::$sender = function () use (&$sent) {
            $sent++;
        };
        $t = $now - 7200;
        $this->segment($t, $this->line(['ts' => $t]));
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now);
        $this->assertSame(Flusher::MIN_CLOSED, $this->rows('stat_segment'));
        $this->assertSame(1, $sent);
    }

    public function testAlwaysWithoutEarlyFinishStoresOnTheRequestAndLeavesTheRollupToATick()
    {
        Flusher::$early = false;
        $this->setConfig(['df.stats.inline_flush' => 'always']);
        $now = time();
        for ($i = 0; $i < Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        $sent = 0;
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = '80';
        Tick::$sender = function () use (&$sent) {
            $sent++;
        };
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now);
        // stored here; the rollup (which sends the licence report) is the tick's
        $this->assertSame(Flusher::MIN_CLOSED, $this->rows('stat_segment'));
        $this->assertSame(1, $sent);
        $this->assertSame(0, $this->rows('stat_hour'));
        // no tick address (an HTTPS-only binding): the rollup runs here, without the licence report
        unset($_SERVER['SERVER_ADDR']);
        $_SERVER['HTTPS'] = 'on';
        try {
            $t = $now - 7200;
            $this->segment($t, $this->line(['ts' => $t]));
            Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now);
        } finally {
            unset($_SERVER['HTTPS']);
        }
        $this->assertSame(1, $sent);
        $this->assertSame(Flusher::MIN_CLOSED + 1, $this->sum('stat_hour', 'n'));
    }
}
