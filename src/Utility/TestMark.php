<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Statistics\Keys;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tests made in the admin interface are recognised by a mark the server issues.
 *
 * A mark is `<user>.<end>.<signature>`: the id of an administrator and the end of its validity in base 36, and 72 bits
 * of an HMAC over both with a key derived from the application key. Nothing is stored. It says "this is a test" and
 * nothing else; no right goes with it.
 *
 * Asked for with `X-DreamFactory-Console: ask` on any request with the session of an administrator; the answer carries
 * it as a header (see issue()). Sent back in the same header or, where a program between passes on only the trace id,
 * inside that: `console-<mark>-<random>`. A test that came without a trace id gets one that begins with `console-`.
 *
 * The server marks calls it makes to itself in the same way (makeForServer()): with 0 for the person, for 10 minutes.
 * Send such a mark in X-DreamFactory-Console and no trace id with it: a request that comes with a trace id is taken for
 * a step of an AI session, and may be answered otherwise.
 *
 * isTest() is the one place that decides. The first call for a request also takes the mark out of its headers: from then
 * on X-DreamFactory-Console is 1 or missing and the trace id is `console-<random>`, so scripts, logs, further services
 * and answers never see a mark.
 */
final class TestMark
{
    public const HEADER = 'X-DreamFactory-Console';
    public const EXPIRES_HEADER = 'X-DreamFactory-Console-Expires-In';

    /** The value of the header that asks for a mark. */
    public const ASK = 'ask';

    /** How the trace id of a test begins. Reserved: without a mark, an id that begins so is replaced. */
    public const TRACE = 'console-';

    /** Seconds. */
    public const LIFETIME = 43200;

    /** Seconds a mark of the server itself is valid. */
    public const SERVER_LIFETIME = 600;

    /** Request logs keep 36 characters of a trace id. */
    private const MAX_TRACE = 36;

    private const PURPOSE = 'df-test-mark-v1';
    private const SIGNATURE_CHARS = 12;
    private const PATTERN = '[0-9a-z]{1,13}\.[0-9a-z]{6,8}\.[A-Za-z0-9_-]{12}';

    /** Request attributes: the valid mark or false, and whether a mark is asked for. */
    private const MARK = 'df.test_mark';
    private const ASKED = 'df.test_mark.asked';

    /** Whether the request (default: the current one) is a test made in the admin interface. */
    public static function isTest(?Request $request = null): bool
    {
        return self::of($request) !== null;
    }

    /** The valid mark of a request, to hand on to a further hop of this server. Never log or answer it. */
    public static function of(?Request $request = null): ?string
    {
        $request ??= self::current();
        if ($request === null) {
            return null;
        }
        if (!$request->attributes->has(self::MARK)) {
            self::take($request);
        }

        return $request->attributes->get(self::MARK) ?: null;
    }

    /** The valid mark of a call the server makes to itself, null for any other request. */
    public static function ofServer(?Request $request = null): ?string
    {
        $mark = self::of($request);

        return $mark !== null && str_starts_with($mark, '0.') ? $mark : null;
    }

    public static function isTestTrace(?string $traceId): bool
    {
        return stripos((string)$traceId, self::TRACE) === 0;
    }

    /** A new mark for a person, or null without an application key. */
    public static function make(int $userId): ?string
    {
        return $userId > 0 ? self::signed($userId, self::LIFETIME) : null;
    }

    /** A new mark for calls the server makes to itself, or null without an application key. Never answer it. */
    public static function makeForServer(): ?string
    {
        return self::signed(0, self::SERVER_LIFETIME);
    }

    private static function signed(int $userId, int $lifetime): ?string
    {
        $said = base_convert((string)$userId, 10, 36) . '.' . base_convert((string)(self::now() + $lifetime), 10, 36);
        $signature = self::sign($said);

        return $signature === null ? null : "$said.$signature";
    }

    /**
     * Whether the server issued this and its time has not ended. The person still has to be an active administrator;
     * a mark of the server itself (0) belongs to nobody.
     */
    public static function isValid(?string $mark): bool
    {
        if ($mark === null || !preg_match('/^' . self::PATTERN . '$/D', $mark)) {
            return false;
        }
        [$user, $end, $signature] = explode('.', $mark);
        $expected = self::sign("$user.$end");
        if ($expected === null || !hash_equals($expected, $signature) || (int)base_convert($end, 36, 10) <= self::now()) {
            return false;
        }
        if ($user === '0') {
            return true;
        }
        try {
            // From the cache as a rule; it is emptied when the person is changed.
            return (bool)User::getCachedInfo((int)base_convert($user, 36, 10), 'is_sys_admin');
        } catch (\Throwable $e) {
            return false; // deleted or switched off
        }
    }

    /** Adds a mark to the answer when the request asked for one and an administrator is signed in with a session. */
    public static function issue(Request $request, Response $response): void
    {
        self::of($request);
        if (!$request->attributes->get(self::ASKED) || $response->getStatusCode() >= 400
            || !boolval(session('user.is_sys_admin')) || empty(Session::getSessionToken())
            // Not for programs that act for a person: scripts, and agents, whose calls carry a trace id.
            || Session::getRequestor() === ServiceRequestorTypes::SCRIPT || $request->headers->has(TraceId::HEADER)
        ) {
            return;
        }
        if ($mark = self::make((int)Session::getCurrentUserId())) {
            $response->headers->set(self::HEADER, $mark);
            $response->headers->set(self::EXPIRES_HEADER, (string)self::LIFETIME);
            $response->headers->set('Cache-Control', 'no-store, private');
        }
    }

    /** Reads the mark once and leaves the headers without it. */
    private static function take(Request $request): void
    {
        $request->attributes->set(self::MARK, false);
        $headers = $request->headers;
        $mark = null;
        if ($headers->has(self::HEADER)) {
            $said = trim((string)$headers->get(self::HEADER));
            $request->attributes->set(self::ASKED, strcasecmp($said, self::ASK) === 0);
            $mark = self::isValid($said) ? $said : null;
            self::replace($request, self::HEADER, $mark === null ? null : '1');
        }
        $trace = $headers->get(TraceId::HEADER);
        if (self::isTestTrace($trace)) {
            $id = null;
            if (TraceId::isValid($trace)) {
                $rest = substr($trace, strlen(self::TRACE));
                if (preg_match('/^(' . self::PATTERN . ')-(.*)$/D', $rest, $m)) {
                    $mark ??= self::isValid($m[1]) ? $m[1] : null;
                    $rest = $m[2];
                }
                // Nor one that stands elsewhere in it.
                $rest = preg_replace('/' . self::PATTERN . '-?/', '', $rest);
                $rest = $rest === '' ? hash('sha256', $trace) : $rest;
                $id = $mark === null ? null : substr(self::TRACE . $rest, 0, self::MAX_TRACE);
            }
            // The same id for the same text, so that all hops of one action still have one.
            self::replace($request, TraceId::HEADER, $id ?? substr(hash('sha256', $trace), 0, 32));
        }
        $request->attributes->set(self::MARK, $mark ?? false);
    }

    private static function replace(Request $request, string $header, ?string $value): void
    {
        $name = 'HTTP_' . strtoupper(str_replace('-', '_', $header));
        if ($value === null) {
            $request->headers->remove($header);
            $request->server->remove($name);
            unset($_SERVER[$name]);

            return;
        }
        $request->headers->set($header, $value);
        $request->server->set($name, $value);
        if (isset($_SERVER[$name])) {
            $_SERVER[$name] = $value;
        }
    }

    private static function sign(string $said): ?string
    {
        $secret = Keys::appKeyBytes();
        if ($secret === '') {
            return null;
        }
        $mac = hash_hmac('sha256', $said, hash_hmac('sha256', self::PURPOSE, $secret, true), true);

        return substr(strtr(base64_encode($mac), '+/', '-_'), 0, self::SIGNATURE_CHARS);
    }

    private static function now(): int
    {
        return now()->getTimestamp();
    }

    private static function current(): ?Request
    {
        $request = app()->bound('request') ? app('request') : null;

        return $request instanceof Request ? $request : null;
    }
}
