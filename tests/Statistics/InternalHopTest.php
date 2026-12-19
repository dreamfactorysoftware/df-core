<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;

class InternalHopTest extends StatsTestCase
{
    private array $server = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->setConfig(['app.url' => 'https://df.example.com', 'df.stats.internal_base_url' => '',
            'mcp.daemon.internal_base_url' => null, 'mcp.system_daemon.base_url' => null]);
        unset($_SERVER['SERVER_PORT']);
    }

    public function tearDown(): void
    {
        $_SERVER = $this->server;
        parent::tearDown();
    }

    private function inbound(string $hop, string $trace): Request
    {
        $r = Request::create('/api/v2/db/_table/t');
        $r->headers->set(InternalHop::HEADER, $hop);
        $r->headers->set(TraceId::HEADER, $trace);

        return $r;
    }

    public function testMintedHeaderVerifiesWithItsTraceAndService()
    {
        $trace = 'trace-0123456789';
        $hop = InternalHop::mint($trace, 'mcp', 12, time() + InternalHop::TTL);
        $this->assertMatchesRegularExpression('/^v1\.\d+\.mcp\.12\.[A-Za-z0-9_-]{22}$/', $hop);
        $this->assertSame(['mcp', 12], InternalHop::verify($this->inbound($hop, $trace)));
    }

    public function testVerificationFailsForAnyChangedPart()
    {
        $trace = 'trace-0123456789';
        $exp = time() + InternalHop::TTL;
        $hop = InternalHop::mint($trace, 'mcp', 12, $exp);
        $this->assertNull(InternalHop::verify($this->inbound($hop, 'trace-other-00000')), 'other trace');
        $this->assertNull(InternalHop::verify($this->inbound(str_replace('.mcp.12.', '.mcp.13.', $hop), $trace)), 'other service');
        $this->assertNull(InternalHop::verify($this->inbound(str_replace('.mcp.', '.chat.', $hop), $trace)), 'other origin');
        $this->assertNull(InternalHop::verify($this->inbound(str_replace('v1.' . $exp, 'v1.' . ($exp + 1), $hop), $trace)), 'other expiry');
        $this->assertNull(InternalHop::verify($this->inbound('v1.garbage', $trace)));
        $r = Request::create('/x');
        $this->assertNull(InternalHop::verify($r), 'absent');
        $r->headers->set(InternalHop::HEADER, $hop);
        $this->assertNull(InternalHop::verify($r), 'no trace header');
    }

    public function testExpiryWindow()
    {
        $trace = 'trace-0123456789';
        $now = 2000000000;
        $ok = fn($exp) => InternalHop::verify($this->inbound(InternalHop::mint($trace, 'chat', 0, $exp), $trace), $now);
        $this->assertNotNull($ok($now + 180));
        $this->assertNotNull($ok($now - 30), 'within the grace period');
        $this->assertNull($ok($now - 31), 'expired');
        $this->assertNotNull($ok($now + 240));
        $this->assertNull($ok($now + 241), 'too far in the future');
    }

    public function testApplicationKeyChangeInvalidatesHeaders()
    {
        $trace = 'trace-0123456789';
        $hop = InternalHop::mint($trace, 'mcp', 1, time() + 100);
        $this->setConfig(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        InternalHop::reset();
        $this->assertNull(InternalHop::verify($this->inbound($hop, $trace)));
    }

    public function testTrustedBases()
    {
        $this->assertTrue(InternalHop::trustedBase('https://df.example.com/api/v2/db'), 'APP_URL');
        $this->assertTrue(InternalHop::trustedBase('https://DF.example.com:443/x'), 'default port, case');
        $this->assertFalse(InternalHop::trustedBase('http://df.example.com/api/v2'), 'other scheme');
        $this->assertFalse(InternalHop::trustedBase('https://df.example.com:8443/x'), 'other port');
        $this->assertFalse(InternalHop::trustedBase('http://127.0.0.1/api'), 'loopback needs the server port');

        $_SERVER['SERVER_PORT'] = '8080';
        $this->assertTrue(InternalHop::trustedBase('http://127.0.0.1:8080/api/v2'));
        $this->assertTrue(InternalHop::trustedBase('http://localhost:8080/api/v2'));
        $this->assertTrue(InternalHop::trustedBase('http://[::1]:8080/api/v2'));
        $this->assertFalse(InternalHop::trustedBase('http://10.0.0.5:8080/api/v2'), 'private address of another host');

        $this->setConfig(['df.stats.internal_base_url' => 'http://web']);
        $this->assertTrue(InternalHop::trustedBase('http://web/api/v2'));
        $this->setConfig(['mcp.daemon.internal_base_url' => 'http://127.0.0.1:9000']);
        $this->assertTrue(InternalHop::trustedBase('http://127.0.0.1:9000/api/v2/db'));
        $this->setConfig(['mcp.system_daemon.base_url' => 'http://dfweb:81']);
        $this->assertTrue(InternalHop::trustedBase('http://dfweb:81/api/v2/system'));

        $this->assertFalse(InternalHop::trustedBase('http://other.example/api'));
        $this->assertFalse(InternalHop::trustedBase('ftp://df.example.com/'));
        $this->assertFalse(InternalHop::trustedBase('not a url'));
    }

    public function testHeadersForATrustedTargetCarryTheHopAndMarkTheEntry()
    {
        $this->useTrace('entry-trace-000001');
        $h = InternalHop::headersFor('mcp', 'https://df.example.com/api/v2/db', 7);
        $this->assertSame('entry-trace-000001', $h[TraceId::HEADER]);
        $this->assertArrayHasKey(InternalHop::HEADER, $h);
        $this->assertSame(['mcp', 7], InternalHop::verify($this->inbound($h[InternalHop::HEADER], 'entry-trace-000001')));
        $snap = StatContext::snapshot();
        $this->assertSame(InternalHop::trace8('entry-trace-000001'), $snap['trace8']);
        $this->assertSame(0, $snap['flags']);
    }

    public function testHeadersForAnUntrustedTargetCarryOnlyTheTrace()
    {
        $this->useTrace('entry-trace-000002');
        $h = InternalHop::headersFor('mcp', 'http://other.example/api/v2/db', 7);
        $this->assertSame([TraceId::HEADER => 'entry-trace-000002'], $h);
        $snap = StatContext::snapshot();
        $this->assertSame('', $snap['trace8']);
        $this->assertSame(LineFormat::HOP_UNTRUSTED_BASE, $snap['flags']);
    }

    public function testNoHopWhileStatisticsAreTurnedOff()
    {
        $this->setConfig(['df.stats.enabled' => false]);
        $this->useTrace('entry-trace-000003');
        $h = InternalHop::headersFor('mcp', 'https://df.example.com/api/v2/db', 7);
        $this->assertSame([TraceId::HEADER => 'entry-trace-000003'], $h);
        $this->assertSame('', StatContext::snapshot()['trace8']);
    }

    public function testInvalidOriginNamesAreNotMinted()
    {
        $h = InternalHop::headersFor('Bad-Origin', 'https://df.example.com/api/v2/db');
        $this->assertArrayNotHasKey(InternalHop::HEADER, $h);
    }

    public function testCurrentReturnsTheVerifiedOriginOfTheInboundRequest()
    {
        $trace = 'trace-current-0001';
        $this->app->instance('request', $this->inbound(InternalHop::mint($trace, 'chat', 3, time() + 100), $trace));
        $this->assertSame('chat', InternalHop::current());
        InternalHop::reset();
        $this->app->instance('request', Request::create('/x'));
        $this->assertNull(InternalHop::current());
    }
}
