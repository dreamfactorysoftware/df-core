<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';
require_once __DIR__ . '/ReportTest.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\DayCloser;
use DreamFactory\Core\Statistics\DeadlineReached;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Guard;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * Parts of request statistics pause themselves after repeated failures or slow work, never affecting requests, and
 * each pause reaches the quality block of its day.
 */
class PausesTest extends StatsClosedTestCase
{
    private array $logged = [];

    public function setUp(): void
    {
        parent::setUp();
        Guard::$logger = function (string $m) {
            $this->logged[] = $m;
        };
    }

    public function tearDown(): void
    {
        DayCloser::$beforeClose = null;
        Checkin::$sender = null;
        parent::tearDown();
    }

    /** One recorded web request through the shutdown path; returns the status of its write ([] when none). */
    private function request(): array
    {
        Recorder::$lastWrite = [];
        Recorder::armForTest();
        $this->app->instance('request', Request::create('/api/v2/db/_table/t', 'GET'));
        Recorder::onShutdown();

        return Recorder::$lastWrite;
    }

    private function noted(): array
    {
        $f = $this->nodeDir() . '/' . Pauses::FILE;

        return is_file($f) ? array_map(fn($l) => json_decode($l, true),
            array_values(array_filter(explode("\n", file_get_contents($f))))) : [];
    }

    public function testRepeatedErrorsPauseRecordingWithoutAffectingRequests()
    {
        Flusher::$early = false;
        $this->assertSame(SegmentWriter::CREATED, $this->request()[0]);
        $calls = 0;
        SegmentWriter::$hooks = ['after_open' => function () use (&$calls) {
            $calls++;
            throw new \RuntimeException('disk trouble');
        }];
        $now = time();
        for ($i = 0; $i < Recorder::FAULT_LIMIT; $i++) {
            $this->request();
        }
        $this->assertSame(Recorder::FAULT_LIMIT, $calls);
        $this->assertSame(Recorder::FAULT_LIMIT, Recorder::$errors);
        $until = Recorder::pausedUntil();
        $this->assertGreaterThanOrEqual($now + Recorder::PAUSE_FIRST, $until);
        $this->assertLessThanOrEqual(time() + Recorder::PAUSE_FIRST, $until);
        // paused: the buffer is not touched at all
        $this->request();
        $this->assertSame(Recorder::FAULT_LIMIT, $calls);
        $this->assertSame([], Recorder::$lastWrite);
        $n = $this->noted();
        $this->assertCount(1, $n);
        $this->assertSame(['record', 'error', $until], [$n[0]['c'], $n[0]['r'], $n[0]['u']]);
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('recording paused until', $this->logged[0]);
        $this->assertStringContainsString('Requests are not affected', $this->logged[0]);
        Artisan::call('df:stats', ['action' => 'status']);
        $this->assertMatchesRegularExpression('/paused \(record\)\s*\|\s*until /', Artisan::output());
        // after the pause recording resumes
        touch($this->nodeDir() . '/' . Recorder::PAUSE_FILE, time() - 1);
        SegmentWriter::$hooks = null;
        $this->assertNotSame([], $this->request());
        $this->assertSame(0, Recorder::pausedUntil());
    }

    public function testSlowWritesPauseAndRepeatedPausesGrowThenStartOver()
    {
        $this->request();
        $faults = $this->nodeDir() . '/' . Recorder::FAULT_FILE;
        // one very slow write pauses at once
        Recorder::$verySlow = 0.0;
        $now = time();
        $this->request();
        $this->assertGreaterThanOrEqual($now + Recorder::PAUSE_FIRST, Recorder::pausedUntil());
        $this->assertSame('very_slow', $this->noted()[0]['r']);
        // slow writes count twice: five within the window pause
        Recorder::$verySlow = 2.0;
        Recorder::$slow = 0.0;
        $end = time() - 10;
        touch($this->nodeDir() . '/' . Recorder::PAUSE_FILE, $end);
        file_put_contents($faults, json_encode(['s' => 0, 'w' => 0, 'l' => 1, 'e' => $end]));
        for ($i = 0; $i < 4; $i++) {
            $this->request();
        }
        $this->assertSame(0, Recorder::pausedUntil());
        $this->request();
        // the second pause within an hour of the first lasts twice as long
        $u = Recorder::pausedUntil();
        $this->assertGreaterThanOrEqual(time() - 1 + 2 * Recorder::PAUSE_FIRST, $u);
        $this->assertLessThanOrEqual(time() + 2 * Recorder::PAUSE_FIRST, $u);
        // more than an hour after the last pause ended, it starts over
        $end = time() - Recorder::PAUSE_MAX - 10;
        touch($this->nodeDir() . '/' . Recorder::PAUSE_FILE, $end);
        file_put_contents($faults, json_encode(['s' => time(), 'w' => 8, 'l' => 6, 'e' => $end]));
        $this->request();
        $this->assertLessThanOrEqual(time() + Recorder::PAUSE_FIRST, Recorder::pausedUntil());
        $this->assertGreaterThan(0, Recorder::pausedUntil());
        // never more than an hour, and a marker set further ahead is ignored
        touch($this->nodeDir() . '/' . Recorder::PAUSE_FILE, time() + Recorder::PAUSE_MAX + 600);
        $this->assertSame(0, Recorder::pausedUntil());
        Recorder::$slow = 0.25;
        $this->assertSame(SegmentWriter::APPENDED, $this->request()[0]);
    }

    public function testPausesReachTheQualityBlockOfTheirDayAndTheReport()
    {
        $day = 20261201;
        $start = Sql::dayStart($day);
        $this->stageDay($day);
        $this->stageDay(20261202);
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        Pauses::note('record', 'slow', $start + 3600, $start + 3600 + 120, $dir);
        Pauses::note('db', 'db_unavailable', $start + 7200, $start + 7200 + 60, $dir);
        Pauses::note('db', 'db_unavailable', $start + 9000, $start + 9000 + 240, $dir);
        // across midnight: 300 seconds on the first day, 60 on the next
        Pauses::note('send', 'dns', $start + 86400 - 300, $start + 86400 + 60, $dir);
        $rep = Flusher::run(Budget::unlimited(), ['force' => true, 'now' => $start + 4 * 86400]);
        $this->assertSame(4, $rep['pauses']);
        $this->assertFileDoesNotExist($dir . '/' . Pauses::FILE);
        $this->closeThrough($day, 20261202);
        $q = json_decode($this->c->table('stat_chain')->where('day', $day)->value('quality'), true);
        $this->assertSame([
            ['day' => $day, 'n' => 2, 'nodes' => 1, 'path' => 'db', 'reason' => 'db_unavailable', 's' => 300],
            ['day' => $day, 'n' => 1, 'nodes' => 1, 'path' => 'record', 'reason' => 'slow', 's' => 120],
            ['day' => $day, 'n' => 1, 'nodes' => 1, 'path' => 'send', 'reason' => 'dns', 's' => 300],
        ], $q['paused']);
        $this->assertSame(0, $q['enabled_all_day']);
        $q2 = json_decode($this->c->table('stat_chain')->where('day', 20261202)->value('quality'), true);
        $this->assertSame([['day' => 20261202, 'n' => 0, 'nodes' => 1, 'path' => 'send', 'reason' => 'dns',
            's' => 60]], $q2['paused']);
        $this->assertSame(1, $q2['enabled_all_day']);
        $this->assertSame(0, $this->c->table('stat_state')->where('name', 'like', Pauses::PREFIX . '%')->count());
        // the report carries them, matches the schema the receiving side checks, and verifies
        $p = Report::payload($this->c, $day, 20261202, $start + 5 * 86400);
        $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/payload-v1.schema.json'));
        $this->assertSame([], (new MiniSchema($schema))->validate(json_decode(Canonical::encode($p))));
        $this->assertSame($q['paused'], $p['days'][0]['quality']['paused']);
        $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
        // a day without pauses has no such key
        $this->stageDay(20261203);
        $this->closeThrough($day, 20261203);
        $q3 = json_decode($this->c->table('stat_chain')->where('day', 20261203)->value('quality'), true);
        $this->assertArrayNotHasKey('paused', $q3);
    }

    public function testPausesStoredAfterTheirDayClosedGoToTheNextClose()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        Pauses::note('rollup', 'error', Sql::dayStart(20261201) + 60, Sql::dayStart(20261201) + 120, $dir);
        Flusher::run(Budget::unlimited(), ['force' => true]);
        $this->stageDay(20261202);
        $this->closeThrough(20261201, 20261202);
        $q = json_decode($this->c->table('stat_chain')->where('day', 20261202)->value('quality'), true);
        $this->assertSame([['day' => 20261201, 'n' => 1, 'nodes' => 1, 'path' => 'rollup', 'reason' => 'error',
            's' => 60]], $q['paused']);
        $this->assertSame(1, $q['enabled_all_day']);
    }

    public function testAFailingDayClosePausesClosingOnly()
    {
        $this->stageDay(20261201);
        $this->stageDay(20261202);
        DayCloser::$beforeClose = function (int $day) {
            if ($day === 20261202) {
                throw new \UnexpectedValueException('cannot close');
            }
        };
        $rep = $this->closeThrough(20261201, 20261202);
        $t = Sql::dayStart(20261202) + 3 * 86400 + 60;   // the time of the run (see closeThrough())
        // the day before closed, the rest of the run went on, and only closing is paused
        $this->assertSame([20261201], $rep['closed']);
        $this->assertSame('error', $rep['day_close']);
        $this->assertNull($rep['stopped']);
        $this->assertSame(1, $this->c->table('stat_chain')->count());
        $this->assertNotNull(Backoff::active('close', $t));
        $this->assertNull(Backoff::active('rollup', $t));
        $this->assertNull(Backoff::active('db', $t));
        $this->assertSame('close', $this->noted()[0]['c']);
        $this->stageDay(20261203);
        $rep = $this->closeThrough(20261201, 20261202);
        $this->assertSame('paused', $rep['day_close']);
        $this->assertSame(0, $this->rows('stat_bucket'), 'folding goes on');
        // after the pause it closes
        DayCloser::$beforeClose = null;
        Backoff::reset();
        @unlink($this->nodeDir() . '/' . Backoff::FILE);
        $rep = $this->closeThrough(20261201, 20261202);
        $this->assertSame([20261202], $rep['closed']);
    }

    public function testSendingWaitsAfterAnAttemptWhoseOutcomeCouldNotBeStored()
    {
        $this->stageDay(20261201);
        $sends = 0;
        Checkin::$sender = function () use (&$sends) {
            $sends++;
            throw new DeadlineReached('time limit of the run');
        };
        try {
            $this->closeThrough(20261201, 20261201);
        } catch (\Throwable $e) {
        }
        $this->assertSame(1, $sends);
        $this->assertNotNull(Backoff::active('send', Sql::dayStart(20261201) + 3 * 86400 + 60));
        $this->assertSame('send', $this->noted()[0]['c']);
        $this->assertSame('deadline', $this->noted()[0]['r']);
        // the next run does not try again meanwhile
        $this->closeThrough(20261201, 20261201);
        $this->assertSame(1, $sends);
    }

    public function testAFailedSendIsNotedWithItsWait()
    {
        $this->stageDay(20261201);
        Checkin::$sender = fn() => [503, ''];
        $rep = $this->closeThrough(20261201, 20261201);
        $n = $this->noted();
        $this->assertCount(1, $n);
        $this->assertSame(['send', 'http_503'], [$n[0]['c'], $n[0]['r']]);
        $this->assertSame(Checkin::BACKOFF_MIN, $n[0]['u'] - $n[0]['f']);
    }

    public function testPausesOfAnAdoptedNodeAreStoredUnderThatNode()
    {
        // a node that went away (a re-created container) left a segment and a pause note in its directory
        $other = 'abcdef0123456789';
        $t = time() - 7200;
        $t -= $t % 3600;
        $p = $this->segment($t, $this->line(['ts' => $t]), $other);
        Pauses::note('record', 'error', $t, $t + 60, dirname($p));
        touch($p, time() - 3600);
        touch(dirname($p) . '/' . Pauses::FILE, time() - 3600);
        touch(dirname($p), time() - 3600);
        $rep = Flusher::run();
        $this->assertSame(1, $rep['adopted'], json_encode($rep));
        $id = (int)$this->c->table('stat_node')->where('node_key', $other)->value('id');
        $this->assertGreaterThan(0, $id);
        $rows = $this->c->table('stat_state')->where('name', 'like', Pauses::PREFIX . '%')->pluck('value', 'name')
            ->all();
        $this->assertSame([Pauses::PREFIX . Sql::day($t) . ':' . $id . ':record:' . substr(md5('error'), 0, 8)],
            array_keys($rows));
        $this->assertEquals(['path' => 'record', 'reason' => 'error', 's' => 60, 'n' => 1],
            json_decode((string)reset($rows), true));
        $this->assertDirectoryDoesNotExist(dirname($p));
        $this->assertSame([], glob($this->dir . '/' . $other . '.adopt.*'));
    }

    public function testNotesAreBoundedAndReasonsPlain()
    {
        $dir = $this->nodeDir();
        @mkdir($dir, 0775, true);
        file_put_contents($dir . '/' . Pauses::FILE, str_repeat('x', Pauses::MAX_BYTES));
        Pauses::note('db', 'error', 100, 200, $dir);
        $this->assertSame(Pauses::MAX_BYTES, filesize($dir . '/' . Pauses::FILE));
        unlink($dir . '/' . Pauses::FILE);
        Pauses::note('nope', 'error', 100, 200, $dir);
        Pauses::note('db', 'error', 200, 100, $dir);
        $this->assertFileDoesNotExist($dir . '/' . Pauses::FILE);
        $this->assertSame('db_busy_x', Pauses::reason('DB busy; x'));
        $this->assertSame('unknown', Pauses::reason(''));
        $this->assertSame(32, strlen(Pauses::reason(str_repeat('a', 50))));
    }
}
