<?php

use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Adds the environment facts column to stat_node for statistics tables created before it existed (request statistics
 * for administrators and licence reports; see DreamFactory\Core\Statistics\Tables and EnvFacts).
 *
 * Like the migration that creates the tables, this never fails: without the tables, with statistics turned off or
 * when the column cannot be added it logs and returns, and php artisan df:stats repair adds the column later. The
 * statistics work without the column; only the node's environment facts are then not kept.
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up()
    {
        try {
            if (!class_exists(Tables::class) || !method_exists(Tables::class, 'addMissingColumns') ||
                !Config::enabled()) {
                return;
            }
            $c = DB::connection($this->getConnection());
            if (!$c->getSchemaBuilder()->hasTable('stat_node')) {
                return;
            }
            Tables::addMissingColumns($c, 'stat_node');
        } catch (\Throwable $e) {
            try {
                Log::warning('Request statistics: the stat_node.env column was not added (' .
                    substr($e->getMessage(), 0, 200) . '). Run "php artisan df:stats repair" to try again.');
            } catch (\Throwable $e2) {
            }
        }
    }

    public function down()
    {
        // the column is kept, like the tables
    }
};
