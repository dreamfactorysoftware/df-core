<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\Snapshot;
use DreamFactory\Core\Statistics\Sql;

/**
 * Tests that need closed days: a private journal directory, a fixture day with a mix of requests, and a helper that
 * folds and closes days.
 */
abstract class StatsClosedTestCase extends StatsDbTestCase
{
    protected string $journalDir = '';

    public function setUp(): void
    {
        parent::setUp();
        $this->journalDir = $this->dir . '/journal';
        $this->setConfig(['df.stats.journal_path' => $this->journalDir]);
        Journal::$mayCreate = true;
        Snapshot::$configs = fn(int $id) => [5 => ['host' => 'db.acme-bank.example', 'database' => 'hidden_db_name'],
            7 => ['host' => '10.1.2.3', 'database' => 'crm']][$id] ?? null;
        $this->c->table('service')->insert(['id' => 11, 'name' => 'hidden_db_name', 'type' => 'hidden_type']);
    }

    public function tearDown(): void
    {
        // closing days sends the report (here to the test stand-in), which keeps a copy of what it sent
        $this->rmrf(Checkin::sentDir());
        parent::tearDown();
    }

    protected function resetStatics(): void
    {
        parent::resetStatics();
        Journal::reset();
        Checkin::reset();
        Snapshot::reset();
        \DreamFactory\Core\Commands\Stats::$clock = null;
    }

    /** Stages a mix of requests for $day (see the view assertions in ReportTest). */
    protected function stageDay(int $day, int $scale = 1): void
    {
        $b = fn(array $d, int $n, array $m = []) => $this->bucket($d, $day, 10, 1,
            $m + ['n' => $n * $scale, 'units' => $n * $scale]);
        $b([], 5);                                                              // REST GET db, user app 4
        $b(['app_id' => 5, 'role_id' => 3], 2);                                // second user app on the same service
        $b(['cache_hit' => 1], 3);                                             // cached
        $b(['status' => 401, 'stop' => 'auth', 'service_id' => 0, 'service_name' => '', 'service_type' => ''], 4);
        $b(['status' => 400, 'stop' => 'access', 'service_id' => 0, 'service_name' => '', 'service_type' => ''], 1);
        $b(['status' => 403], 2);                                              // in-service 403
        $b(['status' => 500], 1);
        $b(['app_id' => 1, 'admin' => 1], 6);                                  // admin app with an admin session
        $b(['app_id' => 1, 'admin' => 0], 2);                                  // admin app key, no admin session
        $b(['service_id' => 1, 'service_name' => 'system', 'service_type' => 'system'], 7);
        $b(['service_id' => 11, 'service_name' => 'hidden_db_name', 'service_type' => 'hidden_type'], 1);
        $b(['channel' => 'mcp', 'service_id' => 8, 'service_name' => 'mcp1', 'service_type' => 'mcp',
            'mcp_method' => 'tools/call', 'verb' => 'POST', 'outcome' => 'ok'], 1, ['units' => 3 * $scale]);
        $b(['channel' => 'mcp', 'service_id' => 9, 'service_name' => 'sysmcp', 'service_type' => 'system_mcp',
            'mcp_method' => 'tools/call', 'verb' => 'POST', 'outcome' => 'ok'], 2);
        $b(['kind' => 'i', 'origin' => 'script', 'service_id' => 7, 'service_name' => 'pg', 'service_type' => 'pgsql'], 4);
        $b(['kind' => 'x', 'origin' => 'script', 'channel' => 'api', 'service_id' => 0, 'service_name' => '',
            'service_type' => 'nodejs', 'verb' => '', 'status' => 0, 'stop' => ''], 2);
        $b(['origin' => 'scheduler', 'app_id' => 0, 'role_id' => 0, 'requestor' => 0], 3);
        $b(['service_id' => 5, 'agent' => 1], 1);
    }

    /**
     * Folds staged rows and closes every day up to $lastDay (first_day = $firstDay), at the time the licence report of
     * $lastDay is due (this installation's spread after the day may close, see Checkin::spread()). Returns the rollup
     * report.
     */
    protected function closeThrough(int $firstDay, int $lastDay): array
    {
        Sql::setState($this->c, 'first_day', (string)$firstDay);
        $t = Sql::dayStart($lastDay) + 86400 + 2 * 86400 + 60 + Checkin::spread($this->c, Checkin::state($this->c));
        Rollup::$dbNow = $t;

        return Rollup::maybeRun(Budget::unlimited(), ['now' => $t, 'force' => true]) ?? [];
    }
}
