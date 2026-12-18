<?php

use DreamFactory\Core\Database\Connectors\SQLiteConnector;
use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Utility\ScriptingSetting;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * DF_SCRIPTING_DISABLE (df.scripting.disable) and the settings it covers when it turns off all scripting.
 */
class ScriptingSettingTest extends TestCase
{
    /** @var Container|null */
    protected $previous;

    /** @var string Temporary folder holding storage/ and outside/ */
    protected $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previous = Container::getInstance();
        $app = new Container();
        Container::setInstance($app);
        $app->instance('config', new Repository(['df' => ['scripting' => ['disable' => null]]]));

        $this->dir = sys_get_temp_dir() . '/df-scripting-setting-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/storage/databases', 0777, true);
        mkdir($this->dir . '/outside', 0777, true);
        config(['df.db.sqlite_storage' => $this->dir . '/storage/databases/']);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
        Container::setInstance($this->previous);

        parent::tearDown();
    }

    protected function removeTree($path)
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->removeTree($path . '/' . $entry);
            }
            rmdir($path);
        }
    }

    protected function setting($value)
    {
        config(['df.scripting.disable' => $value]);
    }

    public static function allValues()
    {
        return [
            'all'               => ['all', true],
            'padded upper case' => [' ALL ', true],
            'in a list'         => ['php, all', true],
            'joined'            => ['all-php', true],
            'true'              => ['true', true],
            'one'               => ['1', true],
            'yes'               => ['Yes', true],
            'on'                => ['on', true],
            'boolean true'      => [true, true],
            'list of strings'   => [['php', 'all'], true],
            'not set'           => [null, false],
            'empty'             => ['', false],
            'false'             => ['false', false],
            'zero'              => ['0', false],
            'no'                => ['no', false],
            'off'               => ['off', false],
            'boolean false'     => [false, false],
            'one engine'        => ['php', false],
            'engines'           => ['php,nodejs python', false],
            'switch word in a list' => ['php, true', false],
            'similar name'      => ['allow', false],
        ];
    }

    #[DataProvider('allValues')]
    public function testCoversAll($setting, $expected)
    {
        $this->assertSame($expected, ScriptingSetting::coversAll($setting));

        $this->setting($setting);
        $this->assertSame($expected, ScriptingSetting::allDisabled());
    }

    public function testNamesIncludeTheirJoinedParts()
    {
        $this->assertSame(['php', 'nodejs'], ScriptingSetting::names(' PHP ; nodejs '));
        $this->assertSame(['php-nodejs', 'php', 'nodejs'], ScriptingSetting::names('php-nodejs'));
        $this->assertSame(['python2_php', 'python2', 'php'], ScriptingSetting::names('python2_php'));
        $this->assertSame([], ScriptingSetting::names('-, _'));
        $this->assertSame(['all'], ScriptingSetting::names('1'));
        $this->assertSame([], ScriptingSetting::names(new \stdClass()));
    }

    public function testEnvironmentValueIsReadWhenTheConfigHasNoSetting()
    {
        app()->instance('config', new Repository([]));
        putenv('DF_SCRIPTING_DISABLE=all');
        try {
            $this->assertTrue(ScriptingSetting::allDisabled());
            putenv('DF_SCRIPTING_DISABLE=php');
            $this->assertFalse(ScriptingSetting::allDisabled());
        } finally {
            putenv('DF_SCRIPTING_DISABLE');
        }

        config(['df.scripting.disable' => null]);
        putenv('DF_SCRIPTING_DISABLE=all');
        try {
            $this->assertFalse(ScriptingSetting::allDisabled(), 'the configured value applies');
        } finally {
            putenv('DF_SCRIPTING_DISABLE');
        }
    }

    public function testCoreConfigValueIsReadWithoutTheScriptConfig()
    {
        app()->instance('config', new Repository(['df' => ['scripting_disable' => 'all']]));
        $this->assertTrue(ScriptingSetting::allDisabled());

        config(['df.scripting_disable' => 'php']);
        putenv('DF_SCRIPTING_DISABLE=all');
        try {
            $this->assertFalse(ScriptingSetting::allDisabled(), 'the configured value applies');
        } finally {
            putenv('DF_SCRIPTING_DISABLE');
        }

        config(['df.scripting.disable' => 'php', 'df.scripting_disable' => 'all']);
        $this->assertFalse(ScriptingSetting::allDisabled(), 'the df-script value applies');
    }

    public function testCheckRefusesOnlyWhileAllScriptingIsDisabled()
    {
        $this->setting('php');
        ScriptingSetting::check('A custom mail command');

        $this->setting('all');
        try {
            ScriptingSetting::check('A custom mail command', 'Leave the command empty.');
            $this->fail('refused');
        } catch (ServiceUnavailableException $ex) {
            $this->assertSame(
                'A custom mail command is not available while all scripting is disabled for this instance. ' .
                'Leave the command empty.',
                $ex->getMessage()
            );
            $this->assertSame(503, $ex->getStatusCode());
        }
    }

    public function testOdbcDriverPathMustBeTheOperatorDriver()
    {
        $operator = $this->dir . '/outside/driver.so';
        $other = $this->dir . '/storage/other.so';
        touch($operator);
        touch($other);
        symlink($operator, $this->dir . '/outside/link.so');

        // not set: any driver
        ScriptingSetting::checkOdbcDriver($other, $operator);

        $this->setting('all');
        foreach ([null, '', 'HDBODBC', '{Simba Trino ODBC Driver}', $operator, '{' . $operator . '}',
                     $this->dir . '/outside/link.so'] as $driver) {
            ScriptingSetting::checkOdbcDriver($driver, $operator);
        }
        foreach ([$other, '{' . $other . '}', $this->dir . '/outside/missing.so', 'lib/driver.so'] as $driver) {
            try {
                ScriptingSetting::checkOdbcDriver($driver, $operator);
                $this->fail("refused: $driver");
            } catch (ServiceUnavailableException $ex) {
                $this->assertStringContainsString("An ODBC driver path other than $operator is not available", $ex->getMessage());
                $this->assertStringNotContainsString($other, $ex->getMessage());
            }
        }

        // names and paths with connection string separators
        foreach (['HDBODBC;SAVEFILE=x', "HDBODBC\nx", '{a{b}', $operator . ';x', "{" . $operator . "\r}"] as $driver) {
            try {
                ScriptingSetting::checkOdbcDriver($driver, $operator);
                $this->fail('refused: ' . json_encode($driver));
            } catch (ServiceUnavailableException $ex) {
                $this->assertStringContainsString(
                    "An ODBC driver with ';', '{', '}' or a line break in its name or path is not available",
                    $ex->getMessage()
                );
            }
        }

        // several drivers the operator installed
        ScriptingSetting::checkOdbcDriver($other, [$operator, $other]);
        $this->expectExceptionMessage("An ODBC driver path other than $operator or /opt/vendor/driver.so is not available");
        ScriptingSetting::checkOdbcDriver($this->dir . '/outside/missing.so', [$operator, '/opt/vendor/driver.so']);
    }

    public function testOdbcValuesWithoutSeparators()
    {
        $values = ['host' => "h;Driver=/tmp/x.so", 'port' => 443];
        ScriptingSetting::checkOdbcValues($values);

        $this->setting('all');
        ScriptingSetting::checkOdbcValues(['host' => 'db.example.com', 'port' => 443, 'database' => null, 'opts' => []]);
        foreach (["h;x", "h{x", "h}x", "h\nx", "h\rx", "h\0x"] as $value) {
            try {
                ScriptingSetting::checkOdbcValues(['port' => 443, 'host' => $value]);
                $this->fail('refused: ' . json_encode($value));
            } catch (ServiceUnavailableException $ex) {
                $this->assertStringContainsString('An ODBC connection value (host)', $ex->getMessage());
            }
        }

        // lookups in a configuration being saved are checked with their values when the service connects
        ScriptingSetting::checkOdbcValues(['username' => '{db_user}', 'password' => 'p{db.pass}x'], true);
        foreach (['{db_user}', '{x;Driver=/tmp/x.so}', "{a}\n", '{a}{', '}'] as $value) {
            try {
                ScriptingSetting::checkOdbcValues(['username' => $value], '{db_user}' !== $value);
                $this->fail('refused: ' . json_encode($value));
            } catch (ServiceUnavailableException $ex) {
                $this->assertStringContainsString('An ODBC connection value (username)', $ex->getMessage());
            }
        }
    }

    public function testPostgresValuesWithoutSeparators()
    {
        $quoted = ['database', 'application_name'];
        $refused = ["h sslkey=/tmp/x.so:k", "h;sslmode=disable", "h\tx", "h\nx", "h'x", 'h\\x', "h\0x"];
        foreach ($refused as $value) {
            ScriptingSetting::checkPostgresValues(['host' => $value, 'database' => $value], $quoted);
        }

        $this->setting('all');
        ScriptingSetting::checkPostgresValues([
            'host'             => 'db-1.example.com,db-2.example.com',
            'port'             => 5432,
            'sslmode'          => 'verify-full',
            'database'         => 'sales data; 2026',
            'application_name' => 'Reporting app',
            'schema'           => null,
        ], $quoted);
        foreach ($refused as $value) {
            try {
                ScriptingSetting::checkPostgresValues(['port' => 5432, 'host' => $value], $quoted);
                $this->fail('refused: ' . json_encode($value));
            } catch (ServiceUnavailableException $ex) {
                $this->assertSame(
                    "A PostgreSQL connection value (host) with a space, ';', a single quote or a backslash " .
                    'is not available while all scripting is disabled for this instance.',
                    $ex->getMessage()
                );
            }
        }
        foreach (["x' sslkey='/tmp/x.so:k", 'x\\', "x\0"] as $value) {
            try {
                ScriptingSetting::checkPostgresValues(['database' => 'db', 'application_name' => $value], $quoted);
                $this->fail('refused: ' . json_encode($value));
            } catch (ServiceUnavailableException $ex) {
                $this->assertStringContainsString(
                    'A PostgreSQL connection value (application_name) with a single quote or a backslash',
                    $ex->getMessage()
                );
            }
        }

        // lookups in a configuration being saved are checked with their values when the service connects
        ScriptingSetting::checkPostgresValues(['host' => '{db_host}', 'port' => '{db.port}'], $quoted, true);
        $this->expectExceptionMessage('A PostgreSQL connection value (host)');
        ScriptingSetting::checkPostgresValues(['host' => '{db_host} sslmode=disable'], $quoted, true);
    }

    public function testHttpUrls()
    {
        ScriptingSetting::checkHttpUrl('file:///var/tmp/x', 'A base URL');

        $this->setting('all');
        foreach ([null, '', ' ', 'https://api.example.com/v1', 'HTTP://api.example.com', ['x']] as $url) {
            ScriptingSetting::checkHttpUrl($url, 'A base URL');
        }
        ScriptingSetting::checkHttpUrl('{api_url}/v1', 'A base URL', true);
        foreach (['file:///var/tmp/x', 'gopher://h/x', 'api.example.com/v1', '{api_url}/v1'] as $url) {
            try {
                ScriptingSetting::checkHttpUrl($url, 'A base URL');
                $this->fail("refused: $url");
            } catch (ServiceUnavailableException $ex) {
                $this->assertSame(
                    'A base URL without an http or https scheme is not available while all scripting is disabled ' .
                    'for this instance. Start the URL with http:// or https://.',
                    $ex->getMessage()
                );
            }
        }
    }

    public function testCurlOptions()
    {
        if (!extension_loaded('curl')) {
            $this->markTestSkipped('curl is not loaded');
        }
        ScriptingSetting::checkCurlOptions(['CURLOPT_COOKIEJAR' => '/var/tmp/jar']);

        $this->setting('all');
        ScriptingSetting::checkCurlOptions(null);
        ScriptingSetting::checkCurlOptions([
            'CURLOPT_TIMEOUT'  => 5,
            CURLOPT_CAINFO     => '/etc/ssl/certs/ca-certificates.crt',
            'CURLOPT_PROXY'    => 'http://proxy.example.com:3128',
            'X_CUSTOM'         => 1,
        ]);
        $refused = [
            'CURLOPT_COOKIEJAR'          => 'CURLOPT_COOKIEJAR',
            (string)CURLOPT_COOKIEJAR    => 'CURLOPT_COOKIEJAR',
            'CURLOPT_SSLENGINE'          => 'CURLOPT_SSLENGINE',
            'CURLOPT_UNIX_SOCKET_PATH'   => 'CURLOPT_UNIX_SOCKET_PATH',
            'CURLOPT_PROTOCOLS'          => 'CURLOPT_PROTOCOLS',
            'CURLOPT_WRITEFUNCTION'      => 'CURLOPT_WRITEFUNCTION',
            (string)CURLOPT_HEADERFUNCTION => 'CURLOPT_HEADERFUNCTION',
        ];
        foreach ($refused as $key => $name) {
            try {
                ScriptingSetting::checkCurlOptions(['CURLOPT_TIMEOUT' => 5, $key => 'x']);
                $this->fail("refused: $key");
            } catch (ServiceUnavailableException $ex) {
                $this->assertSame(
                    "The cURL option $name is not available while all scripting is disabled for this instance. " .
                    'Remove it from the service options.',
                    $ex->getMessage()
                );
            }
        }
    }

    public function testSqliteDatabaseInStorage()
    {
        $storage = $this->dir . '/storage/databases';
        mkdir($storage . '/sub');
        symlink($this->dir . '/outside', $storage . '/elsewhere');

        foreach ([':memory:', 'name.sqlite', $storage . '/name.sqlite', $storage . '/sub/name.sqlite',
                     $storage . '/new/name.sqlite', $this->dir . '/storage/databases/sub/../name.sqlite'] as $database) {
            $this->assertTrue(SQLiteConnector::isInStorage($database), $database);
        }
        foreach ([$this->dir . '/outside/name.sqlite', $storage . '/../name.sqlite', $storage . '/elsewhere/name.sqlite',
                     $storage . '/new/../../name.sqlite', '/name.sqlite', 'relative/name.sqlite', 'file:name.sqlite?mode=rwc/x'] as $database) {
            $this->assertFalse(SQLiteConnector::isInStorage($database), $database);
        }
    }

    public function testSqliteServiceConnectionOutsideStorage()
    {
        $outside = $this->dir . '/outside/service.sqlite';
        $connector = new SQLiteConnector();

        // not set: unchanged
        $connector->connect(['name' => 'service.db1', 'database' => $outside]);
        $this->assertFileExists($outside);
        unlink($outside);

        $this->setting('all');
        try {
            $connector->connect(['name' => 'service.db1', 'database' => $outside]);
            $this->fail('refused');
        } catch (ServiceUnavailableException $ex) {
            $this->assertStringStartsWith(
                'A SQLite database outside the SQLite storage folder is not available while all scripting is disabled',
                $ex->getMessage()
            );
        }
        $this->assertFileDoesNotExist($outside);

        $connector->connect(['name' => 'service.db2', 'database' => 'name.sqlite']);
        $this->assertFileExists($this->dir . '/storage/databases/name.sqlite');

        // connections the operator configures, e.g. the system database, are not service connections
        $connector->connect(['name' => 'sqlite', 'database' => $outside]);
        $this->assertFileExists($outside);

        SQLiteConnector::checkLocation('name.sqlite');
        $this->expectException(ServiceUnavailableException::class);
        SQLiteConnector::checkLocation($outside);
    }
}
