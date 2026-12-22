<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';
require_once __DIR__ . '/ReportTest.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;
use DreamFactory\Core\Statistics\Verifier;
use Illuminate\Support\Facades\Artisan;

/**
 * What a day's report says about how its requests were recorded: those that arrived through memory or the temp
 * directory (nothing is missing), those counted with fewer facts, those that could not be recorded with their number
 * and period, nodes that ended without a clean stop, and the requests of each hour. While the storage does not answer,
 * days close as usual; the journal and the report wait.
 */
class RecordingReportTest extends StatsClosedTestCase
{
    private const DAY = 20261201;

    public function tearDown(): void
    {
        Checkin::$sender = null;
        parent::tearDown();
    }

    private function quality(int $day): array
    {
        return json_decode($this->c->table('stat_chain')->where('day', $day)->value('quality'), true);
    }

    private function facts(int $day): array
    {
        return json_decode($this->c->table('stat_chain')->where('day', $day)->value('day_facts'), true);
    }

    /** One line for the notes file as the recorder writes it at the end of a hold. */
    private function hold(int $from, int $to, string $reason = 'slow'): void
    {
        file_put_contents($this->mem() . '/' . Pauses::FILE,
            json_encode(['c' => 'hold', 'r' => $reason, 'f' => $from, 'u' => $to]) . "\n", FILE_APPEND);
    }

    private function fold(int $node = 1): void
    {
        Pauses::fold($this->c, $node, time(), null, true);
    }

    public function testRequestsThatArrivedThroughMemoryAreReportedAndNothingIsMissing()
    {
        $start = Sql::dayStart(self::DAY);
        $this->stageDay(self::DAY);
        $this->hold($start + 36000, $start + 37000);
        $this->hold($start + 37030, $start + 37050, 'failed');   // less than a minute later: one period
        $this->hold($start + 80000, $start + 80060, 'hung');
        $this->fold();
        $this->hold($start + 50000, $start + 50010, 'nonsense');
        $this->fold(2);
        $this->c->transaction(function () {
            Pauses::addBackup($this->c, self::DAY, 1, 700, time());
            Pauses::addBackup($this->c, self::DAY, 1, 6, time());
            Pauses::addBackup($this->c, self::DAY, 2, 4, time());
        });
        $this->closeThrough(self::DAY, self::DAY);
        $q = $this->quality(self::DAY);
        $this->assertEquals(['backup' => ['n' => 710, 's' => 1090, 'periods' => [
            ['from' => $start + 36000, 'to' => $start + 37050, 'node' => 1, 'reason' => 'slow'],
            ['from' => $start + 50000, 'to' => $start + 50010, 'node' => 2, 'reason' => 'unknown'],
            ['from' => $start + 80000, 'to' => $start + 80060, 'node' => 1, 'reason' => 'hung'],
        ]]], $q['recording']);
        $this->assertArrayNotHasKey('paused', $q);
        $this->assertSame(1, $q['enabled_all_day']);
        // used up by this close
        $this->assertSame(0, $this->c->table('stat_state')->where('name', 'like', 'recording:%')
            ->orWhere('name', 'like', 'backup:%')->count());
        $this->stageDay(20261202);
        $this->closeThrough(self::DAY, 20261202);
        $this->assertArrayNotHasKey('recording', $this->quality(20261202), 'a day without anything to say');
    }

    public function testRequestsThatCouldNotBeRecordedAreReportedWithTheirNumberAndPeriod()
    {
        $start = Sql::dayStart(self::DAY);
        $this->stageDay(self::DAY);
        $this->stageDay(20261202);
        // 120 requests across midnight: 30 of 120 seconds are on the first day
        Pauses::noteGap('no_place', $start + 86400 - 30, $start + 86400 + 89, 120, 241, 'a');
        Pauses::noteGap('backlog', $start + 100, $start + 700, 50, 0, 'b');
        Pauses::noteGap('unreadable', $start + 100, $start + 160, null, 0, 'c');
        $this->fold();
        // noted again after an interruption: counted once
        Pauses::noteGap('backlog', $start + 100, $start + 700, 50, 0, 'b');
        $this->fold();
        $this->closeThrough(self::DAY, 20261202);
        $q = $this->quality(self::DAY);
        $this->assertEquals(['gaps' => [
            ['from' => $start + 100, 'to' => $start + 160, 'node' => 1, 'nodes' => 1, 'n' => null, 'other' => 0,
                'reason' => 'unreadable'],
            ['from' => $start + 100, 'to' => $start + 700, 'node' => 1, 'nodes' => 1, 'n' => 50, 'other' => 0,
                'reason' => 'backlog'],
            ['from' => $start + 86370, 'to' => $start + 86399, 'node' => 1, 'nodes' => 1, 'n' => 30, 'other' => 60,
                'reason' => 'no_place'],
        ]], $q['recording']);
        // readers that know only the list of pauses see each gap there
        $this->assertSame([['day' => self::DAY, 'n' => 1, 'nodes' => 1, 'path' => 'record', 'reason' => 'backlog',
            's' => 601]], array_values(array_filter($q['paused'], fn($p) => $p['reason'] === 'backlog')));
        $this->assertCount(3, $q['paused']);
        $this->assertSame(0, $q['enabled_all_day']);
        $q2 = $this->quality(20261202);
        $this->assertSame([90, 181], [$q2['recording']['gaps'][0]['n'], $q2['recording']['gaps'][0]['other']]);
        $this->assertSame($start + 86400, $q2['recording']['gaps'][0]['from']);
        // no figure of the day includes them
        $this->assertSame($this->facts(self::DAY)['sum'], $this->facts(20261202)['sum']);

        // the report validates against the schema of the receiving side and verifies
        $p = Report::payload($this->c, self::DAY, 20261202, $start + 5 * 86400);
        $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/payload-v1.schema.json'));
        $this->assertSame([], (new MiniSchema($schema))->validate(json_decode(Canonical::encode($p))));
        $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
    }

    public function testManyPeriodsAreBounded()
    {
        $start = Sql::dayStart(self::DAY);
        $this->stageDay(self::DAY);
        for ($i = 0; $i < 60; $i++) {
            $this->hold($start + 1000 * $i, $start + 1000 * $i + 100 + $i);
            Pauses::noteGap('no_place', $start + 1000 * $i, $start + 1000 * $i + 9, 10 + $i, 1, '');
        }
        $this->fold();
        $this->c->transaction(fn() => Pauses::addBackup($this->c, self::DAY, 1, 1, time()));
        $this->closeThrough(self::DAY, self::DAY);
        $r = $this->quality(self::DAY)['recording'];
        $this->assertLessThanOrEqual(Pauses::REPORT, count($r['backup']['periods']));
        $this->assertLessThanOrEqual(Pauses::REPORT, count($r['gaps']));
        $this->assertSame(array_sum(range(100, 159)), $r['backup']['s'], 'the seconds are exact');
        $this->assertSame(array_sum(range(10, 69)), array_sum(array_column($r['gaps'], 'n')), 'and the number');
        $this->assertSame(60, array_sum(array_column($r['gaps'], 'other')));
        $this->assertLessThan(4096, strlen(Canonical::encode($r)));
    }

    public function testAFileThatWasStoredIsNoGapAndACopyOfOneGivenUpIsNotStored()
    {
        $t = time() - 7200;
        $line = $this->line(['ts' => $t]);
        // the run ended after the commit, before the file was removed; the next one gave the file up without the database
        $path = $this->segment($t, "#00000000000000aa\n" . $line . $line);
        Flusher::run();
        file_put_contents($path, "#00000000000000aa\n" . $line . $line);
        $this->assertTrue(Standby::giveUp($path, 'backlog', $t));
        $this->assertFileDoesNotExist($path);
        $this->fold();
        $this->assertSame(0, $this->c->table('stat_state')->where('name', 'like', 'recording:%')->count());
        // the other way round
        file_put_contents($path, $raw = "#00000000000000bb\n" . $line);
        $this->assertTrue(Standby::giveUp($path, 'backlog', $t));
        $this->fold();
        file_put_contents($path, $raw);
        $rep = Flusher::run();
        $this->assertSame([0, 1], [$rep['segments'], $rep['duplicates']]);
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
        $r = json_decode($this->c->table('stat_state')->where('name', 'like', 'recording:%')->value('value'), true);
        $this->assertSame([[$t, $t, 1, 0, 'backlog']], $r['gaps']);
    }

    public function testRestartsAreReportedAsATimeNotAsRequests()
    {
        $this->stageDay(self::DAY);
        Pauses::addRestart($this->c, self::DAY, 1, 40, time());
        Pauses::addRestart($this->c, self::DAY, 1, 15, time());
        // a node that ended and never came back
        Sql::setState($this->c, Standby::BEAT . '2', json_encode(['t' => Sql::dayStart(self::DAY) + 5000,
            'b' => Sql::dayStart(self::DAY), 'c' => 0]));
        // one that was stopped cleanly
        Sql::setState($this->c, Standby::BEAT . '3', json_encode(['t' => Sql::dayStart(self::DAY) + 5000,
            'b' => Sql::dayStart(self::DAY), 'c' => 1]));
        $this->closeThrough(self::DAY, self::DAY);
        $q = $this->quality(self::DAY);
        $this->assertSame(['restarts' => ['n' => 3, 's' => 55 + Standby::RESTART_SECONDS]], $q['recording']);
        $this->assertSame(1, $q['enabled_all_day']);
        $this->assertArrayNotHasKey('paused', $q);
    }

    public function testRequestsWithFewerFactsAreCountedInFullAndReported()
    {
        $this->stageDay(self::DAY);
        $this->bucket(['flags' => LineFormat::FALLBACK_SAMPLED, 'user_id' => 0], self::DAY, 3, 1,
            ['n' => 14, 'units' => 14]);
        $this->closeThrough(self::DAY, self::DAY);
        $q = $this->quality(self::DAY);
        $this->assertSame(14, $q['fallback_rows']);
        $this->assertSame(['reduced' => ['n' => 14]], $q['recording']);
        $this->assertSame(14, $this->facts(self::DAY)['request_hours'][3]);
    }

    public function testRequestsPerHourAndTheDaysStillOpen()
    {
        $this->stageDay(self::DAY);
        $this->bucket([], self::DAY, 23, 1, ['n' => 9, 'units' => 9]);
        $this->bucket([], self::DAY, 0, 1, ['n' => 2, 'units' => 2]);
        $this->bucket(['kind' => 'i', 'origin' => 'script'], self::DAY, 0, 1, ['n' => 50, 'units' => 50]);
        // the days after it, not due yet: one complete, one in progress
        $this->stageDay(20261202);
        $this->stageDay(20261203, 2);
        $this->closeThrough(self::DAY, self::DAY);
        $f = $this->facts(self::DAY);
        $this->assertCount(24, $f['request_hours']);
        $this->assertSame([2, 9], [$f['request_hours'][0], $f['request_hours'][23]]);
        $this->assertSame($f['sum']['requests'], array_sum($f['request_hours']));
        $this->assertGreaterThan(array_sum($f['request_hours']), array_sum($f['hours']), 'which counts inner calls');
        $this->assertSame([20261202, 20261203], array_column($f['open_days'], 'day'));
        [$a, $b] = $f['open_days'];
        $this->closeThrough(self::DAY, 20261203);
        $sum = $this->facts(20261202)['sum'];
        $entries = (int)$this->c->table('stat_chain')->where('day', 20261202)->value('entries');
        $this->assertSame([$sum['requests'], $sum['calls'], $entries], [$a['requests'], $a['calls'], $a['entries']],
            'the figures the day closes with');
        $this->assertSame(2 * $a['requests'], $b['requests']);
        $this->assertArrayNotHasKey('open_days', $this->facts(20261203));
    }

    public function testDaysCloseWithoutTheStorageAndTheJournalAndTheReportWait()
    {
        $sent = 0;
        Checkin::$sender = function () use (&$sent) {
            $sent++;

            return [500, ''];
        };
        Recorder::startHold($this->mem(), 'hung', time());
        $this->stageDay(self::DAY);
        $rep = $this->closeThrough(self::DAY, self::DAY);
        $this->assertSame([[self::DAY], 'pending', null], [$rep['closed'], $rep['journal'], $rep['stopped']]);
        $this->assertSame(0, $sent);
        $this->assertDirectoryDoesNotExist($this->journalDir);
        $this->assertNull(Sql::state($this->c, Checkin::STATE), 'no failure, no wait before the next attempt');
        $this->assertSame('ok', Verifier::verify($this->c)['status']);
        $this->assertSame('pending', Verifier::verify($this->c)['journal']);
        $t = Sql::dayStart(self::DAY) + 4 * 86400;
        $lease = Lease::acquire($this->c, $t);
        $this->assertSame(['sent' => false, 'reason' => 'storage_wait'], Checkin::send($lease, $t));
        $lease->release($t);
        // it answers again: the next run catches up with both
        Recorder::endHold($this->mem());
        $rep = $this->closeThrough(self::DAY, self::DAY);
        $this->assertSame('on', $rep['journal']);
        $this->assertSame(1, $sent);
        $this->assertFileExists($this->journalDir . '/journal-202612.jsonl');
        $this->assertSame('on', Verifier::verify($this->c)['journal']);
    }

    public function testTheStatusCommandShowsWhereRequestsGo()
    {
        $status = function () {
            Artisan::call('df:stats', ['action' => 'status']);

            return Artisan::output();
        };
        $t = time();
        $this->assertStringNotContainsString('the storage', $status());
        Recorder::append($this->line(['ts' => $t]), $t);
        Recorder::startHold($this->mem(), 'slow', $t - 60);
        Recorder::append($this->line(['ts' => $t]) . $this->line(['ts' => $t]), $t);
        $out = $status();
        $this->assertMatchesRegularExpression('/recording\s*\|\s*the storage .*slow.* since /', $out);
        Recorder::endHold($this->mem());
        $out = $status();
        $this->assertDoesNotMatchRegularExpression('/recording\s*\|\s*the storage /', $out);
    }
}
