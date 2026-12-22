<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\DayFacts;
use DreamFactory\Core\Statistics\EnvFacts;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Sql;

/**
 * Day facts from the day's nodes: combined environment, facts.env, facts.nodes, facts.capacity, facts.traffic,
 * facts.hours and the connector classes.
 */
class DayEnvFactsTest extends StatsClosedTestCase
{
    public const DAY = 20261205;

    private const SITE_A = 'aaaaaaaaaaaaaaaa';
    private const SITE_B = 'bbbbbbbbbbbbbbbb';

    /** A node row with environment facts ($env merged over defaults; null = no facts). */
    private function node(int $id, ?array $env, array $cols = []): void
    {
        $doc = $env === null ? null : json_encode($env + ['v' => 1, 'at' => 1, 'declared' => 'unspecified',
                'alias' => '', 'app_env' => 'default', 'debug' => 0, 'url' => 'default', 'url_h' => '',
                'host' => 'opaque', 'ns' => 'none', 'ns_h' => '', 'db_name' => 'named', 'db_host' => 'internal',
                'platform' => 'docker', 'site' => self::SITE_A, 'site_prev' => '', 'site_at' => 0]);
        $this->c->table('stat_node')->insert($cols + ['id' => $id, 'node_key' => sprintf('%016x', $id),
                'hostname' => 'h' . $id, 'first_seen' => Sql::dayStart(self::DAY) - 30 * 86400,
                'last_seen' => Sql::dayStart(self::DAY) + 80000, 'cpu_count' => 4, 'env' => $doc]);
    }

    /** Entries per node for the day and node-hours ($hours: node id => list of hours). */
    private function activity(array $entries, array $hours = []): void
    {
        Sql::setState($this->c, 'node_n:' . self::DAY, json_encode(array_map('intval', $entries)));
        foreach ($hours as $id => $hs) {
            $this->c->table('stat_distinct')->insert(['day' => self::DAY, 'kind' => 'node', 'ref_id' => $id]);
            foreach ($hs as $h) {
                $this->c->table('stat_distinct')->insert(['day' => self::DAY, 'kind' => 'node_h',
                    'ref_id' => $id * 100 + $h]);
            }
        }
    }

    private function facts(): array
    {
        return DayFacts::compute($this->c, self::DAY, []);
    }

    public function testDeclarationsAreCombinedByEntries()
    {
        $this->node(1, ['declared' => 'production']);
        $this->node(2, ['declared' => 'production', 'alias' => 'dr']);
        $this->node(3, ['declared' => 'unspecified']);
        $this->node(4, null);
        $this->activity(['1' => 900, '2' => 50, '3' => 40, '4' => 10]);
        $f = $this->facts();
        $this->assertSame('production', $f['environment']);
        $this->assertSame(['production' => ['nodes' => 2, 'entries' => 950],
            'unknown' => ['nodes' => 1, 'entries' => 10], 'unspecified' => ['nodes' => 1, 'entries' => 40]],
            $f['env']['declared']);
        $this->assertSame(['dr' => 1], $f['env']['aliases']);
        $this->assertSame(0, $f['env']['mixed'], 'dr is production');
        $this->assertSame(1, $f['env']['partial']);
        $this->assertSame(['docker' => 3], $f['env']['classes']['platform']);

        // a non-production node with more than 10 % of the entries makes the day mixed
        $this->c->table('stat_node')->where('id', 3)->update(['env' => json_encode(['declared' => 'non-production'])]);
        Sql::setState($this->c, 'node_n:' . self::DAY, json_encode(['1' => 800, '3' => 200]));
        $f = $this->facts();
        $this->assertSame('mixed', $f['environment']);
        $this->assertSame(1, $f['env']['mixed']);
        $this->assertSame(0, $f['env']['partial']);
        // at 5 % it is not
        Sql::setState($this->c, 'node_n:' . self::DAY, json_encode(['1' => 950, '3' => 50]));
        $f = $this->facts();
        $this->assertSame('production', $f['environment']);
        $this->assertSame(1, $f['env']['mixed'], 'two declared values are still flagged');

        // no node facts at all: the closing node's declaration, as before
        $this->c->table('stat_node')->update(['env' => null]);
        $this->setConfig(['df.stats.environment' => 'non-production']);
        $this->assertSame('unspecified', $this->facts()['environment']);
        $this->c->table('stat_node')->delete();
        Sql::setState($this->c, 'node_n:' . self::DAY, '{}');
        $this->assertSame('non-production', $this->facts()['environment']);
    }

    public function testEnvironmentClassesAndHashesHoldNoNames()
    {
        $key = Keys::deriveNameKey((string)Sql::state($this->c, 'name_salt'));
        $u1 = Names::hash($key, 'url|api.acme-bank.example');
        $this->node(1, ['declared' => 'non-production', 'alias' => 'uat', 'url' => 'nonprod', 'url_h' => $u1,
            'ns' => 'nonprod', 'ns_h' => Names::hash($key, 'ns|acme-uat')]);
        $this->node(2, ['declared' => 'non-production', 'url' => 'nonprod', 'url_h' => $u1, 'host' => '']);
        $this->activity(['1' => 5, '2' => 5]);
        $env = $this->facts()['env'];
        $this->assertSame([$u1], $env['url_h']);
        $this->assertCount(1, $env['ns_h']);
        $this->assertSame(['opaque' => 1, 'unknown' => 1], $env['classes']['host']);
        $this->assertSame(['nonprod' => 2], $env['classes']['url']);
        $this->assertStringNotContainsString('acme', json_encode($env));
    }

    public function testKeyedNodeIdsMatchAcrossCopiesOnly()
    {
        $this->node(1, null);
        $this->node(2, null);
        $this->activity(['1' => 7, '2' => 3, 'other' => 2]);
        $f = $this->facts();
        $key = Keys::deriveNameKey((string)Sql::state($this->c, 'name_salt'));
        $n1 = Names::hash($key, 'node|' . sprintf('%016x', 1), 12);
        $this->assertSame(7, $f['nodes'][$n1]);
        $this->assertSame(2, $f['nodes']['other']);
        $this->assertSame(12, array_sum($f['nodes']));
        // a copy of the database (same salt) gives the same ids; another salt gives others
        $this->assertSame($f['nodes'], EnvFacts::keyedNodes(EnvFacts::nodeRows($this->c, [1, 2]),
            ['1' => 7, '2' => 3, 'other' => 2], $key));
        $other = EnvFacts::keyedNodes(EnvFacts::nodeRows($this->c, [1, 2]), ['1' => 7, '2' => 3],
            Keys::deriveNameKey(base64_encode(str_repeat("\x02", 32))));
        $this->assertEmpty(array_intersect_key($other, $f['nodes']));
        // top 200 plus other
        $many = [];
        $rows = [];
        for ($i = 1; $i <= 205; $i++) {
            $many[(string)$i] = 1000 - $i;
            $rows[$i] = ['node_key' => sprintf('%016x', $i)];
        }
        $k = EnvFacts::keyedNodes($rows, $many, $key);
        $this->assertCount(201, $k);
        $this->assertSame(array_sum($many), array_sum($k));
        $this->assertSame((1000 - 201) + (1000 - 202) + (1000 - 203) + (1000 - 204) + (1000 - 205), $k['other']);
    }

    public function testSiteSwitchContinuityAndGap()
    {
        $start = Sql::dayStart(self::DAY);
        $prev = ['sites' => [['site' => self::SITE_A, 'nodes' => 2]]];
        $this->c->table('stat_chain')->insert(['day' => self::DAY - 1, 'head' => str_repeat('0', 64),
            'day_facts' => json_encode(['env' => $prev])]);

        // same site: nothing
        $this->node(1, []);
        $this->activity(['1' => 5]);
        $env = $this->facts()['env'];
        $this->assertSame([[0, 0], [['site' => self::SITE_A, 'nodes' => 1]]],
            [[$env['site_switch'], $env['site_continuity']], $env['sites']]);

        // the database failed over under the running node: switch with continuity
        $this->c->table('stat_node')->where('id', 1)->update(['env' => json_encode(['declared' => 'production',
            'site' => self::SITE_B, 'site_prev' => self::SITE_A, 'site_at' => $start + 3600])]);
        $env = $this->facts()['env'];
        $this->assertSame([1, 1], [$env['site_switch'], $env['site_continuity']]);
        $this->assertCount(2, $env['sites'], 'the node wrote to both sites that day');
        $this->assertFalse(EnvFacts::copyNotice($env));

        // a node that changed after the day counts under its previous site
        $this->c->table('stat_node')->where('id', 1)->update(['env' => json_encode(['site' => self::SITE_B,
            'site_prev' => self::SITE_A, 'site_at' => $start + 90000])]);
        $this->assertSame(0, $this->facts()['env']['site_switch']);

        // a restored copy: new nodes on a new site, the old nodes last seen two days before
        $this->c->table('stat_node')->delete();
        $this->c->table('stat_distinct')->delete();
        $this->node(1, ['site' => self::SITE_A], ['last_seen' => $start - 2 * 86400]);
        $this->node(2, ['site' => self::SITE_B], ['first_seen' => $start + 7200, 'last_seen' => $start + 9000]);
        $this->node(3, ['site' => self::SITE_B], ['first_seen' => $start + 7300, 'last_seen' => $start + 9000]);
        $this->activity(['2' => 5, '3' => 5]);
        $env = $this->facts()['env'];
        $this->assertSame([1, 0, 2 * 86400 + 7200], [$env['site_switch'], $env['site_continuity'],
            $env['site_gap_s']]);
        $this->assertTrue(EnvFacts::copyNotice($env));

        // restored from a backup a month old
        $this->c->table('stat_node')->where('id', 1)->update(['last_seen' => $start - 30 * 86400]);
        $this->assertSame(30 * 86400 + 7200, $this->facts()['env']['site_gap_s']);

        // pods replaced during a short maintenance window: no continuity, but a gap of minutes
        $this->c->table('stat_node')->where('id', 1)->update(['last_seen' => $start + 7000]);
        $env = $this->facts()['env'];
        $this->assertSame([1, 0, 200], [$env['site_switch'], $env['site_continuity'], $env['site_gap_s']]);
        $this->assertFalse(EnvFacts::copyNotice($env));

        // an unknown site ('') is never a site
        $this->c->table('stat_node')->where('id', '>', 1)->update(['env' => json_encode(['site' => ''])]);
        $env = $this->facts()['env'];
        $this->assertSame([], $env['sites']);
        $this->assertSame(0, $env['site_switch']);
    }

    public function testCapacityCountsCpuHoursOnlyWithAQuota()
    {
        $this->node(1, null, ['cpu_quota' => 1.5, 'cpu_count' => 64]);
        $this->node(2, null, ['cpu_count' => 96]);
        $this->node(3, null, ['cpu_count' => 2]);
        $this->activity(['1' => 3, '2' => 3, '3' => 1], [1 => [0, 1, 2, 3], 2 => [0, 1], 3 => [1]]);
        $cap = $this->facts()['capacity'];
        $this->assertSame(['active_node_hours' => 7, 'cpu_hours' => '6.00', 'node_hours_no_quota' => 3,
            'no_quota_by_cpu_count' => ['2' => 1, '96' => 2], 'max_nodes_per_hour' => 3], $cap);
    }

    public function testTrafficAndHourProfile()
    {
        $this->bucket(['flags' => 5 << 8], self::DAY, 9, 1, ['n' => 4, 'units' => 4]);
        $this->bucket(['flags' => 3 << 8], self::DAY, 13, 2, ['n' => 6, 'units' => 6]);
        $this->closeThrough(self::DAY, self::DAY);
        $f = json_decode((string)$this->c->table('stat_chain')->where('day', self::DAY)->value('day_facts'), true);
        $this->assertSame(4, $f['hours'][9]);
        $this->assertSame(6, $f['hours'][13]);
        $this->assertSame(10, array_sum($f['hours']));
        $this->assertSame(['a3h0c0k0m0' => 6, 'a5h0c0k0m0' => 4], $f['traffic']['classes']);
        $this->assertSame(4, $f['traffic']['organic_hours'][9]);
        $this->assertSame(4, array_sum($f['traffic']['organic_hours']));
        $this->assertSame(10, array_sum($f['nodes']));
    }

    public function testAFailingPartIsNullAndTheDayCloses()
    {
        $this->stageDay(self::DAY);
        DayFacts::$beforePart = function (string $part) {
            if ($part === 'env') {
                throw new \RuntimeException('env part failed');
            }
        };
        $this->closeThrough(self::DAY, self::DAY);
        $f = json_decode((string)$this->c->table('stat_chain')->where('day', self::DAY)->value('day_facts'), true);
        $this->assertNotNull($f, 'the day closed');
        $this->assertArrayHasKey('env', $f);
        $this->assertNull($f['env']);
        $this->assertIsArray($f['nodes']);
        $this->assertSame('ok', \DreamFactory\Core\Statistics\Verifier::verify($this->c)['status']);
    }

    public function testConnectorClasses()
    {
        $cases = [
            'db|loopback:3306|sakila'                   => 'sample',
            'db|db.acme.example:5432|dellstore2'        => 'sample',
            'file|/data/chinook.sqlite'                 => 'sample',
            'db|10.0.0.5:1433|AdventureWorks2019'       => 'sample',
            'db|dev-db.acme.com:3306|orders'            => 'nonprod',
            'db|db1.acme.com:3306|orders_uat'           => 'nonprod',
            'mongo|m1:27017,m2-qa:27017|app'            => 'nonprod',
            'db|loopback:3306|orders'                   => 'loopback',
            'db|db1.acme-training.co.uk:3306|orders'    => 'other',
            'db|labsrv\\inst1|results'                  => 'other',
            'snowflake|acme-prod|analytics'             => 'other',
            'bucket|s3|acme-reports'                    => 'other',
        ];
        foreach ($cases as $canon => $class) {
            $this->assertSame($class, EnvFacts::connectorClass($canon), $canon);
        }
        $this->assertSame('unknown', EnvFacts::connectorClass(null));
    }
}
