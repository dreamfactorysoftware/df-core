<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * The interim report to DreamFactory: every few hours (every(), 4 hours until DreamFactory's signed answers set it
 * between 1 and 24 hours) the running totals of the days that have not closed yet, at most MAX_DAYS, newest first.
 * The figures are provisional: the licence report of a closed day (see Checkin) replaces them and stays the only
 * basis for licences. The document is signed with the install key and sealed like the licence report, sent to the
 * same address with the header X-DreamFactory-Report-Kind: interim, never chained and never kept with the days. A
 * slot whose totals did not change sends nothing. Every document sent is kept under
 * storage/framework/stats-sent/interim/<day>/<seq>.json.
 *
 * An interim report never delays or changes the licence report: it runs last in the rollup, not in a run that
 * attempted the licence report, gives way to a licence report or a day close due within YIELD seconds, writes only
 * its own state row (STATE), its sent copies and its own backoff channel ('interim', never noted for a day), and
 * every failure is caught here. In a run with a time limit (started from a web request) it builds the document in
 * one run and sends it in the same run only when the time left covers the measured round trip, else in a later run
 * (two phases).
 */
final class Interim
{
    public const STATE = 'interim:state';
    public const PAYLOAD = 'df-stat-interim';
    public const KIND = 'interim';
    public const EVERY_DEFAULT = 14400;
    public const EVERY_MIN = 3600;
    public const EVERY_MAX = 86400;
    public const MAX_DAYS = 4;
    /** Largest plaintext in bytes; a larger document is not built. */
    public const MAX_PLAIN = 65536;
    public const NODES_TOP = 20;
    /** Most groups the totals query reads (see totals()). */
    public const GROUP_CAP = 20000;
    /**
     * Most stored rows of the listed days for which a run with a time limit runs the totals query; with more, the
     * document is left to a run without a time limit (the scheduled run or df:stats). The group cap bounds the memory,
     * not the time the database takes to group: about 0.4-0.75 s for 20,000 rows, 2-9 s for 200,000 (MySQL 5.7,
     * PostgreSQL 16, SQLite).
     */
    public const LIMITED_ROWS = 20000;
    /**
     * Seconds a run with a time budget but no statement deadline (the scheduled rollup's 60 s) needs left to start
     * the interim report: the totals query at 200,000 rows took up to 12 s at p95 (MySQL 5.7), plus the request.
     */
    public const BUDGET_START = 15.0;
    /** Seconds before a licence report or a day close during which no interim report starts. */
    public const YIELD = 600;
    /** An export also gives way to a licence report or day close overdue by at most this (two scheduler cycles). */
    public const EXPORT_OVERDUE = 600;
    /** Seconds a run with a time limit needs left to start, and keeps after the request. */
    public const START_LEFT = 1.5;
    public const END_RESERVE = 0.6;
    /** Seconds a prepared document is sent as it is; older ones are built again. */
    public const PREPARED_TTL = 900;
    public const BACKOFF_MIN = 3600;
    public const BACKOFF_MAX = 86400;
    /**
     * Seconds to wait after the first answer that says the receiving side does not take interim reports; each such
     * answer in a row doubles the wait, up to UNSUPPORTED_WAIT (2, 4, 8, 16, then 24 hours). Such answers come from
     * the address that also takes the licence reports, so the tries stay few: at most four in the first day.
     */
    public const UNSUPPORTED_FIRST = 7200;
    /** Longest wait after answers that say the receiving side does not take interim reports. */
    public const UNSUPPORTED_WAIT = 86400;
    /** Seconds the open days of an export may take to total (see forExport()). */
    public const EXPORT_BUILD = 50;
    /** Seconds an export waits for the rollup lease to number its document, trying every EXPORT_RETRY seconds. */
    public const EXPORT_LEASE_WAIT = 20;
    public const EXPORT_RETRY = 2;
    public const TIMEOUT = 10;
    public const CONNECT = 5;
    /** Days the sent copies are kept. */
    public const COPY_DAYS = 400;
    /** Runs with a time limit that may run out of time on one prepared document before they leave it. */
    public const NO_TIME_TRIES = 3;
    /** Round trip assumed before any exchange was measured, in milliseconds. */
    public const RTT_DEFAULT = 1000;
    /** Seconds left (after END_RESERVE) that a run with a time limit needs to try a document an earlier run prepared. */
    public const MIN_TRY = 1.0;
    public const STATUSES = ['stored', 'unconfirmed', 'duplicate', 'stale', 'ignored'];
    /** Answers that say the receiving side does not take interim reports. */
    public const UNSUPPORTED = [400, 404, 413, 415, 422];
    /** Failures of the licence report during whose backoff no interim report is tried. */
    public const NETWORK_ERRORS = ['dns', 'dns_timeout', 'connect', 'connect_timeout', 'tls', 'proxy', 'proxy_dns'];
    /** Totals of each day. */
    public const TOTALS = [
        'requests', 'requests_incl_admin_ui', 'requests_uncached', 'calls', 'calls_uncached', 'mcp_tool_calls',
        'system_mcp_tool_calls', 'ai_gw', 'failed', 'internal', 'scripts', 'console', 'entries', 'unique_apis',
    ];

    /**
     * Test hooks: the group cap of the totals query, the row limit of runs with a time limit, and a function called
     * before the totals query (may throw).
     */
    public static int $groupCap = self::GROUP_CAP;
    public static int $limitedRows = self::LIMITED_ROWS;
    public static ?\Closure $beforeTotals = null;
    /** Test hook: seconds an export waits for the lease (null: EXPORT_LEASE_WAIT). */
    public static ?float $exportLeaseWait = null;

    public static function state(Connection $c): array
    {
        $s = json_decode((string)Sql::state($c, self::STATE), true);

        return is_array($s) ? $s : [];
    }

    /** The interval in use: the last value DreamFactory set (clamped), else EVERY_DEFAULT. */
    public static function every(array $st): int
    {
        return self::clampEvery($st['every'] ?? null) ?? self::EVERY_DEFAULT;
    }

    /** An interval from a signed answer, clamped to EVERY_MIN..EVERY_MAX; null when absent or not a number. */
    public static function clampEvery(mixed $v): ?int
    {
        return is_int($v) || (is_string($v) && ctype_digit($v)) ?
            max(self::EVERY_MIN, min(self::EVERY_MAX, (int)$v)) : null;
    }

    /** A daily spread from a signed answer, clamped to 0..Checkin::SPREAD_MAX; null when absent or not a number. */
    public static function clampSpread(mixed $v): ?int
    {
        return is_int($v) || (is_string($v) && ctype_digit($v)) ?
            max(0, min(Checkin::SPREAD_MAX, (int)$v)) : null;
    }

    /** This installation's offset in the interval: the first 4 bytes of sha256('df-stat-interim|' . env) mod $every. */
    public static function phase(string $env, int $every): int
    {
        return unpack('N', hash('sha256', 'df-stat-interim|' . $env, true))[1] % max(1, $every);
    }

    /** Start of the slot that holds $now. */
    public static function slot(string $env, int $every, int $now): int
    {
        $every = max(1, $every);

        return $now - ((($now - self::phase($env, $every)) % $every) + $every) % $every;
    }

    /**
     * True when the slot of $now has not been done and nothing holds the interim report back (no backoff, no blocked
     * network; state only, no query of the totals): the scheduled run then runs the rollup (see
     * Checkin::scheduledRun()).
     */
    public static function slotDue(Connection $c, int $now): bool
    {
        if (Backoff::active('interim', $now) !== null) {
            return false;
        }
        $env = (string)Sql::state($c, 'env_id');
        if ($env === '') {
            return false;
        }
        $st = self::state($c);
        $slot = self::slot($env, self::every($st), $now);

        // empty_slot: a run of this slot found no stored rows of an open day; ordinary rollups check again (the first
        // one with rows sends), but the scheduled run forces none for it
        if (Dims::int($st['backoff_until'] ?? 0) > $now || Dims::int($st['slot'] ?? 0) >= $slot ||
            Dims::int($st['empty_slot'] ?? 0) >= $slot) {
            return false;
        }
        // a blocked network holds it back as in maybeSend(): no rollup every tick just for a skip
        $daily = Checkin::state($c);

        return !(in_array((string)($daily['last_error'] ?? ''), self::NETWORK_ERRORS, true) &&
            Dims::int($daily['backoff_until'] ?? 0) > $now);
    }

    /** Stores the steering values of a signed answer (null: keep the current one). */
    public static function steer(Lease $lease, ?int $every, ?int $spread, int $now): void
    {
        if ($every === null && $spread === null) {
            return;
        }
        $lease->transaction(function (Connection $c) use ($every, $spread, $now) {
            $st = self::state($c);
            if ($every !== null) {
                $st['every'] = $every;
                $st['every_at'] = $now;
            }
            if ($spread !== null) {
                $st['daily_spread'] = $spread;
                $st['daily_spread_at'] = $now;
            }
            Sql::setState($c, self::STATE, Canonical::encode($st), $now);
        }, $now);
    }

    /** Seconds left in a run with a time limit (Sql::withDeadline()), else null. */
    private static function left(): ?float
    {
        return Sql::$deadline > 0 ? Sql::$deadline - microtime(true) : null;
    }

    /**
     * Called by the rollup runner at the end of a run (see Rollup::run()). Context: 'limited' (a run with a time
     * limit), 'daily_attempted' (the licence report was attempted in this run), 'force' (df:stats interim: now,
     * whatever the slot, the backoff and the totals say). Returns ['sent' => bool, 'reason' => ...]; a skip writes
     * nothing and costs no backoff.
     */
    public static function maybeSend(Lease $lease, Budget $b, int $now, array $ctx = []): array
    {
        $limited = (bool)($ctx['limited'] ?? Sql::$deadline > 0);
        $force = !empty($ctx['force']);
        // a run with a time budget and no statement deadline (the scheduled rollup): the interim report keeps to what
        // is left of the budget (df:stats interim, forced, has none)
        $budgeted = !$limited && !$force && $b->ms > 0;
        $skip = fn(string $reason) => ['sent' => false, 'reason' => $reason];
        if (!empty($ctx['daily_attempted'])) {
            return $skip('daily_attempted');
        }
        if (!Journal::mayCreate()) {
            return $skip('root_run');
        }
        if (!$force && (Backoff::active('interim', $now) !== null || Backoff::active('db', $now) !== null)) {
            return $skip('backoff');
        }
        if (!function_exists('sodium_crypto_box_seal') || Checkin::sealingKey() === null) {
            return $skip('no_key');
        }
        $c = $lease->connection();
        try {
            $env = (string)Sql::state($c, 'env_id');
            if ($env === '' || !Keys::hasIdentity($c)) {
                return $skip('no_identity');
            }
            $st = self::state($c);
            $every = self::every($st);
            $slot = self::slot($env, $every, $now);
            if (!$force) {
                if (Dims::int($st['backoff_until'] ?? 0) > $now) {
                    return $skip('backoff');
                }
                if (Dims::int($st['slot'] ?? 0) >= $slot) {
                    return $skip('slot_done');
                }
                // blocked network: the licence report already waits on it
                $daily = Checkin::state($c);
                if (in_array((string)($daily['last_error'] ?? ''), self::NETWORK_ERRORS, true) &&
                    Dims::int($daily['backoff_until'] ?? 0) > $now) {
                    return $skip('network');
                }
                // give way to a licence report or a day close that is about to be due (never to an overdue one)
                if (self::yieldsTo($c, $daily, $now)) {
                    return $skip('yield');
                }
                if ($limited) {
                    if (Checkin::schedulerRuns($c, $now) &&
                        $now - Dims::int($st['last_ok_at'] ?? 0) < 2 * $every) {
                        return $skip('scheduler');
                    }
                    if (self::left() < self::START_LEFT) {
                        return $skip('no_time');
                    }
                    if (Dims::int($st['no_time_tries'] ?? 0) >= self::NO_TIME_TRIES &&
                        Dims::int($st['no_time_slot'] ?? 0) === $slot) {
                        return $skip('no_time_wait');
                    }
                    // the stored rows of this slot's days were counted once and were too many even for the newest
                    // day: no count again until the next slot (status() shows the reason)
                    if (($st['skip'] ?? null) === 'too_many_rows' && Dims::int($st['skip_slot'] ?? 0) === $slot) {
                        return $skip('too_many_rows');
                    }
                }
                if ($budgeted) {
                    if ($b->remaining() < self::BUDGET_START) {
                        return $skip('no_time');
                    }
                    if (Dims::int($st['no_time_tries'] ?? 0) >= self::NO_TIME_TRIES &&
                        Dims::int($st['no_time_slot'] ?? 0) === $slot) {
                        return $skip('no_time_wait');
                    }
                }
            }

            // phase 1: the document (a prepared one of this node, or a new one)
            $prepared = $st['prepared'] ?? null;
            $json = null;
            $earlier = false;   // the document was prepared by an earlier run
            if (is_array($prepared) && $now - Dims::int($prepared['prepared_at'] ?? 0) < self::PREPARED_TTL) {
                if (($prepared['node'] ?? '') !== NodeIdentity::key()) {
                    return $skip('prepared_elsewhere');
                }
                $json = Standby::withStorage(fn() => @file_get_contents((string)($prepared['path'] ?? '')), false);
                if (!is_string($json) || hash('sha256', $json) !== ($prepared['sha256'] ?? '')) {
                    $json = null;
                }
                $earlier = $json !== null;
            }
            if ($json === null) {
                try {
                    if ($limited) {
                        $built = Sql::withDeadline(max(0.05, self::left() - self::END_RESERVE),
                            fn() => self::build($c, $now, $st, $force, self::$limitedRows));
                    } elseif ($budgeted) {
                        $built = Sql::withDeadline(max(0.05, $b->remaining() - self::END_RESERVE),
                            fn() => self::build($c, $now, $st, $force));
                    } else {
                        $built = self::build($c, $now, $st, $force);
                    }
                } catch (LeaseLost $e) {
                    throw $e;
                } catch (DeadlineReached $e) {
                    if ($limited) {
                        return $skip('no_time');
                    }
                    if ($budgeted) {
                        // out of the run's budget, not a failure: at most NO_TIME_TRIES such tries a slot
                        $st['no_time_tries'] = (Dims::int($st['no_time_slot'] ?? 0) === $slot ?
                                Dims::int($st['no_time_tries'] ?? 0) : 0) + 1;
                        $st['no_time_slot'] = $slot;
                        self::saveQuietly($lease, $st, $now, true);

                        return $skip('no_time');
                    }

                    return self::buildFailed('deadline', $e, $now);
                } catch (\Throwable $e) {
                    $reason = ($e instanceof CheckinError) ? $e->getMessage() :
                        (Sql::isTransient($e) ? 'db_busy' : 'db_error');

                    return self::buildFailed($reason, $e, $now);
                }
                if ($built['reason'] === 'too_many_rows') {
                    // even the newest open day has more stored rows than a run with a time limit may total: left to
                    // a run without one (the scheduled run, df:stats interim); the slot stays due, the count is not
                    // repeated in this slot, and status() shows why
                    self::saveQuietly($lease, ['skip' => 'too_many_rows', 'skip_slot' => $slot, 'skip_at' => $now] + $st,
                        $now, true);

                    return $skip('too_many_rows');
                }
                if ($built['doc'] === null && !$force) {
                    if ($built['reason'] === 'no_open_days') {
                        // nothing stored yet: the slot stays due, so the first run that finds rows sends them (no
                        // wait for the next slot); empty_slot is written once a slot, and only keeps the scheduled
                        // run from forcing rollups for it (see slotDue())
                        if (Dims::int($st['empty_slot'] ?? 0) !== $slot) {
                            self::save($lease, ['empty_slot' => $slot] + $st, $now);
                        }
                    } else {
                        self::save($lease, ['slot' => $slot, 'last_check_at' => $now] + $st, $now);
                    }

                    return $skip($built['reason']);
                }
                if ($built['doc'] === null) {
                    return $skip($built['reason']);
                }
                $json = Canonical::encode($built['doc']);
                $seq = Dims::int($built['doc']['seq']);
                $path = Standby::withStorage(fn() => self::writeCopy($seq, $now, $json), false,
                    $limited ? 0.0 : 5.0);
                if ($path === false) {
                    return $skip('storage_wait');
                }
                if ($path === null) {
                    return self::buildFailed('copy_unwritable', null, $now);
                }
                $prepared = ['seq' => $seq, 'sha256' => hash('sha256', $json), 'path' => $path,
                    'node' => NodeIdentity::key(), 'prepared_at' => $now, 'hashes' => $built['hashes'],
                    'slot' => $slot];
                $st['seq'] = $seq;
                $st['prepared'] = $prepared;
                if (Dims::int($st['no_time_slot'] ?? 0) !== $slot) {
                    $st['no_time_tries'] = 0;
                }
                self::save($lease, $st, $now);
            }

            // phase 2: the request, in the same run only when there is time for it
            $timeout = (float)self::TIMEOUT;
            $connect = (float)self::CONNECT;
            if ($limited || $budgeted) {
                $left = ($limited ? self::left() : $b->remaining()) - self::END_RESERVE;
                $rtt = Dims::int($st['rtt_ms'] ?? 0) ?: (Dims::int(Checkin::state($c)['rtt_ms'] ?? 0) ?:
                    self::RTT_DEFAULT);
                // a document prepared by an earlier run is tried with the time there is (at least MIN_TRY): the
                // estimate is only updated by a request that completes, so a once slow answer must not keep runs
                // with a time limit from ever sending; a try that runs out of time is no_time (NO_TIME_TRIES a slot)
                if ($left < 1.5 * $rtt / 1000 + 0.3 && !($earlier && $left >= self::MIN_TRY)) {
                    return ['sent' => false, 'reason' => 'prepared', 'seq' => Dims::int($prepared['seq'])];
                }
                $timeout = min($timeout, $left);
                $connect = min($connect, $left);
            }

            // a request whose timeout was cut to the time left and ran out is out of time, not a failure
            return self::post($lease, $c, $st, $prepared, $json, $env, $now,
                $limited || ($budgeted && $timeout < (float)self::TIMEOUT), $timeout, $connect);
        } catch (LeaseLost $e) {
            throw $e;
        } catch (DeadlineReached $e) {
            // the run's time limit, while reading or storing the state: a later run continues
            return $skip('no_time');
        }
    }

    /** Sends a prepared document and stores the outcome. */
    private static function post(Lease $lease, Connection $c, array $st, array $prepared, string $json, string $env,
                                 int $now, bool $limited, float $timeout, float $connect): array
    {
        $seq = Dims::int($prepared['seq']);
        $digest = hash('sha256', $json);
        $key = Checkin::sealingKey();
        $body = json_encode(Checkin::seal($json, $key[0], $key[1]), JSON_UNESCAPED_SLASHES);
        $headers = [
            'Content-Type'                 => 'application/json',
            'User-Agent'                   => 'DreamFactory/' . (string)(config('app.version') ?: ''),
            'X-DreamFactory-Report-Digest' => $digest,
            Checkin::KIND_HEADER           => self::KIND,
        ];
        $t0 = microtime(true);
        try {
            [$status, $resp] = Checkin::request(Checkin::URL, $body, $headers, $timeout, $connect);
        } catch (LeaseLost $e) {
            throw $e;
        } catch (\Throwable $e) {
            $reason = Checkin::reason($e);
            if ($limited && in_array($reason, ['timeout', 'connect_timeout', 'dns_timeout'], true)) {
                // out of time in this run, not a failure: the same document goes in a later run
                $slot = Dims::int($prepared['slot'] ?? 0);
                $st['no_time_tries'] = (Dims::int($st['no_time_slot'] ?? 0) === $slot ?
                        Dims::int($st['no_time_tries'] ?? 0) : 0) + 1;
                $st['no_time_slot'] = $slot;
                self::saveQuietly($lease, $st, $now, true);

                return ['sent' => false, 'reason' => 'no_time', 'seq' => $seq];
            }

            return self::failed($lease, $st, $reason, $now, false);
        }
        $rtt = (int)round((microtime(true) - $t0) * 1000);
        if (in_array($status, self::UNSUPPORTED, true)) {
            return self::failed($lease, $st, 'http_' . $status, $now, true);
        }
        if ($status !== 200) {
            return self::failed($lease, $st, 'http_' . $status, $now, false);
        }
        try {
            $ack = self::checkAck(json_decode((string)$resp, true), $digest, $env, $seq);
        } catch (CheckinError $e) {
            return self::failed($lease, $st, $e->getMessage(), $now, false);
        }
        $prev = Dims::int($st['rtt_ms'] ?? 0);
        $st = array_merge($st, [
            'slot'          => max(Dims::int($st['slot'] ?? 0), Dims::int($prepared['slot'] ?? 0)),
            'last_ok_at'    => $now,
            'last_seq'      => $seq,
            'last_status'   => $ack['status'],
            'hashes'        => (array)($prepared['hashes'] ?? []),
            'rtt_ms'        => $prev > 0 ? (int)round(0.7 * $prev + 0.3 * $rtt) : $rtt,
            'fails'         => 0,
            'unsupported_fails' => 0,
            'backoff_until' => 0,
            'last_error'    => null,
            'no_time_tries' => 0,
        ]);
        unset($st['prepared'], $st['skip'], $st['skip_slot'], $st['skip_at']);
        if ($ack['interim_every'] !== null) {
            $st['every'] = $ack['interim_every'];
            $st['every_at'] = $now;
        }
        if ($ack['daily_spread'] !== null) {
            $st['daily_spread'] = $ack['daily_spread'];
            $st['daily_spread_at'] = $now;
        }
        self::save($lease, $st, $now);
        Backoff::succeeded('interim');

        return ['sent' => true, 'seq' => $seq, 'status' => $ack['status'], 'sha256' => $digest];
    }

    /**
     * A failed request: backs off (after a "not supported" answer UNSUPPORTED_FIRST doubling up to UNSUPPORTED_WAIT,
     * else BACKOFF_MIN doubling up to BACKOFF_MAX; see unsupportedWait()).
     */
    private static function failed(Lease $lease, array $st, string $reason, int $now, bool $unsupported): array
    {
        $fails = Dims::int($st['fails'] ?? 0) + 1;
        $st['fails'] = $fails;
        if ($unsupported) {
            $st['unsupported_fails'] = Dims::int($st['unsupported_fails'] ?? 0) + 1;
        }
        $st['backoff_until'] = $now + ($unsupported ? self::unsupportedWait($st['unsupported_fails']) :
                min(self::BACKOFF_MAX, self::BACKOFF_MIN * (2 ** min(10, $fails - 1))));
        $st['last_error'] = $reason;
        $st['last_error_at'] = $now;
        if ($unsupported) {
            unset($st['prepared']);
        }
        self::saveQuietly($lease, $st, $now);
        Guard::log('interim-' . $reason, 'Request statistics: the interim report could not be sent to DreamFactory (' .
            $reason . '); next attempt after ' . gmdate('Y-m-d H:i:s', $st['backoff_until']) .
            'Z. The licence report is not affected.', $now);

        return ['sent' => false, 'reason' => $reason];
    }

    /** Seconds to wait after the $n-th "not supported" answer in a row: 2, 4, 8, 16, then 24 hours. */
    public static function unsupportedWait(int $n): int
    {
        return min(self::UNSUPPORTED_WAIT, self::UNSUPPORTED_FIRST * (2 ** min(10, max(1, $n) - 1)));
    }

    /**
     * Building the document failed: the 'interim' channel pauses for at least BACKOFF_MIN, in a file of the node, so
     * the totals query runs at most about once an hour while the database is in trouble. Nothing is noted for a day.
     */
    private static function buildFailed(string $reason, ?\Throwable $e, int $now): array
    {
        Backoff::failed('interim', $reason, $e, $now, false, self::BACKOFF_MIN);

        return ['sent' => false, 'reason' => $reason];
    }

    private static function save(Lease $lease, array $st, int $now): void
    {
        $lease->transaction(fn(Connection $c) => Sql::setState($c, self::STATE, Canonical::encode($st), $now), $now);
    }

    /**
     * save(); when the state cannot be stored, the 'interim' channel pauses instead (a file, no database). With
     * $outOfTime (the request ran out of the run's time) the run's time limit is no failure either: nothing pauses,
     * the count of such runs is left as it was and a later run continues.
     */
    private static function saveQuietly(Lease $lease, array $st, int $now, bool $outOfTime = false): void
    {
        try {
            self::save($lease, $st, $now);
        } catch (LeaseLost $e) {
            throw $e;
        } catch (DeadlineReached $e) {
            if (!$outOfTime) {
                Backoff::failed('interim', 'state', $e, $now, false, self::BACKOFF_MIN);
            }
        } catch (\Throwable $e) {
            Backoff::failed('interim', 'state', $e, $now, false, self::BACKOFF_MIN);
        }
    }

    /**
     * True when a licence report or a day close is due within YIELD seconds (never for an overdue one): interim work
     * then gives way. $daily: Checkin::state(), read when null.
     */
    public static function yieldsTo(Connection $c, ?array $daily, int $now): bool
    {
        $daily ??= Checkin::state($c);
        foreach ([Checkin::dueAt($c, $daily, $now), self::nextCloseAt($c)] as $t) {
            if ($t !== null && $t > $now && $t <= $now + self::YIELD) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when a licence report or a day close was due at most EXPORT_OVERDUE seconds ago and has not run yet (a
     * report pending and not in backoff, or a day that may close and is not closed): the next scheduled run does it,
     * so an export gives way to it too. Longer overdue (no scheduler, no network) does not hold an export back.
     * $daily: Checkin::state(), read when null.
     */
    public static function overdue(Connection $c, ?array $daily, int $now): bool
    {
        $daily ??= Checkin::state($c);
        foreach ([Checkin::dueAt($c, $daily, $now), self::nextCloseAt($c)] as $t) {
            if ($t !== null && $t <= $now && $t >= $now - self::EXPORT_OVERDUE) {
                return true;
            }
        }

        return false;
    }

    /** When the next day may close (DayCloser::CLOSE_AFTER after the end of the day after the last closed one). */
    public static function nextCloseAt(Connection $c): ?int
    {
        $last = Dims::int($c->table('stat_chain')->max('day'));
        $day = $last > 0 ? Sql::nextDay($last) : Dims::int(Sql::state($c, 'first_day'));

        return $day > 0 ? Sql::dayStart($day) + 86400 + DayCloser::CLOSE_AFTER : null;
    }

    // ---- the document -------------------------------------------------------------------------------------------

    /**
     * The document of $now: ['doc' => array|null, 'reason' => ..., 'hashes' => day => hash]. The document is null
     * ('no_open_days', 'unchanged') when no day after the last closed one has stored rows, or when each listed day's
     * totals are those last acknowledged (see dayHash()), unless $force. With $rowLimit, only the newest days whose
     * stored rows together fit it are listed, and the document is null ('too_many_rows') when the newest day alone
     * holds more. Throws CheckinError('too_large') when the totals do not fit the group cap
     * or the document is larger than MAX_PLAIN.
     */
    public static function build(Connection $c, int $now, ?array $st = null, bool $force = false,
                                 ?int $rowLimit = null): array
    {
        $st ??= self::state($c);
        $b = self::days($c, $now, $rowLimit);
        if ($b['days'] === null) {
            return ['doc' => null, 'reason' => $b['reason'], 'hashes' => []];
        }
        $acked = (array)($st['hashes'] ?? []);
        $changed = $force;
        foreach ($b['hashes'] as $day => $h) {
            if (($acked[$day] ?? null) !== $h) {
                $changed = true;
            }
        }
        if (!$changed) {
            return ['doc' => null, 'reason' => 'unchanged', 'hashes' => $b['hashes']];
        }
        $doc = self::document($c, $now, $st, $b['days'], $b['last_closed'], $b['name_key'], $b['hours_omitted']);
        if (strlen(Canonical::encode($doc)) > self::MAX_PLAIN) {
            throw new CheckinError('too_large');
        }

        return ['doc' => $doc, 'reason' => 'built', 'hashes' => $b['hashes']];
    }

    /**
     * The entries of the open days, without the document around them: ['days' => list|null, 'reason' =>
     * 'no_open_days'|'too_many_rows'|null, 'hashes' => day => hash, 'last_closed', 'name_key', 'hours_omitted',
     * 'left_out' => open days with stored rows beyond MAX_DAYS (counted only with $countLeftOut)]. $from and $to
     * (YYYYMMDD) keep to the open days in that range. See build().
     */
    private static function days(Connection $c, int $now, ?int $rowLimit = null, ?int $from = null, ?int $to = null,
                                 bool $countLeftOut = false): array
    {
        $lastClosed = Dims::int($c->table('stat_chain')->max('day'));
        $days = self::openDays($c, $lastClosed, $now, $from, $to, $countLeftOut ? 0 : self::MAX_DAYS);
        $leftOut = max(0, count($days) - self::MAX_DAYS);
        $days = array_slice($days, 0, self::MAX_DAYS);
        $none = fn(string $reason) => ['days' => null, 'reason' => $reason, 'hashes' => [], 'last_closed' => $lastClosed,
            'name_key' => null, 'hours_omitted' => false, 'left_out' => $leftOut];
        if ($days === []) {
            return $none('no_open_days');
        }
        if ($rowLimit !== null) {
            // the newest open days whose stored rows fit $rowLimit (the older open days also come with the next
            // licence report's facts); none when the newest day alone has more
            $perDay = [];
            foreach (['stat_hour', 'stat_bucket'] as $t) {
                foreach ($c->table($t)->whereIn('day', $days)->groupBy('day')
                             ->selectRaw('day, COUNT(*) AS n')->get() as $r) {
                    $perDay[Dims::int($r->day)] = ($perDay[Dims::int($r->day)] ?? 0) + Dims::int($r->n);
                }
            }
            $fit = [];
            $rows = 0;
            foreach ($days as $day) {
                $rows += $perDay[$day] ?? 0;
                if ($rows > $rowLimit) {
                    break;
                }
                $fit[] = $day;
            }
            if ($fit === []) {
                return $none('too_many_rows');
            }
            $days = $fit;
        }
        $salt = Sql::state($c, 'name_salt');
        $nameKey = ($salt === null || $salt === '') ? null : Keys::deriveNameKey($salt);
        if (self::$beforeTotals !== null) {
            (self::$beforeTotals)($days);
        }
        [$totals, $hours] = self::totals($c, $days, $nameKey ?? '');
        $through = self::throughHours($c, $days);
        $out = [];
        $hashes = [];
        foreach ($days as $day) {
            $nodes = $nameKey === null ? ['other' => 0] : self::nodes($c, $day, $nameKey);
            $d = [
                'day'           => $day,
                'through_hour'  => $through[$day] ?? 0,
                'totals'        => $totals[$day] ?? array_fill_keys(self::TOTALS, 0),
                'request_hours' => $hours === null ? null : ($hours[$day] ?? array_fill(0, 24, 0)),
                'nodes'         => $nodes,
                'nodes_seen'    => Dims::int($c->table('stat_distinct')->where('day', $day)->where('kind', 'node')
                    ->count()),
            ];
            $hashes[(string)$day] = self::dayHash($d);
            $out[] = $d;
        }

        return ['days' => $out, 'reason' => null, 'hashes' => $hashes, 'last_closed' => $lastClosed,
            'name_key' => $nameKey, 'hours_omitted' => $hours === null, 'left_out' => $leftOut];
    }

    /**
     * The open days for df:stats export: ['doc' => array|null, 'reason' => null|'no_open_days'|'no_identity'|
     * 'no_signing'|'busy'|'too_large'|'error', 'left_out' => int, 'error' => class name (reason 'error' only)].
     * The document is an ordinary interim report (same builder, same install key signature) of the open days up to
     * $now, restricted to [$from, $to] when given. The totals are read without the rollup lease (at most
     * EXPORT_BUILD seconds); the lease is then taken only to number the document: the next seq is stored and a
     * prepared document dropped (it would carry a lower seq), while the slot, the acknowledged totals, the backoff and
     * the licence report's state stay as they are. No sent copy is written, nothing is sent.
     */
    public static function forExport(Connection $c, int $now, ?int $from = null, ?int $to = null): array
    {
        $out = fn(?array $doc, ?string $reason, int $leftOut = 0, ?\Throwable $e = null) => ['doc' => $doc,
                'reason' => $reason, 'left_out' => $leftOut] + ($e === null ? [] : ['error' => get_class($e)]);
        try {
            $env = (string)Sql::state($c, 'env_id');
            if ($env === '' || !Keys::hasIdentity($c)) {
                return $out(null, 'no_identity');
            }
            if (!Keys::sodium()) {
                return $out(null, 'no_signing');
            }
        } catch (\Throwable $e) {
            return $out(null, Sql::isTransient($e) ? 'busy' : 'error', 0, Sql::isTransient($e) ? null : $e);
        }
        $t0 = microtime(true);
        $wait = self::$exportLeaseWait ?? (float)self::EXPORT_LEASE_WAIT;
        $lease = null;
        $b = null;
        $next = 0;
        // a rollup that runs while the totals are read may move rows between the two tables they are read from: when
        // the lease was taken by another runner meanwhile, the totals are read once more
        for ($try = 0; $lease === null; $try++) {
            if ($try >= 2) {
                return $out(null, 'busy', $b['left_out'] ?? 0);
            }
            try {
                $gen = Dims::int($c->table('stat_state')->where('name', Lease::NAME)->value('lease_gen'));
                $b = Sql::withDeadline(self::EXPORT_BUILD, fn() => self::days($c, $now, null, $from, $to, true));
            } catch (DeadlineReached $e) {
                return $out(null, 'busy');
            } catch (CheckinError $e) {
                $tooLarge = $e->getMessage() === 'too_large';

                return $out(null, $tooLarge ? 'too_large' : 'error', 0, $tooLarge ? null : $e);
            } catch (\Throwable $e) {
                return $out(null, Sql::isTransient($e) ? 'busy' : 'error', 0, Sql::isTransient($e) ? null : $e);
            }
            if ($b['days'] === null) {
                return $out(null, $b['reason'], $b['left_out']);
            }
            try {
                // the next rollup keeps its time: the lease is given back with the due time it had
                $tl = microtime(true);
                while (true) {
                    $next = Dims::int(Sql::state($c, Lease::NEXT_AT));
                    $lease = Lease::acquire($c, $now + (int)(microtime(true) - $t0));
                    if ($lease !== null) {
                        break;
                    }
                    if (microtime(true) - $tl + self::EXPORT_RETRY > $wait) {
                        return $out(null, 'busy', $b['left_out']);
                    }
                    usleep(self::EXPORT_RETRY * 1000000);
                }
                if (Dims::int($c->table('stat_state')->where('name', Lease::NAME)->value('lease_gen')) !== $gen + 1) {
                    $lease->release($next > 0 ? $next : $now, $now);
                    $lease = null;
                }
            } catch (\Throwable $e) {
                return $out(null, Sql::isTransient($e) ? 'busy' : 'error', $b['left_out'],
                    Sql::isTransient($e) ? null : $e);
            }
        }
        try {
            $doc = $lease->transaction(function (Connection $c) use ($b, $now) {
                $st = self::state($c);
                $doc = self::document($c, $now, $st, $b['days'], $b['last_closed'], $b['name_key'],
                    $b['hours_omitted']);
                if (!isset($doc['signature'])) {
                    throw new CheckinError('no_signing');
                }
                if (strlen(Canonical::encode($doc)) > self::MAX_PLAIN) {
                    throw new CheckinError('too_large');
                }
                $st['seq'] = Dims::int($doc['seq']);
                unset($st['prepared']);
                Sql::setState($c, self::STATE, Canonical::encode($st), $now);

                return $doc;
            }, $now);

            return $out($doc, null, $b['left_out']);
        } catch (LeaseLost $e) {
            return $out(null, 'busy', $b['left_out']);
        } catch (CheckinError $e) {
            $known = in_array($e->getMessage(), ['no_signing', 'too_large'], true);

            return $out(null, $known ? $e->getMessage() : 'error', $b['left_out'], $known ? null : $e);
        } catch (\Throwable $e) {
            return $out(null, Sql::isTransient($e) ? 'busy' : 'error', $b['left_out'],
                Sql::isTransient($e) ? null : $e);
        } finally {
            try {
                $lease->release($next > 0 ? $next : $now, $now);
            } catch (\Throwable $e) {
            }
        }
    }

    /** Hash of what makes a day's figures: the day, its totals, its requests per hour and its nodes. */
    public static function dayHash(array $d): string
    {
        return hash('sha256', Canonical::encode([$d['day'], $d['totals'], $d['request_hours'], $d['nodes']]));
    }

    /**
     * The days after $lastClosed with stored rows (hourly or staged), newest first, at most $limit (0: every one, for
     * the count of an export), within [$from, $to] when given.
     */
    private static function openDays(Connection $c, int $lastClosed, int $now, ?int $from = null, ?int $to = null,
                                     int $limit = self::MAX_DAYS): array
    {
        $days = [];
        $until = Sql::day($now + 86400);
        if ($to !== null) {
            $until = min($until, $to);
        }
        $after = $from !== null ? max($lastClosed, Sql::day(Sql::dayStart($from) - 86400)) : $lastClosed;
        foreach (['stat_hour', 'stat_bucket'] as $t) {
            $q = $c->table($t)->where('day', '>', $after)->where('day', '<=', $until)->distinct()
                ->orderBy('day', 'desc');
            if ($limit > 0) {
                $q->limit($limit);
            }
            foreach ($q->pluck('day') as $d) {
                $days[Dims::int($d)] = true;
            }
        }
        $days = array_keys($days);
        rsort($days);

        return $limit > 0 ? array_slice($days, 0, $limit) : $days;
    }

    /**
     * Totals of $days from one aggregate query per table (stat_hour, and the staged stat_bucket rows by their hour):
     * [day => totals, day => requests per hour | null]. The database groups by the dimensions the views read;
     * DayCloser::derive() runs once per distinct service and app, then DayFacts::amount() per view. Above the group
     * cap the query runs again without the hour (requests per hour null), and above it again the document is too
     * large.
     */
    public static function totals(Connection $c, array $days, string $nameKey): array
    {
        $apps = DayCloser::builtinApps($c);
        $r = self::aggregate($c, $days, $nameKey, $apps, true);
        if ($r === null) {
            $r = self::aggregate($c, $days, $nameKey, $apps, false);
            if ($r === null) {
                throw new CheckinError('too_large');
            }
        }

        return $r;
    }

    /** One pass of totals(); null when the groups exceed the cap. */
    private static function aggregate(Connection $c, array $days, string $nameKey, array $apps, bool $byHour): ?array
    {
        $by = ['day', 'kind', 'channel', 'origin', 'service_id', 'service_type', 'status', 'stop', 'app_id', 'admin',
            'mcp_method', 'cache_hit'];
        if ($byHour) {
            $by[] = 'hour';
        }
        $g = $c->getQueryGrammar();
        $sel = implode(', ', array_map([$g, 'wrap'], $by)) . ', SUM(' . $g->wrap('n') . ') AS s, SUM(' .
            $g->wrap('units') . ') AS u';
        $cap = max(1, self::$groupCap);
        $totals = [];
        $hours = [];
        $apis = [];
        $derived = [];
        $groups = 0;
        foreach (['stat_hour', 'stat_bucket'] as $t) {
            $q = $c->table($t)->whereIn('day', $days)->groupBy($by)->selectRaw($sel)->limit($cap + 1 - $groups);
            foreach ($q->cursor() as $row) {
                if (++$groups > $cap) {
                    return null;
                }
                $row = (array)$row;
                $day = Dims::int($row['day']);
                $dims = Dims::normalize($row);
                $k = $dims['service_type'] . '|' . $dims['service_id'] . '|' . $dims['app_id'] . '|' . $dims['admin'];
                $derived[$k] ??= DayCloser::derive($dims, $nameKey, $apps);
                $r = $dims + $derived[$k] + ['n' => Dims::int($row['s']), 'units' => Dims::int($row['u'])];
                $totals[$day] ??= array_fill_keys(self::TOTALS, 0);
                foreach (self::TOTALS as $v) {
                    if ($v !== 'unique_apis') {
                        $totals[$day][$v] += DayFacts::amount($v, $r);
                    }
                }
                $req = DayFacts::amount('requests', $r);
                if ($req > 0 && $dims['service_id'] > 0) {
                    $apis[$day][$dims['service_id']] = true;
                }
                if ($byHour) {
                    $h = Dims::int($row['hour']);
                    $hours[$day] ??= array_fill(0, 24, 0);
                    if ($h >= 0 && $h < 24) {
                        $hours[$day][$h] += $req;
                    }
                }
            }
            if ($groups >= $cap + 1) {
                return null;
            }
        }
        foreach ($totals as $day => $_) {
            $totals[$day]['unique_apis'] = count($apis[$day] ?? []);
        }

        return [$totals, $byHour ? $hours : null];
    }

    /** day => the last UTC hour with a stored row. */
    private static function throughHours(Connection $c, array $days): array
    {
        $g = $c->getQueryGrammar();
        $out = [];
        foreach (['stat_hour', 'stat_bucket'] as $t) {
            foreach ($c->table($t)->whereIn('day', $days)->groupBy('day')
                         ->selectRaw($g->wrap('day') . ', MAX(' . $g->wrap('hour') . ') AS h')->get() as $r) {
                $r = (array)$r;
                $d = Dims::int($r['day']);
                $out[$d] = max($out[$d] ?? 0, min(23, max(0, Dims::int($r['h']))));
            }
        }

        return $out;
    }

    /** Entries per keyed node of $day so far (see EnvFacts::keyedNodes()), cut to topNodes(). */
    private static function nodes(Connection $c, int $day, string $nameKey): array
    {
        $nodeN = json_decode((string)Sql::state($c, 'node_n:' . $day), true);
        $nodeN = is_array($nodeN) ? $nodeN : [];
        $ids = array_filter(array_keys($nodeN), fn($k) => (string)$k !== 'other');

        return self::topNodes(EnvFacts::keyedNodes(EnvFacts::nodeRows($c, array_map('intval', $ids)), $nodeN,
            $nameKey));
    }

    /** The NODES_TOP nodes with the most entries (ties by id), the rest in 'other' (always present). */
    public static function topNodes(array $keyed): array
    {
        $other = Dims::int($keyed['other'] ?? 0);
        unset($keyed['other']);
        uksort($keyed, fn($a, $b) => [$keyed[$b], (string)$a] <=> [$keyed[$a], (string)$b]);
        foreach (array_slice($keyed, self::NODES_TOP, null, true) as $n) {
            $other += Dims::int($n);
        }
        $out = array_slice($keyed, 0, self::NODES_TOP, true);
        ksort($out, SORT_STRING);
        $out['other'] = $other;

        return $out;
    }

    /** The signed document around the days (see resources/stats/interim-v1.schema.json). */
    private static function document(Connection $c, int $now, array $st, array $days, int $lastClosed, ?string $nameKey,
                                     bool $hoursOmitted): array
    {
        $edition = null;
        try {
            $edition = Snapshot::edition();
        } catch (\Throwable $e) {
        }
        $ack = Report::ack($c);
        $head = $lastClosed > 0 ? $c->table('stat_chain')->where('day', $lastClosed)->value('head') : null;
        $site = $nameKey === null ? '' : Names::siteIdentity($c, $nameKey);
        $staged = fn(string $t) => ($max = $c->table($t)->max('id')) === null ? 0 :
            Dims::int($max) - Dims::int($c->table($t)->min('id')) + 1;
        $p = [
            'payload'         => self::PAYLOAD,
            'payload_version' => 1,
            'env_id'          => (string)Sql::state($c, 'env_id'),
            'parent_env_id'   => (($v = Sql::state($c, 'parent_env_id')) === null || $v === '') ? null : $v,
            'install_pk'      => Keys::installPublicKey($c),
            'install_ref'     => Keys::installRef($c),
            'product'         => [
                'version'            => (string)(config('app.version') ?: config('df.version') ?: ''),
                'edition'            => $edition['level'] ?? null,
                'is_trial'           => (bool)($edition['is_trial'] ?? false),
                'license_key_sha256' => $edition['license_key_sha256'] ?? null,
            ],
            'environment'     => Config::environment(),
            'generated_at'    => $now,
            'seq'             => Dims::int($st['seq'] ?? 0) + 1,
            'every'           => self::every($st),
            'rv'              => DayFacts::VIEW_VERSION,
            'basis'           => [
                'first_day'       => Dims::int(Sql::state($c, 'first_day')),
                'last_closed_day' => $lastClosed > 0 ? $lastClosed : null,
                'head'            => ($head === null || $head === '') ? null : (string)$head,
                'ack_day'         => $ack['ack_day'] ?? null,
            ],
            'site'            => $site === '' ? null : $site,
            'days'            => $days,
            'coverage'        => [
                'nodes_24h'        => Dims::int($c->table('stat_node')->where('last_seen', '>=', $now - 86400)
                    ->count()),
                'nodes_stored_15m' => Dims::int($c->table('stat_node')->where('last_seen', '>=', $now - 900)->count()),
                'staged_rows'      => $staged('stat_bucket'),
                'hop_rows'         => $staged('stat_hop'),
                'recording'        => self::recording($c, array_column($days, 'day')),
                'close'            => self::closeState($c, $nameKey !== null, $lastClosed, $now),
                'hours'            => $hoursOmitted ? 'omitted' : 'ok',
            ],
        ];
        $sig = Keys::sign($c, Report::signedMessage($p));
        if ($sig !== null) {
            $p['signature'] = $sig;
        }

        return $p;
    }

    /** 'held' while this node keeps requests in memory, 'gaps' when a listed day has recording notes, else 'ok'. */
    private static function recording(Connection $c, array $days): string
    {
        if (Standby::hold() !== null) {
            return 'held';
        }
        foreach ($days as $d) {
            if ($c->table('stat_state')->where('name', 'like', Pauses::RECORDING . $d . ':%')->exists()) {
                return 'gaps';
            }
        }

        return 'ok';
    }

    /** Why the next day does not close when it is due: name_salt_missing, backoff, staged_wait; else 'ok'. */
    private static function closeState(Connection $c, bool $salt, int $lastClosed, int $now): string
    {
        if (!$salt) {
            return 'name_salt_missing';
        }
        if (Backoff::active('close', $now) !== null) {
            return 'backoff';
        }
        $next = $lastClosed > 0 ? Sql::nextDay($lastClosed) : Dims::int(Sql::state($c, 'first_day'));
        if ($next > 0 && $now >= Sql::dayStart($next) + 86400 + DayCloser::CLOSE_AFTER + 900 &&
            DayCloser::staged($c, $next)) {
            return 'staged_wait';
        }

        return 'ok';
    }

    /**
     * Checks the answer: signed with a configured acknowledgement key, of an interim report, echoing the plaintext's
     * sha256, the environment and the seq, with a known status. Returns the status and the steering values (clamped,
     * null when absent).
     */
    public static function checkAck(mixed $ack, string $digest, string $env, int $seq): array
    {
        if (!is_array($ack)) {
            throw new CheckinError('ack_invalid');
        }
        $keys = Config::ackKeys();
        if (isset($ack['kid']) && is_string($ack['kid'])) {
            $keys = array_intersect_key($keys, [$ack['kid'] => true]);
        }
        $data = Verifier::verifySigned($ack, $keys);
        if ($data === null) {
            throw new CheckinError('ack_signature');
        }
        if (($data['kind'] ?? null) !== self::KIND) {
            throw new CheckinError('ack_kind');
        }
        if (($data['plaintext_sha256'] ?? '') !== $digest) {
            throw new CheckinError('ack_digest_mismatch');
        }
        if (($data['env_id'] ?? '') !== $env) {
            throw new CheckinError('ack_env_mismatch');
        }
        if (Dims::int($data['seq'] ?? -1) !== $seq) {
            throw new CheckinError('ack_seq_mismatch');
        }
        if (!in_array($data['status'] ?? null, self::STATUSES, true)) {
            throw new CheckinError('ack_status');
        }

        return [
            'status'        => (string)$data['status'],
            'interim_every' => self::clampEvery($data['interim_every'] ?? null),
            'daily_spread'  => self::clampSpread($data['daily_spread'] ?? null),
        ];
    }

    /** Directory of the interim sent copies. */
    public static function copyDir(): string
    {
        return Checkin::sentDir() . DIRECTORY_SEPARATOR . 'interim';
    }

    /** Keeps the plaintext of document $seq in the folder of the day of $now; returns the path, or null. */
    public static function writeCopy(int $seq, int $now, string $json): ?string
    {
        $dir = self::copyDir() . DIRECTORY_SEPARATOR . Sql::day($now);
        if (!is_dir($dir) && (!Journal::mayCreate() || (!@mkdir($dir, 0775, true) && !is_dir($dir)))) {
            return null;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $seq . '.json';
        if (!NodeFiles::put($path, $json)) {
            return null;
        }
        self::pruneCopies($now);

        return $path;
    }

    /** Day folders older than COPY_DAYS are removed, by their name. */
    public static function pruneCopies(int $now): void
    {
        $cut = Sql::day($now - self::COPY_DAYS * 86400);
        foreach (@glob(self::copyDir() . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $d) {
            if (preg_match('/(\d{8})$/', $d, $m) && (int)$m[1] < $cut) {
                foreach (@glob($d . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($d);
            }
        }
    }

    /**
     * For status displays: interval, who set it, last success, last seq, when the next slot starts (or the backoff
     * ends), the last failure and the measured round trip.
     */
    public static function status(Connection $c, int $now): array
    {
        $st = self::state($c);
        $every = self::every($st);
        $env = (string)Sql::state($c, 'env_id');
        $next = null;
        if ($env !== '') {
            $slot = self::slot($env, $every, $now);
            $next = Dims::int($st['slot'] ?? 0) >= $slot ? $slot + $every : $now;
            $next = max($next, Dims::int($st['backoff_until'] ?? 0));
            $b = Backoff::active('interim', $now);
            if ($b !== null) {
                $next = max($next, (int)$b['until']);
            }
        }
        $b = Backoff::status($now)['interim'] ?? null;

        return [
            'every'         => $every,
            'every_source'  => isset($st['every']) ? 'dreamfactory' : 'default',
            'last_ok_at'    => isset($st['last_ok_at']) ? Dims::int($st['last_ok_at']) : null,
            'last_seq'      => isset($st['last_seq']) ? Dims::int($st['last_seq']) : null,
            'next_at'       => $next,
            'last_error'    => $st['last_error'] ?? ($b !== null && $b['active'] ? $b['reason'] : null),
            'last_error_at' => $st['last_error_at'] ?? null,
            // why runs with a time limit left this slot alone (too_many_rows), until a send succeeds
            'last_skip'     => $st['skip'] ?? null,
            'last_skip_at'  => isset($st['skip_at']) ? Dims::int($st['skip_at']) : null,
            'rtt_ms'        => isset($st['rtt_ms']) ? Dims::int($st['rtt_ms']) : null,
        ];
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$groupCap = self::GROUP_CAP;
        self::$limitedRows = self::LIMITED_ROWS;
        self::$beforeTotals = null;
        self::$exportLeaseWait = null;
    }
}
