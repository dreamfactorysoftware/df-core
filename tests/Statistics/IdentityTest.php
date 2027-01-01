<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';
require_once __DIR__ . '/ReportTest.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Statistics;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * The installation identity (env_id, name_salt, first_day) is created by the first rollup, not by the migration, so
 * a database migrated when an image is built carries none and every instance gets its own.
 */
class IdentityTest extends StatsClosedTestCase
{
    private function dropIdentity(): void
    {
        $this->c->table('stat_state')->whereIn('name', Keys::IDENTITY)->delete();
        $this->c->table('stat_state')->whereIn('name', [Keys::INSTALL_SK, Keys::INSTALL_PK])->delete();
    }

    public function testTheFirstRollupCreatesTheIdentity()
    {
        $this->dropIdentity();
        $this->assertSame(['env_id', 'name_salt', 'first_day'], Keys::missingIdentity($this->c));
        $rep = Rollup::maybeRun(Budget::unlimited(), ['force' => true]);
        $this->assertSame(['env_id', 'name_salt', 'first_day'], $rep['identity']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            Sql::state($this->c, 'env_id'));
        $this->assertSame(32, strlen(base64_decode((string)Sql::state($this->c, 'name_salt'), true)));
        $this->assertSame(gmdate('Ymd'), Sql::state($this->c, 'first_day'));
        // a later run changes nothing
        $env = Sql::state($this->c, 'env_id');
        $rep = Rollup::maybeRun(Budget::unlimited(), ['force' => true]);
        $this->assertArrayNotHasKey('identity', $rep);
        $this->assertSame($env, Sql::state($this->c, 'env_id'));
    }

    public function testCopiesOfOnePreMigratedDatabaseGetTheirOwnIdentity()
    {
        $image = $this->dir . '/image.sqlite';
        touch($image);
        config(['database.connections.stat_image' => ['driver' => 'sqlite', 'database' => $image, 'prefix' => '']]);
        $this->migrate(DB::connection('stat_image'));
        DB::purge('stat_image');
        $ids = [];
        $salts = [];
        foreach (['a', 'b'] as $copy) {
            copy($image, $this->dir . '/' . $copy . '.sqlite');
            config(['database.connections.stat_' . $copy => ['driver' => 'sqlite', 'prefix' => '',
                'database' => $this->dir . '/' . $copy . '.sqlite']]);
            $c = DB::connection('stat_' . $copy);
            $this->assertNull(Sql::state($c, 'env_id'));
            Keys::ensureIdentity($c, time());
            $ids[] = Sql::state($c, 'env_id');
            $salts[] = Sql::state($c, 'name_salt');
            DB::purge('stat_' . $copy);
        }
        $this->assertNotNull($ids[0]);
        $this->assertNotSame($ids[0], $ids[1]);
        $this->assertNotSame($salts[0], $salts[1]);
    }

    public function testConcurrentCreationKeepsTheFirstWriter()
    {
        $this->dropIdentity();
        $other = '11111111-2222-4333-8444-555555555555';
        Keys::$beforeIdentityInsert = function ($c) use ($other) {
            // another runner wrote its id after this one found it missing
            $c->table('stat_state')->insert(['name' => 'env_id', 'value' => $other, 'updated_at' => time()]);
        };
        $created = Keys::ensureIdentity($this->c, time());
        $this->assertSame(['name_salt', 'first_day'], $created);
        $this->assertSame($other, Sql::state($this->c, 'env_id'));
        $this->assertSame(1, $this->rows('stat_state', ['name' => 'env_id']));
        // an empty row is filled in, a row with a value never replaced
        Keys::$beforeIdentityInsert = null;
        Sql::setState($this->c, 'name_salt', '');
        $this->assertSame(['name_salt'], Keys::ensureIdentity($this->c, time()));
        $this->assertSame($other, Sql::state($this->c, 'env_id'));
    }

    public function testNothingIsRecreatedOnceADayIsClosed()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $this->c->table('stat_state')->where('name', 'name_salt')->delete();
        $this->assertSame([], Keys::ensureIdentity($this->c, time()));
        $this->assertNull(Sql::state($this->c, 'name_salt'));
        $this->assertSame(['status' => 'stopped', 'reason' => 'name_salt_missing'], Report::dayClose($this->c));
    }

    public function testReadersWorkWithoutAnIdentity()
    {
        $this->dropIdentity();
        $now = time();
        $s = Report::summary($this->c, $now);
        $this->assertSame(['status' => 'pending', 'reason' => 'identity_pending'], $s['day_close']);
        $this->assertNull($s['attestation']);
        $this->assertSame(['env_id' => null, 'parent_env_id' => null, 'first_day' => null, 'status' => 'pending'],
            Report::identity($this->c));
        $this->assertSame('no_closed_days', Report::attestation($this->c, gmdate('Y-m', $now), true, $now)['error']);
        $p = Report::payload($this->c, Sql::day($now) - 1, Sql::day($now), $now);
        $this->assertNull($p['env_id']);
        $this->assertNull($p['install_pk']);
        $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/payload-v1.schema.json'));
        $this->assertSame([], (new MiniSchema($schema))->validate(json_decode(Canonical::encode($p))));
        $this->assertNull(Checkin::plaintext($this->c, $now));
        $this->assertNull(Keys::installPublicKey($this->c));
        $this->assertNull(Sql::state($this->c, Keys::INSTALL_SK), 'no key is wrapped without the salt');
        $i = Statistics::integrity($now);
        $this->assertNull($i['env_id']);
        $this->assertSame('pending', $i['identity']);
        $this->assertSame(['status' => 'pending', 'reason' => 'identity_pending'], Statistics::summary($now)['day_close']);

        $code = Artisan::call('df:stats', ['action' => 'status']);
        $out = Artisan::output();
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/identity\s*\|\s*not created yet \(the first rollup creates it/', $out);
        $code = Artisan::call('df:stats', ['action' => 'attest', '--month' => gmdate('Y-m', $now), '--partial' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No installation identity yet', Artisan::output());
        // a past month: the closed days as before, without an identity
        $file = $this->dir . '/export.json';
        $prev = gmdate('Y-m', gmmktime(0, 0, 0, (int)gmdate('n', $now), 1, (int)gmdate('Y', $now)) - 86400);
        $code = Artisan::call('df:stats', ['action' => 'export', '--month' => $prev, '--out' => $file]);
        $this->assertSame(0, $code);
        $this->assertNull(json_decode(file_get_contents($file), true)['env_id']);
        // the current month: nothing closed and nothing open, so no file
        $current = $this->dir . '/current.json';
        $code = Artisan::call('df:stats', ['action' => 'export', '--out' => $current]);
        $this->assertSame(1, $code);
        $this->assertFileDoesNotExist($current);
        $this->assertMatchesRegularExpression('/No installation identity yet|Nothing to write/', Artisan::output());
    }

    public function testNewEnvRotatesTheSaltOnlyBeforeTheFirstClose()
    {
        $salt = Sql::state($this->c, 'name_salt');
        $oldPk = Keys::installPublicKey($this->c);
        $this->c->table('stat_snapshot')->insert(['day' => 20261201, 'doc' => '{}', 'digest' => 'x', 'taken_at' => 1]);
        $this->c->table('stat_node')->insert(['node_key' => str_repeat('a', 16), 'hostname' => 'h', 'first_seen' => 1,
            'last_seen' => 1, 'env' => '{"v":1,"url_h":"0123456789abcdef"}']);
        $r = Keys::newEnv($this->c);
        $this->assertSame('rotated', $r['name_salt']);
        $this->assertNotSame($salt, Sql::state($this->c, 'name_salt'));
        $this->assertSame(0, $this->rows('stat_snapshot'));
        $this->assertNull($this->c->table('stat_node')->value('env'), 'keyed node facts are computed again');
        if (Keys::sodium()) {
            // the new key is wrapped with the new salt and was signed with the old key
            $this->assertNotNull(Keys::installKeyPair($this->c));
            $this->assertNotSame($oldPk, Keys::installPublicKey($this->c));
            $change = json_decode((string)Sql::state($this->c, 'install_pk_change'), true);
            $this->assertSame($oldPk, $change['parent_pk']);
            $this->assertSame(Keys::installPublicKey($this->c), $change['new_pk']);
            $this->assertSame($r['env_id'], $change['env']);
        }

        // after a close the salt is kept
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $salt = Sql::state($this->c, 'name_salt');
        $r = Keys::newEnv($this->c);
        $this->assertSame('kept', $r['name_salt']);
        $this->assertSame($salt, Sql::state($this->c, 'name_salt'));
        $this->assertSame('ok', \DreamFactory\Core\Statistics\Verifier::verify($this->c)['status']);
    }

    public function testNewEnvWithoutAnIdentityCreatesOne()
    {
        $this->dropIdentity();
        $r = Keys::newEnv($this->c);
        $this->assertNull($r['parent_env_id']);
        $this->assertSame($r['env_id'], Sql::state($this->c, 'env_id'));
        $this->assertNotNull(Sql::state($this->c, 'name_salt'));
        $this->assertSame(gmdate('Ymd'), Sql::state($this->c, 'first_day'));
        $this->assertSame([], Keys::envHistory($this->c));
        $this->assertSame([], Keys::missingIdentity($this->c));
    }
}
