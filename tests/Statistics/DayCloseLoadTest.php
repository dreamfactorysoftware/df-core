<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;

/**
 * Day close, journal comparison and reads stay light: no reads inside the close transaction, bounded memory.
 */
class DayCloseLoadTest extends StatsClosedTestCase
{
    public function testTheCloseTransactionOnlyWrites()
    {
        $this->stageDay(20261201);
        // the queries of each transaction on the statistics connection
        $txns = [];
        $cur = [];
        $this->c->listen(function (QueryExecuted $q) use (&$cur) {
            if ($this->c->transactionLevel() > 0) {
                $cur[] = $q->sql;
            }
        });
        $this->c->getEventDispatcher()->listen(TransactionCommitted::class, function () use (&$txns, &$cur) {
            $txns[] = $cur;
            $cur = [];
        });
        // connector lookups read DreamFactory's own tables (on its default connection): never inside the close
        $levels = [];
        $configs = Snapshot::$configs;
        Snapshot::$configs = function (int $id) use (&$levels, $configs) {
            $levels[] = $this->c->transactionLevel();

            return $configs($id);
        };
        $rep = $this->closeThrough(20261201, 20261201);
        $this->assertSame([20261201], $rep['closed']);
        $this->assertNotEmpty($levels);
        $this->assertSame([0], array_values(array_unique($levels)));
        $close = array_values(array_filter($txns, fn($t) => (bool)preg_grep('/^insert into "stat_chain"/', $t)));
        $this->assertCount(1, $close);
        $reads = preg_grep('/^\s*select/i', $close[0]);
        // the lease fence, the day's existence and the previous head only
        foreach ($reads as $sql) {
            $this->assertMatchesRegularExpression('/from "stat_(chain|state)"/', $sql);
        }
        $this->assertSame([], Verifier::verify($this->c)['problems']);
    }

    public function testJournalComparisonAfterACloseKeepsOnlyHeadsInMemory()
    {
        @mkdir($this->journalDir, 0775, true);
        // 20 journalled days with 1 MB lines (large daily documents)
        $big = str_repeat('x', 1048576);
        $fh = fopen($this->journalDir . '/journal-202611.jsonl', 'w');
        for ($d = 1; $d <= 20; $d++) {
            fwrite($fh, json_encode(['day' => 20261100 + $d, 'digest' => 'd', 'head' => 'h', 'mac' => 'm',
                    'doc' => ['pad' => $big]]) . "\n");
        }
        fclose($fh);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $base = memory_get_usage();
        $problems = Journal::compare($this->c, 20261101, 20261130);
        $this->assertLessThan(8 * 1048576, memory_get_peak_usage() - $base);
        $this->assertSame([], $problems);   // no chain rows: nothing to compare yet
        $this->assertCount(20, Journal::heads(20261101, 20261130));
    }

    public function testCloseComparesTheJournalOnlyNearTheClosedDays()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        // an unrelated damaged line far before: found by verify, not by every close
        file_put_contents($this->journalDir . '/journal-202611.jsonl',
            json_encode(['day' => 20261101, 'digest' => 'x', 'head' => 'y', 'mac' => 'z']) . "\n");
        $this->c->table('stat_chain')->insert(['day' => 20261101, 'digest' => 'a', 'head' => 'b', 'mac' => 'c']);
        $this->stageDay(20261210);
        $rep = $this->closeThrough(20261201, 20261210);
        $this->assertContains(20261210, $rep['closed']);
        $this->assertNotSame('mismatch', $rep['journal']);
        $this->assertNotSame([], Journal::compare($this->c, null, null));
    }

    public function testLateRowsWithoutTheNameSaltAreCountedAndFoldingGoesOn()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $this->c->table('stat_state')->where('name', 'name_salt')->delete();
        $this->bucket([], 20261201, 10, 99, ['n' => 4, 'units' => 4]);       // late row for the closed day
        $this->bucket([], Sql::day(time()), 10, 100, ['n' => 1, 'units' => 1]);
        $rep = Rollup::maybeRun(null, ['force' => true, 'ignore_backoff' => true]);
        $this->assertNull($rep['stopped']);
        $this->assertSame('name_salt_missing', $rep['day_close']);
        $this->assertSame('4', Sql::state($this->c, 'late_dropped'));
        $this->assertSame(0, $this->rows('stat_bucket'));
        $this->assertSame(0, $this->rows('stat_adjust'));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['day' => Sql::day(time())]));
    }

    public function testLongRangesAreReadAMonthAtATime()
    {
        $this->stageDay(20260101);
        $this->stageDay(20260215);
        $windows = [];
        $this->c->listen(function (QueryExecuted $q) use (&$windows) {
            if (str_contains($q->sql, '"stat_day"') && str_contains($q->sql, 'between')) {
                $windows[] = $q->bindings;
            }
        });
        $rows = Report::daily($this->c, 20260101, 20260301, 'requests');
        $days = array_values(array_unique(array_column($rows, 'day')));
        $this->assertSame([20260101, 20260215], $days);
        $this->assertCount(2, $windows);
        foreach ($windows as $b) {
            $this->assertLessThanOrEqual(Report::WINDOW_DAYS, Sql::dayStart((int)$b[1]) / 86400 -
                Sql::dayStart((int)$b[0]) / 86400 + 1);
        }
    }

    public function testVerifyReadsTheChainInPieces()
    {
        $day = 20250101;
        for ($i = 0; $i < 150; $i++) {
            $this->c->table('stat_chain')->insert(['day' => $day, 'digest' => str_repeat('d', 64),
                'head' => str_repeat('a', 64), 'prev_head' => str_repeat('b', 64), 'mac' => str_repeat('c', 64)]);
            $day = Sql::nextDay($day);
        }
        $this->assertSame(150, Verifier::verify($this->c, ['journal' => false])['days']);
    }
}
