<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsDbTestCase.php';

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Pauses;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\RunLock;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;
use Illuminate\Support\Facades\DB;

/**
 * Processes that store requests are killed at random moments (a container that is stopped, a server that restarts its
 * workers): between claiming, moving, compacting, committing and removing a file. Every request that was recorded is
 * stored exactly once, or counted exactly once as given up.
 */
class StandbyKillTest extends StatsDbTestCase
{
    protected function connectionConfig(): array
    {
        return ['database' => $this->dir . '/stat.sqlite'] + parent::connectionConfig();
    }

    public function setUp(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl not available');
        }
        parent::setUp();
    }

    protected function migrate(\Illuminate\Database\Connection $c): void
    {
        touch($this->dir . '/stat.sqlite');
        parent::migrate($c);
    }

    public function testEveryRequestIsCountedOnceWhateverIsInterrupted()
    {
        $seed = (int)(getenv('STATS_KILL_SEED') ?: 2);
        $rounds = (int)(getenv('STATS_KILL_ROUNDS') ?: 120);
        mt_srand($seed);
        $mem = $this->mem();
        $steps = $this->dir . '/steps';
        $now = time();
        $sent = 0;
        for ($i = 0; $i < $rounds; $i++) {
            $now += 65;
            // most of the time little room in memory, sometimes hardly any
            $size = [204800, 204800, 204800, 8192][mt_rand(0, 3)];
            Recorder::$shmSpace = fn() => [$size, $size];
            if (mt_rand(0, 1) === 0) {
                Recorder::startHold($mem, 'slow', $now);
                touch($mem . '/' . Recorder::HOLD_FILE, $now);   // $now is ahead of the clock
            } else {
                Recorder::endHold($mem);
            }
            for ($j = 0, $n = mt_rand(20, 120); $j < $n; $j++) {
                $lines = $this->line(['ts' => $now, 'user_id' => mt_rand(1, 500), 'status' => [200, 404][$j % 2]]);
                for ($k = mt_rand(0, 9); $k > 0; $k--) {
                    $lines .= $this->line(['ts' => $now, 'kind' => 'i', 'origin' => 'script', 'svc_id' => 7,
                        'svc_name' => 'pg', 'svc_type' => 'pgsql']);
                    $sent++;
                }
                $sent++;
                $r = Recorder::append($lines, $now);
                $this->assertContains($r[0], [1, 2, Recorder::COUNTED], (string)$r[0]);
            }
            if (mt_rand(0, 3) === 0) {
                Recorder::addGap($mem, 1, 0, $now, $now);
                $sent++;
            }
            if (mt_rand(0, 3) === 0) {
                $this->end($now, $steps, mt_rand(0, 4) === 0 ? ['all' => true, 'wait_ms' => 0] : [], 400000);
            } else {
                $this->end($now, $steps, ['force' => true], mt_rand(500, 40000));
            }
        }
        Recorder::$shmSpace = fn() => [67108864, 67108864];
        Recorder::endHold($mem);
        DB::purge(static::CONN);
        $this->c = DB::connection(static::CONN);
        sleep(2);   // a gap marker taken out of use a moment ago is left to a later run
        for ($i = 0; $i < 3; $i++) {
            RunLock::reset();
            Backoff::succeeded('db');
            $rep = Flusher::run(null, ['now' => $now += 1000, 'force' => true, 'all' => $i > 0, 'wait_ms' => 0]);
        }
        $this->assertNull($rep['stopped']);
        $left = array_merge($this->segments($mem), $this->segments($this->store()));
        $this->assertSame([], $left, "seed $seed");
        $gaps = 0;
        foreach ($this->c->table('stat_state')->where('name', 'like', Pauses::RECORDING . '%')->pluck('value') as $v) {
            $g = json_decode($v, true)['gaps'];
            $gaps += array_sum(array_column($g, 2)) + array_sum(array_column($g, 3));
        }
        $stored = $this->sum('stat_bucket', 'n');
        $this->assertSame($sent, $stored + $gaps, "seed $seed: $sent sent, $stored stored, $gaps counted as given up");
        $this->assertSame(0, (int)$this->c->table('stat_segment')->sum('bad_lines'));
        // the way each of them went was in fact used
        $seen = array_count_values(explode("\n", trim(file_get_contents($steps))));
        if (getenv('STATS_KILL_SEED') !== false) {
            fwrite(STDERR, json_encode($seen + ['sent' => $sent, 'stored' => $stored, 'gaps' => $gaps]) . "\n");
        }
        foreach (['claimed', 'compacted', 'copied', 'moved', 'lost', 'noted', 'killed', 'finished'] as $s) {
            $this->assertGreaterThan(0, $seen[$s] ?? 0, "seed $seed: $s " . json_encode($seen));
        }
    }

    /** Runs the flusher in another process that is killed after $us microseconds. */
    private function end(int $now, string $steps, array $opts, int $us): void
    {
        DB::purge(static::CONN);
        $pid = pcntl_fork();
        if ($pid === 0) {
            RunLock::reset();
            Standby::reset();
            Sql::reset();
            Sql::$fixed = static::CONN;
            Standby::$ephemeral = false;
            Standby::$step = fn(string $s) => file_put_contents($steps, $s . "\n", FILE_APPEND);
            Flusher::run(null, $opts + ['now' => $now, 'ignore_backoff' => true]);
            file_put_contents($steps, "finished\n", FILE_APPEND);
            posix_kill(getmypid(), SIGKILL);
        }
        $end = microtime(true) + $us / 1e6;
        while (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
            if (microtime(true) >= $end) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
                file_put_contents($steps, "killed\n", FILE_APPEND);

                return;
            }
            usleep(200);
        }
    }
}
