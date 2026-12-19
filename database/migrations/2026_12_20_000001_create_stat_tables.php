<?php

use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Tables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tables for request statistics (administrators and licence reports); see DreamFactory\Core\Statistics\Tables.
 *
 * This migration never fails: each table is created only when missing, every step that fails is logged and skipped,
 * and the statistics keep requests in their buffer files until the tables are complete (php artisan df:stats install
 * creates or repairs them later). With DF_STATS_ENABLED=false nothing is created. It runs outside a transaction, so a
 * failed step on PostgreSQL does not undo the others. down() keeps the tables; removing them is a deliberate action
 * (php artisan df:stats purge --confirm).
 */
return new class extends Migration {
    public $withinTransaction = false;

    public function up()
    {
        try {
            if (!class_exists(Tables::class) || !method_exists(Tables::class, 'install')) {
                return;
            }
            if (!Config::enabled()) {
                self::log('info', 'Request statistics are turned off (DF_STATS_ENABLED=false): their tables were not ' .
                    'created. Run "php artisan df:stats install" after turning them on.');

                return;
            }
            $rep = Tables::install(DB::connection($this->getConnection()));
            if (!$rep['complete']) {
                self::log('warning', 'Request statistics tables are not complete (' . self::errors($rep) . '). ' .
                    'Requests are kept in buffer files; run "php artisan df:stats install" to try again.');
            }
        } catch (\Throwable $e) {
            self::log('warning', 'Request statistics tables were not created (' . substr($e->getMessage(), 0, 200) .
                '). Requests are kept in buffer files; run "php artisan df:stats install" to try again.');
        }
    }

    /**
     * The statistics tables and their history are kept on rollback.
     */
    public function down()
    {
        self::log('info', 'Request statistics tables were kept. Use "php artisan df:stats purge --confirm" to remove them.');
    }

    private static function errors(array $rep): string
    {
        $out = [];
        foreach ($rep['errors'] as $what => $msg) {
            $out[] = $what . ': ' . $msg;
        }

        return substr(implode('; ', $out), 0, 400);
    }

    private static function log(string $level, string $message): void
    {
        try {
            Log::$level($message);
        } catch (\Throwable $e) {
        }
    }
};
