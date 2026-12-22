<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RecorderTest extends StatsTestCase
{
    private array $written = [];

    public function setUp(): void
    {
        parent::setUp();
        Session::setRequestor(ServiceRequestorTypes::API);
        $this->written = [];
        Recorder::armForTest();
        Recorder::$sink = function (string $lines, int $now) {
            $this->written[] = $lines;
        };
    }

    public function tearDown(): void
    {
        Session::setRequestor(ServiceRequestorTypes::API);
        parent::tearDown();
    }

    private function routed(string $uri, string $method = 'GET'): Request
    {
        $req = Request::create($uri, $method, [], [], [],
            ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/opt/dreamfactory/public/index.php', 'PHP_SELF' => '/index.php']);
        try {
            $route = app('router')->getRoutes()->match($req);
            $req->setRouteResolver(fn() => $route);
        } catch (\Throwable $e) {
        }

        return $req;
    }

    private function line(array $cap, array $ctx = []): array
    {
        $ctx += StatContext::snapshot();

        return $this->decodeAll(Recorder::buildLines($cap, $ctx, 1766102400))[0];
    }

    private function cap(array $over = []): array
    {
        return $over + [
                'channel' => 'api', 'path_svc' => 'db', 'routed' => true, 'verb' => 'GET', 'status' => 200,
                'bytes' => 10, 'streamed' => false, 'dur_ms' => 5, 'requestor' => 1, 'app_id' => 3, 'role_id' => 2,
                'user_id' => 5, 'admin' => 0, 'agent_id' => 0, 'hop' => null, 'trace8_in' => '', 'flags' => 0,
            ];
    }

    // ---- origin and kind -----------------------------------------------------------------------------------

    public function testOriginAndKindMatrix()
    {
        $trace = 'trace-matrix-0001';
        $mk = function (?string $hop, ?string $traceHeader = null) use ($trace) {
            $r = $this->routed('/api/v2/db/_table/t');
            if ($hop !== null) {
                $r->headers->set(InternalHop::HEADER, $hop);
            }
            $r->headers->set(TraceId::HEADER, $traceHeader ?? $trace);

            return Recorder::capture($r, new Response('[]', 200));
        };
        $now = time();

        $valid = $mk(InternalHop::mint($trace, 'mcp', 40, $now + 180));
        $l = $this->line($valid);
        $this->assertSame(['i', 'mcp', 40, InternalHop::trace8($trace), 0], [$l['kind'], $l['origin'], $l['parent_svc'], $l['trace8'], $l['flags']]);

        foreach (['invalid' => InternalHop::mint($trace, 'mcp', 40, $now + 180) . 'x',
                     'wrong trace' => InternalHop::mint('another-trace-01', 'mcp', 40, $now + 180),
                     'expired' => InternalHop::mint($trace, 'mcp', 40, $now - 60),
                     'future exp' => InternalHop::mint($trace, 'mcp', 40, $now + 600)] as $what => $hop) {
            $l = $this->line($mk($hop));
            $this->assertSame(['e', 'ext', 0, ''], [$l['kind'], $l['origin'], $l['parent_svc'], $l['trace8']], $what);
            $this->assertSame(LineFormat::HOP_INVALID, $l['flags'] & LineFormat::HOP_INVALID, $what);
        }

        Session::setRequestor(ServiceRequestorTypes::SCRIPT);
        $l = $this->line($mk(null));
        $this->assertSame(['i', 'script', 0], [$l['kind'], $l['origin'], $l['flags']]);
        Session::setRequestor(ServiceRequestorTypes::API);

        $l = $this->line($mk(null));
        $this->assertSame(['e', 'ext', 0], [$l['kind'], $l['origin'], $l['flags'] & ~LineFormat::CLASS_MASK]);
        // Request::create(): User-Agent Symfony (other), Host localhost, REMOTE_ADDR 127.0.0.1
        $this->assertSame([7, 1, 1], LineFormat::classes($l['flags']));
    }

    public function testEntryThatMintedAHopCarriesItsTrace()
    {
        $this->setConfig(['df.stats.internal_base_url' => 'http://127.0.0.1']);
        $this->useTrace('entry-trace-77777');
        InternalHop::headersFor('chat', 'http://127.0.0.1/api/v2/db');
        $l = $this->line($this->cap());
        $this->assertSame(InternalHop::trace8('entry-trace-77777'), $l['trace8']);
        $this->assertSame('e', $l['kind']);
    }

    public function testSessionFactsComeFromTheSessionWithoutQueries()
    {
        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries) {
            $queries++;
        });
        \Session::put('app.id', 4);
        \Session::put('user.id', 9);
        \Session::put('user.is_sys_admin', true);
        \Session::forget('has_role');
        \Session::forget('role');
        $this->assertSame([ServiceRequestorTypes::API, 4, 0, 9, 1], Recorder::sessionFacts());
        \Session::put('role.id', 6);
        $this->assertSame([ServiceRequestorTypes::API, 4, 6, 9, 0], Recorder::sessionFacts(), 'admin with a role');
        \Session::forget('role');
        \Session::put('has_role', true);
        $this->assertSame(0, Recorder::sessionFacts()[4]);
        $this->assertSame(0, $queries);
        \Session::flush();
        $this->assertSame([ServiceRequestorTypes::API, 0, 0, 0, 0], Recorder::sessionFacts());
    }

    public function testUnmarkedLoopbackHeuristic()
    {
        $this->assertTrue(Recorder::looksLikeUnmarkedLoopback('node', '127.0.0.1'));
        $this->assertTrue(Recorder::looksLikeUnmarkedLoopback('node-fetch/1.0', '10.1.2.3'));
        $this->assertTrue(Recorder::looksLikeUnmarkedLoopback('Node', '::1'));
        $this->assertFalse(Recorder::looksLikeUnmarkedLoopback('node', '8.8.8.8'));
        $this->assertFalse(Recorder::looksLikeUnmarkedLoopback('curl/8', '127.0.0.1'));
        $this->assertFalse(Recorder::looksLikeUnmarkedLoopback('node', ''));
        $r = $this->routed('/api/v2/db/_table/t');
        $r->headers->set('User-Agent', 'node');
        $r->server->set('REMOTE_ADDR', '127.0.0.1');
        $this->assertSame(LineFormat::UNMARKED_LOOPBACK, Recorder::capture($r, new Response('', 200))['flags']);
    }

    // ---- stop ----------------------------------------------------------------------------------------------

    public function testStopOrder()
    {
        $c = fn(array $cap, array $ctx) => $this->line($this->cap($cap), $ctx)['stop'];
        // reached is evaluated first: an access fallback (_schema) that reached the service is a service call
        $this->assertSame('service', $c([], ['reached' => true, 'stop' => 'access', 'entry' => [7, 'db', 'mysql', 'GET']]));
        $this->assertSame('auth', $c(['status' => 401], ['stop' => 'auth']));
        $this->assertSame('access', $c(['status' => 400], ['stop' => 'access', 'expected' => null]));
        $this->assertSame('limit', $c(['status' => 429], ['stop' => 'limit']));
        $this->assertSame('limit', $c(['status' => 429], []), '429 without a marker');
        $this->assertSame('route', $c(['status' => 404], ['expected' => 'nope']), 'unknown service');
        $this->assertSame('route', $c(['status' => 404, 'routed' => false, 'channel' => 'other'], []), 'no route');
        $this->assertSame('pre', $c(['status' => 503, 'routed' => false, 'channel' => 'other'], []), 'maintenance');
        $this->assertSame('pre', $c(['status' => 413, 'routed' => false, 'channel' => 'other'], []), 'body too large');
        $this->assertSame('pre', $c(['status' => 400, 'routed' => false, 'channel' => 'other'], []), 'path encoding');
        $this->assertSame('pre', $c(['status' => 403], []), 'route middleware answered before the controller');
        $l = $this->line($this->cap(['channel' => 'storage', 'path_svc' => 'files', 'status' => 404]), []);
        $this->assertSame(['other', '', 'route'], [$l['channel'], $l['svc_name'], $l['stop']], 'public file route without a file service');
    }

    // ---- final status ----------------------------------------------------------------------------------------

    public function testSentStatusOfAStreamedResponseWins()
    {
        $req = $this->routed('/api/v2/files/a.txt');
        $cap = Recorder::capture($req, new StreamedResponse(fn() => null, 200));
        $this->assertTrue($cap['streamed']);
        $this->assertNull($cap['dur_ms']);
        $f = Recorder::finalise($cap, 304, ['Content-Type: text/plain', 'content-length: 17']);
        $this->assertSame(304, $f['status']);
        $this->assertSame(17, $f['bytes']);
        $this->assertSame(LineFormat::STREAM_STATUS, $f['flags'] & LineFormat::STREAM_STATUS);
        $this->assertIsInt($f['dur_ms']);

        $f = Recorder::finalise($cap, false, []);
        $this->assertSame(200, $f['status'], 'no SAPI status: the response object');
        $this->assertSame(0, $f['flags']);

        $f = Recorder::finalise(['status' => 0] + $cap, false, []);
        $this->assertSame(500, $f['status']);
        $this->assertSame(LineFormat::NO_REQUEST_HANDLED, $f['flags'] & LineFormat::NO_REQUEST_HANDLED);
    }

    public function testShutdownWritesEvenWithoutRequestHandled()
    {
        $this->app->instance('request', $this->routed('/api/v2/db/_table/t'));
        Recorder::onShutdown();
        $this->assertCount(1, $this->written);
        $l = $this->decodeAll($this->written[0])[0];
        $this->assertSame(['e', 'api', 'db', 500], [$l['kind'], $l['channel'], $l['svc_name'], $l['status']]);
        $this->assertSame(LineFormat::NO_REQUEST_HANDLED, $l['flags'] & LineFormat::NO_REQUEST_HANDLED);
        Recorder::onShutdown();
        $this->assertCount(1, $this->written, 'written once');
    }

    public function testRequestHandledThenShutdownWritesOneLineSet()
    {
        $req = $this->routed('/api/v2/db/_table/t');
        Recorder::onRequestHandled(new RequestHandled($req, new Response('{"resource":[]}', 200)));
        Recorder::onShutdown();
        $l = $this->decodeAll($this->written[0]);
        $this->assertCount(1, $l);
        $this->assertSame(['api', 'db', 200, 15, 'GET'], [$l[0]['channel'], $l[0]['svc_name'], $l[0]['status'], $l[0]['bytes'], $l[0]['verb']]);
    }

    public function testExcludedRequestsWriteNothing()
    {
        $req = $this->routed('/api/v2/db/_table/t', 'OPTIONS');
        Recorder::onRequestHandled(new RequestHandled($req, new Response('', 405)));
        Recorder::onShutdown();
        $this->assertSame([], $this->written);
    }

    public function testShutdownNeverThrowsAndLeavesTheRequestSettingsAsTheyWere()
    {
        $old = ini_get('display_errors');
        $abort = ignore_user_abort();
        ini_set('display_errors', '1');
        ignore_user_abort(false);
        try {
            $seen = null;
            Recorder::$sink = function () use (&$seen) {
                $seen = ini_get('display_errors');
                throw new \RuntimeException('disk gone');
            };
            $this->app->instance('request', $this->routed('/api/v2/db/_table/t'));
            Recorder::onShutdown();
            $this->assertSame('0', $seen);                          // off while statistics code runs
            $this->assertSame('1', ini_get('display_errors'));      // restored for later shutdown work
            $this->assertSame(0, ignore_user_abort());
            $this->assertSame(1, Recorder::$errors);
        } finally {
            ini_set('display_errors', $old);
            ignore_user_abort((bool)$abort);
        }
    }

    public function testRequestHandledListenerNeverThrows()
    {
        Recorder::armForTest();
        Recorder::onRequestHandled(null);
        Recorder::onRequestHandled(new \stdClass());
        $this->assertSame(0, Recorder::$errors);
    }

    public function testBootSkipWithoutRequestUriLeavesTheDecisionToTheRoute()
    {
        $this->assertTrue(Recorder::bootSkip(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/',
                                              'SCRIPT_NAME' => '/index.php']));
        $this->assertFalse(Recorder::bootSkip(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/v2/db',
                                               'SCRIPT_NAME' => '/index.php']));
        // no REQUEST_URI: armed, the route is classified at the end
        $this->assertFalse(Recorder::bootSkip(['REQUEST_METHOD' => 'GET', 'SCRIPT_NAME' => '/index.php']));
        $this->assertFalse(Recorder::bootSkip([]));
        $this->assertTrue(Recorder::bootSkip(['REQUEST_METHOD' => 'OPTIONS']));
    }

    public function testNotArmedMeansNothingIsRecorded()
    {
        Recorder::reset();
        $this->app->instance('request', $this->routed('/api/v2/db/_table/t'));
        Recorder::onRequestHandled(new RequestHandled($this->routed('/api/v2/db'), new Response('', 200)));
        Recorder::onShutdown();
        $this->assertSame([], $this->written);
    }

    public function testTheRequestPathLoadsNoOtherStatisticsClass()
    {
        // a separate PHP process with the Composer autoloader but no application: load Recorder.php and
        // StatContext.php by path (as the service provider does), record one request into a temporary root and
        // report every statistics class the autoloader was asked for
        $autoload = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) .
            '/autoload.php';
        $src = dirname((new \ReflectionClass(Recorder::class))->getFileName());
        $script = '<?php require ' . var_export($autoload, true) . ';
            $asked = [];
            spl_autoload_register(function ($c) use (&$asked) {
                if (str_starts_with($c, "DreamFactory\\\\Core\\\\Statistics\\\\")) { $asked[] = $c; }
            }, true, true);
            require ' . var_export($src . '/Recorder.php', true) . ';
            use DreamFactory\\Core\\Statistics\\Recorder;
            use DreamFactory\\Core\\Statistics\\StatContext;
            Recorder::$shm = ' . var_export($this->shm, true) . ';
            Recorder::$shmSpace = fn() => [100, 100];
            Recorder::asUser(posix_geteuid());   // as in a web worker (only a console run as root asks for the owner)
            $_SERVER["REQUEST_URI"] = "/api/v2/db/_table/t";
            Recorder::bootSkip($_SERVER);
            Recorder::armForTest();
            StatContext::expectEntry("db");
            StatContext::leave(StatContext::enter(null, "GET"), 200, false);
            $cap = ["channel" => "api", "path_svc" => "db", "routed" => true, "verb" => "GET", "status" => 200,
                "bytes" => 2, "streamed" => false, "dur_ms" => 3, "requestor" => 1, "app_id" => 0, "role_id" => 0,
                "user_id" => 0, "admin" => 0, "agent_id" => 0, "hop" => null, "trace8_in" => "", "flags" => 0];
            Recorder::classify("GET", "X\\\\RestController", null, true, "db", "api/v2/db/_table/t");
            $lines = Recorder::buildLines($cap, StatContext::snapshot(), time());
            $r = Recorder::append($lines, time());
            // the storage hangs (another process is in the slot for some seconds), then memory is full too
            $slots = [];
            foreach ([0, 1] as $i) {
                $slots[$i] = fopen(Recorder::memory() . "/" . Recorder::SLOT . $i, "c");
                flock($slots[$i], LOCK_EX);
                touch(Recorder::memory() . "/" . Recorder::SLOT . $i, time() - 10);
            }
            $m = Recorder::append($lines, time());
            Recorder::shortLine($_SERVER, time());
            Recorder::$shmSpace = fn() => [100, 1];
            @unlink($m[1] . "/" . $m[2]);
            $g = Recorder::append($lines, time());
            echo json_encode(["status" => $r[0], "dir" => $r[1], "asked" => $asked, "memory" => $m[0],
                "hold" => file_get_contents(Recorder::memory() . "/" . Recorder::HOLD_FILE), "counted" => $g[0]]);';
        $file = $this->dir . '/probe.php';
        file_put_contents($file, $script);
        $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file) . ' 2>&1');
        $res = json_decode((string)$out, true);
        $this->assertIsArray($res, (string)$out);
        try {
            $this->assertSame(SegmentWriter::CREATED, $res['status'], (string)$out);
            $this->assertSame([], $res['asked'], 'only Recorder and StatContext are loaded');
            $this->assertSame([SegmentWriter::CREATED, 'hung', SegmentWriter::COUNTED],
                [$res['memory'], $res['hold'], $res['counted']]);
        } finally {
            $this->rmrf((string)($res['dir'] ?? ''));
        }
    }

    public function testShutdownAppendsToTheSegmentFile()
    {
        Recorder::$sink = null;
        $req = $this->routed('/api/v2/db/_table/t');
        Recorder::onRequestHandled(new RequestHandled($req, new Response('x', 200)));
        Recorder::onShutdown();
        [$status, $dir, $file] = Recorder::$lastWrite;
        $this->assertSame(SegmentWriter::CREATED, $status);
        $this->assertSame($this->dir . '/' . NodeIdentity::key(), $dir);
        $l = $this->decodeAll(file_get_contents($dir . '/' . $file));
        $this->assertNull($l[0], 'the id line');
        $this->assertSame('db', $l[1]['svc_name']);
    }

    public function testARequestWhoseFactsCannotBeReadIsRecordedInItsShortForm()
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/v2/Db/_table/t?x=1';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        try {
            $broken = new class extends Request {
                public function getMethod(): string
                {
                    throw new \RuntimeException('unexpected');
                }
            };
            Recorder::onRequestHandled(new RequestHandled($broken, new Response('x', 200)));
            Recorder::onShutdown();
            $this->assertSame(1, Recorder::$errors);
            $this->assertCount(1, $this->written);
            $l = $this->decodeAll($this->written[0])[0];
            $this->assertSame(['api', 'ext', 'db', 'POST', 1, LineFormat::FALLBACK_SAMPLED], [$l['channel'],
                $l['origin'], $l['svc_name'], $l['verb'], $l['n'], $l['flags']]);
            // paths that are never recorded stay so
            foreach (['/', '/status', '/_internal/stats/tick', '/mcp/x/authorize'] as $uri) {
                $this->assertSame('', Recorder::shortLine(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $uri], time()));
            }
            $this->assertSame('', Recorder::shortLine(['REQUEST_METHOD' => 'OPTIONS', 'REQUEST_URI' => '/api/v2/db'],
                time()));
            $l = $this->decodeAll(Recorder::shortLine(['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/df/api/v2/db/x',
                'SCRIPT_NAME' => '/df/index.php'], time()))[0];
            $this->assertSame(['api', 'db'], [$l['channel'], $l['svc_name']]);
            $l = $this->decodeAll(Recorder::shortLine(['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/mcp/tools'],
                time()))[0];
            $this->assertSame(['mcp', 'tools'], [$l['channel'], $l['svc_name']]);
        } finally {
            unset($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
        }
    }
}
