<?php

namespace DreamFactory\Core\Commands;

use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lists the users, and the scheduled tasks that run as a user, whose role for an app changed with
 * per-app role resolution: they have no role assigned for the app, so they get the app's default
 * role (or none) instead of the role from their earliest assignment for another app, which 7.x
 * releases used. Read only.
 */
class AppRoleReport extends Command
{
    /** @inheritdoc */
    protected $signature = 'df:app-role-report
                            {--app=* : List the users of these apps (app names)}';

    /** @inheritdoc */
    protected $description = 'List users and scheduled tasks that have no role assigned for an app';

    /** Label for no role. */
    const NONE = '(none)';

    /** User fields that record the OAuth, OpenID Connect, Azure AD, LDAP or SAML service a user signs in through. */
    const SIGN_IN_FIELDS = ['oauth_provider', 'saml', 'adldap'];

    public function handle()
    {
        $roles = Role::pluck('name', 'id')->all();
        $name = function ($roleId) use ($roles) {
            return empty($roleId) ? static::NONE : ($roles[$roleId] ?? "#$roleId");
        };

        $this->line(
            'A user gets the role assigned to them for the app in use, otherwise the app\'s default role. ' .
            'Listed below: users who have roles for other apps but none for an app, and so get a different ' .
            'role through it than in 7.x releases (which used their earliest role assignment).'
        );
        if (filter_var(config('df.app_role_fallback', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->warn(
                'DF_APP_ROLE_FALLBACK is on: users listed for apps without a default role keep the role ' .
                'used in 7.x only while the setting is on.'
            );
        }
        $this->line('');

        $status = 0;
        $apps = $this->usersWithoutAppRole();
        $requested = (array)$this->option('app');
        if (empty($requested)) {
            $rows = [];
            foreach ($apps as $app) {
                $rows[] = [
                    $app['app'],
                    $name($app['default_role_id']),
                    count($app['users']),
                    count(array_filter(array_column($app['users'], 'sign_in_service'))),
                ];
            }
            $this->table(['App', 'Default role', 'Users', 'Users with a sign-in provider'], $rows);
            $this->line('Use --app=<name> to list the users of an app.');
        } else {
            foreach ($requested as $appName) {
                $app = collect($apps)->firstWhere('app', $appName);
                if (null === $app) {
                    $this->error("App '$appName' not found.");
                    $status = 1;
                    continue;
                }
                $this->line("App '$appName', default role " . $name($app['default_role_id']) . ':');
                $rows = [];
                foreach ($app['users'] as $user) {
                    $rows[] = [
                        $user['user'],
                        $user['sign_in_service'] ?? '',
                        $name($user['previous_role_id']),
                        $name($user['current_role_id']),
                    ];
                }
                $this->rows(['User', 'Sign-in provider', 'Role in 7.x', 'Role now'], $rows);
            }
        }

        $tasks = $this->runAsTasksWithoutAppRole();
        if (null !== $tasks) {
            $this->line('');
            $this->line('Scheduled tasks that run as a user who has no role assigned for the task\'s app:');
            $rows = [];
            foreach ($tasks as $task) {
                $rows[] = [
                    $task['task'],
                    $task['is_active'] ? 'yes' : 'no',
                    $task['app'],
                    $task['user'],
                    $task['sign_in_service'] ?? '',
                    $name($task['previous_role_id']),
                    $name($task['current_role_id']),
                ];
            }
            $this->rows(['Task', 'Active', 'App', 'User', 'Sign-in provider', 'Role in 7.x', 'Role now'], $rows);
        }

        $this->line('');
        $this->line(
            'To keep a role, assign it to the user for the app (Users > Roles), or choose an app the user ' .
            'has a role for.'
        );
        $this->line(
            'Users with a sign-in provider get their roles from that service each time they sign in (Google, ' .
            'OpenID Connect and Azure AD services replace all of the user\'s role assignments; other services ' .
            'replace those for the apps in their Role per App list). For these users, add the app (for ' .
            'example admin, api_docs, file_manager or a task\'s app) to the service\'s Role per App list: a ' .
            'role assigned under Users can be replaced at their next sign-in.'
        );
        $this->line(
            'A service\'s default role is given for every app. On Google, OpenID Connect and Azure AD services ' .
            'a default role, or a role from group mapping, is given for every app and the Role per App list is ' .
            'not used; on other services the default role is given for every app the list does not name.'
        );
        $this->line(
            'The sign-in provider is the type of service (for example google, openid_connect, azure-ad, saml or ' .
            'ldap). Where the user\'s email has a +<name> part before the @, <name> is the service name.'
        );
        $this->line(
            'A role assigned to a user for an app applies to every call that user makes with that app\'s API ' .
            'key. Assign end users roles for the apps they use.'
        );
        $this->line(
            'DF_APP_ROLE_FALLBACK=true restores the 7.x lookup for every app and is meant only for a transition.'
        );

        return $status;
    }

    /** Prints the rows as a table, or "None." when there are none. */
    protected function rows(array $headers, array $rows)
    {
        if (empty($rows)) {
            $this->line('None.');
        } else {
            $this->table($headers, $rows);
        }
    }

    /**
     * For every app: the active users who have role assignments but none for the app, and whose
     * role through the app differs from the role 7.x releases used.
     *
     * @return array List of ['app_id', 'app', 'default_role_id', 'users' => [['user_id', 'user',
     *               'sign_in_service', 'previous_role_id', 'role_id', 'current_role_id'], ...]], ordered
     *               by app id.
     */
    public function usersWithoutAppRole()
    {
        $assignments = $this->assignmentsByUser();
        $users = $this->userInfo(
            User::where('is_active', true)->whereIn('id', UserAppRole::select('user_id'))->orderBy('id')
        );

        $result = [];
        foreach (App::orderBy('id')->get(['id', 'name', 'role_id']) as $app) {
            $listed = [];
            foreach ($users as $userId => $user) {
                if (!isset($assignments[$userId])) {
                    continue;
                }
                $change = $this->roleChange($assignments[$userId], $app->id, $app->role_id);
                if (null !== $change) {
                    $listed[] = ['user_id' => $userId] + $user + $change;
                }
            }
            $result[] = [
                'app_id'          => $app->id,
                'app'             => $app->name,
                'default_role_id' => $app->role_id,
                'users'           => $listed,
            ];
        }

        return $result;
    }

    /**
     * Scheduled tasks (df-scheduler) that run as a user whose role through the task's app differs
     * from the role 7.x releases used.
     *
     * @return array|null List of ['task_id', 'task', 'is_active', 'app', 'user', 'sign_in_service',
     *                    'previous_role_id', 'role_id', 'current_role_id'], or null when scheduled tasks
     *                    have no run-as identity.
     */
    public function runAsTasksWithoutAppRole()
    {
        if (!Schema::hasTable('scheduler_tasks') ||
            !Schema::hasColumn('scheduler_tasks', 'app_id') ||
            !Schema::hasColumn('scheduler_tasks', 'user_id')
        ) {
            return null;
        }

        $tasks = DB::table('scheduler_tasks')
            ->whereNotNull('app_id')
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get(['id', 'name', 'is_active', 'app_id', 'user_id']);
        $assignments = $this->assignmentsByUser();
        $apps = App::whereIn('id', $tasks->pluck('app_id')->unique())->get(['id', 'name', 'role_id'])->keyBy('id');
        $users = $this->userInfo(User::whereIn('id', $tasks->pluck('user_id')->unique()));

        $result = [];
        foreach ($tasks as $task) {
            $app = $apps->get($task->app_id);
            if (null === $app || !isset($assignments[$task->user_id])) {
                continue;
            }
            $change = $this->roleChange($assignments[$task->user_id], $app->id, $app->role_id);
            if (null !== $change) {
                $user = $users[$task->user_id] ?? ['user' => "#{$task->user_id}", 'sign_in_service' => null];
                $result[] = [
                    'task_id'   => (int)$task->id,
                    'task'      => $task->name,
                    'is_active' => (bool)$task->is_active,
                    'app'       => $app->name,
                ] + $user + $change;
            }
        }

        return $result;
    }

    /**
     * Email and sign-in service of the users the query selects: user id => ['user' => email,
     * 'sign_in_service' => provider recorded by an OAuth, OpenID Connect, Azure AD, LDAP or SAML
     * service, or null].
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     *
     * @return array
     */
    protected function userInfo($query)
    {
        $table = (new User())->getTable();
        $fields = array_values(array_filter(static::SIGN_IN_FIELDS, function ($field) use ($table) {
            return Schema::hasColumn($table, $field);
        }));

        $users = [];
        foreach ($query->toBase()->get(array_merge(['id', 'email'], $fields)) as $row) {
            $service = null;
            foreach ($fields as $field) {
                if (!empty($row->$field)) {
                    $service = (string)$row->$field;
                    break;
                }
            }
            $users[$row->id] = ['user' => $row->email, 'sign_in_service' => $service];
        }

        return $users;
    }

    /**
     * Role assignments of every user that has any: user id => ['first' => role id of the earliest
     * assignment, 'apps' => [app id => role id]].
     *
     * @return array
     */
    protected function assignmentsByUser()
    {
        $users = [];
        foreach (UserAppRole::orderBy('id')->toBase()->get(['user_id', 'app_id', 'role_id']) as $row) {
            $users[$row->user_id]['first'] ??= (int)$row->role_id;
            $users[$row->user_id]['apps'][$row->app_id] = (int)$row->role_id;
        }

        return $users;
    }

    /**
     * For a user calling through an app they have no role assigned for: the role 7.x releases
     * used, the role with DF_APP_ROLE_FALLBACK off, and the role used now (the 7.x role while the
     * setting is on and the app has no default role). Null when the user has a role for the app
     * or the role with the setting off is the 7.x role.
     *
     * @param array    $assignments Entry of assignmentsByUser()
     * @param int      $appId
     * @param int|null $appRoleId   Default role of the app
     *
     * @return array|null ['previous_role_id' => int, 'role_id' => int|null, 'current_role_id' => int|null]
     */
    protected function roleChange(array $assignments, $appId, $appRoleId)
    {
        if (isset($assignments['apps'][$appId])) {
            return null;
        }
        $roleId = empty($appRoleId) ? null : (int)$appRoleId;
        if ($roleId === $assignments['first']) {
            return null;
        }
        $fallback = (null === $roleId) &&
            filter_var(config('df.app_role_fallback', false), FILTER_VALIDATE_BOOLEAN);

        return [
            'previous_role_id' => $assignments['first'],
            'role_id'          => $roleId,
            'current_role_id'  => $fallback ? $assignments['first'] : $roleId,
        ];
    }
}
