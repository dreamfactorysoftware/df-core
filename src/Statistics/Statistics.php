<?php

namespace DreamFactory\Core\Statistics;

/**
 * Entry points for reading request statistics (used by the system/statistics admin resource and df:stats). All
 * methods use the dedicated statistics connection.
 */
final class Statistics
{
    public const VIEWS = Report::VIEWS;
    public const GROUP_BY = Report::GROUP_BY;

    /** Statement timeout (seconds) of administrator reads. */
    public const READ_TIMEOUT = 20;

    /**
     * Brings the numbers up to date before a read: stores this node's buffered requests (including the segment being
     * written) and runs the rollup (including day close and the inventory snapshot) within the budget. The licence
     * report is left to the other runs, except on a server API that cannot finish a response early (IIS php-cgi,
     * Apache mod_php), where a report overdue by a day (see Checkin::overdue()) is sent within the same time limit:
     * there no run after the response exists, and a server that cannot reach itself for a tick and has no scheduled
     * task would otherwise never send. Skipped while the node's backoff after a database failure is active. No
     * statement starts later than one second after the budget (see Sql::withDeadline()), so a slow database cannot
     * hold the read's worker much longer.
     */
    public static function refresh(int $budgetMs = 2000): void
    {
        try {
            Sql::withDeadline(max(200, $budgetMs) / 1000 + 1.0, function () use ($budgetMs) {
                $half = max(200, intdiv($budgetMs, 2));
                $rep = Flusher::run(new Budget($half), ['current' => true]);
                if (!in_array($rep['stopped'], ['backoff', 'db_unavailable', 'tables_missing', 'db_busy',
                    'error'], true)) {
                    // the administrator waits for this read: the licence report is left to the other runs unless it
                    // is overdue where no run after the response exists
                    Rollup::maybeRun(new Budget(max(200, $budgetMs - $half)), ['force' => true, 'no_send' => true,
                        'send_overdue' => !(Flusher::$early ?? NodeIdentity::finishesEarly())]);
                }
            });
        } catch (\Throwable $e) {
            // a read shows what is stored
            Guard::caught('refresh', $e);
        } finally {
            Sql::purge();
        }
    }

    public static function summary(?int $now = null): array
    {
        $s = self::with(function () use ($now) {
            $c = Sql::connection();
            $problem = self::tablesProblem($c);
            if ($problem !== null) {
                throw new \RuntimeException('Request statistics ' . $problem . '.');
            }

            return Report::summary($c, $now ?? time());
        });
        $s['health'] = self::health();

        return $s;
    }

    /**
     * Null when the statistics tables are usable, else "tables missing or different (run php artisan df:stats status
     * for details): <tables>" naming the tables that are missing or have a different layout (see Tables::diagnose()).
     * Throws when the database cannot be reached.
     */
    public static function tablesProblem(?\Illuminate\Database\Connection $c = null): ?string
    {
        $run = function () use ($c) {
            $c ??= Sql::connection();
            if (Sql::check($c) === 'ok') {
                return null;
            }
            $names = [];
            try {
                $diag = Tables::diagnose($c);
                $names = array_merge(array_keys($diag['different']), $diag['missing']);
            } catch (\Throwable $e) {
            }

            return 'tables missing or different (run php artisan df:stats status for details)' .
                ($names !== [] ? ': ' . implode(', ', $names) : '');
        };

        return $c === null ? self::with($run) : $run();
    }

    /** This node's statistics health: database work paused after failures (see Backoff), by channel. */
    public static function health(): array
    {
        try {
            return ['paused' => Backoff::status()];
        } catch (\Throwable $e) {
            return ['paused' => []];
        }
    }

    public static function daily(int $from, int $to, string $view, array $groupBy): array
    {
        return self::with(fn() => Report::daily(Sql::connection(), $from, $to, $view, $groupBy));
    }

    public static function hourly(int $day): array
    {
        return self::with(fn() => Report::hourly(Sql::connection(), $day));
    }

    /** The inventory document and the day facts of a day, or null when there is neither. */
    public static function snapshot(int $day): ?array
    {
        return self::with(function () use ($day) {
            $c = Sql::connection();
            $doc = $c->table('stat_snapshot')->where('day', $day)->value('doc');
            $facts = $c->table('stat_chain')->where('day', $day)->value('day_facts');
            if ($doc === null && $facts === null) {
                return null;
            }

            return [
                'day'       => $day,
                'inventory' => $doc === null ? null : json_decode((string)$doc, true),
                'facts'     => $facts === null ? null : json_decode((string)$facts, true),
            ];
        });
    }

    /**
     * The report document for closed days in [$from, $to] (identical to df:stats export of a closed month, and to the
     * closed part of an export with open days), generated at $now (default: now).
     */
    public static function report(int $from, int $to, ?int $now = null): array
    {
        return self::with(fn() => Report::payload(Sql::connection(), $from, $to, $now));
    }

    /** Verification result, journal status, report submission state and attestation lines. */
    public static function integrity(?int $now = null): array
    {
        return self::with(function () use ($now) {
            $now ??= time();
            $c = Sql::connection();
            $v = Verifier::verify($c);
            try {
                Sql::setState($c, 'verify:last', Canonical::encode(['at' => $now, 'status' => $v['status'],
                    'result' => Verifier::word($v), 'days' => $v['days']]), $now);
            } catch (\Throwable $e) {
            }
            $st = Checkin::state($c);
            $today = Sql::day($now);
            $monthStart = intdiv($today, 100) * 100 + 1;
            $prev = intdiv(Sql::day(Sql::dayStart($monthStart) - 86400), 100);
            $fmt = fn(int $ym) => sprintf('%04d-%02d', intdiv($ym, 100), $ym % 100);
            $exposed = Standby::withStorage(fn() => Journal::exposedBy(Journal::dir(), Journal::fileServiceRoots($c)),
                [], 10.0);

            $identity = Report::identity($c);

            return [
                'env_id'       => $identity['env_id'],
                'identity'     => $identity['status'],
                'first_day'    => Dims::int(Sql::state($c, 'first_day')),
                'install_pk'   => Keys::installPublicKey($c),
                'verify'       => $v,
                'journal'      => [
                    'enabled'               => Config::journal(),
                    'status'                => (string)(Sql::state($c, Journal::STATUS) ?? ''),
                    'last_day'              => Dims::int(Sql::state($c, Journal::LAST_DAY)),
                    'path_in_file_service'  => $exposed,
                ],
                'checkin'      => [
                    'enabled'       => true,
                    'url'           => Checkin::URL,
                    'last_ok_at'    => $st['last_ok_at'] ?? null,
                    'last_day_sent' => $st['last_day_sent'] ?? null,
                    'ack_day'       => $st['ack_day'] ?? null,
                    'ack_head'      => $st['ack_head'] ?? null,
                    'last_error'    => $st['last_error'] ?? null,
                    'last_error_at' => $st['last_error_at'] ?? null,
                    'next_attempt'  => Dims::int($st['backoff_until'] ?? 0) > $now ? $st['backoff_until'] : null,
                    'sent'          => $st['sent'] ?? [],
                ],
                'interim'      => Interim::status($c, $now),
                'ack'          => Report::ack($c),
                'attestation'  => [
                    'previous_month' => Report::attestation($c, $fmt($prev), true, $now),
                    'current_month'  => Report::attestation($c, $fmt(intdiv($today, 100)), true, $now),
                ],
            ];
        });
    }

    /** Nodes that recorded requests (local host names included), with their environment facts as an object. */
    public static function nodes(): array
    {
        return self::with(function () {
            $out = [];
            foreach (Sql::connection()->table('stat_node')->orderBy('id')->get() as $n) {
                $n = (array)$n;
                if (array_key_exists('env', $n)) {
                    $env = json_decode((string)$n['env'], true);
                    $n['env'] = is_array($env) ? $env : null;
                }
                $out[] = $n;
            }

            return $out;
        });
    }

    private static function with(callable $fn): mixed
    {
        try {
            return Sql::withTimeout(PHP_SAPI === 'cli' ? Sql::TIMEOUT_CONSOLE : self::READ_TIMEOUT, $fn);
        } finally {
            Sql::purge();
        }
    }
}
