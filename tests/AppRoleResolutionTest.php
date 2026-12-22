<?php

use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use DreamFactory\Core\Utility\Session;

/**
 * The role a user gets when calling through an app is the role assigned to the user for
 * that app, otherwise the app's default role. The df.app_role_fallback setting adds the
 * user's earliest role assignment for an app that has neither.
 */
class AppRoleResolutionTest extends \DreamFactory\Core\Testing\TestCase
{
    const EMAIL = 'app-role-resolution@example.com';
    const PASSWORD = 'Resolve1234';

    protected $roles = [];
    protected $apps = [];
    protected $userId;

    public function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        Config::set('df.app_role_fallback', false);

        foreach (['web' => true, 'server' => true, 'default' => true, 'off' => false] as $name => $active) {
            $this->roles[$name] = Role::create(['name' => "arr_role_$name", 'is_active' => $active])->id;
        }
        foreach (['web' => null, 'server' => null, 'other' => null, 'with_default' => 'default'] as $name => $role) {
            $this->apps[$name] = App::create([
                'name'      => "arr_app_$name",
                'api_key'   => bin2hex(random_bytes(32)),
                'is_active' => true,
                'type'      => 0,
                'role_id'   => $role ? $this->roles[$role] : null,
            ])->id;
        }
        $user = User::create([
            'name'       => 'App Role',
            'first_name' => 'App',
            'last_name'  => 'Role',
            'email'      => static::EMAIL,
            'is_active'  => true,
        ]);
        $user->password = static::PASSWORD;
        $user->save();
        $this->userId = $user->id;
    }

    public function tearDown(): void
    {
        $this->cleanUp();
        Config::set('df.app_role_fallback', false);
        Session::flush();

        parent::tearDown();
    }

    protected function cleanUp()
    {
        UserAppRole::whereIn('user_id', User::whereEmail(static::EMAIL)->pluck('id'))->delete();
        User::whereEmail(static::EMAIL)->delete();
        App::where('name', 'like', 'arr_app_%')->delete();
        Role::where('name', 'like', 'arr_role_%')->delete();
    }

    protected function assign($app, $role)
    {
        return UserAppRole::create(
            ['user_id' => $this->userId, 'app_id' => $this->apps[$app], 'role_id' => $this->roles[$role]]
        );
    }

    /** Role id of a session for this user calling through the app. */
    protected function roleThrough($app)
    {
        Session::flush();
        Session::setSessionData($this->apps[$app], $this->userId);

        return Session::getRoleId();
    }

    public function testRoleAssignedForTheAppIsUsed()
    {
        $this->assign('web', 'web');

        $this->assertSame($this->roles['web'], $this->roleThrough('web'));
    }

    public function testRoleAssignedForAnotherAppIsNotUsed()
    {
        $this->assign('server', 'server');

        $this->assertNull($this->roleThrough('web'));
        $this->assertNull($this->roleThrough('other'));
        $this->assertSame($this->roles['server'], $this->roleThrough('server'));
    }

    public function testEachAppUsesItsOwnAssignment()
    {
        $this->assign('server', 'server');
        $this->assign('web', 'web');

        $this->assertSame($this->roles['server'], $this->roleThrough('server'));
        $this->assertSame($this->roles['web'], $this->roleThrough('web'));
        $this->assertNull($this->roleThrough('other'));
    }

    public function testAppDefaultRoleAppliesWhenUserHasNoRoleForTheApp()
    {
        $this->assign('server', 'server');

        $this->assertSame($this->roles['default'], $this->roleThrough('with_default'));
    }

    public function testRoleAssignedForTheAppWinsOverAppDefaultRole()
    {
        $this->assign('with_default', 'web');

        $this->assertSame($this->roles['web'], $this->roleThrough('with_default'));
    }

    public function testFallbackSettingUsesEarliestAssignment()
    {
        Config::set('df.app_role_fallback', true);
        $this->assign('server', 'server');
        $this->assign('web', 'web');

        $this->assertSame($this->roles['server'], $this->roleThrough('other'));
        $this->assertSame($this->roles['web'], $this->roleThrough('web'));
    }

    public function testFallbackSettingKeepsAppDefaultRole()
    {
        Config::set('df.app_role_fallback', true);
        $this->assign('server', 'server');

        $this->assertSame($this->roles['default'], $this->roleThrough('with_default'));
    }

    public function testFallbackSettingReadsStringValues()
    {
        $this->assign('server', 'server');

        Config::set('df.app_role_fallback', 'false');
        $this->assertNull(UserAppRole::getFallbackRoleIdByUserId($this->userId));

        Config::set('df.app_role_fallback', 'true');
        $this->assertSame($this->roles['server'], UserAppRole::getFallbackRoleIdByUserId($this->userId));
    }

    public function testMovedAssignmentNoLongerAppliesToItsPreviousApp()
    {
        $map = $this->assign('web', 'web');
        $this->assertSame($this->roles['web'], $this->roleThrough('web'));

        $map->app_id = $this->apps['server'];
        $map->save();

        $this->assertNull($this->roleThrough('web'));
        $this->assertSame($this->roles['web'], $this->roleThrough('server'));
    }

    public function testRemovedAssignmentNoLongerApplies()
    {
        $map = $this->assign('web', 'web');
        $this->assertSame($this->roles['web'], $this->roleThrough('web'));

        $map->delete();

        $this->assertNull($this->roleThrough('web'));
    }

    public function testRoleIdsCachedByEarlierReleasesAreNotRead()
    {
        $this->assign('server', 'server');
        $legacyKey = 'app-' . $this->apps['web'] . ':user-' . $this->userId . ':role_id';
        Cache::put($legacyKey, $this->roles['server'], 60);

        try {
            $this->assertNull($this->roleThrough('web'));
        } finally {
            Cache::forget($legacyKey);
        }
    }

    public function testSignInIgnoresInactiveRoleOfAnotherApp()
    {
        $this->assign('server', 'off');

        $this->assertTrue($this->signInThrough('web'));
        $this->assertTrue($this->signInThrough('with_default'));
    }

    public function testSignInRefusesInactiveRoleOfTheApp()
    {
        $this->assign('web', 'off');

        $this->expectException(ForbiddenException::class);
        $this->signInThrough('web');
    }

    public function testSignInWithFallbackSettingChecksFallbackRole()
    {
        Config::set('df.app_role_fallback', true);
        $this->assign('server', 'off');

        $this->assertTrue($this->signInThrough('with_default'));
        $this->expectException(ForbiddenException::class);
        $this->signInThrough('web');
    }

    /** Checks the credentials through the app without issuing a session token. */
    protected function signInThrough($app)
    {
        Session::flush();
        Session::setSessionData($this->apps[$app]);

        return Session::authenticate(['email' => static::EMAIL, 'password' => static::PASSWORD], false, false);
    }
}
