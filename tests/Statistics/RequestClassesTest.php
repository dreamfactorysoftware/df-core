<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\DayCloser;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\Session;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Agent, host and client address classes of external requests (flag bits 8-14), and how the fold turns them into day
 * counts while stored rows keep only the health check, probe and monitor classes.
 */
class RequestClassesTest extends StatsDbTestCase
{
    public const DAY = 20261210;

    public function tearDown(): void
    {
        Session::setRequestor(ServiceRequestorTypes::API);
        parent::tearDown();
    }

    public function testAgentClasses()
    {
        $cases = [
            // load balancer and platform health checks
            'ELB-HealthChecker/2.0'                                                       => 2,
            'Amazon-Route53-Health-Check-Service (ref 5f0c; report http://amzn.to/1vsZADi)' => 2,
            'GoogleHC/1.0'                                                                => 2,
            'Edge Health Probe'                                                           => 2,
            'Load Balancer Agent'                                                         => 2,
            'Load+Balancer+Agent'                                                         => 2,
            'Cloudflare-Traffic-Manager/1.0 (+https://www.cloudflare.com/traffic-manager/; pool-id: 0f3c)' => 2,
            'AlwaysOn'                                                                    => 2,
            'Envoy/HC'                                                                    => 2,
            // orchestrator probes
            'kube-probe/1.30'                                                             => 3,
            'kube-lifecycle/1.29'                                                         => 3,
            'Consul Health Check'                                                         => 3,
            // monitors, including those that start with Mozilla/
            'GoogleStackdriverMonitoring-UptimeChecks(https://cloud.google.com/monitoring)' => 4,
            'Datadog/Synthetics'                                                          => 4,
            'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 DatadogSynthetics'       => 4,
            'Mozilla/5.0+(compatible; UptimeRobot/2.0; http://www.uptimerobot.com/)'      => 4,
            'Pingdom.com_bot_version_1.4_(http://www.pingdom.com/)'                       => 4,
            'Mozilla/5.0 (compatible; StatusCake)'                                        => 4,
            'Site24x7'                                                                    => 4,
            'Blackbox-Exporter/0.25.0'                                                    => 4,
            'NewRelicPinger/1.0 (12345)'                                                  => 4,
            'check_http/v2.3.3 (monitoring-plugins 2.3.3)'                                => 4,
            'Zabbix'                                                                      => 4,
            'Uptime-Kuma/1.23.0'                                                          => 4,
            'Checkly/1.0 (https://www.checklyhq.com)'                                     => 4,
            // none
            ''                                                                            => 1,
            '   '                                                                         => 1,
            // browsers
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36' => 5,
            // API development and load-test tools
            'PostmanRuntime/7.42.0'                                                       => 6,
            'insomnia/2023.5.8'                                                           => 6,
            'HTTPie/3.2.2'                                                                => 6,
            'bruno-runtime/1.30.0'                                                        => 6,
            'Thunder Client (https://www.thunderclient.com)'                              => 6,
            'Paw/3.4.0 (Macintosh; OS X/14.1.0) GCDHTTPRequest'                           => 6,
            'RapidAPI/4.2.0 (Macintosh; OS X/14.1.0) GCDHTTPRequest'                      => 6,
            'Hoppscotch'                                                                  => 6,
            'k6/0.54.0 (https://k6.io/)'                                                  => 6,
            'Apache-JMeter/5.6.3'                                                         => 6,
            'Gatling/3.12'                                                                => 6,
            'locust/2.31'                                                                 => 6,
            'ApacheBench/2.3'                                                             => 6,
            'hey/0.0.1'                                                                   => 6,
            // everything else
            'AcmeBankApp/1.0'                                                             => 7,
            'curl/8.5.0'                                                                  => 7,
            'python-requests/2.32.3'                                                      => 7,
            'okhttp/4.12.0'                                                               => 7,
            'they/1.0'                                                                    => 7,
            "\x00\xff\xfe binary \x80"                                                    => 7,
        ];
        foreach ($cases as $ua => $class) {
            $this->assertSame($class, Recorder::agentClass($ua), $ua);
        }
        // only the first 256 bytes are read
        $this->assertSame(7, Recorder::agentClass(str_repeat('x', 300) . 'kube-probe/1.30'));
        $this->assertSame(3, Recorder::agentClass(str_repeat('x', 200) . 'kube-probe/1.30'));
    }

    public function testHostClasses()
    {
        $cases = [
            '10.1.2.3'                                   => 1,
            '10.1.2.3:8080'                              => 1,
            '[2001:db8::1]:443'                          => 1,
            '[::1]'                                      => 1,
            '::1'                                        => 1,
            'localhost'                                  => 1,
            'localhost:8080'                             => 1,
            'dreamfactory'                               => 1,
            'web:80'                                     => 1,
            'df.acme.svc.cluster.local'                  => 1,
            'df.acme.svc'                                => 1,
            'api.corp.internal'                          => 1,
            'nas.home.arpa'                              => 1,
            'printer.lan'                                => 1,
            'api.acme.test'                              => 2,
            'df.localhost'                               => 2,
            'www.example'                                => 2,
            'dev.acme.com'                               => 2,
            'DEV.ACME.COM.'                              => 2,
            'dev2.acme.com'                              => 2,
            'api.qa01.acme.com'                          => 2,
            'pre-prod.acme.com'                          => 2,
            'acme-dev.azurewebsites.net'                 => 2,
            'dev-alb-1.us-east-1.elb.amazonaws.com'      => 2,
            'api.acme.com'                               => 3,
            'latest.acme.com'                            => 3,
            'developer.acme.com'                         => 3,
            'api.acme-training.co.uk'                    => 3,
            'api.demo-bank.com'                          => 3,
            'acme.co.uk'                                 => 3,
            'prod-dev.acme.com'                          => 3,
            'host-hidden-02.acme-bank.example'           => 2,
            ''                                           => 0,
            'bad host'                                   => 0,
            'x.acme.com:abc'                             => 0,
            "dev.acme\x01.com"                           => 0,
            '[not-an-ip]'                                => 0,
        ];
        foreach ($cases as $host => $class) {
            $this->assertSame($class, Recorder::hostClass($host), $host);
        }
        $this->assertSame('nonprod', Names::envClass('dev-alb-1.us-east-1.elb.amazonaws.com', true));
        $this->assertSame('named', Names::envClass('api.acme-training.co.uk', true));
        $this->assertSame('nonprod', Names::envClass('acme-bank-dev'));
        $this->assertSame('prod', Names::envClass('prod-db-01'));
        $this->assertSame('named', Names::envClass('medlab'));
        $this->assertSame('', Names::envClass(''));
    }

    public function testForwardedHostCountsOnlyBehindAnAddressOrInternalHost()
    {
        $classes = function (array $headers, string $remote = '10.0.0.5') {
            $r = Request::create('/api/v2/db', 'GET', [], [], [], ['REMOTE_ADDR' => $remote]);
            foreach ($headers as $k => $v) {
                $r->headers->set($k, $v);
            }

            return LineFormat::classes(Recorder::requestClasses($r->headers, $r->server));
        };
        // a client-set X-Forwarded-Host cannot move a public production name
        $this->assertSame(3, $classes(['Host' => 'api.acme.com', 'X-Forwarded-Host' => 'dev.acme.com'])[1]);
        // a proxy that rewrote Host to an internal name keeps the original
        $this->assertSame(2, $classes(['Host' => '10.0.0.7:8080', 'X-Forwarded-Host' => 'dev.acme.com, api.acme.com'])[1]);
        $this->assertSame(3, $classes(['Host' => 'dreamfactory', 'X-Forwarded-Host' => 'api.acme.com'])[1]);
        $this->assertSame(1, $classes(['Host' => 'dreamfactory', 'X-Forwarded-Host' => '%%%'])[1]);
        $this->assertSame(1, $classes(['Host' => 'dreamfactory'])[1]);
    }

    public function testClientAddressClasses()
    {
        $this->assertSame(3, Recorder::clientClass('203.0.113.9', ''));
        $this->assertSame(3, Recorder::clientClass('8.8.8.8', '10.0.0.1'));
        $this->assertSame(2, Recorder::clientClass('10.0.0.5', ''));
        $this->assertSame(3, Recorder::clientClass('10.0.0.5', '8.8.4.4, 10.0.0.1'));
        $this->assertSame(2, Recorder::clientClass('10.0.0.5', '192.168.1.1'));
        $this->assertSame(2, Recorder::clientClass('10.0.0.5', 'garbage, 8.8.8.8'));
        $this->assertSame(2, Recorder::clientClass('172.16.0.4', str_repeat('9', 100)));
        $this->assertSame(1, Recorder::clientClass('127.0.0.1', ''));
        $this->assertSame(1, Recorder::clientClass('::1', ''));
        $this->assertSame(3, Recorder::clientClass('127.0.0.1', '2001:4860:4860::8888'));
        $this->assertSame(2, Recorder::clientClass('fd00::5', ''));
        $this->assertSame(0, Recorder::clientClass('', '8.8.8.8'));
        $this->assertSame(0, Recorder::clientClass('unix:/run/php.sock', ''));
    }

    public function testClassifiersRaiseNoNoticeOrDeprecation()
    {
        set_error_handler(function (int $no, string $msg) {
            throw new \ErrorException($msg, 0, $no);
        });
        try {
            $r = Request::create('/api/v2/db', 'GET');
            $r->headers->remove('User-Agent');
            $r->headers->remove('Host');
            $r->server->remove('REMOTE_ADDR');
            $this->assertSame(1 << LineFormat::AGENT_SHIFT, Recorder::requestClasses($r->headers, $r->server));
            foreach (["\xff\xfe", str_repeat('a.', 400), '[', ':', '.', '-', '[::1', '1.2.3.4:', 'a:b:c', "\t\n"] as $v) {
                $r->headers->set('User-Agent', $v);
                $r->headers->set('Host', $v);
                $r->headers->set('X-Forwarded-Host', $v);
                $r->headers->set('X-Forwarded-For', $v);
                $r->server->set('REMOTE_ADDR', $v);
                $this->assertIsInt(Recorder::requestClasses($r->headers, $r->server));
                Names::envClass($v, true);
                Recorder::nameClass($v);
            }
        } finally {
            restore_error_handler();
        }
    }

    public function testOnlyExternalEntryLinesCarryClasses()
    {
        Recorder::armForTest();
        $mk = function (array $server = [], array $headers = []) {
            $r = Request::create('/api/v2/db/_table/t', 'GET', [], [], [], $server + ['REMOTE_ADDR' => '203.0.113.9']);
            try {
                $route = app('router')->getRoutes()->match($r);
                $r->setRouteResolver(fn() => $route);
            } catch (\Throwable $e) {
            }
            $r->headers->set('User-Agent', 'kube-probe/1.30');
            $r->headers->set('Host', 'dev.acme.com');
            foreach ($headers as $k => $v) {
                $r->headers->set($k, $v);
            }

            return Recorder::capture($r, new Response('[]', 200));
        };
        $line = fn(array $cap) => $this->decodeAll(Recorder::buildLines($cap, StatContext::snapshot(), 1766102400))[0];

        $l = $line($mk());
        $this->assertSame(['e', 'ext'], [$l['kind'], $l['origin']]);
        $this->assertSame([3, 2, 3], LineFormat::classes($l['flags']));
        $this->assertSame(0, $l['flags'] & ~LineFormat::CLASS_MASK);
        $this->assertLessThanOrEqual(32767, $l['flags'] | 0xFF);

        Session::setRequestor(ServiceRequestorTypes::SCRIPT);
        $l = $line($mk());
        $this->assertSame(['i', 'script', 0], [$l['kind'], $l['origin'], $l['flags']]);
        Session::setRequestor(ServiceRequestorTypes::API);

        $this->setConfig(['df.stats.internal_base_url' => 'http://127.0.0.1']);
        $trace = 'trace-classes-0001';
        $l = $line($mk([], [InternalHop::HEADER => InternalHop::mint($trace, 'mcp', 40, time() + 180),
            \DreamFactory\Core\Utility\TraceId::HEADER => $trace]));
        $this->assertSame(['i', 0], [$l['kind'], $l['flags']]);

        // console lines and inner lines carry none
        $ctx = ['entry' => [5, 'db', 'mysql', 'GET'], 'entry_status' => 200, 'inner' => ['internal|7|pgsql|GET|200|0' => 2]];
        foreach ($this->decodeAll(Recorder::consoleLines($ctx, 1766102400)) as $l) {
            $this->assertSame(0, $l['flags']);
        }
    }

    public function testAHostThatRequestGetHostRefusesStillRecordsItsLine()
    {
        Recorder::armForTest();
        $r = Request::create('/api/v2/db/_table/t', 'GET', [], [], [], ['REMOTE_ADDR' => '10.0.0.5',
            'HTTP_HOST' => 'bad host!!', 'HTTP_X_FORWARDED_FOR' => '}{']);
        try {
            $r->getHost();
            $this->fail('getHost() accepted the value');
        } catch (\Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException $e) {
        }
        $cap = Recorder::capture($r, new Response('', 200));
        $l = $this->decodeAll(Recorder::buildLines($cap, StatContext::snapshot(), 1766102400))[0];
        $this->assertSame([7, 0, 2], LineFormat::classes($l['flags']));
    }

    // ---- fold ----------------------------------------------------------------------------------------------

    /** A staged row with request classes. */
    private function classed(int $agent, int $host, int $client, int $n, array $dims = [], int $hour = 10,
                             int $node = 1, int $day = self::DAY): void
    {
        static $seg = 0;
        $flags = ($dims['flags'] ?? 0) | ($agent << LineFormat::AGENT_SHIFT) | ($host << LineFormat::HOST_SHIFT) |
            ($client << LineFormat::CLIENT_SHIFT);
        $this->bucket(['flags' => $flags] + $dims, $day, $hour, ++$seg, ['n' => $n, 'units' => $n]);
        if ($node !== 1) {
            $this->c->table('stat_bucket')->orderBy('id', 'desc')->limit(1)->update(['node_id' => $node]);
        }
    }

    public function testFoldKeepsOnlyProbeClassesInRowsAndCountsTheRest()
    {
        $this->classed(5, 3, 3, 10, ['app_id' => 4]);                         // browser, public name, public client
        $this->classed(5, 2, 3, 3, ['app_id' => 4], 11);                       // browser on a dev name
        $this->classed(7, 3, 2, 4, ['app_id' => 4], 11, 2);                    // other client, second node
        $this->classed(3, 1, 2, 6);                                            // orchestrator probe, no app key
        $this->classed(4, 3, 3, 2, ['app_id' => 4]);                           // monitor with an app key
        $this->classed(6, 3, 3, 5, ['app_id' => 4]);                           // load-test tool
        $this->classed(5, 3, 3, 7, ['app_id' => 1, 'admin' => 1]);             // admin interface
        $this->classed(2, 1, 2, 1, ['flags' => LineFormat::UNMARKED_LOOPBACK]); // health check + a named flag
        $this->classed(0, 0, 0, 2, ['kind' => 'i', 'origin' => 'script']);   // internal: no classes
        $this->classed(0, 0, 0, 3, ['origin' => 'scheduler']);                // console entry
        Rollup::maybeRun(Budget::unlimited(), ['force' => true, 'fold_only' => true]);

        $agents = [];
        foreach ($this->c->table('stat_hour')->get() as $r) {
            $f = (int)$r->flags;
            $this->assertSame(0, $f & (LineFormat::HOST_MASK | LineFormat::CLIENT_MASK), 'host and client classes');
            $agents[LineFormat::classes($f)[0]] = true;
        }
        ksort($agents);
        $this->assertSame([0, 2, 3, 4], array_keys($agents));
        // the named flag of the health check row is kept
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['flags' => LineFormat::UNMARKED_LOOPBACK |
            (2 << LineFormat::AGENT_SHIFT)]));

        $cls = json_decode((string)Sql::state($this->c, 'cls:' . self::DAY), true);
        $this->assertSame(['a2h1c2k0m0' => 1, 'a3h1c2k0m0' => 6, 'a4h3c3k1m0' => 2, 'a5h2c3k1m0' => 3,
            'a5h3c3k1m0' => 10, 'a5h3c3k1m1' => 7, 'a6h3c3k1m0' => 5, 'a7h3c2k1m0' => 4], $cls);
        $this->assertSame($this->sum('stat_hour', 'n', ['kind' => 'e', 'origin' => 'ext']), array_sum($cls));
        $org = json_decode((string)Sql::state($this->c, 'org:' . self::DAY), true);
        $this->assertCount(24, $org);
        $this->assertSame(10, $org[10]);
        $this->assertSame(7, $org[11]);
        $this->assertSame(17, array_sum($org));
        $nodes = json_decode((string)Sql::state($this->c, 'node_n:' . self::DAY), true);
        $this->assertSame(['1' => 37, '2' => 4], $nodes);

        // the quality counts of named flags are unchanged
        $q = DayCloser::quality($this->c, self::DAY, array_map(fn($r) => (array)$r,
            $this->c->table('stat_hour')->get()->all()), [], time());
        $this->assertSame(1, $q['unmarked_loopback']);
    }

    public function testLateRowsOfAClosedDayAreRewrittenButNotCounted()
    {
        $this->c->table('stat_chain')->insert(['day' => self::DAY, 'head' => str_repeat('0', 64)]);
        $this->classed(5, 3, 3, 4, ['app_id' => 4]);
        Rollup::maybeRun(Budget::unlimited(), ['force' => true, 'fold_only' => true]);
        $this->assertNull(Sql::state($this->c, 'cls:' . self::DAY));
        $this->assertNull(Sql::state($this->c, 'node_n:' . self::DAY));
        $adj = (array)$this->c->table('stat_adjust')->first();
        $this->assertSame(0, (int)$adj['flags']);
    }

    public function testNodeCountsAreCappedAndPruned()
    {
        Sql::setState($this->c, 'node_n:' . self::DAY, json_encode(array_fill_keys(range(1, Rollup::NODE_N_CAP), 1)));
        $this->classed(5, 3, 3, 4, [], 10, Rollup::NODE_N_CAP + 7);
        $this->classed(5, 3, 3, 2, [], 10, 3);
        Rollup::maybeRun(Budget::unlimited(), ['force' => true, 'fold_only' => true]);
        $nodes = json_decode((string)Sql::state($this->c, 'node_n:' . self::DAY), true);
        $this->assertSame(4, $nodes['other']);
        $this->assertSame(3, $nodes['3']);
        $this->assertArrayNotHasKey((string)(Rollup::NODE_N_CAP + 7), $nodes);

        $old = Sql::day(time() - 90 * 86400);
        foreach (['node_n:', 'cls:', 'org:'] as $p) {
            Sql::setState($this->c, $p . $old, '{}');
        }
        Rollup::prune($this->lease(), time());
        foreach (['node_n:', 'cls:', 'org:'] as $p) {
            $this->assertNull(Sql::state($this->c, $p . $old), $p);
        }
    }
}
