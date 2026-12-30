<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\CheckinError;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;
use Illuminate\Support\Facades\Artisan;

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
    }

    private function sentDir(): string
    {
        return Checkin::sentDir();
    }


    private function enable(callable $server): void
    {
        if (!function_exists('sodium_crypto_box_seal')) {
            $this->markTestSkipped('ext-sodium');
        }
        $this->boxKp = sodium_crypto_box_keypair();
        $this->ackKp = sodium_crypto_sign_keypair();
        Config::$testReportKeys = ['test-1' => base64_encode(sodium_crypto_box_publickey($this->boxKp))];
        Config::$testAckKeys = ['test-ack' => base64_encode(sodium_crypto_sign_publickey($this->ackKp))];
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

    public function testReportsGoToDreamFactoryWhateverTheConfigurationSays()
    {
        // the settings of earlier builds (a switch, an address, other keys) are not read
        $this->setConfig(['df.stats.checkin' => ['enabled' => false, 'url' => 'https://elsewhere.invalid/in',
            'keys' => ['other' => base64_encode(str_repeat('k', 32))], 'ack_keys' => []]]);
        $this->assertSame('https://updates.dreamfactory.com/stat-report/v1', Checkin::URL);
        $this->assertSame(Config::REPORT_KEYS, Config::checkinKeys());
        $this->assertSame(Config::ACK_KEYS, Config::ackKeys());
        foreach ([20261201, 20261202, 20261203] as $d) {
            $this->stageDay($d);
        }
        $rep = $this->closeThrough(20261201, 20261203);
        $this->assertCount(3, $rep['closed']);
        // the rollup sends at its end, sealed to DreamFactory's shipped key
        $this->assertCount(1, $this->calls);
        [$url, $body, $headers] = $this->calls[0];
        $this->assertSame(Checkin::URL, $url);
        $envelope = json_decode($body, true);
        $this->assertSame(['kid' => 'df-stat-seal-2026-12', 'alg' => Checkin::ALG],
            array_diff_key($envelope, ['ct' => 1]));
        $this->assertSame(64, strlen($headers['X-DreamFactory-Report-Digest']));
        $this->assertFileExists($this->sentDir() . '/20261203.json');
        // the answer here was 500: a failure, retried after the backoff
        $st = Checkin::state($this->c);
        $this->assertSame(1, $st['fails']);
        $this->assertSame('http_500', $st['last_error']);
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
        $this->assertSame(Checkin::URL, $url);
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
        // 35 days closed, then the first report more than 400 days later (an installation without internet access
        // that is connected later)
        for ($d = 20261101; $d <= 20261130; $d++) {
            $this->bucket([], $d, 1);
        }
        for ($d = 20261201; $d <= 20261205; $d++) {
            $this->bucket([], $d, 1);
        }
        $this->assertCount(35, $this->closeQuietly(20261101, 20261205)['closed']);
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

    /** Closes days with the report held back (as while backing off), then forgets the report state. */
    private function closeQuietly(int $firstDay, int $lastDay): array
    {
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => time() + 3650 * 86400]));
        $rep = $this->closeThrough($firstDay, $lastDay);
        $this->c->table('stat_state')->where('name', Checkin::STATE)->delete();

        return $rep;
    }

    /** Closes $days without sending, then answers with $server; returns a lease at time(). */
    private function closedThenEnabled(array $days, callable $server): Lease
    {
        foreach ($days as $d) {
            $this->stageDay($d);
        }
        $this->closeQuietly($days[0], $days[count($days) - 1]);
        $this->assertSame([], $this->calls);
        $this->enable($server);
        Sql::connection();   // statements of this connection respect the run's time limit

        return Lease::acquire($this->c, time());
    }

    public function testRunsWithATimeLimitLeaveTheSendingToTheScheduler()
    {
        $lease = $this->closedThenEnabled([20261201, 20261202], fn(string $plain) => [200, $this->ack($plain)]);
        $now = time();
        // the closed days are pending and the last report went out 70 minutes ago, so this one is due (an hour after
        // the last one) but not overdue
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_ok_at' => $now - Checkin::MIN_GAP - 600,
            'last_day_sent' => 20261130]));
        // a scheduled run looked a few minutes ago: a run started from a web request sends nothing
        Sql::setState($this->c, Checkin::SCHEDULED, (string)($now - 600));
        $this->assertNull(Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, $now)));
        $this->assertSame([], $this->calls);
        // the scheduled run notes itself and asks for the rollup, which sends without a time limit
        $this->assertTrue(Checkin::scheduledRun($now + 60));
        $this->assertSame((string)($now + 60), Sql::state($this->c, Checkin::SCHEDULED));
        $r = Checkin::maybeSend($lease, $now + 60);
        $this->assertTrue($r['sent']);
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
        // no licence report due any more; the scheduled run still asks for a rollup while the slot of the interim
        // report is due, and no longer once it is done
        $this->assertFalse(Checkin::due($this->c, Checkin::state($this->c), $now + 120));
        $this->assertTrue(Checkin::scheduledRun($now + 120));
        $env = (string)Sql::state($this->c, 'env_id');
        Sql::setState($this->c, \DreamFactory\Core\Statistics\Interim::STATE, Canonical::encode(['slot' =>
            \DreamFactory\Core\Statistics\Interim::slot($env, \DreamFactory\Core\Statistics\Interim::EVERY_DEFAULT,
                $now + 120)]));
        $this->assertFalse(Checkin::scheduledRun($now + 120));
        // no scheduled run for more than an hour: runs with a time limit send again
        $this->stageDay(20261203);
        \DreamFactory\Core\Statistics\DayCloser::close($lease, 20261203, $now + 120);
        $later = $now + 120 + Checkin::SCHEDULER_WINDOW + 1;
        $r = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, $later));
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertCount(2, $this->calls);
    }

    public function testAScheduledRunThatDoesNotSendDoesNotHoldBackAnOverdueReport()
    {
        // a scheduler runs (for example as a user that cannot reach the destination) but no report left for two days
        $lease = $this->closedThenEnabled([20261201, 20261202], fn(string $plain) => [200, $this->ack($plain)]);
        $now = time();
        Sql::setState($this->c, Checkin::STATE, Canonical::encode([
            'last_ok_at' => $now - Checkin::MIN_GAP - Checkin::OVERDUE_AFTER - 60, 'last_day_sent' => 20261130]));
        Sql::setState($this->c, Checkin::SCHEDULED, (string)($now - 300));
        $r = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, $now));
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
        // the backoff still applies: an overdue report that fails is not tried again by every run
        $this->stageDay(20261203);
        \DreamFactory\Core\Statistics\DayCloser::close($lease, 20261203, $now);
        $st = Checkin::state($this->c);
        $st['last_ok_at'] = $now - Checkin::MIN_GAP - Checkin::OVERDUE_AFTER - 60;
        $st['backoff_until'] = $now + 600;
        Sql::setState($this->c, Checkin::STATE, Canonical::encode($st));
        $this->assertNull(Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, $now)));
        $this->assertNull(Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, $now, false,
            true)));
        $this->assertCount(1, $this->calls);
    }

    public function testOverdueMeansDueForADayWithClosedDaysPending()
    {
        $lease = $this->closedThenEnabled([20261201, 20261202], fn(string $plain) => [200, $this->ack($plain)]);
        $lease->release(time());
        // never sent: due this installation's spread after the oldest pending day may close (two days after it ends),
        // overdue a day later
        $closes = \DreamFactory\Core\Statistics\Sql::dayStart(20261201) + 86400 +
            \DreamFactory\Core\Statistics\DayCloser::CLOSE_AFTER + Checkin::spread($this->c, []);
        $this->assertFalse(Checkin::overdue($this->c, [], $closes + Checkin::OVERDUE_AFTER - 1));
        $this->assertTrue(Checkin::overdue($this->c, [], $closes + Checkin::OVERDUE_AFTER));
        // sent before: from MIN_GAP after the last success
        $now = $closes + 10 * 86400;
        $st = ['last_ok_at' => $now - Checkin::MIN_GAP - Checkin::OVERDUE_AFTER + 1, 'last_day_sent' => 20261130];
        $this->assertFalse(Checkin::overdue($this->c, $st, $now));
        $st['last_ok_at'] -= 1;
        $this->assertTrue(Checkin::overdue($this->c, $st, $now));
        // backing off, or nothing pending: not overdue
        $this->assertFalse(Checkin::overdue($this->c, $st + ['backoff_until' => $now + 1], $now));
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_day_sent' => 20261202] + $st));
        $this->assertFalse(Checkin::overdue($this->c, Checkin::state($this->c), $now));
    }

    public function testScheduledRunSendsADueReport()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // a scheduler that may create files: as root, only on a storage tree root owns
            @mkdir($this->dir . '/storage/framework', 0775, true);
            $this->app->useStoragePath($this->dir . '/storage');
        }
        foreach ([20261201, 20261202] as $d) {
            $this->stageDay($d);
        }
        $this->closeQuietly(20261201, 20261202);
        // the rollup itself is not due for a while
        Sql::setState($this->c, Lease::NEXT_AT, (string)(time() + 240));
        $this->enable(fn(string $plain) => [200, $this->ack($plain)]);
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'rollup', '--scheduled' => true]));
        $this->assertCount(1, $this->calls);
        $this->assertSame(Checkin::URL, $this->calls[0][0]);
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
        $this->assertNotNull(Sql::state($this->c, Checkin::SCHEDULED));
        $this->assertFileExists($this->dir . '/storage/framework/stats-sent/20261202.json');
        // the next scheduled run finds nothing due and leaves the rollup to its schedule
        Sql::setState($this->c, Lease::NEXT_AT, (string)(time() + 240));
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'rollup', '--scheduled' => true]));
        $this->assertCount(1, $this->calls);
    }

    public function testCommandsSayWhereReportsGoAndHowToSendThemWithoutInternetAccess()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // as root, df:stats sends only on a storage tree root owns
            @mkdir($this->dir . '/storage/framework', 0775, true);
            $this->app->useStoragePath($this->dir . '/storage');
        }
        $this->closedThenEnabled([20261201], fn(string $plain) => [503, ''])->release(time());
        $this->assertSame(1, Artisan::call('df:stats', ['action' => 'checkin']));
        $out = Artisan::output();
        $this->assertStringContainsString('could not be sent to ' . Checkin::URL, $out);
        $this->assertStringContainsString('php artisan df:stats export --sealed --out=<file>', $out);
        $this->assertStringContainsString('support@dreamfactory.com', $out);
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'status']));
        $out = Artisan::output();
        $this->assertMatchesRegularExpression('/licence report\s*\|\s*sent to ' . preg_quote(Checkin::URL, '/') .
            ' after each day closes; not sent yet/', $out);
        $this->assertMatchesRegularExpression('/interim report\s*\|\s*every 4 h \(until DreamFactory sets it\); not ' .
            'sent yet; next after [0-9-]+ [0-9:]+Z/', $out);
        $this->assertMatchesRegularExpression('/last attempt\s*\|\s*failed \(http_503\) at [0-9-]+ [0-9:]+Z; ' .
            'next attempt after/', $out);
        $this->assertStringContainsString('without internet access', $out);
    }

    public function testRootScheduledRunLeavesTheSendingToWebRuns()
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || @fileowner(storage_path()) === 0) {
            $this->markTestSkipped('needs a root run on a storage tree owned by another user');
        }
        // the Docker image: cron runs the scheduler as root, the web server owns storage
        foreach ([20261201, 20261202] as $d) {
            $this->stageDay($d);
        }
        $this->closeQuietly(20261201, 20261202);
        $this->enable(fn(string $plain) => [200, $this->ack($plain)]);
        Sql::setState($this->c, Lease::NEXT_AT, (string)(time() + 240));
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'rollup', '--scheduled' => true]));
        $this->assertFalse(\DreamFactory\Core\Statistics\Journal::mayCreate());
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'rollup', '--force' => true]));
        // neither run sent, counted a failure or noted itself as the scheduler; the rollup is due for the next run
        $this->assertSame([], $this->calls);
        $this->assertNull(Sql::state($this->c, Checkin::STATE));
        $this->assertNull(Sql::state($this->c, Checkin::SCHEDULED));
        $this->assertTrue(Lease::dueAt((int)Sql::state($this->c, Lease::NEXT_AT), time()));
        [$code] = [Artisan::call('df:stats', ['action' => 'checkin'])];
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Run it as the user of the web server', Artisan::output());
        $this->assertNull(Sql::state($this->c, Checkin::STATE));
        // a web worker sends within its time limit
        \DreamFactory\Core\Statistics\Journal::$mayCreate = true;
        $lease = Lease::acquire($this->c, time());
        $r = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, time()));
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
    }

    public function testRunThatCannotKeepTheSentCopyLeavesADueReportToTheNextRun()
    {
        // the Docker image: cron runs the scheduler as root every 5 minutes, and web requests start the other runs
        $this->closedThenEnabled([20261201, 20261202], fn(string $plain) => [200, $this->ack($plain)])
            ->release(time() + 240);
        $root = fn() => Rollup::maybeRun(Budget::unlimited(), ['force' => true, 'lock_required' => false]);
        $due = fn() => Lease::dueAt((int)Sql::state($this->c, Lease::NEXT_AT), time());
        Journal::$mayCreate = false;
        // while the report is not due (backing off) such a run keeps the usual schedule
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['backoff_until' => time() + 3600]));
        $this->assertNotNull($root());
        $this->assertFalse($due());
        Sql::setState($this->c, Lease::NEXT_AT, (string)(time() + 240));
        $this->c->table('stat_state')->where('name', Checkin::STATE)->delete();
        // with a report due it sends nothing and makes the rollup due at once
        $this->assertNotNull($root());
        $this->assertSame([], $this->calls);
        $this->assertNull(Sql::state($this->c, Checkin::STATE));
        $this->assertTrue($due());
        // so the next run started from a web request runs the rollup and sends
        Journal::$mayCreate = true;
        $rep = Sql::withDeadline(Sql::WEB_RUN_SECONDS,
            fn() => Rollup::maybeRun(new Budget(2000), ['inline' => true, 'lock_required' => false]));
        $this->assertNotNull($rep);
        $this->assertCount(1, $this->calls);
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
        $this->assertFalse($due());
        // nothing due any more: the next run as root keeps the usual schedule
        Journal::$mayCreate = false;
        $this->assertNotNull($root());
        $this->assertFalse($due());
        $this->assertCount(1, $this->calls);
    }

    public function testRequestInARunWithATimeLimitGetsOnlyTheTimeLeft()
    {
        $lease = $this->closedThenEnabled([20261201, 20261202, 20261203],
            fn(string $plain) => [200, $this->ack($plain)]);
        Checkin::$pageBytesLimited = 1;   // one day per page in such runs
        $t0 = microtime(true);
        $r = Sql::withDeadline(Sql::WEB_RUN_SECONDS, fn() => Checkin::maybeSend($lease, time()));
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertSame(1, $r['days']);
        $opts = $this->calls[0][3];
        $this->assertLessThanOrEqual(Sql::WEB_RUN_SECONDS - Checkin::RESERVE, $opts['timeout']);
        $this->assertGreaterThanOrEqual(Checkin::MIN_REQUEST, $opts['timeout']);
        $this->assertLessThanOrEqual($opts['timeout'], $opts['connect_timeout']);
        $this->assertLessThan(Sql::WEB_RUN_SECONDS, microtime(true) - $t0);
        $st = Checkin::state($this->c);
        $this->assertSame(20261201, $st['last_day_sent']);
        $this->assertSame(1, $st['backlog']);
        // without a time limit: the configured timeout and a full page
        $r = Checkin::send($lease, time());
        $this->assertSame(2, $r['days']);
        $this->assertSame(20.0, $this->calls[1][3]['timeout']);
        $this->assertSame(5.0, $this->calls[1][3]['connect_timeout']);
        $this->assertSame(0, Checkin::state($this->c)['backlog']);
    }

    public function testSlowAnswerInARunWithATimeLimitIsStoredAsAFailureWithinTheLimit()
    {
        $lease = $this->closedThenEnabled([20261201], function () {
            return [200, ''];
        });
        // the receiving side answers after the client gave up: the request ends when the time left is used
        Checkin::$sender = function (string $url, string $body, array $headers, array $opts) {
            $this->calls[] = [$url, $body, $headers, $opts];
            usleep((int)($opts['timeout'] * 1e6));
            throw new \RuntimeException('Operation timed out');
        };
        $now = time();
        $t0 = microtime(true);
        $r = Sql::withDeadline(2.5, fn() => Checkin::maybeSend($lease, $now));
        $elapsed = microtime(true) - $t0;
        $this->assertFalse($r['sent']);
        $this->assertSame('RuntimeException', $r['reason']);
        $this->assertLessThanOrEqual(2.5 - Checkin::RESERVE + 0.2, $elapsed);
        $st = Checkin::state($this->c);
        $this->assertSame(1, $st['fails']);
        $this->assertSame($now + Checkin::BACKOFF_MIN, $st['backoff_until']);
        // backing off: the next runs do not try
        $this->assertNull(Sql::withDeadline(2.5, fn() => Checkin::maybeSend($lease, $now + 300)));
        $this->assertCount(1, $this->calls);
    }

    public function testSlowReceiverOverHttpIsGivenUpWithinTheRunLimit()
    {
        if (!function_exists('proc_open') || !function_exists('fsockopen')) {
            $this->markTestSkipped('proc_open');
        }
        $lease = $this->closedThenEnabled([20261201], fn(string $plain) => [200, $this->ack($plain)]);
        // a receiving side on the loopback address that answers after 8 seconds
        $router = $this->dir . '/slow.php';
        file_put_contents($router, '<?php usleep(8000000); echo "{}";');
        $port = random_int(20000, 60000);
        $proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $up = false;
        for ($i = 0; $i < 60 && !$up; $i++) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            $up = $fp !== false;
            $up ? fclose($fp) : usleep(50000);
        }
        try {
            if (!$up) {
                $this->markTestSkipped('no local HTTP server');
            }
            // the real HTTP client, with the request sent to the local server instead of DreamFactory
            Checkin::$sender = null;
            $curl = new \GuzzleHttp\Handler\CurlHandler();
            Checkin::$handler = fn($request, array $options) => $curl($request->withUri(
                new \GuzzleHttp\Psr7\Uri('http://127.0.0.1:' . $port . '/in')), $options);
            $now = time();
            $t0 = microtime(true);
            $r = Sql::withDeadline(2.5, fn() => Checkin::maybeSend($lease, $now));
            $elapsed = microtime(true) - $t0;
            $this->assertFalse($r['sent']);
            $this->assertSame('timeout', $r['reason']);
            $this->assertLessThan(2.5 - Checkin::RESERVE + 0.3, $elapsed);
            $st = Checkin::state($this->c);
            $this->assertSame(1, $st['fails']);
            $this->assertSame($now + Checkin::BACKOFF_MIN, $st['backoff_until']);
        } finally {
            \DreamFactory\Core\Testing\ReportStandIn::bind();
            proc_terminate($proc, 9);
            proc_close($proc);
        }
    }

    public function testReportReachesTheReceiverThroughAnHttpProxy()
    {
        if (!function_exists('openssl_pkey_new') || !function_exists('proc_open')) {
            $this->markTestSkipped('openssl and proc_open');
        }
        // one process that is the proxy (its answer to CONNECT has a status line only, as most proxies send) and,
        // in the tunnel, the receiving side with a certificate for localhost
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 1);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $keyPem);
        file_put_contents($this->dir . '/ca.pem', $pem);
        file_put_contents($this->dir . '/server.pem', $pem . $keyPem);
        $script = <<<'PHP'
            $ctx = stream_context_create(["ssl" => ["local_cert" => $argv[1], "verify_peer" => false]]);
            $s = stream_socket_server("tcp://127.0.0.1:0", $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
            echo parse_url("tcp://" . stream_socket_get_name($s, false), PHP_URL_PORT), "\n";
            $c = stream_socket_accept($s, 10);
            $head = function () use ($c) {
                for ($d = ""; !str_ends_with($d, "\r\n\r\n") && ($b = fread($c, 1)) !== false && $b !== "";) { $d .= $b; }
                return $d;
            };
            echo strtok($head(), "\r"), "\n";
            fwrite($c, "HTTP/1.1 200 Connection established\r\n\r\n");
            stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            echo strtok($head(), "\r"), "\n";
            fwrite($c, "HTTP/1.1 200 OK\r\nContent-Type: " . $argv[2] . "\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
            fread($c, 4096);
            PHP;
        // a JSON answer is taken; any other answer from inside the tunnel is still refused
        foreach (['application/json' => null, 'text/html' => 'answer_not_json'] as $type => $refused) {
            $p = proc_open([PHP_BINARY, '-r', $script, $this->dir . '/server.pem', $type],
                [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            $port = (int)trim((string)fgets($pipes[1]));
            $this->assertGreaterThan(0, $port);
            $url = 'https://localhost:' . $port . '/in';
            $opts = ['proxy' => 'http://127.0.0.1:' . $port, 'verify' => $this->dir . '/ca.pem']
                + Checkin::requestOptions($url, 5.0, 2.0);
            $why = null;
            $r = null;
            try {
                $r = (new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create(
                    new \GuzzleHttp\Handler\CurlHandler())]))->request('POST', $url, $opts + ['body' => 'x']);
            } catch (\Throwable $e) {
                $why = $e;
                while ($why !== null && !$why instanceof CheckinError) {
                    $why = $why->getPrevious();
                }
                $why = $why === null ? get_class($e) . ': ' . $e->getMessage() : $why->getMessage();
            }
            $lines = explode("\n", trim((string)stream_get_contents($pipes[1])));
            proc_terminate($p, 9);
            proc_close($p);
            $this->assertSame('CONNECT localhost:' . $port . ' HTTP/1.1', $lines[0]);
            $this->assertSame('POST /in HTTP/1.1', $lines[1] ?? '');
            $this->assertSame($refused, $why);
            $this->assertSame($refused === null ? '{}' : null, $r === null ? null : (string)$r->getBody());
        }
    }

    /** Runs $fn with $handler as the HTTP client's handler instead of the test stand-in. */
    private function withHandler(callable $handler, callable $fn): mixed
    {
        Checkin::$sender = null;
        Checkin::$handler = $handler;
        try {
            return $fn();
        } finally {
            \DreamFactory\Core\Testing\ReportStandIn::bind();
        }
    }

    public function testRequestOptionsAndProxies()
    {
        $keep = [$_SERVER, $_ENV];
        try {
            foreach (['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy', 'NO_PROXY', 'no_proxy'] as $k) {
                unset($_SERVER[$k], $_ENV[$k]);
                putenv($k);
            }
            $o = Checkin::requestOptions(Checkin::URL, 2.0, 1.0);
            $this->assertTrue($o['verify']);
            $this->assertFalse($o['allow_redirects']);
            $this->assertSame([2.0, 1.0], [$o['timeout'], $o['connect_timeout']]);
            $this->assertSame([Checkin::class, 'checkHeaders'], $o['on_headers']);
            $this->assertSame(Checkin::MAX_ANSWER, $o['curl'][CURLOPT_MAXFILESIZE]);
            $this->assertArrayNotHasKey('proxy', $o);
            // certificates: the CA file of the system, and on Windows (no CA file in PHP) the Windows store
            Checkin::$windows = false;
            $this->assertArrayNotHasKey(CURLOPT_SSL_OPTIONS, Checkin::requestOptions(Checkin::URL, 2, 1)['curl']);
            Checkin::$windows = true;
            $this->assertSame('', trim((string)ini_get('curl.cainfo')));
            $o = Checkin::requestOptions(Checkin::URL, 2, 1);
            $this->assertTrue($o['verify']);
            $this->assertSame(CURLSSLOPT_NATIVE_CA, $o['curl'][CURLOPT_SSL_OPTIONS]);
            $this->assertSame(Checkin::MAX_ANSWER, $o['curl'][CURLOPT_MAXFILESIZE]);
            Checkin::reset();
            $this->assertSame(PHP_OS_FAMILY === 'Windows', Checkin::$windows);
            // the standard variables of the environment
            $_SERVER['HTTPS_PROXY'] = 'http://proxy.corp.example:3128';
            $this->assertSame('http://proxy.corp.example:3128', Checkin::requestOptions(Checkin::URL, 2, 1)['proxy']);
            unset($_SERVER['HTTPS_PROXY']);
            putenv('all_proxy=socks5h://10.0.0.9:1080');
            $this->assertSame('socks5h://10.0.0.9:1080', Checkin::proxyFor('updates.dreamfactory.com'));
            putenv('all_proxy');
            $_ENV['https_proxy'] = 'http://10.0.0.8:8080';
            foreach (['*', 'dreamfactory.com', '.dreamfactory.com', 'localhost, *.dreamfactory.com',
                         'updates.dreamfactory.com:443'] as $no) {
                $_SERVER['NO_PROXY'] = $no;
                $this->assertSame('', Checkin::proxyFor('updates.dreamfactory.com'), $no);
            }
            foreach (['localhost,127.0.0.1', 'factory.com', 'updates.dreamfactory.co'] as $no) {
                $_SERVER['NO_PROXY'] = $no;
                $this->assertSame('http://10.0.0.8:8080', Checkin::proxyFor('updates.dreamfactory.com'), $no);
            }
            // DF_STATS_PROXY wins and is used as given
            $_SERVER['NO_PROXY'] = '*';
            $this->setConfig(['df.stats.proxy' => 'http://stats-proxy.example:8080']);
            $this->assertSame('http://stats-proxy.example:8080', Checkin::requestOptions(Checkin::URL, 2, 1)['proxy']);
        } finally {
            [$_SERVER, $_ENV] = $keep;
            putenv('all_proxy');
        }
    }

    public function testAnswersAreCheckedBeforeTheirBodyIsRead()
    {
        $r = fn(int $status, array $h) => new \GuzzleHttp\Psr7\Response($status, $h);
        Checkin::checkHeaders($r(200, ['Content-Type' => 'application/json']));
        Checkin::checkHeaders($r(200, ['Content-Type' => 'application/json; charset=utf-8',
            'Content-Length' => '900']));
        Checkin::checkHeaders($r(503, ['Content-Type' => 'text/html']));
        foreach ([[200, ['Content-Type' => 'text/html; charset=utf-8'], 'answer_not_json'],
                     [200, [], 'answer_not_json'],
                     [200, ['Content-Type' => 'application/json', 'Content-Length' => '70000'], 'answer_too_large'],
                     [503, ['Content-Length' => (string)(Checkin::MAX_ANSWER + 1)], 'answer_too_large'],
                 ] as [$st, $h, $why]) {
            try {
                Checkin::checkHeaders($r($st, $h));
                $this->fail(json_encode([$st, $h]));
            } catch (\DreamFactory\Core\Statistics\CheckinError $e) {
                $this->assertSame($why, $e->getMessage());
            }
        }
    }

    public function testFailuresHaveShortReasons()
    {
        $req = new \GuzzleHttp\Psr7\Request('POST', Checkin::URL);
        $c = fn(int $errno, string $msg) => new \GuzzleHttp\Exception\ConnectException($msg, $req, null,
            ['errno' => $errno]);
        $cases = [
            'dns'              => $c(6, 'cURL error 6: Could not resolve host: updates.dreamfactory.com'),
            'dns_timeout'      => $c(28, 'cURL error 28: Resolving timed out after 1000 milliseconds'),
            'connect_timeout'  => $c(28, 'cURL error 28: Connection timed out after 1001 milliseconds'),
            'timeout'          => $c(28, 'cURL error 28: Operation timed out after 2000 milliseconds with 0 bytes'),
            'connect'          => $c(7, 'cURL error 7: Failed to connect to updates.dreamfactory.com port 443'),
            'reset'            => $c(56, 'cURL error 56: Recv failure: Connection reset by peer'),
            'empty_reply'      => $c(52, 'cURL error 52: Empty reply from server'),
            'tls'              => $c(60, 'cURL error 60: SSL certificate problem: self-signed certificate'),
            'proxy_dns'        => $c(5, 'cURL error 5: Could not resolve proxy: proxy.corp.example'),
            'proxy'            => $c(56, 'cURL error 56: CONNECT tunnel failed, response 403'),
            'answer_too_large' => $c(63, 'cURL error 63: Maximum file size exceeded'),
            'network'          => $c(1, 'cURL error 1: Unsupported protocol'),
        ];
        foreach ($cases as $reason => $e) {
            $this->assertSame($reason, Checkin::reason($e), $reason);
        }
        // a connection closed during the TLS handshake is a reset, not a certificate problem
        $tlsReset = $c(35, 'cURL error 35: OpenSSL SSL_connect: Connection reset by peer');
        $this->assertSame('reset', Checkin::reason($tlsReset));
        $headers = new \GuzzleHttp\Exception\RequestException('An error was encountered during the on_headers event',
            $req, null, new \DreamFactory\Core\Statistics\CheckinError('answer_not_json'));
        $this->assertSame('answer_not_json', Checkin::reason($headers));
        $this->assertSame('RuntimeException', Checkin::reason(new \RuntimeException('x')));
    }

    public function testASignInPageOrARedirectFailsAndIsLoggedOncePerAttempt()
    {
        $lease = $this->closedThenEnabled([20261201], fn(string $plain) => [200, '']);
        $logged = [];
        \DreamFactory\Core\Statistics\Guard::$logger = function (string $m) use (&$logged) {
            $logged[] = $m;
        };
        $mock = new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'text/html'], '<html>Sign in to the network</html>'),
            new \GuzzleHttp\Psr7\Response(302, ['Location' => 'http://portal.example/login']),
        ]);
        $now = time();
        $r = $this->withHandler($mock, fn() => Checkin::send($lease, $now));
        $this->assertSame(['sent' => false, 'reason' => 'answer_not_json'], $r);
        $st = Checkin::state($this->c);
        $this->assertSame($now + Checkin::BACKOFF_MIN, $st['backoff_until']);
        $this->assertCount(1, $logged);
        $this->assertStringContainsString('could not be sent to DreamFactory (answer_not_json)', $logged[0]);
        $this->assertStringContainsString('df:stats export --sealed', $logged[0]);
        // not followed: a redirect is a failure of its own
        $r = $this->withHandler($mock, fn() => Checkin::send($lease, $now + Checkin::BACKOFF_MIN + 1));
        $this->assertSame('http_302', $r['reason']);
        $this->assertSame(0, $mock->count());
        $this->assertCount(2, $logged);
        $this->assertStringContainsString('(http_302)', $logged[1]);
    }

    public function testAdministratorReadsNeverWaitForTheReport()
    {
        // php-fpm: a run after the response sends, even an overdue report
        \DreamFactory\Core\Statistics\Flusher::$early = true;
        $this->closedThenEnabled([20261201], fn(string $plain) => [200, $this->ack($plain)])->release(time());
        \DreamFactory\Core\Statistics\Statistics::refresh(2000);
        $this->assertSame([], $this->calls);
        // the next rollup of another kind sends it
        $this->assertNotNull(Rollup::maybeRun(Budget::unlimited(), ['force' => true]));
        $this->assertCount(1, $this->calls);
    }

    public function testAdministratorReadsSendAnOverdueReportWhereNoRunFollowsTheResponse()
    {
        // IIS php-cgi or Apache mod_php, with no tick reaching the server and no scheduled task
        \DreamFactory\Core\Statistics\Flusher::$early = false;
        $this->closedThenEnabled([20261201, 20261202], fn(string $plain) => [200, $this->ack($plain)])
            ->release(time());
        $now = time();
        // due, but not overdue: the read leaves it to the other runs
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_ok_at' => $now - Checkin::MIN_GAP - 600,
            'last_day_sent' => 20261130]));
        \DreamFactory\Core\Statistics\Statistics::refresh(2000);
        $this->assertSame([], $this->calls);
        // overdue: the read sends it within its time limit
        Sql::setState($this->c, Checkin::STATE, Canonical::encode([
            'last_ok_at' => $now - Checkin::MIN_GAP - Checkin::OVERDUE_AFTER - 60, 'last_day_sent' => 20261130]));
        $t0 = microtime(true);
        \DreamFactory\Core\Statistics\Statistics::refresh(2000);
        $this->assertLessThan(3.5, microtime(true) - $t0);
        $this->assertCount(1, $this->calls);
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
        // once sent, reads send nothing
        \DreamFactory\Core\Statistics\Statistics::refresh(2000);
        $this->assertCount(1, $this->calls);
    }

    public function testAnAdministratorReadGivesUpASlowReceiverWithinItsTimeLimit()
    {
        \DreamFactory\Core\Statistics\Flusher::$early = false;
        $this->closedThenEnabled([20261201], fn(string $plain) => [200, $this->ack($plain)])->release(time());
        $seen = [];
        Checkin::$sender = function (string $url, string $body, array $headers, array $opts) use (&$seen) {
            $seen[] = $opts['timeout'];
            usleep((int)($opts['timeout'] * 1000000));
            throw new \GuzzleHttp\Exception\ConnectException('Operation timed out after ' .
                (int)($opts['timeout'] * 1000) . ' milliseconds',
                new \GuzzleHttp\Psr7\Request('POST', $url), null, ['errno' => 28]);
        };
        $t0 = microtime(true);
        \DreamFactory\Core\Statistics\Statistics::refresh(2000);
        $spent = microtime(true) - $t0;
        $this->assertCount(1, $seen);
        $this->assertLessThanOrEqual(Sql::WEB_RUN_SECONDS - Checkin::RESERVE, $seen[0]);
        $this->assertLessThan(3.5, $spent);
        $st = Checkin::state($this->c);
        $this->assertSame('timeout', $st['last_error']);
        $this->assertGreaterThan(time(), $st['backoff_until']);
        // the next read does not try again
        \DreamFactory\Core\Statistics\Statistics::refresh(2000);
        $this->assertCount(1, $seen);
    }

    public function testTooLittleTimeLeftSendsAndStoresNothing()
    {
        $lease = $this->closedThenEnabled([20261201], fn(string $plain) => [200, $this->ack($plain)]);
        $r = Sql::withDeadline(Checkin::RESERVE + Checkin::START_LEFT - 0.2,
            fn() => Checkin::maybeSend($lease, time()));
        $this->assertSame(['sent' => false, 'reason' => 'no_time'], $r);
        $this->assertSame([], $this->calls);
        $this->assertNull(Sql::state($this->c, Checkin::STATE));
        $this->assertDirectoryDoesNotExist($this->sentDir());
    }

    public function testPagesAreCutBySizeAndLinked()
    {
        $days = [20261201, 20261202, 20261203, 20261204, 20261205];
        $lease = $this->closedThenEnabled($days, fn(string $plain) => [200, $this->ack($plain)]);
        $one = strlen(Canonical::encode(\DreamFactory\Core\Statistics\Report::exportDay($this->c,
            (array)$this->c->table('stat_chain')->where('day', 20261201)->first())));
        Checkin::$pageBytes = (int)($one * 2.5);
        // the dry run shows the page a send carries
        $this->assertSame([20261201, 20261202], array_column(Checkin::plaintext($this->c, time())['days'], 'day'));
        $sent = [];
        for ($i = 0; $i < 5 && ($r = Checkin::send($lease, time()))['sent']; $i++) {
            $p = json_decode($this->calls[count($this->calls) - 1][4], true);
            $this->assertSame('ok', Verifier::verifyPayload($p)['status']);
            $sent[] = array_column($p['days'], 'day');
            if (count($sent) > 1) {
                $prev = json_decode($this->calls[count($this->calls) - 2][4], true);
                $this->assertSame($prev['days'][count($prev['days']) - 1]['head'], $p['days'][0]['prev_head']);
            }
        }
        $this->assertSame([[20261201, 20261202], [20261203, 20261204], [20261205]], $sent);
        $this->assertSame('nothing_pending', $r['reason']);
        // a day larger than the page is sent on its own
        Sql::setState($this->c, Checkin::STATE, Canonical::encode(['last_day_sent' => 0]));
        Checkin::$pageBytes = 1;
        $this->assertSame(1, Checkin::send($lease, time())['days']);
    }

    public function testATooLargeAnswerHalvesThePages()
    {
        $limit = 0;
        $lease = $this->closedThenEnabled([20261201, 20261202, 20261203, 20261204],
            function (string $plain) use (&$limit) {
                $limit = $limit ?: (int)(strlen($plain) * 0.6);

                return strlen($plain) > $limit ? [413, ''] : [200, $this->ack($plain)];
            });
        $now = time();
        $r = Checkin::send($lease, $now);
        $this->assertSame('http_413', $r['reason']);
        $st = Checkin::state($this->c);
        $full = strlen($this->calls[0][4]);
        $this->assertSame(intdiv($full, 2), $st['page_bytes']);
        $this->assertSame(1, $st['fails']);
        $r = Checkin::maybeSend($lease, (int)$st['backoff_until'] + 1);
        $this->assertTrue($r['sent'], json_encode($r));
        $this->assertLessThan(4, $r['days']);
        $this->assertLessThanOrEqual(intdiv($full, 2) + 2048, strlen($this->calls[1][4]));
        // the smaller size stays
        $this->assertSame(intdiv($full, 2), Checkin::state($this->c)['page_bytes']);
    }

    public function testOnlyTheAcknowledgedDaysCountAsSent()
    {
        $lease = $this->closedThenEnabled([20261201, 20261202, 20261203], function (string $plain) {
            $p = json_decode($plain, true);
            $mid = $p['days'][1] ?? $p['days'][0];

            return [200, $this->ack($plain, ['ack_day' => $mid['day'], 'ack_head' => $mid['head']])];
        });
        $r = Checkin::send($lease, time());
        $this->assertTrue($r['sent']);
        $st = Checkin::state($this->c);
        $this->assertSame(20261202, $st['last_day_sent']);
        $this->assertSame(1, $st['backlog']);
        $this->assertSame([20261203], Checkin::pendingDays($this->c));
        // an acknowledgement of a day outside the page is refused
        $old = $this->c->table('stat_chain')->where('day', 20261201)->value('head');
        $this->enable(fn(string $plain) => [200, $this->ack($plain, ['ack_day' => 20261201, 'ack_head' => $old])]);
        $this->assertSame('ack_day_mismatch', Checkin::send($lease, time())['reason']);
        $this->assertSame(20261202, Checkin::state($this->c)['last_day_sent']);
    }

    public function testAKeyChangeStatementIsSentUntilAReportWithItIsAcknowledged()
    {
        $lease = $this->closedThenEnabled([20261201, 20261202], fn(string $plain) => [503, '']);
        $old = \DreamFactory\Core\Statistics\Keys::installPublicKey($this->c);
        \DreamFactory\Core\Statistics\Keys::rekey($this->c);
        $this->assertFalse(Checkin::send($lease, time())['sent']);
        $p = json_decode($this->calls[0][4], true);
        $this->assertSame($old, $p['install_pk_change']['parent_pk']);
        $this->assertSame('ok', Verifier::verifyPayload($p)['key_change']);
        $this->assertNotNull(\DreamFactory\Core\Statistics\Keys::changeStatement($this->c), 'kept after a failure');
        $this->enable(fn(string $plain) => [200, $this->ack($plain)]);
        $this->assertTrue(Checkin::send($lease, time() + 86400)['sent']);
        $this->assertArrayHasKey('install_pk_change', json_decode($this->calls[1][4], true));
        $this->assertNull(\DreamFactory\Core\Statistics\Keys::changeStatement($this->c), 'settled by the acknowledgement');
        $this->assertNull(Sql::state($this->c, \DreamFactory\Core\Statistics\Keys::CHANGE_SK));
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
