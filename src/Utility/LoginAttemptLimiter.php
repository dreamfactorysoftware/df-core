<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Login attempt limits for every place a credential is checked (login, HTTP Basic auth, current
 * password checks, directory logins and similar).
 *
 * Failed checks are counted on the application cache in two fixed windows:
 *  - per account and client address: df.login_attempts.max_attempts (DF_LOGIN_MAX_ATTEMPTS, default 5)
 *  - per client address, all accounts together: df.login_attempts.max_attempts_per_ip
 *    (DF_LOGIN_MAX_ATTEMPTS_PER_IP, default 100)
 * Each window lasts df.login_attempts.decay_seconds (DF_LOGIN_DECAY_SECONDS, default 60) from the first
 * failed attempt in it. A limit of 0 turns that limit off. The counters live in the application cache, so
 * deployments with several web nodes need a shared cache store (such as Redis) for the nodes to share them.
 *
 * The limits are checked before the credential is, the client address limit first. Once one is reached,
 * further attempts get 429 Too Many Requests with Retry-After and the credential is not checked until the
 * window ends.
 * Successful checks are not counted and clear the account counter for that client address, so clients
 * that sign in with valid credentials on every call are not affected.
 *
 * Account names are compared the way the system database compares them (see normalizeAccount()), and
 * logins that only accept some of the accounts, such as the admin login and the user login, keep separate
 * account counters (see userScopes()). The account is the login name the check receives: HTTP Basic auth
 * always uses the email, while the login with DF_LOGIN_ATTRIBUTE=username uses the user name, so these two
 * count under separate account counters (the client address limit covers both).
 *
 * The client address is the request address as Laravel resolves it. When df.login_attempts.trusted_proxies
 * (DF_LOGIN_TRUSTED_PROXIES) lists the address a request comes from, or has '*', the client address is read
 * from X-Forwarded-For instead (see clientIp()). IPv6 clients are counted per /64 network (see
 * clientNetwork()).
 */
class LoginAttemptLimiter
{
    const DEFAULT_MAX_ATTEMPTS = 5;

    const DEFAULT_MAX_ATTEMPTS_PER_IP = 100;

    const DEFAULT_DECAY_SECONDS = 60;

    /** Account counter scope of logins that accept non-admin users only. */
    const SCOPE_USER = 'user';

    /** Account counter scope of logins that accept admins only. */
    const SCOPE_ADMIN = 'admin';

    const ACCOUNT_KEY_PREFIX = 'df-login-attempts:account:';

    const IP_KEY_PREFIX = 'df-login-attempts:ip:';

    const UNMATCHED_KEY_PREFIX = 'df-login-attempts:unmatched:';

    const IGNORED_PROXIES_KEY_PREFIX = 'df-login-attempts:ignored-proxies:';

    /** Login names are cut to this many bytes before they are compared (see normalizeAccount()). */
    const MAX_ACCOUNT_BYTES = 1024;

    /** Entry of df.login_attempts.trusted_proxies that trusts the address a request comes from. */
    const TRUST_PEER = '*';

    /**
     * Characters that the system database collation (utf8mb4_unicode_ci on MySQL and MariaDB) compares
     * equal to plain letters, or ignores, but that have no Unicode compatibility decomposition.
     */
    const NAME_EQUIVALENTS = [
        "\u{0363}" => 'a',
        "\u{0364}" => 'e',
        "\u{0365}" => 'i',
        "\u{0366}" => 'o',
        "\u{0367}" => 'u',
        "\u{0368}" => 'c',
        "\u{0369}" => 'd',
        "\u{036A}" => 'h',
        "\u{036B}" => 'm',
        "\u{036C}" => 'r',
        "\u{036D}" => 't',
        "\u{036E}" => 'v',
        "\u{036F}" => 'x',
        "\u{0153}" => 'oe',
        "\u{018D}" => 'zw',
        "\u{01BE}" => 'ts',
        "\u{02A3}" => 'dz',
        "\u{02A6}" => 'ts',
        "\u{02AA}" => 'ls',
        "\u{02AB}" => 'lz',
        "\u{0640}" => '',
        "\u{06DE}" => '',
        "\u{FE73}" => '',
    ];

    /**
     * Numerals that the system database collation compares equal to digits, but that have no Unicode
     * compatibility decomposition: [first code point, last code point, value of the first].
     */
    const NUMERAL_RANGES = [
        [0x09F4, 0x09F7, 1],
        [0x0F2A, 0x0F32, 1],
        [0x0F33, 0x0F33, 0],
        [0x1369, 0x1371, 1],
        [0x17F0, 0x17F9, 0],
        [0x24EB, 0x24F4, 11],
        [0x24F5, 0x24FE, 1],
        [0x24FF, 0x24FF, 0],
        [0x2776, 0x277F, 1],
        [0x2780, 0x2789, 1],
        [0x278A, 0x2793, 1],
        [0x3007, 0x3007, 0],
        [0x3021, 0x3029, 1],
    ];

    /**
     * Runs a credential check within the login attempt limits.
     *
     * The check counts as failed when it returns false or throws UnauthorizedException or
     * UnauthorizedHttpException (rethrown after counting). Any other result counts as success. Other
     * exceptions are rethrown without counting.
     *
     * @param mixed         $account   The login name (email, username...). A list of parts (for example a
     *                                 service name and a user name) keeps separate credential stores apart.
     *                                 Null applies the per client address limit only.
     * @param callable      $check     Performs the credential check.
     * @param Request|null  $request   Defaults to the current request.
     * @param string[]      $scopes    Account counters the attempt counts in. Logins that accept only some of
     *                                 the accounts of a store use their own scope (see userScopes()), so a
     *                                 client that tries one login and then another is not counted twice for
     *                                 the account. Empty for a single counter.
     * @param callable|null $unmatched Called after a failed check; returns true when no account matched the
     *                                 login name, so no credential was verified. Such failures are taken off
     *                                 the client address count again once the same login name signs in
     *                                 successfully from that address.
     *
     * @return mixed What $check returned.
     * @throws TooManyRequestsException When a limit has been reached; $check is not called.
     */
    public static function attempt(
        $account,
        callable $check,
        ?Request $request = null,
        array $scopes = [],
        ?callable $unmatched = null
    ) {
        // The client address limit is checked before the login name is looked at.
        $counters = static::addressCounters($request);
        static::ensureAllowed($counters['limits']);
        $counters = static::accountCounters($counters, $account, $scopes);
        static::ensureAllowed(array_filter($counters['limits'], function ($limit) {
            return $limit['account'];
        }));

        try {
            $result = $check();
        } catch (UnauthorizedException|UnauthorizedHttpException $e) {
            static::recordFailure($counters, $unmatched);
            throw $e;
        }

        if (false === $result) {
            static::recordFailure($counters, $unmatched);
        } else {
            static::recordSuccess($counters);
        }

        return $result;
    }

    /**
     * Clears the failed attempts of an account for the client address, for example once a new password
     * has been set. The per client address counter is left as is.
     *
     * @param mixed        $account
     * @param Request|null $request
     */
    public static function clear($account, ?Request $request = null)
    {
        $counters = static::accountCounters(static::addressCounters($request), $account);
        foreach (array_merge($counters['accounts'], array_filter([$counters['unmatched']])) as $key) {
            RateLimiter::clear($key);
        }
    }

    /**
     * Account counter scopes for a check against the system user accounts.
     *
     * @param bool|null $admin True for a login that accepts admins only, false for one that accepts non-admin
     *                         users only, null for a check that accepts any account.
     *
     * @return string[]
     */
    public static function userScopes($admin = null)
    {
        if (null === $admin) {
            return [static::SCOPE_USER, static::SCOPE_ADMIN];
        }

        return [$admin ? static::SCOPE_ADMIN : static::SCOPE_USER];
    }

    /**
     * Login names and passwords are checked as text. Numbers are taken as their text; anything else (lists,
     * objects, booleans) is refused before any check or count.
     *
     * @param mixed  $value
     * @param string $name Name of the field, for the error message.
     *
     * @return string|null Null when $value is null.
     * @throws BadRequestException
     */
    public static function credential($value, $name)
    {
        if (null === $value || is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }

        throw new BadRequestException("Invalid value for $name.");
    }

    /**
     * @return int Failed attempts allowed per account and client address, 0 for no limit.
     */
    public static function maxAttempts()
    {
        return static::setting('max_attempts', static::DEFAULT_MAX_ATTEMPTS, 0);
    }

    /**
     * @return int Failed attempts allowed per client address, 0 for no limit.
     */
    public static function maxAttemptsPerIp()
    {
        return static::setting('max_attempts_per_ip', static::DEFAULT_MAX_ATTEMPTS_PER_IP, 0);
    }

    /**
     * @return int Window length in seconds.
     */
    public static function decaySeconds()
    {
        return static::setting('decay_seconds', static::DEFAULT_DECAY_SECONDS, 1);
    }

    /**
     * Normalizes a login name for counting, so that names the system database treats as the same account
     * share one counter. A list of parts is normalized part by part.
     *
     * The name is cut at the first byte that is not valid UTF-8, characters outside the Basic Multilingual
     * Plane are taken as one character, compatibility forms are decomposed (accents, full width and font
     * variants, ligatures), case is folded, digits of any script become ASCII digits, and marks, spaces and
     * format, control and other ignorable characters are dropped. This follows the utf8mb4_unicode_ci
     * comparison of MySQL and MariaDB for every character that compares equal to an ASCII letter or digit
     * or is ignored, and is otherwise on the broad side: different accounts can occasionally share a counter.
     *
     * @param mixed $account
     *
     * @return string
     */
    public static function normalizeAccount($account)
    {
        if (is_array($account)) {
            return json_encode(array_map([static::class, 'normalizeAccount'], array_values($account)));
        }
        if (!is_scalar($account)) {
            return '';
        }

        // The database ignores everything from the first byte that is not valid UTF-8 on. Login names are
        // at most 255 characters (1020 bytes), so nothing past the first 1 KB is needed to tell accounts apart.
        $name = preg_match(
            '/^(?:[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}' .
            '|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}' .
            '|\xF4[\x80-\x8F][\x80-\xBF]{2})*+/',
            substr((string)$account, 0, static::MAX_ACCOUNT_BYTES),
            $match
        ) ? $match[0] : '';
        // It also compares all characters outside the Basic Multilingual Plane as equal.
        $name = preg_replace('/[\x{10000}-\x{10FFFF}]/u', "\u{FFFD}", $name) ?? $name;
        // The combining ypogegrammeni is ignored too; drop it before case folding turns it into a letter.
        $name = str_replace("\u{0345}", '', static::decompose($name));
        $name = static::decompose(mb_convert_case($name, MB_CASE_FOLD, 'UTF-8'));
        $name = preg_replace_callback('/[^\x00-\x7F]/u', function ($char) {
            return static::foldCharacter($char[0]);
        }, $name) ?? $name;
        $name = preg_replace('/[\p{M}\p{Cc}\p{Cf}\p{DI}\p{Z}\s]+/u', '', $name) ?? $name;

        return mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * The client address used for the limits.
     *
     * This is the address Laravel resolves for the request (the connecting address unless the application
     * trusts proxies). If that address is listed in df.login_attempts.trusted_proxies, X-Forwarded-For is
     * read from right to left and the first address that is not listed is used. Without trusted proxies
     * X-Forwarded-For is ignored.
     * Ports and brackets on forwarded addresses (203.0.113.9:51234, [2001:db8::5]:443) are accepted; the
     * walk stops at anything else that is not an address.
     *
     * The entry '*' (or '**') trusts the address the request comes from, whatever it is, as Laravel's
     * TrustProxies does. The client address is then the right-most X-Forwarded-For address, the one the
     * proxy in front of DreamFactory received the request from. It has no effect when Laravel has already
     * taken the request address from a proxy header.
     *
     * @param Request|null $request Defaults to the current request.
     *
     * @return string
     */
    public static function clientIp(?Request $request = null)
    {
        $request = $request ?: static::currentRequest();
        $ip = $request ? static::plainAddress((string)$request->ip()) : null;
        if (null === $ip) {
            return 'unknown';
        }

        if (null === ($trusted = static::forwardingProxies($request, $ip))) {
            return $ip;
        }

        $forwarded = implode(',', $request->headers->all('X-Forwarded-For'));
        $hops = array_reverse(array_filter(array_map('trim', explode(',', $forwarded)), 'strlen'));
        foreach ($hops as $hop) {
            if (null === ($hop = static::plainAddress($hop))) {
                break;
            }
            $ip = $hop;
            if (!IpUtils::checkIp($hop, $trusted)) {
                break;
            }
        }

        return $ip;
    }

    /**
     * The network a client address is counted under: IPv4 addresses on their own, IPv6 addresses per /64
     * network (the usual smallest allocation to a site or device). IPv4-mapped IPv6 addresses count as IPv4.
     *
     * @param string $ip
     *
     * @return string
     */
    public static function clientNetwork($ip)
    {
        if (null === ($ip = static::plainAddress((string)$ip)) || false === strpos($ip, ':')) {
            return $ip ?? 'unknown';
        }

        return inet_ntop(substr(inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
    }

    /**
     * The trusted proxies to read X-Forwarded-For with, or null when the request address is not one of them.
     *
     * @param Request $request
     * @param string  $ip The request address as Laravel resolves it.
     *
     * @return string[]|null
     */
    protected static function forwardingProxies(Request $request, $ip)
    {
        $trusted = static::trustedProxies();
        if (in_array(static::TRUST_PEER, $trusted, true)) {
            $trusted = array_values(array_diff($trusted, [static::TRUST_PEER]));
            if ($ip === static::plainAddress((string)$request->server->get('REMOTE_ADDR'))) {
                $trusted[] = $ip;
            }
        }

        return (!empty($trusted) && IpUtils::checkIp($ip, $trusted)) ? $trusted : null;
    }

    /**
     * Entries of df.login_attempts.trusted_proxies. '*' and '**' (as in Laravel's TrustProxies) both trust the
     * address a request comes from. Entries that are not '*', '**', an IP address or a CIDR range, such as
     * host names, are left out, with a warning in the log at most once an hour.
     *
     * @return string[] Addresses and CIDR ranges, and '*' when listed.
     */
    public static function trustedProxies()
    {
        $value = config('df.login_attempts.trusted_proxies', '');
        $list = is_array($value) ? $value : explode(',', (string)$value);
        $list = array_values(array_filter(array_map('trim', $list), 'strlen'));

        $trusted = [];
        $ignored = [];
        foreach ($list as $entry) {
            if ('*' === $entry || '**' === $entry) {
                $trusted[] = static::TRUST_PEER;
            } elseif (static::isAddressOrRange($entry)) {
                $trusted[] = $entry;
            } else {
                $ignored[] = $entry;
            }
        }

        if (!empty($ignored)) {
            // Reported at most once an hour for the same entries.
            $key = static::IGNORED_PROXIES_KEY_PREFIX . sha1(implode(',', $ignored));
            if (!RateLimiter::tooManyAttempts($key, 1)) {
                RateLimiter::hit($key, 3600);
                Log::warning('DF_LOGIN_TRUSTED_PROXIES entries that are not an IP address or CIDR range are ' .
                    'ignored: ' . implode(', ', $ignored) . '. List the proxy addresses, or use * to trust the ' .
                    'address requests come from.');
            }
        }

        return array_values(array_unique($trusted));
    }

    /**
     * @param string $entry
     *
     * @return bool Whether $entry is an IP address or a CIDR range.
     */
    protected static function isAddressOrRange($entry)
    {
        $parts = explode('/', $entry, 2);
        if (false === filter_var($parts[0], FILTER_VALIDATE_IP)) {
            return false;
        }

        return !isset($parts[1]) ||
            (ctype_digit($parts[1]) && (int)$parts[1] <= (str_contains($parts[0], ':') ? 128 : 32));
    }

    /**
     * The client address counter that applies to an attempt.
     *
     * @param Request|null $request
     *
     * @return array [
     *   'limits'    => list of ['key', 'max', 'account' => bool] checked before and hit after a failed check,
     *   'accounts'  => account counter keys in every scope, cleared on success,
     *   'ip'        => client address counter key or null,
     *   'unmatched' => key counting failures where no account matched the name, or null,
     *   'network'   => client network,
     *   'forwarded' => whether the request comes straight from a peer that is not a trusted proxy and
     *                  carries X-Forwarded-For
     * ]
     */
    protected static function addressCounters(?Request $request = null)
    {
        $request = $request ?: static::currentRequest();
        $network = static::clientNetwork(static::clientIp($request));
        $peer = $request ? static::plainAddress((string)$request->ip()) : null;
        $counters = [
            'limits'    => [],
            'accounts'  => [],
            'ip'        => null,
            'unmatched' => null,
            'network'   => $network,
            'forwarded' => null !== $peer && $request->headers->has('X-Forwarded-For') &&
                $peer === static::plainAddress((string)$request->server->get('REMOTE_ADDR')) &&
                null === static::forwardingProxies($request, $peer),
        ];

        $maxPerIp = static::maxAttemptsPerIp();
        if ($maxPerIp > 0) {
            $counters['ip'] = static::IP_KEY_PREFIX . sha1($network);
            $counters['limits'][] = ['key' => $counters['ip'], 'max' => $maxPerIp, 'account' => false];
        }

        return $counters;
    }

    /**
     * Adds the account counters that apply to an attempt.
     *
     * @param array    $counters From addressCounters().
     * @param mixed    $account
     * @param string[] $scopes
     *
     * @return array $counters with the account counters.
     */
    protected static function accountCounters(array $counters, $account, array $scopes = [])
    {
        if (null === $account) {
            return $counters;
        }

        $network = $counters['network'];
        $max = static::maxAttempts();
        if ($max > 0) {
            $name = static::normalizeAccount($account);
            $scopes = empty($scopes) ? [''] : array_values(array_unique($scopes));
            // A success clears the account in every scope; a failure counts in the scopes of the check.
            foreach (array_unique(array_merge($scopes, [''], static::userScopes())) as $scope) {
                $key = static::ACCOUNT_KEY_PREFIX . sha1($scope . '|' . $name . '|' . $network);
                $counters['accounts'][] = $key;
                if (in_array($scope, $scopes, true)) {
                    $counters['limits'][] = ['key' => $key, 'max' => $max, 'account' => true];
                }
            }
        } else {
            // Without an account limit the name is not folded; the name as given is enough to take back
            // failures where no account matched.
            $name = (string)json_encode($account, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        }
        if ($counters['ip']) {
            $counters['unmatched'] = static::UNMATCHED_KEY_PREFIX . sha1($name . '|' . $network);
        }

        return $counters;
    }

    /**
     * @param array $limits Limits from addressCounters() or accountCounters().
     *
     * @throws TooManyRequestsException
     */
    protected static function ensureAllowed(array $limits)
    {
        $limited = false;
        $wait = 0;
        foreach ($limits as $counter) {
            if (RateLimiter::tooManyAttempts($counter['key'], $counter['max'])) {
                $limited = true;
                $wait = max($wait, RateLimiter::availableIn($counter['key']));
            }
        }

        if ($limited) {
            $wait = max(1, $wait);
            throw (new TooManyRequestsException("Too many failed attempts. Please try again in {$wait} seconds."))
                ->setHeaders(['Retry-After' => (string)$wait]);
        }
    }

    /**
     * @param array         $counters
     * @param callable|null $unmatched
     */
    protected static function recordFailure(array $counters, ?callable $unmatched = null)
    {
        $decay = static::decaySeconds();
        foreach ($counters['limits'] as $counter) {
            if (RateLimiter::hit($counter['key'], $decay) === $counter['max']) {
                $message = 'Login attempt limit reached ' .
                    ($counter['account'] ? 'for an account' : 'for all accounts') . ' from client address ' .
                    $counters['network'] . '; further attempts are refused for up to ' . $decay . ' seconds.';
                if (!$counter['account'] && $counters['forwarded']) {
                    $message .= ' Requests from this address carry X-Forwarded-For. If it is a proxy or load ' .
                        'balancer, list it in DF_LOGIN_TRUSTED_PROXIES so that its clients are counted separately.';
                }
                Log::warning($message);
            }
        }

        if ($counters['unmatched'] && $unmatched && $unmatched()) {
            RateLimiter::hit($counters['unmatched'], $decay);
        }
    }

    /**
     * @param array $counters
     */
    protected static function recordSuccess(array $counters)
    {
        foreach ($counters['accounts'] as $key) {
            if (RateLimiter::attempts($key) > 0) {
                RateLimiter::clear($key);
            }
        }

        // Failures of this login name that matched no account (for example trying the user login before the
        // admin login) are taken off the client address count.
        if ($counters['unmatched'] && ($refund = (int)RateLimiter::attempts($counters['unmatched'])) > 0) {
            RateLimiter::clear($counters['unmatched']);
            if ($counters['ip'] && ($hits = (int)RateLimiter::attempts($counters['ip'])) > 0) {
                $left = RateLimiter::decrement($counters['ip'], static::decaySeconds(), min($refund, $hits));
                if ($left < 0) {
                    // The window ended in between; do not carry a credit into the next one.
                    RateLimiter::clear($counters['ip']);
                }
            }
        }
    }

    /**
     * @param string $char One character, not ASCII.
     *
     * @return string
     */
    protected static function foldCharacter($char)
    {
        if (isset(static::NAME_EQUIVALENTS[$char])) {
            return static::NAME_EQUIVALENTS[$char];
        }

        $code = mb_ord($char, 'UTF-8');
        if (1 === preg_match('/^\p{Nd}$/u', $char)) {
            // Decimal digits come in runs of ten, from zero to nine.
            $offset = 0;
            while (1 === preg_match('/^\p{Nd}$/u', (string)mb_chr($code - $offset - 1, 'UTF-8'))) {
                $offset++;
            }

            return (string)($offset % 10);
        }
        foreach (static::NUMERAL_RANGES as [$first, $last, $value]) {
            if ($code >= $first && $code <= $last) {
                return (string)($value + $code - $first);
            }
        }

        return $char;
    }

    /**
     * @param string $value Valid UTF-8.
     *
     * @return string Compatibility decomposition (NFKD) of $value.
     */
    protected static function decompose($value)
    {
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($value, \Normalizer::FORM_KD);
            if (is_string($decomposed)) {
                return $decomposed;
            }
        }

        return $value;
    }

    /**
     * @param string $value
     *
     * @return string|null The IP address in $value, without port or brackets, IPv4-mapped IPv6 addresses as
     *                     IPv4; null when $value is not an address.
     */
    protected static function plainAddress($value)
    {
        $value = trim($value, " \t\"");
        if (1 === preg_match('/^\[([^\]]+)\](?::\d+)?$/', $value, $match) ||
            1 === preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $value, $match)) {
            $value = $match[1];
        }
        if (false === filter_var($value, FILTER_VALIDATE_IP)) {
            return null;
        }
        if (false !== strpos($value, ':')) {
            $packed = inet_pton($value);
            if (0 === strncmp($packed, str_repeat("\0", 10) . "\xff\xff", 12)) {
                return inet_ntop(substr($packed, 12));
            }
        }

        return $value;
    }

    /**
     * @param string $name
     * @param int    $default
     * @param int    $min
     *
     * @return int The setting, or the default when it is missing, not a whole number or below $min.
     */
    protected static function setting($name, $default, $min)
    {
        $value = config('df.login_attempts.' . $name);
        if (is_string($value)) {
            $value = trim($value);
            $value = ctype_digit($value) ? (int)$value : null;
        }

        return (is_int($value) && $value >= $min) ? $value : $default;
    }

    /**
     * @return Request|null
     */
    protected static function currentRequest()
    {
        try {
            $app = app();

            return $app->bound('request') ? $app->make('request') : null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
