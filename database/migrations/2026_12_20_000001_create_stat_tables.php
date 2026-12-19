<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Tables for request statistics (administrators and licence reports).
 *
 * Every table is created only when missing and the state rows are inserted only when missing, so running the
 * migration twice is harmless. Only column types that behave the same on MySQL/MariaDB, PostgreSQL, SQL Server and
 * SQLite are used: flags are small unsigned integers (never boolean), unique keys have no nullable columns and there
 * are no foreign keys (statistics outlive deleted services and apps). down() keeps the tables; removing them is a
 * deliberate action (php artisan df:stats purge --confirm).
 */
return new class extends Migration {
    public function up()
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

        if (!Schema::hasTable('stat_node')) {
            Schema::create('stat_node', function (Blueprint $t) {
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
                $t->unique('node_key');
            });
        }

        if (!Schema::hasTable('stat_segment')) {
            Schema::create('stat_segment', function (Blueprint $t) {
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
            });
        }

        if (!Schema::hasTable('stat_bucket')) {
            Schema::create('stat_bucket', function (Blueprint $t) use ($dims, $measures) {
                $t->bigIncrements('id');
                $t->bigInteger('segment_id');
                $t->integer('node_id');
                $t->integer('day');
                $t->unsignedTinyInteger('hour');
                $dims($t);
                $measures($t);
                $t->unique(['segment_id', 'day', 'hour', 'dims_key']);
                $t->index('day');
            });
        }

        if (!Schema::hasTable('stat_bucket_ids')) {
            Schema::create('stat_bucket_ids', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->bigInteger('segment_id');
                $t->integer('day');
                $t->string('kind', 8);
                $t->bigInteger('ref_id');
                $t->unique(['segment_id', 'day', 'kind', 'ref_id']);
                $t->index('day');
            });
        }

        if (!Schema::hasTable('stat_hop')) {
            Schema::create('stat_hop', function (Blueprint $t) use ($dims, $measures) {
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
            });
        }

        if (!Schema::hasTable('stat_hour')) {
            Schema::create('stat_hour', function (Blueprint $t) use ($dims, $measures) {
                $t->bigIncrements('id');
                $t->integer('day');
                $t->unsignedTinyInteger('hour');
                $dims($t);
                $measures($t);
                $t->unique(['day', 'hour', 'dims_key']);
                $t->index(['day', 'channel']);
            });
        }

        if (!Schema::hasTable('stat_day')) {
            Schema::create('stat_day', function (Blueprint $t) use ($dims, $measures, $derived) {
                $t->bigIncrements('id');
                $t->integer('day');
                $dims($t);
                $derived($t);
                $measures($t);
                $t->unique(['day', 'dims_key']);
                $t->index(['day', 'kind', 'channel']);
            });
        }

        if (!Schema::hasTable('stat_adjust')) {
            Schema::create('stat_adjust', function (Blueprint $t) use ($dims, $measures, $derived) {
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
            });
        }

        if (!Schema::hasTable('stat_chain')) {
            Schema::create('stat_chain', function (Blueprint $t) {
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
            });
        }

        if (!Schema::hasTable('stat_snapshot')) {
            Schema::create('stat_snapshot', function (Blueprint $t) {
                $t->integer('day');
                $t->longText('doc')->nullable();
                $t->string('digest', 64)->default('');
                $t->bigInteger('taken_at')->default(0);
                $t->unique('day');
            });
        }

        if (!Schema::hasTable('stat_distinct')) {
            Schema::create('stat_distinct', function (Blueprint $t) {
                $t->integer('day');
                $t->string('kind', 8);
                $t->bigInteger('ref_id');
                $t->unique(['day', 'kind', 'ref_id']);
            });
        }

        if (!Schema::hasTable('stat_state')) {
            Schema::create('stat_state', function (Blueprint $t) {
                $t->string('name', 64);
                $t->text('value')->nullable();
                $t->string('lease_owner', 64)->nullable();
                $t->integer('lease_gen')->default(0);
                $t->bigInteger('lease_until')->default(0);
                $t->bigInteger('fence_n')->default(0);
                $t->bigInteger('updated_at')->default(0);
                $t->primary('name');
            });
        }

        $now = time();
        $state = [
            'lease:rollup'   => null,
            'rollup:next_at' => '0',
            'first_day'      => gmdate('Ymd', $now),
            'env_id'         => self::uuid4(),
            'name_salt'      => base64_encode(random_bytes(32)),
        ];
        foreach ($state as $name => $value) {
            try {
                if (!DB::table('stat_state')->where('name', $name)->exists()) {
                    DB::table('stat_state')->insert(['name' => $name, 'value' => $value, 'updated_at' => $now]);
                }
            } catch (\Illuminate\Database\QueryException $e) {
                // inserted concurrently by another migration run
                if (!DB::table('stat_state')->where('name', $name)->exists()) {
                    throw $e;
                }
            }
        }
    }

    /**
     * The statistics tables and their history are kept on rollback.
     */
    public function down()
    {
        try {
            Log::info('Request statistics tables were kept. Use "php artisan df:stats purge --confirm" to remove them.');
        } catch (\Throwable $e) {
        }
    }

    private static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
};
