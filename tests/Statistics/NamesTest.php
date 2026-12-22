<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\Names;

class NamesTest extends StatsTestCase
{
    public function tearDown(): void
    {
        Names::reset();
        parent::tearDown();
    }

    public function testToolResolver()
    {
        $this->assertSame(Dims::TOOL_UNKNOWN, Names::tool(8, 'get_tables'));   // no resolver registered
        $calls = 0;
        Names::registerToolResolver(function (int $id) use (&$calls) {
            $calls++;

            return $id === 8 ? ['get_tables'] : [];
        });
        $this->assertSame('get_tables', Names::tool(8, 'get_tables'));
        $this->assertSame(Dims::TOOL_UNKNOWN, Names::tool(8, 'other'));
        $this->assertSame(Dims::TOOL_UNKNOWN, Names::tool(0, 'get_tables'));
        $this->assertSame('', Names::tool(8, ''));
        $this->assertSame(1, $calls);   // cached per service
        Names::registerToolResolver(function () {
            throw new \RuntimeException('x');
        });
        $this->assertSame(Dims::TOOL_UNKNOWN, Names::tool(8, 'get_tables'));
    }

    public function testToolResolverReadsThroughTheStatisticsConnection()
    {
        $seen = [];
        Names::registerToolResolver(function (int $id, $c = null) use (&$seen) {
            $seen[] = $c;

            return ['get_tables'];
        });
        $this->assertSame('get_tables', Names::tool(8, 'get_tables'));
        $this->assertSame([null], $seen, 'no flush running: no connection');

        $c = \DreamFactory\Core\Statistics\Sql::connection();
        \DreamFactory\Core\Statistics\Flusher::services($c);
        $this->assertSame('get_tables', Names::tool(9, 'get_tables'));
        $this->assertSame($c, $seen[1]);

        \DreamFactory\Core\Statistics\Sql::purge();
        Names::tool(10, 'get_tables');
        $this->assertNull($seen[2], 'closed with the statistics connection');
    }

    public function testHashesAreKeyedAndStable()
    {
        $k1 = str_repeat('a', 32);
        $k2 = str_repeat('b', 32);
        $this->assertSame(16, strlen(Names::serviceHash($k1, 5)));
        $this->assertSame(Names::serviceHash($k1, 5), Names::serviceHash($k1, 5));
        $this->assertNotSame(Names::serviceHash($k1, 5), Names::serviceHash($k2, 5));
        $this->assertSame('', Names::serviceHash($k1, 0));
        $this->assertSame('~other', Names::toolHash($k1, 5, '~other'));
        $this->assertNotSame(Names::toolHash($k1, 5, 'a'), Names::toolHash($k1, 6, 'a'));
    }

    public function testPublicTypesComeFromTheTypeRegistry()
    {
        // the registry of this installation: every type registered by a DreamFactory package is public
        $types = Names::typeGroups();
        if ($types === []) {
            $this->markTestSkipped('no service types registered');
        }
        $type = array_key_first($types);
        $this->assertTrue(Names::isPublicType($type));
        $this->assertSame($type, Names::typeX('k', $type));
        $this->assertSame($types[$type], Names::groupOf($type));
        $this->assertFalse(Names::isPublicType('private_type'));
        $this->assertMatchesRegularExpression('/^custom:[0-9a-f]{8}$/', Names::typeX('k', 'private_type'));
        $this->assertMatchesRegularExpression('/^custom:[0-9a-f]{8}$/', Names::groupX('k', 'Private Group'));
    }

    public function testPublicModelAllowlist()
    {
        foreach (['gpt-4o', 'gpt-4.1-mini', 'o3-mini', 'o1', 'claude-sonnet-4-5', 'gemini-2.5-pro', 'llama3.1',
                     'mistral-large-latest', 'command-r-plus', 'text-embedding-3-small'] as $m) {
            $this->assertTrue(Names::publicModel($m), $m);
            $this->assertSame(strtolower($m), Names::modelX('k', $m));
        }
        foreach (['ft:gpt-4o:acme-bank:x', 'accounts/acme/models/x', 'my-deployment', 'gpt-4o@acme', '',
                     'claude-' . str_repeat('x', 60), 'acme-bank-gpt'] as $m) {
            $this->assertFalse(Names::publicModel($m), $m);
        }
        $this->assertMatchesRegularExpression('/^m:[0-9a-f]{16}$/', Names::modelX('k', 'ft:gpt-4o:acme-bank:x'));
        $this->assertStringNotContainsString('acme', Names::modelX('k', 'ft:gpt-4o:acme-bank:x'));
        // an alias name is never sent in clear, even when it looks like a public model id
        $this->assertMatchesRegularExpression('/^m:[0-9a-f]{16}$/', Names::modelX('k', 'gpt-4o', ['gpt-4o']));
    }

    public function testConnectorCanonicalPerType()
    {
        $c = fn($t, $cfg, $l = []) => Names::connectorCanonical($t, $cfg, $l);
        // loopback forms, default ports, case, trailing dot
        $this->assertSame('db|loopback:3306|sales', $c('mysql', ['host' => 'localhost', 'database' => 'sales']));
        $this->assertSame('db|loopback:3306|sales', $c('mysql', ['host' => '127.0.0.1', 'port' => 3306,
            'database' => 'sales']));
        $this->assertSame('db|loopback:3306|sales', $c('mysql', ['host' => '[::1]:3306', 'database' => 'sales']));
        $this->assertSame('db|db.example.com:5432|crm', $c('pgsql', ['host' => 'DB.Example.com.', 'database' => 'crm']));
        $this->assertSame('db|db.example.com:6432|crm', $c('pgsql', ['host' => 'db.example.com:6432',
            'database' => 'crm']));
        // two services on the same target share a key, a different database does not
        $k = 'key';
        $this->assertSame(Names::connectorKey('mysql', ['host' => 'localhost', 'database' => 'a'], $k),
            Names::connectorKey('mariadb', ['host' => '127.0.0.1', 'port' => '3306', 'database' => 'a'], $k));
        $this->assertNotSame(Names::connectorKey('mysql', ['host' => 'h', 'database' => 'a'], $k),
            Names::connectorKey('mysql', ['host' => 'h', 'database' => 'b'], $k));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/',
            Names::connectorKey('mysql', ['host' => 'h', 'database' => 'a'], $k));
        // SQL Server named instance and host,port form
        $this->assertSame('db|sql01\\inst2|erp', $c('sqlsrv', ['host' => 'SQL01\\Inst2', 'database' => 'erp']));
        $this->assertSame('db|sql01:14330|erp', $c('sqlsrv', ['host' => 'sql01,14330', 'database' => 'erp']));
        $this->assertSame('db|sql01:1433|erp', $c('sqlsrv', ['host' => 'sql01', 'database' => 'erp']));
        // Oracle service name or SID
        $this->assertSame('db|ora:1521|service:orclpdb', $c('oracle', ['host' => 'ora', 'service_name' => 'ORCLPDB']));
        $this->assertSame('db|ora:1522|sid:xe', $c('oracle', ['connection_string' =>
            '(DESCRIPTION=(ADDRESS=(PROTOCOL=TCP)(HOST=ora)(PORT=1522))(CONNECT_DATA=(SID=XE)))']));
        // Snowflake account
        $this->assertSame('snowflake|acme-xy123|analytics', $c('snowflake', ['account' =>
            'ACME-XY123.snowflakecomputing.com', 'database' => 'ANALYTICS']));
        // MongoDB multi-host lists are sorted, the database counts
        $a = $c('mongodb', ['dsn' => 'mongodb://u:p@b.example:27018,A.example/app?replicaSet=rs0']);
        $b = $c('mongodb', ['dsn' => 'mongodb://a.example:27017,b.example:27018/app']);
        $this->assertSame('mongo|a.example:27017,b.example:27018|app', $a);
        $this->assertSame($a, $b);
        $this->assertSame('mongo|loopback:27017|app', $c('mongodb', ['host' => 'localhost', 'database' => 'app']));
        // files and remote services
        $this->assertSame('bucket|aws_s3|reports', $c('aws_s3', ['container' => 'Reports', 'region' => 'us-east-1']));
        $this->assertSame('azure_blob|acct|media', $c('azure_blob', ['account_name' => 'acct', 'container' => 'media']));
        $this->assertSame('url|https|api.example.com:443', $c('rws', ['base_url' => 'https://API.example.com/v1/x']));
        $this->assertSame('url|http|api.example.com:8080', $c('soap', ['wsdl' => 'http://api.example.com:8080/s?wsdl']));
        $this->assertSame('host|ftp.example.com:21', $c('ftp_file', ['host' => 'ftp.example.com']));
        // lookups: resolved from the given lookups, else unknown
        $this->assertSame('db|db1.internal:3306|sales', $c('mysql', ['host' => '{db_host}', 'database' => 'sales'],
            ['db_host' => 'db1.internal']));
        $this->assertNull($c('mysql', ['host' => '{db_host}', 'database' => 'sales']));
        $this->assertNull($c('mysql', ['host' => 'h', 'database' => '{private_db}']));
        $this->assertNull(Names::connectorKey('mysql', ['host' => '{x}'], $k));
        // the seeded SQLite database
        $this->assertSame('builtin', $c('sqlite', ['database' => 'db.sqlite']));
        $this->assertSame('builtin', Names::connectorKey('sqlite', ['database' => '/opt/dreamfactory/storage/databases/db.sqlite'], $k));
        $this->assertSame('file|/data/x.sqlite', $c('sqlite', ['database' => '/data/x.sqlite']));
        // nothing to identify the target
        $this->assertNull($c('mysql', []));
    }
}
