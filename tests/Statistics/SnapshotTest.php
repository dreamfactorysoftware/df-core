<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\DayCloser;
use DreamFactory\Core\Statistics\DayFacts;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;

class SnapshotTest extends StatsDbTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        // service 5 (mysql) and 7 (pgsql) reach the same kind of target; 11 shares 5's target
        $this->c->table('service')->insert(['id' => 11, 'name' => 'hidden_db_name', 'type' => 'mysql']);
        $this->c->table('service')->insert(['id' => 12, 'name' => 'bucket', 'type' => 'aws_s3']);
        $this->c->table('service')->insert(['id' => 13, 'name' => 'builtin_db', 'type' => 'sqlite']);
        $this->c->table('service')->insert(['id' => 14, 'name' => 'oai', 'type' => 'openai']);
        $this->c->table('service')->insert(['id' => 15, 'name' => 'mine', 'type' => 'hidden_type']);
        Snapshot::$configs = fn(int $id) => [
            5  => ['host' => 'db.acme.example', 'database' => 'sales'],
            11 => ['host' => 'DB.acme.example.', 'port' => 3306, 'database' => 'sales'],
            7  => ['host' => '{pg_host}', 'database' => 'crm'],
            12 => ['container' => 'acme-reports'],
            13 => ['database' => 'db.sqlite'],
            6  => ['container' => 'app'],
        ][$id] ?? null;
        $this->c->table('stat_state')->where('name', 'first_day')->update(['value' => '20261201']);
    }

    public function tearDown(): void
    {
        Snapshot::reset();
        parent::tearDown();
    }

    public function testTheEditionReadsTheLicenceKeyThroughTheApplicationConfiguration()
    {
        $prev = getenv('DF_LICENSE_KEY');
        try {
            putenv('DF_LICENSE_KEY=from-the-environment');
            // as with a cached configuration: the configured key counts, whatever the environment says
            config(['app.license_key' => ' configured-key ']);
            $this->assertSame(hash('sha256', 'configured-key'), Snapshot::edition()['license_key_sha256']);
            // false (DF_LICENSE_KEY unset when the configuration was read) and absent: the environment
            config(['app.license_key' => false]);
            $this->assertSame(hash('sha256', 'from-the-environment'), Snapshot::edition()['license_key_sha256']);
            config(['app.license_key' => null]);
            $this->assertSame(hash('sha256', 'from-the-environment'), Snapshot::edition()['license_key_sha256']);
            putenv('DF_LICENSE_KEY');
            $this->assertNull(Snapshot::edition()['license_key_sha256']);
            config(['app.license_key' => 'unknown']);
            $this->assertNull(Snapshot::edition()['license_key_sha256']);
        } finally {
            $prev === false ? putenv('DF_LICENSE_KEY') : putenv('DF_LICENSE_KEY=' . $prev);
        }
    }

    public function testInventoryIsTakenOncePerDayWithoutNames()
    {
        $now = Sql::dayStart(20261201) + 3600;
        $this->assertTrue(Snapshot::takeIfMissing($this->lease($now), $now));
        $this->assertFalse(Snapshot::takeIfMissing($this->lease($now + 200), $now + 200));
        $row = (array)$this->c->table('stat_snapshot')->where('day', 20261201)->first();
        $this->assertSame(hash('sha256', $row['doc']), $row['digest']);
        $doc = json_decode($row['doc'], true);
        $this->assertSame($row['doc'], Canonical::encode($doc));
        $this->assertSame('unspecified', $doc['environment']);
        $this->assertSame(12, $doc['services']['total']);
        // connectors: 5 and 11 share a target, 7 has an unresolved lookup, 12 is a bucket, 13 the built-in database
        $this->assertSame(5, $doc['connectors']['total']);
        $this->assertSame(2, $doc['connectors']['distinct']);
        $this->assertSame(1, $doc['connectors']['unresolved']);
        $this->assertSame(1, $doc['connectors']['builtin']);
        // tables of packages that are not installed give null, not an error
        $this->assertNull($doc['users']);
        $this->assertNull($doc['scheduler']);
        $this->assertNull($doc['masking']);
        $this->assertSame(5, $doc['apps']['total']);
        $this->assertSame(3, $doc['apps']['builtin']);
        $this->assertArrayHasKey('stat_hour', $doc['storage']);
        $this->assertSame(['openai' => 1], $doc['ai']['services_by_type']);
        // no names in the export form
        foreach (['hidden_db_name', 'hidden_type', 'acme', 'orders_portal', 'builtin_db'] as $needle) {
            $this->assertStringNotContainsString($needle, $row['doc'], $needle);
        }
        $this->assertMatchesRegularExpression('/"type_x":"custom:[0-9a-f]{8}"/', $row['doc']);
    }

    public function testEnvironmentIsCombinedOverTheNodesOfTheLastDay()
    {
        $now = Sql::dayStart(20261201) + 3600;
        $node = function (int $id, string $declared, int $lastSeen) {
            $this->c->table('stat_node')->insert(['id' => $id, 'node_key' => sprintf('%016x', $id),
                'hostname' => 'web-' . $id . '.acme-bank.example', 'last_seen' => $lastSeen,
                'env' => json_encode(['v' => 1, 'declared' => $declared, 'alias' => '', 'app_env' => 'production',
                    'debug' => 0, 'url' => 'prod', 'url_h' => '0123456789abcdef', 'host' => 'named', 'ns' => 'none',
                    'ns_h' => '', 'db_name' => 'named', 'db_host' => 'internal', 'platform' => 'kubernetes',
                    'site' => 'aaaaaaaaaaaaaaaa', 'site_prev' => '', 'site_at' => 0, 'extra' => ['x']])]);
        };
        $node(1, 'production', $now - 100);
        $node(2, 'non-production', $now - 200);
        $node(3, 'non-production', $now - 3 * 86400);   // not seen in the last 24 hours
        $this->setConfig(['df.stats.environment' => 'unspecified']);
        Sql::setState($this->c, 'node_n:' . Sql::day($now), json_encode(['1' => 100, '2' => 30]));
        $this->assertSame('mixed', Snapshot::environment($this->c, $now));
        Sql::setState($this->c, 'node_n:' . Sql::day($now), json_encode(['1' => 100, '2' => 5]));
        $this->assertSame('production', Snapshot::environment($this->c, $now));

        $this->assertTrue(Snapshot::takeIfMissing($this->lease($now), $now));
        $doc = json_decode((string)$this->c->table('stat_snapshot')->where('day', 20261201)->value('doc'), true);
        $this->assertSame('production', $doc['environment']);
        $envs = array_column($doc['nodes'], 'env');
        $this->assertCount(2, $envs);
        $this->assertSame(['alias', 'app_env', 'db_host', 'db_name', 'debug', 'declared', 'host', 'ns', 'platform',
            'url'], array_keys($envs[0]));
        $this->assertStringNotContainsString('acme', json_encode($doc['nodes']));
        $this->assertStringNotContainsString('0123456789abcdef', json_encode($doc['nodes']));
    }

    public function testRollupTakesTheSnapshotAndTheDayDigestCoversIt()
    {
        $t = Sql::dayStart(20261201) + 7200;
        $this->bucket([], 20261201, 2);
        Rollup::$dbNow = $t + 4 * 86400;
        Rollup::maybeRun(Budget::unlimited(), ['now' => $t, 'force' => true]);
        $this->assertSame(1, $this->rows('stat_snapshot', ['day' => 20261201]));
        Rollup::maybeRun(Budget::unlimited(), ['now' => $t + 4 * 86400, 'force' => true]);
        $chain = (array)$this->c->table('stat_chain')->where('day', 20261201)->first();
        $this->assertSame($this->c->table('stat_snapshot')->where('day', 20261201)->value('digest'),
            $chain['snapshot_digest']);
        // a day without a snapshot (no rollup that day) has none
        $this->assertSame('', (string)$this->c->table('stat_chain')->where('day', 20261202)->value('snapshot_digest'));
    }

    public function testDayFactsCountActiveConnectorsAndAiUsage()
    {
        $schema = $this->c->getSchemaBuilder();
        $schema->create('ai_usage_log', function ($t) {
            $t->bigIncrements('id');
            $t->integer('service_id');
            $t->string('model', 200);
            $t->integer('input_tokens')->default(0);
            $t->integer('output_tokens')->default(0);
            $t->string('status', 20)->default('success');
            $t->decimal('cost_usd', 10, 6)->default(0);
            $t->timestamp('created_at')->nullable();
        });
        $schema->create('ai_model_alias', function ($t) {
            $t->bigIncrements('id');
            $t->string('name', 128);
        });
        $this->c->table('ai_model_alias')->insert(['name' => 'acme-fast']);
        $at = '2026-12-01 10:00:00';
        foreach ([
                     ['gpt-4o', 10, 20, 'success', 0.0012], ['gpt-4o', 5, 5, 'error', 0.0001],
                     ['ft:gpt-4o:acme-bank:x', 1, 1, 'success', 0], ['acme-fast', 2, 2, 'success', 0],
                 ] as [$m, $in, $out, $st, $cost]) {
            $this->c->table('ai_usage_log')->insert(['service_id' => 14, 'model' => $m, 'input_tokens' => $in,
                'output_tokens' => $out, 'status' => $st, 'cost_usd' => $cost, 'created_at' => $at]);
        }
        $this->c->table('ai_usage_log')->insert(['service_id' => 14, 'model' => 'gpt-4o', 'created_at' =>
            '2026-12-02 00:00:00']);

        $day = 20261201;
        foreach ([5, 11, 7, 12, 13] as $sid) {
            $type = (string)$this->c->table('service')->where('id', $sid)->value('type');
            $this->bucket(['service_id' => $sid, 'service_type' => $type], $day, 3);
        }
        // a service deleted since: its target is unknown
        $this->bucket(['service_id' => 30, 'service_name' => 'gone', 'service_type' => 'mysql'], $day, 3);
        // a service with only rejected requests does not count
        $this->c->table('service')->insert(['id' => 16, 'name' => 'other', 'type' => 'pgsql']);
        Snapshot::$configs = fn(int $id) => [
            5 => ['host' => 'h1', 'database' => 'a'], 11 => ['host' => 'H1', 'database' => 'a'],
            7 => ['host' => '{x}', 'database' => 'b'], 12 => ['container' => 'c'], 13 => ['database' => 'db.sqlite'],
            16 => ['host' => 'h2', 'database' => 'z'],
        ][$id] ?? null;
        $this->bucket(['service_id' => 16, 'service_type' => 'pgsql', 'stop' => 'access', 'status' => 403], $day, 3);
        $t = Sql::dayStart($day) + 5 * 86400;
        Rollup::$dbNow = $t;
        Rollup::maybeRun(Budget::unlimited(), ['now' => $t, 'force' => true]);
        $facts = json_decode((string)$this->c->table('stat_chain')->where('day', $day)->value('day_facts'), true);
        $this->assertSame(2, $facts['active_connectors']);
        $this->assertSame(['active' => 2, 'builtin' => 1, 'env' => ['loopback' => 0, 'nonprod' => 0, 'other' => 2,
            'sample' => 0, 'unknown' => 2], 'unresolved' => 2], $facts['connectors']);
        $this->assertSame('unspecified', $facts['environment']);
        $ai = $facts['ai'];
        $this->assertCount(3, $ai);
        $byModel = array_column($ai, null, 'model');
        $this->assertEquals(['type' => 'openai', 'model' => 'gpt-4o', 'calls' => 2, 'input_tokens' => 15,
            'output_tokens' => 25, 'errors' => 1, 'cost_musd' => 1300], $byModel['gpt-4o']);
        foreach (array_keys($byModel) as $m) {
            $this->assertTrue($m === 'gpt-4o' || preg_match('/^m:[0-9a-f]{16}$/', $m) === 1, $m);
        }
        $this->assertStringNotContainsString('acme', json_encode($facts));
    }

    public function testMonthFiguresOnlyOnTheLastDay()
    {
        $this->c->table('stat_state')->where('name', 'first_day')->update(['value' => '20261130']);
        $this->bucket([], 20261129, 1);
        $this->bucket([], 20261130, 1);
        $this->bucket([], 20261201, 1);
        $t = Sql::dayStart(20261201) + 4 * 86400;
        Rollup::$dbNow = $t;
        Rollup::maybeRun(Budget::unlimited(), ['now' => $t, 'force' => true]);
        $f30 = json_decode((string)$this->c->table('stat_chain')->where('day', 20261130)->value('day_facts'), true);
        $f01 = json_decode((string)$this->c->table('stat_chain')->where('day', 20261201)->value('day_facts'), true);
        $this->assertIsArray($f30['month']);
        $this->assertNull($f01['month']);
        // 20261129 is before first_day: the first close moves first_day back to it and closes it as well
        $this->assertSame('20261129', Sql::state($this->c, 'first_day'));
        $this->assertSame(2, $f30['month']['requests']);
    }

    public function testClassesFollowTheTypeGroup()
    {
        $this->assertSame(['data', 'database'], Snapshot::classes('mysql'));
        $this->assertSame(['file', 'file_remote'], Snapshot::classes('aws_s3'));
        $this->assertSame(['file', 'other'], Snapshot::classes('local_file'));
        $this->assertSame(['ai', 'ai'], Snapshot::classes('openai'));
        $this->assertSame(['system', 'other'], Snapshot::classes('system'));
        $this->assertSame(['other', 'other'], Snapshot::classes('hidden_type'));
        $this->assertTrue(DayCloser::derive(['service_type' => 'oauth_github', 'service_id' => 1, 'app_id' => 0,
                'admin' => 0, 'tool' => ''], 'k', [])['is_system'] === 1);
        $this->assertSame(0, DayFacts::amount('requests', ['kind' => 'e', 'origin' => 'ext', 'stop' => 'service',
            'is_system' => 0, 'channel' => 'api', 'service_id' => 0, 'service_hash' => '', 'status' => 200, 'n' => 3]));
        // rows restored from the journal carry the service hash only
        $this->assertSame(3, DayFacts::amount('requests', ['kind' => 'e', 'origin' => 'ext', 'stop' => 'service',
            'is_system' => 0, 'channel' => 'api', 'service_id' => 0, 'service_hash' => 'ab', 'status' => 200, 'n' => 3]));
    }
}
