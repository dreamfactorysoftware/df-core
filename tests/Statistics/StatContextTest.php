<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';
require_once __DIR__ . '/Fakes.php';

use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Tests\Statistics\Fake\ApiBuilderServiceRequest;
use DreamFactory\Core\Tests\Statistics\Fake\FakeManager;
use DreamFactory\Core\Tests\Statistics\Fake\FakeService;
use DreamFactory\Core\Tests\Statistics\Fake\ScriptServiceRequest;
use DreamFactory\Core\Utility\ServiceRequest;
use DreamFactory\Core\Utility\ServiceResponse;

class StatContextTest extends StatsTestCase
{
    private FakeManager $sm;

    public function setUp(): void
    {
        parent::setUp();
        $this->sm = new FakeManager($this->app);
        $this->sm->add(new FakeService(7, 'db', 'mysql'));
        Recorder::armForTest();
    }

    private function getRequest(): ServiceRequest
    {
        $r = new ServiceRequest();
        $r->setMethod('GET');

        return $r;
    }

    private function cap(string $channel, array $over = []): array
    {
        return $over + [
                'channel' => $channel, 'path_svc' => '', 'routed' => true, 'verb' => 'GET', 'status' => 200,
                'bytes' => 10, 'streamed' => false, 'dur_ms' => 5, 'requestor' => 1, 'app_id' => 3, 'role_id' => 2,
                'user_id' => 5, 'admin' => 0, 'agent_id' => 0, 'hop' => null, 'trace8_in' => '', 'flags' => 0,
            ];
    }

    private function lines(string $channel, array $over = []): array
    {
        return $this->decodeAll(Recorder::buildLines($this->cap($channel, $over), StatContext::snapshot(), 1766102400));
    }

    public function testRestCallWithAScriptMakingTwoPlatformCallsIsOneEntryAndOneInnerAggregate()
    {
        $sm = $this->sm;
        $sm->add(new FakeService(12, 'phps', 'php', function () use ($sm) {
            foreach ([1, 2] as $i) {
                $r = new ScriptServiceRequest();
                $r->setMethod('GET');
                $sm->handleServiceRequest($r, 'db', '_table/t', false);
            }

            return new ServiceResponse(['done' => true]);
        }));
        StatContext::expectEntry('phps');
        $sm->handleServiceRequest($this->getRequest(), 'phps', null, false);

        $snap = StatContext::snapshot();
        $this->assertSame([12, 'phps', 'php', 'GET'], $snap['entry']);
        $this->assertTrue($snap['reached']);
        $this->assertSame(['script|7|mysql|GET|200|0' => 2], $snap['inner']);
        $this->assertSame(0, $snap['depth']);

        $l = $this->lines('api');
        $this->assertCount(2, $l);
        $this->assertSame(['e', 'ext', 12, 'phps', 'service', 1], [$l[0]['kind'], $l[0]['origin'], $l[0]['svc_id'], $l[0]['svc_name'], $l[0]['stop'], $l[0]['n']]);
        $this->assertSame(['i', 'script', 7, 'mysql', 2, 2], [$l[1]['kind'], $l[1]['origin'], $l[1]['svc_id'], $l[1]['svc_type'], $l[1]['n'], $l[1]['units']]);
    }

    public function testInternalCallsBuiltFromAVerbAndApiBuilderStepsAreInner()
    {
        $sm = $this->sm;
        $sm->add(new FakeService(20, 'built', 'api_builder', function () use ($sm) {
            $r = new ApiBuilderServiceRequest();
            $r->setMethod('POST');
            $sm->handleServiceRequest($r, 'db', '_table/t', false);
            $sm->handleRequest('db', 'GET', '_table/t', [], [], null, null, false);

            return new ServiceResponse([]);
        }));
        StatContext::expectEntry('built');
        $sm->handleServiceRequest($this->getRequest(), 'built', null, false);
        $this->assertSame(['builder|7|mysql|POST|200|0' => 1, '|7|mysql|GET|200|0' => 1], StatContext::snapshot()['inner']);
        $origins = array_column(array_slice($this->lines('api'), 1), 'origin');
        sort($origins);
        $this->assertSame(['builder', 'internal'], $origins);
    }

    public function testGraphQlFieldsAreInnerCallsAndUnitsOfOneEntry()
    {
        $this->sm->add(new FakeService(8, 'pg', 'pgsql'));
        foreach (['db', 'pg', 'db'] as $s) {
            $this->sm->handleServiceRequest($this->getRequest(), $s, '_table/t', false);
        }
        $snap = StatContext::snapshot();
        $this->assertNull($snap['entry']);
        $this->assertFalse($snap['reached']);
        $this->assertSame(3, $snap['depth1_calls']);
        $l = $this->lines('graphql');
        $this->assertSame(['e', 'graphql', 'service', 3, 1, 0], [$l[0]['kind'], $l[0]['channel'], $l[0]['stop'], $l[0]['units'], $l[0]['n'], $l[0]['svc_id']]);
        $this->assertSame(3, array_sum(array_column(array_slice($l, 1), 'n')));
        $this->assertSame(['graphql'], array_values(array_unique(array_column(array_slice($l, 1), 'origin'))));
    }

    public function testMcpBridgeEntryStaysTheMcpServiceWhenAToolFetchesFromAnotherService()
    {
        $sm = $this->sm;
        $sm->add(new FakeService(30, 'github', 'github'));
        $sm->add(new FakeService(40, 'mcp1', 'mcp', function () use ($sm) {
            $sm->handleRequest('github', 'GET', 'contents/tool.js', [], [], null, null, false);
            StatContext::mcp('mcp1', 40, 'mcp', 'tools/call', 'my_tool', 'ok', 1);

            return new ServiceResponse([]);
        }));
        StatContext::expectEntry('mcp1');
        $sm->handleServiceRequest($this->getRequest(), 'mcp1', 'rpc', false);
        $l = $this->lines('api');
        $this->assertSame(['mcp', 40, 'mcp1', 'tools/call', 'my_tool', 'ok', 'service'],
            [$l[0]['channel'], $l[0]['svc_id'], $l[0]['svc_name'], $l[0]['mcp_method'], $l[0]['tool'], $l[0]['outcome'], $l[0]['stop']]);
        $this->assertSame(['i', 'mcp', 30], [$l[1]['kind'], $l[1]['origin'], $l[1]['svc_id']]);
    }

    public function testStreamingMcpEntryTakesItsServiceFromTheMcpMarker()
    {
        StatContext::reached();
        StatContext::mcp('tools', 41, 'mcp', 'tools/call', 'get_tables', 'error', 3);
        $this->sm->handleRequest('db', 'GET', '_schema', [], [], null, null, false);
        $l = $this->lines('mcp', ['routed' => false, 'path_svc' => 'tools']);
        $this->assertSame([41, 'tools', 'mcp', 3, 'error', 'service'],
            [$l[0]['svc_id'], $l[0]['svc_name'], $l[0]['svc_type'], $l[0]['units'], $l[0]['outcome'], $l[0]['stop']]);
        $this->assertSame('mcp', $l[1]['origin']);
    }

    public function testOnlyTheExpectedServiceAtDepthOneIsTheEntry()
    {
        $this->sm->add(new FakeService(9, 'other', 'mysql'));
        StatContext::expectEntry('db');
        $this->sm->handleServiceRequest($this->getRequest(), 'other', null, false);
        $this->assertNull(StatContext::snapshot()['entry']);
        $this->sm->handleServiceRequest($this->getRequest(), 'db', null, false);
        $this->assertSame(7, StatContext::snapshot()['entry'][0]);
        $this->sm->handleServiceRequest($this->getRequest(), 'db', null, false);
        $this->assertSame(['|9|mysql|GET|200|0' => 1, '|7|mysql|GET|200|0' => 1], StatContext::snapshot()['inner']);
    }

    public function testUnknownServiceNeverBecomesAnEntry()
    {
        StatContext::expectEntry('nope');
        try {
            $this->sm->handleServiceRequest($this->getRequest(), 'nope', null, false);
            $this->fail('expected not found');
        } catch (NotFoundException $e) {
        }
        $snap = StatContext::snapshot();
        $this->assertNull($snap['entry']);
        $this->assertSame(0, $snap['depth']);
        $l = $this->lines('api', ['status' => 404, 'path_svc' => 'nope']);
        $this->assertSame([0, 'nope', 'route'], [$l[0]['svc_id'], $l[0]['svc_name'], $l[0]['stop']]);
    }

    public function testFailedInnerCallsAreRecordedWithTheirStatusAndDepthRecovers()
    {
        $sm = $this->sm;
        $sm->add(new FakeService(10, 'bad', 'mysql', function () {
            throw new NotFoundException('no record');
        }));
        $sm->add(new FakeService(11, 'boom', 'mysql', function () {
            throw new \RuntimeException('x');
        }));
        $sm->add(new FakeService(12, 'outer', 'php', function () use ($sm) {
            foreach (['bad', 'boom'] as $s) {
                try {
                    $sm->handleServiceRequest(new ScriptServiceRequest(), $s, null, false);
                } catch (\Throwable $e) {
                }
            }

            return new ServiceResponse([]);
        }));
        StatContext::expectEntry('outer');
        $sm->handleServiceRequest($this->getRequest(), 'outer', null, false);
        $snap = StatContext::snapshot();
        $this->assertSame(0, $snap['depth']);
        $this->assertSame(['script|10|mysql|GET|404|0' => 1, 'script|11|mysql|GET|500|0' => 1], $snap['inner']);
    }

    public function testLeaveReadsTheStatusItselfAndNeverThrows()
    {
        StatContext::expectEntry('db');
        $tok = StatContext::enter($this->sm->getService('db'), 'GET');
        $odd = new class {
            public function getStatusCode()
            {
                return ['not', 'a', 'status'];
            }
        };
        $broken = new class {
            public function getStatusCode()
            {
                throw new \LogicException('no status');
            }
        };
        foreach ([$odd, $broken, new \DreamFactory\Core\Exceptions\NotFoundException('x'), new \RuntimeException('x'),
                     'text', null] as $i => $result) {
            $t = StatContext::enter(new FakeService(200 + $i, 's' . $i, 'mysql'), 'GET');
            StatContext::leave($t, $result, $result instanceof \Throwable);
        }
        StatContext::leave($tok, new \DreamFactory\Core\Utility\ServiceResponse([], null, 201), false);
        $snap = StatContext::snapshot();
        $this->assertSame(0, $snap['depth']);
        $this->assertSame(201, $snap['entry_status']);
        // every call is counted: a status that cannot be read counts as none
        $this->assertSame(['|200|mysql|GET|0|0' => 1, '|201|mysql|GET|0|0' => 1, '|202|mysql|GET|404|0' => 1,
            '|203|mysql|GET|500|0' => 1, '|204|mysql|GET|0|0' => 1, '|205|mysql|GET|0|0' => 1], $snap['inner']);
    }

    public function testInnerMapIsCappedAt32Keys()
    {
        StatContext::expectEntry('db');
        $tok = StatContext::enter($this->sm->getService('db'), 'GET');
        for ($i = 1; $i <= 40; $i++) {
            $t = StatContext::enter(new FakeService(100 + $i, 's' . $i, 'mysql'), 'GET');
            StatContext::leave($t, 200, false);
        }
        StatContext::leave($tok, 200, false);
        $inner = StatContext::snapshot()['inner'];
        $this->assertCount(StatContext::INNER_CAP, $inner);
        $this->assertSame(9, $inner[StatContext::OVERFLOW_KEY]);
        $this->assertSame(40, array_sum($inner));
        $l = $this->lines('api');
        $over = array_values(array_filter($l, fn($r) => $r['svc_type'] === '*'));
        $this->assertSame(['internal', 0, '*', 9], [$over[0]['origin'], $over[0]['svc_id'], $over[0]['verb'], $over[0]['n']]);
    }

    public function testCacheHitMarksTheInnermostCall()
    {
        $sm = $this->sm;
        $sm->add(new FakeService(13, 'cached', 'mysql', function () {
            StatContext::cacheHit();

            return new ServiceResponse([]);
        }));
        $sm->add(new FakeService(14, 'wrap', 'php', function () use ($sm) {
            $sm->handleServiceRequest(new ScriptServiceRequest(), 'cached', null, false);

            return new ServiceResponse([]);
        }));
        StatContext::expectEntry('wrap');
        $sm->handleServiceRequest($this->getRequest(), 'wrap', null, false);
        $snap = StatContext::snapshot();
        $this->assertFalse($snap['entry_cache'], 'an inner hit does not mark the entry');
        $this->assertSame(['script|13|mysql|GET|200|1' => 1], $snap['inner']);

        StatContext::reset();
        StatContext::setMode(StatContext::MODE_WEB);
        StatContext::expectEntry('cached');
        $sm->handleServiceRequest($this->getRequest(), 'cached', null, false);
        $this->assertTrue(StatContext::snapshot()['entry_cache']);
        $this->assertSame(1, $this->lines('api')[0]['cache']);
    }

    public function testFactsMarkers()
    {
        StatContext::stop('nonsense');
        $this->assertNull(StatContext::snapshot()['stop']);
        StatContext::stop('auth');
        StatContext::stop('access');
        $this->assertSame('auth', StatContext::snapshot()['stop'], 'the first stop wins');

        StatContext::service(55, 'files', 'local_file');
        $this->assertSame([55, 'files', 'local_file', ''], StatContext::snapshot()['entry']);
        $this->assertTrue(StatContext::snapshot()['reached']);

        StatContext::script('NodeJS');
        StatContext::script('nodejs');
        StatContext::script('php');
        $this->assertSame(['nodejs' => 2, 'php' => 1], StatContext::snapshot()['scripts']);

        foreach (['tools/call' => 'tools/call', 'initialize' => 'initialize', 'tools/list' => 'tools/list',
                     'resources/read' => 'resources', 'prompts/get' => 'prompts', 'notifications/initialized' => 'notification',
                     'ping' => 'ping', 'logging/setLevel' => 'other', '' => '', null => ''] as $in => $out) {
            $this->assertSame($out, StatContext::mcpMethod($in === '' ? null : (string)$in), (string)$in);
        }
        StatContext::mcp('m', null, 'mcp', 'tools/call', 't', 'weird', 2);
        $this->assertSame('unknown', StatContext::snapshot()['mcp']['outcome']);

        StatContext::consoleOrigin('scheduler');
        $this->assertSame('console', StatContext::snapshot()['console_origin'], 'no effect in a web request');

        StatContext::reset();
        $snap = StatContext::snapshot();
        $this->assertNull($snap['entry']);
        $this->assertNull($snap['stop']);
        $this->assertSame([], $snap['scripts']);
    }

    public function testScriptExecutionsBecomeOneLinePerEngine()
    {
        StatContext::expectEntry('db');
        $this->sm->handleServiceRequest($this->getRequest(), 'db', null, false);
        StatContext::script('nodejs');
        StatContext::script('nodejs');
        $l = $this->lines('api');
        $x = $l[1];
        $this->assertSame(['x', 'script', 'nodejs', 2, 2, 'ext'], [$x['kind'], $x['channel'], $x['svc_type'], $x['n'], $x['units'], $x['origin']]);
    }

    public function testConsoleCallsAreEntriesWithTheConsoleOriginAndGoToTheSink()
    {
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_CONSOLE);
        $got = [];
        Recorder::$sink = function (string $lines) use (&$got) {
            $got[] = $lines;
        };
        StatContext::consoleOrigin('scheduler');
        $sm = $this->sm;
        $sm->add(new FakeService(15, 'job', 'php', function () use ($sm) {
            $sm->handleServiceRequest(new ScriptServiceRequest(), 'db', null, false);

            return new ServiceResponse([], null, 201);
        }));
        $sm->handleRequest('job', 'POST', null, [], [], null, null, false);
        $sm->handleRequest('db', 'GET', null, [], [], null, null, false);
        $this->assertCount(2, $got, 'one hand-over per top-level call');
        $first = $this->decodeAll($got[0]);
        $this->assertSame(['e', 'scheduler', 15, 'job', 'POST', 201, 'service'],
            [$first[0]['kind'], $first[0]['origin'], $first[0]['svc_id'], $first[0]['svc_name'], $first[0]['verb'], $first[0]['status'], $first[0]['stop']]);
        $this->assertSame(['i', 'script', 7], [$first[1]['kind'], $first[1]['origin'], $first[1]['svc_id']]);
        $second = $this->decodeAll($got[1]);
        $this->assertCount(1, $second);
        $this->assertSame(['scheduler', 7], [$second[0]['origin'], $second[0]['svc_id']]);
    }

    public function testConsoleSinkIsNotUsedWhenStatisticsAreDisabled()
    {
        StatContext::reset();
        StatContext::setMode(StatContext::MODE_CONSOLE);
        $this->setConfig(['df.stats.enabled' => false]);
        $got = 0;
        Recorder::$sink = function () use (&$got) {
            $got++;
        };
        $this->sm->handleRequest('db', 'GET', null, [], [], null, null, false);
        $this->assertSame(0, $got);
    }

    public function testSchemaFallbackCallIsRecordedAsAnInnerCall()
    {
        // without a role the permission check fails, and GET _schema falls back to the filtered schema call
        $this->setConfig(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        \Illuminate\Support\Facades\DB::purge('sqlite');
        \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        $this->sm->add(new FakeService(16, 'schemadb', 'mysql', fn() => new ServiceResponse(['resource' => []])));
        $this->sm->handleRequest('schemadb', 'GET', '_schema', [], [], null, null, true, false);
        $snap = StatContext::snapshot();
        $this->assertNull($snap['entry']);
        $this->assertSame(['|16|mysql|GET|200|0' => 1], $snap['inner']);
        $this->assertSame(0, $snap['depth']);
    }
}
