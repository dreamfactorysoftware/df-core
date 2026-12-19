<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\EnvFacts;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\NodeFiles;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Statistics;
use DreamFactory\Core\Statistics\Tables;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;

/**
 * Environment facts of a node (stat_node.env) and the site id of the system database.
 */
class EnvFactsTest extends StatsDbTestCase
{
    private function nodeId(): int
    {
        return Flusher::nodeId($this->c, NodeIdentity::key(), time(), true, 0);
    }

    private function env(int $id): ?array
    {
        $v = $this->c->table('stat_node')->where('id', $id)->value('env');

        return $v === null ? null : json_decode((string)$v, true);
    }

    private function nameKey(): string
    {
        return Keys::deriveNameKey((string)Sql::state($this->c, 'name_salt'));
    }

    public function testFactsHoldClassesAndKeyedHashesOnly()
    {
        $root = $this->dir . '/root';
        @mkdir($root . NodeIdentity::K8S_DIR, 0775, true);
        file_put_contents($root . EnvFacts::NAMESPACE_FILE, "acme-bank-dev\n");
        NodeIdentity::$root = $root;
        $this->setConfig(['df.stats.environment' => 'dr', 'app.url' => 'https://acme-bank-dev.example',
            'app.env' => 'staging', 'app.debug' => true]);
        $f = EnvFacts::compute($this->c, null, 1766102400);
        $this->assertSame(['v' => 1, 'at' => 1766102400, 'declared' => 'production', 'alias' => 'dr',
            'app_env' => 'non-production', 'debug' => 1, 'url' => 'nonprod', 'ns' => 'nonprod',
            'platform' => 'kubernetes'], array_intersect_key($f, array_flip(['v', 'at', 'declared', 'alias', 'app_env',
            'debug', 'url', 'ns', 'platform'])));
        $this->assertSame(Names::hash($this->nameKey(), 'url|acme-bank-dev.example'), $f['url_h']);
        $this->assertSame(Names::hash($this->nameKey(), 'ns|acme-bank-dev'), $f['ns_h']);
        $json = json_encode($f);
        foreach (['acme', 'bank', 'example', 'staging'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
        $this->assertSame('', $f['site'], 'an in-memory database has no site');
    }

    public function testClassesOfEachInput()
    {
        $this->assertSame('default', EnvFacts::appEnvClass('local'));
        $this->assertSame('unset', EnvFacts::appEnvClass(''));
        $this->assertSame('production', EnvFacts::appEnvClass('production'));
        $this->assertSame('production', EnvFacts::appEnvClass('prod'));
        $this->assertSame('non-production', EnvFacts::appEnvClass('testing'));
        $this->assertSame('non-production', EnvFacts::appEnvClass('dev-eu'));
        $this->assertSame('other', EnvFacts::appEnvClass('blue'));
        $this->assertSame(['default', ''], EnvFacts::urlFacts('', 'k'));
        $this->assertSame(['default', ''], EnvFacts::urlFacts('http://localhost:8080', 'k'));
        $this->assertSame(['default', ''], EnvFacts::urlFacts('http://127.0.0.1', 'k'));
        $this->assertSame('address', EnvFacts::urlFacts('http://10.1.2.3', 'k')[0]);
        $this->assertSame('internal', EnvFacts::urlFacts('http://dreamfactory.acme.svc.cluster.local', 'k')[0]);
        $this->assertSame('nonprod', EnvFacts::urlFacts('https://dev.acme.com/df', 'k')[0]);
        $this->assertSame('prod', EnvFacts::urlFacts('https://prod-api.acme.com', 'k')[0]);
        $this->assertSame('named', EnvFacts::urlFacts('https://api.acme-training.co.uk', 'k')[0]);
        $this->assertSame('', EnvFacts::urlFacts('https://api.acme.com', null)[1], 'no hash without the name key');
        $this->assertSame('opaque', EnvFacts::hostNameClass('3f2a9c01b7d4'));
        $this->assertSame('named', EnvFacts::hostNameClass('dreamfactory-7d9f8b6c5-x2klm'));
        $this->assertSame('nonprod', EnvFacts::hostNameClass('df-uat-01'));
        $this->assertSame('prod', EnvFacts::hostNameClass('prod-web-3'));
        $this->assertSame('named', EnvFacts::hostNameClass('latest-build'));
    }

    public function testRefreshRunsAtMostHourlyAndTheWebServerWins()
    {
        EnvFacts::$web = true;
        $id = $this->nodeId();
        $marker = NodeFiles::path(EnvFacts::MARKER);
        $now = time();
        $this->assertSame('written', EnvFacts::maybeRefresh($this->c, $id, $now));
        $this->assertFileExists($marker);
        $this->assertSame('not_due', EnvFacts::maybeRefresh($this->c, $id, $now + 60));
        // another worker of the node sees the marker
        EnvFacts::reset();
        EnvFacts::$web = true;
        $this->assertSame('not_due', EnvFacts::maybeRefresh($this->c, $id, $now + 120));
        touch($marker, $now - 3700);
        $this->assertSame('written', EnvFacts::maybeRefresh($this->c, $id, $now));
        // a marker that cannot be kept: each process still refreshes at most hourly
        @unlink($marker);
        $this->assertSame('not_due', EnvFacts::maybeRefresh($this->c, $id, $now + 600));

        // a console run keeps the facts of the web server
        EnvFacts::reset();
        EnvFacts::$web = false;
        $before = $this->c->table('stat_node')->where('id', $id)->value('env');
        $this->setConfig(['df.stats.environment' => 'non-production']);
        $this->assertSame('web_facts', EnvFacts::maybeRefresh($this->c, $id, $now + 7200));
        $this->assertSame($before, $this->c->table('stat_node')->where('id', $id)->value('env'));
        // and fills them for a node that has none
        $this->c->table('stat_node')->where('id', $id)->update(['env' => null]);
        EnvFacts::reset();
        EnvFacts::$web = false;
        $this->assertSame('written', EnvFacts::maybeRefresh($this->c, $id, $now + 7200));
        $this->assertSame('non-production', $this->env($id)['declared']);
    }

    public function testNoNodeDirectoryMeansNoFacts()
    {
        EnvFacts::$web = true;
        $id = $this->nodeId();
        $file = $this->dir . '/not-a-directory';
        file_put_contents($file, 'x');
        $this->setConfig(['df.stats.path' => $file]);
        NodeFiles::reset();
        $this->assertSame('no_node_dir', EnvFacts::maybeRefresh($this->c, $id, time()));
        $this->assertNull($this->env($id));
    }

    public function testAFailingRefreshLeavesTheFlushAndTheBackoffAlone()
    {
        EnvFacts::$web = true;
        $t = time() - 600;
        $this->segment($t, $this->line(['ts' => $t]) . "\n");
        EnvFacts::$beforeUpdate = function () {
            throw new \RuntimeException('statement timeout');
        };
        $rep = Flusher::run(null, ['force' => true]);
        $this->assertNull($rep['stopped']);
        $this->assertSame(1, $rep['lines']);
        $this->assertSame('failed', $rep['env_facts']);
        $this->assertNull(Backoff::active('db'));
        $this->assertSame(1, $this->sum('stat_bucket', 'n'));
    }

    public function testAMissingColumnLosesOnlyTheFactsAndIsNeverAddedByAFlush()
    {
        EnvFacts::$web = true;
        $this->c->getSchemaBuilder()->table('stat_node', fn(Blueprint $t) => $t->dropColumn('env'));
        $this->assertFalse(Tables::columnsComplete($this->c));
        $t = time() - 600;
        $this->segment($t, $this->line(['ts' => $t]) . "\n");
        $rep = Flusher::run(null, ['force' => true]);
        $this->assertNull($rep['stopped']);
        $this->assertSame('failed', $rep['env_facts']);
        $this->assertNull(Backoff::active('db'));
        $this->assertFalse($this->c->getSchemaBuilder()->hasColumn('stat_node', 'env'), 'no ALTER from a flush');
        $this->assertNull(Statistics::nodes()[0]['env'] ?? null);
        // install / repair adds it
        $rep = Tables::install($this->c);
        $this->assertTrue($rep['complete']);
        $this->assertSame('repaired', $rep['tables']['stat_node']);
        $this->assertTrue($this->c->getSchemaBuilder()->hasColumn('stat_node', 'env'));
        // and so does the migration for tables created before the column existed
        $this->c->getSchemaBuilder()->table('stat_node', fn(Blueprint $t) => $t->dropColumn('env'));
        $prev = DB::getDefaultConnection();
        DB::setDefaultConnection(static::CONN);
        try {
            $m = require __DIR__ . '/../../database/migrations/2026_12_20_000002_add_stat_node_env.php';
            $m->up();
            $this->assertFalse($m->withinTransaction);
        } finally {
            DB::setDefaultConnection($prev);
        }
        $this->assertTrue($this->c->getSchemaBuilder()->hasColumn('stat_node', 'env'));
    }

    public function testAColumnThatCannotBeAddedLeavesTheTablesComplete()
    {
        $this->c->getSchemaBuilder()->table('stat_node', fn(Blueprint $t) => $t->dropColumn('env'));
        // a database user without ALTER rights: the schema builder refuses the change
        $c = $this->getMockBuilder(\Illuminate\Database\SQLiteConnection::class)
            ->setConstructorArgs([$this->c->getPdo(), ':memory:', '', $this->c->getConfig()])
            ->onlyMethods(['getSchemaBuilder'])->getMock();
        $real = $this->c->getSchemaBuilder();
        $schema = $this->getMockBuilder(\Illuminate\Database\Schema\SQLiteBuilder::class)
            ->setConstructorArgs([$this->c])->onlyMethods(['table'])->getMock();
        $schema->method('table')->willThrowException(new \RuntimeException('ALTER command denied'));
        $c->method('getSchemaBuilder')->willReturn($schema);
        $rep = Tables::install($c);
        $this->assertTrue($rep['complete']);
        $this->assertSame('present', $rep['tables']['stat_node']);
        $this->assertStringContainsString('ALTER command denied', $rep['columns']['stat_node']);
        $this->assertFalse($real->hasColumn('stat_node', 'env'));
    }

    public function testTheColumnMigrationNeverFails()
    {
        $this->c->getSchemaBuilder()->drop('stat_node');
        $prev = DB::getDefaultConnection();
        DB::setDefaultConnection(static::CONN);
        try {
            $m = require __DIR__ . '/../../database/migrations/2026_12_20_000002_add_stat_node_env.php';
            $m->up();   // no table: nothing to do
            $this->setConfig(['df.stats.enabled' => false]);
            $m->up();
        } finally {
            DB::setDefaultConnection($prev);
        }
        $this->assertFalse($this->c->getSchemaBuilder()->hasTable('stat_node'));
    }

    public function testSiteOfASqliteFile()
    {
        $file = $this->dir . '/acme_bank_dev.sqlite';
        copy(__FILE__, $file);   // any content: only the path and inode count
        file_put_contents($file, '');
        config(['database.connections.stat_site' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
        $c = DB::connection('stat_site');
        $key = $this->nameKey();
        $site = Names::siteIdentity($c, $key);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $site);
        $st = stat($file);
        // the device is not part of it (the same volume mounted on another host keeps its site)
        $this->assertSame(['', realpath($file), (string)$st['ino']], Names::siteParts($c, 'sqlite'));
        DB::purge('stat_site');
        $this->assertSame($site, Names::siteIdentity(DB::connection('stat_site'), $key), 'same after reopening');
        DB::purge('stat_site');
        // a copy is another site
        $copy = $this->dir . '/acme_bank_dev_copy.sqlite';
        copy($file, $copy);
        config(['database.connections.stat_site.database' => $copy]);
        $this->assertNotSame($site, Names::siteIdentity(DB::connection('stat_site'), $key));
        DB::purge('stat_site');
        // no key or an in-memory database: unknown
        $this->assertSame('', Names::siteIdentity($this->c, $key));
        $this->assertSame('', Names::siteIdentity(DB::connection('stat_site'), null));
        $this->assertSame('nonprod', EnvFacts::dbNameClass(DB::connection('stat_site')));
        $this->assertSame('', EnvFacts::dbHostClass(DB::connection('stat_site')));
        DB::purge('stat_site');
    }

    public function testSiteHistoryOfANode()
    {
        // unknown never replaces a known site (an in-memory database gives '')
        $f = EnvFacts::compute($this->c, ['site' => 'aaaaaaaaaaaaaaaa', 'site_prev' => '', 'site_at' => 0], 100);
        $this->assertSame(['aaaaaaaaaaaaaaaa', '', 0], [$f['site'], $f['site_prev'], $f['site_at']]);
        // a node that wrote to one site and now writes to another keeps both
        $file = $this->dir . '/sys.sqlite';
        touch($file);
        config(['database.connections.stat_site' => ['driver' => 'sqlite', 'database' => $file, 'prefix' => '']]);
        $c = DB::connection('stat_site');
        $this->migrate($c);
        Sql::setState($c, 'name_salt', (string)Sql::state($this->c, 'name_salt'));
        $f = EnvFacts::compute($c, ['site' => 'aaaaaaaaaaaaaaaa', 'site_prev' => '', 'site_at' => 0], 200);
        $this->assertSame(Names::siteIdentity($c, $this->nameKey()), $f['site']);
        $this->assertSame(['aaaaaaaaaaaaaaaa', 200], [$f['site_prev'], $f['site_at']]);
        $g = EnvFacts::compute($c, $f, 300);
        $this->assertSame([$f['site'], 'aaaaaaaaaaaaaaaa', 200], [$g['site'], $g['site_prev'], $g['site_at']]);
        DB::purge('stat_site');
    }
}
