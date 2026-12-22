<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';
require_once __DIR__ . '/ReportTest.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;

class KeysTest extends StatsClosedTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        if (!Keys::sodium()) {
            $this->markTestSkipped('ext-sodium');
        }
    }

    public function testInstallKeySurvivesApplicationKeyRotation()
    {
        $pk = Keys::installPublicKey($this->c);
        $this->assertSame(44, strlen($pk));
        $this->assertSame($pk, Keys::installPublicKey($this->c));
        config(['app.key' => 'base64:' . base64_encode(str_repeat("\x07", 32))]);
        Keys::reset();
        $kp = Keys::installKeyPair($this->c);
        $this->assertSame($pk, base64_encode($kp[1]));
        $sig = Keys::sign($this->c, 'x');
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($sig), 'x', base64_decode($pk)));
        // the stored value is not the raw key
        $this->assertStringNotContainsString(base64_encode($kp[0]), (string)Sql::state($this->c, Keys::INSTALL_SK));
    }

    public function testRekeyIsCrossSigned()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $head = (string)$this->c->table('stat_chain')->where('day', 20261201)->value('head');
        $env = (string)Sql::state($this->c, 'env_id');
        $old = Keys::installPublicKey($this->c);
        $r = Keys::rekey($this->c);
        $this->assertSame($old, $r['previous']);
        $this->assertTrue($r['cross_signed']);
        $this->assertSame($r['public_key'], Keys::installPublicKey($this->c));
        $ch = Keys::changeStatement($this->c);
        $this->assertSame(Keys::CHANGE_FIELDS, array_keys($ch));
        $this->assertSame([$old, $r['public_key'], $env, $head], [$ch['parent_pk'], $ch['new_pk'], $ch['env'],
            $ch['parent_head']]);
        $this->assertEqualsWithDelta(time(), $ch['at'], 5);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($ch['sig']),
            'df-stat-rekey-v2|' . $env . '|' . $head . '|' . $ch['at'] . '|' . $r['public_key'], base64_decode($old)));
        // the statement binds the env, the head, the time and the new key
        foreach ([[Keys::changeMessage(Keys::uuid4(), $head, $ch['at'], $r['public_key'])],
                     [Keys::changeMessage($env, str_repeat('0', 64), $ch['at'], $r['public_key'])],
                     [Keys::changeMessage($env, $head, $ch['at'] + 1, $r['public_key'])],
                     [Keys::changeMessage($env, $head, $ch['at'], $old)],
                     ['df-stat-rekey:' . $r['public_key']]] as [$msg]) {
            $this->assertFalse(sodium_crypto_sign_verify_detached(base64_decode($ch['sig']), $msg, base64_decode($old)));
        }
    }

    public function testTheStatementNamesTheAcknowledgedHead()
    {
        foreach ([20261201, 20261202, 20261203] as $d) {
            $this->stageDay($d);
        }
        $this->closeThrough(20261201, 20261203);
        $heads = $this->c->table('stat_chain')->orderBy('day')->pluck('head', 'day')->all();
        $env = (string)Sql::state($this->c, 'env_id');
        Keys::installPublicKey($this->c);
        $ack = fn(int $day, string $head) => Sql::setState($this->c, 'ack:last',
            Canonical::encode(['ack_day' => $day, 'ack_head' => $head, 'imported_at' => time()]));
        // acknowledged up to day 1, days 2 and 3 not sent yet: the statement names the head DreamFactory holds
        $ack(20261201, $heads[20261201]);
        Keys::rekey($this->c);
        $ch = Keys::changeStatement($this->c);
        $this->assertSame($heads[20261201], $ch['parent_head']);
        $this->assertSame('ok', Verifier::verifyChange(['install_pk' => $ch['new_pk'], 'env_id' => $env,
            'install_pk_change' => $ch]));
        // an acknowledgement of a day closed before the rekey still does not settle it
        Keys::settleChange($this->c, 20261202);
        $this->assertNotNull(Keys::changeStatement($this->c));
        Keys::settleChange($this->c, 0, true);
        // an acknowledged head that is not the closed day's head, or a day of another env: the last closed day
        $ack(20261202, str_repeat('ab', 32));
        Keys::rekey($this->c);
        $this->assertSame($heads[20261203], Keys::changeStatement($this->c)['parent_head']);
        Keys::settleChange($this->c, 0, true);
        Sql::setState($this->c, 'env_history', Canonical::encode([['env' => Keys::uuid4(), 'from' => 0],
            ['env' => $env, 'from' => 20261203]]));
        $ack(20261202, $heads[20261202]);
        Keys::rekey($this->c);
        $this->assertSame($heads[20261203], Keys::changeStatement($this->c)['parent_head']);
        // a damaged acknowledgement changes nothing else
        Keys::settleChange($this->c, 0, true);
        Sql::setState($this->c, 'ack:last', '{');
        $this->assertTrue(Keys::rekey($this->c)['cross_signed']);
        $this->assertSame($heads[20261203], Keys::changeStatement($this->c)['parent_head']);
    }

    public function testReportsCarryTheStatementUntilOneIsAcknowledged()
    {
        foreach ([20261201, 20261202] as $d) {
            $this->stageDay($d);
        }
        $this->closeThrough(20261201, 20261201);
        $this->assertArrayNotHasKey('install_pk_change', Report::payload($this->c, 20261201, 20261201));
        $old = Keys::installPublicKey($this->c);
        $r = Keys::rekey($this->c);
        $this->closeThrough(20261201, 20261202);
        $p = Report::payload($this->c, 20261201, 20261202);
        $this->assertSame($r['public_key'], $p['install_pk']);
        $this->assertSame($old, $p['install_pk_change']['parent_pk']);
        // covered by the report's signature, valid, and in the schema
        $v = Verifier::verifyPayload($p);
        $this->assertSame(['ok', 'ok', 'ok'], [$v['status'], $v['signature'], $v['key_change']]);
        $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/payload-v1.schema.json'));
        $this->assertSame([], (new MiniSchema($schema))->validate(json_decode(Canonical::encode($p))));
        $q = $p;
        $q['install_pk_change']['at']++;
        $this->assertSame('invalid', Verifier::verifyChange($q));
        $q = $p;
        $q['install_pk_change']['new_pk'] = $old;
        $this->assertSame('invalid', Verifier::verifyChange($q));
        $q = $p;
        $q['install_pk_change']['extra'] = 1;
        $this->assertSame('invalid', Verifier::verifyChange($q));
        $this->assertContains('key_change_invalid', array_column(Verifier::verifyPayload(['install_pk_change' => 'x'] + $p)['problems'], 'code'));
        // an acknowledgement of a day closed before the rekey does not settle it; one after it does
        Keys::settleChange($this->c, 20261201);
        $this->assertNotNull(Keys::changeStatement($this->c));
        Keys::settleChange($this->c, 20261202);
        $this->assertNull(Keys::changeStatement($this->c));
        $this->assertNull(Sql::state($this->c, Keys::CHANGE_SK));
        $this->assertArrayNotHasKey('install_pk_change', Report::payload($this->c, 20261201, 20261202));
    }

    public function testASecondRekeyBeforeTheAcknowledgementIsSignedByTheEarlierKey()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $a = Keys::installPublicKey($this->c);
        Keys::rekey($this->c);
        $c = Keys::rekey($this->c)['public_key'];
        $ch = Keys::changeStatement($this->c);
        $this->assertSame([$a, $c], [$ch['parent_pk'], $ch['new_pk']], 'from the key the receiving side last saw');
        $this->assertSame('ok', Verifier::verifyChange(['install_pk' => $c, 'env_id' => Sql::state($this->c, 'env_id'),
            'install_pk_change' => $ch]));
        // once settled, the next rekey is signed by the current key
        Keys::settleChange($this->c, 0, true);
        $d = Keys::rekey($this->c)['public_key'];
        $this->assertSame([$c, $d], [Keys::changeStatement($this->c)['parent_pk'], Keys::changeStatement($this->c)['new_pk']]);
    }

    public function testALostKeyGivesNoStatement()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        Keys::installPublicKey($this->c);
        Keys::rekey($this->c);
        $this->assertNotNull(Keys::changeStatement($this->c));
        // the key row is gone (restored without it, or deleted): a new key is made at the next use, with no statement
        $this->c->table('stat_state')->whereIn('name', [Keys::INSTALL_SK, Keys::INSTALL_PK])->delete();
        $p = Report::payload($this->c, 20261201, 20261201);
        $this->assertNotNull($p['install_pk']);
        $this->assertArrayNotHasKey('install_pk_change', $p);
        $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
        // a rekey without an openable key makes none either, and drops a stale one
        $this->c->table('stat_state')->where('name', Keys::INSTALL_SK)->update(['value' => 'not-a-key']);
        $r = Keys::rekey($this->c);
        $this->assertFalse($r['cross_signed']);
        $this->assertNull(Sql::state($this->c, Keys::CHANGE));
        $this->assertArrayNotHasKey('install_pk_change', Report::payload($this->c, 20261201, 20261201));
    }

    public function testABrokenStatementNeverStopsAReportOrARekey()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        // the earlier form {old, new, at, sig} is not sent
        $pk = Keys::installPublicKey($this->c);
        Sql::setState($this->c, Keys::CHANGE, Canonical::encode(['old' => 'x', 'new' => $pk, 'at' => 1, 'sig' => 'y']));
        $this->assertArrayNotHasKey('install_pk_change', Report::payload($this->c, 20261201, 20261201));
        foreach (['{', '[]', '{"parent_pk":1}', str_repeat('x', 300)] as $bad) {
            Sql::setState($this->c, Keys::CHANGE, $bad);
            Sql::setState($this->c, Keys::CHANGE_SK, 'not-a-key');
            $p = Report::payload($this->c, 20261201, 20261201);
            $this->assertArrayNotHasKey('install_pk_change', $p);
            $this->assertSame('ok', Verifier::verifyPayload($p)['signature']);
            Keys::settleChange($this->c, 20261201);
        }
        Sql::setState($this->c, Keys::CHANGE, '{');
        Sql::setState($this->c, Keys::CHANGE_SK, 'not-a-key');
        $r = Keys::rekey($this->c);
        $this->assertTrue($r['cross_signed'], 'signed by the current key');
        $this->assertSame($pk, Keys::changeStatement($this->c)['parent_pk']);
        // a statement for another env is not sent
        Sql::setState($this->c, 'env_id', Keys::uuid4());
        $this->assertNull(Keys::changeStatement($this->c));
    }

    public function testNewEnvironmentKeepsEarlierDaysVerifiable()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $old = (string)Sql::state($this->c, 'env_id');
        $r = Keys::newEnv($this->c);
        $this->assertSame($old, $r['parent_env_id']);
        $this->assertNotSame($old, $r['env_id']);
        $this->assertSame($old, Keys::envFor($this->c, 20261201));
        $this->assertSame($r['env_id'], Keys::envFor($this->c, 20261202));
        $this->stageDay(20261202);
        $this->closeThrough(20261201, 20261202);
        $this->assertSame('ok', Verifier::verify($this->c)['status']);
        $p = Report::payload($this->c, 20261201, 20261202);
        $this->assertSame($r['env_id'], $p['env_id']);
        $this->assertSame($old, $p['parent_env_id']);
        $this->assertSame($old, $p['days'][0]['env']);
        $this->assertArrayNotHasKey('env', $p['days'][1]);
        $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
        $this->assertNotNull(Canonical::encode($p));
    }
}
