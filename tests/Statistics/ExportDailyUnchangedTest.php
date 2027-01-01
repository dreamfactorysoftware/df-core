<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Commands\Stats;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\EnvFacts;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * An export with open days never delays or changes the licence report: the same installation runs the same rollups
 * twice from the same database state, once without exports and once with exports between the runs, and the licence
 * report of the days it then closes is the same, byte for byte; an export shortly before a licence report is due
 * leaves everything to it; the totals of an export are read without the rollup lease.
 */
class ExportDailyUnchangedTest extends InterimTestCase
{
    protected function connectionConfig(): array
    {
        $file = $this->dir . '/a.sqlite';
        if (!is_file($file)) {
            touch($file);
        }

        return ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'foreign_key_constraints' => false];
    }

    public function setUp(): void
    {
        parent::setUp();
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @mkdir($this->dir . '/storage/framework', 0775, true);
            $this->app->useStoragePath($this->dir . '/storage');
        }
    }

    private function useStack(string $name, string $file): void
    {
        Sql::purge();
        DB::purge(Sql::$fixed);
        config(['database.connections.' . $name => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '',
            'foreign_key_constraints' => false]]);
        $this->setConfig(['df.stats.journal_path' => $this->dir . '/journal-' . $name,
            'df.stats.path' => $this->dir . '/buffer-' . $name]);
        Sql::$fixed = $name;
        $this->c = DB::connection($name);
        Keys::reset();
        Snapshot::reset();
        Names::reset();
        Names::useTypes(static::TYPES);
        EnvFacts::reset();
        Flusher::reset();
        Journal::$mayCreate = true;
    }

    /** A scheduled run at $at: this node's buffer is stored, then the rollup runs (as df:stats rollup --scheduled). */
    private function scheduledRun(int $at): array
    {
        Flusher::run(Budget::unlimited(), ['force' => true, 'lock_required' => false]);

        return $this->runAt($at);
    }

    private function export(int $clock, array $opts = []): int
    {
        Stats::$clock = $clock;

        return Artisan::call('df:stats', ['action' => 'export', '--out' => $this->dir . '/e-' . $clock . '.json'] +
            $opts);
    }

    public function testTheLicenceReportIsTheSameWithExportsBetweenTheRuns()
    {
        $t = $this->openDays();
        // the licence report is held back in both copies, so the days close at the same time and stay pending
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => $t + 3650 * 86400]));
        $this->assertNotNull(Keys::installPublicKey($this->c));
        // this node is known in both copies (its first flush in a process stores it and its facts)
        Flusher::run(Budget::unlimited(), ['force' => true, 'lock_required' => false]);
        $this->assertSame(1, $this->rows('stat_node'));
        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/a.sqlite', $this->dir . '/snapshot.sqlite');
        $close = Sql::dayStart(self::D3) + 86400 + 2 * 86400 + 60;
        $times = [$t, $t + 3 * 3600, $t + 6 * 3600];

        $this->useStack('stat_control', $this->dir . '/a.sqlite');
        foreach ($times as $at) {
            $this->scheduledRun($at);
        }
        $closedB = $this->scheduledRun($close)['closed'];
        $plainB = Canonical::encode(Checkin::plaintext($this->c, $close));
        $qualityB = $this->c->table('stat_chain')->orderBy('day')->pluck('quality')->all();

        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/snapshot.sqlite', $this->dir . '/a.sqlite');
        $this->useStack('stat_exports', $this->dir . '/a.sqlite');
        // the exports come after the first run, which takes the day's snapshot: its storage facts count the state
        // rows, and an export made before it would have made the interim report's state row earlier (as df:stats
        // interim does), not changed any figure
        foreach ($times as $i => $at) {
            $this->scheduledRun($at);
            $this->assertSame(0, $this->export($at + 1800, $i % 2 ? ['--sealed' => true] : []), Artisan::output());
            $this->assertSame(0, $this->export($at + 5400));
        }
        $closedA = $this->scheduledRun($close)['closed'];
        $this->assertSame($closedB, $closedA);
        $this->assertSame([self::D1, self::D2, self::D3], array_map('intval', $closedA));
        $this->assertSame($plainB, Canonical::encode(Checkin::plaintext($this->c, $close)));
        $this->assertSame($qualityB, $this->c->table('stat_chain')->orderBy('day')->pluck('quality')->all());
        $this->assertSame([], $this->got('daily'));
    }

    /** The paths where two decoded documents differ. */
    private static function diffPaths(mixed $a, mixed $b, string $at = ''): array
    {
        if (!is_array($a) || !is_array($b)) {
            return $a === $b ? [] : [$at];
        }
        $out = [];
        foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
            $out = array_merge($out, self::diffPaths($a[$k] ?? null, $b[$k] ?? null, $at . '/' . $k));
        }

        return $out;
    }

    public function testAnExportBeforeTheDaysFirstRunChangesOnlyTheStateRowCountOfItsSnapshot()
    {
        // the accepted effect (same as df:stats interim before the first run): the export makes the interim report's
        // state row before the day's snapshot is taken, so the snapshot's storage count of stat_state is higher; no
        // figure, day, quality or send time changes
        $t = $this->openDays();
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => $t + 3650 * 86400]));
        $this->assertNotNull(Keys::installPublicKey($this->c));
        Flusher::run(Budget::unlimited(), ['force' => true, 'lock_required' => false]);
        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/a.sqlite', $this->dir . '/snapshot.sqlite');
        $close = Sql::dayStart(self::D3) + 86400 + 2 * 86400 + 60;

        $this->useStack('stat_control', $this->dir . '/a.sqlite');
        $this->scheduledRun($t);
        $this->scheduledRun($close);
        $snapB = json_decode((string)$this->c->table('stat_snapshot')->where('day', self::D3)->value('doc'), true);
        $plainB = Checkin::plaintext($this->c, $close);

        Sql::purge();
        DB::purge(Sql::$fixed);
        copy($this->dir . '/snapshot.sqlite', $this->dir . '/a.sqlite');
        $this->useStack('stat_exports', $this->dir . '/a.sqlite');
        $this->assertSame([], $this->c->table('stat_snapshot')->where('day', self::D3)->pluck('day')->all());
        $this->assertSame(0, $this->export($t - 60), Artisan::output());
        $this->scheduledRun($t);
        $this->scheduledRun($close);
        $snapA = json_decode((string)$this->c->table('stat_snapshot')->where('day', self::D3)->value('doc'), true);
        $plainA = Checkin::plaintext($this->c, $close);

        $this->assertNotNull($snapB);
        $changed = self::diffPaths($snapB, $snapA);
        $this->assertNotSame([], $changed, 'the effect exists (if this fails, it is gone: update the design note)');
        foreach ($changed as $path) {
            $this->assertStringStartsWith('/storage/stat_state/', $path);
        }
        $strip = function (array $p): array {
            foreach ($p['days'] as &$d) {
                unset($d['snapshot'], $d['digest'], $d['prev_head'], $d['head']);
            }

            return $p;
        };
        $this->assertSame(array_column($plainB['days'], 'day'), array_column($plainA['days'], 'day'));
        $this->assertSame(['/integrity/head', '/attestation', '/signature'], self::diffPaths($strip($plainB), $strip($plainA)),
            'beside the snapshot only the digests that cover it change');
    }

    public function testAnExportJustBeforeTheLicenceReportLeavesEverythingToIt()
    {
        $this->openDays();
        $this->daily = fn(string $plain) => [503, ''];
        $this->closeThrough(self::D1, self::D1);
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' =>
            Sql::dayStart(self::D1) + 86400 + 2 * 86400 + 7200]));
        $due = Checkin::dueAt($this->c, Checkin::state($this->c), time());
        $this->assertGreaterThan(Sql::dayStart(self::D1) + 86400 + 2 * 86400 + 3600, $due);
        $this->bucket([], self::D3, 20, 50);
        $staged = $this->rows('stat_bucket');
        $next = Sql::state($this->c, Lease::NEXT_AT);
        $checkin = Sql::state($this->c, Checkin::STATE);
        $this->assertSame(0, $this->export($due - 1));
        $out = Artisan::output();
        $this->assertStringContainsString('A licence report or day close is due within 10 minutes; export again after ' .
            'it.', $out);
        $f = json_decode(file_get_contents($this->dir . '/e-' . ($due - 1) . '.json'), true);
        $this->assertSame('busy', $f['summary']['open_missing']);
        $this->assertSame([self::D1], array_column($f['closed']['days'], 'day'));
        // nothing folded, the next rollup and the licence report keep their times, no interim seq taken
        $this->assertSame($staged, $this->rows('stat_bucket'));
        $this->assertSame($next, Sql::state($this->c, Lease::NEXT_AT));
        $this->assertSame($checkin, Sql::state($this->c, Checkin::STATE));
        $this->assertArrayNotHasKey('seq', Interim::state($this->c));
        // and it is sent when due
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain)];
        $before = count($this->got('daily'));
        $this->runAt($due);
        $this->assertCount($before + 1, $this->got('daily'));
    }

    public function testAnExportJustAfterTheLicenceReportWasDueLeavesItToTheNextScheduledRun()
    {
        $this->openDays();
        $this->daily = fn(string $plain) => [503, ''];
        $this->closeThrough(self::D1, self::D1);
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' =>
            Sql::dayStart(self::D1) + 86400 + 2 * 86400 + 7200]));
        $due = Checkin::dueAt($this->c, Checkin::state($this->c), time());
        $this->bucket([], self::D3, 20, 50);
        $staged = $this->rows('stat_bucket');
        $next = Sql::state($this->c, Lease::NEXT_AT);
        $checkin = Sql::state($this->c, Checkin::STATE);
        $gen = $this->c->table('stat_state')->where('name', Lease::NAME)->value('lease_gen');
        // overdue by 1 s, before the next scheduled run: no fold, no lease, no seq; the open days are left out
        $this->assertSame(0, $this->export($due + 1));
        $this->assertStringContainsString('A licence report or day close is due now and runs with the next ' .
            'scheduled rollup; export again in 10 minutes.', Artisan::output());
        $f = json_decode(file_get_contents($this->dir . '/e-' . ($due + 1) . '.json'), true);
        $this->assertSame('busy', $f['summary']['open_missing']);
        $this->assertSame([self::D1], array_column($f['closed']['days'], 'day'));
        $this->assertSame($staged, $this->rows('stat_bucket'));
        $this->assertSame($next, Sql::state($this->c, Lease::NEXT_AT));
        $this->assertSame($checkin, Sql::state($this->c, Checkin::STATE));
        $this->assertSame($gen, $this->c->table('stat_state')->where('name', Lease::NAME)->value('lease_gen'),
            'the rollup lease was not taken');
        $this->assertArrayNotHasKey('seq', Interim::state($this->c));
        // the scheduled run right after it sends the licence report
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain)];
        $before = count($this->got('daily'));
        $this->runAt($due + 240);
        $this->assertCount($before + 1, $this->got('daily'));
    }

    public function testALicenceReportLongOverdueDoesNotHoldTheExportBack()
    {
        $this->openDays();
        $this->daily = fn(string $plain) => [503, ''];
        $this->closeThrough(self::D1, self::D1);
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' =>
            Sql::dayStart(self::D1) + 86400 + 2 * 86400 + 7200]));
        $due = Checkin::dueAt($this->c, Checkin::state($this->c), time());
        $this->bucket([], self::D3, 20, 50);
        // no scheduler and no network: the report stays due; after EXPORT_OVERDUE the export goes ahead as usual
        $at = $due + Interim::EXPORT_OVERDUE + 1;
        $this->assertFalse(Interim::overdue($this->c, null, $at));
        $this->assertTrue(Interim::overdue($this->c, null, $due));
        $this->assertSame(0, $this->export($at), Artisan::output());
        $f = json_decode(file_get_contents($this->dir . '/e-' . $at . '.json'), true);
        $this->assertNull($f['summary']['open_missing']);
        $this->assertNotNull($f['open']);
    }

    public function testTheTotalsAreReadWithoutTheLease()
    {
        $t = $this->openDays();
        $ran = null;
        Interim::$beforeTotals = function () use (&$ran, $t) {
            if ($ran === null) {
                // another rollup while the export reads the totals: it gets the lease
                $ran = Rollup::maybeRun(Budget::unlimited(), ['now' => $t, 'force' => true, 'fold_only' => true,
                    'lock_required' => false]);
            }
        };
        $this->assertSame(0, $this->export($t));
        $this->assertNotNull($ran);
        $f = json_decode(file_get_contents($this->dir . '/e-' . $t . '.json'), true);
        // read again after the other run, with every row once
        $this->assertSame([self::D3, self::D2, self::D1], array_column($f['open']['days'], 'day'));
        $this->assertSame(1, $f['open']['seq']);
        $plain = Interim::build($this->c, $t, null, true)['doc'];
        $this->assertSame(Canonical::encode(array_column($plain['days'], 'totals')),
            Canonical::encode(array_column($f['open']['days'], 'totals')));
        $this->assertSame(0, $this->rows('stat_bucket'));
    }
}
