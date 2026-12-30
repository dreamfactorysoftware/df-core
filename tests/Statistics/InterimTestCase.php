<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;

/**
 * Tests of the interim report: test report and acknowledgement keys, a receiving side that answers both kinds of
 * report (see $daily and $interim), and open days with stored rows.
 */
abstract class InterimTestCase extends StatsClosedTestCase
{
    protected const D1 = 20261210;
    protected const D2 = 20261211;
    protected const D3 = 20261212;

    /** Requests received: [kind ('daily' or 'interim'), plaintext, headers, options]. */
    protected array $got = [];
    protected string $boxKp = '';
    protected string $ackKp = '';
    /** Answer to a licence report: fn(string $plain): [status, body]. */
    protected ?\Closure $daily = null;
    /** Answer to an interim report: fn(string $plain): [status, body]. */
    protected ?\Closure $interim = null;

    public function setUp(): void
    {
        parent::setUp();
        if (!function_exists('sodium_crypto_box_seal')) {
            $this->markTestSkipped('ext-sodium');
        }
        $this->got = [];
        $this->boxKp = sodium_crypto_box_keypair();
        $this->ackKp = sodium_crypto_sign_keypair();
        Config::$testReportKeys = ['test-1' => base64_encode(sodium_crypto_box_publickey($this->boxKp))];
        Config::$testAckKeys = ['test-ack' => base64_encode(sodium_crypto_sign_publickey($this->ackKp))];
        $this->daily = fn(string $plain) => [200, $this->dailyAck($plain)];
        $this->interim = fn(string $plain) => [200, $this->interimAck($plain)];
        Checkin::$sender = function (string $url, string $body, array $headers, array $opts) {
            $env = json_decode($body, true);
            $plain = sodium_crypto_box_seal_open(base64_decode($env['ct']), $this->boxKp);
            $kind = ($headers[Checkin::KIND_HEADER] ?? '') === 'interim' ? 'interim' : 'daily';
            $this->got[] = [$kind, $plain, $headers, $opts];

            return $kind === 'interim' ? ($this->interim)($plain) : ($this->daily)($plain);
        };
        Sql::setState($this->c, 'first_day', (string)self::D1);
    }

    /** The plaintexts received of one kind. */
    protected function got(string $kind): array
    {
        return array_values(array_map(fn($g) => $g[1], array_filter($this->got, fn($g) => $g[0] === $kind)));
    }

    protected function sign(array $a): string
    {
        $a['sig'] = base64_encode(sodium_crypto_sign_detached(Canonical::encode($a),
            sodium_crypto_sign_secretkey($this->ackKp)));

        return json_encode($a);
    }

    /** A signed answer to a licence report. */
    protected function dailyAck(string $plain, array $override = []): string
    {
        $p = json_decode($plain, true);
        $last = $p['days'][count($p['days']) - 1];

        return $this->sign($override + ['ack_day' => $last['day'], 'ack_head' => $last['head'],
                'plaintext_sha256' => hash('sha256', $plain), 'server_time' => time(), 'kid' => 'test-ack']);
    }

    /** A signed answer to an interim report. */
    protected function interimAck(string $plain, array $override = []): string
    {
        $p = json_decode($plain, true);

        return $this->sign($override + ['kind' => 'interim', 'env_id' => $p['env_id'], 'seq' => $p['seq'],
                'plaintext_sha256' => hash('sha256', $plain), 'status' => 'stored', 'server_time' => time(),
                'kid' => 'test-ack']);
    }

    /** Stages requests for the three open days of noon of D3 (D3 has twice as many) and folds part of them. */
    protected function openDays(): int
    {
        $this->stageDay(self::D1);
        $this->stageDay(self::D2);
        $t = Sql::dayStart(self::D3) + 12 * 3600;
        Rollup::$dbNow = $t;
        // D1 and D2 folded into hourly rows, D3 still staged
        $lease = $this->lease($t);
        while (Rollup::foldBatch($lease, $t) > 0) {
        }
        $lease->release($t);
        $this->stageDay(self::D3, 2);

        return $t;
    }

    /** A rollup run at $t (no fold limit, forced), as the rollup runner does. */
    protected function runAt(int $t, array $opts = []): array
    {
        Rollup::$dbNow = $t;

        return Rollup::maybeRun(Budget::unlimited(), ['now' => $t, 'force' => true] + $opts) ?? [];
    }

    /** The start of the next interim slot after $t. */
    protected function nextSlot(int $t, ?int $every = null): int
    {
        $every ??= Interim::EVERY_DEFAULT;

        return Interim::slot((string)Sql::state($this->c, 'env_id'), $every, $t) + $every;
    }
}
