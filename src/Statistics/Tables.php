<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/**
 * The statistics tables: creation and repair, used by the migration and by `php artisan df:stats install`.
 *
 * Each table is created only when missing; for a table that exists, missing unique keys are added (MySQL adds them in
 * a separate statement, so an interrupted creation can leave a table without one). Every step runs on its own and a
 * failure is reported and skipped, never thrown, so a migration run never fails because of statistics. Only when
 * every table and key is in place is the stat_state row 'schema:version' written; until then the statistics runtime
 * treats the tables as missing and keeps requests in the buffer files.
 *
 * Only column types that behave the same on MySQL/MariaDB, PostgreSQL, SQL Server and SQLite are used: flags are
 * small unsigned integers (never boolean), unique keys have no nullable columns, every table has a primary key and
 * there are no foreign keys (statistics outlive deleted services and apps).
 */
final class Tables
{
    public const VERSION = '1';

    /** Unique keys each table must have (primary keys included), by table. */
    public const UNIQUE = [
        'stat_node'       => [['node_key']],
        'stat_segment'    => [['node_id', 'name', 'sha1']],
        'stat_bucket'     => [['segment_id', 'day', 'hour', 'dims_key']],
        'stat_bucket_ids' => [['segment_id', 'day', 'kind', 'ref_id']],
        'stat_hop'        => [['segment_id', 'trace8', 'role', 'day', 'hour', 'dims_key']],
        'stat_hour'       => [['day', 'hour', 'dims_key']],
        'stat_day'        => [['day', 'dims_key']],
        'stat_adjust'     => [],
        'stat_chain'      => [['day']],
        'stat_snapshot'   => [['day']],
        'stat_distinct'   => [['day', 'kind', 'ref_id']],
        'stat_state'      => [['name']],
    ];

    /**
     * Columns added after a table was first released, by table: an existing table gets the ones it lacks (by the
     * migration that adds them and by df:stats install or repair, never by the runtime).
     */
    public const ADDED_COLUMNS = [
        'stat_node' => ['env'],
    ];

    /** Test hook: called with the table name before each table is created (may throw). */
    public static ?\Closure $beforeCreate = null;

    /**
     * Creates what is missing. Returns ['complete' => bool, 'tables' => [table => created|present|repaired|failed],
     * 'errors' => [table => message]].
     */
    public static function install(Connection $c, ?int $now = null): array
    {
        $now ??= time();
        $rep = ['complete' => false, 'tables' => [], 'errors' => [], 'columns' => []];
        $schema = $c->getSchemaBuilder();
        foreach (self::definitions() as $table => $define) {
            try {
                if (!$schema->hasTable($table)) {
                    if (self::$beforeCreate !== null) {
                        (self::$beforeCreate)($table);
                    }
                    $schema->create($table, $define);
                    $rep['tables'][$table] = 'created';
                } else {
                    $rep['tables'][$table] = 'present';
                }
                if (self::addMissingKeys($c, $table)) {
                    $rep['tables'][$table] = 'repaired';
                }
            } catch (\Throwable $e) {
                $rep['tables'][$table] = 'failed';
                $rep['errors'][$table] = Guard::describe($e);
                continue;
            }
            try {
                if (self::addMissingColumns($c, $table) !== []) {
                    $rep['tables'][$table] = 'repaired';
                }
            } catch (\Throwable $e) {
                // the table works without its added columns: reported, never a reason to stop
                $rep['columns'][$table] = Guard::describe($e);
            }
        }
        $stateOk = $rep['errors'] === [] || !isset($rep['errors']['stat_state']);
        if ($stateOk) {
            foreach (self::stateRows($now) as $name => $value) {
                try {
                    if (!$c->table('stat_state')->where('name', $name)->exists()) {
                        $c->table('stat_state')->insert(['name' => $name, 'value' => $value, 'updated_at' => $now]);
                    }
                } catch (\Throwable $e) {
                    // inserted concurrently by another run, or the table is not usable
                    try {
                        if (!$c->table('stat_state')->where('name', $name)->exists()) {
                            $rep['errors']['stat_state:' . $name] = Guard::describe($e);
                        }
                    } catch (\Throwable $e2) {
                        $rep['errors']['stat_state:' . $name] = Guard::describe($e2);
                    }
                }
            }
        }
        if ($rep['errors'] === []) {
            try {
                Sql::setState($c, Sql::SCHEMA_STATE, self::VERSION, $now);
                $rep['complete'] = true;
            } catch (\Throwable $e) {
                $rep['errors']['stat_state:' . Sql::SCHEMA_STATE] = Guard::describe($e);
            }
        }

        return $rep;
    }

    /**
     * Adds the columns of ADDED_COLUMNS that $table lacks (each nullable or with a default, so existing rows stay
     * valid). Returns the columns added; throws when the table cannot be changed (install() reports and skips it).
     */
    public static function addMissingColumns(Connection $c, string $table): array
    {
        $added = [];
        foreach (self::ADDED_COLUMNS[$table] ?? [] as $col) {
            if ($c->getSchemaBuilder()->hasColumn($table, $col)) {
                continue;
            }
            $c->getSchemaBuilder()->table($table, function (Blueprint $t) use ($table, $col) {
                self::column($t, $table, $col);
            });
            $added[] = $col;
        }

        return $added;
    }

    /** Definition of one column of ADDED_COLUMNS (shared by the table definition and addMissingColumns()). */
    private static function column(Blueprint $t, string $table, string $col): void
    {
        match ($table . '.' . $col) {
            // environment facts of the node: classes and keyed hashes only, refreshed at most hourly (see EnvFacts)
            'stat_node.env' => $t->text('env')->nullable(),
        };
    }

    /** True when every column of ADDED_COLUMNS exists. */
    public static function columnsComplete(Connection $c): bool
    {
        try {
            foreach (self::ADDED_COLUMNS as $table => $cols) {
                foreach ($cols as $col) {
                    if (!$c->getSchemaBuilder()->hasColumn($table, $col)) {
                        return false;
                    }
                }
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Which statistics tables keep the runtime from using them: ['missing' => [table], 'different' => [table =>
     * [columns it lacks]]]. A table is different when it exists without a column of its definition (columns of
     * ADDED_COLUMNS excepted: install() adds those): most likely a table of the same name that belongs to something
     * else. Both lists empty while Sql::check() is not 'ok' means the installation was not finished (install() does
     * that). Throws when the database cannot be asked. Not used on the request path (two queries per table).
     */
    public static function diagnose(Connection $c): array
    {
        $out = ['missing' => [], 'different' => []];
        $schema = $c->getSchemaBuilder();
        foreach (self::definitions() as $table => $define) {
            if (!$schema->hasTable($table)) {
                $out['missing'][] = $table;
                continue;
            }
            $bp = new Blueprint($c, $table);
            $define($bp);
            $have = array_map('strtolower', $schema->getColumnListing($table));
            $lacks = [];
            foreach ($bp->getColumns() as $col) {
                $name = (string)$col->get('name');
                if (!in_array(strtolower($name), $have, true) &&
                    !in_array($name, self::ADDED_COLUMNS[$table] ?? [], true)) {
                    $lacks[] = $name;
                }
            }
            if ($lacks !== []) {
                $out['different'][$table] = $lacks;
            }
        }

        return $out;
    }

    /**
     * Short text naming the tables of a diagnose() result, e.g. "stat_bucket (different: no column day, hour),
     * stat_hop (missing)"; '' when it names none.
     */
    public static function describe(array $diag, int $maxColumns = 3): string
    {
        $parts = [];
        foreach ((array)($diag['different'] ?? []) as $table => $cols) {
            $more = count($cols) > $maxColumns ? ', ...' : '';
            $parts[] = $table . ' (different: no column ' . implode(', ', array_slice($cols, 0, $maxColumns)) . $more .
                ')';
        }
        foreach ((array)($diag['missing'] ?? []) as $table) {
            $parts[] = $table . ' (missing)';
        }

        return implode(', ', $parts);
    }

    /** Adds the unique keys of $table that are missing; true when it added one. */
    private static function addMissingKeys(Connection $c, string $table): bool
    {
        $want = self::UNIQUE[$table] ?? [];
        if ($want === []) {
            return false;
        }
        $schema = $c->getSchemaBuilder();
        $have = [];
        foreach ($schema->getIndexes($table) as $ix) {
            if (!empty($ix['unique']) || !empty($ix['primary'])) {
                $cols = array_map('strtolower', (array)($ix['columns'] ?? []));
                sort($cols);
                $have[] = implode(',', $cols);
            }
        }
        $added = false;
        foreach ($want as $cols) {
            $k = $cols;
            sort($k);
            if (in_array(implode(',', $k), $have, true)) {
                continue;
            }
            $schema->table($table, function (Blueprint $t) use ($cols) {
                $t->unique($cols);
            });
            $added = true;
        }

        return $added;
    }

    /**
     * State rows created with the tables. The installation identity (env_id, name_salt, first_day) is not among them:
     * the first rollup creates it (see Keys::ensureIdentity()), so a database migrated when an image is built carries
     * no identity and every instance started from that image gets its own.
     */
    private static function stateRows(int $now): array
    {
        return [
            'lease:rollup'   => null,
            'rollup:next_at' => '0',
        ];
    }

    /** @return array<string,\Closure> table => Blueprint callback, in creation order */
    public static function definitions(): array
    {
        $dims = function (Blueprint $t) {
            $t->string('kind', 1)->default('e');
            $t->string('channel', 12)->default('');
            $t->string('origin', 12)->default('');
            $t->integer('service_id')->default(0);
            $t->string('service_name', 64)->default('');
            $t->string('service_type', 40)->default('');
            $t->string('verb', 8)->default('');
            $t->unsignedSmallInteger('status')->default(0);
            $t->string('stop', 8)->default('');
            $t->unsignedTinyInteger('cache_hit')->default(0);
            $t->unsignedTinyInteger('requestor')->default(0);
            $t->integer('app_id')->default(0);
            $t->integer('role_id')->default(0);
            $t->unsignedTinyInteger('admin')->default(0);
            $t->unsignedTinyInteger('agent')->default(0);
            $t->string('mcp_method', 16)->default('');
            $t->string('tool', 64)->default('');
            $t->string('outcome', 8)->default('');
            $t->unsignedSmallInteger('flags')->default(0);
            $t->char('dims_key', 32);
        };
        $measures = function (Blueprint $t) {
            foreach (['n', 'units', 'bytes', 'dur_ms', 'slow', 'n_err'] as $m) {
                $t->bigInteger($m)->default(0);
            }
        };
        $derived = function (Blueprint $t) {
            $t->string('service_group', 24)->default('');
            $t->string('service_class', 12)->default('');
            $t->string('service_hash', 16)->default('');
            $t->string('tool_hash', 16)->default('');
            $t->string('app_class', 12)->default('');
            $t->unsignedTinyInteger('is_system')->default(0);
            $t->string('connector_class', 16)->default('');
            $t->string('type_x', 40)->default('');
            $t->string('group_x', 24)->default('');
        };

        return [
            'stat_node'       => function (Blueprint $t) {
                $t->increments('id');
                $t->char('node_key', 16);
                $t->string('hostname', 255)->default('');
                $t->bigInteger('first_seen')->default(0);
                $t->bigInteger('last_seen')->default(0);
                $t->string('version', 32)->default('');
                $t->string('sapi', 24)->default('');
                $t->string('os_family', 16)->default('');
                $t->string('install', 32)->default('');
                $t->string('php', 16)->default('');
                $t->string('db_driver', 16)->default('');
                $t->smallInteger('cpu_count')->default(0);
                $t->decimal('cpu_quota', 6, 2)->nullable();
                $t->integer('mem_limit_mb')->nullable();
                $t->unsignedTinyInteger('storage_ok')->default(1);
                $t->integer('skew_s')->default(0);
                $t->bigInteger('dropped_lines')->default(0);
                $t->bigInteger('bad_segments')->default(0);
                $t->bigInteger('stale_segments')->default(0);
                $t->bigInteger('adopted_segments')->default(0);
                self::column($t, 'stat_node', 'env');
                $t->unique('node_key');
            },
            'stat_segment'    => function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('node_id');
                $t->string('name', 32);
                $t->char('sha1', 40);
                $t->integer('lines')->default(0);
                $t->bigInteger('bytes')->default(0);
                $t->integer('bad_lines')->default(0);
                $t->bigInteger('batch_id')->default(0);
                $t->bigInteger('ingested_at')->default(0);
                $t->unique(['node_id', 'name', 'sha1']);
                $t->index('ingested_at');
            },
            'stat_bucket'     => function (Blueprint $t) use ($dims, $measures) {
                $t->bigIncrements('id');
                $t->bigInteger('segment_id');
                $t->integer('node_id');
                $t->integer('day');
                $t->unsignedTinyInteger('hour');
                $dims($t);
                $measures($t);
                $t->unique(['segment_id', 'day', 'hour', 'dims_key']);
                $t->index('day');
            },
            'stat_bucket_ids' => function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->bigInteger('segment_id');
                $t->integer('day');
                $t->string('kind', 8);
                $t->bigInteger('ref_id');
                $t->unique(['segment_id', 'day', 'kind', 'ref_id']);
                $t->index('day');
            },
            'stat_hop'        => function (Blueprint $t) use ($dims, $measures) {
                $t->bigIncrements('id');
                $t->bigInteger('segment_id');
                $t->integer('node_id');
                $t->char('trace8', 8);
                $t->char('role', 1);
                $t->bigInteger('ts')->default(0);
                $t->integer('day');
                $t->unsignedTinyInteger('hour');
                $t->integer('parent_svc')->default(0);
                $dims($t);
                $measures($t);
                $t->unique(['segment_id', 'trace8', 'role', 'day', 'hour', 'dims_key']);
                $t->index('trace8');
                $t->index('day');
            },
            'stat_hour'       => function (Blueprint $t) use ($dims, $measures) {
                $t->bigIncrements('id');
                $t->integer('day');
                $t->unsignedTinyInteger('hour');
                $dims($t);
                $measures($t);
                $t->unique(['day', 'hour', 'dims_key']);
                $t->index(['day', 'channel']);
            },
            'stat_day'        => function (Blueprint $t) use ($dims, $measures, $derived) {
                $t->bigIncrements('id');
                $t->integer('day');
                $dims($t);
                $derived($t);
                $measures($t);
                $t->unique(['day', 'dims_key']);
                $t->index(['day', 'kind', 'channel']);
            },
            'stat_adjust'     => function (Blueprint $t) use ($dims, $measures, $derived) {
                $t->bigIncrements('id');
                $t->integer('day');
                $t->integer('closed_in_day')->default(0);
                $t->string('reason', 16)->default('');
                $dims($t);
                $derived($t);
                $measures($t);
                $t->bigInteger('created_at')->default(0);
                $t->index('closed_in_day');
                $t->index('day');
            },
            'stat_chain'      => function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('day');
                $t->integer('rows')->default(0);
                $t->bigInteger('entries')->default(0);
                $t->string('digest', 64)->default('');
                $t->string('snapshot_digest', 64)->default('');
                $t->string('facts_digest', 64)->default('');
                $t->string('adjust_digest', 64)->default('');
                $t->string('prev_head', 64)->default('');
                $t->string('head', 64)->default('');
                $t->string('mac', 64)->default('');
                $t->text('quality')->nullable();
                $t->text('day_facts')->nullable();
                $t->string('version', 32)->default('');
                $t->bigInteger('closed_at')->default(0);
                $t->unique('day');
            },
            'stat_snapshot'   => function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('day');
                $t->longText('doc')->nullable();
                $t->string('digest', 64)->default('');
                $t->bigInteger('taken_at')->default(0);
                $t->unique('day');
            },
            'stat_distinct'   => function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('day');
                $t->string('kind', 8);
                $t->bigInteger('ref_id');
                $t->unique(['day', 'kind', 'ref_id']);
            },
            'stat_state'      => function (Blueprint $t) {
                $t->string('name', 64);
                $t->text('value')->nullable();
                $t->string('lease_owner', 64)->nullable();
                $t->integer('lease_gen')->default(0);
                $t->bigInteger('lease_until')->default(0);
                $t->bigInteger('fence_n')->default(0);
                $t->bigInteger('updated_at')->default(0);
                $t->primary('name');
            },
        ];
    }
}
