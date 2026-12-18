<?php

use DreamFactory\Core\Commands\AppRoleReport;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Schema\Blueprint;

/**
 * df:app-role-report lists users, and scheduled tasks that run as a user, that have no role
 * assigned for an app, with the role 7.x releases used and the role used now.
 */
class AppRoleReportTest extends \DreamFactory\Core\Testing\TestCase
{
    protected $roles = [];
    protected $apps = [];
    protected $users = [];
    protected $createdTaskTable = false;
    protected $createdSignInField = false;

    public function setUp(): void
    {
        parent::setUp();

        $this->cleanUp();
        Config::set('df.app_role_fallback', false);

        foreach (['web', 'server', 'default'] as $name) {
            $this->roles[$name] = Role::create(['name' => "arp_role_$name", 'is_active' => true])->id;
        }
        foreach (['web' => null, 'server' => null, 'other' => null, 'with_default' => 'default'] as $name => $role) {
            $this->apps[$name] = App::create([
                'name'      => "arp_app_$name",
                'api_key'   => bin2hex(random_bytes(32)),
                'is_active' => true,
                'type'      => 0,
                'role_id'   => $role ? $this->roles[$role] : null,
            ])->id;
        }
        foreach (['two_roles' => true, 'default_only' => true, 'none' => true, 'inactive' => false] as $name => $active) {
            $this->users[$name] = User::create([
                'name'      => "arp $name",
                'email'     => "arp-$name@example.com",
                'is_active' => $active,
            ])->id;
        }
        // Earliest assignment first.
        $this->assign('two_roles', 'server', 'server');
        $this->assign('two_roles', 'web', 'web');
        $this->assign('default_only', 'server', 'default');
        $this->assign('inactive', 'server', 'server');
    }

    public function tearDown(): void
    {
        $this->cleanUp();
        if ($this->createdTaskTable) {
            Schema::dropIfExists('scheduler_tasks');
        }
        if ($this->createdSignInField) {
            Schema::table('user', function (Blueprint $t) {
                $t->dropColumn('oauth_provider');
            });
        }
        Config::set('df.app_role_fallback', false);
        Session::flush();

        parent::tearDown();
    }

    protected function cleanUp()
    {
        if (Schema::hasTable('scheduler_tasks')) {
            DB::table('scheduler_tasks')->where('name', 'like', 'arp_task_%')->delete();
        }
        // Model deletes, so cached role and app information is cleared as well.
        $userIds = User::where('email', 'like', 'arp-%@example.com')->pluck('id');
        UserAppRole::whereIn('user_id', $userIds)->get()->each->delete();
        User::whereIn('id', $userIds)->get()->each->delete();
        App::where('name', 'like', 'arp_app_%')->get()->each->delete();
        Role::where('name', 'like', 'arp_role_%')->get()->each->delete();
    }

    protected function assign($user, $app, $role)
    {
        UserAppRole::create(
            ['user_id' => $this->users[$user], 'app_id' => $this->apps[$app], 'role_id' => $this->roles[$role]]
        );
    }

    /** Users listed for the app: user id => [7.x role id, role id now]. */
    protected function listed($app)
    {
        $report = collect((new AppRoleReport())->usersWithoutAppRole())->firstWhere('app_id', $this->apps[$app]);
        $this->assertNotNull($report);
        $users = [];
        foreach ($report['users'] as $user) {
            if (in_array($user['user_id'], $this->users, true)) {
                $this->assertSame($user['role_id'], $user['current_role_id']);
                $users[$user['user_id']] = [$user['previous_role_id'], $user['role_id']];
            }
        }

        return $users;
    }

    protected function useTaskTable()
    {
        if (!Schema::hasTable('scheduler_tasks')) {
            Schema::create('scheduler_tasks', function (Blueprint $t) {
                $t->increments('id');
                $t->string('name', 64)->unique();
                $t->boolean('is_active')->default(0);
                $t->integer('service_id')->unsigned();
                $t->integer('app_id')->unsigned()->nullable();
                $t->integer('user_id')->unsigned()->nullable();
                $t->integer('verb_mask')->unsigned()->default(1);
            });
            $this->createdTaskTable = true;
        }
    }

    /** Records the provider an OAuth service sets on the users it creates. */
    protected function setSignInService($user, $provider)
    {
        if (!Schema::hasColumn('user', 'oauth_provider')) {
            Schema::table('user', function (Blueprint $t) {
                $t->string('oauth_provider', 50)->nullable();
            });
            $this->createdSignInField = true;
        }
        DB::table('user')->where('id', $this->users[$user])->update(['oauth_provider' => $provider]);
    }

    protected function addTask($name, $app, $user)
    {
        DB::table('scheduler_tasks')->insert([
            'name'       => "arp_task_$name",
            'is_active'  => true,
            'service_id' => Service::whereName('system')->value('id'),
            'app_id'     => $app ? $this->apps[$app] : null,
            'user_id'    => $user ? $this->users[$user] : null,
            'verb_mask'  => 1,
        ]);
    }

    public function testUserWithoutARoleForTheAppIsListedWithBothRoles()
    {
        $this->assertSame(
            [$this->roles['server'], null],
            $this->listed('other')[$this->users['two_roles']]
        );
        $this->assertSame(
            [$this->roles['server'], $this->roles['default']],
            $this->listed('with_default')[$this->users['two_roles']]
        );
    }

    public function testUserWithARoleForTheAppIsNotListed()
    {
        $this->assertArrayNotHasKey($this->users['two_roles'], $this->listed('server'));
        $this->assertArrayNotHasKey($this->users['two_roles'], $this->listed('web'));
    }

    public function testUserWhoseRoleDoesNotChangeIsNotListed()
    {
        // The app's default role is the role of the user's earliest assignment.
        $this->assertArrayNotHasKey($this->users['default_only'], $this->listed('with_default'));
        $this->assertSame([$this->roles['default'], null], $this->listed('other')[$this->users['default_only']]);
    }

    public function testUsersWithoutAssignmentsAndInactiveUsersAreNotListed()
    {
        foreach (array_keys($this->apps) as $app) {
            $listed = $this->listed($app);
            $this->assertArrayNotHasKey($this->users['none'], $listed);
            $this->assertArrayNotHasKey($this->users['inactive'], $listed);
        }
    }

    public function testListedRolesMatchSessionResolution()
    {
        foreach ([false, true] as $setting) {
            Config::set('df.app_role_fallback', $setting);
            $report = collect((new AppRoleReport())->usersWithoutAppRole());
            foreach (['other' => 2, 'with_default' => 1] as $app => $count) {
                $users = collect($report->firstWhere('app_id', $this->apps[$app])['users'])
                    ->whereIn('user_id', array_values($this->users));
                $this->assertCount($count, $users);
                foreach ($users as $user) {
                    Session::flush();
                    Session::setSessionData($this->apps[$app], $user['user_id']);
                    $this->assertSame($user['current_role_id'], Session::getRoleId());
                    $expected = ($setting && 'other' === $app) ? $user['previous_role_id'] : $user['role_id'];
                    $this->assertSame($expected, $user['current_role_id']);
                }
            }
        }
    }

    public function testRunAsTasksWithoutARoleForTheTaskAppAreListed()
    {
        $this->useTaskTable();
        $this->addTask('other', 'other', 'two_roles');
        $this->addTask('server', 'server', 'two_roles');
        $this->addTask('with_default', 'with_default', 'two_roles');
        $this->addTask('no_assignments', 'other', 'none');
        $this->addTask('app_only', 'other', null);

        $tasks = function () {
            return collect((new AppRoleReport())->runAsTasksWithoutAppRole())
                ->filter(function ($task) { return str_starts_with($task['task'], 'arp_task_'); })
                ->mapWithKeys(function ($task) {
                    return [$task['task'] => [$task['previous_role_id'], $task['current_role_id']]];
                })
                ->all();
        };

        $this->assertSame([
            'arp_task_other'        => [$this->roles['server'], null],
            'arp_task_with_default' => [$this->roles['server'], $this->roles['default']],
        ], $tasks());

        // With the setting on, the task on the app without a default role keeps the 7.x role.
        Config::set('df.app_role_fallback', true);
        $this->assertSame([
            'arp_task_other'        => [$this->roles['server'], $this->roles['server']],
            'arp_task_with_default' => [$this->roles['server'], $this->roles['default']],
        ], $tasks());
    }

    public function testUsersWithASignInServiceAreMarked()
    {
        $this->setSignInService('two_roles', 'arp_provider');
        $this->useTaskTable();
        $this->addTask('other', 'other', 'two_roles');
        $this->addTask('default_only', 'other', 'default_only');

        $report = collect((new AppRoleReport())->usersWithoutAppRole())->firstWhere('app_id', $this->apps['other']);
        $services = collect($report['users'])->pluck('sign_in_service', 'user_id');
        $this->assertSame('arp_provider', $services[$this->users['two_roles']]);
        $this->assertNull($services[$this->users['default_only']]);

        $tasks = collect((new AppRoleReport())->runAsTasksWithoutAppRole())->keyBy('task');
        $this->assertSame('arp_provider', $tasks['arp_task_other']['sign_in_service']);
        $this->assertNull($tasks['arp_task_default_only']['sign_in_service']);

        $this->assertSame(0, Artisan::call('df:app-role-report', ['--app' => ['arp_app_other']]));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/arp-two_roles@example\.com\s*\|\s*arp_provider\s*\|/', $output);
        $this->assertStringContainsString('Role per App list', $output);
        $this->assertStringContainsString('Sign-in provider', $output);
        $this->assertStringContainsString('the Role per App list is not used', $output);
    }

    public function testCommandListsUsersOfAnApp()
    {
        $this->assertSame(0, Artisan::call('df:app-role-report', ['--app' => ['arp_app_other']]));
        $output = Artisan::output();
        $this->assertStringContainsString('arp-two_roles@example.com', $output);
        $this->assertStringContainsString('arp_role_server', $output);
        $this->assertStringNotContainsString('arp-none@example.com', $output);

        $this->assertSame(0, Artisan::call('df:app-role-report'));
        $this->assertStringContainsString('arp_app_with_default', Artisan::output());

        $this->assertSame(1, Artisan::call('df:app-role-report', ['--app' => ['arp_app_missing']]));
    }
}
