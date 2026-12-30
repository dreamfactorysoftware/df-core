<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Reads df.access_status_codes (DF_ACCESS_STATUS_CODES), the status codes of calls that are refused for who sent them
 * or for what they may do:
 *  - classic: the codes of earlier releases. 400 without a key, with a key the server does not know or one without a
 *    role, 401 when the role of a key does not cover the call, 403 for a person and for what is switched off.
 *  - standard: 401 as long as the server does not know who is calling, 403 once it does.
 * The wording of the answers is the same in both.
 */
class AccessStatusCodes
{
    const CLASSIC = 'classic';
    const STANDARD = 'standard';

    public static function active(): string
    {
        $value = config('df.access_status_codes');

        return is_string($value) && self::STANDARD === strtolower(trim($value)) ? self::STANDARD : self::CLASSIC;
    }

    /**
     * For a call that was refused for lack of access. Classic: returned as it is. Standard: with the code that fits
     * the caller. Class, message and context stay, so code that catches it goes on working.
     */
    public static function refused(\Exception $e): \Exception
    {
        if (self::STANDARD === static::active() && $e instanceof RestException &&
            in_array($e->getStatusCode(), [400, 401, 403], true)
        ) {
            $e->answerWith(static::isCallerKnown() ? 403 : 401);
        }

        return $e;
    }

    /**
     * For what is thrown while key, session token or HTTP Basic credentials are read. Standard: 401 also for a wrong
     * password and for credentials whose user or app no longer exists.
     */
    public static function unrecognized(\Exception $e): \Exception
    {
        if (self::STANDARD === static::active() &&
            ($e instanceof UnauthorizedHttpException || $e instanceof NotFoundException)
        ) {
            return new UnauthorizedException($e->getMessage());
        }

        return $e;
    }

    /**
     * The header RFC 9110 asks for with a 401, for the standard codes. Bearer, as a session token is accepted that way
     * and browsers open no log-in window for it, which they do for Basic. API keys have no registered scheme.
     */
    public static function challenge(): array
    {
        if (self::STANDARD !== static::active()) {
            return [];
        }

        return [
            'WWW-Authenticate' => 'Bearer realm="DreamFactory"' .
                (static::isSessionEnded() ? ', error="invalid_token"' : ''),
        ];
    }

    /** Known is a person who is signed in, or a key with a role. A key or session that does not count is not. */
    protected static function isCallerKnown(): bool
    {
        return !static::isSessionEnded() && !Session::getBool('api_key_unknown') &&
            (Session::isAuthenticated() || !empty(Session::getRoleId()));
    }

    /** What AuthCheck found out about the session token of the call. */
    protected static function isSessionEnded(): bool
    {
        return Session::getBool('token_expired') || Session::getBool('token_blacklisted') ||
            Session::getBool('token_invalid');
    }
}
