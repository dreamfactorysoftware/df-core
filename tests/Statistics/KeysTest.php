<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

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
        $old = Keys::installPublicKey($this->c);
        $r = Keys::rekey($this->c);
        $this->assertSame($old, $r['previous']);
        $this->assertTrue($r['cross_signed']);
        $this->assertSame($r['public_key'], Keys::installPublicKey($this->c));
        $ch = json_decode((string)Sql::state($this->c, 'install_pk_change'), true);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($ch['sig']),
            'df-stat-rekey:' . $r['public_key'], base64_decode($old)));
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
