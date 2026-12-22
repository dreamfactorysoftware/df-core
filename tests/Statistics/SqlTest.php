<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Sql;

class SqlTest extends StatsDbTestCase
{
    public function testRowsPerStatementStayBelowEachDriversParameterLimit()
    {
        $this->assertSame(71, Sql::rowsPerStatement(28, 'sqlsrv'));    // 1988 parameters < 2100
        $this->assertSame(35, Sql::rowsPerStatement(28, 'sqlite'));    // 980 < 999
        $this->assertSame(1000, Sql::rowsPerStatement(28, 'mysql'));
        $this->assertSame(1000, Sql::rowsPerStatement(28, 'pgsql'));
        $this->assertSame(600, Sql::rowsPerStatement(100, 'pgsql'));
        $this->assertSame(1, Sql::rowsPerStatement(5000, 'sqlsrv'));
        $rows = array_fill(0, 150, array_fill_keys(range(1, 28), 0));
        $chunks = Sql::chunkRows($rows, 'sqlsrv');
        $this->assertCount(3, $chunks);
        $this->assertCount(71, $chunks[0]);
        $this->assertCount(8, $chunks[2]);
        $this->assertCount(3, Sql::inChunks(range(1, 2500)));
        $this->assertSame(1000, Sql::batchSize('sqlsrv'));
        $this->assertSame(1000, Sql::batchSize('sqlite'));
        $this->assertSame(5000, Sql::batchSize('mysql'));
    }

    public function testDedicatedConnectionGetsAShortConnectTimeout()
    {
        $my = Sql::withConnectTimeout(['driver' => 'mysql', 'options' => [\PDO::ATTR_EMULATE_PREPARES => true]]);
        $this->assertSame(Sql::CONNECT_TIMEOUT, $my['options'][\PDO::ATTR_TIMEOUT]);
        $this->assertTrue($my['options'][\PDO::ATTR_EMULATE_PREPARES]);
        $this->assertSame(30, Sql::withConnectTimeout(['driver' => 'pgsql',
                                                       'options' => [\PDO::ATTR_TIMEOUT => 30]])['options'][\PDO::ATTR_TIMEOUT]);
        $this->assertSame(Sql::CONNECT_TIMEOUT, Sql::withConnectTimeout(['driver' => 'sqlsrv'])['login_timeout']);
        $this->assertSame(['driver' => 'sqlite'], Sql::withConnectTimeout(['driver' => 'sqlite']));
    }

    public function testInsertIgnoreSkipsExistingAndRepeatedRows()
    {
        $this->c->table('stat_distinct')->insert(['day' => 20261201, 'kind' => 'user', 'ref_id' => 1]);
        $rows = [];
        foreach ([1, 2, 2, 3] as $id) {
            $rows[] = ['day' => 20261201, 'kind' => 'user', 'ref_id' => $id];
        }
        Sql::insertIgnore($this->c, 'stat_distinct', $rows, ['day', 'kind', 'ref_id']);
        $this->assertSame(3, $this->rows('stat_distinct'));
        // large batch across chunks
        $rows = [];
        for ($i = 0; $i < 2500; $i++) {
            $rows[] = ['day' => 20261202, 'kind' => 'app', 'ref_id' => $i % 1200];
        }
        Sql::insertIgnore($this->c, 'stat_distinct', $rows, ['day', 'kind', 'ref_id']);
        $this->assertSame(1200, $this->rows('stat_distinct', ['day' => 20261202]));
    }

    public function testDbEpochAndDays()
    {
        $this->assertEqualsWithDelta(time(), Sql::dbEpoch($this->c), 5);
        $this->assertSame(20261231, Sql::day(gmmktime(23, 59, 59, 12, 31, 2026)));
        $this->assertSame(gmmktime(0, 0, 0, 3, 1, 2028), Sql::dayStart(20280301));
        $this->assertSame(20280229, Sql::nextDay(20280228));
        $this->assertSame(20270101, Sql::nextDay(20261231));
    }

    public function testStateHelpers()
    {
        $this->assertNull(Sql::state($this->c, 'nope'));
        Sql::setState($this->c, 'x:1', 'a');
        Sql::setState($this->c, 'x:1', 'b');
        $this->assertSame('b', Sql::state($this->c, 'x:1'));
        Sql::addState($this->c, 'cnt', 3);
        Sql::addState($this->c, 'cnt', 4);
        $this->assertSame('7', Sql::state($this->c, 'cnt'));
    }

    public function testErrorClassification()
    {
        try {
            $this->c->table('stat_distinct')->insert(['day' => 1, 'kind' => 'a', 'ref_id' => 1]);
            $this->c->table('stat_distinct')->insert(['day' => 1, 'kind' => 'a', 'ref_id' => 1]);
            $this->fail('expected a duplicate key error');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertTrue(Sql::isDuplicate($e));
            $this->assertFalse(Sql::isTransient($e));
        }
        try {
            $this->c->table('no_such_table')->get();
            $this->fail('expected an error');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertTrue(Sql::isTransient($e));
            $this->assertFalse(Sql::isDuplicate($e));
        }
    }

    public function testDedicatedConnectionIsAClonePurgedAfterUse()
    {
        Sql::$fixed = null;
        config(['database.default' => static::CONN]);
        $c = Sql::connection();
        $this->assertSame(Sql::CONNECTION, $c->getName());
        $this->assertSame('sqlite', Sql::driver($c));
        $this->assertSame(config('database.connections.' . static::CONN), config('database.connections.df_stats'));
        Sql::purge();
        $this->assertArrayNotHasKey(Sql::CONNECTION, \DB::getConnections());
    }
}
