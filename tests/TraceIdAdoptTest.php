<?php

use DreamFactory\Core\Utility\TraceId;

class TraceIdAdoptTest extends \PHPUnit\Framework\TestCase
{
    protected function tearDown(): void
    {
        TraceId::reset();
    }

    public function testWellFormedIdBecomesTheTraceId()
    {
        TraceId::reset();
        $this->assertTrue(TraceId::adopt('parent-trace-0001'));
        $this->assertSame('parent-trace-0001', TraceId::get());
    }

    public function testMalformedIdsAreIgnored()
    {
        TraceId::reset();
        $this->assertTrue(TraceId::adopt('parent-trace-0002'));
        foreach (["bad id\n", 'short', str_repeat('a', 65), 'semi;colon-000'] as $bad) {
            $this->assertFalse(TraceId::adopt($bad), $bad);
        }
        $this->assertSame('parent-trace-0002', TraceId::get());
    }
}
