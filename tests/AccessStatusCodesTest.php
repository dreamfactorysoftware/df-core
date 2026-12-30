<?php

use Carbon\Carbon;
use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\RoleServiceAccess;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which status code a refused call gets with each value of df.access_status_codes: 401 stands for "who are you" and
 * 403 for "you may not" with the standard codes, and the classic codes stay what they are. Wording and body are the
 * same with both.
 */
class AccessStatusCodesTest extends \DreamFactory\Core\Testing\TestCase
{
    const EMAIL = 'status-codes@example.com';
    const BEARER = 'Bearer realm="DreamFactory"';
    const ENDED = 'Bearer realm="DreamFactory", error="invalid_token"';

    protected $keys = [];
    protected $userId;
    protected $password;

    public function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        Config::set('df.app_role_fallback', false);
        if (empty(config('jwt.secret'))) {
            Config::set('jwt.secret', 'access-status-codes-test-key-0123456789ab');
        }

        $roles = [
            'lookup' => $this->role('lookup', 'system', 'lookup'),
            'off'    => $this->role('off', 'system', 'lookup'),
            'all'    => $this->role('all', null, '*'),
        ];
        $apps = [
            'covers' => 'lookup', 'off' => 'lookup', 'replaced' => 'lookup', 'deleted' => 'lookup',
            'role_off' => 'off', 'all' => 'all', 'no_role' => null,
        ];
        foreach ($apps as $name => $role) {
            $this->keys[$name] = bin2hex(random_bytes(32));
            App::create([
                'name'      => "asc_app_$name",
                'api_key'   => $this->keys[$name],
                'is_active' => true,
                'type'      => 0,
                'role_id'   => $role ? $roles[$role] : null,
            ]);
        }
        $this->keys['unknown'] = bin2hex(random_bytes(32));
        Role::find($roles['off'])->update(['is_active' => false]);
        App::whereName('asc_app_off')->first()->update(['is_active' => false]);
        App::whereName('asc_app_replaced')->first()->update(['api_key' => bin2hex(random_bytes(32))]);
        App::whereName('asc_app_deleted')->first()->delete();

        $user = User::create([
            'name' => 'Status Codes', 'first_name' => 'Status', 'last_name' => 'Codes', 'email' => static::EMAIL,
            'is_active' => true,
        ]);
        $user->password = $this->password = bin2hex(random_bytes(12));
        $user->save();
        $this->userId = $user->id;
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanUp();
        Session::flush();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();

        parent::tearDown();
    }

    protected function cleanUp()
    {
        User::whereEmail(static::EMAIL)->get()->each->delete();
        App::where('name', 'like', 'asc_app_%')->get()->each->delete();
        Role::where('name', 'like', 'asc_role_%')->get()->each->delete();
    }

    protected function role($name, $service, $component)
    {
        $id = Role::create(['name' => "asc_role_$name", 'is_active' => true])->id;
        RoleServiceAccess::create([
            'role_id'        => $id,
            'service_id'     => $service ? ServiceManager::getServiceIdByName($service) : null,
            'component'      => $component,
            'verb_mask'      => VerbsMask::GET_MASK,
            'requestor_mask' => ServiceRequestorTypes::API,
        ]);

        return $id;
    }

    /** The session of a call: a valid token, or one that no longer counts. */
    protected function token($kind)
    {
        switch ($kind) {
            case null:
                return null;
            case 'no_token':
                return 'not.a.token';
            case 'expired':
                Carbon::setTestNow(Carbon::now()->subMinutes(config('jwt.ttl') + 60));
                $token = JWTUtilities::makeJWTByUser($this->userId, static::EMAIL);
                Carbon::setTestNow();

                return $token;
            case 'signed_out':
                $token = JWTUtilities::makeJWTByUser($this->userId, static::EMAIL);
                JWTUtilities::invalidate($token);

                return $token;
        }

        return JWTUtilities::makeJWTByUser($this->userId, static::EMAIL);
    }

    protected function send($codes, $verb, $path, $key = null, $token = null, array $data = [], array $server = [])
    {
        Session::flush();
        Auth::forgetGuards();
        Config::set('df.access_status_codes', $codes);
        $server += ['HTTP_ACCEPT' => 'application/json'];
        if ($key) {
            $server['HTTP_X_DREAMFACTORY_API_KEY'] = $this->keys[$key];
        }
        if ($token) {
            $server['HTTP_X_DREAMFACTORY_SESSION_TOKEN'] = $token;
        }

        // AuthCheck sets an ini value, which PHP reports as a warning once the test run has written output.
        return @$this->call($verb, "/api/v2/$path", $data, [], [], $server);
    }

    /** @return array [verb, path, key, session, classic code, standard code, WWW-Authenticate with the standard code] */
    public static function calls()
    {
        $lookup = [Verbs::GET, 'system/lookup'];

        return [
            // who are you?
            'neither key nor session'              => [...$lookup, null, null, 400, 401, static::BEARER],
            'neither, service does not exist'      => [Verbs::GET, 'asc_none/x', null, null, 400, 401, static::BEARER],
            'neither, HEAD'                        => [Verbs::HEAD, 'system/lookup', null, null, 400, 401, static::BEARER],
            'key nobody knows'                     => [...$lookup, 'unknown', null, 400, 401, static::BEARER],
            'replaced key'                         => [...$lookup, 'replaced', null, 400, 401, static::BEARER],
            'deleted key'                          => [...$lookup, 'deleted', null, 400, 401, static::BEARER],
            'key without a role'                   => [...$lookup, 'no_role', null, 400, 401, static::BEARER],
            'person with a key nobody knows'       => [...$lookup, 'unknown', 'valid', 403, 401, static::BEARER],
            'expired session'                      => [...$lookup, 'covers', 'expired', 401, 401, static::ENDED],
            'session that is no token'             => [...$lookup, 'covers', 'no_token', 401, 401, static::ENDED],
            'signed out'                           => [...$lookup, 'covers', 'signed_out', 403, 401, static::ENDED],
            'signed out, open call'                => [Verbs::GET, 'system/environment', null, 'signed_out', 403, 401, static::ENDED],
            // you may not
            'role of the key does not cover it'    => [Verbs::GET, 'system/role', 'covers', null, 401, 403, null],
            'the same for a verb'                  => [Verbs::DELETE, 'system/lookup', 'covers', null, 401, 403, null],
            'the same, service does not exist'     => [Verbs::GET, 'asc_none/x', 'covers', null, 401, 403, null],
            'role of the key is switched off'      => [...$lookup, 'role_off', null, 403, 403, null],
            'key is switched off'                  => [...$lookup, 'off', null, 403, 403, null],
            'person without a key'                 => [...$lookup, null, 'valid', 400, 403, null],
            'person without a role'                => [...$lookup, 'no_role', 'valid', 403, 403, null],
            'role of the person does not cover it' => [Verbs::GET, 'system/role', 'covers', 'valid', 403, 403, null],
            'role of the person is switched off'   => [...$lookup, 'role_off', 'valid', 403, 403, null],
            'person, key is switched off'          => [...$lookup, 'off', 'valid', 403, 403, null],
            'administrators only, in the service'  => [Verbs::GET, 'system/server_setting', 'all', 'valid', 403, 403, null],
            // anything else
            'covered'                              => [...$lookup, 'covers', null, 200, 200, null],
            'covered, for a person'                => [...$lookup, 'covers', 'valid', 200, 200, null],
            'open call with a key nobody knows'    => [Verbs::GET, 'system/environment', 'unknown', null, 200, 200, null],
            'service does not exist, role allows'  => [Verbs::GET, 'asc_none/x', 'all', null, 404, 404, null],
            'record does not exist'                => [Verbs::GET, 'system/role/999999', 'all', null, 404, 404, null],
        ];
    }

    #[DataProvider('calls')]
    public function testClassicCodes($verb, $path, $key, $session, $classic)
    {
        $response = $this->send('classic', $verb, $path, $key, $this->token($session));

        $this->assertSame($classic, $response->getStatusCode());
        $this->assertFalse($response->headers->has('WWW-Authenticate'));
    }

    #[DataProvider('calls')]
    public function testStandardCodes($verb, $path, $key, $session, $classic, $standard, $challenge)
    {
        $token = $this->token($session);
        $before = json_decode($this->send('classic', $verb, $path, $key, $token)->getContent(), true);
        $response = $this->send('standard', $verb, $path, $key, $token);
        $body = json_decode($response->getContent(), true);

        $this->assertSame($standard, $response->getStatusCode());
        $this->assertSame($challenge, $response->headers->get('WWW-Authenticate'));
        if ($standard >= 400 && Verbs::HEAD !== $verb) {
            $expected = ['code' => $standard, 'status_code' => $standard] + $before['error'];
            $this->assertEquals(['error' => $expected], $body);
        }
    }

    /** @return array [codes, status] */
    public static function wrongPassword()
    {
        return ['classic' => ['classic', 500, null], 'standard' => ['standard', 401, static::BEARER]];
    }

    /** The header never says Basic: a browser would open its log-in window. */
    #[DataProvider('wrongPassword')]
    public function testWrongPasswordWithHttpBasic($codes, $status, $challenge)
    {
        $response = $this->send($codes, Verbs::GET, 'system/lookup', 'covers', null, [], [
            'PHP_AUTH_USER' => static::EMAIL, 'PHP_AUTH_PW' => 'not-' . $this->password,
        ]);

        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($challenge, $response->headers->get('WWW-Authenticate'));
        $error = json_decode($response->getContent(), true)['error'];
        $this->assertSame('Invalid credentials.', $error['message']);
        $this->assertSame($status, $error['code']);
    }

    public function testPersonWithHttpBasic()
    {
        $person = ['PHP_AUTH_USER' => static::EMAIL, 'PHP_AUTH_PW' => $this->password];

        foreach (['classic' => 400, 'standard' => 403] as $codes => $withoutKey) {
            $covered = $this->send($codes, Verbs::GET, 'system/lookup', 'covers', null, [], $person);
            $this->assertSame(200, $covered->getStatusCode());
            $noKey = $this->send($codes, Verbs::GET, 'system/lookup', null, null, [], $person);
            $this->assertSame($withoutKey, $noKey->getStatusCode());
        }
    }

    public function testSessionOfAPersonWhoIsGone()
    {
        $token = $this->token('valid');
        DB::table('user')->where('id', $this->userId)->delete();

        foreach (['classic' => 404, 'standard' => 401] as $codes => $status) {
            Cache::forget('user:' . $this->userId);
            $response = $this->send($codes, Verbs::GET, 'system/lookup', 'covers', $token);
            $this->assertSame($status, $response->getStatusCode());
            $this->assertSame('User not found.', json_decode($response->getContent(), true)['error']['message']);
        }
    }

    public function testSignInKeepsItsCodes()
    {
        foreach (['classic', 'standard'] as $codes) {
            $wrong = ['email' => static::EMAIL, 'password' => 'not-' . $this->password];
            $this->assertSame(401, $this->send($codes, Verbs::POST, 'system/admin/session', null, null, $wrong)->getStatusCode());
            $this->assertSame(400, $this->send($codes, Verbs::POST, 'system/admin/session')->getStatusCode());
        }
    }

    /** A service checks again for what it finds on the way, and the calls of scripts are checked in the same place. */
    public function testPermissionCheckInsideAService()
    {
        $checks = [
            'a key'  => ['covers', ['classic' => 403, 'standard' => 403]],
            'nobody' => [null, ['classic' => 403, 'standard' => 401]],
        ];
        foreach ($checks as $who => [$key, $expected]) {
            foreach ($expected as $codes => $status) {
                Session::flush();
                Config::set('df.access_status_codes', $codes);
                if ($key) {
                    Session::setApiKey($this->keys[$key]);
                    Session::setSessionData(App::getAppIdByApiKey($this->keys[$key]));
                }
                try {
                    Session::checkServicePermission(Verbs::GET, 'system', 'role');
                    $this->fail("$who is not refused");
                } catch (ForbiddenException $e) {
                    $this->assertSame([$status, $status], [$e->getStatusCode(), $e->getCode()], "$who, $codes");
                }
            }
        }
    }

    /** @return array [value of the setting, codes] */
    public static function values()
    {
        return [
            ['standard', 'standard'], [' Standard ', 'standard'], ['classic', 'classic'], ['', 'classic'],
            ['other', 'classic'], [null, 'classic'], [true, 'classic'], [['standard'], 'classic'],
        ];
    }

    #[DataProvider('values')]
    public function testValuesOfTheSetting($value, $codes)
    {
        Config::set('df.access_status_codes', $value);

        $this->assertSame($codes, AccessStatusCodes::active());
    }

    public function testOtherErrorsStayAsTheyAre()
    {
        Session::flush();
        Config::set('df.access_status_codes', 'standard');

        $this->assertSame(404, AccessStatusCodes::refused(new NotFoundException('x'))->getStatusCode());
        $error = new \RuntimeException('x');
        $this->assertSame($error, AccessStatusCodes::refused($error));
        $this->assertSame($error, AccessStatusCodes::unrecognized($error));

        // what another server has answered is passed on without a challenge of this one
        $headers = fn($e) => ResponseFactory::exceptionToServiceResponse($e)->getHeaders();
        $this->assertSame([], $headers(new RestException(401, 'x')));
        $this->assertSame(['WWW-Authenticate' => static::BEARER], $headers(new UnauthorizedException('x')));
        $own = (new UnauthorizedException('x'))->setHeaders(['WWW-Authenticate' => 'Other']);
        $this->assertSame(['WWW-Authenticate' => 'Other'], $headers($own));

        Config::set('df.access_status_codes', 'classic');
        $this->assertSame([], $headers(new UnauthorizedException('x')));
    }
}
