<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Recorder;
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

        $_SERVER['HTTPS'] = 'off';
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame('tcp://127.0.0.1:8080', $sent[1][0]);
        unset($_SERVER['HTTPS'], $_SERVER['SERVER_ADDR']);
        // no SERVER_ADDR (PHP built-in server): the loopback address
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame('tcp://127.0.0.1:8080', $sent[2][0]);
    }

    public function testHttpsRequestSendsItsTickOverTlsToTheServersOwnAddress()
    {
        $sent = [];
        Tick::$sender = function ($addr, $req, $name) use (&$sent) {
            $sent[] = [$addr, $req, $name];
        };
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_ADDR'] = '10.0.0.5';
        $_SERVER['SERVER_PORT'] = '443';
        $_SERVER['HTTP_HOST'] = 'DF.Example.com';
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame(['tls://10.0.0.5:443', 'df.example.com'], [$sent[0][0], $sent[0][2]]);
        $this->assertStringStartsWith("POST /_internal/stats/tick HTTP/1.1\r\nHost: DF.Example.com\r\n", $sent[0][1]);
        $this->assertStringContainsString(Tick::HEADER . ': ' . Tick::headerValue('202612191200') . "\r\n",
            $sent[0][1]);
        // a port in Host stays in Host and is not part of the server name
        $_SERVER['HTTP_HOST'] = 'df.example.com:8443';
        $_SERVER['SERVER_PORT'] = '8443';
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame(['tls://10.0.0.5:8443', 'df.example.com'], [$sent[1][0], $sent[1][2]]);
        $this->assertStringContainsString("\r\nHost: df.example.com:8443\r\n", $sent[1][1]);
        // the Host header never chooses the address; an address in Host gives no server name
        $_SERVER['HTTP_HOST'] = '203.0.113.9';
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame(['tls://10.0.0.5:8443', ''], [$sent[2][0], $sent[2][2]]);
        // a Host value that is not a host name is not repeated: the address is used
        $_SERVER['HTTP_HOST'] = "df.example.com/x\r\nX: y";
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame('', $sent[3][2]);
        $this->assertStringContainsString("\r\nHost: 10.0.0.5\r\n", $sent[3][1]);
        $this->assertStringNotContainsString('X: y', $sent[3][1]);
        // IIS: LOCAL_ADDR, HTTPS=on
        unset($_SERVER['SERVER_ADDR']);
        $_SERVER['LOCAL_ADDR'] = 'fd00::7';
        $_SERVER['HTTP_HOST'] = 'df.corp.example';
        $_SERVER['SERVER_PORT'] = '443';
        $this->assertTrue(Tick::spawn('202612191200'));
        $this->assertSame(['tls://[fd00::7]:443', 'df.corp.example'], [$sent[4][0], $sent[4][2]]);
        $this->assertCount(5, $sent);
    }

    public function testTlsTickNeedsAnAddressOfThisServer()
    {
        // no server address and no internal base URL over HTTPS: no tick (the loopback address is for plain HTTP)
        $this->assertSame(['', 0], Tick::target(['SERVER_PORT' => '443'], true));
        $this->setConfig(['df.stats.internal_base_url' => 'http://10.1.2.3:8081']);
        $this->assertSame(['', 0], Tick::target(['SERVER_PORT' => '443'], true));
        $this->setConfig(['df.stats.internal_base_url' => 'https://10.1.2.3']);
        $this->assertSame(['10.1.2.3', 443], Tick::target(['SERVER_PORT' => '8443'], true));
        $this->setConfig(['df.stats.internal_base_url' => 'https://df-internal:8443']);
        $this->assertSame(['', 0], Tick::target(['SERVER_PORT' => '443'], true));
        $this->assertSame(['10.0.0.5', 443], Tick::target(['SERVER_ADDR' => '10.0.0.5', 'SERVER_PORT' => '443'], true));
        $this->assertFalse(Tick::https(['HTTPS' => 'off']));
        $this->assertFalse(Tick::https([]));
        $this->assertTrue(Tick::https(['HTTPS' => 'on']));
        $this->assertTrue(Tick::https(['HTTPS' => '1']));
        // a forwarded scheme is not the connection's
        $this->assertFalse(Tick::https(['HTTP_X_FORWARDED_PROTO' => 'https']));
    }

    public function testHostNamesAndServerNames()
    {
        foreach (['df.example.com', 'df.example.com:443', 'localhost', '10.0.0.5:8080', '[fd00::1]:443', 'a-b.c.'] as $h) {
            $this->assertSame($h, Tick::hostName(['HTTP_HOST' => $h]), $h);
        }
        foreach (['', 'a b', 'df.example.com/x', "df\r\nX: y", '-df.example', 'df.example.com:99999x', 'user@df.example',
                     str_repeat('a', 64) . '.example'] as $h) {
            $this->assertSame('', Tick::hostName(['HTTP_HOST' => $h]), $h);
        }
        $this->assertSame('df.example', Tick::hostName(['SERVER_NAME' => 'df.example']));
        $this->assertSame('df.example.com', Tick::serverName('DF.example.com.:443'));
        $this->assertSame('', Tick::serverName('10.0.0.5:443'));
        $this->assertSame('', Tick::serverName('[fd00::1]:443'));
        $this->assertSame('', Tick::serverName(''));
    }

    public function testTlsTickReachesARealTlsServer()
    {
        if (!function_exists('openssl_pkey_new') || !function_exists('proc_open')) {
            $this->markTestSkipped('openssl and proc_open');
        }
        // a self-signed certificate for df.test, and a one-connection TLS server in another process that, as Apache
        // does, writes after the handshake (its session tickets) and gives the connection up when that write fails,
        // which it does when the client has already closed; otherwise it reads the request a little later
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'df.test'], $key), null, $key, 1);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($this->dir . '/server.pem', $pem . $keyPem);
        $out = $this->dir . '/received.txt';
        $script = '$ctx = stream_context_create(["ssl" => ["local_cert" => $argv[1], "verify_peer" => false]]);' .
            '$s = stream_socket_server("tls://127.0.0.1:0", $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);' .
            'echo parse_url("tcp://" . stream_socket_get_name($s, false), PHP_URL_PORT), "\n";' .
            '$c = @stream_socket_accept($s, 10); usleep(1000);' .
            'if (@fwrite($c, str_repeat("t", 200)) !== 200) { file_put_contents($argv[2], "gave up"); exit; }' .
            'usleep(100000); $d = "";' .
            'while ($c && !str_contains($d, "\r\n\r\n") && ($b = fread($c, 4096)) !== false && $b !== "") { $d .= $b; }' .
            'file_put_contents($argv[2], $d);';
        $p = proc_open([PHP_BINARY, '-r', $script, $this->dir . '/server.pem', $out],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $port = (int)trim((string)fgets($pipes[1]));
        $this->assertGreaterThan(0, $port);
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = (string)$port;
        $_SERVER['HTTP_HOST'] = 'df.test';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $name = gmdate('YmdHi');
        $t0 = microtime(true);
        $ok = Tick::spawn($name);
        $spent = microtime(true) - $t0;
        proc_close($p);
        $this->assertTrue($ok);
        $this->assertLessThan(Tick::CONNECT_TIMEOUT + Tick::TLS_TIMEOUT + 0.05, $spent);
        $got = (string)@file_get_contents($out);
        $this->assertStringStartsWith("POST /_internal/stats/tick HTTP/1.1\r\nHost: df.test\r\n", $got);
        $this->assertMatchesRegularExpression('/\r\n' . Tick::HEADER . ': (\S+)\r\n/', $got);
        preg_match('/\r\n' . Tick::HEADER . ': (\S+)\r\n/', $got, $m);
        $this->assertTrue(Tick::valid($m[1]));
    }

    public function testTlsTickToAServerThatDoesNotAnswerGivesUpWithinTheCap()
    {
        // a listening socket that never answers the handshake (the connection completes, nothing comes back)
        $srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
        $port = (int)parse_url('tcp://' . stream_socket_get_name($srv, false), PHP_URL_PORT);
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $_SERVER['SERVER_PORT'] = (string)$port;
        $_SERVER['HTTP_HOST'] = 'df.test';
        $t0 = microtime(true);
        $ok = Tick::spawn(gmdate('YmdHi'));
        $spent = microtime(true) - $t0;
        fclose($srv);
        $this->assertFalse($ok);
        $this->assertLessThan(Tick::CONNECT_TIMEOUT + Tick::TLS_TIMEOUT + 0.05, $spent);
        // nothing listening: refused at once
        $_SERVER['SERVER_PORT'] = (string)$port;
        $t0 = microtime(true);
        $this->assertFalse(Tick::spawn(gmdate('YmdHi')));
        $this->assertLessThan(Tick::CONNECT_TIMEOUT + Tick::TLS_TIMEOUT + 0.05, microtime(true) - $t0);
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
        $this->assertFileExists($this->mem() . '/' . Flusher::TICK_FILE);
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
        $dir = $this->mem();
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', time());
        $this->assertSame(1, $sent);
        // no tick has worked for a long time: the client's request still does no database work
        touch($dir . '/' . Flusher::TICK_FILE, time() - 86400);
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', time());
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
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', time());
        $this->assertSame(0, $sent);
        // over half of a limit the tick goes out: the flusher keeps the buffered files small without the database
        Recorder::keepUsed($this->mem(), Recorder::PART_MEMORY, intdiv(Recorder::MEMORY_LIMIT, 2) + 1);
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', time());
        $this->assertSame(1, $sent);
        Recorder::keepUsed($this->mem(), Recorder::PART_MEMORY, 0);
        Recorder::keepUsed($this->mem(), Recorder::PART_TEMP, intdiv(Recorder::STORAGE_LIMIT, 2) + 1);
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', time());
        $this->assertSame(2, $sent);
    }

    public function testEarlyFinishSapiStoresAndRollsUpOnTheRequest()
    {
        Flusher::$early = true;
        $now = time();
        for ($i = 0; $i < Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', $now);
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
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', $now);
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
        Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', $now);
        // stored here; the rollup (which sends the licence report) is the tick's
        $this->assertSame(Flusher::MIN_CLOSED, $this->rows('stat_segment'));
        $this->assertSame(1, $sent);
        $this->assertSame(0, $this->rows('stat_hour'));
        // no address of this server for a tick over HTTPS: the rollup runs here, without the licence report
        unset($_SERVER['SERVER_ADDR']);
        $_SERVER['HTTPS'] = 'on';
        try {
            $t = $now - 7200;
            $this->segment($t, $this->line(['ts' => $t]));
            Flusher::onSegmentCreated(gmdate('YmdHi') . '.seg', $now);
        } finally {
            unset($_SERVER['HTTPS']);
        }
        $this->assertSame(1, $sent);
        $this->assertSame(Flusher::MIN_CLOSED + 1, $this->sum('stat_hour', 'n'));
    }
}
