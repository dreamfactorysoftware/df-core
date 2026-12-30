<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\EnvFacts;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\DB;

/**
 * The interim report runs last in the rollup and never takes the licence report's turn: over days of rollups across
 * interim slots, day closes and the spread, the licence report goes at the same times with and without interim
 * reports.
 */
class RollupInterimOrderTest extends InterimTestCase
{
    protected function connectionConfig(): array
    {
        $file = $this->dir . '/a.sqlite';
        if (!is_file($file)) {
            touch($file);
        }

        return ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false];
    }

    private function reopen(string $name): void
    {
        Sql::purge();
        DB::purge(Sql::$fixed);
        config(['database.connections.' . $name => $this->connectionConfig()]);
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

    /** The rollup every 15 minutes for 4 days, a request every hour; returns [licence sends, interim sends]. */
    private function timeline(int $from, bool $interim): array
    {
        $daily = [];
        $sent = 0;
        for ($t = $from; $t < $from + 4 * 86400; $t += 900) {
            if ($t % 3600 === 0) {
                $this->bucket(['app_id' => 4], Sql::day($t), intdiv($t % 86400, 3600), 100 + intdiv($t - $from, 600));
            }
            if (!$interim) {
                // as an installation whose interim report never starts
                Backoff::failed('interim', 'off', null, $t, false, 7 * 86400);
            }
            $before = count($this->got('daily'));
            $rep = $this->runAt($t);
            $this->assertNull($rep['stopped'], json_encode($rep));
            if (count($this->got('daily')) > $before) {
                $daily[] = [$t, json_decode($this->got('daily')[$before], true)['period']];
            }
            $sent += !empty($rep['interim']['sent']) ? 1 : 0;
        }

        return [$daily, $sent];
    }

    public function testTheLicenceReportGoesAtTheSameTimesWithAndWithoutInterimReports()
    {
        // a busy acknowledgement now and then, for both kinds
        $n = 0;
        $this->daily = function (string $plain) use (&$n) {
            return ++$n % 4 === 0 ? [503, ''] : [200, $this->dailyAck($plain)];
        };
        $this->stageDay(self::D1);
        Keys::installPublicKey($this->c);
        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/a.sqlite', $this->dir . '/snapshot.sqlite');
        $from = Sql::dayStart(self::D2);

        $this->reopen('stat_without');
        [$without, $none] = $this->timeline($from, false);
        $this->assertSame(0, $none);
        $this->assertSame([], $this->got('interim'));

        Backoff::succeeded('interim');
        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/snapshot.sqlite', $this->dir . '/a.sqlite');
        $this->got = [];
        $n = 0;
        $this->reopen('stat_with');
        $this->interim = fn(string $plain) => [200, $this->interimAck($plain, ['interim_every' => 3600])];
        [$with, $interimSent] = $this->timeline($from, true);

        $this->assertGreaterThanOrEqual(2, count($without));
        $this->assertSame($without, $with);
        // hourly interim reports once the first answer set the cadence
        $this->assertGreaterThan(40, $interimSent);
        $this->assertSame(3600, Interim::every(Interim::state($this->c)));
    }
}
