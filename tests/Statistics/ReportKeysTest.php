<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Verifier;

/**
 * DreamFactory's public keys shipped for licence reports: their form, that configuration cannot replace them, and a
 * known-answer acknowledgement signed by DreamFactory that must verify with the shipped ack key.
 */
class ReportKeysTest extends StatsTestCase
{
    /** sha256 of each raw public key (first 16 hex), as recorded where the keys were made. */
    private const FINGERPRINTS = [
        'df-stat-seal-2026-12' => 'ac13b19f67efad00',
        'df-stat-ack-2026-12'  => '6d5eeb7b7a927f57',
    ];

    private function shipped(): array
    {
        return ['keys' => Config::REPORT_KEYS, 'ack_keys' => Config::ACK_KEYS];
    }

    private function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/../fixtures/stats/ack-production-kat.json'), true);
    }

    public function testShippedKeysHaveTheirFormAndFingerprints()
    {
        $s = $this->shipped();
        foreach ([$s['keys'], $s['ack_keys']] as $set) {
            $this->assertNotEmpty($set);
            foreach ($set as $kid => $b64) {
                // the offline acknowledgement line only carries ids of this form
                $this->assertMatchesRegularExpression('/^[A-Za-z0-9._-]{1,64}$/', $kid);
                $raw = base64_decode($b64, true);
                $this->assertNotFalse($raw, $kid);
                $this->assertSame(32, strlen($raw), $kid);
                $this->assertSame($b64, base64_encode($raw), $kid);
                $this->assertSame(self::FINGERPRINTS[$kid] ?? null, substr(hash('sha256', $raw), 0, 16), $kid);
            }
        }
        $this->assertSame([], array_intersect_key($s['keys'], $s['ack_keys']));
    }

    public function testConfigurationCannotReplaceTheKeysOrTheDestination()
    {
        $shipped = (require __DIR__ . '/../../config/df.php')['stats'];
        $this->assertArrayNotHasKey('checkin', $shipped);
        $this->assertSame('', $shipped['proxy']);
        foreach ([null, ['keys' => ['other' => base64_encode(str_repeat('k', 32))], 'ack_keys' => [],
                     'url' => 'https://elsewhere.invalid/in', 'enabled' => false]] as $block) {
            $this->setConfig(['df.stats.checkin' => $block]);
            $this->assertSame(Config::REPORT_KEYS, Config::checkinKeys());
            $this->assertSame(Config::ACK_KEYS, Config::ackKeys());
            $this->assertSame(['df-stat-seal-2026-12', Config::REPORT_KEYS['df-stat-seal-2026-12']],
                Checkin::sealingKey());
        }
        $this->assertSame('https://updates.dreamfactory.com/stat-report/v1', Checkin::URL);
        // the address appears nowhere else in the code, so nothing else can choose it
        $root = realpath(__DIR__ . '/../..');
        $hits = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src',
            \FilesystemIterator::SKIP_DOTS));
        foreach (array_merge(iterator_to_array($it), [new \SplFileInfo($root . '/config/df.php')]) as $f) {
            if ($f->isFile() && str_contains((string)file_get_contents($f->getPathname()), '/stat-report/')) {
                $hits[] = substr($f->getPathname(), strlen($root) + 1);
            }
        }
        $this->assertSame(['src/Statistics/Checkin.php'], $hits);
    }

    public function testNoTestKeyIsShipped()
    {
        $root = realpath(__DIR__ . '/../..');
        $files = [$root . '/config/df.php'];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src',
            \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
                $files[] = $f->getPathname();
            }
        }
        $this->assertGreaterThan(10, count($files));
        foreach ($files as $f) {
            $this->assertDoesNotMatchRegularExpression('/TEST-(x25519|ed25519)/i', file_get_contents($f), $f);
        }
        foreach (array_keys(Config::REPORT_KEYS + Config::ACK_KEYS) as $kid) {
            $this->assertStringStartsNotWith('test', strtolower($kid));
        }
    }

    public function testKnownAnswerAcknowledgementVerifiesWithTheShippedAckKey()
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            $this->markTestSkipped('ext-sodium');
        }
        $fx = $this->fixture();
        $ack = $fx['ack'];
        $data = Verifier::verifyAck($ack);
        $this->assertNotNull($data);
        $this->assertSame(20000101, $data['ack_day']);
        $this->assertSame(str_repeat('0', 64), $data['ack_head']);
        $this->assertSame('00000000-0000-4000-8000-000000000000', $data['env_id']);
        $line = Verifier::verifyAck($fx['line']);
        $this->assertNotNull($line);
        $this->assertSame(['env_id' => $data['env_id'], 'ack_day' => 20000101, 'ack_head' => $data['ack_head'],
            'kid' => 'df-stat-ack-2026-12'], $line);

        // any changed field, signature byte or key byte is refused
        foreach (['ack_day' => 20000102, 'ack_head' => str_repeat('0', 63) . '1',
                     'env_id' => '00000000-0000-4000-8000-000000000001', 'server_time' => 946684801,
                     'status' => 'stored', 'plaintext_sha256' => str_repeat('0', 64)] as $k => $v) {
            $this->assertNull(Verifier::verifyAck([$k => $v] + $ack), $k);
        }
        $this->assertNull(Verifier::verifyAck(['kid' => 'df-stat-seal-2026-12'] + $ack));
        $sig = base64_decode($ack['sig']);
        for ($i = 0; $i < strlen($sig); $i++) {
            $bad = $sig;
            $bad[$i] = chr(ord($bad[$i]) ^ 0x01);
            $this->assertNull(Verifier::verifyAck(['sig' => base64_encode($bad)] + $ack), 'sig byte ' . $i);
        }
        $pk = base64_decode(Config::ACK_KEYS['df-stat-ack-2026-12']);
        for ($i = 0; $i < strlen($pk); $i++) {
            $bad = $pk;
            $bad[$i] = chr(ord($bad[$i]) ^ 0x01);
            $this->assertNull(Verifier::verifyAck($ack, ['df-stat-ack-2026-12' => base64_encode($bad)]), 'key byte ' . $i);
            $this->assertNull(Verifier::verifyAck($fx['line'], ['df-stat-ack-2026-12' => base64_encode($bad)]));
        }
        $this->assertNull(Verifier::verifyAck(str_replace('day=20000101', 'day=20000102', $fx['line'])));
        $this->assertNull(Verifier::verifyAck(str_replace('kid=df-stat-ack-2026-12', 'kid=df-stat-ack-2026-11',
            $fx['line'])));
    }

    public function testReportsAreSealedToTheFirstShippedKey()
    {
        if (!function_exists('sodium_crypto_box_seal')) {
            $this->markTestSkipped('ext-sodium');
        }
        [$kid, $pk] = Checkin::sealingKey();
        $plain = '{"payload":"df-stat"}';
        $env = Checkin::seal($plain, $kid, $pk);
        $this->assertSame(['kid' => 'df-stat-seal-2026-12', 'alg' => 'x25519-sealedbox'],
            array_diff_key($env, ['ct' => 1]));
        // ephemeral public key (32 bytes) and authentication tag (16 bytes) around the plaintext
        $this->assertSame(strlen($plain) + SODIUM_CRYPTO_BOX_SEALBYTES, strlen(base64_decode($env['ct'], true)));
        $this->assertStringNotContainsString('df-stat', base64_decode($env['ct']));
    }
}
