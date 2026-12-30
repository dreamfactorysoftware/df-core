<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\DayCloser;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Sql;

/**
 * The licence report goes after each day closes: this installation's spread after the day may close, not a day after
 * the last send.
 */
class CheckinPromptTest extends InterimTestCase
{
    private function closable(int $day): int
    {
        return Sql::dayStart($day) + 86400 + DayCloser::CLOSE_AFTER;
    }

    public function testTheReportIsDueThisInstallationsSpreadAfterTheDayMayClose()
    {
        $this->stageDay(self::D1);
        $spread = Checkin::spread($this->c, []);
        $this->assertGreaterThanOrEqual(0, $spread);
        $this->assertLessThanOrEqual(Checkin::SPREAD_DEFAULT, $spread);
        $this->assertSame(Checkin::SPREAD_DEFAULT, Checkin::spreadMax($this->c, []));
        $at = $this->closable(self::D1);
        $rep = $this->runAt($at + 1);
        $this->assertSame([self::D1], array_map('intval', $rep['closed']));
        $this->assertSame($at + $spread, Checkin::dueAt($this->c, Checkin::state($this->c), $at + 1));
        if ($spread > 2) {
            $this->assertSame([], $this->got('daily'));
            $this->runAt($at + $spread - 1);
            $this->assertSame([], $this->got('daily'));
        }
        $this->runAt($at + $spread);
        $this->assertCount(1, $this->got('daily'));
        // the spread is fixed per installation and differs between installations
        $this->assertSame($spread, Checkin::spread($this->c, []));
        $env = Sql::state($this->c, 'env_id');
        $this->c->table('stat_state')->where('name', 'env_id')->update(['value' => $env . 'x']);
        $this->assertNotSame($spread, Checkin::spread($this->c, []));
    }

    public function testTheSignedAnswerSetsTheSpreadWithinItsLimits()
    {
        $this->stageDay(self::D1);
        $this->stageDay(self::D2);
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain, ['daily_spread' => 0,
            'interim_every' => 43200])];
        $at = $this->closable(self::D1);
        $this->runAt($at + Checkin::spread($this->c, []));
        $this->assertCount(1, $this->got('daily'));
        $st = Checkin::state($this->c);
        $this->assertSame(0, $st['daily_spread']);
        $this->assertSame(0, Checkin::spread($this->c, $st));
        $this->assertSame(43200, Interim::every(Interim::state($this->c)));
        // the next day goes as soon as it closes (and an hour after the last send at the earliest)
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain, ['daily_spread' => 999999,
            'interim_every' => 60])];
        $this->runAt($this->closable(self::D2) + 1);
        $this->assertCount(2, $this->got('daily'));
        $st = Checkin::state($this->c);
        $this->assertSame(Checkin::SPREAD_MAX, Checkin::spreadMax($this->c, $st));
        $this->assertSame(Interim::EVERY_MIN, Interim::every(Interim::state($this->c)));
    }

    public function testEachDayGoesAtTheSameOffsetAfterItsCloseWithoutDrift()
    {
        $days = [self::D1, self::D2, self::D3, 20261213, 20261214];
        foreach ($days as $d) {
            $this->stageDay($d);
        }
        $spread = Checkin::spread($this->c, []);
        $sent = [];
        // a run every 10 minutes from the first close to the last send
        for ($t = $this->closable(self::D1); $t <= $this->closable(20261214) + $spread + 600; $t += 600) {
            $before = count($this->got('daily'));
            $this->runAt($t);
            if (count($this->got('daily')) > $before) {
                $sent[] = $t;
            }
        }
        $this->assertCount(5, $sent);
        foreach ($sent as $i => $t) {
            $offset = $t - $this->closable($days[$i]);
            $this->assertGreaterThanOrEqual($spread, $offset);
            $this->assertLessThan($spread + 600, $offset, 'day ' . $days[$i]);
        }
    }

    public function testAtMostOneSendAnHourExceptBacklogPages()
    {
        $this->stageDay(self::D1);
        $this->stageDay(self::D2);
        $this->closeQuietly();
        $now = $this->closable(self::D2) + 7 * 86400;
        $st = ['last_ok_at' => $now - 100, 'last_day_sent' => 20261130];
        $this->assertSame($now - 100 + Checkin::MIN_GAP, Checkin::dueAt($this->c, $st, $now));
        $this->assertFalse(Checkin::due($this->c, $st, $now));
        $this->assertSame($now - 100 + Checkin::BACKLOG_NEXT, Checkin::dueAt($this->c, $st + ['backlog' => 1], $now));
        $this->assertSame($now + 9999, Checkin::dueAt($this->c, $st + ['backoff_until' => $now + 9999], $now));
        // nothing pending: nothing due
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_day_sent' => self::D2]));
        $this->assertNull(Checkin::dueAt($this->c, Checkin::state($this->c), $now));
        $this->assertFalse(Checkin::due($this->c, Checkin::state($this->c), $now));
    }

    public function testALicenceReportAnswerOfAnotherKindIsRefused()
    {
        $this->stageDay(self::D1);
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain, ['kind' => 'interim'])];
        $this->runAt($this->closable(self::D1) + Checkin::spread($this->c, []));
        $this->assertSame('ack_kind', Checkin::state($this->c)['last_error']);
        // 'daily' is accepted
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain, ['kind' => 'daily'])];
        $r = Checkin::send($this->lease($this->closable(self::D1) + 7200), $this->closable(self::D1) + 7200);
        $this->assertTrue($r['sent'], json_encode($r));
    }

    /** Closes D1 and D2 with the report held back, then removes the report state. */
    private function closeQuietly(): void
    {
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => time() + 3650 * 86400]));
        $this->runAt($this->closable(self::D2) + 60);
        $this->c->table('stat_state')->where('name', Checkin::STATE)->delete();
    }
}
