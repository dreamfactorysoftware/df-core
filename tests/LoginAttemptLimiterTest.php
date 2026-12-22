<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Utility\LoginAttemptLimiter;
use DreamFactory\Core\Utility\ResponseFactory;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Login attempt limits: failed credential checks are counted per account and client address and per client
 * address; once a limit is reached further attempts get 429 with Retry-After without running the check.
 *
 * Runs on a bare container (config, array cache, log and request), no application boot.
 */
class LoginAttemptLimiterTest extends TestCase
{
    const IP_A = '203.0.113.10';
    const IP_B = '198.51.100.20';

    /** Default per client address limit. */
    const PER_IP = LoginAttemptLimiter::DEFAULT_MAX_ATTEMPTS_PER_IP;

    /** @var ArrayStore */
    private $store;

    /** @var array list of [level, message] written to the log */
    private $logged;

    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        Carbon::setTestNow(Carbon::create(2026, 1, 1, 12));
        $this->boot([]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Facade::clearResolvedInstances();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function boot(array $settings, string $ip = self::IP_A, array $server = []): void
    {
        $this->logged = [];
        $logged = &$this->logged;
        $this->store = $this->store ?: new ArrayStore();

        $container = new Container();
        Container::setInstance($container);
        $container->instance('config', new Repository(['df' => ['login_attempts' => $settings]]));
        $container->instance(RateLimiter::class, new RateLimiter(new CacheRepository($this->store)));
        $container->instance('request', $this->request($ip, $server));
        $container->instance('log', new class($logged) extends AbstractLogger {
            private $entries;

            public function __construct(array &$entries)
            {
                $this->entries = &$entries;
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->entries[] = [$level, (string)$message];
            }
        });
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);
    }

    private function request(string $ip, array $server = []): Request
    {
        return Request::create('/api/v2/user/session', 'POST', [], [], [], array_merge(['REMOTE_ADDR' => $ip], $server));
    }

    /** Switches the current request to another client address, keeping the counters. */
    private function from(string $ip, array $settings = []): void
    {
        $this->boot($settings, $ip);
    }

    /**
     * @return array [result: 'ok'|'failed'|'refused', checked: bool, exception]
     */
    private function login($account, bool $valid = false, $check = null): array
    {
        $checked = false;
        try {
            $result = LoginAttemptLimiter::attempt($account, function () use (&$checked, $valid, $check) {
                $checked = true;

                return $check ? $check() : $valid;
            });

            return [false === $result ? 'failed' : 'ok', $checked, null];
        } catch (TooManyRequestsException $e) {
            return ['refused', $checked, $e];
        }
    }

    /**
     * A login as the admin login and the user login do it: scoped, and a failure for an account that the
     * login does not accept (no account matched) reports itself as unmatched.
     *
     * @return string 'ok'|'failed'|'refused'
     */
    private function scopedLogin($account, bool $admin, bool $valid, bool $matched = true): string
    {
        try {
            $result = LoginAttemptLimiter::attempt(
                $account,
                function () use ($valid) {
                    return $valid;
                },
                null,
                LoginAttemptLimiter::userScopes($admin),
                function () use ($matched) {
                    return !$matched;
                }
            );

            return false === $result ? 'failed' : 'ok';
        } catch (TooManyRequestsException $e) {
            return 'refused';
        }
    }

    /**
     * The admin UI login: user login first, then the admin login when that fails.
     *
     * @return string[] results of the user login and, when it failed, the admin login
     */
    private function uiAdminLogin($account, bool $valid): array
    {
        // An admin never matches the user login.
        $user = $this->scopedLogin($account, false, false, false);
        if ('ok' === $user) {
            return [$user];
        }

        return [$user, $this->scopedLogin($account, true, $valid)];
    }

    private function failTimes($account, int $times): void
    {
        for ($i = 1; $i <= $times; $i++) {
            [$result, $checked] = $this->login($account);
            $this->assertSame('failed', $result, "failed attempt $i");
            $this->assertTrue($checked, "failed attempt $i ran the check");
        }
    }

    public function testDefaults(): void
    {
        $this->assertSame(5, LoginAttemptLimiter::maxAttempts());
        $this->assertSame(100, LoginAttemptLimiter::maxAttemptsPerIp());
        $this->assertSame(60, LoginAttemptLimiter::decaySeconds());
        $this->assertSame([], LoginAttemptLimiter::trustedProxies());
    }

    public function testAccountIsRefusedAfterTheLimitWithoutRunningTheCheck(): void
    {
        $this->failTimes('alice@example.com', 5);

        [$result, $checked, $e] = $this->login('alice@example.com', true);
        $this->assertSame('refused', $result);
        $this->assertFalse($checked, 'the credential is not checked once the limit is reached');
        $this->assertSame(429, $e->getStatusCode());
        $this->assertSame(['Retry-After' => '60'], $e->getHeaders());
        $this->assertSame('Too many failed attempts. Please try again in 60 seconds.', $e->getMessage());
        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0][0]);
        $this->assertStringContainsString(self::IP_A, $this->logged[0][1]);
        $this->assertStringNotContainsString('alice', $this->logged[0][1]);
    }

    public function testRetryAfterCountsDown(): void
    {
        $this->failTimes('alice@example.com', 5);
        Carbon::setTestNow(Carbon::now()->addSeconds(45));

        [, , $e] = $this->login('alice@example.com');
        $this->assertSame(['Retry-After' => '15'], $e->getHeaders());
    }

    public function testAccountCanSignInAgainAfterTheWindow(): void
    {
        $this->failTimes('alice@example.com', 5);
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);

        Carbon::setTestNow(Carbon::now()->addSeconds(61));
        $this->assertSame(['ok', true, null], $this->login('alice@example.com', true));
    }

    public function testSuccessClearsTheAccountCounter(): void
    {
        $this->failTimes('alice@example.com', 4);
        $this->assertSame('ok', $this->login('alice@example.com', true)[0]);
        $this->failTimes('alice@example.com', 5);
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);
    }

    public function testSuccessfulLoginsAreNeverCounted(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->assertSame(['ok', true, null], $this->login('integration@example.com', true));
        }
        $this->assertSame([], $this->store->all());
    }

    public function testAccountNameIsTrimmedAndCaseInsensitive(): void
    {
        $this->failTimes('Alice@Example.com', 2);
        $this->failTimes(' alice@example.COM ', 3);
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);
        $this->assertSame('alice@example.com', LoginAttemptLimiter::normalizeAccount("  ALICE@example.com\t"));
    }

    public function testOtherAccountsAndClientAddressesAreNotAffected(): void
    {
        $this->failTimes('alice@example.com', 5);
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);

        $this->assertSame(['ok', true, null], $this->login('bob@example.com', true));

        $this->from(self::IP_B);
        $this->assertSame(['ok', true, null], $this->login('alice@example.com', true));
    }

    public function testClientAddressIsRefusedAfterFailuresAcrossAccounts(): void
    {
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->failTimes("user$i@example.com", 1);
        }

        [$result, $checked, $e] = $this->login('someone-else@example.com', true);
        $this->assertSame('refused', $result);
        $this->assertFalse($checked);
        $this->assertSame(429, $e->getStatusCode());

        $this->from(self::IP_B);
        $this->assertSame(['ok', true, null], $this->login('someone-else@example.com', true));
    }

    public function testSuccessDoesNotClearTheClientAddressCounter(): void
    {
        for ($i = 1; $i < self::PER_IP; $i++) {
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertSame('ok', $this->login('mine@example.com', true)[0]);
        $this->failTimes('user' . self::PER_IP . '@example.com', 1);
        $this->assertSame('refused', $this->login('mine@example.com', true)[0]);
    }

    public function testAccountPartsKeepCredentialStoresApart(): void
    {
        $this->failTimes(['ldap', 'alice'], 5);
        $this->assertSame('refused', $this->login(['LDAP', ' Alice '], true)[0]);
        $this->assertSame('ok', $this->login('alice', true)[0]);
        $this->assertSame('ok', $this->login(['other-ldap', 'alice'], true)[0]);
    }

    public function testNullAccountUsesTheClientAddressLimitOnly(): void
    {
        $this->failTimes(null, self::PER_IP - 1);
        $this->assertSame('ok', $this->login(null, true)[0]);
        $this->failTimes(null, 1);
        $this->assertSame('refused', $this->login(null, true)[0]);
    }

    public function testUnauthorizedExceptionsCountAndAreRethrown(): void
    {
        foreach ([new UnauthorizedException('no'), new UnauthorizedHttpException('Basic', 'no')] as $i => $thrown) {
            $this->boot([], $i ? self::IP_B : self::IP_A);
            for ($n = 0; $n < 5; $n++) {
                try {
                    LoginAttemptLimiter::attempt('alice@example.com', function () use ($thrown) {
                        throw $thrown;
                    });
                    $this->fail('expected the exception to be rethrown');
                } catch (\Exception $e) {
                    $this->assertSame($thrown, $e);
                }
            }
            $this->assertSame('refused', $this->login('alice@example.com', true)[0]);
        }
    }

    public function testOtherExceptionsAndNonBooleanResultsDoNotCount(): void
    {
        for ($i = 0; $i < 10; $i++) {
            try {
                LoginAttemptLimiter::attempt('alice@example.com', function () {
                    throw new BadRequestException('missing password');
                });
            } catch (BadRequestException $e) {
            }
            $this->assertSame('ok', $this->login('alice@example.com', false, function () {
                return null;
            })[0]);
        }
        $this->assertSame([], $this->store->all());
    }

    public function testSettingsAreReadFromConfigStrings(): void
    {
        $this->boot(['max_attempts' => '2', 'max_attempts_per_ip' => ' 3 ', 'decay_seconds' => '10']);
        $this->assertSame(2, LoginAttemptLimiter::maxAttempts());
        $this->assertSame(3, LoginAttemptLimiter::maxAttemptsPerIp());
        $this->assertSame(10, LoginAttemptLimiter::decaySeconds());

        $this->failTimes('alice@example.com', 2);
        [, , $e] = $this->login('alice@example.com');
        $this->assertSame(['Retry-After' => '10'], $e->getHeaders());
    }

    public function testInvalidSettingsFallBackToDefaults(): void
    {
        $this->boot(['max_attempts' => 'five', 'max_attempts_per_ip' => '-1', 'decay_seconds' => '0']);
        $this->assertSame(5, LoginAttemptLimiter::maxAttempts());
        $this->assertSame(self::PER_IP, LoginAttemptLimiter::maxAttemptsPerIp());
        $this->assertSame(60, LoginAttemptLimiter::decaySeconds());

        $this->boot(['max_attempts' => '', 'max_attempts_per_ip' => null, 'decay_seconds' => '1.5']);
        $this->assertSame(5, LoginAttemptLimiter::maxAttempts());
        $this->assertSame(self::PER_IP, LoginAttemptLimiter::maxAttemptsPerIp());
        $this->assertSame(60, LoginAttemptLimiter::decaySeconds());
    }

    public function testZeroTurnsALimitOff(): void
    {
        $this->boot(['max_attempts' => '0']);
        $this->failTimes('alice@example.com', self::PER_IP - 1);
        $this->assertSame('ok', $this->login('alice@example.com', true)[0]);
        $this->failTimes('alice@example.com', 1);
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);

        $this->boot(['max_attempts' => 0, 'max_attempts_per_ip' => '0'], self::IP_B);
        $this->failTimes('alice@example.com', 100);
        $this->assertSame('ok', $this->login('alice@example.com', true)[0]);
    }

    public function testCacheKeysDoNotContainTheLoginName(): void
    {
        $this->failTimes('alice@example.com', 1);
        $keys = implode(' ', array_keys($this->store->all()));
        $this->assertStringNotContainsString('alice', $keys);
        $this->assertStringNotContainsString(self::IP_A, $keys);
    }

    public function testClearResetsTheAccountCounterOnly(): void
    {
        $this->failTimes('alice@example.com', 5);
        LoginAttemptLimiter::clear('Alice@example.com');
        $this->assertSame('ok', $this->login('alice@example.com', true)[0]);

        for ($i = 1; $i <= self::PER_IP - 5; $i++) {
            $this->failTimes("user$i@example.com", 1);
        }
        LoginAttemptLimiter::clear('user1@example.com');
        $this->assertSame('refused', $this->login('user1@example.com', true)[0]);
    }

    public function testForwardedForIsIgnoredWithoutTrustedProxies(): void
    {
        $this->boot([], self::IP_A, ['HTTP_X_FORWARDED_FOR' => '192.0.2.1']);
        $this->assertSame(self::IP_A, LoginAttemptLimiter::clientIp());

        // Every X-Forwarded-For value from this address counts in the same counter.
        for ($i = 1; $i <= 5; $i++) {
            $this->boot([], self::IP_A, ['HTTP_X_FORWARDED_FOR' => "192.0.2.$i"]);
            $this->failTimes('alice@example.com', 1);
        }
        $this->boot([], self::IP_A, ['HTTP_X_FORWARDED_FOR' => '192.0.2.99']);
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);
    }

    public function testForwardedForIsReadFromTrustedProxies(): void
    {
        $settings = ['trusted_proxies' => '10.0.0.0/8, 172.18.0.1'];

        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '198.51.100.7']);
        $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());

        // Right-most address that is not a trusted proxy.
        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.1, 198.51.100.7, 10.1.2.3']);
        $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());

        // A malformed hop stops the walk at the last good address.
        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '198.51.100.7, not-an-ip, 10.1.2.3']);
        $this->assertSame('10.1.2.3', LoginAttemptLimiter::clientIp());

        // No X-Forwarded-For: the proxy address.
        $this->boot($settings, '172.18.0.1');
        $this->assertSame('172.18.0.1', LoginAttemptLimiter::clientIp());

        // Requests that do not come from a trusted proxy keep their own address.
        $this->boot($settings, self::IP_A, ['HTTP_X_FORWARDED_FOR' => '198.51.100.7']);
        $this->assertSame(self::IP_A, LoginAttemptLimiter::clientIp());

        // IPv6
        $this->boot(['trusted_proxies' => 'fd00::/8'], 'fd00::1', ['HTTP_X_FORWARDED_FOR' => '2001:db8::5']);
        $this->assertSame('2001:db8::5', LoginAttemptLimiter::clientIp());
    }

    public function testClientsBehindATrustedProxyAreCountedSeparately(): void
    {
        $settings = ['trusted_proxies' => '172.18.0.1'];
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.1']);
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertSame('refused', $this->login('other@example.com', true)[0]);

        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.2']);
        $this->assertSame('ok', $this->login('other@example.com', true)[0]);
    }

    public function testErrorResponseCarriesRetryAfter(): void
    {
        $this->failTimes('alice@example.com', 5);
        [, , $e] = $this->login('alice@example.com');

        $response = ResponseFactory::exceptionToServiceResponse($e);
        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame(['Retry-After' => '60'], $response->getHeaders());
        $this->assertSame(429, $response->getContent()['error']['code']);

        $this->assertSame([], ResponseFactory::exceptionToServiceResponse(new BadRequestException('x'))->getHeaders());
    }

    public function testAccountNameVariantsShareACounter(): void
    {
        $this->failTimes('rva1@example.com', 5);

        $variants = [
            'RVA1@EXAMPLE.COM',
            " rva1@example.com\t",
            "rva1@example.com\u{00A0}",
            "rv\u{00E1}1@example.com",        // precomposed accent
            "\u{0155}va1@example.com",        // r with acute
            "rva\u{0301}1@example.com",       // combining accent
            "rva1@example.com\u{200B}",       // zero width space
            "r\u{00AD}va1@example.com",       // soft hyphen
            "\u{FF52}\u{FF56}\u{FF41}1@example.com", // full width
            "rva\u{0661}@example.com",        // Arabic-Indic digit one
            "rva\u{2780}@example.com",        // circled digit one
            "rv\u{0363}1@example.com",        // combining small letter a
            "rva1@example.com\xFF",           // cut at the first byte that is not UTF-8
            "rva1@example.com\xFFanything",
            "rva1@exa\u{0640}mple.com",       // tatweel
        ];
        foreach ($variants as $variant) {
            [$result, $checked] = $this->login($variant, true);
            $this->assertSame('refused', $result, json_encode(bin2hex($variant)));
            $this->assertFalse($checked);
        }

        $this->assertSame(
            LoginAttemptLimiter::normalizeAccount('strasse@example.com'),
            LoginAttemptLimiter::normalizeAccount("STRA\u{00DF}E@example.com")
        );
        $this->assertSame(
            LoginAttemptLimiter::normalizeAccount('coeur@example.com'),
            LoginAttemptLimiter::normalizeAccount("C\u{0152}UR@example.com")
        );
        // Characters outside the Basic Multilingual Plane compare as one character.
        $this->assertSame(
            LoginAttemptLimiter::normalizeAccount("a\u{1F600}@example.com"),
            LoginAttemptLimiter::normalizeAccount("a\u{1F601}@example.com")
        );
    }

    public function testDifferentNamesKeepTheirOwnCounters(): void
    {
        $pairs = [
            ['alice@example.com', 'alicf@example.com'],
            ['bob1@example.com', 'bob2@example.com'],
            ['ivan@example.com', "\u{0438}\u{0432}\u{0430}\u{043D}@example.com"],
            ["\u{65E5}\u{672C}@example.com", "\u{4E2D}\u{56FD}@example.com"],
            ["\u{00F8}le@example.com", 'ole@example.com'],
            ['a.b@example.com', 'ab@example.com'],
        ];
        foreach ($pairs as [$one, $other]) {
            $this->assertNotSame(
                LoginAttemptLimiter::normalizeAccount($one),
                LoginAttemptLimiter::normalizeAccount($other),
                "$one / $other"
            );
        }

        $this->failTimes('alice@example.com', 5);
        $this->assertSame('ok', $this->login('alicf@example.com', true)[0]);
    }

    public function testCredentialsMustBeText(): void
    {
        $this->assertSame('pa55word-text', LoginAttemptLimiter::credential('pa55word-text', 'password'));
        $this->assertNull(LoginAttemptLimiter::credential(null, 'password'));
        $this->assertSame('12345678', LoginAttemptLimiter::credential(12345678, 'password'));
        $this->assertSame('1.5', LoginAttemptLimiter::credential(1.5, 'password'));

        foreach ([['alice@example.com'], ['alice@example.com', 'x'], [], true, false, new \stdClass()] as $value) {
            try {
                LoginAttemptLimiter::credential($value, 'email');
                $this->fail('expected a bad request for ' . json_encode($value));
            } catch (BadRequestException $e) {
                $this->assertSame('Invalid value for email.', $e->getMessage());
            }
        }
    }

    public function testAdminAndUserLoginsHaveTheirOwnAccountCounters(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('failed', $this->scopedLogin('admin@example.com', false, false, false));
        }
        $this->assertSame('refused', $this->scopedLogin('admin@example.com', false, true));
        // The admin login is not affected by failures of the user login.
        $this->assertSame('ok', $this->scopedLogin('admin@example.com', true, true));

        // Checks that accept any account (HTTP Basic auth, current password) count in both scopes.
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('failed', $this->scopedLogin('carol@example.com', true, false));
        }
        $any = LoginAttemptLimiter::attempt('dave@example.com', function () {
            return true;
        }, null, LoginAttemptLimiter::userScopes());
        $this->assertTrue($any);
        try {
            LoginAttemptLimiter::attempt('carol@example.com', function () {
                return true;
            }, null, LoginAttemptLimiter::userScopes());
            $this->fail('a limit in either scope applies to checks that accept any account');
        } catch (TooManyRequestsException $e) {
        }
        $this->assertSame('ok', $this->scopedLogin('carol@example.com', false, true));
    }

    public function testSuccessClearsTheAccountInEveryScope(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->scopedLogin('admin@example.com', false, false, false);
            $this->scopedLogin('admin@example.com', true, false);
        }
        $this->assertSame('ok', $this->scopedLogin('admin@example.com', true, true));
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame('failed', $this->scopedLogin('admin@example.com', false, false, false));
        }
        $this->assertSame('failed', $this->scopedLogin('admin@example.com', false, false, false));
        $this->assertSame('refused', $this->scopedLogin('admin@example.com', false, false, false));
    }

    public function testAdminLoginThroughTheUserLoginFirstAllowsFiveTypos(): void
    {
        // Two typos, then the right password.
        $this->assertSame(['failed', 'failed'], $this->uiAdminLogin('admin@example.com', false));
        $this->assertSame(['failed', 'failed'], $this->uiAdminLogin('admin@example.com', false));
        $this->assertSame(['failed', 'ok'], $this->uiAdminLogin('admin@example.com', true));

        // Five typos, then both logins are refused, so the client sees the limit.
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(['failed', 'failed'], $this->uiAdminLogin('admin@example.com', false));
        }
        $this->assertSame(['refused', 'refused'], $this->uiAdminLogin('admin@example.com', true));
    }

    public function testSuccessfulAdminLoginsThroughTheUserLoginFirstAreNeverRefused(): void
    {
        for ($i = 1; $i <= 100; $i++) {
            $this->assertSame(['failed', 'ok'], $this->uiAdminLogin('admin@example.com', true), "login $i");
        }
        // The client address budget is untouched: other accounts still sign in one failure short of the limit.
        for ($i = 1; $i < self::PER_IP; $i++) {
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertSame('ok', $this->login('bob@example.com', true)[0]);
    }

    public function testOnlyUnmatchedFailuresOfTheSameNameAreTakenBack(): void
    {
        // Wrong passwords that were checked stay counted for the client address.
        for ($i = 1; $i <= 4; $i++) {
            $this->assertSame('failed', $this->scopedLogin('admin@example.com', true, false));
        }
        $this->assertSame('ok', $this->scopedLogin('admin@example.com', true, true));
        // Unmatched failures of other names stay counted too.
        for ($i = 1; $i <= self::PER_IP - 5; $i++) {
            $this->assertSame('failed', $this->scopedLogin("nobody$i@example.com", false, false, false));
        }
        $this->assertSame('ok', $this->scopedLogin('admin@example.com', true, true));
        $this->assertSame('failed', $this->scopedLogin('other@example.com', false, false, false));
        $this->assertSame('refused', $this->scopedLogin('admin@example.com', true, true));
    }

    public function testTakingBackNeverCarriesCreditIntoTheNextWindow(): void
    {
        $this->assertSame('failed', $this->scopedLogin('admin@example.com', false, false, false));
        $this->assertSame('failed', $this->scopedLogin('admin@example.com', false, false, false));
        // The client address window ends; the unmatched count of the name is still there.
        foreach (array_keys($this->store->all()) as $key) {
            if (str_starts_with($key, LoginAttemptLimiter::IP_KEY_PREFIX)) {
                $this->store->forget($key);
            }
        }
        $this->assertSame('ok', $this->scopedLogin('admin@example.com', true, true));
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertSame('refused', $this->login('bob@example.com', true)[0]);
    }

    public function testIpv6ClientsAreCountedPerNetwork(): void
    {
        $this->assertSame('2001:db8:77:1::/64', LoginAttemptLimiter::clientNetwork('2001:db8:77:1::5'));
        $this->assertSame('2001:db8:77:1::/64', LoginAttemptLimiter::clientNetwork('2001:DB8:77:1:ffff:1:2:3'));
        $this->assertSame('2001:db8:77:2::/64', LoginAttemptLimiter::clientNetwork('2001:db8:77:2::5'));
        $this->assertSame('192.0.2.7', LoginAttemptLimiter::clientNetwork('::ffff:192.0.2.7'));
        $this->assertSame('192.0.2.7', LoginAttemptLimiter::clientNetwork('192.0.2.7'));
        $this->assertSame('unknown', LoginAttemptLimiter::clientNetwork('not-an-address'));

        // Every address in the same /64 counts in the same counter.
        for ($i = 1; $i <= 5; $i++) {
            $this->from("2001:db8:77:1::$i");
            $this->failTimes('alice@example.com', 1);
        }
        $this->from('2001:db8:77:1:abcd::99');
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);

        // Another /64 is not affected.
        $this->from('2001:db8:77:2::1');
        $this->assertSame('ok', $this->login('alice@example.com', true)[0]);

        // IPv4-mapped addresses count as the IPv4 address.
        $this->from('::ffff:' . self::IP_B);
        $this->failTimes('bob@example.com', 5);
        $this->from(self::IP_B);
        $this->assertSame('refused', $this->login('bob@example.com', true)[0]);
    }

    public function testForwardedAddressesWithPortsAreRead(): void
    {
        $settings = ['trusted_proxies' => '10.0.0.0/8'];
        $cases = [
            '203.0.113.9:51234'                    => '203.0.113.9',
            '[2001:db8::5]:443'                    => '2001:db8::5',
            '[2001:db8::6]'                        => '2001:db8::6',
            '192.0.2.1, 203.0.113.9:51234'         => '203.0.113.9',
            '198.51.100.7, 10.1.2.3:8080'          => '198.51.100.7',
            '"203.0.113.10"'                       => '203.0.113.10',
            '::ffff:203.0.113.11'                  => '203.0.113.11',
            '198.51.100.7, unknown, 10.1.2.3'      => '10.1.2.3',
            '198.51.100.7, 203.0.113.9:port'       => '10.1.2.3',
        ];
        foreach ($cases as $forwarded => $expected) {
            $this->boot($settings, '10.1.2.3', ['HTTP_X_FORWARDED_FOR' => $forwarded]);
            $this->assertSame($expected, LoginAttemptLimiter::clientIp(), $forwarded);
        }

        // An IPv4-mapped proxy address matches an IPv4 range.
        $this->boot($settings, '::ffff:10.1.2.3', ['HTTP_X_FORWARDED_FOR' => '203.0.113.9']);
        $this->assertSame('203.0.113.9', LoginAttemptLimiter::clientIp());
    }

    public function testSharedAddressHintIsLogged(): void
    {
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->boot([], '10.0.0.2', ['HTTP_X_FORWARDED_FOR' => '192.0.2.' . $i]);
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('for all accounts from client address 10.0.0.2', $this->logged[0][1]);
        $this->assertStringContainsString('DF_LOGIN_TRUSTED_PROXIES', $this->logged[0][1]);

        // No hint without X-Forwarded-For.
        $this->store = null;
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->boot([], '10.0.0.3');
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertCount(1, $this->logged);
        $this->assertStringNotContainsString('DF_LOGIN_TRUSTED_PROXIES', $this->logged[0][1]);
    }

    public function testClientAddressLimitIsCheckedBeforeTheNameIsFolded(): void
    {
        $this->boot(['max_attempts_per_ip' => 3]);
        CountingLoginAttemptLimiter::$folded = 0;
        for ($i = 1; $i <= 3; $i++) {
            $this->assertFalse(CountingLoginAttemptLimiter::attempt("user$i@example.com", fn () => false));
        }
        $this->assertSame(3, CountingLoginAttemptLimiter::$folded);

        $checked = false;
        try {
            CountingLoginAttemptLimiter::attempt('other@example.com', function () use (&$checked) {
                $checked = true;
            });
            $this->fail('The client address limit was reached.');
        } catch (TooManyRequestsException $e) {
            $this->assertFalse($checked);
        }
        $this->assertSame(3, CountingLoginAttemptLimiter::$folded);
    }

    public function testNamesAreNotFoldedWithoutAnAccountLimit(): void
    {
        $this->boot(['max_attempts' => 0]);
        CountingLoginAttemptLimiter::$folded = 0;
        $this->assertFalse(CountingLoginAttemptLimiter::attempt('alice@example.com', fn () => false));
        $this->assertTrue(CountingLoginAttemptLimiter::attempt('alice@example.com', fn () => true));
        $this->assertSame(0, CountingLoginAttemptLimiter::$folded);

        // Unmatched failures of the same name are still taken back from the client address count.
        $this->boot(['max_attempts' => 0, 'max_attempts_per_ip' => 3]);
        for ($i = 1; $i <= 5; $i++) {
            $this->assertSame(['failed', 'ok'], $this->uiAdminLogin('admin@example.com', true), "login $i");
        }
    }

    public function testLongNamesAreCutBeforeFolding(): void
    {
        $max = LoginAttemptLimiter::MAX_ACCOUNT_BYTES;
        $this->assertSame(1024, $max);
        $this->assertSame(str_repeat('a', $max), LoginAttemptLimiter::normalizeAccount(str_repeat('A', 5000)));
        $this->assertSame(
            LoginAttemptLimiter::normalizeAccount(str_repeat('a', $max) . 'b'),
            LoginAttemptLimiter::normalizeAccount(str_repeat('a', $max) . 'c')
        );
        // A character cut in two at the end is dropped.
        $this->assertSame(
            str_repeat('a', $max - 1),
            LoginAttemptLimiter::normalizeAccount(str_repeat('a', $max - 1) . "\u{00E1}")
        );
        // The longest names an account can have are compared in full.
        $name = str_repeat("\u{00E1}", 254);
        $this->assertNotSame(
            LoginAttemptLimiter::normalizeAccount($name . 'b'),
            LoginAttemptLimiter::normalizeAccount($name . 'c')
        );
    }

    public function testNameFoldingHasTheNormalizer(): void
    {
        $this->assertTrue(class_exists(\Normalizer::class));
        $this->assertSame('rva@example.com', LoginAttemptLimiter::normalizeAccount("\u{0155}V\u{00C1}@example.com"));
    }

    public function testStarTrustsTheAddressTheRequestComesFrom(): void
    {
        $settings = ['trusted_proxies' => '*'];
        $this->boot($settings);
        $this->assertSame(['*'], LoginAttemptLimiter::trustedProxies());

        // The right-most forwarded address, the one the proxy received the request from.
        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.1, 198.51.100.7']);
        $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());
        $this->boot($settings, self::IP_A, ['HTTP_X_FORWARDED_FOR' => '[2001:db8::5]:443']);
        $this->assertSame('2001:db8::5', LoginAttemptLimiter::clientIp());

        // No X-Forwarded-For: the request address.
        $this->boot($settings, '172.18.0.1');
        $this->assertSame('172.18.0.1', LoginAttemptLimiter::clientIp());

        // Together with listed proxies.
        $this->boot(['trusted_proxies' => '*, 10.0.0.0/8'], '172.18.0.1', [
            'HTTP_X_FORWARDED_FOR' => '192.0.2.1, 198.51.100.7, 10.1.2.3',
        ]);
        $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());

        // Clients behind the proxy are counted separately.
        for ($i = 1; $i <= 5; $i++) {
            $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.1']);
            $this->failTimes('alice@example.com', 1);
        }
        $this->assertSame('refused', $this->login('alice@example.com', true)[0]);
        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.2']);
        $this->assertSame('ok', $this->login('alice@example.com', true)[0]);
    }

    public function testStarKeepsTheAddressLaravelTookFromAProxy(): void
    {
        $proxies = Request::getTrustedProxies();
        $headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
        try {
            $this->boot(['trusted_proxies' => '*'], '10.0.0.1', [
                'HTTP_X_FORWARDED_FOR' => '192.0.2.1, 198.51.100.7',
            ]);
            $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());
        } finally {
            Request::setTrustedProxies($proxies, $headers);
        }
    }

    public function testDoubleStarIsTheSameAsStar(): void
    {
        $settings = ['trusted_proxies' => '**'];
        $this->boot($settings);
        $this->assertSame(['*'], LoginAttemptLimiter::trustedProxies());

        $this->boot($settings, '172.18.0.1', ['HTTP_X_FORWARDED_FOR' => '192.0.2.1, 198.51.100.7']);
        $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());
        $this->assertSame([], $this->logged);
    }

    public function testProxyEntriesThatAreNotAddressesAreIgnoredAndLogged(): void
    {
        $settings = ['trusted_proxies' => 'haproxy, 10.0.0.0/8, 10.0.0.0/99, fd00::1/64, 172.18.0.1, 2001:db8::/x'];
        $this->boot($settings);
        $this->assertSame(['10.0.0.0/8', 'fd00::1/64', '172.18.0.1'], LoginAttemptLimiter::trustedProxies());
        $this->assertCount(1, $this->logged);
        $this->assertSame('warning', $this->logged[0][0]);
        $this->assertStringContainsString('haproxy, 10.0.0.0/99, 2001:db8::/x', $this->logged[0][1]);

        // Reported once an hour for the same entries.
        LoginAttemptLimiter::trustedProxies();
        $this->boot($settings, '10.1.2.3', ['HTTP_X_FORWARDED_FOR' => '198.51.100.7']);
        $this->assertSame('198.51.100.7', LoginAttemptLimiter::clientIp());
        $this->assertSame([], $this->logged);

        Carbon::setTestNow(Carbon::now()->addHour()->addSecond());
        LoginAttemptLimiter::trustedProxies();
        $this->assertCount(1, $this->logged);
    }

    public function testSharedAddressHintIsLoggedWhenNoListedProxyMatches(): void
    {
        $settings = ['trusted_proxies' => 'proxy.internal, 10.9.9.9'];
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->boot($settings, '10.0.0.2', ['HTTP_X_FORWARDED_FOR' => '192.0.2.' . $i]);
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('for all accounts from client address 10.0.0.2', $this->logged[0][1]);
        $this->assertStringContainsString('DF_LOGIN_TRUSTED_PROXIES', $this->logged[0][1]);

        // No hint for clients behind a listed proxy.
        $this->store = null;
        for ($i = 1; $i <= self::PER_IP; $i++) {
            $this->boot($settings, '10.9.9.9', ['HTTP_X_FORWARDED_FOR' => '192.0.2.1']);
            $this->failTimes("user$i@example.com", 1);
        }
        $this->assertCount(1, $this->logged);
        $this->assertStringContainsString('from client address 192.0.2.1', $this->logged[0][1]);
        $this->assertStringNotContainsString('DF_LOGIN_TRUSTED_PROXIES', $this->logged[0][1]);
    }
}

/** Counts how often login names are folded. */
class CountingLoginAttemptLimiter extends LoginAttemptLimiter
{
    public static $folded = 0;

    public static function normalizeAccount($account)
    {
        static::$folded++;

        return parent::normalizeAccount($account);
    }
}
