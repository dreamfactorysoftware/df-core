<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Commands\Stats;
use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Statistics;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;

class StatsCommandTest extends StatsClosedTestCase
{
    private function stats(string $action, array $opts = []): array
    {
        $code = Artisan::call('df:stats', ['action' => $action] + $opts);

        return [$code, Artisan::output()];
    }

    public function testStatusAndUnknownAction()
    {
        [$code, $out] = $this->stats('status');
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/licence report\s*\|\s*sent to ' . preg_quote(Checkin::URL, '/') .
            ' after each day closes; not sent yet/', $out);
        $this->assertMatchesRegularExpression('/interim report\s*\|\s*every 4 h/', $out);
        $this->assertSame(2, $this->stats('nonsense')[0]);
    }

    public function testStatusShowsTheDeclarationsOfTheNodesAndTheirWarnings()
    {
        $now = time();
        $node = function (int $id, ?string $declared, string $alias = '') use ($now) {
            $this->c->table('stat_node')->insert(['id' => $id, 'node_key' => sprintf('%016x', $id),
                'hostname' => 'web-' . $id, 'last_seen' => $now - 60, 'first_seen' => $now - 86400 * 10,
                'env' => $declared === null ? null : json_encode(['declared' => $declared, 'alias' => $alias,
                    'platform' => 'kubernetes'])]);
        };
        $this->setConfig(['df.stats.environment' => 'uat']);
        $node(1, 'production', 'prod');
        $node(2, 'non-production', 'uat');
        $node(3, null);
        [, $out] = $this->stats('status');
        $this->assertMatchesRegularExpression('/environment\s*\|\s*non-production \(given as uat\)/', $out);
        $this->assertMatchesRegularExpression(
            '/environments \(24 h\)\s*\|\s*\S+ - nodes \?: 1, non-production \(uat\): 1, production \(prod\): 1/',
            $out);
        $this->assertStringContainsString('Nodes declare both production and non-production', $out);
        $this->assertStringNotContainsString('restored, moved or copied', $out);
        $env = Statistics::summary()['environments'];
        $this->assertSame(['nodes_disagree'], $env['warnings']);
        $this->assertSame(['declared' => 'non-production', 'alias' => 'uat'], $env['this_node']);
        $this->assertCount(3, $env['nodes']);

        $this->c->table('stat_node')->where('id', 2)->update(['env' => json_encode(['declared' => 'unspecified',
            'alias' => 'other'])]);
        $this->setConfig(['df.stats.environment' => 'blue']);
        [, $out] = $this->stats('status');
        $this->assertStringContainsString('the DF_STATS_ENVIRONMENT value is not recognised', $out);
        $this->assertStringContainsString('Some nodes declare an environment and others do not', $out);
        $this->assertSame(['nodes_undeclared', 'value_not_recognised'],
            Statistics::summary()['environments']['warnings']);
    }

    public function testTablesWithADifferentLayoutAreNamedInStatusShowAndTheSummary()
    {
        // a table of the same name that belongs to something else; the installation could not finish
        $schema = $this->c->getSchemaBuilder();
        $schema->drop('stat_bucket');
        $schema->create('stat_bucket', function ($t) {
            $t->increments('id');
            $t->string('label');
        });
        $this->c->table('stat_state')->where('name', Sql::SCHEMA_STATE)->delete();
        $diag = \DreamFactory\Core\Statistics\Tables::diagnose($this->c);
        $this->assertSame([], $diag['missing']);
        $this->assertSame(['stat_bucket'], array_keys($diag['different']));
        $this->assertContains('dims_key', $diag['different']['stat_bucket']);

        [$code, $out] = $this->stats('status');
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/database\s*\|\s*tables missing or different: stat_bucket ' .
            '\(different: no column [a-z_]+, [a-z_]+, [a-z_]+, \.\.\.\)/', $out);
        $this->assertMatchesRegularExpression('/next step\s*\|\s*a table with a different layout/', $out);
        $this->assertStringNotContainsString('tables missing (', $out);

        $text = 'missing or different (run php artisan df:stats status for details): stat_bucket';
        [$code, $out] = $this->stats('show');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Request statistics tables ' . $text, $out);
        try {
            Statistics::summary();
            $this->fail('a summary from tables with a different layout');
        } catch (\RuntimeException $e) {
            $this->assertSame('Request statistics tables ' . $text . '.', $e->getMessage());
        }
        $this->assertSame('tables ' . $text, Statistics::tablesProblem());

        // a missing table is named too
        $schema->drop('stat_hop');
        [, $out] = $this->stats('status');
        $this->assertMatchesRegularExpression('/stat_bucket \(different: .*\), stat_hop \(missing\)/', $out);
        $this->assertSame('tables ' . $text . ', stat_hop', Statistics::tablesProblem());
    }

    public function testCompleteTablesWithoutTheSchemaRowShowAsIncomplete()
    {
        $this->c->table('stat_state')->where('name', Sql::SCHEMA_STATE)->delete();
        $this->assertSame(['missing' => [], 'different' => []], \DreamFactory\Core\Statistics\Tables::diagnose($this->c));
        [$code, $out] = $this->stats('status');
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/database\s*\|\s*tables incomplete \(run php artisan df:stats install\)/',
            $out);
        $this->assertSame('tables missing or different (run php artisan df:stats status for details)',
            Statistics::tablesProblem());
        [$code] = $this->stats('show');
        $this->assertSame(1, $code);
    }

    public function testStatusNotesACopiedDatabaseOnlyWithoutContinuityAndAfterAGap()
    {
        $day = Sql::day(time() - 3 * 86400);
        $chain = fn(array $env) => $this->c->table('stat_chain')->insert(['day' => $day, 'head' => str_repeat('0', 64),
            'day_facts' => json_encode(['env' => $env])]);
        $chain(['site_switch' => 1, 'site_continuity' => 1, 'site_gap_s' => 86400]);
        [, $out] = $this->stats('status');
        $this->assertStringNotContainsString('restored, moved or copied', $out, 'failover under running nodes');
        $this->c->table('stat_chain')->delete();
        $chain(['site_switch' => 1, 'site_continuity' => 0, 'site_gap_s' => 900]);
        [, $out] = $this->stats('status');
        $this->assertStringNotContainsString('restored, moved or copied', $out, 'a short maintenance window');
        $this->c->table('stat_chain')->delete();
        $chain(['site_switch' => 1, 'site_continuity' => 0, 'site_gap_s' => 2 * 86400]);
        [, $out] = $this->stats('status');
        $this->assertStringContainsString('The system database was restored, moved or copied (day ' . $day . ')', $out);
        $this->assertStringContainsString('php artisan df:stats new-env', $out);
        $this->assertSame(['day' => $day, 'gap_s' => 2 * 86400], Statistics::summary()['environments']['copy']);
        // gone once df:stats new-env was run
        Sql::setState($this->c, 'parent_env_id', 'x', time());
        [, $out] = $this->stats('status');
        $this->assertStringNotContainsString('restored, moved or copied', $out);
    }

    public function testStatusWithoutTheEnvColumnShowsUnknownDeclarations()
    {
        $this->c->getSchemaBuilder()->table('stat_node', fn($t) => $t->dropColumn('env'));
        $this->c->table('stat_node')->insert(['node_key' => str_repeat('b', 16), 'last_seen' => time()]);
        [$code, $out] = $this->stats('status');
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/environments \(24 h\)\s*\|\s*\S+ - nodes \?: 1/', $out);
        $this->assertSame('?', Statistics::summary()['environments']['nodes'][0]['declared']);
        $this->assertNull(Statistics::nodes()[0]['env'] ?? null);
    }

    public function testAMissingNameSaltIsShownInStatusShowAndTheSummary()
    {
        [, $out] = $this->stats('status');
        $this->assertMatchesRegularExpression('/day close\s*\|\s*ok/', $out);
        $this->assertSame(['status' => 'ok', 'reason' => null], Statistics::summary()['day_close']);

        // before any day is closed, a missing salt only means that the first rollup has not run yet
        $this->c->table('stat_state')->where('name', 'name_salt')->delete();
        [, $out] = $this->stats('status');
        $this->assertMatchesRegularExpression('/day close\s*\|\s*waiting for the first rollup/', $out);
        $this->assertSame(['status' => 'pending', 'reason' => 'identity_pending'], Statistics::summary()['day_close']);

        // once a day is closed it is never recreated
        Keys::ensureIdentity($this->c, time());
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $this->c->table('stat_state')->where('name', 'name_salt')->delete();
        [$code, $out] = $this->stats('status');
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/day close\s*\|\s*stopped: the name_salt row/', $out);
        [$code, $out] = $this->stats('show');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('day close: stopped: the name_salt row', $out);
        $this->assertSame(['status' => 'stopped', 'reason' => 'name_salt_missing'], Statistics::summary()['day_close']);
    }

    public function testFlushRollupShowVerifyExport()
    {
        // segments as the recorder writes them, for a day that can close
        $day = Sql::day(time() - 3 * 86400);
        $iso = gmdate('Y-m-d', Sql::dayStart($day));
        $month = substr($iso, 0, 7);
        $t = Sql::dayStart($day) + 3600;
        $lines = '';
        for ($i = 0; $i < 5; $i++) {
            $lines .= $this->line(['ts' => $t + $i]) . "\n";
        }
        $lines .= $this->line(['ts' => $t, 'status' => 401, 'stop' => 'auth', 'svc_id' => 0, 'svc_name' => '',
                'svc_type' => '']) . "\n";
        $this->segment($t, $lines);
        Sql::setState($this->c, 'first_day', (string)$day);
        [$code, $out] = $this->stats('flush', ['--all' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/lines\s*\|\s*6/', $out);
        Rollup::$dbNow = time();
        [$code, $out] = $this->stats('rollup', ['--force' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertGreaterThanOrEqual(1, $this->rows('stat_chain'));
        [$code, $out] = $this->stats('show', ['--from' => $iso, '--to' => $iso, '--view' => 'requests',
            '--by' => 'service,status', '--json' => true]);
        $this->assertSame(0, $code);
        $rows = json_decode($out, true);
        $this->assertSame([['day' => $day, 'service_id' => 5, 'service_name' => 'db', 'service_type' => 'mysql',
            'status' => 200, 'value' => 5]], $rows);
        [$code, $out] = $this->stats('show', ['--view' => 'nope']);
        $this->assertSame(2, $code);
        [$code, $out] = $this->stats('show');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('month', $out);
        [$code, $out] = $this->stats('verify');
        $this->assertSame(0, $code, $out);
        $this->assertStringStartsWith('OK:', trim($out));
        // export file = admin API report
        $file = $this->dir . '/export.json';
        [$code, $out] = $this->stats('export', ['--month' => $month, '--out' => $file]);
        $this->assertSame(0, $code, $out);
        $p = json_decode(file_get_contents($file), true);
        if ($month === gmdate('Y-m')) {
            // the current month: the closed days are the closed part of the file, the open days come with it
            $this->assertSame(Stats::EXPORT_FORMAT, $p['format']);
            $this->assertStringContainsString('so far, as of', $out);
            $p = $p['closed'];
        } else {
            $this->assertArrayNotHasKey('format', $p);
        }
        $q = Statistics::report(intdiv($day, 100) * 100 + 1, intdiv($day, 100) * 100 +
            (int)gmdate('t', Sql::dayStart($day)));
        unset($p['generated_at'], $p['signature'], $q['generated_at'], $q['signature']);
        $this->assertSame(Canonical::encode($q), Canonical::encode($p));
        $this->assertSame(5, $p['summary']['requests']);
        [$code, $out] = $this->stats('verify', ['--file' => $file]);
        $this->assertSame(0, $code, $out);
        // attestation of an open month needs --partial
        $lastOfMonth = (int)gmdate('t', Sql::dayStart($day)) === $day % 100;
        $this->assertSame($lastOfMonth ? 0 : 1, $this->stats('attest', ['--month' => $month])[0]);
        [$code, $out] = $this->stats('attest', ['--month' => $month, '--partial' => true]);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^DF-STAT v2 [0-9a-f]{12} ' . $month . ' rv=1 days=\d+\/\d+ requests=5 calls=5 ' .
            'env=[pnum] site=([0-9a-f]{6}|-) head=[0-9a-f]{16}( open=\d+)? chk=[0-9a-f]{4}$/', trim($out));
        // a changed stored row makes verify fail
        $this->c->table('stat_day')->update(['n' => 50]);
        $this->assertSame(1, $this->stats('verify')[0]);
        // licence reports go to DreamFactory
        [$code, $out] = $this->stats('checkin', ['--dry-run' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString(Checkin::URL, $out);
    }

    public function testExportAfterARekeyCarriesTheStatementUntilAnAcknowledgementCoversALaterDay()
    {
        if (!Keys::sodium()) {
            $this->markTestSkipped('ext-sodium');
        }
        $ackKp = sodium_crypto_sign_keypair();
        Config::$testAckKeys = ['test-ack' => base64_encode(sodium_crypto_sign_publickey($ackKp))];
        foreach ([20261201, 20261202] as $d) {
            $this->stageDay($d);
        }
        $this->closeThrough(20261201, 20261201);
        $old = Keys::installPublicKey($this->c);
        [$code, $out] = $this->stats('rekey');
        $this->assertSame(0, $code, $out);
        $this->assertMatchesRegularExpression('/cross_signed\s*\|\s*true/', $out);
        $this->closeThrough(20261201, 20261202);
        $file = $this->dir . '/after-rekey.json';
        $this->assertSame(0, $this->stats('export', ['--from' => '2026-12-01', '--to' => '2026-12-02', '--out' => $file])[0]);
        $p = json_decode(file_get_contents($file), true);
        $this->assertSame($old, $p['install_pk_change']['parent_pk']);
        $this->assertSame($p['install_pk'], $p['install_pk_change']['new_pk']);
        [$code, $out] = $this->stats('verify', ['--file' => $file]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('key change ok', $out);
        $ack = function (int $day) use ($ackKp) {
            $a = ['ack_day' => $day, 'ack_head' => (string)$this->c->table('stat_chain')->where('day', $day)->value('head'),
                'plaintext_sha256' => str_repeat('0', 64), 'server_time' => time(), 'kid' => 'test-ack',
                'env_id' => Sql::state($this->c, 'env_id')];
            $a['sig'] = base64_encode(sodium_crypto_sign_detached(Canonical::encode($a), sodium_crypto_sign_secretkey($ackKp)));
            $f = $this->dir . '/ack-' . $day . '.json';
            file_put_contents($f, json_encode($a));

            return $f;
        };
        // an acknowledgement of the day closed before the rekey leaves the statement in place
        [$code, $out] = $this->stats('ack', ['--file' => $ack(20261201)]);
        $this->assertSame(0, $code, $out);
        $this->assertNotNull(Keys::changeStatement($this->c));
        // one of a day closed after it settles it
        [$code, $out] = $this->stats('ack', ['--file' => $ack(20261202)]);
        $this->assertSame(0, $code, $out);
        $this->assertNull(Keys::changeStatement($this->c));
        $this->assertSame(0, $this->stats('export', ['--from' => '2026-12-01', '--to' => '2026-12-02', '--out' => $file])[0]);
        $this->assertArrayNotHasKey('install_pk_change', json_decode(file_get_contents($file), true));
    }

    public function testSealedExportAndAcknowledgementImportUseTheShippedKeys()
    {
        if (!function_exists('sodium_crypto_box_seal')) {
            $this->markTestSkipped('ext-sodium');
        }
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $plain = $this->dir . '/plain.json';
        $sealed = $this->dir . '/sealed.json';
        $this->assertSame(0, $this->stats('export', ['--from' => '2026-12-01', '--to' => '2026-12-01',
            '--out' => $plain])[0]);
        [$code, $out] = $this->stats('export', ['--from' => '2026-12-01', '--to' => '2026-12-01', '--sealed' => true,
            '--out' => $sealed]);
        $this->assertSame(0, $code, $out);
        $env = json_decode(file_get_contents($sealed), true);
        $this->assertSame(['kid', 'alg', 'ct'], array_keys($env));
        $this->assertSame('df-stat-seal-2026-12', $env['kid']);
        $this->assertSame('x25519-sealedbox', $env['alg']);
        // the same document (generated a moment apart), sealed: plaintext length plus 48 bytes
        $this->assertEqualsWithDelta(strlen(file_get_contents($plain)) + SODIUM_CRYPTO_BOX_SEALBYTES,
            strlen(base64_decode($env['ct'], true)), 4);
        $this->assertStringContainsString('Send this file to DreamFactory', $out);
        $this->assertStringContainsString('only be opened by its recipient', $this->stats('verify',
            ['--file' => $sealed])[1]);

        // an acknowledgement signed by DreamFactory verifies with the shipped key; this one is for another
        // environment, so it is not imported
        $fx = json_decode(file_get_contents(__DIR__ . '/../fixtures/stats/ack-production-kat.json'), true);
        [$code, $out] = $this->stats('ack', ['--line' => $fx['line']]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('for another environment', $out);
        $file = $this->dir . '/ack.json';
        file_put_contents($file, json_encode($fx['ack']));
        [$code, $out] = $this->stats('ack', ['--file' => $file]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('for another environment', $out);
        [$code, $out] = $this->stats('ack', ['--line' => str_replace('day=20000101', 'day=20000102', $fx['line'])]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('does not verify', $out);
        $this->assertNull(Sql::state($this->c, 'ack:last'));
    }

    public function testExportHelpAndOptions()
    {
        $help = Artisan::all()['df:stats']->getHelp();
        $this->assertStringContainsString('The current month so far, current to the minute', $help);
        $this->assertStringContainsString('--month=YYYY-MM --sealed', $help);
        $this->assertStringContainsString('default the current month so far',
            Artisan::all()['df:stats']->getDefinition()->getOption('month')->getDescription());
        [$code, $out] = $this->stats('export', ['--month' => 'May']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Use --month=YYYY-MM.', $out);
        [$code, $out] = $this->stats('export', ['--from' => '2026-01-01', '--to' => '2027-03-01']);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('At most 400 days.', $out);
    }

    public function testVerifyOfAnUnknownExportVersion()
    {
        $file = $this->dir . '/v3.json';
        file_put_contents($file, "\xEF\xBB\xBF\n" . '{"format":"df-stat-export","format_version":3,"closed":null,"open":null}');
        [$code, $out] = $this->stats('verify', ['--file' => $file]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('unsupported_format', $out);
    }

    public function testRebuild()
    {
        $this->stageDay(20261201);
        $this->closeThrough(20261201, 20261201);
        $this->c->table('stat_day')->delete();
        $this->assertSame(1, $this->stats('verify')[0]);
        $this->assertSame(2, $this->stats('rebuild')[0]);
        [$code, $out] = $this->stats('rebuild', ['--from-journal' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(0, $this->stats('verify')[0]);
    }

    public function testRootRunCreatesNoFilesAndLogsToStderr()
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || @fileowner(storage_path()) === 0) {
            $this->markTestSkipped('needs a root run on a storage tree owned by another user');
        }
        $this->stageDay(20261201);
        Sql::setState($this->c, 'first_day', '20261201');
        Rollup::$dbNow = time();
        [$code, $out] = $this->stats('rollup', ['--force' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame('stderr', config('logging.default'));
        $this->assertTrue(Flusher::$noNewFiles);
        $this->assertDirectoryDoesNotExist($this->journalDir);
        $this->assertSame('pending', Sql::state($this->c, Journal::STATUS));
    }

    public function testScheduledRunStartedAsRootContinuesAsTheStorageOwner()
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            // the web server's user owns the buffer directory, as in the Docker image
            chown($this->dir, 33);
            chgrp($this->dir, 33);
        }
        $calls = [];
        $argv = $_SERVER['argv'] ?? null;
        try {
            // only a process started for the scheduled run changes its user: not a call from another command or test
            foreach ([['rollup', ['--scheduled' => true]], ['rollup', []], ['status', []]] as [$action, $opts]) {
                Flusher::$noNewFiles = true;
                Flusher::$setUser = function (int $uid, int $gid) use (&$calls) {
                    $calls[] = [$uid, $gid];

                    return true;
                };
                $this->stats($action, $opts);
            }
            $this->assertSame([], $calls);
            $_SERVER['argv'] = ['artisan', 'df:stats', 'rollup', '--scheduled'];
            $counts = [];
            foreach ([['rollup', ['--scheduled' => true]], ['rollup', []], ['status', []]] as [$action, $opts]) {
                Flusher::$noNewFiles = true;
                $this->stats($action, $opts);
                $counts[] = count($calls);
            }
            $this->assertSame([1, 1, 1], $counts);
            $this->assertSame([[fileowner($this->dir), filegroup($this->dir)]], $calls);
            // a run that may create files (not root, or root on its own tree) stays as it is
            Flusher::$noNewFiles = false;
            $this->assertFalse(Flusher::becomeStorageOwner());
            $this->assertCount(1, $calls);
            // a refused change leaves the run as it was
            Flusher::$noNewFiles = true;
            Flusher::$setUser = fn() => false;
            $this->assertFalse(Flusher::becomeStorageOwner());
            $this->assertTrue(Flusher::$noNewFiles);
        } finally {
            if ($argv === null) {
                unset($_SERVER['argv']);
            } else {
                $_SERVER['argv'] = $argv;
            }
        }
    }

    public function testStorageOwnerChangeSetsUserAndGroups()
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0 || !function_exists('pcntl_fork') ||
            !is_array(posix_getpwuid(33))) {
            $this->markTestSkipped('needs root, pcntl and a user 33');
        }
        chown($this->dir, 33);
        chgrp($this->dir, 33);
        $out = $this->dir . '/user.json';
        $pid = pcntl_fork();
        if ($pid === 0) {
            // the child changes its user and reports; it ends without running any shutdown code
            Flusher::$noNewFiles = null;
            $ok = Flusher::becomeStorageOwner();
            @file_put_contents($out, json_encode(['ok' => $ok, 'uid' => posix_getuid(), 'euid' => posix_geteuid(),
                'gid' => posix_getgid(), 'egid' => posix_getegid(), 'groups' => posix_getgroups(),
                'no_new_files' => Flusher::noNewFiles(), 'may_create' => Journal::mayCreate()]));
            posix_kill(posix_getpid(), SIGKILL);
        }
        pcntl_waitpid($pid, $status);
        $r = json_decode((string)@file_get_contents($out), true);
        $this->assertIsArray($r);
        $this->assertTrue($r['ok']);
        $this->assertSame([33, 33, 33, 33], [$r['uid'], $r['euid'], $r['gid'], $r['egid']]);
        $this->assertNotContains(0, $r['groups']);
        $this->assertFalse($r['no_new_files']);
        $this->assertTrue($r['may_create']);
        // this process is unchanged
        $this->assertSame(0, posix_geteuid());
    }

    public function testSchedulerEntry()
    {
        $events = array_map(fn($e) => $e->command, app(Schedule::class)->events());
        $found = array_filter($events, fn($c) => is_string($c) && str_contains($c, 'df:stats') &&
            str_contains($c, 'rollup --scheduled'));
        $this->assertCount(1, $found, json_encode($events));
        $e = array_values(array_filter(app(Schedule::class)->events(),
            fn($e) => is_string($e->command) && str_contains($e->command, 'df:stats')))[0];
        $this->assertSame('*/5 * * * *', $e->expression);
        $this->assertFalse($e->withoutOverlapping);
        // other scheduled tasks never wait for it
        $this->assertTrue($e->runInBackground);
    }

    public function testStatisticsCannotBeTurnedOffOrRemoved()
    {
        // settings of earlier versions are ignored: everything is recorded, stored and reported
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]) . "\n");
        $this->setConfig(['df.stats.enabled' => false, 'df.stats.checkin.enabled' => false]);
        $this->assertTrue(Config::enabled());
        [$code, $out] = $this->stats('flush');
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, $this->rows('stat_segment'));
        // there is no action that removes them
        $this->assertNotContains('purge', Stats::ACTIONS);
        [$code, $out] = $this->stats('purge');
        $this->assertSame(2, $code);
        $this->assertTrue($this->c->getSchemaBuilder()->hasTable('stat_chain'));
        $this->assertDoesNotMatchRegularExpression('/^\|\s*enabled\s*\|/m', $this->stats('status')[1]);
    }

    public function testScheduledRunRespectsThePauseAndCommandsEndIt()
    {
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]) . "\n");
        Backoff::failed('db', 'db_unavailable');
        [$code, $out] = $this->stats('status');
        $this->assertMatchesRegularExpression('/paused \(db\)\s*\|\s*until/', $out);
        [$code] = $this->stats('rollup', ['--scheduled' => true]);
        $this->assertSame(0, $code);
        $this->assertSame(0, $this->rows('stat_segment'));
        // an administrator's command runs anyway and ends the pause when it works
        [$code, $out] = $this->stats('rollup');
        $this->assertSame(0, $code, $out);
        $this->assertSame(1, $this->rows('stat_segment'));
        $this->assertNull(Backoff::active('db'));
    }

    public function testScheduledRunNeverFails()
    {
        Flusher::$beforeStore = function () {
            throw new \Error('broken');
        };
        $t = time() - 3600;
        $this->segment($t, $this->line(['ts' => $t]) . "\n");
        [$code] = $this->stats('rollup', ['--scheduled' => true]);
        $this->assertSame(0, $code);
    }

    public function testFacadeReadsIncludeTheCurrentSegment()
    {
        Flusher::$early = true;
        $now = time();
        // a segment still being written (the current period) is included by refresh()
        $this->segment($now, $this->line(['ts' => $now]) . "\n" . $this->line(['ts' => $now]) . "\n");
        Statistics::refresh(2000);
        $s = Statistics::summary();
        $this->assertSame(2, $s['today']['requests']);
        $this->assertCount(1, Statistics::nodes());
        $this->assertNotNull(Statistics::snapshot(Sql::day($now))['inventory']);
        $i = Statistics::integrity();
        $this->assertSame('ok', $i['verify']['status']);
        $this->assertTrue($i['checkin']['enabled']);
        $this->assertSame(Checkin::URL, $i['checkin']['url']);
        $this->assertSame([], $i['journal']['path_in_file_service']);
        $this->assertSame(2, array_sum(array_column(Statistics::daily(Sql::day($now), Sql::day($now), 'requests', []),
            'value')));
        $this->assertSame(2, array_sum(array_column(Statistics::hourly(Sql::day($now)), 'requests')));
        $this->assertSame(['requests', 'requests_incl_admin_ui', 'calls', 'requests_uncached', 'calls_uncached',
            'failed', 'internal', 'scripts', 'console', 'unique_apis', 'agents'], Statistics::VIEWS);
    }
}
