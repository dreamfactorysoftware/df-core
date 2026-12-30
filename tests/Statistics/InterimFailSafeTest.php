<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\DeadlineReached;
use DreamFactory\Core\Statistics\EnvFacts;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\DB;

/**
 * An interim report that fails in any way never delays or changes the licence report: one installation runs the same
 * rollups twice from the same database state, once without interim reports and once with an interim report that
 * fails in every way; the licence report of the days it then closes is the same, byte for byte.
 */
class InterimFailSafeTest extends InterimTestCase
{
    protected function connectionConfig(): array
    {
        $file = $this->dir . '/a.sqlite';
        if (!is_file($file)) {
            touch($file);
        }

        return ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false];
    }

    /** Makes $name the statistics connection (each copy has its own journal directory). */
    private function useStack(string $name, string $file): void
    {
        Sql::purge();
        DB::purge(Sql::$fixed);
        config(['database.connections.' . $name => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '',
            'foreign_key_constraints' => false]]);
        $this->setConfig(['df.stats.journal_path' => $this->dir . '/journal-' . $name]);
        Sql::$fixed = $name;
        $this->c = DB::connection($name);
        Keys::reset();
        Snapshot::reset();
        Names::reset();
        Names::useTypes(static::TYPES);
        EnvFacts::reset();
        Journal::$mayCreate = true;
    }

    /** Stores this node's notes of pauses, as the flush does (see Pauses::fold()). */
    private function flush(): void
    {
        \DreamFactory\Core\Statistics\Pauses::fold($this->c, 1, time(), null, true);
    }

    /** The failure modes: name => [set up, expected reason, run with a time limit]. */
    private function modes(): array
    {
        $timeout = function () {
            $this->interim = function () {
                throw new \GuzzleHttp\Exception\ConnectException('Operation timed out after 900 milliseconds',
                    new \GuzzleHttp\Psr7\Request('POST', Checkin::URL), null, ['errno' => 28]);
            };
        };

        return [
            'sender_throws' => [fn() => $this->interim = fn() => throw new \RuntimeException('down'),
                'RuntimeException', false],
            'busy'          => [fn() => $this->interim = fn() => [503, ''], 'http_503', false],
            'unsupported'   => [fn() => $this->interim = fn() => [422, ''], 'http_422', false],
            'timeout'       => [$timeout, 'no_time', true],
            'deadline'      => [fn() => Interim::$beforeTotals = fn() => throw new DeadlineReached('limit'),
                'deadline', false],
            'copy'          => [function () {
                $this->rmrf(Interim::copyDir());
                @mkdir(dirname(Interim::copyDir()), 0775, true);
                file_put_contents(Interim::copyDir(), 'x');   // a file where the folder goes
            }, 'copy_unwritable', false],
            'query'         => [fn() => Interim::$beforeTotals = fn() => throw new \RuntimeException('SQLSTATE[HY000]'),
                'db_error', false],
            'too_large'     => [fn() => Interim::$groupCap = 1, 'too_large', false],
        ];
    }

    public function testTheLicenceReportIsTheSameWhateverTheInterimReportDoes()
    {
        $t = $this->openDays();
        // the licence report is held back in both copies, so the days close at the same time and stay pending
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => $t + 3650 * 86400]));
        // the install key exists in both copies (it is made once, by whichever report is signed first)
        $this->assertNotNull(Keys::installPublicKey($this->c));
        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/a.sqlite', $this->dir . '/snapshot.sqlite');
        $close = Sql::dayStart(self::D3) + 86400 + 2 * 86400 + 60;
        $times = [];
        foreach (array_keys($this->modes()) as $i => $_) {
            $times[] = $t + 600 * $i;
        }

        // control: no interim report (no key to seal it with)
        $this->useStack('stat_control', $this->dir . '/a.sqlite');
        Config::$testReportKeys = [];
        $control = [];
        foreach ($times as $at) {
            $rep = $this->runAt($at);
            $this->assertSame('no_key', $rep['interim']['reason']);
            $control[] = $rep['next_at'];
        }
        $this->flush();
        $closedB = $this->runAt($close)['closed'];
        $plainB = Canonical::encode(Checkin::plaintext($this->c, $close));
        $qualityB = $this->c->table('stat_chain')->orderBy('day')->pluck('quality')->all();

        // the same installation from the same point, whose interim report fails in every way
        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/snapshot.sqlite', $this->dir . '/a.sqlite');
        $this->useStack('stat_failing', $this->dir . '/a.sqlite');
        Config::$testReportKeys = ['test-1' => base64_encode(sodium_crypto_box_publickey($this->boxKp))];
        $runs = [];
        $i = 0;
        foreach ($this->modes() as $name => [$setUp, $reason, $limited]) {
            $this->c->table('stat_state')->where('name', Interim::STATE)->delete();
            Backoff::succeeded('interim');
            $this->interim = fn(string $plain) => [200, $this->interimAck($plain)];
            $setUp();
            $at = $times[$i++];
            $rep = $limited ? Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($at)) : $this->runAt($at);
            $this->assertFalse($rep['interim']['sent'], $name);
            $this->assertSame($reason, $rep['interim']['reason'], $name);
            $this->assertNull($rep['stopped'], $name);
            $runs[] = $rep['next_at'];
            // nothing else pauses, and the lease is free for the next run
            foreach (['db', 'rollup', 'close', 'send'] as $ch) {
                $this->assertNull(Backoff::active($ch, $at), "$name $ch");
            }
            $this->assertNotNull(Lease::acquire($this->c, $at + 1), $name);
            $this->c->table('stat_state')->where('name', Lease::NAME)->update(['lease_until' => 0]);
            Interim::reset();
            @unlink(Interim::copyDir());
        }
        $this->assertSame($control, $runs, 'the next rollup is due at the same times');
        $this->assertNotEmpty($this->got('interim'));
        // notes of pauses are stored by the flush (see Pauses): any the interim report made would show in the days
        $this->flush();
        $closedA = $this->runAt($close)['closed'];
        $this->assertSame($closedB, $closedA);
        $this->assertSame([self::D1, self::D2, self::D3], array_map('intval', $closedA));
        $plainA = Canonical::encode(Checkin::plaintext($this->c, $close));
        $this->assertSame($plainB, $plainA);
        $this->assertSame($qualityB, $this->c->table('stat_chain')->orderBy('day')->pluck('quality')->all());
        $this->assertStringNotContainsString('interim', implode('', $qualityB));
    }

    public function testAFailingTotalsQueryRunsAtMostOnceAnHour()
    {
        $t = $this->openDays();
        $queries = 0;
        Interim::$beforeTotals = function () use (&$queries) {
            $queries++;
            throw new \RuntimeException('SQLSTATE[HY000]: the database is in trouble');
        };
        $state = 0;
        DB::connection(Sql::$fixed)->listen(function ($q) use (&$state) {
            if (str_contains($q->sql, 'stat_state') && in_array(Interim::STATE, $q->bindings, true)) {
                $state++;
            }
        });
        $at = [];
        for ($i = 0; $i < 50; $i++) {
            $before = $queries;
            $now = $t + 120 * $i;   // a run every two minutes for 100 minutes
            $rep = $this->runAt($now);
            $this->assertNull($rep['stopped']);
            if ($queries > $before) {
                $at[] = $now;
            }
        }
        $this->assertSame([$t, $t + 3600], $at);
        // the interim state is read at most once per attempt and never written
        $this->assertLessThanOrEqual(2, $state);
        $this->assertSame([], $this->got);
        $this->assertNull(Backoff::active('db', $t + 6000));
    }

    public function testWhileTheStorageDoesNotAnswerNothingIsPreparedOrPaused()
    {
        $t = $this->openDays();
        Recorder::startHold($this->mem(), 'slow', time());
        $rep = $this->runAt($t);
        $this->assertSame('storage_wait', $rep['interim']['reason']);
        $this->assertNull(Backoff::active('interim', $t));
        $this->assertArrayNotHasKey('prepared', Interim::state($this->c));
        $this->assertSame([], $this->got);
    }

    public function testInARunWithATimeLimitTheRequestWaitsForARunWithTime()
    {
        $t = $this->openDays();
        // a slow round trip measured before: the document is prepared in this run and sent in a later one
        Sql::setState($this->c, Interim::STATE, Canonical::encode(['rtt_ms' => 60000]));
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t));
        $this->assertSame('prepared', $rep['interim']['reason']);
        $st = Interim::state($this->c);
        $this->assertSame(1, $st['prepared']['seq']);
        $this->assertFileExists($st['prepared']['path']);
        $this->assertSame([], $this->got);
        // the next run without a time limit sends that same document
        $rep = $this->runAt($t + 60);
        $this->assertTrue($rep['interim']['sent']);
        $this->assertSame(hash('sha256', $this->got('interim')[0]), $st['prepared']['sha256']);
        $this->assertSame(1, Interim::state($this->c)['last_seq']);
    }

    public function testARequestOutOfTimeWithNoTimeLeftToStoreThatPausesNothing()
    {
        $t = $this->openDays();
        // the request runs out of the run's time and leaves too little of it to store the count of such runs
        $this->interim = function () {
            $d = new \ReflectionProperty(Sql::class, 'deadline');
            $d->setValue(null, microtime(true) - 1);
            throw new \GuzzleHttp\Exception\ConnectException('Operation timed out after 900 milliseconds',
                new \GuzzleHttp\Psr7\Request('POST', Checkin::URL), null, ['errno' => 28]);
        };
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t));
        $this->assertSame('no_time', $rep['interim']['reason']);
        $this->assertNull(Backoff::active('interim', $t));
        // the next run without a time limit sends the prepared document
        $prepared = Interim::state($this->c)['prepared'];
        $this->interim = fn(string $plain) => [200, $this->interimAck($plain)];
        $rep = $this->runAt($t + 300);
        $this->assertTrue($rep['interim']['sent']);
        $this->assertSame($prepared['sha256'], hash('sha256', $this->got('interim')[0]));
    }

    public function testAOnceSlowAnswerDoesNotKeepRunsWithATimeLimitFromSending()
    {
        $t = $this->openDays();
        // a slow round trip measured once (no run without a time limit here: php-fpm without a scheduler)
        Sql::setState($this->c, Interim::STATE, Canonical::encode(['rtt_ms' => 60000]));
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t));
        $this->assertSame('prepared', $rep['interim']['reason']);
        $this->assertSame([], $this->got);
        // the next run with a time limit tries the prepared document with the time it has
        $prepared = Interim::state($this->c)['prepared'];
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t + 60));
        $this->assertTrue($rep['interim']['sent']);
        $this->assertSame($prepared['sha256'], hash('sha256', $this->got('interim')[0]));
        $this->assertLessThan(60000, Interim::state($this->c)['rtt_ms']);
    }

    public function testRunsWithATimeLimitLeaveManyRowsToARunWithoutOne()
    {
        $t = $this->openDays();
        Interim::$limitedRows = 5;
        $queries = 0;
        Interim::$beforeTotals = function () use (&$queries) {
            $queries++;
        };
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t));
        $this->assertSame('too_many_rows', $rep['interim']['reason']);
        $this->assertSame(0, $queries);
        $this->assertNull(Backoff::active('interim', $t));
        // the slot stays due: the next run without a time limit sends it
        $this->assertTrue($this->runAt($t + 60)['interim']['sent']);
        $this->assertSame(1, $queries);
    }

    public function testRunsWithATimeLimitSendTheNewestOpenDaysThatFitAndShowWhyWhenNoneFits()
    {
        $t = $this->openDays();
        $this->runAt($t, ['no_send' => true]);   // fold what is staged, so the counts below are the run's
        $perDay = [];
        foreach (['stat_hour', 'stat_bucket'] as $tb) {
            foreach ($this->c->table($tb)->whereIn('day', [self::D1, self::D2, self::D3])->get(['day']) as $r) {
                $perDay[(int)$r->day] = ($perDay[(int)$r->day] ?? 0) + 1;
            }
        }
        $this->assertGreaterThan(1, $perDay[self::D3] ?? 0);
        $counts = 0;
        DB::connection(Sql::$fixed)->listen(function ($q) use (&$counts) {
            if (stripos($q->sql, 'count(') !== false && str_contains($q->sql, 'stat_hour')) {
                $counts++;
            }
        });
        // the newest day alone is too many: skipped, remembered for the slot, shown by status(), and not counted again
        Interim::$limitedRows = $perDay[self::D3] - 1;
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t + 60));
        $this->assertSame('too_many_rows', $rep['interim']['reason']);
        $this->assertSame(1, $counts);
        $this->assertSame('too_many_rows', Interim::status($this->c, $t + 60)['last_skip']);
        $this->assertNull(Backoff::active('interim', $t + 60));
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t + 120));
        $this->assertSame('too_many_rows', $rep['interim']['reason']);
        $this->assertSame(1, $counts);
        $this->assertSame([], $this->got);
        // the next slot counts again; the newest day fits, the one before does not: the document lists the newest day
        Interim::$limitedRows = $perDay[self::D3] + ($perDay[self::D2] ?? 0) - 1;
        $next = $this->nextSlot($t);
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($next));
        $this->assertTrue($rep['interim']['sent'], json_encode($rep['interim']));
        $this->assertSame([self::D3], array_column(json_decode($this->got('interim')[0], true)['days'], 'day'));
        $this->assertNull(Interim::status($this->c, $next)['last_skip']);
        // a run without a time limit lists every open day again (their totals were not acknowledged yet)
        $rep = $this->runAt($this->nextSlot($next));
        $this->assertTrue($rep['interim']['sent'], json_encode($rep['interim']));
        $this->assertSame([self::D3, self::D2, self::D1], array_column(json_decode($this->got('interim')[1], true)['days'], 'day'));
    }

    public function testTheScheduledRunKeepsTheInterimReportWithinItsBudget()
    {
        $t = $this->openDays();
        $run = fn(int $now, int $ms) => Rollup::maybeRun(new Budget($ms), ['now' => $now, 'force' => true]) ?? [];
        Rollup::$dbNow = $t;
        // too little of the budget left to start
        $this->assertSame('no_time', $run($t, (int)(1000 * Interim::BUDGET_START) - 2000)['interim']['reason']);
        // the totals query runs out of the budget: no failure, no pause, at most NO_TIME_TRIES tries in the slot
        Interim::$beforeTotals = function () {
            throw new DeadlineReached('The statistics run reached its time limit; it continues with a later run.');
        };
        for ($i = 1; $i <= Interim::NO_TIME_TRIES; $i++) {
            $this->assertSame('no_time', $run($t + 60 * $i, 60000)['interim']['reason']);
        }
        $this->assertSame('no_time_wait', $run($t + 600, 60000)['interim']['reason']);
        $this->assertNull(Backoff::active('interim', $t + 600));
        $this->assertNull(Interim::state($this->c)['last_error'] ?? null);
        // the next slot: sent, with the request's timeouts within what is left of the budget
        Interim::$beforeTotals = null;
        $next = $this->nextSlot($t);
        Rollup::$dbNow = $next;
        $rep = $run($next, 60000);
        $this->assertTrue($rep['interim']['sent'], json_encode($rep['interim']));
        $opts = array_values(array_filter($this->got, fn($g) => $g[0] === 'interim'))[0][3];
        $this->assertLessThanOrEqual(60.0, $opts['timeout']);
        $this->assertLessThanOrEqual((float)Interim::TIMEOUT, $opts['timeout']);
        // df:stats interim (forced) keeps its own limits
        $this->assertTrue(Interim::maybeSend($this->lease($next + 60), new Budget(1000), $next + 60, ['force' => true])['sent']);
    }

    public function testRunsWithATimeLimitLeaveTheInterimReportToTheScheduler()
    {
        $t = $this->openDays();
        Sql::setState($this->c, Checkin::SCHEDULED, (string)($t - 300));
        Sql::setState($this->c, Interim::STATE, Canonical::encode(['last_ok_at' => $t - 3600]));
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t));
        $this->assertSame('scheduler', $rep['interim']['reason']);
        // the scheduler runs but its interim reports stopped: runs with a time limit take over
        Sql::setState($this->c, Interim::STATE, Canonical::encode(['last_ok_at' => $t - 2 * Interim::EVERY_DEFAULT]));
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => $this->runAt($t));
        $this->assertTrue($rep['interim']['sent'], json_encode($rep['interim']));
    }

    public function testABlockedNetworkAndAnImminentLicenceReportOrDayCloseComeFirst()
    {
        $t = $this->openDays();
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_error' => 'dns',
            'backoff_until' => $t + 3600]));
        $this->assertSame('network', $this->runAt($t)['interim']['reason']);
        $this->assertFalse(Interim::slotDue($this->c, $t), 'no scheduled rollup just for a skip');
        // the day close of D1 in 5 minutes
        $this->c->table('stat_state')->where('name', Checkin::STATE)->delete();
        $this->assertTrue(Interim::slotDue($this->c, $t));
        $closeD1 = Sql::dayStart(self::D1) + 86400 + 2 * 86400;
        $this->assertSame('yield', $this->runAt($closeD1 - 300)['interim']['reason']);
        $this->assertSame([], $this->got);
    }
}
