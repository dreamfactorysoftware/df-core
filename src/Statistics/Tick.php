<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Loopback "tick" for web servers that cannot finish a response before shutdown work (IIS php-cgi, Apache mod_php,
 * the PHP built-in server).
 *
 * The request that starts a new segment opens a non-blocking connection to its own server address (50 ms connect
 * cap), sends POST /_internal/stats/tick with X-DF-Stat-Tick: <segment name>.<HMAC> and closes the socket without
 * reading. The tick request then stores closed segments, runs the rollup and sends a due licence report, so no client
 * waits for that work. A request that came in over HTTPS sends its tick over TLS to the same address and port
 * (handshake, request and the read of the server's session tickets capped at 50 ms together), so HTTPS-only
 * bindings get ticks too.
 *
 * The address is always this server's own (SERVER_ADDR or LOCAL_ADDR, set by the web server for the connection it
 * accepted) or the configured internal base URL, and only IP addresses are used (no name lookups). The request's host
 * name is never used to choose the address: it is only repeated in the Host header and as the TLS server name, so the
 * web server picks the site that received the request. The tick carries no statistics; its certificate is not
 * checked, because the connection goes to this server's own address and the header is only valid here for 15
 * minutes. Servers that cannot be reached this way keep the requests in the buffer until the scheduled task,
 * df:stats or an administrator's read stores them.
 */
final class Tick
{
    public const HEADER = 'X-DF-Stat-Tick';
    public const PATH = '/_internal/stats/tick';
    /** A tick header is accepted only for a segment name within this many seconds of now. */
    public const WINDOW = 900;
    public const CONNECT_TIMEOUT = 0.05;
    /**
     * Seconds the TLS part of a tick over HTTPS may take after the connection is open: handshake, request, and reading
     * what the server sends right after the handshake.
     */
    public const TLS_TIMEOUT = 0.05;

    /**
     * Test hook: receives (string $address, string $request, string $serverName) instead of a socket; the address
     * starts with tls:// for a tick over HTTPS, and $serverName is the TLS server name ('' for none).
     */
    public static ?\Closure $sender = null;

    public static function headerValue(string $name): string
    {
        return $name . '.' . substr(hash_hmac('sha256', $name, Keys::statKey()), 0, 16);
    }

    /** True when $value is a valid tick header for a segment name within 15 minutes of $now. */
    public static function valid(string $value, ?int $now = null): bool
    {
        if (!preg_match('/^(\d{12})\.([0-9a-f]{16})$/', $value, $m)) {
            return false;
        }
        $t = Flusher::nameTime($m[1]);
        $now ??= time();
        if ($t === null || abs($now - $t) > self::WINDOW) {
            return false;
        }

        return hash_equals(substr(hash_hmac('sha256', $m[1], Keys::statKey()), 0, 16), $m[2]);
    }

    /**
     * Sends the tick to this server without waiting for an answer: over TLS when this request came in over HTTPS.
     * Returns false when no address of this server is known or the connection (or the TLS handshake) could not be
     * completed in time.
     */
    public static function spawn(string $segmentName): bool
    {
        try {
            return self::send($segmentName);
        } catch (\Throwable $e) {
            Guard::caught('tick', $e);

            return false;
        }
    }

    private static function send(string $segmentName): bool
    {
        if (Backoff::active('db') !== null && !Standby::halfFull()) {
            // the tick would find the database paused too: keep the worker free, unless buffered files need compacting
            return false;
        }
        $tls = self::https($_SERVER);
        [$addr, $port] = self::target($_SERVER, $tls);
        if ($addr === '' || $port <= 0 || filter_var($addr, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (str_contains($addr, ':') && $addr[0] !== '[') {
            $addr = '[' . $addr . ']';
        }
        $host = self::hostName($_SERVER);
        $request = 'POST ' . self::basePath() . self::PATH . " HTTP/1.1\r\n" .
            'Host: ' . ($host !== '' ? $host : $addr) . "\r\n" .
            self::HEADER . ': ' . self::headerValue($segmentName) . "\r\n" .
            "Content-Length: 0\r\nConnection: close\r\n\r\n";
        $address = 'tcp://' . $addr . ':' . $port;
        $serverName = $tls ? self::serverName($host) : '';
        if (self::$sender !== null) {
            (self::$sender)(($tls ? 'tls://' : 'tcp://') . $addr . ':' . $port, $request, $serverName);

            return true;
        }
        $errno = 0;
        $errstr = '';
        $ctx = stream_context_create($tls ? ['ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
            'SNI_enabled'       => $serverName !== '',
            'peer_name'         => $serverName,
        ]] : []);
        $s = @stream_socket_client($address, $errno, $errstr, self::CONNECT_TIMEOUT,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT, $ctx);
        if ($s === false) {
            return false;
        }
        $ok = false;
        try {
            @stream_set_blocking($s, false);
            // wait at most the connect cap for the socket to become writable, then write and close without reading
            $r = null;
            $w = [$s];
            $e = null;
            if (@stream_select($r, $w, $e, 0, (int)(self::CONNECT_TIMEOUT * 1000000)) > 0) {
                if (!$tls) {
                    $ok = @fwrite($s, $request) > 0;
                } else {
                    $until = microtime(true) + self::TLS_TIMEOUT;
                    $ok = self::handshake($s, $until) && @fwrite($s, $request) > 0;
                    if ($ok) {
                        self::drain($s, $until);
                    }
                }
            }
        } finally {
            @fclose($s);
        }

        return $ok || !$tls;
    }

    /** Non-blocking TLS handshake on $s, given up at $deadline (microtime). */
    private static function handshake($s, float $deadline): bool
    {
        while (true) {
            $done = @stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT |
                (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0));
            if ($done !== 0) {
                return $done === true;
            }
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return false;
            }
            $r = [$s];
            $w = null;
            $e = null;
            if (@stream_select($r, $w, $e, 0, max(1, (int)($left * 1000000))) === false) {
                return false;
            }
        }
    }

    /**
     * Reads and drops what the server sends right after the handshake (TLS 1.3 session tickets), waiting at most
     * 10 ms for it and then until it has been quiet for 2 ms, never after $until. Closing a connection with unread
     * data resets it, and some web servers (Apache) then drop the request without reading it.
     */
    private static function drain($s, float $until): void
    {
        $seen = false;
        while (($left = $until - microtime(true)) > 0) {
            $r = [$s];
            $w = null;
            $e = null;
            $n = @stream_select($r, $w, $e, 0, max(1, (int)(min($left, $seen ? 0.002 : 0.01) * 1000000)));
            if ($n === false || $n === 0) {
                return;
            }
            $seen = true;
            $b = @fread($s, 8192);
            if ($b === false || @feof($s)) {
                return;
            }
        }
    }

    /** True when the current request came in over HTTPS (as the web server says, not a forwarded header). */
    public static function https(array $server): bool
    {
        $https = strtolower(trim((string)($server['HTTPS'] ?? '')));

        return $https !== '' && $https !== 'off';
    }

    /**
     * The request's host name and port as the client sent them (Host, else SERVER_NAME), or '' when it is not a plain
     * host name, IPv4 or bracketed IPv6 address with an optional port.
     */
    public static function hostName(array $server): string
    {
        $h = trim((string)($server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? ''));
        if (strlen($h) > 260) {
            return '';
        }
        $label = '[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?';

        return preg_match('/^(?:' . $label . '(?:\.' . $label . ')*\.?|\[[0-9A-Fa-f:.]+\])(?::\d{1,5})?$/', $h) ? $h : '';
    }

    /** TLS server name for a Host value: the host name without port; '' for an address or nothing. */
    public static function serverName(string $host): string
    {
        if ($host === '' || $host[0] === '[') {
            return '';
        }
        $name = rtrim(preg_replace('/:\d+$/', '', $host), '.');

        return filter_var($name, FILTER_VALIDATE_IP) !== false ? '' : strtolower($name);
    }

    /**
     * Address and port of this server: SERVER_ADDR, else LOCAL_ADDR (IIS), else the host of the configured internal
     * base URL when it uses the request's scheme (http, or https for a tick over TLS) and is an IP address, else, for
     * plain HTTP only, 127.0.0.1 (the PHP built-in server sets neither address). A host name is never looked up: that
     * could wait on DNS.
     *
     * @return array{0:string,1:int}
     */
    public static function target(array $server, bool $tls = false): array
    {
        $port = (int)($server['SERVER_PORT'] ?? 0);
        foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $k) {
            $a = trim((string)($server[$k] ?? ''));
            if ($a !== '') {
                return [$a, $port];
            }
        }
        $base = Config::internalBaseUrl();
        if ($base !== '') {
            $u = parse_url($base);
            $scheme = $tls ? 'https' : 'http';
            if (is_array($u) && strtolower((string)($u['scheme'] ?? '')) === $scheme && !empty($u['host'])) {
                $h = trim((string)$u['host'], '[]');
                if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
                    return [$h, (int)($u['port'] ?? ($tls ? 443 : 80))];
                }
            }
        }

        return $tls ? ['', 0] : ['127.0.0.1', $port];
    }

    /** Install sub-directory in front of /_internal (from SCRIPT_NAME, e.g. /df/public/index.php -> /df/public). */
    public static function basePath(): string
    {
        $sn = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
        $dir = rtrim(dirname($sn), '/');

        return ($dir === '.' || $dir === '') ? '' : $dir;
    }

    /** Route handler for POST /_internal/stats/tick. */
    public static function handle(Request $request): Response
    {
        try {
            if (!self::valid((string)$request->header(self::HEADER, ''))) {
                return new Response('', 404);
            }
        } catch (\Throwable $e) {
            Guard::caught('tick', $e);

            return new Response('', 404);
        }
        // this request is the statistics' own: it goes on after the sender closed the connection without reading
        @ignore_user_abort(true);
        try {
            $f = NodeFiles::path(Flusher::TICK_FILE);
            if ($f !== null) {
                NodeFiles::touch($f);
            }
            Sql::withDeadline(Sql::WEB_RUN_SECONDS, function () {
                $rep = Flusher::run(new Budget(500, 2097152));
                if ($rep['stopped'] === null || $rep['stopped'] === 'budget' || $rep['stopped'] === 'staging_full') {
                    Rollup::maybeRun(new Budget(2000), ['inline' => true]);
                }
            });
        } catch (\Throwable $e) {
            Guard::caught('tick', $e);
        } finally {
            Sql::purge();
        }

        return new Response('', 204);
    }
}
