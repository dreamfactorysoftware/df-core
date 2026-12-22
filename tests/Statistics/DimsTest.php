<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\LineFormat;

class DimsTest extends StatsTestCase
{
    public function testNormalizeCastsDriverValuesTheSameWay()
    {
        $mysql = ['kind' => 'e', 'channel' => 'api', 'service_id' => 5, 'status' => 200, 'cache_hit' => 1, 'admin' => 0,
                  'agent' => 0, 'flags' => 0, 'verb' => 'GET'];
        $sqlsrv = ['kind' => 'e', 'channel' => 'api', 'service_id' => '5', 'status' => '200', 'cache_hit' => '1',
                   'admin' => '0', 'agent' => '0', 'flags' => '0', 'verb' => 'get'];
        $pgsql = ['kind' => 'e', 'channel' => 'api', 'service_id' => 5, 'status' => 200, 'cache_hit' => true,
                  'admin' => false, 'agent' => 'f', 'flags' => 0, 'verb' => 'GET', 'extra' => 'ignored'];
        $this->assertSame(Dims::normalize($mysql), Dims::normalize($sqlsrv));
        $this->assertSame(Dims::normalize($mysql), Dims::normalize($pgsql));
        $this->assertSame(Dims::key($mysql), Dims::key($pgsql));
        $this->assertSame(array_keys(Dims::SCHEMA), array_keys(Dims::normalize([])));
        $this->assertSame(32, strlen(Dims::key([])));
    }

    public function testUnknownEnumerationValuesBecomeOther()
    {
        $d = Dims::normalize(['kind' => 'z', 'channel' => 'nope', 'origin' => 'x', 'verb' => 'BREW', 'stop' => 'q',
                              'mcp_method' => 'a/b', 'outcome' => 'meh', 'service_name' => str_repeat('n', 80)]);
        $this->assertSame('e', $d['kind']);
        $this->assertSame('other', $d['channel']);
        $this->assertSame('other', $d['origin']);
        $this->assertSame('other', $d['verb']);
        $this->assertSame('other', $d['stop']);
        $this->assertSame('other', $d['mcp_method']);
        $this->assertSame('other', $d['outcome']);
        $this->assertSame(64, strlen($d['service_name']));
    }

    public function testFromLineMeasures()
    {
        $l = LineFormat::decode(LineFormat::encode(['ts' => 1, 'kind' => 'e', 'status' => 503, 'dur_ms' => 1500,
                                                    'bytes' => 10, 'agent_id' => 7, 'n' => 1, 'units' => 3]));
        $r = Dims::fromLine($l);
        $this->assertSame(1, $r['agent']);
        $this->assertSame(['n' => 1, 'units' => 3, 'bytes' => 10, 'dur_ms' => 1500, 'slow' => 1, 'n_err' => 1],
            Dims::measures($r));
        $inner = Dims::fromLine(LineFormat::decode(LineFormat::encode(['ts' => 1, 'kind' => 'i', 'status' => 200,
                                                                         'n' => 4, 'units' => 4, 'bytes' => 9])));
        $this->assertSame(0, $inner['bytes']);
        $this->assertSame(4, $inner['n']);
        $this->assertSame(200, Dims::statusClass(204));
        $this->assertSame(400, Dims::statusClass(429));
    }

    public function testCanonicalEncodingSortsKeysRecursivelyAndKeepsLists()
    {
        $this->assertSame('{"a":1,"b":{"c":"x/y","d":[3,1,2]}}',
            Canonical::encode(['b' => ['d' => [3, 1, 2], 'c' => 'x/y'], 'a' => 1]));
        $this->assertSame('["é"]', Canonical::encode(['é']));
    }

    public function testCanonicalRowsGroupByExportDimensions()
    {
        $base = ['kind' => 'e', 'channel' => 'api', 'origin' => 'ext', 'service_hash' => 'aaaa', 'type_x' => 'mysql',
                 'group_x' => 'Database', 'service_class' => 'data', 'connector_class' => 'database', 'is_system' => 0,
                 'verb' => 'GET', 'status' => 200, 'stop' => 'service', 'cache_hit' => 0, 'requestor' => 1,
                 'app_class' => 'user_app', 'agent' => 0, 'admin' => 0, 'mcp_method' => '', 'tool_hash' => '',
                 'outcome' => '', 'flags' => 0];
        // two user apps (different local app ids) on one service: one export row
        $rows = [
            $base + ['app_id' => 4, 'n' => 3, 'units' => 3, 'bytes' => 30],
            $base + ['app_id' => 5, 'n' => '2', 'units' => '2', 'bytes' => '20'],
            ['verb' => 'DELETE'] + $base + ['n' => 1, 'units' => 1],
        ];
        $c = Canonical::rows($rows);
        $this->assertCount(2, $c);
        $this->assertSame(27, count($c[0]));
        $this->assertSame('DELETE', $c[0][9]);
        $this->assertSame([5, 5, 50, 0, 0, 0], array_slice($c[1], 21));
        $adj = Canonical::adjustRows([['day' => 20261201] + $base + ['n' => 1], ['day' => '20261130'] + $base + ['n' => 2]]);
        $this->assertSame(20261130, $adj[0][0]);
        $this->assertSame(2, $adj[0][22]);
    }

    public function testChainArithmetic()
    {
        $g = Canonical::genesis('env');
        $this->assertSame(hash('sha256', 'df-stat-genesis:env'), $g);
        $d = hash('sha256', 'x');
        $this->assertSame(hash('sha256', hex2bin($g) . hex2bin($d)), Canonical::head($g, $d));
        $this->assertSame(hash_hmac('sha256', $g, 'k'), Canonical::mac($g, 'k'));
    }
}
