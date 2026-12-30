<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\CheckinError;
use DreamFactory\Core\Statistics\DayFacts;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Support\Facades\Artisan;

class InterimTest extends InterimTestCase
{
    public function testTheRollupSendsTheRunningTotalsOfTheOpenDaysNewestFirst()
    {
        $t = $this->openDays();
        $rep = $this->runAt($t);
        $this->assertTrue($rep['interim']['sent'], json_encode($rep['interim']));
        $this->assertSame([], $this->got('daily'));
        [$plain] = $this->got('interim');
        $p = json_decode($plain, true);
        $this->assertSame('df-stat-interim', $p['payload']);
        $this->assertSame([self::D3, self::D2, self::D1], array_column($p['days'], 'day'));
        $this->assertSame(1, $p['seq']);
        $this->assertSame(Interim::EVERY_DEFAULT, $p['every']);
        $this->assertSame(DayFacts::VIEW_VERSION, $p['rv']);
        $this->assertEquals(['first_day' => self::D1, 'last_closed_day' => null, 'head' => null, 'ack_day' => null],
            $p['basis']);
        // the request carries the kind header, the digest and the same sealed form as the licence report
        $headers = $this->got[0][2];
        $this->assertSame('interim', $headers[Checkin::KIND_HEADER]);
        $this->assertSame(hash('sha256', $plain), $headers['X-DreamFactory-Report-Digest']);
        $this->assertTrue($this->got[0][3]['verify']);
        $this->assertSame((float)Interim::TIMEOUT, (float)$this->got[0][3]['timeout']);
        // D3 has twice the requests of D2 (see stageDay()), staged rows are counted as well as folded ones
        $byDay = array_column($p['days'], null, 'day');
        $this->assertSame(2 * $byDay[self::D2]['totals']['requests'], $byDay[self::D3]['totals']['requests']);
        $this->assertSame(10, $byDay[self::D2]['through_hour']);
        $this->assertSame(array_sum($byDay[self::D2]['request_hours']), $byDay[self::D2]['totals']['requests']);
        $this->assertSame('ok', $p['coverage']['hours']);
        // canonical, signed with the install key over the same message as the licence report
        $this->assertSame($plain, Canonical::encode($p));
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($p['signature']),
            Report::signedMessage($p), base64_decode($p['install_pk'])));
        // what was sent is kept, one file per document
        $this->assertSame($plain, file_get_contents(Interim::copyDir() . '/' . Sql::day($t) . '/1.json'));
        $st = Interim::state($this->c);
        $this->assertSame(1, $st['last_seq']);
        $this->assertSame($t, $st['last_ok_at']);
        $this->assertSame('stored', $st['last_status']);
        $this->assertArrayNotHasKey('prepared', $st);
        $this->assertNotContains('hidden_db_name', [$plain]);
        $this->assertStringNotContainsString('hidden_db_name', $plain);
    }

    public function testTheDocumentMatchesTheSchema()
    {
        if (!class_exists(\JsonSchema\Validator::class)) {
            $this->markTestSkipped('justinrainbow/json-schema');
        }
        $t = $this->openDays();
        $this->runAt($t);
        $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/interim-v1.schema.json'));
        unset($schema->{'$id'});   // resolve references inside the document only
        $v = new \JsonSchema\Validator();
        $data = json_decode($this->got('interim')[0]);
        $v->validate($data, $schema);
        $this->assertTrue($v->isValid(), json_encode($v->getErrors()));
        // strict: an added field or a node name is refused
        $bad = json_decode($this->got('interim')[0]);
        $bad->instance_id = 'x';
        $bad->days[0]->nodes->{'host.example'} = 1;
        $v = new \JsonSchema\Validator();
        $v->validate($bad, clone $schema);
        $this->assertFalse($v->isValid());
    }

    public function testTheProvisionalTotalsAreTheClosedDaysTotals()
    {
        $t = $this->openDays();
        $this->runAt($t);
        $byDay = array_column(json_decode($this->got('interim')[0], true)['days'], null, 'day');
        // the same rows closed: every total of the closed day is the provisional one (nothing arrived late)
        $closed = $this->runAt(Sql::dayStart(self::D3) + 86400 + 2 * 86400 + 60);
        $this->assertSame([self::D1, self::D2, self::D3], array_map('intval', $closed['closed']));
        foreach ([self::D1, self::D2, self::D3] as $d) {
            $facts = json_decode((string)$this->c->table('stat_chain')->where('day', $d)->value('day_facts'), true);
            foreach (DayFacts::SUM_VIEWS as $view) {
                $this->assertSame($facts['sum'][$view], $byDay[$d]['totals'][$view], "$d $view");
            }
            $this->assertSame($facts['unique_apis'], $byDay[$d]['totals']['unique_apis'], "$d unique_apis");
            $this->assertSame($facts['request_hours'], $byDay[$d]['request_hours'], "$d request_hours");
            $entries = (int)$this->c->table('stat_chain')->where('day', $d)->value('entries');
            $this->assertSame($entries, $byDay[$d]['totals']['entries'], "$d entries");
        }
    }

    public function testNothingIsSentWhenNothingChangedOrTheSlotIsDone()
    {
        $t = $this->openDays();
        $this->runAt($t);
        $this->assertCount(1, $this->got('interim'));
        // the same slot: nothing
        $this->assertSame('slot_done', $this->runAt($t + 300)['interim']['reason']);
        // the next slot with the same totals: nothing sent, the slot is done
        $next = $this->nextSlot($t);
        $this->assertSame('unchanged', $this->runAt($next + 60)['interim']['reason']);
        $this->assertSame('slot_done', $this->runAt($next + 400)['interim']['reason']);
        $this->assertCount(1, $this->got('interim'));
        // a new request in the slot after: sent, with the next seq
        $this->bucket([], self::D3, 13, 9);
        $after = $this->nextSlot($next + 60);
        $this->assertTrue($this->runAt($after + 60)['interim']['sent']);
        $p = json_decode($this->got('interim')[1], true);
        $this->assertSame(2, $p['seq']);
        $this->assertSame(13, array_column($p['days'], null, 'day')[self::D3]['through_hour']);
    }

    public function testADayThatClosesTriggersNothingAndAtMostFourDaysAreListed()
    {
        for ($d = 20261208; $d <= self::D3; $d++) {
            $this->bucket([], $d, 3);
        }
        Sql::setState($this->c, 'first_day', '20261208');
        $t = Sql::dayStart(self::D3) + 3600;
        // closing days is paused (for example after a failure): five days have rows, the newest four are listed, and
        // the report says why the older ones did not close
        Backoff::failed('close', 'error', null, $t);
        $this->runAt($t);
        $p = json_decode($this->got('interim')[0], true);
        $this->assertSame([self::D3, self::D2, self::D1, 20261209], array_column($p['days'], 'day'));
        $this->assertSame('backoff', $p['coverage']['close']);
        // 20261208 and 20261209 close and their licence report goes; the open days did not change: no interim report
        Backoff::succeeded('close');
        $rep = $this->runAt($t + 60);
        $this->assertSame([20261208, 20261209], array_map('intval', $rep['closed']));
        $this->assertSame('daily_attempted', $rep['interim']['reason']);
        $this->assertCount(1, $this->got('daily'));
        $rep = $this->runAt($this->nextSlot($t) + 60);
        $this->assertSame('unchanged', $rep['interim']['reason']);
        $this->assertCount(1, $this->got('interim'));
    }

    public function testTopNodes()
    {
        $keyed = ['other' => 5];
        for ($i = 0; $i < 25; $i++) {
            $keyed[sprintf('%012x', $i)] = 100 - $i;
        }
        $top = Interim::topNodes($keyed);
        $this->assertCount(Interim::NODES_TOP + 1, $top);
        $this->assertSame(5 + 80 + 79 + 78 + 77 + 76, $top['other']);
        $this->assertSame(100, $top['000000000000']);
        $this->assertArrayNotHasKey(sprintf('%012x', 20), $top);
        $this->assertSame(['other' => 0], Interim::topNodes([]));
    }

    public function testTheAnswerSetsTheCadenceAndTheDailySpreadWithinTheirLimits()
    {
        $t = $this->openDays();
        $this->interim = fn(string $plain) => [200, $this->interimAck($plain, ['interim_every' => 60,
            'daily_spread' => 999999])];
        $this->runAt($t);
        $st = Interim::state($this->c);
        $this->assertSame(Interim::EVERY_MIN, Interim::every($st));
        $this->assertSame(Checkin::SPREAD_MAX, Checkin::spreadMax($this->c, Checkin::state($this->c)));
        $this->assertSame('dreamfactory', Interim::status($this->c, $t)['every_source']);
        // a later answer moves it again; an answer without the fields keeps them
        $this->bucket([], self::D3, 14, 9);
        $this->interim = fn(string $plain) => [200, $this->interimAck($plain, ['interim_every' => 999999,
            'daily_spread' => 0])];
        $this->runAt($this->nextSlot($t, Interim::EVERY_MIN) + 1);
        $this->assertSame(Interim::EVERY_MAX, Interim::every(Interim::state($this->c)));
        $this->assertSame(0, Checkin::spreadMax($this->c, Checkin::state($this->c)));
        $this->assertNull(Interim::clampEvery(null));
        $this->assertSame(43200, Interim::clampEvery(43200));
        $this->assertSame(3600, Interim::clampSpread('3600'));
        $this->assertSame(0, Interim::clampSpread(-5));
        $this->assertNull(Interim::clampSpread('soon'));
    }

    public function testAnswersThatDoNotFitAreRefusedAndBackOff()
    {
        $t = $this->openDays();
        foreach ([
                     'ack_kind'            => ['kind' => 'daily'],
                     'ack_seq_mismatch'    => ['seq' => 7],
                     'ack_digest_mismatch' => ['plaintext_sha256' => str_repeat('0', 64)],
                     'ack_env_mismatch'    => ['env_id' => '00000000-0000-4000-8000-000000000000'],
                     'ack_status'          => ['status' => 'whatever'],
                 ] as $reason => $override) {
            $this->c->table('stat_state')->where('name', Interim::STATE)->delete();
            $this->interim = fn(string $plain) => [200, $this->interimAck($plain, $override)];
            $r = $this->runAt($t)['interim'];
            $this->assertSame($reason, $r['reason']);
            $st = Interim::state($this->c);
            $this->assertSame(Interim::BACKOFF_MIN, $st['backoff_until'] - $t);
        }
        // signed with another key
        $this->c->table('stat_state')->where('name', Interim::STATE)->delete();
        $this->interim = function (string $plain) {
            $p = json_decode($plain, true);
            $a = ['kind' => 'interim', 'env_id' => $p['env_id'], 'seq' => $p['seq'],
                'plaintext_sha256' => hash('sha256', $plain), 'status' => 'stored', 'kid' => 'test-ack'];
            $a['sig'] = base64_encode(sodium_crypto_sign_detached(Canonical::encode($a),
                sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair())));

            return [200, json_encode($a)];
        };
        $this->assertSame('ack_signature', $this->runAt($t)['interim']['reason']);
        // the licence report's check refuses an interim answer
        $this->expectException(CheckinError::class);
        $this->expectExceptionMessage('ack_kind');
        $ack = json_decode($this->dailyAck('{"days":[{"day":1,"head":"' . str_repeat('a', 64) . '"}]}',
            ['kind' => 'interim']), true);
        Checkin::checkAck($this->c, $ack, $ack['plaintext_sha256'], ['env_id' => 'x']);
    }

    public function testAReceiverThatDoesNotTakeInterimReportsIsAskedAgainADayLater()
    {
        $t = $this->openDays();
        foreach ([400, 404, 413, 415, 422] as $status) {
            $this->c->table('stat_state')->where('name', Interim::STATE)->delete();
            $this->interim = fn(string $plain) => [$status, ''];
            $this->assertSame('http_' . $status, $this->runAt($t)['interim']['reason']);
            $st = Interim::state($this->c);
            $this->assertSame(Interim::UNSUPPORTED_WAIT, $st['backoff_until'] - $t);
            $this->assertArrayNotHasKey('prepared', $st);
        }
        // busy: one hour, doubling to a day
        $this->c->table('stat_state')->where('name', Interim::STATE)->delete();
        $this->interim = fn(string $plain) => [503, ''];
        $waits = [];
        for ($i = 0; $i < 7; $i++) {
            $this->runAt($t);
            $st = Interim::state($this->c);
            $waits[] = $st['backoff_until'] - $t;
            // as when the wait has passed (the open days stay open meanwhile)
            $st['backoff_until'] = 0;
            Sql::setState($this->c, Interim::STATE, Canonical::encode($st));
        }
        $this->assertSame([3600, 7200, 14400, 28800, 57600, 86400, 86400], $waits);
        // the licence report never waits on it
        $this->assertNull(Backoff::active('send', $t));
        $this->assertSame([], Checkin::state($this->c));
    }

    public function testTheSentCopiesArePrunedByDayFolder()
    {
        $now = Sql::dayStart(self::D3);
        $old = Interim::copyDir() . '/' . Sql::day($now - (Interim::COPY_DAYS + 1) * 86400);
        $kept = Interim::copyDir() . '/' . Sql::day($now - (Interim::COPY_DAYS - 1) * 86400);
        foreach ([$old, $kept] as $d) {
            mkdir($d, 0775, true);
            file_put_contents($d . '/1.json', '{}');
        }
        $this->assertNotNull(Interim::writeCopy(5, $now, '{"a":1}'));
        $this->assertDirectoryDoesNotExist($old);
        $this->assertFileExists($kept . '/1.json');
        $this->assertSame('{"a":1}', file_get_contents(Interim::copyDir() . '/' . self::D3 . '/5.json'));
    }

    public function testADocumentLargerThanTheLimitIsNotBuilt()
    {
        $t = $this->openDays();
        // more groups than the cap, with and without the hour: too large, the interim channel waits an hour
        Interim::$groupCap = 1;
        $r = $this->runAt($t)['interim'];
        $this->assertSame('too_large', $r['reason']);
        $this->assertSame([], $this->got('interim'));
        $b = Backoff::active('interim', $t);
        $this->assertNotNull($b);
        $this->assertGreaterThanOrEqual($t + Interim::BACKOFF_MIN, $b['until']);
    }

    public function testNoInterimReportInRunsAClientWaitsFor()
    {
        $t = $this->openDays();
        $rep = $this->runAt($t, ['no_send' => true, 'send_overdue' => true]);
        $this->assertArrayNotHasKey('interim', $rep);
        $rep = $this->runAt($t, ['fold_only' => true]);
        $this->assertArrayNotHasKey('interim', $rep);
        $this->assertSame([], $this->got);
    }

    public function testARootRunAndAnInstallationWithoutIdentitySendNothing()
    {
        $t = $this->openDays();
        \DreamFactory\Core\Statistics\Journal::$mayCreate = false;
        $this->assertSame('root_run', $this->runAt($t)['interim']['reason']);
        \DreamFactory\Core\Statistics\Journal::$mayCreate = true;
        $lease = $this->lease($t);
        $this->c->table('stat_state')->where('name', 'env_id')->update(['value' => '']);
        $this->assertSame('no_identity', Interim::maybeSend($lease, Budget::unlimited(), $t)['reason']);
        $this->assertSame([], $this->got);
    }

    public function testTheCommandPrintsAndSendsTheInterimReport()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @mkdir($this->dir . '/storage/framework', 0775, true);
            $this->app->useStoragePath($this->dir . '/storage');
        }
        $this->stageDay((int)gmdate('Ymd'));
        Sql::setState($this->c, 'first_day', gmdate('Ymd'));
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'interim', '--dry-run' => true]));
        $out = Artisan::output();
        $this->assertStringContainsString('"payload": "df-stat-interim"', $out);
        $this->assertStringContainsString('Interim reports are sent to ' . Checkin::URL, $out);
        $this->assertSame([], $this->got);
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'interim']));
        $this->assertCount(1, $this->got('interim'));
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'status']));
        $this->assertMatchesRegularExpression('/interim report\s*\|\s*every 4 h \(until DreamFactory sets it\); ' .
            'last sent [0-9-]+ [0-9:]+Z; next after/', Artisan::output());
        $i = \DreamFactory\Core\Statistics\Statistics::integrity()['interim'];
        $this->assertSame(1, $i['last_seq']);
        $this->assertSame(Interim::EVERY_DEFAULT, $i['every']);
    }

    public function testSlotsArePerInstallationAndFollowTheCadence()
    {
        $env = (string)Sql::state($this->c, 'env_id');
        $p = Interim::phase($env, 14400);
        $this->assertGreaterThanOrEqual(0, $p);
        $this->assertLessThan(14400, $p);
        $now = Sql::dayStart(self::D3) + 5000;
        $s = Interim::slot($env, 14400, $now);
        $this->assertLessThanOrEqual($now, $s);
        $this->assertGreaterThan($now - 14400, $s);
        $this->assertSame(0, ($s - $p) % 14400);
        $this->assertSame($s + 14400, Interim::slot($env, 14400, $s + 14400));
        $this->assertNotSame(Interim::phase('a', 14400), Interim::phase('b', 14400));
    }
}
