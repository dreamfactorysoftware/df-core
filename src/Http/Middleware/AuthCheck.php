<?php

namespace DreamFactory\Core\Http\Middleware;

use Auth;
use Cache;
use DreamFactory\Core\Components\KeyOverlap;
use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\LoginAttemptLimiter;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Enums\Verbs;
use Illuminate\Http\Request;
use JWTAuth;
use Tymon\JWTAuth\Exceptions\TokenExpiredException;
use Tymon\JWTAuth\Exceptions\TokenBlacklistedException;
use Tymon\JWTAuth\Exceptions\TokenInvalidException;
use Tymon\JWTAuth\Payload;

class AuthCheck
{
    /**
     * APIs used for authentication
     * @var array
     */
    protected static $authApis = [
        'api/v2/user/session',
        'api/v2/system/admin/session'
    ];

    /**
     * Returns the first candidate value that is a non-empty string, or null.
     *
     * Candidates are closures evaluated lazily and in order, so the first
     * source that yields a usable string wins and later sources are only read
     * when needed. Values that are not strings (for example an array from
     * ?name[]=x or from a JSON body) are skipped like an absent value. Empty
     * strings and '0' are skipped too, matching the empty() checks these
     * sources have always been chained with.
     *
     * @param \Closure[] $candidates
     *
     * @return string|null
     */
    protected static function firstStringValue(array $candidates)
    {
        foreach ($candidates as $candidate) {
            $value = $candidate();
            if (is_string($value) && !empty($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Returns the API key from the request query, header or payload (in that
     * order of precedence), or null if none is present. Only non-empty string
     * values are accepted; see firstStringValue().
     *
     * @param Request $request
     *
     * @return string|null
     */
    public static function getApiKey($request)
    {
        return static::firstStringValue([
            // Check for API key in request parameters.
            function () use ($request) { return $request->query('api_key'); },
            // Check for API key in request HEADER.
            function () use ($request) { return $request->header('X_DREAMFACTORY_API_KEY'); },
            // Check for API key in request payload.
            // Skip if this is a call for system/app, whose payload carries app records.
            function () use ($request) {
                if (false !== strpos($request->getPathInfo(), 'system/app')) {
                    return null;
                }

                return $request->input('api_key');
            },
        ]);
    }

    /**
     * Returns the session token (JWT) from the Authorization (Bearer) header,
     * the session token header or the request input (in that order of
     * precedence), or null if none is present. Only non-empty string values
     * are accepted; see firstStringValue().
     *
     * @param Request $request
     *
     * @return string|null
     */
    public static function getJwt($request)
    {
        return static::firstStringValue([
            function () { return static::getJWTFromAuthHeader(); },
            function () use ($request) { return $request->header('X_DREAMFACTORY_SESSION_TOKEN'); },
            function () use ($request) { return $request->input('session_token'); },
        ]);
    }

    /**
     * Gets the token from Authorization header.
     *
     * @return string|null
     */
    protected static function getJWTFromAuthHeader()
    {
        if ('testing' === env('APP_ENV')) {
            // getallheaders method is not available in unit test mode.
            return null;
        }

        if (!function_exists('getallheaders')) {
            function getallheaders()
            {
                if (!is_array($_SERVER)) {
                    return [];
                }

                $headers = [];
                foreach ($_SERVER as $name => $value) {
                    if (substr($name, 0, 5) == 'HTTP_') {
                        $headers[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))))] =
                            $value;
                    }
                }

                return $headers;
            }
        }

        $token = null;
        $headers = getallheaders();
        $authHeader = array_get($headers, 'Authorization');
        if (is_string($authHeader) && strpos($authHeader, 'Bearer') !== false) {
            $token = substr($authHeader, 7);
        }

        return $token;
    }

    /**
     * Returns the script token from the request query, header or payload (in
     * that order of precedence), or null if none is present. Only non-empty
     * string values are accepted; arrays or other types (e.g. ?script_token[]=x
     * or a JSON body array) are ignored so they can never reach the cache key.
     *
     * @param Request $request
     *
     * @return string|null
     */
    public static function getScriptToken($request)
    {
        return static::firstStringValue([
            // Check for script authorizing token in request parameters.
            function () use ($request) { return $request->query('script_token'); },
            // Check for script token in request HEADER.
            function () use ($request) { return $request->header('X_DREAMFACTORY_SCRIPT_TOKEN'); },
            // Check for script token in request payload.
            function () use ($request) { return $request->input('script_token'); },
        ]);
    }

    /**
     * @param Request  $request
     * @param \Closure $next
     *
     * @return array|mixed|string
     */
    public function handle(Request $request, \Closure $next)
    {
        // Not using any stateful session. Therefore, no need to track session
        // using cookies. Disabling tracking session by browser cookies.
        ini_set('session.use_cookies', 0);
        if (!in_array($route = $request->getPathInfo(), ['/setup', '/setup_db',])) {
            try {
                // Get the API key
                $apiKey = static::getApiKey($request);
                Session::setApiKey($apiKey);
                $found = App::resolveApiKey($apiKey);
                $appId = $found['app_id'] ?? null;
                // Set when the call came with an earlier key of the app that still works beside the new one.
                Session::put('old_key_id', $found['old_key_id'] ?? null);
                // Like the token results below, reported by the AccessCheck middleware if access is refused.
                Session::put('api_key_unknown', !empty($apiKey) && empty($appId));

                // Get the session token (JWT)
                $token = static::getJwt($request);
                if (in_array(trim($route, '/'), static::$authApis) && $request->getMethod() === Verbs::POST) {
                    // If this is a request for login ignore any token provided.
                    $token = null;
                }
                Session::setSessionToken($token);

                // Get the script token.
                // Only switch the requestor to SCRIPT after the token is
                // validated against the cache, and do this regardless of
                // whether a JWT is present. An unvalidated script_token must
                // never grant SCRIPT requestor access. Otherwise a normal JWT
                // user could append &script_token=anything and elevate to the
                // SCRIPT requestor, gaining role grants scoped to SCRIPT.
                $scriptToken = static::getScriptToken($request);
                $scriptTokenData = null;
                if (!empty($scriptToken)) {
                    $scriptTokenData = Cache::get('script-token:' . $scriptToken);
                    if (!empty($scriptTokenData)) {
                        Session::setRequestor(ServiceRequestorTypes::SCRIPT);
                    }
                }

                // Check for basic auth attempt and valid JWT

                if (!empty($token)) {
                    /**
                     * Note: All caught exceptions from JWT are stored in session variables.
                     * These are later checked and handled appropriately in the AccessCheck middleware.
                     *
                     * This is to allow processing API calls that do not require any valid
                     * authenticated session. For example POST user/session to login,
                     * PUT user/session to refresh old JWT, GET system/environment etc.
                     *
                     * This also allows for auditing API calls that are called by not permitted/processed.
                     * It also allows counting unauthorized API calls against API limits.
                     */

                    if (in_array(trim($route, '/'), static::$authApis) && $request->getMethod() === Verbs::PUT) {
                        /*
                         * If this is a request for refresh token ignore token validity checking which runs in JWTAuth::getPayload() method.
                         * Token expired and going to be refreshed.                         *
                         * */
                    } else {
                        try {
                            JWTAuth::setToken($token);
                            /** @type Payload $payload */
                            $payload = JWTAuth::getPayload();
                            JWTUtilities::verifyUser($payload);
                            $userId = $payload->get('user_id');
                            Session::setSessionData($appId, $userId);
                        } catch (TokenExpiredException $e) {
                            JWTUtilities::clearAllExpiredTokenMaps();
                            Session::put('token_expired', true);
                            Session::put(
                                'token_expired_msg', $e->getMessage() .
                                ': Session expired. Please refresh your token (if still within refresh window) or re-login.'
                            );
                        } catch (TokenBlacklistedException $e) {
                            Session::put('token_blacklisted', true);
                            Session::put(
                                'token_blacklisted_msg',
                                $e->getMessage() . ': Session terminated. Please re-login.'
                            );
                        } catch (TokenInvalidException $e) {
                            Session::put('token_invalid', true);
                            Session::put('token_invalid_msg', 'Invalid token: ' . $e->getMessage());
                        }
                    }
                } elseif (!empty($basicAuthUser = $request->getUser()) ||
                    !empty($basicAuthPassword = $request->getPassword())) {
                    // Attempting to login using basic auth, within the login attempt limits. Any account
                    // can use basic auth, so it counts for both the admin and the user login.
                    LoginAttemptLimiter::attempt((string)$request->getUser(), function () {
                        Auth::onceBasic();
                    }, $request, LoginAttemptLimiter::userScopes());
                    /** @var User $authenticatedUser */
                    $authenticatedUser = Auth::user();
                    if (!empty($authenticatedUser)) {
                        $userId = $authenticatedUser->id;
                        Session::setSessionData($appId, $userId);
                    } else {
                        throw new UnauthorizedException('Unauthorized. User credentials did not match.');
                    }
                } elseif (!empty($scriptToken)) {
                    // keep this separate from basic auth and jwt handling,
                    // as this is the fall back when those are not provided from scripting (see node.js and python)
                    // Reuse the cache lookup already performed above so a valid
                    // script token still establishes the script session exactly as before.
                    if (!empty($scriptTokenData)) {
                        Session::setSessionData(array_get($scriptTokenData, 'app_id'), array_get($scriptTokenData, 'user_id'));
                    }
                } elseif (!empty($appId)) {
                    //Just Api Key is supplied. No authenticated session
                    Session::setSessionData($appId);
                }

                return $next($request);
            } catch (\Exception $e) {
                try {
                    StatContext::stop('auth');
                } catch (\Throwable $e2) {
                }

                return ResponseFactory::sendException(AccessStatusCodes::unrecognized($e));
            }
        }

        return $next($request);
    }

    /**
     * While an app has two keys: when the old one was last used and the new one first. Runs after the response is sent.
     *
     * @param Request $request
     * @param mixed   $response
     */
    public function terminate(Request $request, $response)
    {
        try {
            $appId = Session::get('app.id');
            if (empty($appId) || !KeyOverlap::isRunning(Session::get('app.old_key_until')) ||
                empty(static::getApiKey($request))
            ) {
                return;
            }
            $oldKeyId = Session::get('old_key_id');
            // A test in the admin interface does not show that an app has changed to the new key, but a call with the
            // old key is always noted.
            if (!$oldKeyId && TestMark::isTest($request)) {
                return;
            }
            $address = config('df-agents.ledger.client_ip', true) ? mb_substr((string)$request->ip(), 0, 45) : null;
            KeyOverlap::called((int)$appId, $oldKeyId, $address ?: null);
        } catch (\Throwable $e) {
            \Log::warning('Noting the use of a replaced API key failed: ' . $e->getMessage());
        }
    }
}
