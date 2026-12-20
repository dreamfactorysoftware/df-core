<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;

class CheckinTest extends StatsClosedTestCase
{
    private array $calls = [];
    private string $boxKp = '';
    private string $ackKp = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->calls = [];
        Checkin::$sender = function (string $url, string $body, array $headers, array $opts) {
            $this->calls[] = [$url, $body, $headers, $opts];

            return [500, ''];
        };
        $this->setConfig(['df.stats.checkin' => null]);   // as shipped: nothing configured
    }

    private function sentDir(): string
    {
        return Checkin::sentDir();
    }

    public function tearDown(): void
    {
        $this->rmrf($this->sentDir());
        parent::tearDown();
    }

    private function enable(callable $server): void
    {
        if (!function_exists('sodium_crypto_box_seal')) {
            $this->markTestSkipped('ext-sodium');
        }
        $this->boxKp = sodium_crypto_box_keypair();
        $this->ackKp = sodium_crypto_sign_keypair();
        $this->setConfig(['df.stats.checkin' => [
            'enabled'  => true,
            'url'      => 'https://reports.invalid/in',
            'keys'     => ['test-1' => base64_encode(sodium_crypto_box_publickey($this->boxKp))],
            'ack_keys' => ['test-ack' => base64_encode(sodium_crypto_sign_publickey($this->ackKp))],
        ]]);
        Checkin::$sender = function (string $url, string $body, array $headers, array $opts) use ($server) {
            $env = json_decode($body, true);
            $plain = sodium_crypto_box_seal_open(base64_decode($env['ct']), $this->boxKp);
            $this->calls[] = [$url, $env, $headers, $opts, $plain];

            return $server($plain, $headers);
        };
    }

    /** A signed acknowledgement of a plaintext, as the receiving side answers. */
    private function ack(string $plain, array $override = []): string
    {
        $p = json_decode($plain, true);
        $last = $p['days'][count($p['days']) - 1];
        $a = $override + ['ack_day' => $last['day'], 'ack_head' => $last['head'],
                'plaintext_sha256' => hash('sha256', $plain), 'server_time' => time(), 'kid' => 'test-ack'];
        $a['sig'] = base64_encode(sodium_crypto_sign_detached(Canonical::encode($a),
            sodium_crypto_sign_secretkey($this->ackKp)));

        return json_encode($a);
    }

    public function testNothingIsSentByDefault()
    {
        // the shipped defaults: both gates closed (DreamFactory's public keys are shipped, see ReportKeysTest)
        $this->assertFalse(Config::checkinEnabled());
        $this->assertSame('', Config::checkinUrl());
        $this->assertSame(Config::REPORT_KEYS, Config::checkinKeys());
        $this->assertSame(Config::ACK_KEYS, Config::ackKeys());
        $this->assertFalse(Checkin::enabled());
        foreach ([20261201, 20261202, 20261203] as $d) {
            $this->stageDay($d);
        }
        $rep = $this->closeThrough(20261201, 20261203);
        $this->assertCount(3, $rep['closed']);
        $lease = Lease::acquire($this->c, time() + 10 * 86400);
        $this->assertNull(Checkin::maybeSend($lease, time() + 10 * 86400, true));
        // one gate open is not enough
        $this->setConfig(['df.stats.checkin.enabled' => true, 'df.stats.checkin.url' => '']);
        $this->assertNull(Checkin::maybeSend($lease, time() + 10 * 86400, true));
        $this->closeThrough(20261201, 20261204);
        $this->setConfig(['df.stats.checkin.enabled' => false, 'df.stats.checkin.url' => 'https://reports.invalid/in']);
        $this->assertNull(Checkin::maybeSend($lease, time() + 10 * 86400, true));
        $this->closeThrough(20261201, 20261205);
        $this->assertSame([], $this->calls);
        $this->assertDirectoryDoesNotExist($this->sentDir());
        $this->assertNull(Sql::state($this->c, Checkin::STATE));
    }

    public function testSealedSignedReportWithSentCopyAndAcknowledgement()
    {
        $this->enable(fn(string $plain) => [200, $this->ack($plain)]);
        foreach ([20261201, 20261202] as $d) {
            $this->stageDay($d);
        }
        $this->closeThrough(20261201, 20261202);   // the rollup sends after closing
        $this->assertCount(1, $this->calls);
        [$url, $envelope, $headers, $opts, $plain] = $this->calls[0];
        $this->assertSame('https://reports.invalid/in', $url);
        $this->assertSame(['kid' => 'test-1', 'alg' => 'x25519-sealedbox'], array_diff_key($envelope, ['ct' => 1]));
        $this->assertSame(hash('sha256', $plain), $headers['X-DreamFactory-Report-Digest']);
        $this->assertStringStartsWith('DreamFactory/', $headers['User-Agent']);
        $this->assertTrue($opts['verify']);
        $p = json_decode($plain, true);
        $this->assertSame(['from' => 20261201, 'to' => 20261202], $p['period']);
        $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
        $this->assertSame('ok', Verifier::verifyPayload($p)['signature']);
        $this->assertStringNotContainsString('hidden_db_name', $plain);
        // the administrator can read exactly what was sent
        $this->assertSame($plain, file_get_contents($this->sentDir() . '/20261202.json'));
        $st = Checkin::state($this->c);
        $this->assertSame(20261202, $st['last_day_sent']);
        $this->assertSame($p['days'][1]['head'], $st['ack_head']);
        $this->assertSame(hash('sha256', $plain), $st['sent'][0]['sha256']);
        // not again within a day; afterwards only new days are sent
        $this->stageDay(20261203);
        $lease = Lease::acquire($this->c, (int)$st['last_ok_at'] + 3600);
        \DreamFactory\Core\Statistics\DayCloser::close($lease, 20261203, (int)$st['last_ok_at'] + 3600);
        $this->assertNull(Checkin::maybeSend($lease, (int)$st['last_ok_at'] + 3600));
        $this->assertCount(1, $this->calls);
        $r = Checkin::maybeSend($lease, (int)$st['last_ok_at'] + 86400);
        $this->assertTrue($r['sent']);
        $this->assertSame(1, $r['days']);
        $this->assertSame(['from' => 20261203, 'to' => 20261203], json_decode($this->calls[1][4], true)['period']);
    }

    public function testAcknowledgementMustEchoThePlaintextDigest()
    {
        $this->enable(fn(string $plain) => [200, $this->ack($plain, ['plaintext_sha256' => str_repeat('0', 64)])]);
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $st = Checkin::state($this->c);
        $this->assertSame('ack_digest_mismatch', $st['last_error']);
        $this->assertArrayNotHasKey('last_day_sent', $st);
        $first = (int)$st['backoff_until'] - (int)$st['last_error_at'];
        $this->assertSame(3600, $first);
        // backing off: nothing is attempted
        $lease = Lease::acquire($this->c, time() + 30 * 86400);
        $this->assertNull(Checkin::maybeSend($lease, (int)$st['last_error_at'] + 60));
        // the next failure doubles the wait
        Checkin::maybeSend($lease, (int)$st['backoff_until'] + 1);
        $st2 = Checkin::state($this->c);
        $this->assertSame(7200, (int)$st2['backoff_until'] - (int)$st2['last_error_at']);
        // an acknowledgement signed with another key, or for another head, is refused too
        $this->enable(fn(string $plain) => [200, $this->ack($plain, ['ack_head' => str_repeat('b', 64)])]);
        $r = Checkin::send($lease, time());
        $this->assertSame('ack_head_mismatch', $r['reason']);
    }

    public function testDaysPastTheRetentionPeriodAreLeftOut()
    {
        // 35 days closed while submission was off, then turned on more than 400 days later
        for ($d = 20261101; $d <= 20261130; $d++) {
            $this->bucket([], $d, 1);
        }
        for ($d = 20261201; $d <= 20261205; $d++) {
            $this->bucket([], $d, 1);
        }
        $this->assertCount(35, $this->closeThrough(20261101, 20261205)['closed']);
        $now = Sql::dayStart(20261120) + 400 * 86400 + 3600;
        $this->assertSame(20261120, \DreamFactory\Core\Statistics\Report::keptFrom($now));
        $lease = Lease::acquire($this->c, $now);
        \DreamFactory\Core\Statistics\Rollup::prune($lease, $now);
        $this->assertSame(0, (int)$this->c->table('stat_day')->where('day', '<', 20261120)->count());
        $this->assertSame(16, (int)$this->c->table('stat_day')->count());
        $this->assertSame(35, $this->rows('stat_chain'));

        // the report starts at the retention period and every day in it verifies
        $p = \DreamFactory\Core\Statistics\Report::payload($this->c, 20261101, 20261205, $now);
        $this->assertSame(['from' => 20261101, 'to' => 20261205], $p['period']);
        $this->assertSame(20261120, $p['days'][0]['day']);
        $this->assertCount(16, $p['days']);
        $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
        $this->assertSame(16, $p['summary']['requests']);

        // the first page starts there too, linked to the last day before it
        $this->enable(fn(string $plain) => [200, $this->ack($plain)]);
        $this->assertSame(20261120, Checkin::pendingDays($this->c, $now)[0]);
        $r = Checkin::send($lease, $now);
        $this->assertTrue($r['sent'], json_encode($r));
        $sent = json_decode($this->calls[0][4], true);
        $this->assertSame(['from' => 20261120, 'to' => 20261205], $sent['period']);
        $this->assertSame('ok', Verifier::verifyPayload($sent)['status']);
        $this->assertSame($this->c->table('stat_chain')->where('day', 20261119)->value('head'),
            $sent['days'][0]['prev_head']);
        $this->assertSame(20261205, Checkin::state($this->c)['last_day_sent']);

        // an installation whose last report is older than the retention period continues at its start
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_day_sent' => 20261110]));
        $this->assertSame(20261120, Checkin::pendingDays($this->c, $now)[0]);
    }

    public function testBacklogIsSentInBatchesOf31Days()
    {
        $this->enable(fn(string $plain) => [200, $this->ack($plain)]);
        $this->bucket([], 20261101, 1);
        $rep = $this->closeThrough(20261101, 20261205);
        $this->assertCount(35, $rep['closed']);
        $this->assertCount(1, $this->calls);
        $this->assertSame(['from' => 20261101, 'to' => 20261201], json_decode($this->calls[0][4], true)['period']);
        $st = Checkin::state($this->c);
        $this->assertSame(1, $st['backlog']);
        $lease = Lease::acquire($this->c, time() + 60 * 86400);
        $this->assertNull(Checkin::maybeSend($lease, (int)$st['last_ok_at'] + 300));
        $r = Checkin::maybeSend($lease, (int)$st['last_ok_at'] + 600);
        $this->assertSame(4, $r['days']);
        $this->assertSame(0, Checkin::state($this->c)['backlog']);
    }
}
