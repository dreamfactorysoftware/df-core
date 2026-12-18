<?php

use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use DreamFactory\Core\Utility\Session;
use Illuminate\Log\Events\MessageLogged;

/**
 * A signed-in user with no role for the app in use, calling through an app without a default
 * role, gets a message that names the user and the app and says where a role is assigned.
 */
class MissingAppRoleMessageTest extends \DreamFactory\Core\Testing\TestCase
{
    const EMAIL = 'missing-app-role@example.com';

    protected $roles = [];
    protected $apps = [];
    protected $userId;

    public function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        Config::set('df.app_role_fallback', false);

        foreach (['server', 'default', 'empty'] as $name) {
            $this->roles[$name] = Role::create(['name' => "mar_role_$name", 'is_active' => true])->id;
        }
        foreach (['web' => null, 'server' => null, 'with_default' => 'default'] as $name => $role) {
            $this->apps[$name] = App::create([
                'name'      => "mar_app_$name",
                'api_key'   => bin2hex(random_bytes(32)),
                'is_active' => true,
                'type'      => 0,
                'role_id'   => $role ? $this->roles[$role] : null,
            ])->id;
        }
        $this->userId = User::create([
            'name'       => 'Missing Role',
            'first_name' => 'Missing',
            'last_name'  => 'Role',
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
        $userIds = User::whereEmail(static::EMAIL)->pluck('id');
        foreach (App::where('name', 'like', 'mar_app_%')->pluck('id') as $appId) {
            foreach ($userIds as $userId) {
                Cache::forget("app-$appId:user-$userId:missing_role_logged");
            }
        }
        UserAppRole::whereIn('user_id', $userIds)->delete();
        User::whereEmail(static::EMAIL)->delete();
        App::where('name', 'like', 'mar_app_%')->delete();
        Role::where('name', 'like', 'mar_role_%')->delete();
    }

    protected function assign($app, $role)
    {
        UserAppRole::create(['user_id' => $this->userId, 'app_id' => $this->apps[$app], 'role_id' => $this->roles[$role]]);
    }

    protected function through($app, $withUser = true)
    {
        Session::flush();
        Session::setSessionData($this->apps[$app], $withUser ? $this->userId : null);
    }

    public function testMessageNamesTheUserAndTheApp()
    {
        $this->assign('server', 'server');
        $this->through('web');

        $msg = Session::getMissingAppRoleMessage();
        $this->assertStringStartsWith(
            "No role is assigned to user '" . static::EMAIL . "' for app 'mar_app_web', and the app has no default role.",
            $msg
        );
        $this->assertStringContainsString('under Users', $msg);
        $this->assertStringContainsString('Role per App list', $msg);
    }

    public function testNoMessageWhenARoleApplies()
    {
        $this->assign('server', 'server');

        $this->through('server');
        $this->assertNull(Session::getMissingAppRoleMessage());

        $this->through('with_default');
        $this->assertNull(Session::getMissingAppRoleMessage());

        Config::set('df.app_role_fallback', true);
        $this->through('web');
        $this->assertNull(Session::getMissingAppRoleMessage());
    }

    public function testNoMessageWithoutASignedInUser()
    {
        $this->through('web', false);

        $this->assertNull(Session::getMissingAppRoleMessage());
    }

    public function testNoMessageForAdminWithoutRoles()
    {
        User::whereId($this->userId)->update(['is_sys_admin' => true]);
        $this->through('web');

        $this->assertTrue(Session::isSysAdmin());
        $this->assertNull(Session::getMissingAppRoleMessage());
    }

    public function testAdminWithRolesIsPointedToAdmins()
    {
        User::whereId($this->userId)->update(['is_sys_admin' => true]);
        $this->assign('server', 'server');
        $this->through('web');

        $msg = Session::getMissingAppRoleMessage();
        $this->assertStringStartsWith("No role is assigned to admin '" . static::EMAIL . "' for app 'mar_app_web'", $msg);
        $this->assertStringContainsString('under Admins', $msg);
    }

    public function testPermissionCheckExplainsTheMissingRole()
    {
        $this->assign('server', 'server');
        $this->through('web');

        try {
            Session::checkServicePermission('GET', 'system', 'user');
            $this->fail('Expected ForbiddenException');
        } catch (ForbiddenException $e) {
            $this->assertStringStartsWith("No role is assigned to user '" . static::EMAIL . "' for app 'mar_app_web'", $e->getMessage());
        }
        $this->assertFalse(Session::checkServicePermission('GET', 'system', 'user', 1, false));
    }

    public function testPermissionCheckWithARoleKeepsItsMessage()
    {
        $this->assign('web', 'empty');
        $this->through('web');

        $this->expectException(ForbiddenException::class);
        $this->expectExceptionMessage("GET access to component 'user' of service 'system' is not allowed by this user's role.");
        Session::checkServicePermission('GET', 'system', 'user');
    }

    /** Missing app role warnings logged while running the callback. */
    protected function warningsDuring(callable $callback)
    {
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$warnings) {
            if ('warning' === $event->level && str_contains($event->message, 'has roles for other apps')) {
                $warnings[] = $event;
            }
        });
        $callback();

        return $warnings;
    }

    public function testWarningIsLoggedOncePerUserAndApp()
    {
        $this->assign('server', 'server');

        $warnings = $this->warningsDuring(function () {
            $this->through('web');
            Session::getMissingAppRoleMessage();
            Session::getMissingAppRoleMessage();
            $this->through('with_default');
            Session::getMissingAppRoleMessage();
        });

        $this->assertCount(1, $warnings);
        $message = $warnings[0]->message;
        $this->assertStringContainsString(
            "User id {$this->userId} has roles for other apps but none for app 'mar_app_web'",
            $message
        );
        $this->assertStringContainsString("df:app-role-report --app='mar_app_web'", $message);
        $this->assertStringContainsString('DF_APP_ROLE_FALLBACK=true', $message);
        $this->assertSame(['app_id' => $this->apps['web'], 'user_id' => $this->userId], $warnings[0]->context);

        $warnings = $this->warningsDuring(function () {
            $this->through('server');
            UserAppRole::whereUserId($this->userId)->get()->each->delete();
            $this->assign('web', 'server');
            $this->through('server');
            Session::getMissingAppRoleMessage();
        });
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString("none for app 'mar_app_server'", $warnings[0]->message);
    }

    public function testNoWarningForUserWithoutRoles()
    {
        $warnings = $this->warningsDuring(function () {
            $this->through('web');
            $this->assertNotNull(Session::getMissingAppRoleMessage());
        });

        $this->assertCount(0, $warnings);
    }
}
