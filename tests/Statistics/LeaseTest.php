<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\LeaseLost;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\DB;

/** Two connections to one SQLite file stand for two web nodes sharing a system database. */
class LeaseTest extends StatsDbTestCase
{
    private string $file = '';

    protected function connectionConfig(): array
    {
        $this->file = sys_get_temp_dir() . '/df-stats-lease-' . getmypid() . '-' . bin2hex(random_bytes(3)) . '.sqlite';
        touch($this->file);
        config(['database.connections.stat_other' => ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '']]);

        return ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => ''];
    }

    public function tearDown(): void
    {
        DB::purge('stat_other');
        parent::tearDown();
        @unlink($this->file);
    }

    public function testOnlyOneContenderGetsTheLease()
    {
        $other = DB::connection('stat_other');
        $now = time();
        $a = Lease::acquire($this->c, $now);
        $this->assertNotNull($a);
        $this->assertNull(Lease::acquire($other, $now));
        $this->assertNull(Lease::acquire($this->c, $now + 60));
        // next_at mirrors the lease, so the non-blocking check says "not due" while a run holds it
        $this->assertFalse(Lease::due($other, $now));
        $this->assertSame((string)($now + Lease::TTL), Sql::state($other, Lease::NEXT_AT));
        $a->fence($now);
        $a->release($now + 300, $now);
        $this->assertFalse(Lease::due($other, $now + 299));
        $this->assertTrue(Lease::due($other, $now + 300));
        $this->assertNotNull(Lease::acquire($other, $now + 1));
    }

    public function testFenceAbortsAfterTheLeaseExpiredAndWasTaken()
    {
        $other = DB::connection('stat_other');
        $now = time();
        $a = Lease::acquire($this->c, $now);
        $b = Lease::acquire($other, $now + Lease::TTL + 1);
        $this->assertNotNull($b);
        $this->assertGreaterThan($a->gen, $b->gen);
        $b->fence();
        try {
            $a->transaction(function ($c) {
                $c->table('stat_distinct')->insert(['day' => 1, 'kind' => 'x', 'ref_id' => 1]);
            });
            $this->fail('expected LeaseLost');
        } catch (LeaseLost $e) {
        }
        // the transaction was not committed
        $this->assertSame(0, $this->rows('stat_distinct'));
        $this->expectException(LeaseLost::class);
        $a->renew($now + Lease::TTL);
    }

    public function testSeveralFencesWithinOneSecondAllSucceed()
    {
        $now = time();
        $a = Lease::acquire($this->c, $now);
        $before = (int)$this->c->table('stat_state')->where('name', Lease::NAME)->value('fence_n');
        for ($i = 0; $i < 3; $i++) {
            $a->fence($now);
        }
        $this->assertSame($before + 3, (int)$this->c->table('stat_state')->where('name', Lease::NAME)->value('fence_n'));
    }

    public function testRenewExtendsOnlyNearExpiry()
    {
        $now = time();
        $a = Lease::acquire($this->c, $now);
        $a->renew($now + 10);
        $this->assertSame($now + Lease::TTL, $a->until);
        $a->renew($now + Lease::TTL - 30);
        $this->assertSame($now + 2 * Lease::TTL - 30, $a->until);
        $this->assertSame($a->until, (int)$this->c->table('stat_state')->where('name', Lease::NAME)->value('lease_until'));
    }

    public function testScheduleAndLeaseFromAClockFarAheadDoNotHoldUpOtherNodes()
    {
        $other = DB::connection('stat_other');
        $now = time();
        // a runner whose clock is a day ahead took the lease and stopped without releasing it
        $ahead = Lease::acquire($this->c, $now + 86400);
        $this->assertNotNull($ahead);
        $this->assertTrue(Lease::due($other, $now));
        $b = Lease::acquire($other, $now);
        $this->assertNotNull($b);
        $this->expectException(LeaseLost::class);
        $ahead->fence($now + 86400);
    }

    public function testNextAtAndLeaseWithinTheNormalRangeAreRespected()
    {
        $other = DB::connection('stat_other');
        $now = time();
        $a = Lease::acquire($this->c, $now);
        $a->release($now + Lease::AHEAD_LIMIT, $now);
        $this->assertFalse(Lease::due($other, $now));
        $this->assertTrue(Lease::due($other, $now + Lease::AHEAD_LIMIT));
        // a held lease (until = now + TTL) is not taken by a node whose clock is behind by less than the limit
        $held = Lease::acquire($this->c, $now);
        $this->assertNotNull($held);
        $this->assertNull(Lease::acquire($other, $now + Lease::TTL - Lease::AHEAD_LIMIT));
        $this->assertNull(Lease::acquire($other, $now));
    }

    public function testMissingLeaseRowIsRecreatedFree()
    {
        $this->c->table('stat_state')->where('name', Lease::NAME)->delete();
        $this->assertNull(Lease::acquire($this->c));
        $this->assertNotNull(Lease::acquire($this->c));
    }
}
