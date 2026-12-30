<?php

namespace DreamFactory\Core\Commands;

use DreamFactory\Core\Statistics\Backoff;
use DreamFactory\Core\Statistics\Budget;
use DreamFactory\Core\Statistics\Canonical;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\Config;
use DreamFactory\Core\Statistics\Dims;
use DreamFactory\Core\Statistics\Flusher;
use DreamFactory\Core\Statistics\Guard;
use DreamFactory\Core\Statistics\Interim;
use DreamFactory\Core\Statistics\Journal;
use DreamFactory\Core\Statistics\Keys;
use DreamFactory\Core\Statistics\Lease;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\NodeIdentity;
use DreamFactory\Core\Statistics\Report;
use DreamFactory\Core\Statistics\Rollup;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Statistics\Standby;
use DreamFactory\Core\Statistics\Statistics;
use DreamFactory\Core\Statistics\Tables;
use DreamFactory\Core\Statistics\Verifier;
use Illuminate\Console\Command;

/**
 * php artisan df:stats {action}: request statistics for administrators and licence reports.
 *
 * Run as root on a storage tree owned by the web server user, the command logs to stderr and creates no new
 * directories, so it never leaves files the web server cannot open later. The scheduler entry started that way (cron
 * as root, as in the Docker image) instead continues as the owner of the storage tree, so it works and sends a due
 * licence report like a run as the web server user (see Flusher::becomeStorageOwner()).
 *
 * Request statistics are always recorded. The scheduler entry (--scheduled) works within fixed time limits,
 * respects the node's backoff after failures and always exits 0; the actions an administrator runs ignore the
 * backoff and clear it when they work.
 */
class Stats extends Command
{
    public const ACTIONS = [
        'show', 'status', 'flush', 'rollup', 'export', 'attest', 'ack', 'verify', 'rebuild', 'checkin', 'interim',
        'rekey', 'new-env', 'install', 'repair',
    ];

    protected $signature = 'df:stats
                            {action=status : show, status, flush, rollup, export, attest, ack, verify, rebuild, checkin, interim, rekey, new-env, install or repair}
                            {--from= : First day (YYYY-MM-DD)}
                            {--to= : Last day (YYYY-MM-DD)}
                            {--month= : Month (YYYY-MM)}
                            {--view= : View for show (requests, calls, failed, internal, ...)}
                            {--by= : Comma separated grouping for show (service, channel, origin, status, cache_hit, app_class, verb, tool, agent)}
                            {--all : flush: also the segment being written and every node directory}
                            {--force : rollup: run now whatever the schedule says}
                            {--partial : attest: allow a month with open days}
                            {--sealed : export: write the sealed form}
                            {--out= : export: file to write (default: standard output)}
                            {--file= : verify: an exported file; ack: an acknowledgement file}
                            {--line= : ack: an acknowledgement line}
                            {--from-journal : rebuild: restore days from the journal}
                            {--dry-run : rebuild, checkin, interim: show what would be done}
                            {--json : print JSON}
                            {--scheduled : (set by the scheduler entry)}';

    protected $description = 'Request statistics for administrators and licence reports';

    /** Seconds after which a --scheduled run ends itself (the scheduler starts the next one 5 minutes later). */
    public const SCHEDULED_LIMIT = 240;
    /** Budgets of a --scheduled run, in milliseconds. */
    public const SCHEDULED_FLUSH_MS = 20000;
    public const SCHEDULED_ROLLUP_MS = 60000;

    public function handle()
    {
        $action = (string)$this->argument('action');
        if (!in_array($action, self::ACTIONS, true)) {
            $this->error('Unknown action. Use one of: ' . implode(', ', self::ACTIONS));

            return 2;
        }
        $scheduled = (bool)$this->option('scheduled');
        try {
            if ($scheduled && $action === 'rollup' && $this->ownProcess()) {
                // cron as root (Docker image): the run continues as the web server's user, so it can send the report
                Flusher::becomeStorageOwner();
            }
            $this->guardRoot();
            if (in_array(trim((string)@ini_get('memory_limit')), ['-1', ''], true)) {
                @ini_set('memory_limit', '1G');
            }
            if ($scheduled) {
                $this->limitRunTime();
            }
            $method = 'do' . str_replace(' ', '', ucwords(str_replace('-', ' ', $action)));

            return (int)$this->$method();
        } catch (\Throwable $e) {
            if ($scheduled) {
                Guard::caught('scheduled', $e);

                return 0;
            }
            $this->error('Stopped: ' . $this->short($e));

            return 1;
        } finally {
            Sql::purge();
        }
    }

    /** A scheduled run ends itself after SCHEDULED_LIMIT seconds, whatever it waits on (where pcntl is available). */
    private function limitRunTime(): void
    {
        if (!function_exists('pcntl_alarm') || !function_exists('pcntl_signal') ||
            !function_exists('pcntl_async_signals') || !defined('SIGALRM')) {
            return;
        }
        try {
            pcntl_async_signals(true);
            pcntl_signal(SIGALRM, function () {
                Guard::log('scheduled-limit', 'Request statistics: the scheduled run reached its ' .
                    self::SCHEDULED_LIMIT . ' s limit and ended; it continues with the next run.');
                exit(0);
            });
            pcntl_alarm(self::SCHEDULED_LIMIT);
        } catch (\Throwable $e) {
        }
    }

    /** One line on buffer storage health, from Report::storage(). */
    private function storageLine(array $st): string
    {
        $parts = [];
        if ($st['this_node'] === 'memory') {
            $parts[] = 'this node keeps requests in memory and stores them from there: ' . $st['path'] .
                ' is slow, does not answer or cannot be written';
        } elseif ($st['this_node'] === 'temp_dir') {
            $parts[] = 'this node cannot write ' . $st['path'] . ', buffering in ' . SegmentWriter::tempRoot();
        } elseif ($st['this_node'] === 'none') {
            $parts[] = 'this node cannot write ' . $st['path'] . ' or the temp directory';
        }
        if ($st['unwritable_nodes'] > 0) {
            $parts[] = $st['unwritable_nodes'] . ' node(s) with slow or unwritable storage (requests there are kept in' .
                ' memory and stored from there)';
        }

        return $parts === [] ? 'ok' : implode('; ', $parts);
    }

    /** One line on whether days can be closed, from Report::dayClose(). */
    private function dayCloseLine(array $dc): string
    {
        if ($dc['status'] === 'ok') {
            return 'ok';
        }
        if ($dc['status'] === 'pending') {
            return 'waiting for the first rollup, which creates the installation identity';
        }
        if ($dc['reason'] === 'name_salt_missing') {
            return 'stopped: the name_salt row of stat_state is missing; no day closes until it is restored from a ' .
                'database backup';
        }

        return 'stopped: ' . (string)$dc['reason'];
    }

    /**
     * Status rows of the reports: where the licence report goes, the last day sent and the last failure; when the
     * interim report goes (see interimRow()).
     */
    private function reportRows(array $st, int $now, ?array $interim = null): array
    {
        $lastOk = Dims::int($st['last_ok_at'] ?? 0);
        $rows = [['licence report', 'sent to ' . Checkin::URL . ' after each day closes' . ($lastOk > 0 ?
            '; last sent ' . gmdate('Y-m-d H:i:s', $lastOk) . 'Z (days up to ' .
            Dims::int($st['last_day_sent'] ?? 0) . ')' : '; not sent yet')]];
        if ($interim !== null) {
            $rows[] = $this->interimRow($interim);
        }
        if (!empty($st['last_error'])) {
            $until = Dims::int($st['backoff_until'] ?? 0);
            $rows[] = ['last attempt', 'failed (' . $st['last_error'] . ') at ' .
                gmdate('Y-m-d H:i:s', Dims::int($st['last_error_at'] ?? 0)) . 'Z' .
                ($until > $now ? '; next attempt after ' . gmdate('Y-m-d H:i:s', $until) . 'Z' : '')];
            $rows[] = ['without internet access', Checkin::OFFLINE_HINT];
        }

        return $rows;
    }

    /** Status row of the interim report: interval and who set it, last sent, next slot, last failure or skip. */
    private function interimRow(array $i): array
    {
        $every = (int)$i['every'];
        $text = 'every ' . ($every % 3600 === 0 ? intdiv($every, 3600) . ' h' : intdiv($every, 60) . ' min') .
            ($i['every_source'] === 'dreamfactory' ? ' (set by DreamFactory)' : ' (until DreamFactory sets it)') .
            '; ' . ($i['last_ok_at'] !== null ? 'last sent ' . gmdate('Y-m-d H:i:s', (int)$i['last_ok_at']) . 'Z' :
                'not sent yet') .
            ($i['next_at'] !== null ? '; next after ' . gmdate('Y-m-d H:i:s', (int)$i['next_at']) . 'Z' : '') .
            ($i['last_error'] !== null ? '; last attempt failed (' . $i['last_error'] . ')' : '') .
            (($i['last_skip'] ?? null) === 'too_many_rows' ? '; too many stored rows for a run started by a request: ' .
                'sent by the scheduled run or df:stats interim' : '');

        return ['interim report', $text];
    }

    /**
     * True when this process was started for this command (php artisan df:stats ...), not called from another command
     * or a test in the same process.
     */
    protected function ownProcess(): bool
    {
        $argv = array_values(array_filter((array)($_SERVER['argv'] ?? []), 'is_string'));

        return count($argv) >= 2 && basename($argv[0]) === 'artisan' && $argv[1] === 'df:stats';
    }

    /** As root on a storage tree owned by another user: log to stderr and create no files. */
    private function guardRoot(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        if (Standby::installOwner()[0] !== 0) {
            config(['logging.default' => 'stderr']);
            Flusher::$noNewFiles = true;
            Journal::$mayCreate = false;
        }
    }

    // ---- actions ----------------------------------------------------------------------------------------------

    protected function doStatus(): int
    {
        [$declared, $alias] = Config::declaration();
        $rows = [
            ['environment', $declared . ($alias === 'other' ? ' (the DF_STATS_ENVIRONMENT value is not recognised)' :
                ($alias !== '' ? ' (given as ' . $alias . ')' : ''))],
            ['this node', NodeIdentity::key() . ' (' . PHP_SAPI . ')'],
        ];
        foreach ($this->bufferRows() as $row) {
            $rows[] = $row;
        }
        foreach (Backoff::status() as $ch => $b) {
            $rows[] = ['paused (' . $ch . ')', $b['active'] ?
                'until ' . $b['until'] . ' after ' . $b['failures'] . ' failure(s), last: ' . $b['reason'] :
                'no; last failure ' . $b['reason'] . ', retried after ' . $b['until']];
        }
        try {
            $c = Sql::connection();
            if (Sql::check($c) !== 'ok') {
                $diag = Tables::diagnose($c);
                $what = Tables::describe($diag);
                if ($what === '') {
                    $rows[] = ['database', 'tables incomplete (run php artisan df:stats install)'];
                } else {
                    $rows[] = ['database', 'tables missing or different: ' . $what];
                    $rows[] = ['next step', $diag['different'] === [] ? 'run php artisan df:stats install' :
                        'a table with a different layout most likely belongs to something else: rename or move it, ' .
                        'then run php artisan df:stats install (it creates the missing tables)'];
                }
            } else {
                $lease = (array)$c->table('stat_state')->where('name', Lease::NAME)->first();
                $last = Dims::int(Sql::state($c, 'rollup:last_ok_at'));
                $rows[] = ['nodes', (string)$c->table('stat_node')->count()];
                $rows[] = ['staged rows', (string)Rollup::backlog($c)];
                $rows[] = ['last rollup', $last > 0 ? gmdate('Y-m-d H:i:s', $last) . 'Z' : 'never'];
                $rows[] = ['lease', Dims::int($lease['lease_until'] ?? 0) > time() ?
                    'held by ' . ($lease['lease_owner'] ?? '') : 'free'];
                $id = Report::identity($c);
                $rows[] = ['identity', $id['env_id'] === null ?
                    'not created yet (the first rollup creates it; run php artisan df:stats rollup)' :
                    $id['env_id'] . ($id['parent_env_id'] !== null ? ' (copy of ' . $id['parent_env_id'] . ')' : '')];
                foreach ($this->environmentRows(Report::environment($c, time())) as $row) {
                    $rows[] = $row;
                }
                $rows[] = ['first day', (string)Sql::state($c, 'first_day')];
                $rows[] = ['last closed day', (string)($c->table('stat_chain')->max('day') ?? 'none')];
                $rows[] = ['day close', $this->dayCloseLine(Report::dayClose($c))];
                $rows[] = ['storage', $this->storageLine(Report::storage($c, time()))];
                $rows[] = ['journal', Config::journal() ? (string)(Sql::state($c, Journal::STATUS) ?? 'on') : 'off'];
                foreach ($this->reportRows(Checkin::state($c), time(), Interim::status($c, time())) as $row) {
                    $rows[] = $row;
                }
            }
        } catch (\Throwable $e) {
            $rows[] = ['database', 'unavailable: ' . $this->short($e)];
        }
        $this->table(['', ''], $rows);

        return 0;
    }

    /** Status rows of the places where requests are buffered; nothing here waits for a storage that does not answer. */
    private function bufferRows(): array
    {
        $rows = [];
        $mem = Recorder::memory(false);
        if ($mem !== null) {
            $tick = @filemtime($mem . DIRECTORY_SEPARATOR . Flusher::TICK_FILE);
            $rows[] = ['memory', $this->bufferLine($mem) . ' in ' . $mem .
                ($tick ? ', last tick ' . gmdate('Y-m-d H:i:s', $tick) . 'Z' : '')];
        }
        $hold = Standby::hold();
        if ($hold !== null) {
            $what = ['slow' => 'the storage is slow', 'failed' => 'the storage cannot be written',
                'hung' => 'the storage does not answer'][$hold[1]] ?? 'the storage is not used';
            $rows[] = ['recording', $what . ' since ' . gmdate('Y-m-d H:i:s', $hold[0]) . 'Z; requests go to memory ' .
                'and are stored from there'];
        }
        $dirs = Standby::withStorage(function () {
            $out = [];
            foreach (SegmentWriter::roots() as $root) {
                foreach (@glob($root . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $dir) {
                    if (preg_match('/^[0-9a-f]{16}(\.adopt\.[0-9a-f]{16})?$/', basename($dir))) {
                        $out[] = ['buffer ' . basename($dir) . ($root === SegmentWriter::tempRoot() ? ' (temp dir)' : ''),
                            $this->bufferLine($dir)];
                    }
                }
            }

            return $out;
        }, null, 10.0);

        return array_merge($rows, $dirs ?? [['buffer', $hold !== null ? 'not shown: the storage does not answer' :
            'not shown: another run is working on it']]);
    }

    private function bufferLine(string $dir): string
    {
        $files = 0;
        $bytes = 0;
        foreach (@scandir($dir) ?: [] as $f) {
            if (preg_match('/^\d{12}.*\.(?:seg|ing|mov)$/', $f)) {
                $files++;
                $bytes += (int)@filesize($dir . DIRECTORY_SEPARATOR . $f);
            }
        }

        return $files . ' file(s), ' . $bytes . ' bytes';
    }

    /** Status rows of Report::environment(): nodes by declaration and the warnings. */
    protected function environmentRows(array $env): array
    {
        $by = [];
        foreach ($env['nodes'] as $n) {
            $k = $n['declared'] . ($n['alias'] !== '' && $n['alias'] !== '?' ? ' (' . $n['alias'] . ')' : '');
            $by[$k] = ($by[$k] ?? 0) + 1;
        }
        ksort($by);
        $list = [];
        foreach ($by as $k => $count) {
            $list[] = $k . ': ' . $count;
        }
        $rows = [['environments (24 h)', $env['nodes'] === [] ? 'no nodes seen' :
            ($env['combined'] ?? '?') . ' - nodes ' . implode(', ', $list)]];
        $texts = [
            'nodes_disagree'       => 'Nodes declare both production and non-production (DF_STATS_ENVIRONMENT). ' .
                'Nodes that share a system database are one installation; give them the same value.',
            'nodes_undeclared'     => 'Some nodes declare an environment and others do not; set DF_STATS_ENVIRONMENT ' .
                'on every node.',
            'value_not_recognised' => 'A DF_STATS_ENVIRONMENT value is not recognised and counts as unspecified. ' .
                'Use production or non-production (or an alias such as prod, dev, test, staging, uat or dr).',
            'database_copied'      => 'The system database was restored, moved or copied' .
                (isset($env['copy']['day']) ? ' (day ' . $env['copy']['day'] . ')' : '') . '. If this is a separate ' .
                'installation (for example a test copy), run php artisan df:stats new-env to give it its own id; ' .
                'for a restore or move of this installation nothing is needed.',
        ];
        foreach ($env['warnings'] as $w) {
            $rows[] = ['note', $texts[$w] ?? $w];
        }

        return $rows;
    }

    /** Creates the statistics tables that are missing and adds missing keys (also: repair). */
    protected function doInstall(): int
    {
        $rep = Tables::install(Sql::connection());
        $rows = [];
        foreach ($rep['tables'] as $t => $what) {
            $rows[] = [$t, $what . (isset($rep['errors'][$t]) ? ': ' . $rep['errors'][$t] : '')];
        }
        foreach ($rep['errors'] as $what => $msg) {
            if (!isset($rep['tables'][$what])) {
                $rows[] = [$what, 'failed: ' . $msg];
            }
        }
        foreach ($rep['columns'] ?? [] as $t => $msg) {
            $rows[] = [$t, 'usable, but a newer column was not added: ' . $msg];
        }
        $this->table(['', ''], $rows);
        if (!$rep['complete']) {
            $this->error('The statistics tables are not complete; requests stay in the buffer files meanwhile.');

            return 1;
        }
        Backoff::succeeded('db');
        $this->info('The statistics tables are complete.');

        return 0;
    }

    protected function doRepair(): int
    {
        return $this->doInstall();
    }

    protected function doShow(): int
    {
        $problem = Statistics::tablesProblem();
        if ($problem !== null) {
            $this->error('Request statistics ' . $problem . '.');

            return 1;
        }
        if ($this->option('view') === null && $this->option('by') === null && $this->option('from') === null) {
            // brought up to date first, as an administrator's read does, so today matches the interim report
            Statistics::refresh();
            $s = Statistics::summary();
            if ($this->option('json')) {
                $this->line(json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return 0;
            }
            $cols = array_merge(Report::SUMMARY_VIEWS, ['unique_apis']);
            $rows = [];
            $rows[] = array_merge(['today ' . $s['today']['day']], array_map(fn($v) => $s['today'][$v], $cols));
            foreach ($s['last_7_days'] as $d) {
                $rows[] = array_merge([$d['day'] . ($d['closed'] ? ' (closed)' : '')], array_map(fn($v) => $d[$v], $cols));
            }
            $rows[] = array_merge(['month ' . $s['month_to_date']['month']],
                array_map(fn($v) => $s['month_to_date'][$v], $cols));
            $this->table(array_merge(['period'], $cols), $rows);
            $this->line('environment: ' . $s['environment'] . '   journal: ' . $s['integrity']['journal'] .
                '   last closed day: ' . ($s['integrity']['last_closed_day'] ?? 'none') .
                '   storage: ' . $this->storageLine($s['storage']));
            if ($s['day_close']['status'] !== 'ok') {
                $this->warn('day close: ' . $this->dayCloseLine($s['day_close']));
            }
            if ($s['attestation']) {
                $this->line('previous month: ' . $s['attestation']);
            }

            return 0;
        }
        [$from, $to] = $this->range(6);
        $view = (string)($this->option('view') ?? 'requests');
        if (!in_array($view, Statistics::VIEWS, true)) {
            $this->error('Unknown view. Use one of: ' . implode(', ', Statistics::VIEWS));

            return 2;
        }
        $by = array_values(array_filter(array_map('trim', explode(',', (string)$this->option('by')))));
        $bad = array_diff($by, Statistics::GROUP_BY);
        if ($bad !== []) {
            $this->error('Unknown grouping: ' . implode(', ', $bad));

            return 2;
        }
        $rows = Statistics::daily($from, $to, $view, $by);
        if ($this->option('json')) {
            $this->line(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }
        $head = [];
        foreach ($rows as $r) {
            $head = array_unique(array_merge($head, array_keys($r)));
        }
        $this->table($head, array_map(fn($r) => array_map(fn($k) => $r[$k] ?? '', $head), $rows));

        return 0;
    }

    protected function doFlush(): int
    {
        $rep = Flusher::run(Budget::unlimited(), ['all' => (bool)$this->option('all'), 'force' => true,
            'ignore_backoff' => true, 'lock_required' => false, 'lock_wait' => 10]);
        if ($this->option('all') && $rep['stopped'] === null) {
            Flusher::noteCleanStop();
        }
        $this->printReport($rep);
        if ($rep['stopped'] !== null) {
            $this->warn('Stopped: ' . $rep['stopped'] . ' (the buffered requests stay for the next run).');
        }
        if (($rep['storage'] ?? null) !== null) {
            $this->warn('The files on the storage stay for a later run: ' . ($rep['storage'] === 'busy' ?
                'another run is working on them.' : 'the storage does not answer.'));
        }

        return 0;
    }

    protected function doRollup(): int
    {
        $scheduled = (bool)$this->option('scheduled');
        $manual = ['ignore_backoff' => !$scheduled, 'lock_required' => false, 'lock_wait' => $scheduled ? 0 : 10];
        $flush = Flusher::run($scheduled ? new Budget(self::SCHEDULED_FLUSH_MS) : Budget::unlimited(),
            ['force' => true] + $manual);
        $force = (bool)$this->option('force') || !$scheduled;
        // the scheduled run sends a due licence report (runs started from web requests leave it to the scheduler); the
        // rollup sends at its end
        if (!$force && Checkin::scheduledRun(time())) {
            $force = true;
        }
        $rep = Rollup::maybeRun($scheduled ? new Budget(self::SCHEDULED_ROLLUP_MS) : Budget::unlimited(),
            ['force' => $force] + $manual);
        if ($scheduled && $rep !== null && Backoff::active('db') === null) {
            try {
                Sql::setState(Sql::connection(), 'schedule:last_at', (string)time());
            } catch (\Throwable $e) {
            }
        }
        $this->printReport(['flush' => $flush['segments'] . ' segment(s), ' . $flush['lines'] . ' line(s)' .
            ($flush['stopped'] ? ' (' . $flush['stopped'] . ')' : '')]);
        if ($rep === null) {
            $this->line('Rollup not run: another runner holds the lease, it is not due, the tables are missing or the ' .
                'database is paused after failures (see df:stats status).');

            return 0;
        }
        $this->printReport($rep);

        return ($rep['stopped'] ?? null) === 'error' ? 1 : 0;
    }

    protected function doExport(): int
    {
        [$from, $to] = $this->period();
        if ($from === null) {
            return 2;
        }
        $p = Statistics::report($from, $to);
        if ($p['env_id'] === null) {
            $this->output->getErrorStyle()->writeln('<comment>No installation identity yet: the first rollup creates ' .
                'it (php artisan df:stats rollup). The report has no closed days.</comment>');
        }
        $json = Canonical::encode($p);
        if ($this->option('sealed')) {
            $key = Checkin::sealingKey();
            if (!function_exists('sodium_crypto_box_seal')) {
                $this->error('ext-sodium is not available; use the plain export.');

                return 1;
            }
            if ($key === null) {
                $this->error('No report key is available; use the plain export.');

                return 1;
            }
            $json = json_encode(Checkin::seal($json, $key[0], $key[1]), JSON_UNESCAPED_SLASHES);
        }
        $out = $this->option('out');
        if ($out) {
            if (@file_put_contents($out, $json) === false) {
                $this->error('Cannot write ' . $out);

                return 1;
            }
            $this->info(count($p['days']) . ' closed day(s) written to ' . $out . ' (sha256 ' .
                hash('sha256', $json) . ')');
            if ($this->option('sealed')) {
                $this->line(Checkin::SEND_FILE_HINT);
            }
        } else {
            $this->line($json);
        }

        return 0;
    }

    protected function doAttest(): int
    {
        $month = (string)($this->option('month') ?? gmdate('Y-m', strtotime(gmdate('Y-m-01')) - 86400));
        $r = Report::attestation(Sql::connection(), $month, (bool)$this->option('partial'));
        if ($r['line'] === null) {
            $this->error(match ($r['error']) {
                'open_days'      => $month . ' has ' . $r['open'] . ' day(s) not closed yet; use --partial.',
                'invalid_month'  => 'Use --month=YYYY-MM.',
                default          => $month . ' has no closed days.' . (Keys::hasIdentity(Sql::connection()) ? '' :
                    ' No installation identity yet: the first rollup creates it.'),
            });

            return 1;
        }
        $this->line($r['line']);

        return 0;
    }

    protected function doAck(): int
    {
        $ack = null;
        if ($this->option('line')) {
            $ack = (string)$this->option('line');
        } elseif ($this->option('file')) {
            $raw = @file_get_contents((string)$this->option('file'));
            $ack = $raw === false ? null : (json_decode($raw, true) ?? trim($raw));
        }
        if ($ack === null || $ack === '') {
            $this->error('Use --file=<ack.json> or --line="<acknowledgement line>".');

            return 2;
        }
        $data = Verifier::verifyAck($ack);
        if ($data === null) {
            $this->error('The acknowledgement does not verify with the configured keys.');

            return 1;
        }
        $c = Sql::connection();
        if (($data['env_id'] ?? null) !== null && $data['env_id'] !== Sql::state($c, 'env_id')) {
            $this->error('The acknowledgement is for another environment.');

            return 1;
        }
        if ($c->table('stat_chain')->where('day', Dims::int($data['ack_day']))->value('head') !== $data['ack_head']) {
            $this->error('The acknowledged head does not match this instance\'s records for that day.');

            return 1;
        }
        Sql::setState($c, 'ack:last', Canonical::encode(['ack_day' => Dims::int($data['ack_day']),
            'ack_head' => $data['ack_head'], 'imported_at' => time()]));
        Keys::settleChange($c, Dims::int($data['ack_day']));
        $this->info('Acknowledgement imported: day ' . $data['ack_day'] . ' head ' . substr($data['ack_head'], 0, 16));

        return 0;
    }

    protected function doVerify(): int
    {
        if ($this->option('file')) {
            $p = json_decode((string)@file_get_contents((string)$this->option('file')), true);
            if (!is_array($p)) {
                $this->error('Not a JSON file.');

                return 1;
            }
            if (isset($p['ct'])) {
                $this->error('A sealed file can only be opened by its recipient; verify the plain export.');

                return 1;
            }
            $r = Verifier::verifyPayload($p);
        } else {
            $opts = [];
            if ($this->option('from') || $this->option('to')) {
                [$opts['from'], $opts['to']] = $this->range(0);
            }
            $r = Verifier::verify(Sql::connection(), $opts);
            try {
                Sql::setState(Sql::connection(), 'verify:last', Canonical::encode(['at' => time(),
                    'status' => $r['status'], 'result' => Verifier::word($r), 'days' => $r['days']]));
            } catch (\Throwable $e) {
            }
        }
        if ($this->option('json')) {
            $this->line(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line(strtoupper($r['status']) . ': ' . $r['days'] . ' day(s)' .
                (!empty($r['head']) ? ', head ' . substr((string)$r['head'], 0, 16) : '') .
                (isset($r['journal']) ? ', journal ' . $r['journal'] : '') .
                (isset($r['signature']) ? ', signature ' . $r['signature'] : '') .
                (($r['key_change'] ?? 'absent') !== 'absent' ? ', key change ' . $r['key_change'] : ''));
            foreach ($r['problems'] as $p) {
                $this->line('  problem ' . $p['day'] . ' ' . $p['code']);
            }
            foreach ($r['warnings'] ?? [] as $w) {
                $this->line('  note ' . $w['day'] . ' ' . $w['code']);
            }
        }

        return $r['status'] === 'ok' ? 0 : 1;
    }

    protected function doRebuild(): int
    {
        if (!$this->option('from-journal')) {
            $this->error('Use rebuild --from-journal [--dry-run].');

            return 2;
        }
        $lease = $this->lease();
        if ($lease === null) {
            return 1;
        }
        try {
            $rep = Standby::withStorage(fn() => Verifier::rebuild($lease, (bool)$this->option('dry-run')), null, 10.0);
        } finally {
            $lease->release(time());
        }
        if ($rep === null) {
            $this->error('The journal cannot be read now: the storage does not answer or another run is working on it.');

            return 1;
        }
        $this->printReport($rep);

        return 0;
    }

    protected function doCheckin(): int
    {
        $c = Sql::connection();
        if ($this->option('dry-run')) {
            $p = Checkin::plaintext($c, time());
            $this->line($p === null ? 'No closed day is waiting to be sent.' :
                json_encode($p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->line('Licence reports are sent to ' . Checkin::URL . '.');
            $this->line('Interim reports (the running totals of the days not closed yet) go there too; see ' .
                'php artisan df:stats interim --dry-run.');

            return 0;
        }
        $lease = $this->lease();
        if ($lease === null) {
            return 1;
        }
        try {
            $r = Checkin::send($lease, time());
        } finally {
            $lease->release(time());
        }
        $this->printReport($r);
        if (($r['reason'] ?? '') === 'root_run') {
            $this->warn('Nothing was sent: as root, df:stats creates no files, and every report sent is kept in a ' .
                'file. Run it as the user of the web server.');
        } elseif (($r['reason'] ?? '') === 'storage_wait') {
            $this->warn('Nothing was sent: every report sent is kept in a file, and the storage does not answer. ' .
                'The report is sent when it does.');
        } elseif (!$r['sent'] && ($r['reason'] ?? '') !== 'nothing_pending') {
            $this->warn('The report could not be sent to ' . Checkin::URL . '. It stays on this server. ' .
                Checkin::OFFLINE_HINT);
        }

        return $r['sent'] || ($r['reason'] ?? '') === 'nothing_pending' ? 0 : 1;
    }

    /**
     * The interim report: with --dry-run the document a send would carry now; otherwise built and sent now (as the web
     * server's user, like checkin), whatever the slot and the backoff.
     */
    protected function doInterim(): int
    {
        $c = Sql::connection();
        if ($this->option('dry-run')) {
            $b = Interim::build($c, time(), null, true);
            $this->line($b['doc'] === null ? 'No day after the last closed day has stored requests.' :
                json_encode($b['doc'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->line('Interim reports are sent to ' . Checkin::URL . '.');

            return 0;
        }
        $lease = $this->lease();
        if ($lease === null) {
            return 1;
        }
        try {
            $r = Interim::maybeSend($lease, Budget::unlimited(), time(), ['force' => true, 'limited' => false]);
        } finally {
            $lease->release(time());
        }
        $this->printReport($r);
        if (($r['reason'] ?? '') === 'root_run') {
            $this->warn('Nothing was sent: as root, df:stats creates no files, and every report sent is kept in a ' .
                'file. Run it as the user of the web server.');
        } elseif (!$r['sent'] && ($r['reason'] ?? '') !== 'no_open_days') {
            $this->warn('The interim report was not sent (' . ($r['reason'] ?? '') . '). The licence report is not ' .
                'affected.');
        }

        return $r['sent'] || ($r['reason'] ?? '') === 'no_open_days' ? 0 : 1;
    }

    protected function doRekey(): int
    {
        $r = Keys::rekey(Sql::connection());
        $this->printReport($r);

        return 0;
    }

    protected function doNewEnv(): int
    {
        $r = Keys::newEnv(Sql::connection());
        $this->printReport($r);

        return 0;
    }

    // ---- helpers ----------------------------------------------------------------------------------------------

    private function lease(): ?Lease
    {
        $c = Sql::connection();
        if (!Sql::ready($c)) {
            $this->error('The statistics tables are missing (run php artisan df:stats install).');

            return null;
        }
        $lease = Lease::acquire($c);
        if ($lease === null) {
            $this->error('Another rollup is running; try again in a few minutes.');
        }

        return $lease;
    }

    /** [from, to] days from --from/--to (default: the last $days days up to today). */
    private function range(int $days): array
    {
        $to = $this->option('to') ? $this->day((string)$this->option('to')) : Sql::day(time());
        $from = $this->option('from') ? $this->day((string)$this->option('from')) : Sql::day(time() - $days * 86400);

        return [min($from, $to), max($from, $to)];
    }

    /** [from, to] of an export: --month, or --from/--to (span <= 400 days); default the previous month. */
    private function period(): array
    {
        if ($this->option('from') || $this->option('to')) {
            [$from, $to] = $this->range(0);
            if (Sql::dayStart($to) - Sql::dayStart($from) > 400 * 86400) {
                $this->error('At most 400 days.');

                return [null, null];
            }

            return [$from, $to];
        }
        $month = (string)($this->option('month') ?? gmdate('Y-m', strtotime(gmdate('Y-m-01')) - 86400));
        if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $m)) {
            $this->error('Use --month=YYYY-MM.');

            return [null, null];
        }
        $ym = (int)($m[1] . $m[2]);
        $last = (int)gmdate('t', gmmktime(0, 0, 0, (int)$m[2], 1, (int)$m[1]));

        return [$ym * 100 + 1, $ym * 100 + $last];
    }

    private function day(string $v): int
    {
        $v = str_replace('-', '', trim($v));
        if (!preg_match('/^\d{8}$/', $v) || !checkdate((int)substr($v, 4, 2), (int)substr($v, 6, 2),
                (int)substr($v, 0, 4))) {
            throw new \InvalidArgumentException('Dates are YYYY-MM-DD.');
        }

        return (int)$v;
    }

    private function printReport(array $rep): void
    {
        if ($this->option('json')) {
            $this->line(json_encode($rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return;
        }
        $rows = [];
        foreach ($rep as $k => $v) {
            $rows[] = [$k, is_scalar($v) || $v === null ? var_export($v, true) : json_encode($v, JSON_UNESCAPED_SLASHES)];
        }
        $this->table(['', ''], $rows);
    }

    private function short(\Throwable $e): string
    {
        return substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 160);
    }
}
