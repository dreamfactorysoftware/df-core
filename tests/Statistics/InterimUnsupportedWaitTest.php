<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Sql;

/** A receiving side that does not take interim reports yet is asked again after 2 hours, doubling up to a day. */
class InterimUnsupportedWaitTest extends InterimTestCase
{
    /** Runs at $t with the current answer until $n waits are collected; each wait is then treated as passed. */
    private function waits(int $t, int $n): array
    {
        $waits = [];
        for ($i = 0; $i < $n; $i++) {
            $this->runAt($t);
            $st = Interim::state($this->c);
            $waits[] = $st['backoff_until'] - $t;
            $this->assertArrayNotHasKey('prepared', $st);
            $st['backoff_until'] = 0;
            Sql::setState($this->c, Interim::STATE, Canonical::encode($st));
        }

        return $waits;
    }

    public function testTheWaitDoublesFromTwoHoursToADay()
    {
        $t = $this->openDays();
        $this->interim = fn(string $plain) => [422, ''];
        $this->assertSame([7200, 14400, 28800, 57600, 86400, 86400], $this->waits($t, 6));
        $this->assertSame(6, Interim::state($this->c)['unsupported_fails']);
        $this->assertSame('http_422', Interim::state($this->c)['last_error']);
        // the licence report never waits on it
        $this->assertSame([], Checkin::state($this->c));
    }

    public function testEveryNotSupportedStatusStartsAtTwoHours()
    {
        $t = $this->openDays();
        foreach (Interim::UNSUPPORTED as $status) {
            $this->c->table('stat_state')->where('name', Interim::STATE)->delete();
            $this->interim = fn(string $plain) => [$status, ''];
            $this->assertSame('http_' . $status, $this->runAt($t)['interim']['reason']);
            $this->assertSame(Interim::UNSUPPORTED_FIRST, Interim::state($this->c)['backoff_until'] - $t);
        }
    }

    public function testAnAcknowledgementStartsTheCountAgain()
    {
        $t = $this->openDays();
        $this->interim = fn(string $plain) => [404, ''];
        $this->assertSame([7200, 14400, 28800], $this->waits($t, 3));
        $this->interim = fn(string $plain) => [200, $this->interimAck($plain)];
        $this->assertTrue($this->runAt($t)['interim']['sent']);
        $this->assertSame(0, Interim::state($this->c)['unsupported_fails']);
        // a new figure in the next slot, refused again: 2 hours
        $this->bucket([], self::D3, 14, 7);
        $next = $this->nextSlot($t);
        $this->interim = fn(string $plain) => [422, ''];
        $this->runAt($next + 60);
        $this->assertSame(Interim::UNSUPPORTED_FIRST, Interim::state($this->c)['backoff_until'] - ($next + 60));
    }

    public function testTheWaitsOfTheHelper()
    {
        $this->assertSame([7200, 14400, 28800, 57600, 86400, 86400, 86400],
            array_map([Interim::class, 'unsupportedWait'], [1, 2, 3, 4, 5, 6, 40]));
        $this->assertSame(7200, Interim::unsupportedWait(0));
    }
}
