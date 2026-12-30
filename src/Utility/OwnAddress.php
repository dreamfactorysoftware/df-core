<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Statistics\InternalHop;
use Illuminate\Support\Facades\Cache;

/**
 * Where this server reaches itself over HTTP, and calls to it there: from a scheduled command as well as from a request.
 *
 * Tried in this order: DF_INTERNAL_URL, MCP_INTERNAL_BASE_URL, http://127.0.0.1 (on the port the request came in on,
 * when there is one), APP_URL. The local address comes before APP_URL so that a call does not leave the machine when it
 * need not. An address counts only when this very server answers there: it is sent a mark (TestMark) that only a server
 * with the same application key can read, before it is ever sent a key.
 *
 * get() is a call to test access: with the key it is given, marked as a test of the server, without a trace id, so that
 * it is answered exactly as a call of that key. It follows no redirects and uses no proxy.
 */
final class OwnAddress
{
    /** Seconds an address may take to answer when it is looked for. */
    public const PROBE_TIMEOUT = 2.0;

    /** Seconds an address that was found is used without another look. */
    public const TTL = 300;

    /** Most bytes read of an answer. */
    public const MAX_BYTES = 1048576;

    /**
     * Stands in for the HTTP call (tests): gets address, headers by name and seconds, gives
     * ['status' => int, 'headers' => [lower-case name => value], 'body' => string].
     *
     * @var (callable(string, array, float): array)|null
     */
    public static $http = null;

    /** @var array{0: string, 1: int}|null address and the time it was found */
    private static ?array $found = null;

    /**
     * "http://127.0.0.1", without a slash at the end; null when this server cannot reach itself.
     *
     * @param bool $again look again, whatever was found before
     */
    public static function find(bool $again = false): ?string
    {
        $now = now()->getTimestamp();
        if (!$again && self::$found !== null && self::$found[1] > $now - self::TTL) {
            return self::$found[0];
        }
        $candidates = self::candidates();
        $known = $again ? null : self::remembered();
        if ($known !== null && in_array($known, $candidates, true)) {
            self::$found = [$known, $now];

            return $known;
        }
        self::$found = null;
        foreach ($candidates as $address) {
            if (self::isThisServer($address)) {
                self::$found = [$address, $now];
                self::remember($address);

                return $address;
            }
        }

        return null;
    }

    /** @return list<string> the addresses to try, best first */
    public static function candidates(): array
    {
        $port = (int)($_SERVER['SERVER_PORT'] ?? 0);
        $local = $port > 0 && $port <= 65535 && !in_array($port, [80, 443], true) ? ["http://127.0.0.1:$port"] : [];
        $found = [];
        foreach ([config('df.internal_url'), config('mcp.daemon.internal_base_url'), ...$local, 'http://127.0.0.1', config('app.url')] as $address) {
            $address = is_string($address) ? rtrim(trim($address), '/') : '';
            $parts = parse_url($address) ?: [];
            if (in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && !empty($parts['host'])
                && !isset($parts['user']) && !isset($parts['query']) && !isset($parts['fragment'])
            ) {
                $found[$address] = $address;
            }
        }

        return array_values($found);
    }

    /** Whether the server that answers at an address is this one: it has the same application key. */
    public static function isThisServer(string $address): bool
    {
        $mark = TestMark::makeForServer();
        if ($mark === null) {
            return false;
        }
        $id = TestMark::TRACE . bin2hex(random_bytes(6));
        $sent = TestMark::TRACE . $mark . '-' . substr($id, strlen(TestMark::TRACE));
        try {
            // Answered to anybody, and with the trace id. Whoever cannot read the mark sends it back, or another id.
            $answer = self::send($address . self::prefix() . '/system/environment', [TraceId::HEADER => $sent], self::PROBE_TIMEOUT);
        } catch (\Throwable $e) {
            return false;
        }

        return hash_equals($id, (string)($answer['headers'][strtolower(TraceId::HEADER)] ?? ''));
    }

    /**
     * GET of a path below /api/v2 on this server, as a test of access.
     *
     * @param string      $path "claims/_table/claim?limit=1"; names in it are encoded already
     * @param string|null $key  API key, null for a call without one
     *
     * @return array{status: int, ms: int, body: string}|null status 0: no answer in time; null: no own address
     */
    public static function get(string $path, #[\SensitiveParameter] ?string $key = null, float $timeout = 10.0): ?array
    {
        $address = self::find();
        $mark = $address === null ? null : TestMark::makeForServer();
        if ($mark === null) {
            return null;
        }
        $headers = [TestMark::HEADER => $mark, 'Accept' => 'application/json'];
        // for the request statistics: a call of the server itself, not one from outside
        $headers[InternalHop::HEADER] = InternalHop::mint($mark, 'internal', 0, now()->getTimestamp() + InternalHop::TTL);
        if ($key !== null) {
            $headers['X-DreamFactory-API-Key'] = $key;
        }
        $at = hrtime(true);
        try {
            $answer = self::send($address . self::prefix() . '/' . ltrim($path, '/'), $headers, $timeout);
        } catch (\Throwable $e) {
            $answer = ['status' => 0, 'body' => ''];
        }

        return [
            'status' => (int)$answer['status'],
            'ms'     => intdiv(hrtime(true) - $at, 1000000),
            'body'   => (string)$answer['body'],
        ];
    }

    /** Forgets what was found in this process (tests). */
    public static function reset(): void
    {
        self::$found = null;
    }

    private static function prefix(): string
    {
        $prefix = trim((string)config('df.api_route_prefix', 'api'), '/');

        return ($prefix === '' ? '' : "/$prefix") . '/v2';
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private static function send(string $url, #[\SensitiveParameter] array $headers, float $timeout): array
    {
        if (self::$http !== null) {
            return (self::$http)($url, $headers, $timeout);
        }
        $got = [];
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER        => array_map(static fn($name, $value) => "$name: $value", array_keys($headers), $headers),
            CURLOPT_PROTOCOLS_STR     => 'http,https',
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROXY             => '',
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_USERAGENT         => 'DreamFactory',
            CURLOPT_CONNECTTIMEOUT_MS => (int)(min($timeout, self::PROBE_TIMEOUT) * 1000),
            CURLOPT_TIMEOUT_MS        => max(1, (int)($timeout * 1000)),
            CURLOPT_HEADERFUNCTION    => static function ($curl, string $line) use (&$got): int {
                $parts = explode(':', $line, 2);
                if (isset($parts[1])) {
                    $got[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return strlen($line);
            },
            // The status is there before the body, so a long answer is cut off and not kept.
            CURLOPT_WRITEFUNCTION     => static function ($curl, string $part) use (&$body): int {
                $body .= $part;

                return strlen($body) > self::MAX_BYTES ? 0 : strlen($part);
            },
        ]);
        $done = curl_exec($curl);
        $cut = strlen($body) > self::MAX_BYTES;
        $status = $done || $cut ? (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE) : 0;

        return ['status' => $status, 'headers' => $got, 'body' => $cut ? '' : $body];
    }

    // Kept per machine: servers that share a cache may each reach themselves elsewhere.

    private static function remembered(): ?string
    {
        try {
            $address = Cache::get(self::cacheKey());
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($address) ? $address : null;
    }

    private static function remember(string $address): void
    {
        try {
            Cache::put(self::cacheKey(), $address, self::TTL);
        } catch (\Throwable $e) {
            // looked for again next time
        }
    }

    private static function cacheKey(): string
    {
        return 'df-own-address:' . (gethostname() ?: '');
    }
}
