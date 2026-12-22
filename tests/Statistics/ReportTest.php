<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsClosedTestCase.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\DayFacts;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Verifier;

class ReportTest extends StatsClosedTestCase
{
    private const DAY = 20261201;

    /** Expected view totals of the fixture day (StatsClosedTestCase::stageDay). */
    private const EXPECTED = [
        'requests'               => 15,
        'requests_incl_admin_ui' => 21,
        'requests_uncached'      => 12,
        'calls'                  => 20,
        'calls_uncached'         => 17,
        'mcp_tool_calls'         => 3,
        'system_mcp_tool_calls'  => 2,
        'ai_gw'                  => 0,
        'failed'                 => 8,
        'internal'               => 4,
        'scripts'                => 2,
        'console'                => 3,
    ];

    private function fixtureDay(): void
    {
        $schema = $this->c->getSchemaBuilder();
        $schema->create('ai_usage_log', function ($t) {
            $t->bigIncrements('id');
            $t->integer('service_id');
            $t->string('model', 200);
            $t->integer('input_tokens')->default(0);
            $t->integer('output_tokens')->default(0);
            $t->string('status', 20)->default('success');
            $t->timestamp('created_at')->nullable();
        });
        $this->c->table('ai_usage_log')->insert(['service_id' => 5, 'model' => 'ft:gpt-4o:acme-bank:x',
            'input_tokens' => 3, 'created_at' => '2026-12-01 08:00:00']);
        $t = Sql::dayStart(self::DAY) + 60;
        $this->c->table('stat_node')->insert(['node_key' => 'abcdef0123456789', 'hostname' => 'host-hidden-01',
            'first_seen' => $t, 'last_seen' => $t, 'cpu_count' => 4, 'storage_ok' => 1]);
        $this->assertTrue(Snapshot::takeIfMissing(Lease::acquire($this->c, $t), $t));
        $this->c->table('stat_state')->where('name', Lease::NAME)->update(['lease_until' => 0]);
        $this->stageDay(self::DAY);
        $this->closeThrough(self::DAY, self::DAY);
    }

    public function testViewsOnTheFixtureDay()
    {
        $this->fixtureDay();
        $facts = json_decode((string)$this->c->table('stat_chain')->where('day', self::DAY)->value('day_facts'), true);
        foreach (self::EXPECTED as $view => $n) {
            $this->assertSame($n, $facts['sum'][$view], $view);
        }
        $this->assertSame(2, $facts['unique_apis']);
        // the same numbers from the local tables
        $rows = Report::dayRows($this->c, self::DAY, self::DAY)[self::DAY];
        $t = Report::totals($rows, ['requests', 'calls', 'failed', 'internal', 'unique_apis', 'agents']);
        $this->assertSame(['requests' => 15, 'calls' => 20, 'failed' => 8, 'internal' => 4, 'unique_apis' => 2,
            'agents' => 1], $t);
        // grouped by app class: the breakdown is always available
        $byApp = [];
        foreach (Report::daily($this->c, self::DAY, self::DAY, 'requests_incl_admin_ui', ['app_class']) as $r) {
            $byApp[$r['app_class']] = $r['value'];
        }
        $this->assertSame(['admin_ui' => 6, 'builtin_key' => 2, 'none' => 11, 'user_app' => 2], $byApp);
        // failed by status and stop
        $failed = Report::daily($this->c, self::DAY, self::DAY, 'failed', ['status']);
        $this->assertSame([400 => 1, 401 => 4, 403 => 2, 500 => 1], array_column($failed, 'value', 'status'));
        // grouped by service: local names are shown to administrators
        $names = array_column(Report::daily($this->c, self::DAY, self::DAY, 'requests', ['service']), 'value',
            'service_name');
        ksort($names);
        $this->assertSame(['db' => 14, 'hidden_db_name' => 1], $names);
        $this->assertSame([['day' => self::DAY, 'value' => 2]],
            Report::daily($this->c, self::DAY, self::DAY, 'unique_apis', []));
    }

    public function testOpenDaysAreReadFromHourlyAndStagedRows()
    {
        $now = Sql::dayStart(20261210) + 7200;
        $this->bucket([], 20261210, 1, 1, ['n' => 4]);
        $this->bucket(['status' => 401, 'stop' => 'auth', 'service_id' => 0, 'service_type' => '',
            'service_name' => ''], 20261210, 1, 1, ['n' => 2]);
        $s = Report::summary($this->c, $now);
        $this->assertSame(4, $s['today']['requests']);
        $this->assertSame(2, $s['today']['failed']);
        $this->assertSame(4, $s['month_to_date']['requests']);
        $this->assertNull($s['integrity']['last_closed_day']);
        $hourly = Report::hourly($this->c, 20261210);
        $this->assertSame([], $hourly);   // nothing folded into hourly rows yet
        \DreamFactory\Core\Statistics\Rollup::maybeRun(\DreamFactory\Core\Statistics\Budget::unlimited(),
            ['now' => $now, 'force' => true]);
        $hourly = Report::hourly($this->c, 20261210);
        $this->assertSame([['hour' => 1, 'entries' => 6, 'requests' => 4, 'calls' => 4, 'failed' => 2,
            'internal' => 0]], $hourly);
        $this->assertSame(4, Report::summary($this->c, $now)['today']['requests']);
    }

    public function testSummaryShowsNodesWithoutWritableBufferStorage()
    {
        $now = Sql::dayStart(20261210) + 7200;
        $this->c->table('stat_node')->insert([
            ['node_key' => 'aaaaaaaaaaaaaaaa', 'first_seen' => $now - 600, 'last_seen' => $now - 60, 'storage_ok' => 0],
            ['node_key' => 'bbbbbbbbbbbbbbbb', 'first_seen' => $now - 600, 'last_seen' => $now - 60, 'storage_ok' => 1],
            // not seen for two days: no longer reported
            ['node_key' => 'cccccccccccccccc', 'first_seen' => $now - 900000, 'last_seen' => $now - 172800, 'storage_ok' => 0],
        ]);
        $st = Report::summary($this->c, $now)['storage'];
        $this->assertSame(1, $st['unwritable_nodes']);
        $this->assertSame(\DreamFactory\Core\Statistics\Config::path(), $st['path']);
        $this->assertSame('ok', $st['this_node']);
        Recorder::startHold($this->mem(), 'slow', time());
        $this->assertSame('memory', Report::storage($this->c, $now)['this_node']);
        $this->noMemory();
        $this->assertSame('ok', Report::storage($this->c, $now)['this_node'], 'no hold without a private directory');
    }

    public function testPayloadMatchesTheSchemaAndHoldsNoNames()
    {
        $this->fixtureDay();
        $p = Report::payload($this->c, self::DAY, self::DAY + 30, Sql::dayStart(self::DAY) + 5 * 86400);
        $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/payload-v1.schema.json'));
        $errors = (new MiniSchema($schema))->validate(json_decode(Canonical::encode($p)));
        $this->assertSame([], $errors);
        $bad = json_decode(Canonical::encode($p));
        $bad->instance_id = 'x';
        $bad->days[0]->rows[0][3] = 'db';
        $this->assertEqualsCanonicalizing(['$: additional instance_id', '$.days[0].rows[0][3]: pattern'],
            (new MiniSchema($schema))->validate($bad));
        if (class_exists(\JsonSchema\Validator::class)) {
            $v = new \JsonSchema\Validator();
            $data = json_decode(Canonical::encode($p));
            $local = clone $schema;
            unset($local->{'$id'});   // resolve references inside the document only
            $v->validate($data, $local);
            $this->assertTrue($v->isValid(), json_encode($v->getErrors()));
        }
        $json = Canonical::encode($p);
        foreach (['hidden_db_name', 'hidden_type', 'acme-bank', 'acme', '10.1.2.3', 'host-hidden-01', 'abcdef0123456789',
                     'instance_id', '"app_id"', '"role_id"', '"user_id"', 'service_name', '"hostname"', '"db"'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
        $this->assertSame(1, count($p['days']));
        $this->assertSame(15, $p['summary']['requests']);
        $this->assertSame(20, $p['summary']['calls']);
        $this->assertSame(2, $p['summary']['unique_apis']);
        $this->assertSame('ok', $p['integrity']['verify']);
        $this->assertMatchesRegularExpression('/ open=\d+ chk=[0-9a-f]{4}$/', $p['attestation']);
        // the file verifies on its own, signature included
        $r = Verifier::verifyPayload($p);
        $this->assertSame('ok', $r['status'], json_encode($r));
        $this->assertSame(function_exists('sodium_crypto_sign_detached') ? 'ok' : 'absent', $r['signature']);
        // and any edit is visible
        $q = $p;
        $q['days'][0]['rows'][0][21]++;
        $this->assertContains('digest_mismatch', array_column(Verifier::verifyPayload($q)['problems'], 'code'));
        $q = $p;
        $q['summary']['requests']++;
        $this->assertSame('mismatch', Verifier::verifyPayload($q)['status']);
    }

    public function testAttestationLine()
    {
        $this->fixtureDay();
        $now = Sql::dayStart(self::DAY) + 5 * 86400;
        // an open month is refused unless partial
        $r = Report::attestation($this->c, '2026-12', false, $now);
        $this->assertNull($r['line']);
        $this->assertSame('open_days', $r['error']);
        $r = Report::attestation($this->c, '2026-12', true, $now);
        $env = substr(str_replace('-', '', (string)Sql::state($this->c, 'env_id')), 0, 12);
        $head = substr((string)$this->c->table('stat_chain')->where('day', self::DAY)->value('head'), 0, 16);
        $this->assertMatchesRegularExpression('/^DF-STAT v2 ' . $env . ' 2026-12 rv=' . DayFacts::VIEW_VERSION .
            ' days=1\/31 requests=15 calls=20 env=u site=- head=' . $head . ' open=30 chk=[0-9a-f]{4}$/', $r['line']);
        $this->assertTrue(Report::attestationLineValid($r['line']));
        $this->assertFalse(Report::attestationLineValid(str_replace('requests=15', 'requests=16', $r['line'])));
        $this->assertFalse(Report::attestationLineValid(str_replace('env=u', 'env=p', $r['line'])));
        // lines of version 1 still validate
        $v1 = 'DF-STAT v1 ' . $env . ' 2026-12 rv=1 days=1/31 requests=15 calls=20 head=' . $head . ' open=30';
        $this->assertTrue(Report::attestationLineValid($v1 . ' chk=' . substr(hash('sha256', $v1), 0, 4)));
        $this->assertFalse(Report::attestationLineValid($v1 . ' chk=0000'));
        // days before the first day are not open: a month that starts with the first day and is fully closed
        Sql::setState($this->c, 'first_day', '20261230');
        $this->c->table('stat_chain')->delete();
        $this->c->table('stat_day')->delete();
        $this->stageDay(20261230);
        $this->stageDay(20261231);
        $this->closeThrough(20261230, 20261231);
        $r = Report::attestation($this->c, '2026-12', false, $now);
        $this->assertNull($r['error']);
        $this->assertMatchesRegularExpression('/ days=2\/31 requests=30 calls=40 env=u site=- head=[0-9a-f]{16} chk=/',
            $r['line']);
    }

    public function testAttestationEnvAndSiteOfTheMonth()
    {
        $day = fn(array $declared, array $sites = [], ?string $environment = null) => ['facts' => ['env' => [
            'declared' => $declared, 'sites' => $sites]] + ($environment === null ? [] : ['environment' => $environment])];
        $p = fn(int $entries) => ['production' => ['nodes' => 1, 'entries' => $entries]];
        $n = fn(int $entries) => ['non-production' => ['nodes' => 1, 'entries' => $entries]];
        $this->assertSame('production', Report::periodEnvironment([$day($p(900)), $day($n(100))]));
        $this->assertSame('mixed', Report::periodEnvironment([$day($p(800)), $day($n(200))]));
        $this->assertSame('non-production', Report::periodEnvironment([$day($n(10) + $p(1))]));
        $this->assertSame('unspecified', Report::periodEnvironment([$day(['unknown' => ['nodes' => 2,
            'entries' => 50]])]));
        // days closed before env facts existed count with their environment
        $this->assertSame('production', Report::periodEnvironment([['facts' => ['environment' => 'production',
            'sum' => ['requests' => 5]]]]));
        $this->assertNull(Report::periodEnvironment([]));
        $a = 'abcdef0123456789';
        $b = '0123456789abcdef';
        $this->assertSame($b, Report::periodSite([$day([], [['site' => $a, 'nodes' => 1]]),
            $day([], [['site' => $b, 'nodes' => 2], ['site' => '', 'nodes' => 9]])]));
        $this->assertSame('', Report::periodSite([$day([])]));

        // in the line
        $this->fixtureDay();
        $facts = json_decode((string)$this->c->table('stat_chain')->where('day', self::DAY)->value('day_facts'), true);
        $this->assertSame('unspecified', $facts['environment']);
        $days = [['head' => str_repeat('c', 64), 'facts' => ['env' => ['declared' => $p(10) + $n(10),
            'sites' => [['site' => $a, 'nodes' => 3]]]]]];
        $m = new \ReflectionMethod(Report::class, 'attestationFor');
        $r = $m->invoke(null, (string)Sql::state($this->c, 'env_id'), 202612, $days, true, $this->c,
            Sql::dayStart(self::DAY) + 5 * 86400);
        $this->assertMatchesRegularExpression('/ env=m site=abcdef head=c{16} open=30 chk=[0-9a-f]{4}$/', $r['line']);
        $this->assertTrue(Report::attestationLineValid($r['line']));
    }

    public function testAKeptVersionOneLineIsComputedAgain()
    {
        $this->setConfig(['df.stats.environment' => 'production']);
        Sql::setState($this->c, 'first_day', '20261230');
        $this->stageDay(20261230);
        $this->stageDay(20261231);
        $this->closeThrough(20261230, 20261231);
        $now = Sql::dayStart(20261231) + 5 * 86400;
        $head = (string)$this->c->table('stat_chain')->where('day', 20261231)->value('head');
        Sql::setState($this->c, 'attest:last', json_encode(['month' => '2026-12', 'head' => $head,
            'line' => 'DF-STAT v1 000000000000 2026-12 rv=1 days=2/31 requests=30 calls=40 head=x chk=0000']));
        $r = Report::attestation($this->c, '2026-12', false, $now);
        $this->assertStringStartsWith('DF-STAT v2 ', $r['line']);
        // closed days without node facts fall back to the declaration of the node that closed them
        $this->assertStringContainsString(' env=p ', $r['line']);
        $this->assertStringStartsWith('DF-STAT v2 ',
            json_decode((string)Sql::state($this->c, 'attest:last'), true)['line']);
        $this->assertSame($r['line'], Report::attestation($this->c, '2026-12', false, $now)['line']);
    }

    public function testAcknowledgementLineAndFile()
    {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            $this->markTestSkipped('ext-sodium');
        }
        $this->fixtureDay();
        $kp = sodium_crypto_sign_keypair();
        Config::$testAckKeys = ['df-ack-test' => base64_encode(sodium_crypto_sign_publickey($kp))];
        $env = (string)Sql::state($this->c, 'env_id');
        $head = (string)$this->c->table('stat_chain')->where('day', self::DAY)->value('head');
        $msg = 'DF-STAT-ACK v1 env=' . $env . ' day=' . self::DAY . ' head=' . $head . ' kid=df-ack-test';
        $line = $msg . ' sig=' . base64_encode(sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($kp)));
        $ok = Verifier::verifyAck($line);
        $this->assertSame(['env_id' => $env, 'ack_day' => self::DAY, 'ack_head' => $head, 'kid' => 'df-ack-test'], $ok);
        $this->assertNull(Verifier::verifyAck(str_replace('day=' . self::DAY, 'day=20261202', $line)));
        $other = sodium_crypto_sign_keypair();
        $bad = $msg . ' sig=' . base64_encode(sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey($other)));
        $this->assertNull(Verifier::verifyAck($bad));
        // JSON form
        $a = ['env_id' => $env, 'ack_day' => self::DAY, 'ack_head' => $head, 'kid' => 'df-ack-test'];
        $a['sig'] = base64_encode(sodium_crypto_sign_detached(Canonical::encode($a), sodium_crypto_sign_secretkey($kp)));
        $this->assertNotNull(Verifier::verifyAck($a));
        // with DreamFactory's shipped keys a line signed by another key does not verify
        Config::resetKeys();
        $this->assertNull(Verifier::verifyAck($line));
    }
}

/** A small JSON Schema (draft-07) validator covering the keywords payload-v1.schema.json uses. */
final class MiniSchema
{
    public function __construct(private object $root)
    {
    }

    public function validate(mixed $data): array
    {
        $errors = [];
        $this->check($this->root, $data, '$', $errors);

        return $errors;
    }

    private function resolve(object $s): object
    {
        while (isset($s->{'$ref'})) {
            $s = $this->root->definitions->{substr($s->{'$ref'}, strlen('#/definitions/'))};
        }

        return $s;
    }

    private function type(mixed $v): string
    {
        return match (true) {
            is_null($v) => 'null', is_bool($v) => 'boolean', is_int($v) => 'integer', is_float($v) => 'number',
            is_string($v) => 'string', is_array($v) => 'array', default => 'object',
        };
    }

    private function check(object $s, mixed $v, string $path, array &$e): void
    {
        $s = $this->resolve($s);
        if (isset($s->oneOf)) {
            $n = 0;
            foreach ($s->oneOf as $alt) {
                $sub = [];
                $this->check($alt, $v, $path, $sub);
                $n += $sub === [] ? 1 : 0;
            }
            if ($n !== 1) {
                $e[] = "$path: oneOf";
            }

            return;
        }
        $t = $this->type($v);
        if (isset($s->type)) {
            $types = (array)$s->type;
            if (!in_array($t, $types, true) && !($t === 'integer' && in_array('number', $types, true))) {
                $e[] = "$path: type $t";

                return;
            }
        }
        if (property_exists($s, 'const') && $v !== $s->const) {
            $e[] = "$path: const";
        }
        if (isset($s->enum) && !in_array($v, $s->enum, true)) {
            $e[] = "$path: enum";
        }
        if ($t === 'string') {
            if (isset($s->pattern) && !preg_match('/' . str_replace('/', '\/', $s->pattern) . '/u', $v)) {
                $e[] = "$path: pattern";
            }
            if (isset($s->maxLength) && mb_strlen($v) > $s->maxLength) {
                $e[] = "$path: maxLength";
            }
        }
        if ($t === 'integer' || $t === 'number') {
            if (isset($s->minimum) && $v < $s->minimum) {
                $e[] = "$path: minimum";
            }
            if (isset($s->maximum) && $v > $s->maximum) {
                $e[] = "$path: maximum";
            }
        }
        if ($t === 'array') {
            if (isset($s->minItems) && count($v) < $s->minItems) {
                $e[] = "$path: minItems";
            }
            if (isset($s->maxItems) && count($v) > $s->maxItems) {
                $e[] = "$path: maxItems";
            }
            if (isset($s->items)) {
                foreach ($v as $i => $x) {
                    if (is_array($s->items)) {
                        if (isset($s->items[$i])) {
                            $this->check($s->items[$i], $x, "{$path}[{$i}]", $e);
                        } elseif (($s->additionalItems ?? true) === false) {
                            $e[] = "{$path}[{$i}]: additionalItems";
                        }
                    } else {
                        $this->check($s->items, $x, "{$path}[{$i}]", $e);
                    }
                }
            }
        }
        if ($t === 'object') {
            foreach ($s->required ?? [] as $r) {
                if (!property_exists($v, $r)) {
                    $e[] = "$path: required $r";
                }
            }
            foreach (get_object_vars($v) as $k => $x) {
                if (isset($s->properties->$k)) {
                    $this->check($s->properties->$k, $x, "$path.$k", $e);
                } elseif (isset($s->additionalProperties)) {
                    if ($s->additionalProperties === false) {
                        $e[] = "$path: additional $k";
                    } elseif (is_object($s->additionalProperties)) {
                        $this->check($s->additionalProperties, $x, "$path.$k", $e);
                    }
                }
            }
        }
    }
}
