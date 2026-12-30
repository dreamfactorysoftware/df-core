<?php

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\RoleServiceAccess;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use DreamFactory\Core\Utility\JWTUtilities;
use DreamFactory\Core\Utility\Session;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The answer to a refused call says what is missing: a grant in the role of the API key, a key that is
 * valid and switched on, a role that is switched on, a session token. Status codes and the error body
 * keep their shape. The text is made of what the caller sent and reads the same whether or not the
 * service or the component exists.
 */
class RefusedCallMessageTest extends \DreamFactory\Core\Testing\TestCase
{
    const EMAIL = 'refused-call@example.com';
    const HINT = ' An administrator can change the role, or the call can add the session token of a user who has access'
        . ' (X-DreamFactory-Session-Token request header).';
    const NOT_VALID = 'The API key is not valid. It may have been replaced or deleted.';
    const SWITCHED_OFF = 'The API key (app) used for this call is switched off.'
        . ' An administrator can switch it on again.';

    protected $keys = [];
    protected $apps = [];
    protected $roleId;
    protected $userId;

    public function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        Config::set('df.app_role_fallback', false);
        if (empty(config('jwt.secret'))) {
            Config::set('jwt.secret', 'refused-call-message-test-key-0123456789ab');
        }

        // may read the lookup keys, and nothing else
        $this->roleId = Role::create(['name' => 'rcm_role', 'is_active' => true])->id;
        RoleServiceAccess::create([
            'role_id'        => $this->roleId,
            'service_id'     => ServiceManager::getServiceIdByName('system'),
            'component'      => 'lookup',
            'verb_mask'      => VerbsMask::GET_MASK,
            'requestor_mask' => ServiceRequestorTypes::API,
        ]);
        foreach (['with_role' => $this->roleId, 'without_role' => null] as $name => $roleId) {
            $this->keys[$name] = bin2hex(random_bytes(32));
            $this->apps[$name] = App::create([
                'name'      => "rcm_app_$name",
                'api_key'   => $this->keys[$name],
                'is_active' => true,
                'type'      => 0,
                'role_id'   => $roleId,
            ])->id;
        }
        $this->userId = User::create([
            'name'       => 'Refused Call',
            'first_name' => 'Refused',
            'last_name'  => 'Call',
            'email'      => static::EMAIL,
            'is_active'  => true,
        ])->id;
    }

    public function tearDown(): void
    {
        $this->cleanUp();
        Session::flush();

        parent::tearDown();
    }

    protected function cleanUp()
    {
        UserAppRole::whereIn('user_id', User::whereEmail(static::EMAIL)->pluck('id'))->delete();
        User::whereEmail(static::EMAIL)->get()->each->delete();
        App::where('name', 'like', 'rcm_app_%')->get()->each->delete();
        Role::where('name', 'like', 'rcm_role%')->get()->each->delete();
    }

    /** Runs a call through the API routes and returns [status, error]. */
    protected function send($verb, $path, $apiKey = null, $token = null)
    {
        Session::flush();
        $headers = ['HTTP_ACCEPT' => 'application/json'];
        if ($apiKey) {
            $headers['HTTP_X_DREAMFACTORY_API_KEY'] = $apiKey;
        }
        if ($token) {
            $headers['HTTP_X_DREAMFACTORY_SESSION_TOKEN'] = $token;
        }

        // AuthCheck sets an ini value, which PHP reports as a warning once the test run has written output.
        $response = @$this->call($verb, "/api/v2/$path", [], [], [], $headers);

        return [$response->getStatusCode(), array_get(json_decode($response->getContent(), true), 'error')];
    }

    protected function assertRefused($status, $message, array $answer)
    {
        $this->assertSame($status, $answer[0]);
        $this->assertSame(['code', 'context', 'message', 'status_code'], array_keys($answer[1]));
        $this->assertSame($status, $answer[1]['code']);
        $this->assertSame($status, $answer[1]['status_code']);
        $this->assertNull($answer[1]['context']);
        $this->assertSame($message, $answer[1]['message']);
    }

    protected function token()
    {
        return JWTUtilities::makeJWTByUser($this->userId, static::EMAIL);
    }

    public function testCallTheRoleCoversIsAnswered()
    {
        $this->assertSame([200, null], $this->send(Verbs::GET, 'system/lookup', $this->keys['with_role']));
    }

    /** @return array [verb, path, verb and path in the answer] */
    public static function uncoveredCalls()
    {
        return [
            'other component'   => [Verbs::GET, 'system/role', 'GET on system/role'],
            'other verb'        => [Verbs::DELETE, 'system/lookup', 'DELETE on system/lookup'],
            'sub-component'     => [Verbs::GET, 'system/lookup/1', 'GET on system/lookup/1'],
            'service itself'    => [Verbs::GET, 'system/', 'GET on system'],
            'other service'     => [Verbs::GET, 'files/a/b.txt', 'GET on files/a/b.txt'],
            'missing component' => [Verbs::GET, 'system/rcm_missing', 'GET on system/rcm_missing'],
            'missing service'   => [Verbs::PATCH, 'rcm_missing/_table/orders', 'PATCH on rcm_missing/_table/orders'],
        ];
    }

    #[DataProvider('uncoveredCalls')]
    public function testCallTheRoleDoesNotCoverIsNamed($verb, $path, $named)
    {
        $this->assertRefused(
            401,
            "Access forbidden. This API key's role does not allow $named." . static::HINT,
            $this->send($verb, $path, $this->keys['with_role'])
        );
    }

    public function testRoleIsNotNamed()
    {
        $message = $this->send(Verbs::GET, 'system/role', $this->keys['with_role'])[1]['message'];

        $this->assertStringNotContainsString('rcm_role', $message);
        $this->assertStringNotContainsString('rcm_app', $message);
        $this->assertStringNotContainsString('lookup', $message);
    }

    public function testKeyThatIsNotValid()
    {
        $unknown = bin2hex(random_bytes(32));

        $this->assertRefused(400, static::NOT_VALID, $this->send(Verbs::GET, 'system/lookup', $unknown));
        $this->assertRefused(400, static::NOT_VALID, $this->send(Verbs::GET, 'rcm_missing', $unknown));
        $this->assertRefused(
            403,
            static::NOT_VALID,
            $this->send(Verbs::GET, 'system/lookup', $unknown, $this->token())
        );
    }

    public function testReplacedKeyIsNotValid()
    {
        $old = $this->keys['with_role'];
        $this->assertSame(200, $this->send(Verbs::GET, 'system/lookup', $old)[0]);

        $app = App::find($this->apps['with_role']);
        $app->api_key = bin2hex(random_bytes(32));
        $app->save();

        $this->assertRefused(400, static::NOT_VALID, $this->send(Verbs::GET, 'system/lookup', $old));
        $this->assertSame(200, $this->send(Verbs::GET, 'system/lookup', $app->api_key)[0]);
    }

    public function testOpenCallsWorkWithAKeyThatIsNotValid()
    {
        $this->assertSame(
            200,
            $this->send(Verbs::GET, 'system/environment', bin2hex(random_bytes(32)))[0]
        );
    }

    public function testSwitchedOffKey()
    {
        App::find($this->apps['with_role'])->update(['is_active' => false]);

        $key = $this->keys['with_role'];
        $this->assertRefused(403, static::SWITCHED_OFF, $this->send(Verbs::GET, 'system/lookup', $key));
        $this->assertRefused(403, static::SWITCHED_OFF, $this->send(Verbs::GET, 'rcm_missing', $key));
    }

    /** A scheduled task, for one, runs as an app that was chosen by its id; no key is sent. */
    public function testSwitchedOffAppChosenWithoutAKey()
    {
        App::find($this->apps['with_role'])->update(['is_active' => false]);
        Session::flush();

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessageMatches('/^' . preg_quote(static::SWITCHED_OFF, '/') . '$/');
        Session::setSessionData($this->apps['with_role']);
    }

    public function testSwitchedOffRole()
    {
        Role::find($this->roleId)->update(['is_active' => false]);

        $this->assertRefused(
            403,
            "Access Forbidden. This API key's role is switched off. An administrator can switch it on again.",
            $this->send(Verbs::GET, 'system/lookup', $this->keys['with_role'])
        );
        $this->assertRefused(
            403,
            'Access Forbidden. The role that applies to this user is switched off. ' .
            'An administrator can switch it on again.',
            $this->send(Verbs::GET, 'system/lookup', $this->keys['with_role'], $this->token())
        );
    }

    public function testKeyWithoutARole()
    {
        list($status, $error) = $this->send(Verbs::GET, 'system/lookup', $this->keys['without_role']);

        $this->assertSame(400, $status);
        $this->assertStringStartsWith('No session token (JWT) provided. ', $error['message']);
        $this->assertStringEndsWith(' Without a session token, the API key needs a role.', $error['message']);
    }

    public function testCallWithoutAKeyOrASession()
    {
        list($status, $error) = $this->send(Verbs::GET, 'system/lookup');

        $this->assertSame(400, $status);
        $this->assertStringStartsWith('No session token (JWT) or API Key detected in request. ', $error['message']);
    }

    public function testUserWithAKeyKeepsItsMessage()
    {
        $token = $this->token();

        $this->assertSame(200, $this->send(Verbs::GET, 'system/lookup', $this->keys['with_role'], $token)[0]);
        $this->assertRefused(
            403,
            "Access Forbidden. GET access to component 'role' of service 'system' is not allowed by this user's role.",
            $this->send(Verbs::GET, 'system/role', $this->keys['with_role'], $token)
        );
    }

    public function testPermissionCheckInsideAServiceNamesTheKey()
    {
        Session::flush();
        Session::setApiKey($this->keys['with_role']);
        Session::setSessionData($this->apps['with_role']);

        $this->assertTrue(Session::checkServicePermission(Verbs::GET, 'system', 'lookup'));
        $this->assertFalse(
            Session::checkServicePermission(Verbs::GET, 'system', 'role', ServiceRequestorTypes::API, false)
        );

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage("This API key's role does not allow PUT on system/lookup/1.");
        Session::checkServicePermission(Verbs::PUT, 'system', 'lookup/1');
    }

    /** @return array [key in use, app in use] */
    public static function sessionsWithoutAKeyRole()
    {
        return [
            'key without a role'    => ['without_role', 'without_role'],
            'key that is not valid' => ['not_valid', null],
            'role without a key'    => [null, 'with_role'],
            'neither'               => [null, null],
        ];
    }

    /** The role of a key is named only when there is a key and it has a role. */
    #[DataProvider('sessionsWithoutAKeyRole')]
    public function testPermissionCheckWithoutAKeyRoleDoesNotNameTheKey($key, $app)
    {
        Session::flush();
        if ($key) {
            Session::setApiKey(array_get($this->keys, $key, bin2hex(random_bytes(32))));
        }
        if ($app) {
            Session::setSessionData($this->apps[$app]);
        }

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage(
            "GET access to component 'role' of service 'system' is not allowed by this user's role."
        );
        Session::checkServicePermission(Verbs::GET, 'system', 'role');
    }
}
