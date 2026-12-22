<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\ConsoleSink;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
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
        $this->assertMatchesRegularExpression('/^\d{12}-[789]\d$/', $seg['name']);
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

    public function testWriteOnASlowDatabaseEndsAtItsDeadlineAndPausesTheNode()
    {
        ConsoleSink::$manual = true;
        $t = time();
        // lines of 40 services and hours
        for ($i = 0; $i < 40; $i++) {
            ConsoleSink::add($this->line(['ts' => $t - $i * 3600, 'svc_id' => 100 + $i, 'svc_name' => 'svc' . $i]), $t);
        }
        $statements = 0;
        $this->c->beforeExecuting(function () use (&$statements) {
            $statements++;
            usleep(600000);
        });
        $start = microtime(true);
        ConsoleSink::flush();
        $took = microtime(true) - $start;
        // each write is 9 statements here (5.4 s at 600 ms each); none starts after RUN_SECONDS, one running may finish
        $this->assertLessThan(ConsoleSink::RUN_SECONDS + 1.0, $took, "$statements statements");
        $this->assertSame('db_busy', Backoff::active('db')['reason']);
        $this->assertSame(0.0, Sql::$deadline);
        $this->assertSame(0, ConsoleSink::droppedPending());
        $this->assertSame(0, $this->rows('stat_segment'));
        $kept = $this->segments($this->mem());
        $this->assertCount(1, $kept);
        $this->assertSame(41, substr_count(file_get_contents($this->mem() . '/' . $kept[0]), "\n"));
    }

    public function testLinesTheDatabaseDoesNotTakeAreKeptInMemoryAndStoredLater()
    {
        ConsoleSink::$manual = true;
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $t = time();
        ConsoleSink::add($this->line(['ts' => $t]) . $this->line(['ts' => $t]), $t);
        ConsoleSink::flush();
        $this->assertSame(0, ConsoleSink::pending());
        $this->assertSame(0, ConsoleSink::droppedPending());
        $this->assertNotNull(Backoff::active('db'));

        // while the database is paused nothing is attempted, and the lines are kept as well (here at exit)
        $queries = 0;
        $this->c->listen(function () use (&$queries) {
            $queries++;
        });
        ConsoleSink::add($this->line(['ts' => $t]), $t);
        ConsoleSink::atExit();
        $this->assertSame(0, $queries);
        $kept = $this->segments($this->mem());
        $this->assertCount(2, $kept, 'a file of its own each time');
        $this->assertMatchesRegularExpression('/^\d{12}-[789]\d\.seg$/', $kept[0]);

        // the next flush stores them, not as requests recorded during a hold
        $this->migrate($this->c);
        Backoff::succeeded('db');
        $rep = Flusher::run(null, ['all' => true, 'wait_ms' => 0]);
        $this->assertSame(3, $rep['lines']);
        $this->assertSame(3, $this->sum('stat_bucket', 'n'));
        $this->assertSame([], $this->segments($this->mem()));
        $this->assertSame(0, $this->c->table('stat_state')->where('name', 'like', Pauses::BACKUP . '%')->count());
    }

    public function testLinesWithoutRoomInMemoryAreCounted()
    {
        ConsoleSink::$manual = true;
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $t = time();
        $this->mem();
        Recorder::$shmSpace = fn() => [67108864, 1000];   // less than a quarter is free
        ConsoleSink::add($this->line(['ts' => $t]) . $this->line(['ts' => $t, 'origin' => 'scheduler']), $t);
        ConsoleSink::flush();
        $this->assertSame([], $this->segments($this->mem()));
        $this->assertSame(0, ConsoleSink::droppedPending());
        $cells = array_filter(str_split(file_get_contents($this->mem() . '/' . Recorder::GAP_FILE), 16),
            fn($cell) => trim($cell, "\0") !== '');
        $this->assertSame([1, 1], array_slice(array_values(unpack('V4', reset($cells))), 2));
    }

    public function testWithoutAPrivateDirectoryLinesAreCountedWithTheNextWrite()
    {
        ConsoleSink::$manual = true;
        $this->noMemory();
        $this->c->getSchemaBuilder()->drop('stat_bucket');
        $t = time();
        ConsoleSink::add($this->line(['ts' => $t]) . $this->line(['ts' => $t]), $t);
        ConsoleSink::flush();
        $this->assertSame(2, ConsoleSink::droppedPending());
        $this->migrate($this->c);
        Backoff::succeeded('db');
        ConsoleSink::add($this->line(['ts' => $t]), $t);
        ConsoleSink::flush();
        $this->assertSame('2', Sql::state($this->c, 'console_dropped'));
        $this->assertSame(0, ConsoleSink::droppedPending());
        $this->assertSame(1, $this->sum('stat_bucket', 'n'));
    }
}
