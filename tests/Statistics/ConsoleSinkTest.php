<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\ConsoleSink;
use DreamFactory\Core\Statistics\Sql;

class ConsoleSinkTest extends StatsDbTestCase
{
    public function testLinesAreAggregatedAndStoredWithoutFiles()
    {
        ConsoleSink::$manual = true;
        $t = time();
        for ($i = 0; $i < 3; $i++) {
            ConsoleSink::add($this->line(['ts' => $t, 'origin' => 'scheduler', 'requestor' => 0]), $t);
        }
        $this->assertSame(3, ConsoleSink::pending());
        ConsoleSink::flush();
        $this->assertSame(0, ConsoleSink::pending());
        $seg = (array)$this->c->table('stat_segment')->first();
        $this->assertMatchesRegularExpression('/^console-\d+-[0-9a-f]{8}$/', $seg['name']);
        $this->assertSame(3, (int)$seg['lines']);
        $b = (array)$this->c->table('stat_bucket')->first();
        $this->assertSame(1, $this->rows('stat_bucket'));
        $this->assertSame(3, (int)$b['n']);
        $this->assertSame('scheduler', $b['origin']);
        $this->assertSame((int)$seg['id'], (int)$b['segment_id']);
        $this->assertSame([], glob($this->dir . '/*'));
    }

    public function testThresholdTriggersAWrite()
    {
        $t = time();
        $lines = str_repeat($this->line(['ts' => $t, 'origin' => 'console']), ConsoleSink::MAX_LINES);
        ConsoleSink::add($lines, $t);
        $this->assertSame(0, ConsoleSink::pending());
        $this->assertSame(ConsoleSink::MAX_LINES, $this->sum('stat_bucket', 'n'));
    }

    public function testDatabaseFailureCountsDroppedLines()
    {
        ConsoleSink::$manual = true;
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $t = time();
        ConsoleSink::add($this->line(['ts' => $t]) . $this->line(['ts' => $t]), $t);
        ConsoleSink::flush();
        $this->assertSame('2', Sql::state($this->c, 'console_dropped'));
        $this->assertSame(0, ConsoleSink::pending());
    }
}
