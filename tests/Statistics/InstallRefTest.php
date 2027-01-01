<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/InterimTestCase.php';
require_once __DIR__ . '/ReportTest.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\InstallRef;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Utility\UpdatesSender;
use Illuminate\Support\Facades\DB;

/**
 * The registration reference (a hash of the instance id) in the licence report, the interim report and the install
 * notification; DF_STATS_LINK=false withholds it everywhere.
 */
class InstallRefTest extends InterimTestCase
{
    private const ID = '5f3c2a1b9d8e7';

    /** Install notifications sent: [url, data, options]. */
    private array $notices = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->notices = [];
        UpdatesSender::$sender = function (string $url, array $data, array $opts) {
            $this->notices[] = [$url, $data, $opts];
        };
    }

    public function tearDown(): void
    {
        UpdatesSender::$sender = null;
        parent::tearDown();
    }

    private function instanceTable(?string $id = self::ID): void
    {
        $this->c->getSchemaBuilder()->create('instance_id', function ($t) {
            $t->increments('id');
            $t->string('instance_id');
            $t->timestamp('created_date')->nullable();
            $t->timestamp('last_modified_date')->useCurrent();
        });
        if ($id !== null) {
            $this->c->table('instance_id')->insert(['instance_id' => $id]);
        }
    }

    private function expected(string $id = self::ID): string
    {
        return hash('sha256', 'df-install-ref-v1|' . $id);
    }

    /** The install notification as the first administrator account sends it, on the test database. */
    private function notify(): array
    {
        $prev = DB::getDefaultConnection();
        DB::setDefaultConnection(static::CONN);
        try {
            UpdatesSender::sendFreshInstanceData(['email' => 'admin@example.test', 'phone' => ''], true);
        } finally {
            DB::setDefaultConnection($prev);
        }
        $this->assertCount(1, $this->notices, 'the install notification is sent');

        return array_pop($this->notices);
    }

    /** Licence report and interim report plaintexts of three open days, then closed. */
    private function reports(): array
    {
        $t = $this->openDays();
        $this->runAt($t);
        $this->closeThrough(self::D1, self::D3);
        $interim = $this->got('interim');
        $daily = $this->got('daily');
        $this->assertNotEmpty($interim);
        $this->assertNotEmpty($daily);

        return [json_decode($daily[0], true), json_decode($interim[0], true)];
    }

    public function testTheHashOfTheInstanceId()
    {
        $this->assertSame($this->expected(), InstallRef::of(self::ID));
        $this->assertSame($this->expected(), InstallRef::of(' ' . self::ID . ' '));
        $this->assertNull(InstallRef::of(''));
        $this->assertNull(InstallRef::of(null));
        $this->assertNull(InstallRef::of(['x']));
        $this->assertTrue(InstallRef::valid($this->expected()));
        $this->assertFalse(InstallRef::valid(strtoupper($this->expected())));
        $this->assertFalse(InstallRef::valid(self::ID));
    }

    public function testPresentInBothReportsAndTheInstallNotification()
    {
        $this->instanceTable();
        $this->assertSame($this->expected(), Keys::installRef($this->c));
        [$daily, $interim] = $this->reports();
        $this->assertSame($this->expected(), $daily['install_ref']);
        $this->assertSame($this->expected(), $interim['install_ref']);
        // after install_pk, at the top level, and covered by the signature
        $keys = array_keys(Report::payload($this->c, self::D1, self::D3));
        $this->assertSame(array_search('install_pk', $keys) + 1, array_search('install_ref', $keys));
        foreach ([$daily, $interim] as $p) {
            $sig = base64_decode($p['signature']);
            $this->assertTrue(sodium_crypto_sign_verify_detached($sig, Report::signedMessage($p),
                base64_decode($p['install_pk'])));
            $p['install_ref'] = $this->expected('other');
            $this->assertFalse(sodium_crypto_sign_verify_detached($sig, Report::signedMessage($p),
                base64_decode($p['install_pk'])));
            // the instance id itself is never sent
            $this->assertStringNotContainsString(self::ID, Canonical::encode($p));
        }
        [$url, $data] = $this->notify();
        $this->assertSame('https://updates.dreamfactory.com/api/fresh-instances', $url);
        $this->assertSame($this->expected(), $data['install_ref']);
    }

    public function testBothSchemasAcceptTheReferenceOrNullAndNothingElse()
    {
        $this->instanceTable();
        [$daily, $interim] = $this->reports();
        foreach (['payload-v1' => $daily, 'interim-v1' => $interim] as $name => $p) {
            $schema = json_decode(file_get_contents(__DIR__ . '/../../resources/stats/' . $name . '.schema.json'));
            $this->assertNotContains('install_ref', $schema->required, 'optional in ' . $name);
            $check = function ($value) use ($p, $schema): array {
                $p['install_ref'] = $value;

                return (new MiniSchema($schema))->validate(json_decode(Canonical::encode($p)));
            };
            $this->assertSame([], $check($this->expected()), $name);
            $this->assertSame([], $check(null), $name);
            $this->assertNotSame([], $check(self::ID), $name);
            $this->assertNotSame([], $check(strtoupper($this->expected())), $name);
            if (class_exists(\JsonSchema\Validator::class)) {
                $local = clone $schema;
                unset($local->{'$id'});
                $v = new \JsonSchema\Validator();
                $data = json_decode(Canonical::encode($p));
                $v->validate($data, $local);
                $this->assertTrue($v->isValid(), $name . ': ' . json_encode($v->getErrors()));
            }
        }
    }

    public function testAbsentWhenThereIsNoInstanceIdAndTheRowIsNeverCreated()
    {
        // no table
        $this->assertNull(Keys::installRef($this->c));
        $this->assertFalse($this->c->getSchemaBuilder()->hasTable('instance_id'));
        // an empty table
        $this->instanceTable(null);
        $this->assertNull(Keys::installRef($this->c));
        [$daily, $interim] = $this->reports();
        $this->assertArrayHasKey('install_ref', $daily);
        $this->assertNull($daily['install_ref']);
        $this->assertNull($interim['install_ref']);
        $this->assertSame(0, $this->c->table('instance_id')->count());
        // the install notification reads the row and does not create it either
        [, $data] = $this->notify();
        $this->assertNull($data['install_ref']);
        $this->assertSame(0, $this->c->table('instance_id')->count());
        // a row created later (the first administrator account) is found
        $this->c->table('instance_id')->insert(['instance_id' => self::ID]);
        $this->assertSame($this->expected(), Keys::installRef($this->c));
    }

    public function testUnreadableGivesNullAndTheReportsGoOut()
    {
        // a table of that name without the column
        $this->c->getSchemaBuilder()->create('instance_id', function ($t) {
            $t->increments('id');
            $t->string('other');
        });
        $this->assertNull(Keys::installRef($this->c));
        // inside a transaction the failed read leaves the transaction usable
        $this->c->transaction(function () {
            $this->assertNull(Keys::installRef($this->c));
            Sql::setState($this->c, 'install_ref_probe', 'x');
        });
        $this->assertSame('x', Sql::state($this->c, 'install_ref_probe'));
        [$daily, $interim] = $this->reports();
        $this->assertNull($daily['install_ref']);
        $this->assertNull($interim['install_ref']);
        [, $data] = $this->notify();
        $this->assertNull($data['install_ref']);
    }

    public function testWithheldWithDfStatsLinkFalse()
    {
        $this->instanceTable();
        foreach ([false, 'false', '0', 'off'] as $off) {
            $this->setConfig(['df.stats.link' => $off]);
            Keys::newRun();
            $this->assertFalse(InstallRef::enabled(), var_export($off, true));
            $this->assertNull(Keys::installRef($this->c));
            $this->assertNull(UpdatesSender::installRef());
        }
        // a value already read in this run is withheld too
        $this->setConfig(['df.stats.link' => true]);
        $this->assertSame($this->expected(), Keys::installRef($this->c));
        $this->setConfig(['df.stats.link' => false]);
        $this->assertNull(Keys::installRef($this->c));
        [$daily, $interim] = $this->reports();
        $this->assertNull($daily['install_ref']);
        $this->assertNull($interim['install_ref']);
        [, $data] = $this->notify();
        $this->assertArrayHasKey('install_ref', $data);
        $this->assertNull($data['install_ref']);
        // the reports are still sent (reports() checks both): DF_STATS_LINK only withholds the reference
        // unset (a configuration cached before the key existed) means on
        $this->setConfig(['df.stats' => ['path' => $this->dir]]);
        $this->assertTrue(InstallRef::enabled());
    }

    public function testReadOncePerRun()
    {
        $this->instanceTable();
        $this->assertSame($this->expected(), Keys::installRef($this->c));
        $queries = 0;
        $this->c->listen(function ($q) use (&$queries) {
            if (str_contains($q->sql, 'instance_id')) {
                $queries++;
            }
        });
        $this->assertSame($this->expected(), Keys::installRef($this->c));
        $this->assertSame($this->expected(), Keys::installRef($this->c));
        $this->assertSame(0, $queries);
        // a new run reads it again
        Keys::newRun();
        $this->c->table('instance_id')->update(['instance_id' => 'abc']);
        $queries = 0;
        $this->assertSame($this->expected('abc'), Keys::installRef($this->c));
        $this->assertSame(1, $queries);
    }

    public function testTheInstallNotificationChecksCertificatesAndSendsNoHostName()
    {
        $this->instanceTable();
        [, $data, $opts] = $this->notify();
        $this->assertTrue($opts['verify']);
        $this->assertSame(2, $opts['timeout']);
        $this->assertSame($data, $opts['json']);
        $host = strtolower(php_uname('n'));
        $this->assertNotSame('', $data['server_os']);
        if ($host !== '') {
            $this->assertStringNotContainsString($host, $data['server_os']);
        }
        $this->assertStringStartsWith(strtolower(php_uname('s') . ' ' . php_uname('r')), $data['server_os']);
        $this->assertSame(['email', 'ip_address', 'install_type', 'phone_number', 'license_level', 'license_key',
            'version', 'server_os', 'install_ref'], array_keys($data));
        $this->assertSame('0.0.0.0', $data['ip_address']);
        // on Windows without curl.cainfo: the Windows certificate store, as for the reports
        $prev = Checkin::$windows;
        try {
            Checkin::$windows = true;
            $ini = ini_get('curl.cainfo');
            if (trim((string)$ini) === '' && defined('CURLSSLOPT_NATIVE_CA')) {
                [, , $opts] = $this->notify();
                $this->assertTrue($opts['verify']);
                $this->assertSame(CURLSSLOPT_NATIVE_CA, $opts['curl'][CURLOPT_SSL_OPTIONS]);
                $this->assertSame(Checkin::requestOptions(Checkin::URL, 2, 2)['curl'][CURLOPT_SSL_OPTIONS],
                    $opts['curl'][CURLOPT_SSL_OPTIONS]);
            }
        } finally {
            Checkin::$windows = $prev;
        }
    }

    /**
     * The receiving service turns every empty string into NULL and stores the notices in columns that must not be
     * NULL (fresh_instances: email, ip_address, install_type, license_level, license_key; created_services:
     * instance_id, email, ip_address, service_type) and cannot be longer than their column. A notice with an empty
     * or too long value is answered 500 and lost.
     */
    public function testEveryRequiredNoticeFieldIsNonEmptyAndFitsItsColumn()
    {
        $this->instanceTable();
        $prev = ['DF_INSTALL' => getenv('DF_INSTALL'), 'DF_LICENSE_KEY' => getenv('DF_LICENSE_KEY')];
        $prevArrays = [$_ENV, $_SERVER];
        $toNull = fn (array $d) => array_map(fn ($v) => $v === '' ? null : $v, $d);
        try {
            // an open source install: DF_LICENSE_KEY= and DF_INSTALL= are present but empty
            foreach (['DF_INSTALL', 'DF_LICENSE_KEY'] as $k) {
                putenv($k . '=');
                $_ENV[$k] = $_SERVER[$k] = '';
            }
            $prevConn = DB::getDefaultConnection();
            DB::setDefaultConnection(static::CONN);
            try {
                UpdatesSender::sendFreshInstanceData(['email' => 'admin@example.test', 'phone' => '+1 (555) 010-0000 ext. 12345'], true);
                $service = \DreamFactory\Core\Components\UpdatesSender::gatherServiceAnalyticData('sqlite');
            } finally {
                DB::setDefaultConnection($prevConn);
            }
            [, $data] = array_pop($this->notices);
            $stored = $toNull($data);
            $columns = ['email' => 255, 'ip_address' => 45, 'install_type' => 50, 'license_level' => 50, 'license_key' => 50];
            foreach ($columns as $field => $max) {
                $this->assertNotNull($stored[$field], $field);
                $this->assertLessThanOrEqual($max, mb_strlen($stored[$field]), $field);
            }
            $this->assertSame('unknown', $data['license_key']);
            $this->assertSame('unknown', $data['install_type']);
            $this->assertLessThanOrEqual(20, mb_strlen($data['phone_number']));
            $this->assertLessThanOrEqual(20, mb_strlen($data['version']));
            $this->assertSame(UpdatesSender::NO_ADDRESS, $data['ip_address']);

            // created services, from a session without a user (an API key): nothing throws, nothing is empty
            $stored = $toNull($service);
            foreach (['instance_id', 'email', 'ip_address', 'service_type'] as $field) {
                $this->assertNotNull($stored[$field], $field);
            }
            $this->assertSame(self::ID, $service['instance_id']);
            $this->assertSame('0.0.0.0', $service['ip_address']);
        } finally {
            foreach ($prev as $k => $v) {
                $v === false ? putenv($k) : putenv($k . '=' . $v);
            }
            [$_ENV, $_SERVER] = $prevArrays;
        }
    }

    public function testNoticeFieldsAreTrimmedAndCut()
    {
        $this->assertSame('unknown', UpdatesSender::field(null, 'unknown', 50));
        $this->assertSame('unknown', UpdatesSender::field('  ', 'unknown', 50));
        $this->assertSame('unknown', UpdatesSender::field(['x'], 'unknown', 50));
        $this->assertSame('GOLD', UpdatesSender::field(' GOLD ', 'unknown', 50));
        $this->assertSame('12345', UpdatesSender::field('1234567', 'unknown', 5));
    }

    public function testACreatedServiceNeverFailsWhenTheNoticeCannotBeBuilt()
    {
        // not signed in: nothing is sent and nothing throws
        $sent = [];
        \DreamFactory\Core\Components\UpdatesSender::$sender = function ($url, $data) use (&$sent) {
            $sent[] = $data;
        };
        try {
            \DreamFactory\Core\Components\UpdatesSender::sendServiceData('sqlite');
            $this->assertSame([], $sent);
        } finally {
            \DreamFactory\Core\Components\UpdatesSender::$sender = null;
        }
    }

    public function testTheEditionIsReadThroughACachedConfiguration()
    {
        $prev = getenv('DF_LICENSE_KEY');
        try {
            // config:cache: the key is in the configuration only, the environment no longer has it
            putenv('DF_LICENSE_KEY');
            config(['app.license_key' => 'cached-key']);
            $this->assertSame(hash('sha256', 'cached-key'), Snapshot::edition()['license_key_sha256']);
            [$daily, $interim] = $this->reports();
            $this->assertSame(hash('sha256', 'cached-key'), $daily['product']['license_key_sha256']);
            $this->assertSame(hash('sha256', 'cached-key'), $interim['product']['license_key_sha256']);
        } finally {
            $prev === false ? putenv('DF_LICENSE_KEY') : putenv('DF_LICENSE_KEY=' . $prev);
        }
    }

    public function testANewEnvKeepsTheReference()
    {
        $this->instanceTable();
        $env = (string)Sql::state($this->c, 'env_id');
        Keys::newEnv($this->c);
        $this->assertNotSame($env, (string)Sql::state($this->c, 'env_id'));
        Keys::newRun();
        $this->assertSame($this->expected(), Keys::installRef($this->c));
    }
}
