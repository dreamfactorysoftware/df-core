<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * The single rollup runner (elected by the lease in stat_state): folds staged buckets into hourly rows, merges
 * distinct ids, reconciles internal calls marked by the hop header with the entry that made them, closes days 48 hours
 * after they end, and prunes. Every write transaction starts with the lease fence.
 */
final class Rollup
{
    /** Hop rows of a trace are reconciled when its newest row is this old. */
    public const HOP_WAIT = 900;
    /**
     * A trace whose oldest row is this old is reconciled even when newer rows keep arriving: its rows older than
     * HOP_WAIT are taken, the newer ones wait for a later run.
     */
    public const HOP_CEILING = 7200;
    public const HOP_MIN_ALLOWANCE = 50;
    public const HOP_UNITS_FACTOR = 20;
    public const HOP_TRACES_PER_TX = 200;

    public const ID_CAP = 500;
    public const TOOL_CAP = 500;
    public const USER_CAP = 200000;
    public const ROW_CAP = 50000;
    public const MAX_COLLAPSE = 3;

    public const NEXT_BUSY = 15;
    public const NEXT_IDLE = 300;
    public const NEXT_ERROR = 60;
    /** Staged rows up to which backlog() counts exactly. */
    public const BACKLOG_EXACT = 100000;

    /** Retention in days (stat_day and the chain-related tables use Config::retentionDays()). */
    public const KEEP_HOUR_DAYS = 35;
    public const KEEP_DISTINCT_DAYS = 62;
    public const KEEP_SEGMENT_DAYS = 14;
    /** How far before first_day the first close looks for data written before the migration ran. */
    public const FIRST_DAY_LOOKBACK = 14;

    /** Test hook: closes are allowed whatever the database clock says (sqlite in-memory tests shift PHP time). */
    public static ?int $dbNow = null;

    /** Test hook: called at the start of each run under the lease (may throw). */
    public static ?\Closure $beforeRun = null;

    /** Built-in apps, read once per run before any transaction (see applyGroups()). */
    private static ?array $apps = null;

    /** File in a node directory that holds the time the next rollup is due, as last read by that node. */
    public const NEXT_FILE = '.next';

    /**
     * Runs the rollup if it is due (non-blocking check) and the lease is free. Options: 'force' (ignore the schedule),
     * 'fold_only' (fold at most 'max_rows' rows, no close/snapshot/prune), 'now' (clock), 'hint_dir' (a node
     * directory: the due time read from the database is kept in its NEXT_FILE, and until that time, at most NEXT_IDLE
     * seconds ahead, the check returns without connecting to the database), 'inline' (run by a web worker after the
     * response or by the tick: no pruning, which the scheduled task, df:stats and administrator reads do),
     * 'ignore_backoff' (an administrator's command), 'lock_required' (skip when the node's run lock cannot be used;
     * default: true in web workers, false in the console), 'lock_wait' (console only: seconds to wait for the run
     * lock), 'no_send' (a client waits for this run: the licence report is left to another run), 'send_overdue' (with
     * no_send: an overdue licence report is sent all the same, see Checkin::overdue()).
     *
     * Returns null when nothing ran.
     */
    public static function maybeRun(?Budget $b = null, array $opts = []): ?array
    {
        $b ??= Budget::unlimited();
        $now = (int)($opts['now'] ?? time());
        $hint = isset($opts['hint_dir']) ? $opts['hint_dir'] . DIRECTORY_SEPARATOR . self::NEXT_FILE : null;
        $force = !empty($opts['force']);
        if (empty($opts['ignore_backoff']) &&
            (Backoff::active('db', $now) !== null || Backoff::active('rollup', $now) !== null)) {
            return null;
        }
        if ($hint !== null && !$force) {
            $at = @file_get_contents($hint);
            if (is_string($at) && ctype_digit($at) && (int)$at > $now && (int)$at <= $now + self::NEXT_IDLE) {
                return null;
            }
        }
        if (!RunLock::acquire((bool)($opts['lock_required'] ?? PHP_SAPI !== 'cli'), (float)($opts['lock_wait'] ?? 0))) {
            return null;
        }
        try {
            try {
                $c = Sql::connection();
            } catch (\Throwable $e) {
                Backoff::failed('db', $e instanceof DeadlineReached ? 'db_busy' : 'db_unavailable', $e, $now);

                return null;
            }
            try {
                if (Sql::check($c) !== 'ok') {
                    Backoff::failed('db', 'tables_missing', null, $now);

                    return null;
                }
                if (!$force) {
                    $next = Dims::int(Sql::state($c, Lease::NEXT_AT));
                    if (!Lease::dueAt($next, $now)) {
                        self::keepNext($hint, $next, $now);

                        return null;
                    }
                }
                $lease = Lease::acquire($c, $now);
                if ($lease === null) {
                    return null;
                }
            } catch (\Throwable $e) {
                Backoff::failed('db', Sql::isTransient($e) ? 'db_busy' : 'error', $e, $now);

                return null;
            }

            $rep = self::run($lease, $b, $opts);
            self::keepNext($hint, (int)($rep['next_at'] ?? 0), $now);
            if (($rep['stopped'] ?? null) === 'db_busy') {
                Backoff::failed('db', 'db_busy', null, $now);
            } elseif (($rep['stopped'] ?? null) === 'error') {
                Backoff::failed('rollup', 'error', null, $now);
                Guard::log('rollup-error', 'Request statistics: the rollup stopped: ' . ($rep['error'] ?? '') .
                    '. Buffered requests are kept.', $now);
            } else {
                Backoff::succeeded('db');
                Backoff::succeeded('rollup');
            }

            return $rep;
        } finally {
            RunLock::release();
        }
    }

    /**
     * Writes the due time to the hint file (capped at NEXT_IDLE ahead); nothing when it is not in the future. The file
     * is replaced in one step, so no lock is needed.
     */
    private static function keepNext(?string $hint, int $next, int $now): void
    {
        if ($hint === null) {
            return;
        }
        if ($next > $now) {
            NodeFiles::put($hint, (string)min($next, $now + self::NEXT_IDLE));
        } elseif (is_file($hint)) {
            @unlink($hint);
        }
    }

    public static function run(Lease $lease, Budget $b, array $opts = []): array
    {
        $now = (int)($opts['now'] ?? time());
        $foldOnly = !empty($opts['fold_only']);
        $maxRows = (int)($opts['max_rows'] ?? $b->maxRows);
        $c = $lease->connection();
        $rep = ['folded' => 0, 'hops' => 0, 'ids' => 0, 'closed' => [], 'pruned' => 0, 'stopped' => null];
        $next = $now + self::NEXT_IDLE;
        $handOff = false;
        $sent = null;
        try {
            if (self::$beforeRun !== null) {
                (self::$beforeRun)();
            }
            Keys::newRun();
            // the installation identity is created at the first rollup (in its own short transaction); when that
            // fails, folding goes on and no day closes until a later run creates it
            try {
                $created = Keys::ensureIdentity($c, $now, $lease);
                if ($created !== []) {
                    $rep['identity'] = $created;
                }
            } catch (LeaseLost $e) {
                throw $e;
            } catch (\Throwable $e) {
                Guard::caught('identity', $e);
            }
            // read outside the fold transactions: a failed optional read must not abort one (PostgreSQL)
            self::$apps = DayCloser::builtinApps($c);
            while (!$b->spent()) {
                $limit = $maxRows > 0 ? $maxRows - $rep['folded'] : 0;
                if ($maxRows > 0 && $limit <= 0) {
                    break;
                }
                $n = self::foldBatch($lease, $now, $limit);
                $rep['folded'] += $n;
                if ($n === 0) {
                    break;
                }
                $lease->renew();
            }
            if (!$foldOnly) {
                while (!$b->spent()) {
                    $n = self::mergeIds($lease, null, $now);
                    $rep['ids'] += $n;
                    if ($n === 0) {
                        break;
                    }
                }
                while (!$b->spent()) {
                    $n = self::reconcileHops($lease, $now);
                    $rep['hops'] += $n;
                    if ($n === 0) {
                        break;
                    }
                    $lease->renew();
                }
                // without the name salt no snapshot is taken and no day closes (shown by Report::dayClose()); folding
                // goes on, so the staged rows do not pile up meanwhile
                $salt = Sql::state($c, 'name_salt');
                $canClose = $salt !== null && $salt !== '';
                if (!$canClose) {
                    $rep['day_close'] = 'name_salt_missing';
                }
                if ($canClose && !$b->spent() && class_exists(Snapshot::class) &&
                    method_exists(Snapshot::class, 'takeIfMissing')) {
                    Snapshot::takeIfMissing($lease, $now);
                }
                $rep['closed'] = $canClose ? self::closeDaysOrPause($lease, $b, $now, $opts, $rep) : [];
                if (class_exists(Journal::class) && method_exists(Journal::class, 'appendClosed')) {
                    // also catches up days a run that could not create the journal file left pending
                    // (while the storage does not answer the days wait too)
                    $rep['journal'] = Standby::withStorage(
                        fn() => Journal::appendClosed($lease, $rep['closed'], $now), 'pending', 5.0);
                }
                if (!$b->spent() && empty($opts['inline'])) {
                    $rep['pruned'] = self::prune($lease, $now, $b);
                }
                $noSend = !empty($opts['no_send']);
                if (!$b->spent() && (!$noSend || !empty($opts['send_overdue'])) && class_exists(Checkin::class) &&
                    method_exists(Checkin::class, 'maybeSend')) {
                    $sent = Checkin::maybeSend($lease, $now, false, $noSend);
                    // a run that cannot send (as root) leaves a due report to the next run: the rollup is due at once
                    $handOff = is_array($sent) && ($sent['reason'] ?? null) === 'root_run';
                }
            }
            $backlog = self::backlog($c);
            if ($backlog > 0) {
                $next = $now + self::NEXT_BUSY;
            }
            if ($handOff) {
                $next = $now;
            }
            $lease->transaction(function (Connection $c) use ($now, $backlog) {
                $k = 'backlog:' . Sql::day($now);
                if ($backlog > Dims::int(Sql::state($c, $k))) {
                    Sql::setState($c, $k, (string)$backlog, $now);
                }
                Sql::setState($c, 'rollup:last_ok_at', (string)$now, $now);
            }, $now);
            // the interim report, last: after the close, the journal, the licence report and the state above, so it
            // never takes their turn; it never changes $next or another backoff channel (see Interim::maybeSend())
            if (!$foldOnly && !$b->spent() && empty($opts['no_send']) && class_exists(Interim::class)) {
                try {
                    $rep['interim'] = Interim::maybeSend($lease, $b, $now, ['limited' => Sql::$deadline > 0,
                        'daily_attempted' => $sent !== null,
                        'daily_reason' => is_array($sent) ? ($sent['reason'] ?? null) : null]);
                } catch (LeaseLost $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    Guard::caught('interim', $e);
                }
            }
        } catch (LeaseLost $e) {
            $rep['stopped'] = 'lease_lost';

            return $rep;
        } catch (\Throwable $e) {
            $rep['stopped'] = Sql::isTransient($e) ? 'db_busy' : 'error';
            $rep['error'] = substr($e->getMessage(), 0, 300);
            $next = $now + self::NEXT_ERROR;
        }
        try {
            $lease->release($next);
            $rep['next_at'] = $next;
        } catch (\Throwable $e) {
        }

        return $rep;
    }

    /**
     * Staged bucket and hop rows not yet folded: counted exactly while there are few, estimated from the id range
     * (never below the real number) when there are many, so the check stays two index lookups per table.
     */
    public static function backlog(Connection $c): int
    {
        $est = Sql::stagedEstimate($c);
        if ($est === 0 || $est > self::BACKLOG_EXACT) {
            return $est;
        }

        return Dims::int($c->table('stat_bucket')->count()) + Dims::int($c->table('stat_hop')->count());
    }

    // ---- fold -------------------------------------------------------------------------------------------------

    /** Folds one batch of stat_bucket rows; returns the number of bucket rows consumed. */
    public static function foldBatch(Lease $lease, int $now, int $limit = 0): int
    {
        $size = Sql::batchSize(Sql::driver($lease->connection()));
        if ($limit > 0) {
            $size = min($size, $limit);
        }

        return $lease->transaction(function (Connection $c) use ($size, $now, $lease) {
            $rows = array_map(fn($r) => (array)$r, $c->table('stat_bucket')->orderBy('id')->limit($size)->get()->all());
            if ($rows === []) {
                return 0;
            }
            $ids = [];
            $segIds = [];
            foreach ($rows as $r) {
                $ids[] = Dims::int($r['id']);
                $segIds[Dims::int($r['segment_id'])] = true;
            }
            $caps = [];
            $groups = [];
            $counts = ['closed' => self::closedDays($c, array_map(fn($r) => Dims::int($r['day']), $rows))];
            foreach ($rows as $r) {
                $day = Dims::int($r['day']);
                $hour = Dims::int($r['hour']);
                $dims = self::dayCounts($counts, $day, $hour, Dims::int($r['node_id'] ?? 0), Dims::normalize($r),
                    Dims::int($r['n']));
                $dims = self::cap($c, $caps, $day, $dims);
                self::addGroup($groups, $day, $hour, $dims, Dims::measures($r));
            }
            self::saveCaps($c, $caps, $now);
            self::saveDayCounts($c, $counts, $now);
            self::applyGroups($c, $groups, $now);
            self::mergeIdsIn($c, array_keys($segIds));
            $deleted = Sql::deleteIds($c, 'stat_bucket', $ids);
            if ($deleted !== count($ids)) {
                throw new \RuntimeException('Folded bucket rows changed concurrently.');
            }

            return count($ids);
        }, $now);
    }

    /** Days among $days that are already closed (day => true). */
    private static function closedDays(Connection $c, array $days): array
    {
        $closed = [];
        foreach (Sql::inChunks(array_values(array_unique($days))) as $chunk) {
            foreach ($c->table('stat_chain')->whereIn('day', $chunk)->pluck('day') as $d) {
                $closed[Dims::int($d)] = true;
            }
        }

        return $closed;
    }

    /**
     * Counts one row of $n entries into the day counts of an open day and returns its dimensions with the request
     * classes reduced to what stored rows keep:
     * - 'node' (state node_n:<day>): entries per node;
     * - 'cls' (state cls:<day>): external entries per agent, host and client class, with or without an app key and
     *   admin session (at most 512 keys);
     * - 'org' (state org:<day>): external entries per UTC hour of organic traffic (agent class not classified,
     *   browser or other; no admin session).
     * Stored rows keep only the agent classes of health checks, probes and monitors (2-4); the host and client
     * classes exist only in the day counts, so they never multiply the rows of a day.
     */
    private static function dayCounts(array &$counts, int $day, int $hour, int $nodeId, array $dims, int $n): array
    {
        $f = $dims['flags'];
        if ($dims['kind'] !== 'e') {
            return $dims;
        }
        [$agent, $host, $client] = LineFormat::classes($f);
        if (!isset($counts['closed'][$day])) {
            if ($nodeId > 0) {
                $counts['node'][$day][$nodeId] = ($counts['node'][$day][$nodeId] ?? 0) + $n;
            }
            if ($dims['origin'] === 'ext') {
                $k = 'a' . $agent . 'h' . $host . 'c' . $client . 'k' . ($dims['app_id'] > 0 ? 1 : 0) . 'm' .
                    ($dims['admin'] > 0 ? 1 : 0);
                $counts['cls'][$day][$k] = ($counts['cls'][$day][$k] ?? 0) + $n;
                if (in_array($agent, [0, LineFormat::AGENT_BROWSER, LineFormat::AGENT_OTHER], true) &&
                    $dims['admin'] === 0) {
                    $counts['org'][$day][$hour] = ($counts['org'][$day][$hour] ?? 0) + $n;
                }
            }
        }
        $keep = ($agent >= LineFormat::AGENT_HEALTH_CHECK && $agent <= LineFormat::AGENT_MONITOR) ? $agent : 0;
        $dims['flags'] = ($f & ~LineFormat::CLASS_MASK) | ($keep << LineFormat::AGENT_SHIFT);

        return $dims;
    }

    /** Most nodes kept by name in node_n:<day>; the entries of further nodes are added to 'other'. */
    public const NODE_N_CAP = 500;

    /** Adds the day counts of a batch to their state rows (inside the fold transaction, under the lease). */
    private static function saveDayCounts(Connection $c, array $counts, int $now): void
    {
        foreach ($counts['node'] ?? [] as $day => $add) {
            $cur = json_decode((string)Sql::state($c, 'node_n:' . $day), true);
            $cur = is_array($cur) ? $cur : [];
            foreach ($add as $id => $n) {
                $k = (string)$id;
                if (isset($cur[$k]) || count($cur) - (isset($cur['other']) ? 1 : 0) < self::NODE_N_CAP) {
                    $cur[$k] = Dims::int($cur[$k] ?? 0) + $n;
                } else {
                    $cur['other'] = Dims::int($cur['other'] ?? 0) + $n;
                }
            }
            Sql::setState($c, 'node_n:' . $day, Canonical::encode($cur), $now);
        }
        foreach ($counts['cls'] ?? [] as $day => $add) {
            $cur = json_decode((string)Sql::state($c, 'cls:' . $day), true);
            $cur = is_array($cur) ? $cur : [];
            foreach ($add as $k => $n) {
                $cur[$k] = Dims::int($cur[$k] ?? 0) + $n;
            }
            Sql::setState($c, 'cls:' . $day, Canonical::encode($cur), $now);
        }
        foreach ($counts['org'] ?? [] as $day => $add) {
            $cur = json_decode((string)Sql::state($c, 'org:' . $day), true);
            $cur = (is_array($cur) && count($cur) === 24) ? array_map([Dims::class, 'int'], array_values($cur)) :
                array_fill(0, 24, 0);
            foreach ($add as $h => $n) {
                $cur[$h] += $n;
            }
            Sql::setState($c, 'org:' . $day, Canonical::encode($cur), $now);
        }
    }

    private static function addGroup(array &$groups, int $day, int $hour, array $dims, array $m): void
    {
        $dims = Dims::normalize($dims);
        $k = $day . '|' . $hour . '|' . md5(Canonical::encode($dims));
        $groups[$k] = isset($groups[$k]) ? Dims::add($groups[$k], $m) :
            ['day' => $day, 'hour' => $hour] + $dims + ['dims_key' => md5(Canonical::encode($dims))] + $m;
    }

    /**
     * Adds grouped rows to stat_hour (read existing rows, add, upsert) for open days, or appends them to
     * stat_adjust (pending, reason 'late') for days already closed.
     */
    private static function applyGroups(Connection $c, array $groups, int $now): void
    {
        if ($groups === []) {
            return;
        }
        $days = [];
        foreach ($groups as $g) {
            $days[$g['day']] = true;
        }
        $closed = [];
        foreach (Sql::inChunks(array_keys($days)) as $chunk) {
            foreach ($c->table('stat_chain')->whereIn('day', $chunk)->pluck('day') as $d) {
                $closed[Dims::int($d)] = true;
            }
        }
        $open = [];
        $late = [];
        foreach ($groups as $g) {
            if (isset($closed[$g['day']])) {
                $late[] = $g;
            } else {
                $open[$g['day']][] = $g;
            }
        }
        $upserts = [];
        foreach ($open as $day => $list) {
            $existing = [];
            $keys = array_values(array_unique(array_map(fn($g) => $g['dims_key'], $list)));
            foreach (Sql::inChunks($keys) as $chunk) {
                foreach ($c->table('stat_hour')->where('day', $day)->whereIn('dims_key', $chunk)
                             ->get(array_merge(['hour', 'dims_key'], Dims::MEASURES)) as $r) {
                    $r = (array)$r;
                    $existing[Dims::int($r['hour']) . '|' . $r['dims_key']] = Dims::measures($r);
                }
            }
            foreach ($list as $g) {
                $k = $g['hour'] . '|' . $g['dims_key'];
                if (isset($existing[$k])) {
                    $g = array_merge($g, Dims::add($existing[$k], Dims::measures($g)));
                }
                $upserts[] = $g;
            }
        }
        foreach (Sql::chunkRows($upserts, Sql::driver($c)) as $chunk) {
            $c->table('stat_hour')->upsert($chunk, ['day', 'hour', 'dims_key'], Dims::MEASURES);
        }
        if ($late !== []) {
            $salt = Sql::state($c, 'name_salt');
            if ($salt === null || $salt === '') {
                // no day closes without the salt (see Report::dayClose()); its late rows are counted, not kept
                $n = 0;
                foreach ($late as $g) {
                    $n += Dims::int($g['n'] ?? 0);
                }
                Sql::addState($c, 'late_dropped', $n, $now);

                return;
            }
            $nameKey = DayCloser::nameKey($c);
            $apps = self::$apps ??= DayCloser::builtinApps($c);
            $rows = [];
            foreach ($late as $g) {
                $dims = Dims::normalize($g);
                $rows[] = ['day' => $g['day'], 'closed_in_day' => 0, 'reason' => 'late'] + $dims +
                    ['dims_key' => $g['dims_key']] + DayCloser::derive($dims, $nameKey, $apps) + Dims::measures($g) +
                    ['created_at' => $now];
            }
            Sql::insert($c, 'stat_adjust', $rows);
        }
    }

    // ---- cardinality bounds -----------------------------------------------------------------------------------

    /**
     * Applies the cardinality bounds of a day to one row's dimensions:
     * - an app or role id keeps its own rows only if it already has an hourly row that day or fewer than 500 ids of
     *   its kind were seen that day; otherwise it becomes -1 ("other")
     * - a service keeps at most 500 distinct tool names per day; further ones become '~other'
     * - when a day reaches 50,000 hourly rows its collapse level rises (1: app/role ids -> -1, 2: exact status ->
     *   status class, 3: verb -> '*') for the rest of the day; collapsed rows are counted
     */
    private static function cap(Connection $c, array &$caps, int $day, array $dims): array
    {
        $dims = Dims::normalize($dims);
        if (!isset($caps[$day])) {
            $st = json_decode((string)Sql::state($c, 'collapse:' . $day), true);
            $level = is_array($st) ? Dims::int($st['level'] ?? 0) : 0;
            $rows = is_array($st) ? Dims::int($st['rows'] ?? 0) : 0;
            $changed = false;
            if ($level < self::MAX_COLLAPSE &&
                Dims::int($c->table('stat_hour')->where('day', $day)->count()) >= self::ROW_CAP) {
                $level++;
                $changed = true;
            }
            $counts = [];
            foreach (['app', 'role'] as $kind) {
                $counts[$kind] = Dims::int($c->table('stat_distinct')->where('day', $day)->where('kind', $kind)
                    ->count());
            }
            $caps[$day] = [
                'level' => $level, 'rows' => $rows, 'changed' => $changed, 'counts' => $counts, 'has' => [],
                'tools' => [],
            ];
        }
        $d = &$caps[$day];
        foreach (['app' => 'app_id', 'role' => 'role_id'] as $kind => $col) {
            $id = $dims[$col];
            if ($id <= 0 || $d['counts'][$kind] < self::ID_CAP) {
                continue;
            }
            if (!isset($d['has'][$col][$id])) {
                $d['has'][$col][$id] = $c->table('stat_hour')->where('day', $day)->where($col, $id)->exists();
            }
            if (!$d['has'][$col][$id]) {
                $dims[$col] = -1;
            }
        }
        $tool = $dims['tool'];
        $sid = $dims['service_id'];
        if ($tool !== '' && $tool[0] !== '~' && $sid > 0) {
            if (!isset($d['tools'][$sid])) {
                $known = [];
                foreach ($c->table('stat_hour')->where('day', $day)->where('service_id', $sid)->where('tool', '<>', '')
                             ->distinct()->pluck('tool') as $t) {
                    $known[(string)$t] = true;
                }
                $d['tools'][$sid] = $known;
            }
            if (!isset($d['tools'][$sid][$tool])) {
                $real = array_filter(array_keys($d['tools'][$sid]), fn($t) => $t !== '' && $t[0] !== '~');
                if (count($real) >= self::TOOL_CAP) {
                    $dims['tool'] = Dims::TOOL_OTHER;
                } else {
                    $d['tools'][$sid][$tool] = true;
                }
            }
        }
        if ($d['level'] > 0) {
            $before = $dims;
            if ($dims['app_id'] > 0) {
                $dims['app_id'] = -1;
            }
            if ($dims['role_id'] > 0) {
                $dims['role_id'] = -1;
            }
            if ($d['level'] >= 2) {
                $dims['status'] = Dims::statusClass($dims['status']);
            }
            if ($d['level'] >= 3) {
                $dims['verb'] = '*';
            }
            if ($dims !== $before) {
                $d['rows']++;
                $d['changed'] = true;
            }
        }

        return $dims;
    }

    private static function saveCaps(Connection $c, array $caps, int $now): void
    {
        foreach ($caps as $day => $d) {
            if ($d['changed']) {
                Sql::setState($c, 'collapse:' . $day, Canonical::encode(['level' => $d['level'], 'rows' => $d['rows']]),
                    $now);
            }
        }
    }

    // ---- distinct ids -----------------------------------------------------------------------------------------

    /** Merges staged ids not tied to a fold batch (left over from earlier runs); returns the rows merged. */
    public static function mergeIds(Lease $lease, ?array $segIds, int $now): int
    {
        return $lease->transaction(function (Connection $c) use ($segIds) {
            return self::mergeIdsIn($c, $segIds);
        }, $now);
    }

    /**
     * Moves stat_bucket_ids rows of the given segments (or the oldest batch when null) into stat_distinct with
     * insert-if-missing, then deletes them.
     */
    private static function mergeIdsIn(Connection $c, ?array $segIds): int
    {
        $rows = [];
        if ($segIds === null) {
            $rows = $c->table('stat_bucket_ids')->orderBy('id')->limit(Sql::batchSize(Sql::driver($c)))->get()->all();
        } else {
            foreach (Sql::inChunks($segIds) as $chunk) {
                foreach ($c->table('stat_bucket_ids')->whereIn('segment_id', $chunk)->get() as $r) {
                    $rows[] = $r;
                }
            }
        }
        if ($rows === []) {
            return 0;
        }
        $ids = [];
        $want = [];
        foreach ($rows as $r) {
            $r = (array)$r;
            $ids[] = Dims::int($r['id']);
            $want[Dims::int($r['day']) . '|' . $r['kind']][Dims::int($r['ref_id'])] = true;
        }
        $insert = [];
        foreach ($want as $dk => $refs) {
            [$day, $kind] = explode('|', $dk, 2);
            $day = (int)$day;
            $have = [];
            foreach (Sql::inChunks(array_keys($refs)) as $chunk) {
                foreach ($c->table('stat_distinct')->where('day', $day)->where('kind', $kind)
                             ->whereIn('ref_id', $chunk)->pluck('ref_id') as $x) {
                    $have[Dims::int($x)] = true;
                }
            }
            $missing = array_diff_key($refs, $have);
            if ($kind === 'user' && $missing !== []) {
                $count = Dims::int($c->table('stat_distinct')->where('day', $day)->where('kind', 'user')->count());
                $room = max(0, self::USER_CAP - $count);
                if (count($missing) > $room) {
                    $missing = array_slice($missing, 0, $room, true);
                    Sql::setState($c, 'overflow_user:' . $day, '1');
                }
            }
            foreach (array_keys($missing) as $ref) {
                $insert[] = ['day' => $day, 'kind' => $kind, 'ref_id' => $ref];
            }
        }
        Sql::insertIgnore($c, 'stat_distinct', $insert, ['day', 'kind', 'ref_id']);
        Sql::deleteIds($c, 'stat_bucket_ids', $ids);

        return count($ids);
    }

    // ---- hop reconciliation -----------------------------------------------------------------------------------

    /**
     * Reconciles traces whose newest hop row is older than 15 minutes, and traces whose oldest row is older than
     * 2 hours (a trace id can be reused by the caller, so a trace may never go quiet). In the second case only the
     * rows older than 15 minutes are taken, and the allowance comes from the entry rows among them. Per trace, inner
     * calls are kept as internal up to max(50, 20 x units of the entry rows); the rest, and every inner row of a trace
     * without an entry, become external entries flagged HOP_ORPHAN. Returns the number of traces handled.
     *
     * While a node records through memory (a hold, see Standby::heldSince()), what it wrote to the storage from shortly
     * before the hold on is stored only after the hold, later than the lines it kept in memory: rows from 15 minutes
     * before the start of the hold on wait until 15 minutes after its end, at most 2 hours.
     */
    public static function reconcileHops(Lease $lease, int $now): int
    {
        $c = $lease->connection();
        $g = $c->getQueryGrammar();
        $cut = $now - self::HOP_WAIT;
        $held = Standby::heldSince($c, $now);
        if ($held !== null) {
            $cut = max($now - self::HOP_CEILING, min($cut, $held - self::HOP_WAIT));
        }
        $traces = $c->table('stat_hop')->groupBy('trace8')
            ->havingRaw('MAX(' . $g->wrap('ts') . ') < ? OR MIN(' . $g->wrap('ts') . ') < ?',
                [$cut, $now - self::HOP_CEILING])
            ->orderBy('trace8')->limit(self::HOP_TRACES_PER_TX)->pluck('trace8')->all();
        if ($traces === []) {
            return 0;
        }
        $traces = array_map('strval', $traces);

        return $lease->transaction(function (Connection $c) use ($traces, $now, $cut) {
            $byTrace = [];
            foreach (Sql::inChunks($traces) as $chunk) {
                foreach ($c->table('stat_hop')->whereIn('trace8', $chunk)->where('ts', '<', $cut)->orderBy('id')
                             ->get() as $r) {
                    $r = (array)$r;
                    $byTrace[trim((string)$r['trace8'])][] = $r;
                }
            }
            $groups = [];
            $ids = [];
            $days = [];
            foreach ($byTrace as $rows) {
                foreach ($rows as $r) {
                    $days[] = Dims::int($r['day']);
                }
            }
            $counts = ['closed' => self::closedDays($c, $days)];
            foreach ($byTrace as $rows) {
                $units = 0;
                $hasEntry = false;
                foreach ($rows as $r) {
                    $ids[] = Dims::int($r['id']);
                    if (trim((string)$r['role']) === 'e') {
                        $hasEntry = true;
                        $units += Dims::int($r['units']);
                    }
                }
                $left = $hasEntry ? max(self::HOP_MIN_ALLOWANCE, self::HOP_UNITS_FACTOR * $units) : 0;
                foreach ($rows as $r) {
                    if (trim((string)$r['role']) !== 'i') {
                        continue;
                    }
                    $dims = Dims::normalize($r);
                    $m = Dims::measures($r);
                    $n = $m['n'];
                    $keep = min($n, $left);
                    $left -= $keep;
                    [$mk, $mo] = self::split($m, $keep, $n);
                    $day = Dims::int($r['day']);
                    $hour = Dims::int($r['hour']);
                    if ($keep > 0) {
                        self::addGroup($groups, $day, $hour, $dims, $mk);
                    }
                    if ($n - $keep > 0) {
                        $o = $dims;
                        $o['kind'] = 'e';
                        $o['origin'] = 'ext';
                        $o['flags'] = $o['flags'] | LineFormat::HOP_ORPHAN;
                        $o = self::dayCounts($counts, $day, $hour, Dims::int($r['node_id'] ?? 0), $o, $n - $keep);
                        self::addGroup($groups, $day, $hour, $o, $mo);
                    }
                }
            }
            $caps = [];
            $capped = [];
            foreach ($groups as $gr) {
                self::addGroup($capped, $gr['day'], $gr['hour'], self::cap($c, $caps, $gr['day'], $gr),
                    Dims::measures($gr));
            }
            self::saveCaps($c, $caps, $now);
            self::saveDayCounts($c, $counts, $now);
            self::applyGroups($c, $capped, $now);
            Sql::deleteIds($c, 'stat_hop', $ids);

            return count($byTrace);
        }, $now);
    }

    /** Splits measures of $n requests into the first $keep and the rest (proportionally). */
    private static function split(array $m, int $keep, int $n): array
    {
        if ($keep >= $n) {
            return [$m, array_fill_keys(Dims::MEASURES, 0)];
        }
        if ($keep <= 0) {
            return [array_fill_keys(Dims::MEASURES, 0), $m];
        }
        $a = [];
        $b = [];
        foreach ($m as $k => $v) {
            $a[$k] = intdiv($v * $keep, $n);
            $b[$k] = $v - $a[$k];
        }
        $a['n'] = $keep;
        $b['n'] = $n - $keep;

        return [$a, $b];
    }

    // ---- day close --------------------------------------------------------------------------------------------

    /**
     * closeDays() behind the 'close' backoff: a day close that fails for a reason other than the database pauses
     * closing only, and the rest of the run (journal, pruning, the licence report of days already closed) goes on.
     * Database trouble ends the run as before.
     */
    private static function closeDaysOrPause(Lease $lease, Budget $b, int $now, array $opts, array &$rep): array
    {
        if (empty($opts['ignore_backoff']) && Backoff::active('close', $now) !== null) {
            $rep['day_close'] = 'paused';

            return [];
        }
        $closed = [];
        try {
            self::closeDays($lease, $b, $now, $closed);
            Backoff::succeeded('close');
        } catch (LeaseLost $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (Sql::isTransient($e) || Sql::isMissingTable($e)) {
                throw $e;
            }
            Backoff::failed('close', 'error', $e, $now);
            $rep['day_close'] = 'error';
            $rep['close_error'] = substr($e->getMessage(), 0, 300);
        }

        return $closed;
    }

    /**
     * Closes every due day in order; stops at the first day that cannot close yet. Returns the closed days; $closed
     * receives each day as it closes, also when a later one fails.
     */
    public static function closeDays(Lease $lease, Budget $b, int $now, array &$closed = []): array
    {
        $c = $lease->connection();
        $first = Dims::int(Sql::state($c, 'first_day'));
        if ($first <= 0) {
            $first = Sql::day($now);
            $lease->transaction(fn(Connection $c) => Sql::setState($c, 'first_day', (string)$first, $now), $now);
        }
        $last = $c->table('stat_chain')->max('day');
        if ($last === null) {
            $first = self::adjustFirstDay($lease, $first, $now);
        }
        $day = $last === null ? $first : Sql::nextDay(Dims::int($last));
        $dbNow = self::$dbNow ?? Sql::dbEpoch($c);
        while (!$b->spent() && DayCloser::due($day, $now, $dbNow)) {
            if (DayCloser::staged($c, $day)) {
                break;
            }
            DayCloser::close($lease, $day, $now);
            $closed[] = $day;
            $lease->renew();
            $day = Sql::nextDay($day);
        }

        return $closed;
    }

    /**
     * Before the first close: on an upgrade, lines written before the migration ran can be dated before first_day.
     * Moves first_day back to the earliest day with data (at most FIRST_DAY_LOOKBACK days), so those days are closed
     * and chained too.
     */
    private static function adjustFirstDay(Lease $lease, int $first, int $now): int
    {
        $c = $lease->connection();
        $floor = Sql::day(Sql::dayStart($first) - self::FIRST_DAY_LOOKBACK * 86400);
        $earliest = $first;
        foreach (['stat_hour', 'stat_bucket', 'stat_hop'] as $table) {
            $d = $c->table($table)->where('day', '<', $first)->where('day', '>=', $floor)->min('day');
            if ($d !== null) {
                $earliest = min($earliest, Dims::int($d));
            }
        }
        if ($earliest < $first) {
            $lease->transaction(fn(Connection $c) => Sql::setState($c, 'first_day', (string)$earliest, $now), $now);
        }

        return $earliest;
    }

    // ---- prune ------------------------------------------------------------------------------------------------

    /** Deletes rows past their retention (only data covered by closed days). Returns the number of rows deleted. */
    public static function prune(Lease $lease, int $now, ?Budget $b = null): int
    {
        $b ??= Budget::unlimited();
        $c = $lease->connection();
        $lastClosed = Dims::int($c->table('stat_chain')->max('day'));
        $cut = fn(int $days) => Sql::day($now - $days * 86400);
        $keep = Config::retentionDays();
        $n = 0;
        $byId = [
            ['stat_hour', fn($q) => $q->where('day', '<', min($cut(self::KEEP_HOUR_DAYS), $lastClosed + 1))],
            ['stat_day', fn($q) => $q->where('day', '<', min($cut($keep), $lastClosed + 1))],
            ['stat_adjust', fn($q) => $q->where('closed_in_day', '>', 0)->where('closed_in_day', '<', $cut($keep))],
            ['stat_segment', fn($q) => $q->where('ingested_at', '<', $now - self::KEEP_SEGMENT_DAYS * 86400)],
            ['stat_node', fn($q) => $q->where('last_seen', '<', $now - $keep * 86400)->where('last_seen', '>', 0)],
        ];
        $size = Sql::batchSize(Sql::driver($c));
        foreach ($byId as [$table, $where]) {
            while (!$b->spent()) {
                $ids = $where($c->table($table))->orderBy('id')->limit($size)->pluck('id')->all();
                if ($ids === []) {
                    break;
                }
                $n += $lease->transaction(fn(Connection $c) => Sql::deleteIds($c, $table, $ids), $now);
                if (count($ids) < $size) {
                    break;
                }
            }
        }
        $byDay = [
            ['stat_distinct', min($cut(self::KEEP_DISTINCT_DAYS), $lastClosed + 1)],
            ['stat_snapshot', $cut($keep)],
        ];
        foreach ($byDay as [$table, $before]) {
            foreach ($c->table($table)->where('day', '<', $before)->distinct()->orderBy('day')->limit(31)
                         ->pluck('day') as $d) {
                if ($b->spent()) {
                    break;
                }
                $n += $lease->transaction(fn(Connection $c) => $c->table($table)->where('day', Dims::int($d))->delete(),
                    $now);
            }
        }
        // per-day state rows, and the ids of notes already stored of nodes that are gone (see Pauses::fold())
        $old = $cut(self::KEEP_DISTINCT_DAYS);
        $names = array_map('strval', $c->table('stat_state')->where('name', 'like', Pauses::TAKEN . '%')
            ->where('updated_at', '<', $now - self::KEEP_DISTINCT_DAYS * 86400)->pluck('name')->all());
        foreach ($c->table('stat_state')->where(function ($q) {
            $q->where('name', 'like', 'collapse:%')->orWhere('name', 'like', 'backlog:%')
                ->orWhere('name', 'like', 'overflow_user:%')->orWhere('name', 'like', 'node_n:%')
                ->orWhere('name', 'like', 'cls:%')->orWhere('name', 'like', 'org:%');
        })->pluck('name') as $name) {
            $d = (int)substr((string)$name, strrpos((string)$name, ':') + 1);
            if ($d > 0 && $d < $old) {
                $names[] = (string)$name;
            }
        }
        if ($names !== []) {
            $n += $lease->transaction(fn(Connection $c) => $c->table('stat_state')->whereIn('name', $names)->delete(),
                $now);
        }

        return $n;
    }
}
