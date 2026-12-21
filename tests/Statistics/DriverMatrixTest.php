<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';
require_once __DIR__ . '/CanonicalVectorTest.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The same checks on MySQL/MariaDB, PostgreSQL and SQL Server. Skipped unless DF_STATS_TEST_DB holds a JSON
 * connection configuration (driver, host, port, database, username, password) of a throwaway database: the test
 * drops and recreates the statistics tables there.
 */
class DriverMatrixTest extends StatsDbTestCase
{
    protected function connectionConfig(): array
    {
        $cfg = json_decode((string)getenv('DF_STATS_TEST_DB'), true);
        if (!is_array($cfg)) {
            $this->markTestSkipped('DF_STATS_TEST_DB is not set');
        }
        $cfg += ['prefix' => '', 'charset' => $cfg['driver'] === 'pgsql' ? 'utf8' : 'utf8mb4'];
        if ($cfg['driver'] === 'mysql') {
            $cfg += ['collation' => 'utf8mb4_unicode_ci'];
        }
        if ($cfg['driver'] === 'sqlsrv') {
            $cfg += ['trust_server_certificate' => true, 'encrypt' => 'yes'];
        }
        config(['database.connections.stat_other' => $cfg]);

        return $cfg;
    }

    protected function migrate(Connection $c): void
    {
        static $clean = false;
        if (!$clean) {
            $schema = $c->getSchemaBuilder();
            foreach (array_merge(Sql::TABLES, ['service', 'app']) as $t) {
                $schema->dropIfExists($t);
            }
            $clean = true;
        } else {
            foreach (Sql::TABLES as $t) {
                if ($t !== 'stat_state' && $c->getSchemaBuilder()->hasTable($t)) {
                    $c->table($t)->delete();
                }
            }
            if ($c->getSchemaBuilder()->hasTable('stat_state')) {
                $c->table('stat_state')->whereNotIn('name', ['lease:rollup', 'rollup:next_at', 'first_day', 'env_id',
                    'name_salt'])->delete();
                $c->table('stat_state')->where('name', Lease::NAME)->update(['lease_until' => 0]);
                $c->table('stat_state')->where('name', Lease::NEXT_AT)->update(['value' => '0']);
            }
        }
        parent::migrate($c);
    }

    public function tearDown(): void
    {
        DB::purge('stat_other');
        parent::tearDown();
    }

    public function testMigrationIsRepeatableAndTablesExist()
    {
        $this->migrate($this->c);
        foreach (Sql::TABLES as $t) {
            $this->assertTrue($this->c->getSchemaBuilder()->hasTable($t), $t);
        }
        // lease:rollup, rollup:next_at and schema:version from the install; env_id, name_salt and first_day from
        // the first rollup (StatsDbTestCase::setUp)
        $this->assertSame(6, $this->rows('stat_state'));
        $this->assertTrue(Sql::ready($this->c));
    }

    public function testHelpers()
    {
        $this->assertEqualsWithDelta(time(), Sql::dbEpoch($this->c), 120);
        Sql::setLockTimeout($this->c);
        $this->c->table('stat_distinct')->insert(['day' => 20261201, 'kind' => 'user', 'ref_id' => 5]);
        $rows = [];
        for ($i = 0; $i < 3000; $i++) {
            $rows[] = ['day' => 20261201, 'kind' => 'user', 'ref_id' => $i % 2500];
        }
        Sql::insertIgnore($this->c, 'stat_distinct', $rows, ['day', 'kind', 'ref_id']);
        $this->assertSame(2500, $this->rows('stat_distinct'));
        Sql::setState($this->c, 'x', 'y');
        Sql::addState($this->c, 'n', 2);
        Sql::addState($this->c, 'n', 3);
        $this->assertSame('5', Sql::state($this->c, 'n'));
    }

    public function testFlushOfASegmentWithFiveHundredDimensions()
    {
        $t = time() - 3600;
        $lines = '';
        for ($i = 0; $i < 500; $i++) {
            $lines .= $this->line(['ts' => $t, 'status' => 200 + ($i % 100), 'app_id' => 100 + intdiv($i, 100),
                                   'user_id' => $i + 1, 'trace8' => $i < 10 ? sprintf('%08x', $i) : '']);
        }
        $lines .= $this->line(['ts' => $t, 'kind' => 'i', 'origin' => 'mcp', 'trace8' => '00000001']);
        $lines .= $this->line(['ts' => $t, 'svc_id' => 0, 'svc_name' => 'nope', 'status' => 404, 'stop' => 'route']);
        $this->segment($t, $lines);
        $rep = Flusher::run();
        $this->assertNull($rep['stopped'], json_encode($rep));
        $this->assertSame(501, $this->rows('stat_bucket'));
        $this->assertSame(11, $this->rows('stat_hop'));
        $this->assertSame(500, $this->rows('stat_bucket_ids', ['kind' => 'user']));
        // a re-ingest of the same content is recognised
        $this->segment($t, $lines);
        $rep = Flusher::run();
        $this->assertSame(1, $rep['duplicates']);
        $this->assertSame(501, $this->rows('stat_bucket'));
    }

    public function testFoldOfSixThousandBuckets()
    {
        $day = Sql::day(time());
        $rows = [];
        for ($i = 0; $i < 6000; $i++) {
            $d = Dims::normalize(['kind' => 'e', 'channel' => 'api', 'origin' => 'ext', 'service_id' => 5,
                                  'status' => 200 + ($i % 300), 'app_id' => $i % 7, 'verb' => 'GET']);
            $rows[] = ['segment_id' => intdiv($i, 600) + 1, 'node_id' => 1, 'day' => $day, 'hour' => $i % 24] + $d +
                ['dims_key' => Dims::key($d), 'n' => 1, 'units' => 1, 'bytes' => 0, 'dur_ms' => 0, 'slow' => 0,
                 'n_err' => 0];
        }
        Sql::insert($this->c, 'stat_bucket', $rows);
        $lease = $this->lease();
        $total = 0;
        while (($n = Rollup::foldBatch($lease, time())) > 0) {
            $total += $n;
        }
        $this->assertSame(6000, $total);
        $this->assertSame(6000, $this->sum('stat_hour', 'n'));
        $this->assertSame(0, $this->rows('stat_bucket'));
        // again: read-add-upsert
        Sql::insert($this->c, 'stat_bucket', array_slice($rows, 0, 1500));
        while (Rollup::foldBatch($lease, time()) > 0) {
        }
        $this->assertSame(7500, $this->sum('stat_hour', 'n'));
    }

    public function testFenceAndLeaseContention()
    {
        $other = DB::connection('stat_other');
        $now = time();
        $a = Lease::acquire($this->c, $now);
        $this->assertNotNull($a);
        $this->assertNull(Lease::acquire($other, $now));
        for ($i = 0; $i < 3; $i++) {
            $a->fence($now);   // same second: fence_n keeps the update effective
        }
        $b = Lease::acquire($other, $now + Lease::TTL + 1);
        $this->assertNotNull($b);
        $this->expectException(\DreamFactory\Core\Statistics\LeaseLost::class);
        $a->fence($now + Lease::TTL + 2);
    }

    public function testHopReconciliation()
    {
        $old = time() - 3600;
        $seg = 0;
        $d = Dims::normalize(['kind' => 'e', 'channel' => 'mcp', 'origin' => 'ext', 'service_id' => 8]);
        $this->c->table('stat_hop')->insert(['segment_id' => ++$seg, 'node_id' => 1, 'trace8' => 'abcdef01',
                'role' => 'e', 'ts' => $old, 'day' => Sql::day($old), 'hour' => 1] + $d +
            ['dims_key' => Dims::key($d), 'n' => 1, 'units' => 1]);
        $i = Dims::normalize(['kind' => 'i', 'channel' => 'api', 'origin' => 'mcp', 'service_id' => 5]);
        $this->c->table('stat_hop')->insert(['segment_id' => ++$seg, 'node_id' => 1, 'trace8' => 'abcdef01',
                'role' => 'i', 'ts' => $old, 'day' => Sql::day($old), 'hour' => 1] + $i +
            ['dims_key' => Dims::key($i), 'n' => 80, 'units' => 80]);
        Rollup::reconcileHops($this->lease(), time());
        $this->assertSame(50, $this->sum('stat_hour', 'n', ['kind' => 'i']));
        $this->assertSame(30, $this->sum('stat_hour', 'n', ['kind' => 'e']));
        $this->assertSame(0, $this->rows('stat_hop'));
    }

    public function testSiteIdentityAndEnvironmentFacts()
    {
        $key = Keys::deriveNameKey((string)Sql::state($this->c, 'name_salt'));
        $driver = Sql::driver($this->c);
        $site = Names::siteIdentity($this->c, $key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $site);
        $this->assertSame($site, Names::siteIdentity(DB::connection('stat_other'), $key), 'another connection');
        [$server, $name, $instance] = Names::siteParts($this->c, $driver);
        $this->assertSame((string)$this->c->getDatabaseName(), $name);
        $mariadb = stripos((string)$this->c->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
        if ($driver === 'mysql' && !$mariadb) {
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $server);
        }
        if ($driver === 'pgsql') {
            $this->assertMatchesRegularExpression('/^\d+$/', $instance);
        }
        $this->assertSame('', Names::siteIdentity($this->c, null));
        $f = \DreamFactory\Core\Statistics\EnvFacts::compute($this->c, null, time());
        $this->assertSame($site, $f['site']);
        $this->assertNotSame('', $f['db_host']);
        // the refresh writes outside any transaction and leaves the connection usable
        $id = Flusher::nodeId($this->c, \DreamFactory\Core\Statistics\NodeIdentity::key(), time(), true, 0);
        \DreamFactory\Core\Statistics\EnvFacts::$web = false;
        $this->assertNotNull(\DreamFactory\Core\Statistics\NodeFiles::path('.probe'), 'node directory');
        $this->assertSame('written', \DreamFactory\Core\Statistics\EnvFacts::maybeRefresh($this->c, $id, time()));
        $this->assertSame($site, json_decode((string)$this->c->table('stat_node')->where('id', $id)->value('env'),
            true)['site']);
        $this->assertSame(0, $this->c->transactionLevel());
    }

    public function testVectorAndClose()
    {
        $v = json_decode(file_get_contents(__DIR__ . '/../fixtures/stats/day-vector-1.json'), true);
        Names::useTypes($v['types']);
        config(['app.key' => $v['app_key']]);
        Keys::reset();
        Sql::setState($this->c, 'name_salt', $v['name_salt']);
        Sql::setState($this->c, 'env_id', $v['env_id']);
        Sql::setState($this->c, 'first_day', (string)$v['day']);
        CanonicalVectorTest::loadVector($this->c, $v);
        $now = Sql::dayStart($v['day']) + 4 * 86400;
        Rollup::$dbNow = $now;
        $lease = $this->lease($now);
        $this->assertContains($v['day'], Rollup::closeDays($lease, Budget::unlimited(), $now));
        $rows = array_map(fn($r) => (array)$r, $this->c->table('stat_day')->where('day', $v['day'])->get()->all());
        $adj = array_map(fn($r) => (array)$r,
            $this->c->table('stat_adjust')->where('closed_in_day', $v['day'])->get()->all());
        foreach ($rows as $r) {
            $this->assertSame($r['dims_key'], Dims::key($r));
        }
        $this->assertSame($v['expected']['rows'], Canonical::rows($rows));
        $this->assertSame($v['expected']['adjust'], Canonical::adjustRows($adj));
        $doc = Canonical::dayDocument($v['env_id'], $v['day'], Canonical::rows($rows), Canonical::adjustRows($adj),
            null, $v['facts'], $v['quality']);
        $this->assertSame($v['expected']['digest'], Canonical::digest($doc));
        $chain = (array)$this->c->table('stat_chain')->where('day', $v['day'])->first();
        $doc = Canonical::dayDocument($v['env_id'], $v['day'], Canonical::rows($rows), Canonical::adjustRows($adj),
            null, json_decode($chain['day_facts'], true), json_decode($chain['quality'], true));
        $this->assertSame(trim($chain['digest']), Canonical::digest($doc));
        $this->assertSame($v['expected']['prev_head'], trim($chain['prev_head']));
        $this->assertSame(Sql::driver($this->c), json_decode($chain['quality'], true)['db_driver']);
        // prune and month/day facts queries run on this driver
        Rollup::prune($lease, $now);
        $this->assertSame(1, $this->rows('stat_chain', ['day' => $v['day']]));
    }

    public function testEndToEndRun()
    {
        $day = Sql::day(time() - 5 * 86400);
        Sql::setState($this->c, 'first_day', (string)$day);
        $t = Sql::dayStart($day) + 7200;
        $this->segment($t, $this->line(['ts' => $t, 'user_id' => 1]) . $this->line(['ts' => $t + 1, 'user_id' => 2]));
        Flusher::run();
        $rep = Rollup::maybeRun(null, ['force' => true]);
        $this->assertNull($rep['stopped'], json_encode($rep));
        $this->assertContains($day, $rep['closed']);
        $f = json_decode($this->c->table('stat_chain')->where('day', $day)->value('day_facts'), true);
        $this->assertSame(2, $f['sum']['requests']);
        $this->assertSame(2, $f['active_users']);
    }

    public function testNotesAboutRecordingAndFilesThatTurnUpAgain()
    {
        $t = time() - 7200;
        $line = $this->line(['ts' => $t]);
        // recorded in memory during a hold; the file turns up again after it was stored
        $name = gmdate('YmdHi', $t) . '-' . Recorder::PART_HOLD;
        $path = $this->mem() . '/' . $name . '.seg';
        file_put_contents($path, $raw = "#0123456789abcdef\n" . $line . $line);
        Recorder::startHold($this->mem(), 'slow', time() - 90);
        $this->assertSame(1, Flusher::run()['segments']);
        file_put_contents($path, $raw);
        $this->assertSame([0, 1], array_values(array_intersect_key(Flusher::run(), ['segments' => 1, 'duplicates' => 1])));
        // given up although it is stored: no gap; given up, and a copy turns up: not stored
        file_put_contents($path, $raw);
        $this->assertTrue(Standby::giveUp($path, 'backlog', $t));
        file_put_contents($path, $other = "#fedcba9876543210\n" . $line);
        $this->assertTrue(Standby::giveUp($path, 'backlog', $t));
        Recorder::endHold($this->mem());
        $this->assertGreaterThan(0, Flusher::run(null, ['force' => true])['notes']);
        file_put_contents($path, $other);
        $rep = Flusher::run(null, ['force' => true]);
        $this->assertSame([0, 1], [$rep['segments'], $rep['duplicates']]);
        $this->assertSame(2, $this->sum('stat_bucket', 'n'));
        Pauses::addRestart($this->c, Sql::day($t), 1, 40, time());
        [$r, $paused, $names] = Pauses::recording($this->c, Sql::day(time()));
        $this->assertSame(2, $r['backup']['n']);
        $this->assertSame('slow', $r['backup']['periods'][0]['reason']);
        $this->assertSame([1, 'backlog'], [$r['gaps'][0]['n'], $r['gaps'][0]['reason']]);
        $this->assertCount(1, $r['gaps']);
        $this->assertSame(['n' => 1, 's' => 40], $r['restarts']);
        $this->assertSame('record', $paused[0]['path']);
        $this->assertNotEmpty($names);
        $this->assertSame(0, Standby::lost($this->c, Sql::day(time()), time())[0]);
        $this->assertSame(1, Standby::lost($this->c, Sql::day(time()), time() + 1000)[0]);
    }
}
