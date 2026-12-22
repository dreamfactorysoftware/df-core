<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\DayCloser;
use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;

class RollupTest extends StatsDbTestCase
{
    private const DAY = 20261201;

    private int $hopSeg = 0;

    private function hop(string $trace, string $role, int $n, int $units, int $ts, array $dims = []): void
    {
        $d = Dims::normalize($dims + ['kind' => $role === 'e' ? 'e' : 'i', 'channel' => 'api',
                'origin' => $role === 'e' ? 'ext' : 'mcp', 'service_id' => 5, 'service_type' => 'mysql',
                'verb' => 'GET', 'status' => 200, 'stop' => 'service']);
        $this->c->table('stat_hop')->insert(['segment_id' => ++$this->hopSeg, 'node_id' => 1, 'trace8' => $trace, 'role' => $role,
                'ts' => $ts, 'day' => Sql::day($ts), 'hour' => (int)gmdate('G', $ts), 'parent_svc' => 8] + $d +
            ['dims_key' => Dims::key($d) . '', 'n' => $n, 'units' => $units]);
    }

    public function testFoldAddsBucketsToHourlyRows()
    {
        $this->bucket([], self::DAY, 10, 1, ['n' => 2, 'units' => 2, 'bytes' => 10]);
        $this->bucket([], self::DAY, 10, 2, ['n' => 3, 'units' => 3, 'bytes' => 5]);
        $this->bucket(['status' => 404], self::DAY, 11, 2);
        $lease = $this->lease();
        $this->assertSame(3, Rollup::foldBatch($lease, time()));
        $this->assertSame(0, $this->rows('stat_bucket'));
        $this->assertSame(2, $this->rows('stat_hour'));
        $h = (array)$this->c->table('stat_hour')->where('hour', 10)->first();
        $this->assertSame(5, (int)$h['n']);
        $this->assertSame(15, (int)$h['bytes']);
        $this->assertSame(Dims::key($h), $h['dims_key']);
        // a later bucket for the same key is added to the existing row
        $this->bucket([], self::DAY, 10, 3, ['n' => 1, 'units' => 1]);
        Rollup::foldBatch($lease, time());
        $this->assertSame(2, $this->rows('stat_hour'));
        $this->assertSame(6, (int)$this->c->table('stat_hour')->where('hour', 10)->value('n'));
        $this->assertSame(0, Rollup::foldBatch($lease, time()));
    }

    public function testBucketsOfAClosedDayBecomeAdjustments()
    {
        $this->c->table('stat_chain')->insert(['day' => self::DAY, 'head' => str_repeat('0', 64)]);
        $this->bucket([], self::DAY, 23, 1, ['n' => 4, 'units' => 4]);
        Rollup::foldBatch($this->lease(), time());
        $this->assertSame(0, $this->rows('stat_hour'));
        $a = (array)$this->c->table('stat_adjust')->first();
        $this->assertSame(self::DAY, (int)$a['day']);
        $this->assertSame(0, (int)$a['closed_in_day']);
        $this->assertSame('late', $a['reason']);
        $this->assertSame(4, (int)$a['n']);
        $this->assertSame('none', $a['app_class']);   // app 0
        $this->assertSame('database', $a['connector_class']);
        $this->assertSame(16, strlen($a['service_hash']));
    }

    public function testDistinctIdsMergeWithDuplicatesAcrossSegments()
    {
        $this->c->table('stat_distinct')->insert(['day' => self::DAY, 'kind' => 'user', 'ref_id' => 1]);
        foreach ([[1, 1], [1, 2], [2, 2], [2, 3], [3, 1]] as [$seg, $user]) {
            $this->c->table('stat_bucket_ids')->insert(['segment_id' => $seg, 'day' => self::DAY, 'kind' => 'user',
                                                        'ref_id' => $user]);
        }
        $this->bucket([], self::DAY, 1, 1);
        $this->bucket([], self::DAY, 1, 2);
        Rollup::foldBatch($this->lease(), time());
        $this->assertSame(3, $this->rows('stat_distinct'));
        // segment 3 has ids but no bucket rows in that batch: merged by the leftover pass
        $this->assertSame(1, $this->rows('stat_bucket_ids'));
        Rollup::mergeIds($this->lease(time() + 200), null, time() + 200);
        $this->assertSame(0, $this->rows('stat_bucket_ids'));
        $this->assertSame(3, $this->rows('stat_distinct'));
    }

    public function testAppAndRoleIdsBeyondTheDailyCapShareOneRow()
    {
        // app 7 gets its own row while fewer than 500 apps were seen that day
        $this->bucket(['app_id' => 7], self::DAY, 1, 1);
        $lease = $this->lease();
        Rollup::foldBatch($lease, time());
        $rows = [];
        for ($i = 1; $i <= Rollup::ID_CAP; $i++) {
            $rows[] = ['day' => self::DAY, 'kind' => 'app', 'ref_id' => 1000 + $i];
        }
        Sql::insert($this->c, 'stat_distinct', $rows);
        $this->bucket(['app_id' => 7], self::DAY, 2, 2);
        $this->bucket(['app_id' => 9001], self::DAY, 2, 2);
        $this->bucket(['app_id' => 9002], self::DAY, 2, 2);
        Rollup::foldBatch($lease, time());
        $this->assertSame(2, $this->rows('stat_hour', ['app_id' => 7]));
        $this->assertSame(0, $this->rows('stat_hour', ['app_id' => 9001]));
        $other = (array)$this->c->table('stat_hour')->where('app_id', -1)->first();
        $this->assertSame(2, (int)$other['n']);
        $this->assertSame(Dims::key($other), $other['dims_key']);
    }

    public function testToolsBeyondTheDailyCapBecomeOther()
    {
        $rows = [];
        for ($i = 0; $i < Rollup::TOOL_CAP; $i++) {
            $d = Dims::normalize(['kind' => 'e', 'channel' => 'mcp', 'service_id' => 8, 'tool' => 't' . $i]);
            $rows[] = ['day' => self::DAY, 'hour' => 0] + $d + ['dims_key' => Dims::key($d), 'n' => 1];
        }
        Sql::insert($this->c, 'stat_hour', $rows);
        $this->bucket(['channel' => 'mcp', 'service_id' => 8, 'tool' => 't3'], self::DAY, 1);
        $this->bucket(['channel' => 'mcp', 'service_id' => 8, 'tool' => 'new_tool'], self::DAY, 1);
        Rollup::foldBatch($this->lease(), time());
        $this->assertSame(1, $this->rows('stat_hour', ['tool' => 't3', 'hour' => 1]));
        $this->assertSame(1, $this->rows('stat_hour', ['tool' => Dims::TOOL_OTHER]));
        $this->assertSame(0, $this->rows('stat_hour', ['tool' => 'new_tool']));
    }

    public function testRowCapRaisesTheCollapseLevel()
    {
        $rows = [];
        for ($i = 0; $i < Rollup::ROW_CAP; $i++) {
            $rows[] = ['day' => self::DAY, 'hour' => $i % 24, 'dims_key' => md5((string)$i), 'n' => 1];
        }
        Sql::insert($this->c, 'stat_hour', $rows);
        $this->bucket(['app_id' => 4, 'role_id' => 3, 'status' => 204], self::DAY, 5, 1, ['n' => 2, 'units' => 2]);
        $this->bucket(['app_id' => 5, 'role_id' => 2, 'status' => 200], self::DAY, 5, 1, ['n' => 1, 'units' => 1]);
        $lease = $this->lease();
        Rollup::foldBatch($lease, time());
        $state = json_decode(Sql::state($this->c, 'collapse:' . self::DAY), true);
        $this->assertSame(1, $state['level']);
        $this->assertSame(2, $state['rows']);
        $row = (array)$this->c->table('stat_hour')->where('app_id', -1)->where('status', 204)->first();
        $this->assertSame(-1, (int)$row['role_id']);
        $this->assertSame(Dims::key($row), $row['dims_key']);
        // next batch: level 2 collapses exact statuses into classes
        $this->bucket(['app_id' => 4, 'role_id' => 3, 'status' => 204], self::DAY, 5, 2);
        $this->bucket(['app_id' => 4, 'role_id' => 3, 'status' => 201], self::DAY, 5, 2);
        Rollup::foldBatch($lease, time());
        $this->assertSame(2, json_decode(Sql::state($this->c, 'collapse:' . self::DAY), true)['level']);
        $c = (array)$this->c->table('stat_hour')->where('status', 200)->where('app_id', -1)->where('role_id', -1)
            ->first();
        $this->assertSame(3, (int)$c['n']);
        $this->assertSame(Dims::key($c), $c['dims_key']);
    }

    public function testHopReconciliationWithinTheAllowance()
    {
        $old = time() - 3600;
        $this->hop('aaaaaaaa', 'e', 1, 2, $old);
        for ($i = 0; $i < 30; $i++) {
            $this->hop('aaaaaaaa', 'i', 1, 1, $old + $i, ['verb' => $i % 2 ? 'GET' : 'POST']);
        }
        $this->assertSame(1, Rollup::reconcileHops($this->lease(), time()));
        $this->assertSame(0, $this->rows('stat_hop'));
        $this->assertSame(30, $this->sum('stat_hour', 'n', ['kind' => 'i', 'origin' => 'mcp']));
        $this->assertSame(0, $this->sum('stat_hour', 'n', ['kind' => 'e']));   // the entry is in its bucket already
    }

    public function testHopRowsBeyondTheAllowanceBecomeExternal()
    {
        $old = time() - 3600;
        $this->hop('bbbbbbbb', 'e', 1, 1, $old);
        $this->hop('bbbbbbbb', 'i', 60, 60, $old + 1, ['verb' => 'GET']);
        $this->hop('bbbbbbbb', 'i', 20, 20, $old + 2, ['verb' => 'POST']);
        Rollup::reconcileHops($this->lease(), time());
        $this->assertSame(50, $this->sum('stat_hour', 'n', ['kind' => 'i']));
        $this->assertSame(30, $this->sum('stat_hour', 'n', ['kind' => 'e', 'origin' => 'ext',
                                                            'flags' => LineFormat::HOP_ORPHAN]));
        $this->assertSame(10, $this->sum('stat_hour', 'n', ['kind' => 'e', 'verb' => 'GET']));
        $this->assertSame(20, $this->sum('stat_hour', 'n', ['kind' => 'e', 'verb' => 'POST']));
    }

    public function testHopRowsWithoutEntryAreExternalAndRecentTracesWait()
    {
        $old = time() - 3600;
        $this->hop('cccccccc', 'i', 3, 3, $old);
        $this->hop('dddddddd', 'i', 2, 2, time() - 60);   // newest row less than 15 minutes old
        Rollup::reconcileHops($this->lease(), time());
        $this->assertSame(3, $this->sum('stat_hour', 'n', ['kind' => 'e', 'flags' => LineFormat::HOP_ORPHAN]));
        $this->assertSame(0, $this->sum('stat_hour', 'n', ['kind' => 'i']));
        $this->assertSame(1, $this->rows('stat_hop'));
    }

    public function testATraceThatKeepsReceivingRowsIsStillReconciledAndDaysClose()
    {
        Sql::setState($this->c, 'first_day', (string)self::DAY);
        $start = Sql::dayStart(self::DAY) + 3600;
        $now = Sql::dayStart(self::DAY) + 86400 + 49 * 3600;
        // the same trace id gets entry and inner rows every 10 minutes, up to one minute ago
        $rows = 0;
        for ($t = $start; $t < $now; $t += 600) {
            $this->hop('eeeeeeee', 'e', 1, 1, $t);
            $this->hop('eeeeeeee', 'i', 2, 2, $t + 1);
            $rows += 2;
        }
        $this->hop('eeeeeeee', 'i', 1, 1, $now - 60);
        $lease = $this->lease($now);
        $this->assertSame(1, Rollup::reconcileHops($lease, $now));
        $this->assertSame(0, Rollup::reconcileHops($lease, $now));
        // only rows younger than 15 minutes are left
        $left = $this->c->table('stat_hop')->pluck('ts')->map(fn($v) => (int)$v)->all();
        $this->assertNotEmpty($left);
        foreach ($left as $ts) {
            $this->assertGreaterThanOrEqual($now - Rollup::HOP_WAIT, $ts);
        }
        $this->assertSame(0, $this->sum('stat_hour', 'n', ['flags' => LineFormat::HOP_ORPHAN]));
        $this->assertFalse(DayCloser::staged($this->c, self::DAY));
        Rollup::$dbNow = $now;
        $this->assertSame([self::DAY], Rollup::closeDays($lease, Budget::unlimited(), $now));
    }

    /** Node 1's sign of life with a hold from $h, ended at $e (0: still on), given at $t. */
    private function held(int $h, int $e, int $t): void
    {
        Sql::setState($this->c, Standby::BEAT . '1', json_encode(['t' => $t, 'b' => 0, 'c' => 0, 'h' => $h, 'e' => $e]),
            $t);
    }

    public function testTracesWaitWhileANodeRecordsThroughMemoryAndPairAfterwards()
    {
        $now = time();
        // since 30 minutes the node records through memory: an MCP call it kept there is stored, the request that made
        // it was written to the storage (it tried whether the storage was fast again) and waits there
        $this->held($now - 1800, 0, $now - 60);
        $this->hop('abababab', 'i', 2, 2, $now - 1700);
        $this->hop('cdcdcdcd', 'i', 1, 1, $now - 3600);   // from long before the hold: an orphan as before
        $lease = $this->lease($now);
        $this->assertSame(1, Rollup::reconcileHops($lease, $now));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['flags' => LineFormat::HOP_ORPHAN]));
        $this->assertSame(1, $this->rows('stat_hop'));
        // the hold ended 5 minutes ago and the storage gave the request: it still waits 15 minutes after the end
        $this->held($now - 1800, $now - 300, $now - 60);
        $this->hop('abababab', 'e', 1, 1, $now - 1690);
        $this->assertSame(0, Rollup::reconcileHops($lease, $now));
        $later = $now - 300 + Rollup::HOP_WAIT;
        $this->assertSame(1, Rollup::reconcileHops($this->lease($later), $later));
        $this->assertSame(0, $this->rows('stat_hop'));
        $this->assertSame(2, $this->sum('stat_hour', 'n', ['kind' => 'i', 'origin' => 'mcp']));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['flags' => LineFormat::HOP_ORPHAN]), 'only the old one');
    }

    public function testAHoldKeepsTracesWaitingAtMostTwoHours()
    {
        $now = time();
        $this->held($now - 3 * 3600, 0, $now - 60);
        $this->hop('efefefef', 'i', 1, 1, $now - Rollup::HOP_CEILING - 100);
        $this->hop('fefefefe', 'i', 1, 1, $now - Rollup::HOP_CEILING + 100);
        $lease = $this->lease($now);
        $this->assertSame(1, Rollup::reconcileHops($lease, $now));
        $this->assertSame(1, $this->sum('stat_hour', 'n', ['flags' => LineFormat::HOP_ORPHAN]));
        $this->assertSame(1, $this->rows('stat_hop'));
        // a node that has not given a sign of life for that long keeps nothing waiting
        $this->held($now - 1800, 0, $now - Rollup::HOP_CEILING - 1);
        $this->assertSame(1, Rollup::reconcileHops($lease, $now));
        $this->assertSame(0, $this->rows('stat_hop'));
    }

    public function testRecentRowsOfAYoungTraceStillWait()
    {
        $now = time();
        $this->hop('ffffffff', 'e', 1, 1, $now - 1800);
        $this->hop('ffffffff', 'i', 1, 1, $now - 1799);
        $this->hop('ffffffff', 'i', 1, 1, $now - 60);
        $this->assertSame(0, Rollup::reconcileHops($this->lease(), $now));
        $this->assertSame(3, $this->rows('stat_hop'));
    }

    public function testFirstCloseIncludesDaysWrittenBeforeTheMigration()
    {
        Sql::setState($this->c, 'first_day', (string)self::DAY);
        $before = Sql::day(Sql::dayStart(self::DAY) - 86400);
        $this->bucket([], $before, 22, 1, ['n' => 3, 'units' => 3]);
        $now = Sql::dayStart(self::DAY) + 86400 + 49 * 3600;
        Rollup::$dbNow = $now;
        $lease = $this->lease($now);
        Rollup::foldBatch($lease, $now);
        Rollup::mergeIds($lease, null, $now);
        $this->assertSame([$before, self::DAY], Rollup::closeDays($lease, Budget::unlimited(), $now));
        $this->assertSame((string)$before, Sql::state($this->c, 'first_day'));
        $this->assertSame(3, json_decode((string)$this->c->table('stat_chain')->where('day', $before)
            ->value('day_facts'), true)['sum']['requests']);
    }

    public function testDayClosesOnlyWhenDueAndNothingIsStaged()
    {
        Sql::setState($this->c, 'first_day', (string)self::DAY);
        $end = Sql::dayStart(self::DAY) + 86400;
        $this->bucket([], self::DAY, 3, 1, ['n' => 2, 'units' => 2]);
        $lease = $this->lease($end);
        Rollup::foldBatch($lease, $end);

        // 47 hours after the day ended: not yet
        Rollup::$dbNow = $end + 47 * 3600;
        $this->assertSame([], Rollup::closeDays($lease, Budget::unlimited(), $end + 47 * 3600));
        // PHP clock past, database clock behind: not yet
        Rollup::$dbNow = $end + 47 * 3600;
        $this->assertSame([], Rollup::closeDays($lease, Budget::unlimited(), $end + 49 * 3600));
        // staged rows for the day: not yet
        Rollup::$dbNow = $end + 49 * 3600;
        $this->bucket(['verb' => 'PUT'], self::DAY, 4, 2);
        $this->assertSame([], Rollup::closeDays($lease, Budget::unlimited(), $end + 49 * 3600));
        Rollup::foldBatch($lease, $end);
        $this->c->table('stat_bucket_ids')->insert(['segment_id' => 9, 'day' => self::DAY, 'kind' => 'user',
                                                    'ref_id' => 1]);
        $this->assertSame([], Rollup::closeDays($lease, Budget::unlimited(), $end + 49 * 3600));
        Rollup::mergeIds($lease, null, $end);
        $this->assertSame([self::DAY], Rollup::closeDays($lease, Budget::unlimited(), $end + 49 * 3600));
        $chain = (array)$this->c->table('stat_chain')->first();
        $this->assertSame(Canonical::genesis(Sql::state($this->c, 'env_id')), $chain['prev_head']);
        $this->assertSame(3, (int)$chain['entries']);
        $this->assertSame(2, $this->rows('stat_day'));
        $facts = json_decode($chain['day_facts'], true);
        $this->assertSame(3, $facts['sum']['requests']);
        $this->assertSame(1, $facts['active_users']);
        $this->assertSame(0, json_decode($chain['quality'], true)['no_data']);
        // closing again does nothing
        $this->assertSame([], Rollup::closeDays($lease, Budget::unlimited(), $end + 49 * 3600));
        $this->assertSame(1, $this->rows('stat_chain'));
    }

    public function testEmptyDaysCloseAsNoDataAndChainInOrder()
    {
        $first = 20261101;
        Sql::setState($this->c, 'first_day', (string)$first);
        $now = Sql::dayStart(20261105) + 3600;
        Rollup::$dbNow = $now;
        $lease = $this->lease($now);
        $closed = Rollup::closeDays($lease, Budget::unlimited(), $now);
        $this->assertSame([20261101, 20261102], $closed);
        $chain = $this->c->table('stat_chain')->orderBy('day')->get()->map(fn($r) => (array)$r)->all();
        $this->assertSame(1, json_decode($chain[0]['quality'], true)['no_data']);
        $this->assertSame($chain[0]['head'], $chain[1]['prev_head']);
        $this->assertSame(Canonical::head($chain[1]['prev_head'], $chain[1]['digest']), $chain[1]['head']);
    }

    public function testLateDataIsIncludedInTheNextClose()
    {
        Sql::setState($this->c, 'first_day', (string)self::DAY);
        $now = Sql::dayStart(self::DAY) + 3 * 86400 + 60;
        Rollup::$dbNow = $now + 86400;
        $lease = $this->lease($now);
        $this->assertSame([self::DAY], Rollup::closeDays($lease, Budget::unlimited(), $now));
        $this->bucket([], self::DAY, 22, 1, ['n' => 5, 'units' => 5]);   // arrives after the close
        Rollup::foldBatch($lease, $now);
        $this->assertSame(1, $this->rows('stat_adjust', ['closed_in_day' => 0]));
        $this->assertSame([Sql::nextDay(self::DAY)], Rollup::closeDays($lease, Budget::unlimited(), $now + 86400));
        $this->assertSame(1, $this->rows('stat_adjust', ['closed_in_day' => Sql::nextDay(self::DAY)]));
        $q = json_decode($this->c->table('stat_chain')->where('day', Sql::nextDay(self::DAY))->value('quality'), true);
        $this->assertSame(1, $q['late_rows']);
        $this->assertSame(0, $q['no_data']);
        // the original day's rows are unchanged
        $this->assertSame(0, $this->rows('stat_day', ['day' => self::DAY]));
    }

    public function testMonthFiguresOnTheLastDay()
    {
        $last = 20261130;
        Sql::setState($this->c, 'first_day', (string)20261129);
        foreach ([20261129 => [1, 2], 20261130 => [2, 3]] as $day => $users) {
            foreach ($users as $u) {
                $this->c->table('stat_distinct')->insert(['day' => $day, 'kind' => 'user', 'ref_id' => $u]);
            }
            $this->bucket([], $day, 1, $day, ['n' => 10, 'units' => 10]);
        }
        $now = Sql::dayStart(20261203) + 60;
        Rollup::$dbNow = $now;
        $lease = $this->lease($now);
        while (Rollup::foldBatch($lease, $now) > 0) {
        }
        $this->assertSame([20261129, 20261130], Rollup::closeDays($lease, Budget::unlimited(), $now));
        $f29 = json_decode($this->c->table('stat_chain')->where('day', 20261129)->value('day_facts'), true);
        $this->assertNull($f29['month']);
        $f = json_decode($this->c->table('stat_chain')->where('day', $last)->value('day_facts'), true);
        $this->assertSame(3, $f['month']['mau']);
        $this->assertSame(20, $f['month']['requests']);
        $this->assertSame(1, $f['month']['unique_apis_month']);
    }

    public function testPruneKeepsWhatClosesStillNeed()
    {
        $now = time();
        $old = Sql::day($now - 40 * 86400);
        $this->c->table('stat_hour')->insert(['day' => $old, 'hour' => 1, 'dims_key' => md5('a'), 'n' => 1]);
        $this->c->table('stat_segment')->insert(['node_id' => 1, 'name' => 'x', 'sha1' => str_repeat('0', 40),
                                                 'ingested_at' => $now - 15 * 86400]);
        $this->c->table('stat_segment')->insert(['node_id' => 1, 'name' => 'y', 'sha1' => str_repeat('0', 40),
                                                 'ingested_at' => $now - 86400]);
        Sql::setState($this->c, 'collapse:' . Sql::day($now - 70 * 86400), '{}');
        $lease = $this->lease($now);
        Rollup::prune($lease, $now);
        // the old day is not closed yet: its hourly rows stay
        $this->assertSame(1, $this->rows('stat_hour'));
        $this->assertSame(1, $this->rows('stat_segment'));
        $this->assertNull(Sql::state($this->c, 'collapse:' . Sql::day($now - 70 * 86400)));
        $this->c->table('stat_chain')->insert(['day' => $old]);
        Rollup::prune($lease, $now);
        $this->assertSame(0, $this->rows('stat_hour'));
    }

    public function testPruneStopsWhenTheBudgetIsSpentAndIsLeftToNonWebRuns()
    {
        $now = time();
        foreach (['x', 'y'] as $name) {
            $this->c->table('stat_segment')->insert(['node_id' => 1, 'name' => $name, 'sha1' => str_repeat('0', 40),
                                                     'ingested_at' => $now - 15 * 86400]);
        }
        $spent = new Budget(1);
        usleep(3000);
        $this->assertTrue($spent->spent());
        $this->assertSame(0, Rollup::prune($this->lease($now), $now, $spent));
        $this->assertSame(2, $this->rows('stat_segment'));
        $this->c->table('stat_state')->where('name', Lease::NAME)->update(['lease_until' => 0]);

        // a run started by a web worker after its response leaves pruning to the tick, the scheduler and commands
        $rep = Rollup::maybeRun(new Budget(2000), ['now' => $now, 'force' => true, 'inline' => true]);
        $this->assertSame(0, $rep['pruned']);
        $this->assertSame(2, $this->rows('stat_segment'));
        $rep = Rollup::maybeRun(new Budget(2000), ['now' => $now, 'force' => true]);
        $this->assertSame(2, $rep['pruned']);
        $this->assertSame(0, $this->rows('stat_segment'));
    }

    public function testMaybeRunHonoursTheScheduleAndReleasesTheLease()
    {
        $now = time();
        $this->bucket([], Sql::day($now), 1, 1);
        $rep = Rollup::maybeRun(null, ['now' => $now]);
        $this->assertSame(1, $rep['folded']);
        $this->assertNull($rep['stopped']);
        $this->assertSame((string)($now + Rollup::NEXT_IDLE), Sql::state($this->c, Lease::NEXT_AT));
        $this->assertSame(0, (int)$this->c->table('stat_state')->where('name', Lease::NAME)->value('lease_until'));
        $this->bucket([], Sql::day($now), 1, 2);
        $this->assertNull(Rollup::maybeRun(null, ['now' => $now + 10]));
        $this->assertNotNull(Rollup::maybeRun(null, ['now' => $now + 10, 'force' => true]));
        $this->assertSame(0, $this->rows('stat_bucket'));
    }

    public function testRequestPathCheckKeepsTheDueTimeInTheNodeDirectory()
    {
        $now = time();
        $hint = $this->dir . '/' . Rollup::NEXT_FILE;
        $this->bucket([], Sql::day($now), 1, 1);
        $rep = Rollup::maybeRun(null, ['now' => $now, 'hint_dir' => $this->dir]);
        $this->assertSame(1, $rep['folded']);
        $this->assertSame((string)($now + Rollup::NEXT_IDLE), file_get_contents($hint));

        // until then the check does not use the database
        $queries = 0;
        $this->c->listen(function () use (&$queries) {
            $queries++;
        });
        $this->bucket([], Sql::day($now), 1, 2);
        $queries = 0;
        $this->assertNull(Rollup::maybeRun(null, ['now' => $now + 10, 'hint_dir' => $this->dir]));
        $this->assertSame(0, $queries);
        $this->assertSame(1, $this->rows('stat_bucket'));

        // another runner moved the schedule: a stale hint only delays the check to the time it holds
        Sql::setState($this->c, Lease::NEXT_AT, (string)($now + 100), $now);
        file_put_contents($hint, (string)($now + 50));
        $this->assertNull(Rollup::maybeRun(null, ['now' => $now + 60, 'hint_dir' => $this->dir]));
        $this->assertSame((string)($now + 100), file_get_contents($hint));
        $this->assertNotNull(Rollup::maybeRun(null, ['now' => $now + 100, 'hint_dir' => $this->dir]));
        $this->assertSame(0, $this->rows('stat_bucket'));

        // a hint beyond the idle interval (clock change, edited file) is ignored; force ignores any hint
        file_put_contents($hint, (string)($now + 100 + 10 * Rollup::NEXT_IDLE));
        Sql::setState($this->c, Lease::NEXT_AT, (string)($now + 100), $now);
        $this->assertNotNull(Rollup::maybeRun(null, ['now' => $now + 150, 'hint_dir' => $this->dir]));
        $this->assertNotNull(Rollup::maybeRun(null, ['now' => $now + 160, 'hint_dir' => $this->dir, 'force' => true]));
    }

    public function testFoldOnlyRunIsBounded()
    {
        $now = time();
        for ($i = 0; $i < 5; $i++) {
            $this->bucket(['status' => 200 + $i], Sql::day($now), 1, 1);
        }
        $rep = Rollup::maybeRun(new Budget(1000, 0, 0, 3), ['now' => $now, 'fold_only' => true]);
        $this->assertSame(3, $rep['folded']);
        $this->assertSame(2, $this->rows('stat_bucket'));
        // backlog left: the next run is due soon
        $this->assertSame((string)($now + Rollup::NEXT_BUSY), Sql::state($this->c, Lease::NEXT_AT));
        $this->assertSame('2', Sql::state($this->c, 'backlog:' . Sql::day($now)));
    }

    public function testEndToEndFromSegmentFilesToAClosedDay()
    {
        $day = Sql::day(time() - 5 * 86400);
        Sql::setState($this->c, 'first_day', (string)$day);
        $t = Sql::dayStart($day) + 3600;
        $lines = '';
        for ($i = 0; $i < 10; $i++) {
            $lines .= $this->line(['ts' => $t + $i, 'status' => $i < 8 ? 200 : 500, 'user_id' => $i % 3 + 1]);
        }
        $lines .= $this->line(['ts' => $t, 'kind' => 'i', 'origin' => 'script', 'n' => 2, 'units' => 2]);
        $this->segment($t, $lines);
        Flusher::run(null, ['now' => time()]);
        Rollup::maybeRun(null, ['force' => true]);
        $chain = (array)$this->c->table('stat_chain')->where('day', $day)->first();
        $this->assertSame(10, (int)$chain['entries']);
        $f = json_decode($chain['day_facts'], true);
        $this->assertSame(10, $f['sum']['requests']);
        $this->assertSame(2, $f['sum']['failed']);
        $this->assertSame(2, $f['sum']['internal']);
        $this->assertSame(3, $f['active_users']);
        $this->assertSame(1, $f['nodes_seen']);
        $q = json_decode($chain['quality'], true);
        $this->assertSame(1, $q['nodes_seen']);
        $this->assertSame(['cli'], $q['sapis']);
        // recompute the digest from the stored rows
        $rows = array_map(fn($r) => (array)$r, $this->c->table('stat_day')->where('day', $day)->get()->all());
        $doc = Canonical::dayDocument(Sql::state($this->c, 'env_id'), $day, Canonical::rows($rows), [], null, $f, $q);
        $this->assertSame($chain['digest'], Canonical::digest($doc));
    }

    public function testDerivedColumnsPerGroup()
    {
        $k = 'k';
        $d = fn($type, $app = 0, $admin = 0) => DayCloser::derive(Dims::normalize(['service_type' => $type,
            'service_id' => 3, 'app_id' => $app, 'admin' => $admin]), $k, [1 => 'admin', 2 => 'api_docs']);
        $this->assertSame(['data', 0, 'database'], [$d('mysql')['service_class'], $d('mysql')['is_system'],
                                                    $d('mysql')['connector_class']]);
        $this->assertSame(['system', 1], [$d('system')['service_class'], $d('system')['is_system']]);
        $this->assertSame(['system', 1], [$d('user')['service_class'], $d('user')['is_system']]);
        $this->assertSame(['auth', 1], [$d('oauth_github')['service_class'], $d('oauth_github')['is_system']]);
        $this->assertSame(['mcp', 1], [$d('system_mcp')['service_class'], $d('system_mcp')['is_system']]);
        $this->assertSame(['ai', 0, 'ai'], [$d('openai')['service_class'], $d('openai')['is_system'],
                                            $d('openai')['connector_class']]);
        $this->assertSame(['file', 'other'], [$d('local_file')['service_class'], $d('local_file')['connector_class']]);
        $this->assertSame('file_remote', $d('aws_s3')['connector_class']);
        $this->assertSame('remote_api', $d('rws')['connector_class']);
        $this->assertSame(['script', 'script'], [$d('nodejs')['service_class'], $d('nodejs')['connector_class']]);
        $this->assertStringStartsWith('custom:', $d('private_type')['type_x']);
        $this->assertSame('mysql', $d('mysql')['type_x']);
        $this->assertSame('admin_ui', $d('mysql', 1, 1)['app_class']);
        $this->assertSame('builtin_key', $d('mysql', 1, 0)['app_class']);
        $this->assertSame('api_docs', $d('mysql', 2, 1)['app_class']);
        $this->assertSame('user_app', $d('mysql', 4, 1)['app_class']);
        $this->assertSame('user_app', $d('mysql', -1, 0)['app_class']);
        $this->assertSame('none', $d('mysql')['app_class']);
    }
}
