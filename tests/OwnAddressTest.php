<?php

use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Utility\OwnAddress;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/** Where the server reaches itself, and calls to it there. */
class OwnAddressTest extends \DreamFactory\Core\Testing\TestCase
{
    private array $server;
    private array $asked = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        unset($_SERVER['SERVER_PORT']);
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'app.url' => 'https://df.example.com/',
            'df.internal_url' => null, 'mcp.daemon.internal_base_url' => null, 'df.api_route_prefix' => 'api']);
        $this->forget();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        OwnAddress::$http = null;
        Carbon::setTestNow();
        InternalHop::reset();
        $this->forget();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function forget(): void
    {
        OwnAddress::reset();
        Cache::forget('df-own-address:' . gethostname());
    }

    /** Servers by address: 'own' reads the mark as this server does, 'echo' sends the trace id back, or a status. */
    private function servers(array $servers): void
    {
        OwnAddress::$http = function (string $url, array $headers, float $timeout) use ($servers): array {
            $address = strstr($url, '/api/v2', true);
            $this->asked[] = $address;
            $is = $servers[$address] ?? throw new \RuntimeException('no answer');
            $trace = $headers[TraceId::HEADER] ?? null;
            if ($is === 'own' && $trace !== null) {
                $request = Request::create($url);
                $request->headers->set(TraceId::HEADER, $trace);
                TestMark::isTest($request);
                $trace = $request->headers->get(TraceId::HEADER);
            }

            return ['status' => is_int($is) ? $is : 200, 'headers' => is_int($is) ? [] : [strtolower(TraceId::HEADER) => $trace], 'body' => '{}'];
        };
    }

    public function testTheOrderOfTheAddresses()
    {
        $this->assertSame(['http://127.0.0.1', 'https://df.example.com'], OwnAddress::candidates());
        $_SERVER['SERVER_PORT'] = '8080';
        config(['df.internal_url' => 'http://web/', 'mcp.daemon.internal_base_url' => 'http://df']);
        $this->assertSame(
            ['http://web', 'http://df', 'http://127.0.0.1:8080', 'http://127.0.0.1', 'https://df.example.com'],
            OwnAddress::candidates()
        );
        foreach (['ftp://x', 'web', 'http://u:p@web', 'http://', 'http://web?x=1', 5, null] as $no) {
            config(['df.internal_url' => $no, 'mcp.daemon.internal_base_url' => null, 'app.url' => $no]);
            $this->assertSame(['http://127.0.0.1:8080', 'http://127.0.0.1'], OwnAddress::candidates());
        }
    }

    public function testOnlyThisServerIsTaken()
    {
        $this->servers(['http://127.0.0.1' => 'echo', 'https://df.example.com' => 'own']);
        $this->assertSame('https://df.example.com', OwnAddress::find());
        foreach (['echo', 301, 403, 200] as $other) {
            $this->forget();
            $this->servers(['http://127.0.0.1' => $other]);
            $this->assertNull(OwnAddress::find(), (string)$other);
            $this->assertNull(OwnAddress::get('db/_table/t', 'the-key'));
        }
        $this->forget();
        config(['app.key' => '']);
        $this->servers(['http://127.0.0.1' => 'own']);
        $this->assertNull(OwnAddress::find(), 'no application key, nothing to know the server by');
    }

    public function testWhatWasFoundIsUsedForAWhile()
    {
        $this->servers(['http://127.0.0.1' => 'own']);
        $this->assertSame('http://127.0.0.1', OwnAddress::find());
        $this->assertSame('http://127.0.0.1', OwnAddress::find());
        $this->assertCount(1, $this->asked);
        OwnAddress::reset(); // another request
        $this->assertSame('http://127.0.0.1', OwnAddress::find());
        $this->assertCount(1, $this->asked);
        $this->assertSame('http://127.0.0.1', OwnAddress::find(true));
        $this->assertCount(2, $this->asked);
        Carbon::setTestNow(now()->addSeconds(OwnAddress::TTL + 1));
        $this->assertSame('http://127.0.0.1', OwnAddress::find());
        $this->assertCount(3, $this->asked);
    }

    public function testACallIsMarkedAndHasNoTraceId()
    {
        $this->servers(['http://127.0.0.1' => 'own']);
        OwnAddress::find();
        $sent = [];
        OwnAddress::$http = function (string $url, array $headers, float $timeout) use (&$sent): array {
            $sent = [$url, $headers, $timeout];

            return ['status' => 403, 'headers' => [], 'body' => '{"error":{}}'];
        };
        $answer = OwnAddress::get('/claims/_table/claim?limit=1', 'the-key', 3.0);
        $this->assertSame([403, '{"error":{}}'], [$answer['status'], $answer['body']]);
        [$url, $headers, $timeout] = $sent;
        $this->assertSame(['http://127.0.0.1/api/v2/claims/_table/claim?limit=1', 3.0], [$url, $timeout]);
        $this->assertSame('the-key', $headers['X-DreamFactory-API-Key']);
        $this->assertArrayNotHasKey(TraceId::HEADER, $headers);

        // as the server gets it: a test, a call of its own for the statistics, and no trace id
        $request = Request::create($url);
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $this->assertSame(['internal', 0], InternalHop::verify($request));
        $this->assertTrue(TestMark::isTest($request));
        $this->assertNotNull(TestMark::ofServer($request));
        $this->assertFalse($request->headers->has(TraceId::HEADER));
        $this->assertSame('1', $request->headers->get(TestMark::HEADER));

        OwnAddress::get('claims/_table/claim');
        $this->assertArrayNotHasKey('X-DreamFactory-API-Key', $sent[1]);
        OwnAddress::$http = static fn() => throw new \RuntimeException('no answer');
        $this->assertSame(0, OwnAddress::get('claims/_table/claim')['status']);
    }

    public function testRealCalls()
    {
        $file = tempnam(sys_get_temp_dir(), 'own') . '.php';
        file_put_contents($file, '<?php
            if (str_contains($_SERVER["REQUEST_URI"], "away")) { header("Location: /", true, 302); return; }
            if (str_contains($_SERVER["REQUEST_URI"], "slow")) { sleep(2); }
            header("X-Seen: " . ($_SERVER["HTTP_X_DREAMFACTORY_API_KEY"] ?? "-"));
            echo str_contains($_SERVER["REQUEST_URI"], "long") ? str_repeat("x", 3000000) : "{}";');
        $port = random_int(20000, 60000);
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $file], [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && !($up = @fsockopen('127.0.0.1', $port)); $i++) {
                usleep(50000);
            }
            $this->assertNotFalse($up);
            fclose($up);
            putenv('http_proxy=http://127.0.0.1:1');
            $send = new \ReflectionMethod(OwnAddress::class, 'send');
            $call = fn(string $path, float $timeout = 5.0) => $send->invoke(null, "http://127.0.0.1:$port/$path", ['X-DreamFactory-API-Key' => 'k'], $timeout);
            $this->assertSame([200, 'k', '{}'], [($a = $call('x'))['status'], $a['headers']['x-seen'], $a['body']]);
            $this->assertSame(302, $call('away')['status']);
            $this->assertSame([200, ''], [($a = $call('long'))['status'], $a['body']]);
            $this->assertSame(0, $call('slow', 0.3)['status']);
            $this->assertFalse(OwnAddress::isThisServer("http://127.0.0.1:$port"));
        } finally {
            putenv('http_proxy');
            proc_terminate($server);
            proc_close($server);
            unlink($file);
            @unlink(substr($file, 0, -4));
        }
    }
}
