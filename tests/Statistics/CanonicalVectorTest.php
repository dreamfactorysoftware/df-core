<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\DayCloser;
use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;

/**
 * tests/fixtures/stats/day-vector-*.json were produced by a separate implementation of the canonical form; the PHP
 * code must reproduce every expected value, from plain arrays and through the database.
 */
class CanonicalVectorTest extends StatsDbTestCase
{
    private function vector(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../fixtures/stats/day-vector-1.json'), true);
    }

    public function testVectorFromArrays()
    {
        $v = $this->vector();
        Names::useTypes($v['types']);
        $nameKey = Keys::deriveNameKey($v['name_salt']);
        $apps = array_combine(array_map('intval', array_keys($v['builtin_apps'])), array_values($v['builtin_apps']));
        $keys = array_map(fn($r) => Dims::key($r), $v['hour_rows']);
        $this->assertSame($v['expected']['dims_keys'], $keys);

        $groups = [];
        foreach ($v['hour_rows'] as $r) {
            $k = Dims::key($r);
            $groups[$k] = isset($groups[$k]) ? Dims::add($groups[$k], $r) : Dims::normalize($r) + Dims::measures($r);
        }
        $rows = [];
        foreach ($groups as $g) {
            $rows[] = $g + DayCloser::derive($g, $nameKey, $apps);
        }
        $adjust = [];
        foreach ($v['adjust_rows'] as $r) {
            $adjust[] = ['day' => $r['day']] + Dims::normalize($r) + DayCloser::derive(Dims::normalize($r), $nameKey,
                    $apps) + Dims::measures($r);
        }
        $canon = Canonical::rows($rows);
        $canonAdjust = Canonical::adjustRows($adjust);
        $this->assertSame($v['expected']['rows'], $canon);
        $this->assertSame($v['expected']['adjust'], $canonAdjust);
        $doc = Canonical::dayDocument($v['env_id'], $v['day'], $canon, $canonAdjust, $v['snapshot_digest'],
            $v['facts'], $v['quality']);
        $digest = Canonical::digest($doc);
        $this->assertSame($v['expected']['digest'], $digest);
        $this->assertSame($v['expected']['prev_head'], Canonical::genesis($v['env_id']));
        $head = Canonical::head($v['expected']['prev_head'], $digest);
        $this->assertSame($v['expected']['head'], $head);
        $statKey = Keys::deriveStatKey(base64_decode(substr($v['app_key'], 7)));
        $this->assertSame($v['expected']['mac'], Canonical::mac($head, $statKey));
        $this->assertSame($v['expected']['service_hash_5'], Names::serviceHash($nameKey, 5));
        $this->assertSame($v['expected']['type_x_custom'], Names::typeX($nameKey, 'acme_private_type'));
    }

    public function testVectorThroughTheDatabase()
    {
        $v = $this->vector();
        Names::useTypes($v['types']);
        config(['app.key' => $v['app_key']]);
        Keys::reset();
        Sql::setState($this->c, 'name_salt', $v['name_salt']);
        Sql::setState($this->c, 'env_id', $v['env_id']);
        Sql::setState($this->c, 'first_day', (string)$v['day']);
        $this->loadVector($this->c, $v);

        $now = Sql::dayStart($v['day']) + 4 * 86400;
        Rollup::$dbNow = $now;
        $lease = $this->lease($now);
        $closed = Rollup::closeDays($lease, Budget::unlimited(), $now);
        $this->assertContains($v['day'], $closed);
        $dayRows = array_map(fn($r) => (array)$r, $this->c->table('stat_day')->where('day', $v['day'])->get()->all());
        $adjust = array_map(fn($r) => (array)$r,
            $this->c->table('stat_adjust')->where('closed_in_day', $v['day'])->get()->all());
        $canon = Canonical::rows($dayRows);
        $this->assertSame($v['expected']['rows'], $canon);
        $this->assertSame($v['expected']['adjust'], Canonical::adjustRows($adjust));
        foreach ($dayRows as $r) {
            $this->assertSame($r['dims_key'], Dims::key($r));
            $this->assertContains($r['dims_key'], $v['expected']['dims_keys']);
        }
        $doc = Canonical::dayDocument($v['env_id'], $v['day'], $canon, Canonical::adjustRows($adjust), null,
            $v['facts'], $v['quality']);
        $this->assertSame($v['expected']['digest'], Canonical::digest($doc));
        // the stored chain row verifies against its own stored facts and quality
        $chain = (array)$this->c->table('stat_chain')->where('day', $v['day'])->first();
        $doc = Canonical::dayDocument($v['env_id'], $v['day'], $canon, Canonical::adjustRows($adjust), null,
            json_decode($chain['day_facts'], true), json_decode($chain['quality'], true));
        $this->assertSame($chain['digest'], Canonical::digest($doc));
        $this->assertSame($v['expected']['prev_head'], $chain['prev_head']);
        $this->assertSame(Canonical::head($chain['prev_head'], $chain['digest']), $chain['head']);
        $this->assertSame(Canonical::mac($chain['head'], Keys::statKey()), $chain['mac']);
    }

    /** Hourly rows and pending adjustments of the vector, as the fold would have written them. */
    public static function loadVector($c, array $v): void
    {
        $nameKey = Keys::deriveNameKey($v['name_salt']);
        $apps = array_combine(array_map('intval', array_keys($v['builtin_apps'])), array_values($v['builtin_apps']));
        foreach ($v['hour_rows'] as $r) {
            $d = Dims::normalize($r);
            $c->table('stat_hour')->insert(['day' => $v['day'], 'hour' => $r['hour']] + $d +
                ['dims_key' => Dims::key($d)] + Dims::measures($r));
        }
        foreach ($v['adjust_rows'] as $r) {
            $d = Dims::normalize($r);
            $c->table('stat_adjust')->insert(['day' => $r['day'], 'closed_in_day' => 0, 'reason' => 'late'] + $d +
                ['dims_key' => Dims::key($d)] + DayCloser::derive($d, $nameKey, $apps) + Dims::measures($r));
        }
    }
}
