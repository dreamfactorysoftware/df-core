<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Testing\ReportStandIn;

/**
 * No test reaches the licence report destination: DreamFactory's test base class binds a stand-in before every test,
 * and fails a test that removes it.
 */
class ReportDestinationTest extends StatsClosedTestCase
{
    public function testReportsInTestsGoToTheStandIn()
    {
        // without the stand-in this test would send to the real destination: it fails instead
        $this->assertTrue(ReportStandIn::bound(), 'the licence report stand-in is not bound');
        $this->assertNull(Checkin::$sender);
        ReportStandIn::clear();
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        // the rollup sent through the HTTP client, whose handler is the stand-in
        $this->assertCount(1, ReportStandIn::$requests);
        $r = ReportStandIn::$requests[0];
        $this->assertSame('POST', $r['method']);
        $this->assertSame(Checkin::URL, $r['url']);
        $this->assertSame(['application/json'], $r['headers']['Content-Type']);
        $this->assertSame('df-stat-seal-2026-12', json_decode($r['body'], true)['kid']);
        // the stand-in answered 503: a failure, retried after the backoff
        $st = Checkin::state($this->c);
        $this->assertSame(1, $st['fails']);
        $this->assertSame('http_503', $st['last_error']);
        ReportStandIn::clear();
    }

    public function testInterimReportsInTestsGoToTheStandIn()
    {
        $this->assertTrue(ReportStandIn::bound());
        ReportStandIn::clear();
        // requests on a day that has not closed: the rollup sends an interim report
        $day = 20261210;
        $this->stageDay($day);
        \DreamFactory\Core\Statistics\Sql::setState($this->c, 'first_day', (string)$day);
        $t = \DreamFactory\Core\Statistics\Sql::dayStart($day) + 12 * 3600;
        \DreamFactory\Core\Statistics\Rollup::$dbNow = $t;
        $rep = \DreamFactory\Core\Statistics\Rollup::maybeRun(\DreamFactory\Core\Statistics\Budget::unlimited(),
            ['now' => $t, 'force' => true]);
        $this->assertSame('http_503', $rep['interim']['reason']);
        $this->assertCount(1, ReportStandIn::$requests);
        $this->assertCount(1, ReportStandIn::interimRequests());
        $this->assertSame([], ReportStandIn::licenceRequests());
        $r = ReportStandIn::interimRequests()[0];
        $this->assertSame('POST', $r['method']);
        $this->assertSame(Checkin::URL, $r['url']);
        $this->assertSame(['interim'], $r['headers'][Checkin::KIND_HEADER]);
        $this->assertSame('df-stat-seal-2026-12', json_decode($r['body'], true)['kid']);
        // the stand-in answered 503: the interim report waits an hour; the licence report state is untouched
        $st = \DreamFactory\Core\Statistics\Interim::state($this->c);
        $this->assertSame('http_503', $st['last_error']);
        $this->assertSame([], Checkin::state($this->c));
        ReportStandIn::clear();
    }

    public function testATestThatRemovesTheStandInFails()
    {
        Checkin::$handler = null;
        $this->assertFalse(ReportStandIn::bound());
        // TestCase::tearDown() runs this check: it binds the stand-in again and fails the test with this message
        $this->assertStringContainsString('tests must never send reports', (string)ReportStandIn::check());
        $this->assertTrue(ReportStandIn::bound());
        $this->assertNull(ReportStandIn::check());
        // a reset of the report state keeps the stand-in
        Checkin::reset();
        $this->assertTrue(ReportStandIn::bound());
    }
}
