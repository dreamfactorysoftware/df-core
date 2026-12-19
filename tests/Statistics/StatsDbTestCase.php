<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\ConsoleSink;
use DreamFactory\Core\Statistics\DayFacts;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\Names;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Request statistics tests that need the statistics tables: an in-memory SQLite connection with the migration
 * applied, a small service and app table, and a fixed service type registry.
 */
abstract class StatsDbTestCase extends StatsTestCase
{
    protected const CONN = 'stat_mem';

    protected const TYPES = [
        'mysql'      => 'Database',
        'pgsql'      => 'Database',
        'sqlite'     => 'Database',
        'aws_s3'     => 'File',
        'local_file' => 'File',
        'rws'        => 'Remote Service',
        'system'     => 'System',
        'user'       => 'User',
        'mcp'        => 'MCP',
        'system_mcp' => 'MCP',
        'nodejs'     => 'Script',
        'oauth_github' => 'OAuth',
        'openai'     => 'AI',
    ];

    protected const SERVICES = [
        [1, 'system', 'system'],
        [5, 'db', 'mysql'],
        [6, 'files', 'local_file'],
        [7, 'pg', 'pgsql'],
        [8, 'mcp1', 'mcp'],
        [9, 'sysmcp', 'system_mcp'],
        [10, 'node1', 'nodejs'],
    ];

    protected Connection $c;

    public function setUp(): void
    {
        parent::setUp();
        config([
            'app.key'                            => 'base64:' . base64_encode(str_repeat("\x01", 32)),
            'database.connections.' . static::CONN => $this->connectionConfig(),
        ]);
        DB::purge(static::CONN);
        Sql::$fixed = static::CONN;
        $this->c = DB::connection(static::CONN);
        $this->migrate($this->c);
        // as the first rollup does (the migration leaves the installation identity to it)
        Keys::ensureIdentity($this->c, time());
        $this->seedSystem($this->c);
        Names::useTypes(static::TYPES);
    }

    public function tearDown(): void
    {
        DB::purge(static::CONN);
        parent::tearDown();
    }

    protected function connectionConfig(): array
    {
        return ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false];
    }

    protected function resetStatics(): void
    {
        parent::resetStatics();
        Flusher::reset();
        Names::reset();
        Keys::reset();
        ConsoleSink::reset();
        Rollup::$dbNow = null;
        Rollup::$beforeRun = null;
        DayFacts::$beforePart = null;
        Sql::reset();
    }

    /** Runs the statistics migration on $c. */
    protected function migrate(Connection $c): void
    {
        $prev = DB::getDefaultConnection();
        DB::setDefaultConnection($c->getName());
        try {
            $m = require __DIR__ . '/../../database/migrations/2026_12_20_000001_create_stat_tables.php';
            $m->up();
        } finally {
            DB::setDefaultConnection($prev);
        }
    }

    protected function seedSystem(Connection $c): void
    {
        $schema = $c->getSchemaBuilder();
        if (!$schema->hasTable('service')) {
            $schema->create('service', function ($t) {
                $t->integer('id')->primary();
                $t->string('name', 40);
                $t->string('type', 40);
            });
            foreach (static::SERVICES as [$id, $name, $type]) {
                $c->table('service')->insert(['id' => $id, 'name' => $name, 'type' => $type]);
            }
        }
        if (!$schema->hasTable('app')) {
            $schema->create('app', function ($t) {
                $t->integer('id')->primary();
                $t->string('name', 64);
            });
            foreach ([[1, 'admin'], [2, 'api_docs'], [3, 'file_manager'], [4, 'crm'], [5, 'orders_portal']] as $a) {
                $c->table('app')->insert(['id' => $a[0], 'name' => $a[1]]);
            }
        }
    }

    /** An encoded segment line with defaults for an external REST request to service 5 (db). */
    protected function line(array $f = []): string
    {
        return LineFormat::encode($f + [
                'ts'       => 1766102400,
                'kind'     => 'e',
                'channel'  => 'api',
                'origin'   => 'ext',
                'svc_id'   => 5,
                'svc_name' => 'db',
                'svc_type' => 'mysql',
                'verb'     => 'GET',
                'status'   => 200,
                'stop'     => 'service',
                'requestor' => 1,
                'app_id'   => 4,
                'role_id'  => 2,
                'user_id'  => 9,
                'n'        => 1,
                'units'    => 1,
                'bytes'    => 100,
                'dur_ms'   => 20,
            ]);
    }

    /** This node's directory under the configured root. */
    protected function nodeDir(?string $key = null): string
    {
        return $this->dir . '/' . ($key ?? NodeIdentity::key());
    }

    /** Writes a segment file named for time $t with the given lines; returns its path. */
    protected function segment(int $t, string $lines, ?string $key = null, string $suffix = ''): string
    {
        $key ??= NodeIdentity::key();
        $dir = $this->nodeDir($key);
        @mkdir($dir, 0775, true);
        $name = SegmentWriter::segmentName($t, hexdec(substr($key, 0, 4)) % 60, SegmentWriter::period());
        $path = $dir . '/' . $name . $suffix . '.seg';
        file_put_contents($path, $lines, FILE_APPEND);

        return $path;
    }

    protected function rows(string $table, array $where = []): int
    {
        $q = $this->c->table($table);
        foreach ($where as $k => $v) {
            $q->where($k, $v);
        }

        return (int)$q->count();
    }

    protected function sum(string $table, string $col, array $where = []): int
    {
        $q = $this->c->table($table);
        foreach ($where as $k => $v) {
            $q->where($k, $v);
        }

        return (int)$q->sum($col);
    }

    protected function lease(?int $now = null): Lease
    {
        $l = Lease::acquire($this->c, $now ?? time());
        $this->assertNotNull($l);

        return $l;
    }

    /** Inserts stat_bucket rows directly (as the flusher would). */
    protected function bucket(array $dims, int $day, int $hour, int $segId = 1, array $m = []): void
    {
        $d = \DreamFactory\Core\Statistics\Dims::normalize($dims + ['kind' => 'e', 'channel' => 'api', 'origin' => 'ext',
                'service_id' => 5, 'service_name' => 'db', 'service_type' => 'mysql', 'verb' => 'GET',
                'status' => 200, 'stop' => 'service', 'requestor' => 1]);
        $this->c->table('stat_bucket')->insert(['segment_id' => $segId, 'node_id' => 1, 'day' => $day, 'hour' => $hour]
            + $d + ['dims_key' => \DreamFactory\Core\Statistics\Dims::key($d)] + $m + ['n' => 1, 'units' => 1]);
    }
}
