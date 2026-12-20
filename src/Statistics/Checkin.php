<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;

/**
 * Submission of the licence report to DreamFactory. Disabled in this release: it runs only when DF_STATS_CHECKIN is
 * true AND DF_STATS_CHECKIN_URL is set, and no URL is configured by default.
 *
 * When enabled, the rollup runner sends the closed days not yet sent (at most 31 per request, at most once a day
 * unless a backlog remains): the report document (counts and keyed hashes only, see Report::payload()) sealed to the
 * configured public key, with the sha256 of the plaintext in a header. Every plaintext sent is kept under
 * storage/framework/stats-sent so administrators can read exactly what left the instance. The answer is an
 * acknowledgement signed by DreamFactory that echoes the plaintext's sha256 and the chain head; it is checked before
 * the days count as sent. Failures back off from one hour to one day.
 */
final class Checkin
{
    public const STATE = 'checkin:state';
    public const ALG = 'x25519-sealedbox';
    public const MAX_DAYS = 31;
    public const INTERVAL = 86400;
    public const BACKLOG_NEXT = 600;
    public const BACKOFF_MIN = 3600;
    public const BACKOFF_MAX = 86400;
    public const KEEP_DIGESTS = 62;

    /**
     * Test hook replacing the HTTP request: fn(string $url, string $body, array $headers, array $options): array
     * returning [int status, string body].
     */
    public static ?\Closure $sender = null;

    /** Seconds the HTTP request may take (admin reads use 5). */
    public static int $timeout = 20;

    /** True only when both settings allow it. */
    public static function enabled(): bool
    {
        return Config::checkinEnabled() && Config::checkinUrl() !== '';
    }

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
     * Called by the rollup runner (under the lease). Does nothing unless enabled, due and not backing off.
     *
     * @return array|null result of the attempt, null when nothing was attempted
     */
    public static function maybeSend(Lease $lease, int $now, bool $force = false): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        $c = $lease->connection();
        $st = self::state($c);
        if (!$force) {
            if (Dims::int($st['backoff_until'] ?? 0) > $now) {
                return null;
            }
            $lastOk = Dims::int($st['last_ok_at'] ?? 0);
            $wait = !empty($st['backlog']) ? self::BACKLOG_NEXT : self::INTERVAL;
            if ($lastOk > 0 && $now < $lastOk + $wait) {
                return null;
            }
        }

        return self::send($lease, $now);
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
        $days = self::pendingDays($c, $now);
        if ($days === []) {
            return null;
        }
        $days = array_slice($days, 0, self::MAX_DAYS);

        return Report::payload($c, $days[0], $days[count($days) - 1], $now);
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
     * One send attempt (the caller checked enabled()).
     */
    public static function send(Lease $lease, int $now): array
    {
        $c = $lease->connection();
        $st = self::state($c);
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
            $days = array_slice($pending, 0, self::MAX_DAYS);
            $plain = Report::payload($c, $days[0], $days[count($days) - 1], $now);
            $json = Canonical::encode($plain);
            $digest = hash('sha256', $json);
            $copy = self::writeSentCopy($days[count($days) - 1], $json);
            if ($copy === null) {
                throw new CheckinError('sent_copy_unwritable');
            }
            $body = json_encode(self::seal($json, $key[0], $key[1]), JSON_UNESCAPED_SLASHES);
            $headers = [
                'Content-Type'                 => 'application/json',
                'User-Agent'                   => 'DreamFactory/' . (string)(config('app.version') ?: ''),
                'X-DreamFactory-Report-Digest' => $digest,
            ];
            [$status, $resp] = self::post(Config::checkinUrl(), $body, $headers);
            if ($status !== 200) {
                throw new CheckinError('http_' . $status);
            }
            $ack = self::checkAck($c, json_decode($resp, true), $digest, $plain);
            $st['last_ok_at'] = $now;
            $st['last_day_sent'] = $days[count($days) - 1];
            $st['ack_day'] = $ack['ack_day'];
            $st['ack_head'] = $ack['ack_head'];
            $st['backlog'] = count($pending) > self::MAX_DAYS ? 1 : 0;
            $st['fails'] = 0;
            $st['backoff_until'] = 0;
            $st['last_error'] = null;
            $digests = (array)($st['sent'] ?? []);
            $digests[] = ['day' => $st['last_day_sent'], 'sha256' => $digest, 'at' => $now];
            $st['sent'] = array_slice($digests, -self::KEEP_DIGESTS);
            self::saveState($lease, $st, $now);
            try {
                Log::info('stat report sent day=' . $st['last_day_sent'] . ' head=' . substr($ack['ack_head'], 0, 16));
            } catch (\Throwable $e) {
            }

            return ['sent' => true, 'days' => count($days), 'sha256' => $digest, 'ack_day' => $ack['ack_day']];
        } catch (LeaseLost $e) {
            throw $e;
        } catch (\Throwable $e) {
            $fails = Dims::int($st['fails'] ?? 0) + 1;
            $st['fails'] = $fails;
            $st['backoff_until'] = $now + min(self::BACKOFF_MAX, self::BACKOFF_MIN * (2 ** min(10, $fails - 1)));
            $st['last_error'] = $e instanceof CheckinError ? $e->getMessage() : substr(get_class($e), 0, 64);
            $st['last_error_at'] = $now;
            self::saveState($lease, $st, $now);

            return ['sent' => false, 'reason' => $st['last_error']];
        }
    }

    private static function saveState(Lease $lease, array $st, int $now): void
    {
        $lease->transaction(fn(Connection $c) => Sql::setState($c, self::STATE, Canonical::encode($st), $now), $now);
    }

    /** @return array [status, body] */
    private static function post(string $url, string $body, array $headers): array
    {
        $opts = ['verify' => true, 'connect_timeout' => 5, 'timeout' => self::$timeout];
        if (($proxy = Config::checkinProxy()) !== '') {
            $opts['proxy'] = $proxy;
        }
        if (self::$sender !== null) {
            return (self::$sender)($url, $body, $headers, $opts);
        }
        $client = new \GuzzleHttp\Client();
        $r = $client->request('POST', $url, $opts + ['headers' => $headers, 'body' => $body, 'http_errors' => false]);

        return [$r->getStatusCode(), (string)$r->getBody()];
    }

    /**
     * Checks the acknowledgement: signed with a configured acknowledgement key, echoing the plaintext's sha256, for
     * this environment, and naming a day and head that are in this instance's chain.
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

        return ['ack_day' => $day, 'ack_head' => $head];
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
    }
}

