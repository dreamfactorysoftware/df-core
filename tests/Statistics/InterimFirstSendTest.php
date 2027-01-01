<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Sql;

/**
 * The first interim report of a new installation goes out at the first run that finds stored rows, not a slot later:
 * a run that finds no open day leaves the slot due and only notes it once (empty_slot), so the scheduled run forces
 * no rollups for it.
 */
class InterimFirstSendTest extends InterimTestCase
{
    private function stateRow(): array
    {
        return (array)$this->c->table('stat_state')->where('name', Interim::STATE)->first();
    }

    public function testAnEmptyCheckNotesTheSlotOnceAndTheFirstRunWithRowsSends()
    {
        $t = Sql::dayStart(self::D3) + 12 * 3600;
        Sql::setState($this->c, 'first_day', (string)self::D3);
        $r = $this->runAt($t)['interim'];
        $this->assertSame('no_open_days', $r['reason']);
        $env = (string)Sql::state($this->c, 'env_id');
        $slot = Interim::slot($env, Interim::EVERY_DEFAULT, $t);
        $st = Interim::state($this->c);
        $this->assertSame($slot, $st['empty_slot']);
        $this->assertArrayNotHasKey('slot', $st);
        $this->assertArrayNotHasKey('last_check_at', $st);
        $written = $this->stateRow()['updated_at'];
        // the scheduled run forces no rollup for this slot
        $this->assertFalse(Interim::slotDue($this->c, $t + 60));
        // a later empty check in the same slot writes nothing
        $this->assertSame('no_open_days', $this->runAt($t + 300)['interim']['reason']);
        $this->assertSame($written, $this->stateRow()['updated_at']);
        $this->assertSame(Interim::state($this->c), $st);
        // the first requests: the next run sends at once, in the same slot
        $this->bucket([], self::D3, 12, 1);
        $r = $this->runAt($t + 600)['interim'];
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame(1, $r['seq']);
        $this->assertCount(1, $this->got('interim'));
        $st = Interim::state($this->c);
        $this->assertSame($slot, $st['slot']);
        $this->assertSame('slot_done', $this->runAt($t + 900)['interim']['reason']);
    }

    public function testAnEmptySlotIsDueAgainInTheNextSlot()
    {
        $t = Sql::dayStart(self::D3) + 12 * 3600;
        Sql::setState($this->c, 'first_day', (string)self::D3);
        $this->runAt($t);
        $this->assertFalse(Interim::slotDue($this->c, $t));
        $next = $this->nextSlot($t);
        $this->assertTrue(Interim::slotDue($this->c, $next + 1));
        // a new empty check notes the new slot (one write)
        $this->assertSame('no_open_days', $this->runAt($next + 1)['interim']['reason']);
        $this->assertSame($next, Interim::state($this->c)['empty_slot']);
        $this->assertFalse(Interim::slotDue($this->c, $next + 60));
    }

    public function testUnchangedTotalsStillMarkTheSlotDone()
    {
        $t = $this->openDays();
        $this->runAt($t);
        $next = $this->nextSlot($t);
        $this->assertSame('unchanged', $this->runAt($next + 60)['interim']['reason']);
        $st = Interim::state($this->c);
        $this->assertSame($next, $st['slot']);
        $this->assertFalse(Interim::slotDue($this->c, $next + 120));
    }
}
