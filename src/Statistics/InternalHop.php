<?php

namespace DreamFactory\Core\Statistics;

use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;

/**
 * Internal-call header for request statistics.
 *
 * When DreamFactory calls itself over HTTP (MCP daemon callbacks, AI chat tools, Data Chat), the outgoing request
 * carries X-DreamFactory-Hop: v1.<exp>.<origin>.<svc>.<mac>, where mac is the base64url form of the first 16 bytes
 * of HMAC-SHA256(k_hop, trace|exp|origin|svc) and k_hop is derived from APP_KEY. The receiving request is then
 * recorded as an internal call of the request that made it, not as a new request from outside.
 *
 * The header grants no access; it only labels a call for statistics. It is added only when the target URL's origin
 * is one the server itself trusts (configured internal base URLs, APP_URL, loopback on the server's own port).
 */
final class InternalHop
{
    public const HEADER = Recorder::HOP_HEADER;
    public const TTL = 180;
    /** Accepted clock difference: exp may be up to 30 s in the past and at most TTL + 60 s in the future. */
    public const PAST_GRACE = 30;
    public const FUTURE_LIMIT = 240;

    private const ORIGIN_PATTERN = '/^[a-z_]{2,12}$/';

    private static ?string $key = null;
    /** @var array|false|null verified [origin, svc] of the current inbound request; false = checked, none */
    private static $current = null;

    /**
     * Headers for an outgoing call to $targetUrl: the trace header always, the hop header only when statistics are on
     * and the target's origin is trusted. When it is not trusted the request's line is flagged so the gap is visible.
     */
    public static function headersFor(string $origin, string $targetUrl, int $svcId = 0): array
    {
        $trace = TraceId::get();
        $headers = [TraceId::HEADER => $trace];
        try {
            if (!preg_match(self::ORIGIN_PATTERN, $origin)) {
                return $headers;
            }
            if (!self::trustedBase($targetUrl)) {
                StatContext::flag(LineFormat::HOP_UNTRUSTED_BASE);

                return $headers;
            }
            $headers[self::HEADER] = self::mint($trace, $origin, max(0, $svcId), time() + self::TTL);
            StatContext::hopMinted(self::trace8($trace));
        } catch (\Throwable $e) {
            // headers without the hop
        }

        return $headers;
    }

    public static function mint(string $trace, string $origin, int $svc, int $exp): string
    {
        return 'v1.' . $exp . '.' . $origin . '.' . $svc . '.' . self::mac($trace, $exp, $origin, $svc);
    }

    /** First 8 hex characters of sha256(trace id): links an entry line with the internal calls it made. */
    public static function trace8(string $trace): string
    {
        return substr(hash('sha256', $trace), 0, 8);
    }

    /** Verified origin of the current inbound request's hop header, or null. */
    public static function current(): ?string
    {
        if (self::$current === null) {
            self::$current = false;
            try {
                if (app()->bound('request')) {
                    self::$current = self::verify(app('request')) ?? false;
                }
            } catch (\Throwable $e) {
                self::$current = false;
            }
        }

        return self::$current === false ? null : self::$current[0];
    }

    /**
     * Checks the request's hop header against its own trace header.
     *
     * @return array{0:string,1:int}|null [origin, svc id], or null when absent or not valid
     */
    public static function verify(Request $r, ?int $now = null): ?array
    {
        $h = $r->headers->get(self::HEADER);
        if (!is_string($h) || $h === '' || strlen($h) > 80) {
            return null;
        }
        if (!preg_match('/^v1\.(\d{1,12})\.([a-z_]{2,12})\.(\d{1,12})\.([A-Za-z0-9_-]{22})$/', $h, $m)) {
            return null;
        }
        $now = $now ?? time();
        $exp = (int)$m[1];
        if ($exp < $now - self::PAST_GRACE || $exp > $now + self::FUTURE_LIMIT) {
            return null;
        }
        TestMark::isTest($r); // leaves the trace id without the mark of a test, as mint() had it
        // A call the server makes to itself to test access (OwnAddress) comes without a trace id: its mark stands in.
        $trace = $r->headers->get(TraceId::HEADER) ?? TestMark::ofServer($r);
        if (!is_string($trace) || !preg_match('/^[A-Za-z0-9._-]{8,64}$/', $trace)) {
            return null;
        }
        $svc = (int)$m[3];
        if (!hash_equals(self::mac($trace, $exp, $m[2], $svc), $m[4])) {
            return null;
        }

        return [$m[2], $svc];
    }

    /**
     * True when $url's origin (scheme, host, port) is one the server decided: the statistics or MCP internal base
     * URL, the MCP system daemon base URL, APP_URL, or a loopback address on the server's own port.
     */
    public static function trustedBase(string $url): bool
    {
        $o = self::origin($url);
        if ($o === null) {
            return false;
        }
        foreach (self::trustedOrigins() as $t) {
            if ($t === $o) {
                return true;
            }
        }

        return false;
    }

    /** @return string[] */
    public static function trustedOrigins(): array
    {
        $list = [];
        $candidates = [Config::internalBaseUrl()];
        foreach (['mcp.daemon.internal_base_url', 'mcp.system_daemon.base_url', 'app.url'] as $k) {
            try {
                $candidates[] = config($k);
            } catch (\Throwable $e) {
            }
        }
        foreach ($candidates as $c) {
            if (is_string($c) && $c !== '' && ($o = self::origin($c)) !== null) {
                $list[] = $o;
            }
        }
        $port = (int)($_SERVER['SERVER_PORT'] ?? 0);
        if ($port > 0) {
            foreach (['127.0.0.1', 'localhost', '[::1]'] as $h) {
                $list[] = self::origin('http://' . $h . ':' . $port);
            }
        }

        return array_values(array_unique(array_filter($list)));
    }

    /** Normalised origin "scheme://host:port" of a URL, or null when it has no scheme and host. */
    public static function origin(string $url): ?string
    {
        $p = @parse_url(trim($url));
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return null;
        }
        $scheme = strtolower($p['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $port = $p['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme . '://' . strtolower($p['host']) . ':' . $port;
    }

    private static function mac(string $trace, int $exp, string $origin, int $svc): string
    {
        $raw = hash_hmac('sha256', $trace . '|' . $exp . '|' . $origin . '|' . $svc, self::key(), true);

        return rtrim(strtr(base64_encode(substr($raw, 0, 16)), '+/', '-_'), '=');
    }

    private static function key(): string
    {
        if (self::$key === null) {
            self::$key = hash_hmac('sha256', 'df-hop-v1', Keys::appKeyBytes(), true);
        }

        return self::$key;
    }

    /** Testing / long-running worker hook. */
    public static function reset(): void
    {
        self::$key = null;
        self::$current = null;
    }
}
