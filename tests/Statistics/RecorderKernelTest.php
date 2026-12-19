<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Utility\Session;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Requests through the HTTP kernel and the real middleware, on an in-memory SQLite system database.
 */
class RecorderKernelTest extends StatsTestCase
{
    private array $written = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->setConfig(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Artisan::call('migrate', ['--force' => true]);
        Session::setRequestor(ServiceRequestorTypes::API);
        $this->written = [];
        Recorder::armForTest();
        Recorder::$sink = function (string $lines, int $now) {
            $this->written[] = $lines;
        };
    }

    private function viaKernel(string $uri, array $server = []): array
    {
        Event::listen(RequestHandled::class, [Recorder::class, 'onRequestHandled']);
        $old = error_reporting(E_ALL & ~E_WARNING);  // session ini_set after the test banner was printed
        try {
            $res = $this->call('GET', $uri, [], [], [], $server + ['REMOTE_ADDR' => '203.0.113.9']);
        } finally {
            error_reporting($old);
        }
        Recorder::onShutdown();
        $this->assertNotEmpty($this->written, 'one line set written');

        return [$res->getStatusCode(), $this->decodeAll($this->written[0])];
    }

    public function testNoCredentialsIsRecordedAsAnAccessStop()
    {
        [$code, $l] = $this->viaKernel('/api/v2/statsdb/_table/t');
        $this->assertSame(400, $code);
        $this->assertSame(['e', 'api', 'ext', 0, 'statsdb', 400, 'access'],
            [$l[0]['kind'], $l[0]['channel'], $l[0]['origin'], $l[0]['svc_id'], $l[0]['svc_name'], $l[0]['status'], $l[0]['stop']]);
    }

    public function testIndexPhpUrlIsRecordedAsTheSameApiCall()
    {
        [$code, $l] = $this->viaKernel('/index.php/api/v2/statsdb/_table/t',
            ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => base_path('public/index.php'), 'PHP_SELF' => '/index.php']);
        $this->assertSame(400, $code);
        $this->assertSame(['api', 'statsdb', 'access'], [$l[0]['channel'], $l[0]['svc_name'], $l[0]['stop']]);
    }

    public function testUnknownRouteIsRecordedAsOther()
    {
        [$code, $l] = $this->viaKernel('/definitely/not/a/route/' . uniqid());
        $this->assertSame('other', $l[0]['channel']);
        $this->assertSame('', $l[0]['svc_name']);
        $this->assertSame($code, $l[0]['status']);
        $this->assertContains($l[0]['stop'], ['route', 'pre']);
    }

    public function testAServiceCallIsAnEntryThatReachedItsService()
    {
        // only the services the call needs; seeded SQL services would outlive this test's application
        foreach (['system' => 'system', 'user' => 'user'] as $name => $type) {
            if (!DB::table('service')->where('name', $name)->exists()) {
                DB::table('service')->insert(['name' => $name, 'label' => $name, 'type' => $type, 'is_active' => 1,
                    'mutable' => 0, 'deletable' => 0, 'created_date' => now(), 'last_modified_date' => now()]);
            }
        }
        [$code, $l] = $this->viaKernel('/api/v2/system/environment');
        $this->assertSame(200, $code, json_encode($l[0]));
        $this->assertSame(['e', 'api', 'system', 'system', 200, 'service', 'GET'],
            [$l[0]['kind'], $l[0]['channel'], $l[0]['svc_name'], $l[0]['svc_type'], $l[0]['status'], $l[0]['stop'], $l[0]['verb']]);
        $this->assertGreaterThan(0, $l[0]['svc_id']);
        $this->assertGreaterThan(0, $l[0]['bytes']);
    }

    public function testInvalidSessionTokenIsRecordedAsAnAuthStop()
    {
        $this->setConfig(['jwt.secret' => str_repeat('k', 32)]);
        [$code, $l] = $this->viaKernel('/api/v2/statsdb/_table/t', ['HTTP_X_DREAMFACTORY_SESSION_TOKEN' => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiIxIn0.c2lnbmF0dXJlMDAwMDAwMDAwMDAwMDAwMDAwMDAwMDA']);
        $this->assertSame(401, $code, json_encode($l[0]));
        $this->assertSame(['api', 'statsdb', 401, 'auth'], [$l[0]['channel'], $l[0]['svc_name'], $l[0]['status'], $l[0]['stop']]);
    }
}
