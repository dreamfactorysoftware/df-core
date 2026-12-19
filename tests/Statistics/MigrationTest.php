<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Sql;

class MigrationTest extends StatsDbTestCase
{
    public function testCreatesEveryTableAndTheStateRows()
    {
        foreach (Sql::TABLES as $t) {
            $this->assertTrue($this->c->getSchemaBuilder()->hasTable($t), $t);
        }
        foreach (['lease:rollup', 'rollup:next_at', 'first_day', 'env_id', 'name_salt'] as $name) {
            $this->assertSame(1, $this->rows('stat_state', ['name' => $name]), $name);
        }
        $this->assertSame(gmdate('Ymd'), Sql::state($this->c, 'first_day'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            Sql::state($this->c, 'env_id'));
        $this->assertSame(32, strlen(base64_decode(Sql::state($this->c, 'name_salt'), true)));
        $this->assertTrue(Sql::ready($this->c));
    }

    public function testRunningTwiceKeepsTablesAndStateRows()
    {
        $env = Sql::state($this->c, 'env_id');
        $salt = Sql::state($this->c, 'name_salt');
        $this->c->table('stat_node')->insert(['node_key' => str_repeat('a', 16)]);
        $this->migrate($this->c);
        $this->assertSame($env, Sql::state($this->c, 'env_id'));
        $this->assertSame($salt, Sql::state($this->c, 'name_salt'));
        $this->assertSame(1, $this->rows('stat_node'));
        $this->assertSame(5, $this->rows('stat_state'));
    }

    public function testDownKeepsTheTables()
    {
        $prev = \DB::getDefaultConnection();
        \DB::setDefaultConnection(static::CONN);
        try {
            $m = require __DIR__ . '/../../database/migrations/2026_12_20_000001_create_stat_tables.php';
            $m->down();
        } finally {
            \DB::setDefaultConnection($prev);
        }
        foreach (Sql::TABLES as $t) {
            $this->assertTrue($this->c->getSchemaBuilder()->hasTable($t), $t);
        }
    }
}
