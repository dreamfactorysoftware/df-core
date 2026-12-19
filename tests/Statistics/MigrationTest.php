<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Tables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;

class MigrationTest extends StatsDbTestCase
{
    public function testCreatesEveryTableAndTheStateRows()
    {
        $this->dropAll();
        $this->migrate($this->c);
        foreach (Sql::TABLES as $t) {
            $this->assertTrue($this->c->getSchemaBuilder()->hasTable($t), $t);
        }
        foreach (['lease:rollup', 'rollup:next_at'] as $name) {
            $this->assertSame(1, $this->rows('stat_state', ['name' => $name]), $name);
        }
        // the installation identity is left to the first rollup
        foreach (['first_day', 'env_id', 'name_salt'] as $name) {
            $this->assertSame(0, $this->rows('stat_state', ['name' => $name]), $name);
        }
        $this->assertSame(['env_id', 'name_salt', 'first_day'], Keys::ensureIdentity($this->c, time()));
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
        $this->assertSame(6, $this->rows('stat_state'));
        $this->assertSame(Tables::VERSION, Sql::state($this->c, Sql::SCHEMA_STATE));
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

    private function dropAll(): void
    {
        foreach (Sql::TABLES as $t) {
            $this->c->getSchemaBuilder()->dropIfExists($t);
        }
    }

    public function testAFailingStepNeverFailsTheMigrationAndInstallCompletesItLater()
    {
        $this->dropAll();
        Tables::$beforeCreate = function (string $table) {
            if ($table === 'stat_hour') {
                throw new \RuntimeException('permission denied for schema');
            }
        };
        try {
            $this->migrate($this->c);    // does not throw
        } finally {
            Tables::$beforeCreate = null;
        }
        $this->assertFalse($this->c->getSchemaBuilder()->hasTable('stat_hour'));
        $this->assertTrue($this->c->getSchemaBuilder()->hasTable('stat_day'));
        $this->assertSame('missing', Sql::check($this->c));
        $this->assertNull(Sql::state($this->c, Sql::SCHEMA_STATE));

        // the runtime keeps requests in files meanwhile
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]));
        $this->assertSame('tables_missing', \DreamFactory\Core\Statistics\Flusher::run()['stopped']);

        [$code, $out] = [Artisan::call('df:stats', ['action' => 'install']), Artisan::output()];
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/stat_hour\s*\|\s*created/', $out);
        $this->assertSame('ok', Sql::check($this->c));
        $this->assertSame(1, \DreamFactory\Core\Statistics\Flusher::run(null, ['ignore_backoff' => true])['segments']);
    }

    public function testMissingUniqueKeyIsAdded()
    {
        $schema = $this->c->getSchemaBuilder();
        $schema->drop('stat_hour');
        // as left by an interrupted creation on MySQL (the key is added in a second statement)
        $schema->create('stat_hour', function (Blueprint $t) {
            (Tables::definitions()['stat_hour'])($t);
        });
        $schema->table('stat_hour', fn(Blueprint $t) => $t->dropUnique(['day', 'hour', 'dims_key']));
        $rep = Tables::install($this->c);
        $this->assertTrue($rep['complete']);
        $this->assertSame('repaired', $rep['tables']['stat_hour']);
        $unique = array_filter($schema->getIndexes('stat_hour'), fn($ix) => $ix['unique'] && !$ix['primary']);
        $this->assertCount(1, $unique);
    }

    public function testTurnedOffCreatesNothing()
    {
        $this->dropAll();
        $this->setConfig(['df.stats.enabled' => false]);
        $this->migrate($this->c);
        $this->assertFalse($this->c->getSchemaBuilder()->hasTable('stat_state'));
        $this->assertSame('missing', Sql::check($this->c));
    }

    public function testEveryTableHasAPrimaryKey()
    {
        // servers that require one (sql_require_primary_key) accept every table
        foreach (Sql::TABLES as $t) {
            $primary = array_filter($this->c->getSchemaBuilder()->getIndexes($t), fn($ix) => $ix['primary']);
            $this->assertCount(1, $primary, $t);
        }
    }

    public function testMigrationRunsOutsideATransaction()
    {
        $m = require __DIR__ . '/../../database/migrations/2026_12_20_000001_create_stat_tables.php';
        $this->assertFalse($m->withinTransaction);
    }
}
