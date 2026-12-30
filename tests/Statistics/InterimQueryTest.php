<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\DB;

/**
 * The totals of the interim report come from aggregate queries: the database groups, PHP classifies once per
 * service, and the figures equal those of the local reads (Report::dayRows()), which load every row.
 */
class InterimQueryTest extends InterimTestCase
{
    /** Many distinct rows on the open days: services, statuses, apps, hours, staged and folded. */
    private function manyRows(int $per = 40, int $hourShift = 0): void
    {
        $services = [[5, 'db', 'mysql'], [7, 'pg', 'pgsql'], [1, 'system', 'system'], [6, 'files', 'local_file'],
            [9, 'sysmcp', 'system_mcp']];
        foreach ([self::D1, self::D2, self::D3] as $day) {
            for ($i = 0; $i < $per; $i++) {
                [$sid, $name, $type] = $services[$i % count($services)];
                $this->bucket(['service_id' => $sid, 'service_name' => $name, 'service_type' => $type,
                    'status' => [200, 201, 404, 500, 401][$i % 5], 'app_id' => $i % 6, 'admin' => $i % 7 === 0 ? 1 : 0,
                    'cache_hit' => $i % 3 === 0 ? 1 : 0, 'channel' => $type === 'system_mcp' ? 'mcp' : 'api',
                    'mcp_method' => $type === 'system_mcp' ? 'tools/call' : '', 'tool' => 'tool' . ($i % 4),
                    'kind' => ['e', 'e', 'e', 'e', 'i', 'x'][$i % 6], 'origin' => $i % 9 === 0 ? 'scheduler' : 'ext'],
                    $day, ($i + $hourShift) % 24, 1 + $i, ['n' => 1 + $i % 4, 'units' => 2 + $i % 3]);
            }
        }
    }

    private function oracle(int $day): array
    {
        $rows = Report::dayRows($this->c, $day, $day)[$day];
        $views = ['requests', 'requests_incl_admin_ui', 'requests_uncached', 'calls', 'calls_uncached',
            'mcp_tool_calls', 'system_mcp_tool_calls', 'ai_gw', 'failed', 'internal', 'scripts', 'console', 'entries',
            'unique_apis'];
        $t = Report::totals($rows, $views);
        $hours = array_fill(0, 24, 0);
        foreach ($rows as $r) {
            $hours[$r['hour']] += Report::amount('requests', $r);
        }

        return [$t, $hours];
    }

    public function testTheTotalsAreThoseOfTheLocalReads()
    {
        $this->manyRows();
        // part of it folded into hourly rows, the rest still staged
        $t = Sql::dayStart(self::D3) + 20 * 3600;
        $lease = $this->lease($t);
        \DreamFactory\Core\Statistics\Rollup::foldBatch($lease, $t, 50);
        $lease->release($t);
        $this->assertGreaterThan(0, $this->rows('stat_hour'));
        $this->assertGreaterThan(0, $this->rows('stat_bucket'));
        $b = Interim::build($this->c, $t);
        foreach ($b['doc']['days'] as $d) {
            [$totals, $hours] = $this->oracle($d['day']);
            foreach ($totals as $v => $n) {
                $this->assertSame($n, $d['totals'][$v], $d['day'] . ' ' . $v);
            }
            $this->assertSame($hours, $d['request_hours'], (string)$d['day']);
        }
        $this->assertGreaterThan(0, $b['doc']['days'][0]['totals']['system_mcp_tool_calls']);
        $this->assertGreaterThan(0, $b['doc']['days'][0]['totals']['requests_uncached']);
    }

    public function testTheDatabaseGroupsTheRows()
    {
        $t = Sql::dayStart(self::D3) + 20 * 3600;
        $sql = [];
        DB::connection(Sql::$fixed)->listen(function ($q) use (&$sql) {
            $sql[] = $q->sql;
        });
        $this->manyRows(10);
        \DreamFactory\Core\Statistics\Keys::installPublicKey($this->c);   // made at the first report
        $sql = [];
        $this->assertNotNull(Interim::build($this->c, $t)['doc']);
        $few = $sql;
        $this->manyRows(300, 7);
        $sql = [];
        $this->assertNotNull(Interim::build($this->c, $t)['doc']);
        // the same statements whatever the number of rows; the rows are read grouped only
        $this->assertSame($few, $sql);
        foreach ($sql as $s) {
            if (preg_match('/from "stat_(hour|bucket)"/', $s) && preg_match('/^select \* /i', $s)) {
                $this->fail('rows read one by one: ' . $s);
            }
        }
        $grouped = array_filter($sql, fn($s) => stripos($s, 'group by') !== false && stripos($s, 'sum(') !== false);
        $this->assertCount(2, $grouped);
    }

    public function testAboveTheGroupCapTheHoursAreLeftOutAndAboveItAgainNothingIsBuilt()
    {
        // the same requests in two hours each
        $this->manyRows();
        $this->manyRows(40, 5);
        $t = Sql::dayStart(self::D3) + 20 * 3600;
        $withHours = Interim::build($this->c, $t)['doc'];
        // fewer groups allowed than there are with the hour, more than without
        $by = 'day, kind, channel, origin, service_id, service_type, status, stop, app_id, admin, mcp_method, ' .
            'cache_hit';
        $byDay = (int)DB::connection(Sql::$fixed)
            ->selectOne("SELECT COUNT(*) AS c FROM (SELECT $by FROM stat_bucket GROUP BY $by) g")->c;
        Interim::$groupCap = $byDay;
        $doc = Interim::build($this->c, $t, null, true)['doc'];
        $this->assertSame('omitted', $doc['coverage']['hours']);
        foreach ($doc['days'] as $i => $d) {
            $this->assertNull($d['request_hours']);
            $this->assertSame($withHours['days'][$i]['totals'], $d['totals']);
        }
        Interim::$groupCap = $byDay - 1;
        $this->expectException(\DreamFactory\Core\Statistics\CheckinError::class);
        $this->expectExceptionMessage('too_large');
        Interim::build($this->c, $t, null, true);
    }

    public function testWithoutTheNameSaltTheTotalsStillGoAndSayWhyNoDayCloses()
    {
        $this->manyRows(10);
        $t = Sql::dayStart(self::D3) + 20 * 3600;
        $this->c->table('stat_state')->where('name', 'name_salt')->delete();
        $doc = Interim::build($this->c, $t)['doc'];
        $this->assertSame('name_salt_missing', $doc['coverage']['close']);
        $this->assertNull($doc['site']);
        $this->assertSame(['other' => 0], $doc['days'][0]['nodes']);
        [$totals] = $this->oracle(self::D3);
        $this->assertSame($totals['requests'], $doc['days'][0]['totals']['requests']);
    }
}
