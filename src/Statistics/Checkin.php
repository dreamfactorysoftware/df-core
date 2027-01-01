<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/**
 * The daily licence report to DreamFactory. Every installation sends it to URL; the address is fixed in this class
 * and is not read from the environment, the configuration or the database. An installation without internet access
 * keeps everything locally, and its administrator exports the same report with df:stats export --sealed and sends
 * the file to DreamFactory.
 *
 * The rollup runner sends the closed days not yet sent (at most 31 and about PAGE_BYTES of plaintext per request, at
 * least one day) after each day closes: the oldest day not yet sent is due spread(env) seconds after it may close (a
 * per-installation offset of at most daily_spread seconds, which DreamFactory's signed answers set between 0 and
 * 86400), at most one send per MIN_GAP, BACKLOG_NEXT while a backlog remains (see dueAt()): the report document
 * (counts and keyed hashes only,
 * see Report::payload()) sealed to DreamFactory's public key, with the sha256 of the plaintext in a header. Every
 * plaintext sent is kept under storage/framework/stats-sent so administrators can read exactly what left the
 * instance. The answer is an acknowledgement signed by DreamFactory that echoes the plaintext's sha256 and the chain
 * head; it is checked before the days count as sent. Failures back off from one hour to one day.
 *
 * Runs with a time limit (started from a web request, see Sql::withDeadline()) leave the sending to the scheduled run
 * while one runs (see scheduledRun()), unless the report is overdue (see overdue()): a scheduler that runs but does
 * not get the report out does not hold it back. Without a scheduler they send smaller pages, and the request gets
 * only the time left in the run minus RESERVE, so its outcome is always stored within the run's limit.
 * Administrators' reads send only an overdue report, and only where no run after the response exists (see
 * Statistics::refresh()). A root console run creates no files (Journal::mayCreate()), so it cannot keep the sent
 * copy: it sends nothing, and when a report is due it makes the rollup due at once, so the next run started from a
 * web request sends it (the scheduled run first continues as the owner of the storage tree where it can, see
 * Flusher::becomeStorageOwner()).
 */
final class Checkin
{
    /** Where licence reports are sent. */
    public const URL = 'https://updates.dreamfactory.com/stat-report/v1';

    /** What an administrator does when this server cannot reach URL (status, df:stats checkin, the log). */
    public const OFFLINE_HINT = 'Without internet access, write this month\'s report so far with php artisan df:stats ' .
        'export --sealed --out=<file> and send the file to DreamFactory (support@dreamfactory.com or your DreamFactory ' .
        'contact). At the start of a month, also export the previous month with --month=YYYY-MM.';

    /** Printed after df:stats export --sealed has written a file. */
    public const SEND_FILE_HINT = 'Send this file to DreamFactory (support@dreamfactory.com or your DreamFactory ' .
        'contact). Only DreamFactory can open it.';
    public const STATE = 'checkin:state';
    public const ALG = 'x25519-sealedbox';
    public const MAX_DAYS = 31;
    /** No longer used for the schedule (see dueAt()); kept for code that reads it. */
    public const INTERVAL = 86400;
    /** Shortest time between two sends, except backlog pages (BACKLOG_NEXT). */
    public const MIN_GAP = 3600;
    /** Largest per-installation offset after a day may close, until DreamFactory's answers set it (see spread()). */
    public const SPREAD_DEFAULT = 21600;
    public const SPREAD_MAX = 86400;
    /** Header that names the kind of report; absent for the licence report (see Interim). */
    public const KIND_HEADER = 'X-DreamFactory-Report-Kind';
    public const BACKLOG_NEXT = 600;
    public const BACKOFF_MIN = 3600;
    public const BACKOFF_MAX = 86400;
    public const KEEP_DIGESTS = 62;
    /** Plaintext bytes per request (about, at least one day), and in runs with a time limit. */
    public const PAGE_BYTES = 4194304;
    public const PAGE_BYTES_LIMITED = 524288;
    /** Largest answer read, in bytes (an acknowledgement is well under 1 KB). */
    public const MAX_ANSWER = 65536;
    /** Seconds a run with a time limit keeps after the request, to check the answer and store the outcome. */
    public const RESERVE = 1.0;
    /** Shortest request a run with a time limit starts, in seconds; building the page needs START_LEFT first. */
    public const MIN_REQUEST = 0.5;
    public const START_LEFT = 1.0;
    /** stat_state row: when the scheduled run last looked for a due report. */
    public const SCHEDULED = 'checkin:scheduled_at';
    /** Seconds after a scheduled run during which runs with a time limit leave the sending to the scheduler. */
    public const SCHEDULER_WINDOW = 3600;
    /** Seconds a report may stay due and unsent before it is overdue (see overdue()). */
    public const OVERDUE_AFTER = 86400;

    /**
     * Test hook replacing the HTTP request: fn(string $url, string $body, array $headers, array $options): array
     * returning [int status, string body].
     */
    public static ?\Closure $sender = null;

    /**
     * Guzzle handler for the HTTP request (null: Guzzle's own). DreamFactory's test base class sets a stand-in here
     * for every test (see \DreamFactory\Core\Testing\ReportStandIn), so no test reaches URL; reset() keeps it.
     */
    public static mixed $handler = null;

    /** Seconds the HTTP request may take (a run with a time limit gives it at most the time left). */
    public static int $timeout = 20;

    /** Page sizes in use (PAGE_BYTES, PAGE_BYTES_LIMITED; tests lower them). */
    public static int $pageBytes = self::PAGE_BYTES;
    public static int $pageBytesLimited = self::PAGE_BYTES_LIMITED;

    /** Windows rules apply to certificate checks (see requestOptions()); a property so that tests can use either. */
    public static bool $windows = PHP_OS_FAMILY === 'Windows';

    public static function state(Connection $c): array
    {
        $s = json_decode((string)Sql::state($c, self::STATE), true);

        return is_array($s) ? $s : [];
    }

    /** Directory of the sent copies. */
    public static function sentDir(): string
    {
        return Config::resolveDir('', 'framework/stats-sent');
    }

    /**
     * Called by the rollup runner (under the lease). Does nothing unless due and not backing off, and in a run with a
     * time limit nothing while a scheduler runs, unless the report is overdue. With $onlyOverdue (an administrator's
     * read) it sends only an overdue report. A run that cannot keep the sent copy (a root console run,
     * see Journal::mayCreate()) sends nothing; when a report is due it answers 'root_run', and the rollup is then due
     * again at once (Rollup::run()), so the next run that can send (one started from a web request) does.
     *
     * @return array|null result of the attempt, null when nothing was attempted
     */
    public static function maybeSend(Lease $lease, int $now, bool $force = false, bool $onlyOverdue = false): ?array
    {
        $c = $lease->connection();
        if (!Journal::mayCreate()) {
            return !$force && !$onlyOverdue && self::due($c, self::state($c), $now)
                ? ['sent' => false, 'reason' => 'root_run'] : null;
        }
        if ($force) {
            return self::send($lease, $now);
        }
        $st = self::state($c);
        if (!self::due($c, $st, $now) || Backoff::active('send', $now) !== null) {
            return null;
        }
        if (($onlyOverdue || (self::limited() && self::schedulerRuns($c, $now))) && !self::overdue($c, $st, $now)) {
            return null;
        }

        return self::send($lease, $now);
    }

    /**
     * True when a report has been due for more than OVERDUE_AFTER seconds and is still not sent: due (see due()) since
     * its due time (see dueAt(), without the backoff).
     */
    public static function overdue(Connection $c, array $st, int $now): bool
    {
        if (!self::due($c, $st, $now)) {
            return false;
        }
        $pending = self::pendingDays($c, $now);

        return $pending !== [] && $now >= self::scheduledAt($c, $st, $pending[0]) + self::OVERDUE_AFTER;
    }

    /** Due (see dueAt()) and not backing off. */
    public static function due(Connection $c, array $st, int $now): bool
    {
        if (Dims::int($st['backoff_until'] ?? 0) > $now) {
            return false;
        }
        $at = self::dueAt($c, $st, $now);

        return $at !== null && $now >= $at;
    }

    /**
     * When the next send is due, or null when no closed day is pending: while a backlog remains BACKLOG_NEXT after the
     * last success; otherwise when the oldest pending day may close (DayCloser::CLOSE_AFTER after its end) plus
     * spread(), and at least MIN_GAP after the last success. Never before the end of a backoff.
     */
    public static function dueAt(Connection $c, array $st, int $now): ?int
    {
        $pending = self::pendingDays($c, $now);
        if ($pending === []) {
            return null;
        }

        return max(self::scheduledAt($c, $st, $pending[0]), Dims::int($st['backoff_until'] ?? 0));
    }

    /** The due time of a send whose oldest pending day is $oldest, without the backoff. */
    private static function scheduledAt(Connection $c, array $st, int $oldest): int
    {
        $lastOk = Dims::int($st['last_ok_at'] ?? 0);
        if (!empty($st['backlog']) && $lastOk > 0) {
            return $lastOk + self::BACKLOG_NEXT;
        }
        $at = Sql::dayStart($oldest) + 86400 + DayCloser::CLOSE_AFTER + self::spread($c, $st);

        return $lastOk > 0 ? max($at, $lastOk + self::MIN_GAP) : $at;
    }

    /**
     * This installation's offset after a day may close: the first 4 bytes of sha256('df-stat-spread|' . env id)
     * modulo (spreadMax() + 1), so installations do not all send at once.
     */
    public static function spread(Connection $c, array $st): int
    {
        $max = self::spreadMax($c, $st);
        if ($max <= 0) {
            return 0;
        }
        $env = (string)Sql::state($c, 'env_id');

        return unpack('N', hash('sha256', 'df-stat-spread|' . $env, true))[1] % ($max + 1);
    }

    /**
     * The largest offset: the newest daily_spread received in a signed answer (to the licence report or the interim
     * report), else SPREAD_DEFAULT.
     */
    public static function spreadMax(Connection $c, array $st): int
    {
        $v = isset($st['daily_spread']) ? Dims::int($st['daily_spread']) : null;
        $at = Dims::int($st['daily_spread_at'] ?? 0);
        try {
            $i = Interim::state($c);
            if (isset($i['daily_spread']) && Dims::int($i['daily_spread_at'] ?? 0) > $at) {
                $v = Dims::int($i['daily_spread']);
            }
        } catch (\Throwable $e) {
        }

        return $v === null ? self::SPREAD_DEFAULT : max(0, min(self::SPREAD_MAX, $v));
    }

    /**
     * Called by the scheduled run (df:stats rollup --scheduled) before its rollup; does nothing when this run cannot
     * keep the sent copy (a root run, see Journal::mayCreate()) or the database work of the node is paused. Notes
     * that a scheduler runs, so runs with a time limit leave the sending to it, and says whether a report is due with
     * days to send or an interim report slot is due (see Interim::slotDue()), so the rollup runs now (it sends at its
     * end).
     */
    public static function scheduledRun(int $now): bool
    {
        if (!Journal::mayCreate() || Backoff::active('db', $now) !== null) {
            return false;
        }
        try {
            $c = Sql::connection();
            Sql::setState($c, self::SCHEDULED, (string)$now, $now);

            return self::due($c, self::state($c), $now) || (class_exists(Interim::class) &&
                    Interim::slotDue($c, $now));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** A scheduled run looked for due reports within SCHEDULER_WINDOW. */
    public static function schedulerRuns(Connection $c, int $now): bool
    {
        $at = Dims::int(Sql::state($c, self::SCHEDULED));

        return $at > 0 && $at >= $now - self::SCHEDULER_WINDOW;
    }

    /** Inside a run with a time limit (Sql::withDeadline()). */
    private static function limited(): bool
    {
        return Sql::$deadline > 0;
    }

    /** Seconds a request may take now in a run with a time limit (its time left minus RESERVE), else null. */
    private static function requestTime(): ?float
    {
        return self::limited() ? Sql::$deadline - self::RESERVE - microtime(true) : null;
    }

    /**
     * The days a send would carry now: closed days after the last day sent and inside the retention period (days
     * before it no longer have their rows, see Report::keptFrom()), oldest first, at most 32 (one more than a page,
     * to tell whether a backlog remains).
     */
    public static function pendingDays(Connection $c, ?int $now = null): array
    {
        $after = Dims::int(self::state($c)['last_day_sent'] ?? 0);

        return array_map('intval', $c->table('stat_chain')->where('day', '>', $after)
            ->where('day', '>=', Report::keptFrom($now ?? time()))->orderBy('day')
            ->limit(self::MAX_DAYS + 1)->pluck('day')->all());
    }

    /** The plaintext document a send would carry now, or null when no closed day is pending. */
    public static function plaintext(Connection $c, int $now): ?array
    {
        $days = self::page($c, self::state($c), self::pendingDays($c, $now));

        return $days === [] ? null : Report::payload($c, Dims::int($days[0]['day']),
            Dims::int($days[count($days) - 1]['day']), $now, $days);
    }

    /** Seals a plaintext to a public key: {"kid","alg","ct"}. */
    public static function seal(string $plaintext, string $kid, string $publicKeyB64): array
    {
        $pk = base64_decode($publicKeyB64, true);
        if ($pk === false || strlen($pk) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new \InvalidArgumentException('Invalid report key.');
        }

        return ['kid' => $kid, 'alg' => self::ALG, 'ct' => base64_encode(sodium_crypto_box_seal($plaintext, $pk))];
    }

    /** The first configured sealing key as [kid, base64 public key], or null. */
    public static function sealingKey(): ?array
    {
        foreach (Config::checkinKeys() as $kid => $pk) {
            if (is_string($kid) && is_string($pk) && $pk !== '') {
                return [$kid, $pk];
            }
        }

        return null;
    }

    /**
     * One send attempt. Without enough time left in a run with a time limit it returns
     * 'no_time', in a run that creates no files 'root_run', and while the storage does not answer 'storage_wait',
     * without sending or storing anything; another run sends.
     */
    public static function send(Lease $lease, int $now): array
    {
        $c = $lease->connection();
        if (!Journal::mayCreate()) {
            return ['sent' => false, 'reason' => 'root_run'];
        }
        if (self::limited() && self::requestTime() < self::START_LEFT) {
            return ['sent' => false, 'reason' => 'no_time'];
        }
        if (Standby::hold() !== null) {
            return ['sent' => false, 'reason' => 'storage_wait'];   // no sent copy could be kept
        }
        $st = self::state($c);
        $attempted = false;
        try {
            if (!function_exists('sodium_crypto_box_seal')) {
                throw new CheckinError('sodium_unavailable');
            }
            $key = self::sealingKey();
            if ($key === null) {
                throw new CheckinError('no_key');
            }
            $pending = self::pendingDays($c, $now);
            if ($pending === []) {
                return ['sent' => false, 'reason' => 'nothing_pending'];
            }
            $days = self::page($c, $st, $pending);
            if ($days === []) {
                return ['sent' => false, 'reason' => 'nothing_pending'];
            }
            $first = Dims::int($days[0]['day']);
            $last = Dims::int($days[count($days) - 1]['day']);
            $plain = Report::payload($c, $first, $last, $now, $days);
            $json = Canonical::encode($plain);
            $digest = hash('sha256', $json);
            $timeout = (float)self::$timeout;
            $connect = 5.0;
            if (self::limited()) {
                $left = (float)self::requestTime();
                if ($left < self::MIN_REQUEST) {
                    return ['sent' => false, 'reason' => 'no_time'];
                }
                $timeout = min($timeout, $left);
                $connect = min($connect, $left);
            }
            $copy = Standby::withStorage(fn() => self::writeSentCopy($last, $json), false, 5.0);
            if ($copy === false) {
                return ['sent' => false, 'reason' => 'storage_wait'];
            }
            if ($copy === null) {
                throw new CheckinError('sent_copy_unwritable');
            }
            $body = json_encode(self::seal($json, $key[0], $key[1]), JSON_UNESCAPED_SLASHES);
            $headers = [
                'Content-Type'                 => 'application/json',
                'User-Agent'                   => 'DreamFactory/' . (string)(config('app.version') ?: ''),
                'X-DreamFactory-Report-Digest' => $digest,
            ];
            $attempted = true;
            $t0 = microtime(true);
            [$status, $resp] = self::post(self::URL, $body, $headers, $timeout, $connect);
            $rtt = (int)round((microtime(true) - $t0) * 1000);
            if ($status === 413) {
                // too large for the receiving side or a proxy: later pages carry about half as much
                $st['page_bytes'] = max(1, intdiv(strlen($json), 2));
            }
            if ($status !== 200) {
                throw new CheckinError('http_' . $status);
            }
            $ack = self::checkAck($c, json_decode($resp, true), $digest, $plain);
            // the days up to the acknowledged one count as sent; it must be a day of this page
            if ($ack['ack_day'] < $first || $ack['ack_day'] > $last) {
                throw new CheckinError('ack_day_mismatch');
            }
            $st['last_ok_at'] = $now;
            $st['last_day_sent'] = $ack['ack_day'];
            $st['ack_day'] = $ack['ack_day'];
            $st['ack_head'] = $ack['ack_head'];
            $st['backlog'] = ($ack['ack_day'] < $last || count($pending) > count($days)) ? 1 : 0;
            $st['fails'] = 0;
            $st['backoff_until'] = 0;
            $st['last_error'] = null;
            $st['rtt_ms'] = $rtt;
            if ($ack['daily_spread'] !== null) {
                $st['daily_spread'] = $ack['daily_spread'];
                $st['daily_spread_at'] = $now;
            }
            $digests = (array)($st['sent'] ?? []);
            $digests[] = ['day' => $st['last_day_sent'], 'sha256' => $digest, 'at' => $now];
            $st['sent'] = array_slice($digests, -self::KEEP_DIGESTS);
            self::saveState($lease, $st, $now);
            Backoff::succeeded('send');
            Keys::settleChange($c, $ack['ack_day'], isset($plain['install_pk_change']));
            if ($ack['interim_every'] !== null && class_exists(Interim::class)) {
                // the interim cadence DreamFactory set; the licence report is stored whatever happens here
                Guard::run('interim-steer', fn() => Interim::steer($lease, $ack['interim_every'], null, $now));
            }
            try {
                Standby::withStorage(fn() => Log::info('stat report sent day=' . $st['last_day_sent'] . ' head=' .
                    substr($ack['ack_head'], 0, 16)));
            } catch (\Throwable $e) {
            }

            return ['sent' => true, 'days' => count($days), 'sha256' => $digest, 'ack_day' => $ack['ack_day']];
        } catch (LeaseLost|DeadlineReached $e) {
            // the run ended (another runner, or its time limit): nothing is stored, a later run continues; after an
            // attempt the node waits before the next one, since the outcome could not be stored
            if ($attempted) {
                Backoff::failed('send', $e instanceof DeadlineReached ? 'deadline' : 'lease_lost', null, $now);
            }
            throw $e;
        } catch (\Throwable $e) {
            $fails = Dims::int($st['fails'] ?? 0) + 1;
            $st['fails'] = $fails;
            $st['backoff_until'] = $now + min(self::BACKOFF_MAX, self::BACKOFF_MIN * (2 ** min(10, $fails - 1)));
            $st['last_error'] = self::reason($e);
            $st['last_error_at'] = $now;
            self::saveState($lease, $st, $now);
            // the day's quality block shows how long sending waited (see Pauses)
            Pauses::note('send', $st['last_error'], $now, $st['backoff_until']);
            // at most one line per attempt, and attempts are an hour to a day apart
            Guard::log('report-' . $st['last_error'], 'Request statistics: the licence report could not be sent to ' .
                'DreamFactory (' . $st['last_error'] . '); next attempt after ' .
                gmdate('Y-m-d H:i:s', $st['backoff_until']) . 'Z. It stays on this server. ' . self::OFFLINE_HINT .
                ' Requests are not affected.', $now);

            return ['sent' => false, 'reason' => $st['last_error']];
        }
    }

    /**
     * The days of the next page in export form: the first of the pending days that fit in about PAGE_BYTES of
     * canonical plaintext (PAGE_BYTES_LIMITED in a run with a time limit, at most half the last page answered with
     * 413), at least one day.
     */
    private static function page(Connection $c, array $st, array $pending): array
    {
        if ($pending === []) {
            return [];
        }
        $cap = self::limited() ? self::$pageBytesLimited : self::$pageBytes;
        if (Dims::int($st['page_bytes'] ?? 0) > 0) {
            $cap = min($cap, Dims::int($st['page_bytes']));
        }

        return self::pageDays($c, array_slice($pending, 0, self::MAX_DAYS), $cap);
    }

    /**
     * The export form of the first of $days (consecutive closed days, oldest first) that fit in about $cap bytes of
     * canonical plaintext; at least one day.
     */
    private static function pageDays(Connection $c, array $days, int $cap): array
    {
        $out = [];
        $bytes = 0;
        foreach ($c->table('stat_chain')->whereBetween('day', [$days[0], $days[count($days) - 1]])->orderBy('day')
                     ->get()->all() as $row) {
            $d = Report::exportDay($c, (array)$row);
            $n = strlen(Canonical::encode($d)) + 1;
            if ($out !== [] && $bytes + $n > $cap) {
                break;
            }
            $out[] = $d;
            $bytes += $n;
        }

        return $out;
    }

    private static function saveState(Lease $lease, array $st, int $now): void
    {
        $lease->transaction(fn(Connection $c) => Sql::setState($c, self::STATE, Canonical::encode($st), $now), $now);
    }

    /** @return array [status, body] */
    private static function post(string $url, string $body, array $headers, float $timeout, float $connect): array
    {
        return self::request($url, $body, $headers, $timeout, $connect);
    }

    /**
     * The HTTP request of every report (the licence report and the interim report; internal): through the test hook
     * $sender or the Guzzle handler $handler when set (see ReportStandIn), with requestOptions().
     *
     * @return array [status, body]
     */
    public static function request(string $url, string $body, array $headers, float $timeout, float $connect): array
    {
        $opts = self::requestOptions($url, $timeout, $connect);
        if (self::$sender !== null) {
            return (self::$sender)($url, $body, $headers, $opts);
        }
        $client = new \GuzzleHttp\Client(self::$handler !== null ?
            ['handler' => \GuzzleHttp\HandlerStack::create(self::$handler)] : []);
        $r = $client->request('POST', $url, $opts + ['headers' => $headers, 'body' => $body, 'http_errors' => false]);

        return [$r->getStatusCode(), (string)$r->getBody()];
    }

    /**
     * Options of the HTTP request: certificate checks on, the given time limits, no redirects (the destination is
     * fixed; a redirect is answered as a failure), at most MAX_ANSWER bytes of answer, an answer 200 only as JSON
     * (anything else, such as a sign-in page of a network that intercepts requests, fails at once), and the proxy
     * (see proxyFor()). PHP for Windows ships without a CA file, so on Windows, unless curl.cainfo names one, the
     * certificate is checked against the Windows certificate store.
     */
    public static function requestOptions(string $url, float $timeout, float $connect): array
    {
        $opts = [
            'verify'          => true,
            'connect_timeout' => $connect,
            'timeout'         => $timeout,
            'allow_redirects' => false,
            'on_headers'      => [self::class, 'checkHeaders'],
        ];
        $curl = [];
        if (defined('CURLOPT_MAXFILESIZE')) {
            $curl[CURLOPT_MAXFILESIZE] = self::MAX_ANSWER;
        }
        if (defined('CURLOPT_SUPPRESS_CONNECT_HEADERS')) {
            // checkHeaders() sees the receiving side's answer only, not a proxy's answer to CONNECT
            $curl[CURLOPT_SUPPRESS_CONNECT_HEADERS] = true;
        }
        if (self::nativeCa()) {
            $curl[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        if ($curl !== []) {
            $opts['curl'] = $curl;
        }
        $proxy = self::proxyFor((string)parse_url($url, PHP_URL_HOST));
        if ($proxy !== null) {
            $opts['proxy'] = $proxy;
        }

        return $opts;
    }

    /**
     * True when certificates are checked against the Windows certificate store: on Windows, unless curl.cainfo names
     * a CA file (PHP for Windows ships without one).
     */
    public static function nativeCa(): bool
    {
        return self::$windows && defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA') &&
            trim((string)ini_get('curl.cainfo')) === '';
    }

    /** Certificate options of a request: checks on, as for the reports (see requestOptions()). */
    public static function certificateOptions(): array
    {
        return self::nativeCa() ? ['verify' => true, 'curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]
            : ['verify' => true];
    }

    /** Refuses an answer before its body is read: too large, or a 200 that is not JSON. */
    public static function checkHeaders(\Psr\Http\Message\ResponseInterface $r): void
    {
        $len = $r->getHeaderLine('Content-Length');
        if ($len !== '' && ctype_digit($len) && (int)$len > self::MAX_ANSWER) {
            throw new CheckinError('answer_too_large');
        }
        if ($r->getStatusCode() === 200 &&
            !preg_match('#^application/(?:[a-z0-9.+-]*\+)?json\b#i', $r->getHeaderLine('Content-Type'))) {
            throw new CheckinError('answer_not_json');
        }
    }

    /**
     * The proxy for a request to $host: DF_STATS_PROXY when set; else HTTPS_PROXY, https_proxy, ALL_PROXY or all_proxy
     * from the environment of this process (or .env), or '' (none) when $host matches NO_PROXY / no_proxy; null when
     * nothing is set (the HTTP client then connects directly).
     */
    public static function proxyFor(string $host): ?string
    {
        $proxy = Config::checkinProxy();
        if ($proxy !== '') {
            return $proxy;
        }
        foreach (['HTTPS_PROXY', 'https_proxy', 'ALL_PROXY', 'all_proxy'] as $k) {
            if (($proxy = self::env($k)) !== '') {
                break;
            }
        }
        if ($proxy === '') {
            return null;
        }
        $no = self::env('NO_PROXY');
        $no = $no !== '' ? $no : self::env('no_proxy');

        return ($no !== '' && self::noProxy($host, $no)) ? '' : $proxy;
    }

    /** True when $host matches a NO_PROXY list (comma or space separated; * matches every host). */
    public static function noProxy(string $host, string $list): bool
    {
        $host = strtolower(trim($host, '[]'));
        foreach (preg_split('/[\s,]+/', strtolower($list), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            $entry = ltrim(preg_replace('/:\d+$/', '', $entry), '.');
            if ($entry === '*' || $entry === $host ||
                ($entry !== '' && str_ends_with($host, '.' . ltrim($entry, '*.')))) {
                return true;
            }
        }

        return false;
    }

    /** An environment value of this process ($_SERVER, $_ENV, getenv), '' when unset. */
    private static function env(string $name): string
    {
        foreach ([$_SERVER[$name] ?? null, $_ENV[$name] ?? null] as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        $v = getenv($name);

        return is_string($v) ? trim($v) : '';
    }

    /**
     * Short reason of a failed request: dns, dns_timeout, connect, connect_timeout, timeout, reset, empty_reply, tls,
     * proxy, proxy_dns, answer_too_large, answer_not_json, network; a CheckinError's code; else the error's class.
     */
    public static function reason(\Throwable $e): string
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof CheckinError) {
                return $x->getMessage();
            }
        }
        if (!($e instanceof \GuzzleHttp\Exception\TransferException)) {
            return substr((new \ReflectionClass($e))->getShortName(), 0, 64);
        }
        $ctx = method_exists($e, 'getHandlerContext') ? (array)$e->getHandlerContext() : [];
        $errno = (int)($ctx['errno'] ?? 0);
        $msg = strtolower($e->getMessage());

        return match (true) {
            $errno === 6                                         => 'dns',
            $errno === 5                                         => 'proxy_dns',
            $errno === 7                                         => 'connect',
            $errno === 28 && str_contains($msg, 'resolving')    => 'dns_timeout',
            $errno === 28 && str_contains($msg, 'connect')      => 'connect_timeout',
            $errno === 28                                        => 'timeout',
            in_array($errno, [55, 56], true) && preg_match('/proxy|tunnel/', $msg) === 1 => 'proxy',
            in_array($errno, [52], true)                         => 'empty_reply',
            in_array($errno, [35, 55, 56], true) && str_contains($msg, 'reset by peer') => 'reset',
            in_array($errno, [55, 56], true)                     => 'reset',
            in_array($errno, [35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91], true) => 'tls',
            $errno === 97                                        => 'proxy',
            $errno === 63                                        => 'answer_too_large',
            default                                              => 'network',
        };
    }

    /**
     * Checks the acknowledgement: signed with a configured acknowledgement key, of a licence report ('kind' absent or
     * 'daily'), echoing the plaintext's sha256, for this environment, and naming a day and head that are in this
     * instance's chain. Also returns the signed steering values interim_every and daily_spread, clamped (see
     * Interim::clampEvery(), Interim::clampSpread()), or null when absent.
     */
    public static function checkAck(Connection $c, mixed $ack, string $digest, array $plain): array
    {
        if (!is_array($ack)) {
            throw new CheckinError('ack_invalid');
        }
        // signed over the canonical JSON without 'sig'; 'kid' names the key when present, else every key is tried
        $keys = Config::ackKeys();
        if (isset($ack['kid']) && is_string($ack['kid'])) {
            $keys = array_intersect_key($keys, [$ack['kid'] => true]);
        }
        $data = null;
        foreach (array_keys($keys) as $kid) {
            $data = Verifier::verifyAck($ack, [$ack['kid'] ?? $kid => $keys[$kid]] + (isset($ack['kid']) ? [] :
                    ['' => $keys[$kid]]));
            if ($data !== null) {
                break;
            }
        }
        if ($data === null) {
            throw new CheckinError('ack_signature');
        }
        if (isset($data['kind']) && $data['kind'] !== 'daily') {
            throw new CheckinError('ack_kind');
        }
        if (($data['plaintext_sha256'] ?? '') !== $digest) {
            throw new CheckinError('ack_digest_mismatch');
        }
        if (isset($data['env_id']) && $data['env_id'] !== $plain['env_id']) {
            throw new CheckinError('ack_env_mismatch');
        }
        $day = Dims::int($data['ack_day'] ?? 0);
        $head = (string)($data['ack_head'] ?? '');
        if ($c->table('stat_chain')->where('day', $day)->value('head') !== $head) {
            throw new CheckinError('ack_head_mismatch');
        }

        return [
            'ack_day'       => $day,
            'ack_head'      => $head,
            'interim_every' => Interim::clampEvery($data['interim_every'] ?? null),
            'daily_spread'  => Interim::clampSpread($data['daily_spread'] ?? null),
        ];
    }

    /** Keeps the plaintext sent for day $day; returns the path, or null when it cannot be written. */
    public static function writeSentCopy(int $day, string $json): ?string
    {
        $dir = self::sentDir();
        if (!is_dir($dir) && (!Journal::mayCreate() || (!@mkdir($dir, 0775, true) && !is_dir($dir)))) {
            return null;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $day . '.json';
        if (!is_file($path) && !Journal::mayCreate()) {
            return null;
        }
        if (!NodeFiles::put($path, $json)) {
            return null;
        }
        self::pruneSent();

        return $path;
    }

    /** Sent copies are kept for the retention period. */
    private static function pruneSent(): void
    {
        $cut = Sql::day(time() - Config::retentionDays() * 86400);
        foreach (@glob(self::sentDir() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
            if (preg_match('/(\d{8})\.json$/', $f, $m) && (int)$m[1] < $cut) {
                @unlink($f);
            }
        }
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$sender = null;
        self::$timeout = 20;
        self::$pageBytes = self::PAGE_BYTES;
        self::$pageBytesLimited = self::PAGE_BYTES_LIMITED;
        self::$windows = PHP_OS_FAMILY === 'Windows';
    }
}

