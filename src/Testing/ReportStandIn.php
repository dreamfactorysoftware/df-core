<?php

namespace DreamFactory\Core\Testing;

use DreamFactory\Core\Statistics\Checkin;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Stand-in for DreamFactory's report destination in tests. TestCase binds it before every test as the HTTP handler
 * of the report requests (Checkin::$handler, used by the licence report and the interim report): each request is
 * recorded and answered here, so nothing leaves the test process, whatever a test does.
 */
final class ReportStandIn
{
    /**
     * Requests answered since the last clear(), oldest first.
     *
     * @var array<int,array{method:string,url:string,headers:array,body:string}>
     */
    public static array $requests = [];

    /** Status of the answers; 503 (busy) by default, so an instance backs off as after any failed send. */
    public static int $status = 503;

    private static ?\Closure $handler = null;

    /** Makes the stand-in the handler of every licence report request. */
    public static function bind(): void
    {
        Checkin::$handler = self::handler();
    }

    /** True when the report requests go to the stand-in. */
    public static function bound(): bool
    {
        return Checkin::$handler !== null && Checkin::$handler === self::$handler;
    }

    /**
     * Null while the stand-in is bound; otherwise binds it again and returns why the test must fail (TestCase calls
     * this after every test).
     */
    public static function check(): ?string
    {
        if (self::bound()) {
            return null;
        }
        self::bind();

        return 'The licence report stand-in was replaced during this test; tests must never send reports.';
    }

    /** The recorded interim report requests (header X-DreamFactory-Report-Kind: interim), oldest first. */
    public static function interimRequests(): array
    {
        return array_values(array_filter(self::$requests, fn(array $r) => self::kind($r) === 'interim'));
    }

    /** The recorded licence report requests (no kind header), oldest first. */
    public static function licenceRequests(): array
    {
        return array_values(array_filter(self::$requests, fn(array $r) => self::kind($r) === ''));
    }

    private static function kind(array $r): string
    {
        foreach ($r['headers'] as $name => $values) {
            if (strcasecmp((string)$name, Checkin::KIND_HEADER) === 0) {
                return (string)($values[0] ?? '');
            }
        }

        return '';
    }

    public static function clear(): void
    {
        self::$requests = [];
        self::$status = 503;
    }

    /** The Guzzle handler: records the request and answers with $status and an empty body. */
    public static function handler(): \Closure
    {
        return self::$handler ??= static function (RequestInterface $request, array $options) {
            self::$requests[] = [
                'method'  => $request->getMethod(),
                'url'     => (string)$request->getUri(),
                'headers' => $request->getHeaders(),
                'body'    => (string)$request->getBody(),
            ];

            return Create::promiseFor(new Response(self::$status, ['Content-Type' => 'text/plain'], ''));
        };
    }
}
