<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use DreamFactory\Core\Http\Middleware\AuthCheck;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Login attempt limits on Session::authenticate() (user/session, system/admin/session) and on HTTP Basic
 * auth in AuthCheck: after the limit, further attempts get 429 with Retry-After before the password is
 * checked; other accounts are not affected.
 */
class LoginAttemptLimitTest extends \DreamFactory\Core\Testing\TestCase
{
    const PASSWORD = 'Limit-Test-Pass-2026';

    /** @var string[] */
    protected $emails = [];

    /** @var string client address of this test, so counters of other tests do not interfere */
    protected $ip;

    public function setUp(): void
    {
        parent::setUp();
        $this->ip = '198.51.100.' . random_int(1, 254);
        $this->app['request']->server->set('REMOTE_ADDR', $this->ip);
    }

    public function tearDown(): void
    {
        User::whereIn('email', $this->emails)->delete();
        // Release the system database service while the application is still up; its destructor
        // closes its connection through the application.
        $this->app['df.service']->purge('db');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function createUser($name, $admin = false)
    {
        $email = $name . '.' . bin2hex(random_bytes(4)) . '@limit-test.example.com';
        $this->emails[] = $email;
        $user = User::create(['name' => $name, 'email' => $email, 'is_active' => 1]);
        $user->password = static::PASSWORD;
        $user->forceFill(['is_sys_admin' => $admin ? 1 : 0]);
        $user->save();

        return $email;
    }

    /**
     * The user login (is_sys_admin false) or the admin login (true), as user/session and system/admin/session
     * call it.
     */
    protected function login($email, $password, $admin)
    {
        Auth::forgetGuards();

        return Session::authenticate(
            ['email' => $email, 'password' => $password, 'is_sys_admin' => $admin, 'is_active' => 1],
            false,
            false
        );
    }

    /**
     * The admin UI: the user login first, then the admin login when that fails.
     *
     * @return string 'user', 'admin', 'failed' or the message of the exception of the admin login
     */
    protected function uiLogin($email, $password)
    {
        try {
            if ($this->login($email, $password, false)) {
                return 'user';
            }
        } catch (TooManyRequestsException $e) {
        }
        try {
            return $this->login($email, $password, true) ? 'admin' : 'failed';
        } catch (TooManyRequestsException $e) {
            return 'refused';
        }
    }

    protected function authenticate($email, $password)
    {
        // $login = false: only the credential check, no session token.
        return Session::authenticate(['email' => $email, 'password' => $password], false, false);
    }

    protected function basicAuth($email, $password)
    {
        $request = Request::create('/api/v2/system/environment', 'GET', [], [], [], [
            'REMOTE_ADDR'   => $this->ip,
            'PHP_AUTH_USER' => $email,
            'PHP_AUTH_PW'   => $password,
        ]);
        // The guard reads the credentials from the application request.
        $this->app->instance('request', $request);
        Auth::forgetGuards();

        // See AuthCheckInputTypesTest::runMiddleware() for the @.
        return @(new AuthCheck())->handle($request, function () {
            return 'passthrough';
        });
    }

    public function testFailedLoginsAreLimitedPerAccount()
    {
        $alice = $this->createUser('alice');
        $bob = $this->createUser('bob');

        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->authenticate($alice, 'wrong-' . $i));
        }

        Auth::forgetGuards();
        try {
            $this->authenticate(strtoupper($alice), static::PASSWORD);
            $this->fail('expected the login attempt limit');
        } catch (TooManyRequestsException $e) {
            $this->assertSame(429, $e->getStatusCode());
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
            $this->assertGreaterThan(0, (int)$e->getHeaders()['Retry-After']);
            $this->assertNull(Auth::getLastAttempted(), 'the password is not checked');
        }

        // Other accounts from the same client keep working.
        $this->assertTrue($this->authenticate($bob, static::PASSWORD));
    }

    public function testSuccessfulLoginsAreNotLimited()
    {
        $alice = $this->createUser('alice');

        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($this->authenticate($alice, 'wrong-' . $i));
        }
        for ($i = 0; $i < 20; $i++) {
            $this->assertTrue($this->authenticate($alice, static::PASSWORD));
        }
        // The success cleared the account counter.
        for ($i = 0; $i < 4; $i++) {
            $this->assertFalse($this->authenticate($alice, 'wrong-' . $i));
        }
        $this->assertTrue($this->authenticate($alice, static::PASSWORD));
    }

    public function testUnknownAccountsAreLimitedToo()
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->authenticate('nobody@limit-test.example.com', 'wrong'));
        }
        $this->expectException(TooManyRequestsException::class);
        $this->authenticate('nobody@limit-test.example.com', 'wrong');
    }

    public function testFailedBasicAuthIsLimited()
    {
        $alice = $this->createUser('alice');
        $bob = $this->createUser('bob');

        for ($i = 0; $i < 5; $i++) {
            $response = $this->basicAuth($alice, 'wrong-' . $i);
            $this->assertNotSame('passthrough', $response);
            $this->assertNotSame(429, $response->getStatusCode());
        }

        $response = $this->basicAuth($alice, static::PASSWORD);
        $this->assertNotSame('passthrough', $response);
        $this->assertSame(429, $response->getStatusCode());
        $this->assertGreaterThan(0, (int)$response->headers->get('Retry-After'));
        $this->assertSame(429, json_decode($response->getContent(), true)['error']['code']);

        $this->assertSame('passthrough', $this->basicAuth($bob, static::PASSWORD));
    }

    public function testSuccessfulBasicAuthIsNotLimited()
    {
        $alice = $this->createUser('alice');

        for ($i = 0; $i < 20; $i++) {
            $this->assertSame('passthrough', $this->basicAuth($alice, static::PASSWORD));
        }
    }

    public function testAdminSignInThroughTheUserLoginFirst()
    {
        $admin = $this->createUser('admin', true);

        // Two typos, then the right password.
        $this->assertSame('failed', $this->uiLogin($admin, 'typo-1'));
        $this->assertSame('failed', $this->uiLogin($admin, 'typo-2'));
        $this->assertSame('admin', $this->uiLogin($admin, static::PASSWORD));

        // Successful sign-ins never use up the client address budget.
        for ($i = 0; $i < 40; $i++) {
            $this->assertSame('admin', $this->uiLogin($admin, static::PASSWORD), "sign-in $i");
        }

        // Five typos lock the account for this client.
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('failed', $this->uiLogin($admin, 'typo-' . $i));
        }
        $this->assertSame('refused', $this->uiLogin($admin, static::PASSWORD));
    }

    public function testLoginNamesAndPasswordsMustBeText()
    {
        $alice = $this->createUser('alice');

        foreach ([['email' => [$alice]], ['email' => [$alice, 'x']], ['password' => [static::PASSWORD]], ['password' => []]] as $bad) {
            try {
                Session::authenticate(array_merge(['email' => $alice, 'password' => static::PASSWORD], $bad), false, false);
                $this->fail('expected a bad request for ' . json_encode($bad));
            } catch (BadRequestException $e) {
                $this->assertNull(Auth::getLastAttempted(), 'nothing is checked');
            }
        }
    }

    public function testNameVariantsShareTheAccountCounter()
    {
        $alice = $this->createUser('alice');
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse($this->authenticate($alice, 'wrong-' . $i));
        }

        [$local, $domain] = explode('@', $alice);
        $variants = [
            str_replace('a', "\u{00E1}", $local) . '@' . $domain,
            str_replace('a', "a\u{0301}", $local) . '@' . $domain,
            $alice . "\u{200B}",
            $alice . "\xFF",
            ' ' . strtoupper($alice) . ' ',
        ];
        foreach ($variants as $variant) {
            Auth::forgetGuards();
            try {
                $this->authenticate($variant, static::PASSWORD);
                $this->fail('expected the login attempt limit for ' . json_encode(bin2hex($variant)));
            } catch (TooManyRequestsException $e) {
                $this->assertNull(Auth::getLastAttempted(), 'the password is not checked');
            }
        }

        $basic = $this->basicAuth($alice . "\u{200B}", static::PASSWORD);
        $this->assertNotSame('passthrough', $basic);
        $this->assertSame(429, $basic->getStatusCode());
    }
}
