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
 * reading. The tick request then stores closed segments and runs the rollup, so no client waits for that work.
 * Only IP addresses are used (no name lookups). Servers that cannot be reached this way (HTTPS-only bindings) keep the
 * requests in the buffer until the scheduled task, df:stats or an administrator's read stores them.
 */
final class Tick
{
    public const HEADER = 'X-DF-Stat-Tick';
    public const PATH = '/_internal/stats/tick';
    /** A tick header is accepted only for a segment name within this many seconds of now. */
    public const WINDOW = 900;
    public const CONNECT_TIMEOUT = 0.05;

    /** Test hook: receives (string $address, string $request) instead of a socket. */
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
     * Sends the tick to this server without waiting for an answer. Returns false when no plain HTTP address is
     * known (HTTPS-only binding, CLI) or the connection could not be started.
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
        if (Backoff::active('db') !== null) {
            // the tick would find the database paused too: keep the worker free
            return false;
        }
        [$addr, $port] = self::target($_SERVER);
        $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
        if ($addr === '' || $port <= 0 || ($https !== '' && $https !== 'off') ||
            filter_var($addr, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (str_contains($addr, ':') && $addr[0] !== '[') {
            $addr = '[' . $addr . ']';
        }
        $host = (string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? $addr);
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', $host);
        $request = 'POST ' . self::basePath() . self::PATH . " HTTP/1.1\r\n" .
            'Host: ' . $host . "\r\n" .
            self::HEADER . ': ' . self::headerValue($segmentName) . "\r\n" .
            "Content-Length: 0\r\nConnection: close\r\n\r\n";
        $address = 'tcp://' . $addr . ':' . $port;
        if (self::$sender !== null) {
            (self::$sender)($address, $request);

            return true;
        }
        $errno = 0;
        $errstr = '';
        $s = @stream_socket_client($address, $errno, $errstr, self::CONNECT_TIMEOUT,
            STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
        if ($s === false) {
            return false;
        }
        @stream_set_blocking($s, false);
        // wait at most the connect cap for the socket to become writable, then write and close without reading
        $r = null;
        $w = [$s];
        $e = null;
        if (@stream_select($r, $w, $e, 0, (int)(self::CONNECT_TIMEOUT * 1000000)) > 0) {
            @fwrite($s, $request);
        }
        @fclose($s);

        return true;
    }

    /**
     * Address and port of this server: SERVER_ADDR, else LOCAL_ADDR (IIS), else the host of the configured internal
     * base URL when it uses plain HTTP and is an IP address, else 127.0.0.1 (the PHP built-in server sets neither
     * address). A host name is never looked up: that could wait on DNS.
     *
     * @return array{0:string,1:int}
     */
    public static function target(array $server): array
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
            if (is_array($u) && strtolower((string)($u['scheme'] ?? '')) === 'http' && !empty($u['host'])) {
                $h = trim((string)$u['host'], '[]');
                if (filter_var($h, FILTER_VALIDATE_IP) !== false) {
                    return [$h, (int)($u['port'] ?? 80)];
                }
            }
        }

        return ['127.0.0.1', $port];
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
            if (!Config::enabled() || !self::valid((string)$request->header(self::HEADER, ''))) {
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
