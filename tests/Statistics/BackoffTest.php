<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Guard;
use DreamFactory\Core\Statistics\NodeFiles;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\RunLock;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Statistics;
use Illuminate\Http\Request;

/**
 * Failures pause the node's statistics work (exponential, capped, shared by the node's processes), one run at a time
 * per node, and nothing escapes the boundaries.
 */
class BackoffTest extends StatsDbTestCase
{
    public function testPauseDoublesUpToOneHourAndEndsWithTheFirstRunThatWorks()
    {
        $now = 1000000;
        $lengths = [];
        for ($i = 0; $i < 9; $i++) {
            $s = Backoff::failed('db', 'db_unavailable', null, $now);
            $lengths[] = $s['until'] - $now;
            // a failure during the pause does not lengthen it
            $this->assertSame($s['until'], Backoff::failed('db', 'db_unavailable', null, $now + 1)['until']);
            $now = $s['until'];
        }
        $this->assertSame([60, 120, 240, 480, 960, 1920, 3600, 3600, 3600], $lengths);
        $this->assertNull(Backoff::active('db', $now));
        $this->assertNotNull(Backoff::active('db', $now - 1));
        Backoff::succeeded('db');
        $this->assertSame([], Backoff::status($now));
        $this->assertSame(60, Backoff::failed('db', 'db_unavailable', null, $now)['until'] - $now);
    }

    public function testThePauseIsSharedByTheProcessesOfTheNode()
    {
        Backoff::failed('db', 'db_busy');
        $this->assertFileExists($this->nodeDir() . '/' . Backoff::FILE);
        Backoff::reset();   // another process: nothing in memory
        $this->assertSame('db_busy', Backoff::active('db')['reason']);
        $this->assertTrue(Backoff::status()['db']['active']);
        Backoff::succeeded('db');
        $this->assertFileDoesNotExist($this->nodeDir() . '/' . Backoff::FILE);
    }

    public function testFlushFailurePausesTheNodeAndRecoversAutomatically()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $this->assertSame('tables_missing', Flusher::run()['stopped']);
        $queries = 0;
        $this->c->listen(function () use (&$queries) {
            $queries++;
        });
        $this->assertSame('backoff', Flusher::run()['stopped']);
        $this->assertNull(Rollup::maybeRun(null, ['force' => true]));
        $this->assertSame(0, $queries);

        // the fault is gone and the pause is over: the next trigger stores the segment and ends the pause
        $this->migrate($this->c);
        $rep = Flusher::run(null, ['now' => time() + Backoff::FIRST + 1]);
        $this->assertNull($rep['stopped']);
        $this->assertSame(1, $rep['segments']);
        $this->assertNull(Backoff::active('db'));
        $this->assertSame([], Backoff::status());
    }

    public function testRollupErrorPausesOnlyTheRollup()
    {
        $now = time();
        $this->bucket([], Sql::day($now), 1, 1);
        Rollup::$beforeRun = function () {
            throw new \LogicException('cannot fold');
        };
        try {
            $rep = Rollup::maybeRun(null, ['now' => $now, 'force' => true]);
            $this->assertSame('error', $rep['stopped']);
            $this->assertNotNull(Backoff::active('rollup', $now));
            $this->assertNull(Backoff::active('db', $now));
            $this->assertNull(Rollup::maybeRun(null, ['now' => $now, 'force' => true]));
            // flushing continues meanwhile
            $this->assertNotSame('backoff', Flusher::run(null, ['now' => $now])['stopped']);
        } finally {
            Rollup::$beforeRun = null;
        }
        $rep = Rollup::maybeRun(null, ['now' => $now, 'force' => true, 'ignore_backoff' => true]);
        $this->assertNull($rep['stopped']);
        $this->assertNull(Backoff::active('rollup', $now));
    }

    public function testOnlyOneRunPerNodeAtATime()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        // another process of this node holds the run lock (a second open file description conflicts like one)
        $fh = fopen(NodeFiles::path(RunLock::FILE), 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB));
        try {
            $this->assertSame('busy', Flusher::run(null, ['lock_required' => true])['stopped']);
            $this->assertSame('busy', Flusher::run(null, ['lock_required' => false])['stopped']);
            $this->assertNull(Rollup::maybeRun(null, ['force' => true]));
            $this->assertSame(0, $this->rows('stat_segment'));
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
        $this->assertSame(1, Flusher::run()['segments']);
        $this->assertFalse(RunLock::held());
    }

    public function testWebTriggersSkipWhenNoRunLockCanBeUsed()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $this->setConfig(['df.stats.path' => '/proc/df-stats-not-writable']);
        NodeFiles::reset();
        $tempRoot = SegmentWriter::tempRoot();
        if (is_dir($tempRoot)) {
            $this->markTestSkipped('the temp-dir root exists on this machine');
        }
        $this->assertSame('busy', Flusher::run(null, ['lock_required' => true])['stopped']);
    }

    public function testStagingCapKeepsSegmentsInFilesWhileTheRollupIsBehind()
    {
        Sql::$stagingCap = 2;
        for ($i = 0; $i < 3; $i++) {
            $this->bucket(['status' => 200 + $i], Sql::day(time()), 1, $i + 1);
        }
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $this->assertSame('staging_full', Flusher::run()['stopped']);
        $this->assertCount(1, glob($this->nodeDir() . '/*.seg'));
        $this->assertNull(Backoff::active('db'));
    }

    public function testInlineTriggerWaitsForTheResponseAndLeavesTheTimeLimitAlone()
    {
        Flusher::$early = true;
        $now = time();
        for ($i = 0; $i < Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        $limit = ini_get('max_execution_time');
        // the request ended without sending its response the usual way (exit): the client may still wait
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now, false);
        $this->assertSame(0, $this->rows('stat_segment'));
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now, true);
        $this->assertSame(Flusher::MIN_CLOSED, $this->rows('stat_segment'));
        $this->assertSame($limit, ini_get('max_execution_time'));
    }

    public function testInlineRunOnASlowDatabaseEndsAtItsDeadlineAndPausesTheNode()
    {
        Flusher::$early = true;
        $now = time();
        for ($i = 0; $i < 3 * Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        // every statement takes 150 ms, so the budgets (checked between steps) alone would let many add up
        $this->c->beforeExecuting(function () {
            usleep(150000);
        });
        $t = microtime(true);
        Flusher::onSegmentCreated($this->nodeDir(), gmdate('YmdHi') . '.seg', $now, true);
        $this->assertLessThan(Sql::WEB_RUN_SECONDS + 0.5, microtime(true) - $t);
        $this->assertSame('db_busy', Backoff::active('db')['reason']);
        $this->assertSame(0.0, Sql::$deadline);
        // what was not stored stays for a later run
        $this->assertNotEmpty(glob($this->nodeDir() . '/*.{seg,ing}', GLOB_BRACE));
    }

    public function testAdministratorReadOnASlowDatabaseStopsStoringAtItsDeadline()
    {
        $now = time();
        for ($i = 0; $i < 3 * Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        // every statement takes 150 ms: the budgets (checked between steps) alone would let many add up
        $this->c->beforeExecuting(function () {
            usleep(150000);
        });
        $t = microtime(true);
        Statistics::refresh(2000);
        $this->assertLessThan(3.5, microtime(true) - $t);
        $this->assertSame('db_busy', Backoff::active('db')['reason']);
        $this->assertSame(0.0, Sql::$deadline);
        $this->assertNotEmpty(glob($this->nodeDir() . '/*.{seg,ing}', GLOB_BRACE));
    }

    public function testDeadlineStopsStatementsOnlyInsideTheRun()
    {
        $c = Sql::connection();
        try {
            Sql::withDeadline(-1, fn() => $c->select('select 1'));
            $this->fail('a statement started after the deadline');
        } catch (\DreamFactory\Core\Statistics\DeadlineReached $e) {
            $this->assertTrue(Sql::isTransient($e));
        }
        $this->assertCount(1, $c->select('select 1'));
    }

    public function testRequestThatDidNotSendItsResponseDoesNoDatabaseWork()
    {
        Flusher::$early = true;
        $now = time();
        for ($i = 0; $i < Flusher::MIN_CLOSED; $i++) {
            $t = $now - 3600 - $i * SegmentWriter::period();
            $this->segment($t, $this->line(['ts' => $t]));
        }
        // shutdown without RequestHandled (the request ended with exit): the line is written, nothing is stored
        Recorder::armForTest();
        $this->app->instance('request', Request::create('/api/v2/db/_table/t', 'GET'));
        Recorder::onShutdown();
        $this->assertSame(SegmentWriter::CREATED, Recorder::$lastWrite[0]);
        $this->assertSame(0, $this->rows('stat_segment'));
    }

    public function testGuardCatchesEverythingAndLogsOncePerHour()
    {
        $lines = [];
        Guard::$logger = function (string $m) use (&$lines) {
            $lines[] = $m;
        };
        $this->assertSame('fallback', Guard::run('x', fn() => throw new \Error('missing method'), 'fallback'));
        $this->assertSame('fallback', Guard::run('x', fn() => throw new \TypeError('bad'), 'fallback'));
        $this->assertSame(2, Guard::$caught['x']);
        $this->assertCount(1, $lines);
        $this->assertStringContainsString('Requests are not affected', $lines[0]);
        // another process of the node within the hour: the marker file keeps it quiet
        Guard::reset();
        Guard::$logger = function (string $m) use (&$lines) {
            $lines[] = $m;
        };
        Guard::run('x', fn() => throw new \RuntimeException('again'));
        $this->assertCount(1, $lines);
        Guard::log('error-x', 'later', time() + Guard::LOG_PERIOD + 1);
        $this->assertCount(2, $lines);
    }

    public function testSummaryShowsThePause()
    {
        Backoff::failed('db', 'db_busy');
        $h = Statistics::summary()['health'];
        $this->assertTrue($h['paused']['db']['active']);
        $this->assertSame('db_busy', $h['paused']['db']['reason']);
    }
}
