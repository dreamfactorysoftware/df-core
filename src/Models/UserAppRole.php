<?php
namespace DreamFactory\Core\Models;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * UserAppRole
 *
 * @property integer $user_id
 * @property integer $app_id
 * @property integer $role_id
 * @method static \Illuminate\Database\Query\Builder|UserAppRole whereUserId($value)
 * @method static \Illuminate\Database\Query\Builder|UserAppRole whereAppId($value)
 * @method static \Illuminate\Database\Query\Builder|UserAppRole whereRoleId($value)
 */
class UserAppRole extends BaseModel
{
    protected $table = 'user_to_app_to_role';

    protected $fillable = ['user_id', 'app_id', 'role_id'];

    protected $casts = [
        'id'      => 'integer',
        'user_id' => 'integer',
        'app_id'  => 'integer',
        'role_id' => 'integer'
    ];

    public $timestamps = false;

    /** @inheritdoc */
    public function validate($data, $throwException = true)
    {
        if (parent::validate($data)) {
            $userId = array_get($data, 'user_id');
            $appId = array_get($data, 'app_id');

            if ($userId && $appId) {
                $model = $this->whereAppId($appId)->whereUserId($userId)->first();

                if (!empty($model) && $model->id != array_get($data, 'id')) {
                    throw new BadRequestException('Multiple user-to-app-to-role assignment. You can only have a single user-to-app-to-role assignment.');
                }
            }

            return true;
        }

        return false;
    }

    public static function boot()
    {
        parent::boot();

        static::saved(
            function (UserAppRole $map) {
                // An assignment moved to another app or user no longer applies to the old pair.
                if ($map->wasChanged('app_id') || $map->wasChanged('user_id')) {
                    \Cache::forget(static::makeRoleIdCacheKey($map->getOriginal('app_id'), $map->getOriginal('user_id')));
                }
                static::setRoleIdByAppIdAndUserId($map->app_id, $map->user_id, $map->role_id);
            }
        );

        static::deleted(
            function (UserAppRole $map) {
                static::setRoleIdByAppIdAndUserId($map->app_id, $map->user_id, null);
            }
        );
    }

    /**
     * Returns the role assigned to the user for the app, if any.
     *
     * Use this primarily in middle-ware or where no session is established yet.
     * Once session is established, the role id is accessible via Session.
     *
     * @param int $app_id
     * @param int $user_id
     *
     * @return null|int The role id or null if the user has no role for the app
     */
    public static function getRoleIdByAppIdAndUserId($app_id, $user_id)
    {
        $cacheKey = static::makeRoleIdCacheKey($app_id, $user_id);
        $result = \Cache::remember($cacheKey, \Config::get('df.default_cache_ttl'),
            function () use ($app_id, $user_id) {
                try {
                    return static::whereAppId($app_id)->whereUserId($user_id)->value('role_id');
                } catch (ModelNotFoundException $ex) {
                    return null;
                }
            });

        return $result;
    }

    /**
     * Returns the role of the user's earliest role assignment, whatever its app, when the
     * df.app_role_fallback setting is on, otherwise null.
     *
     * Session uses it only when the user has no role for the app in use and that app has
     * no default role.
     *
     * @param int $user_id
     *
     * @return null|int
     */
    public static function getFallbackRoleIdByUserId($user_id)
    {
        if (empty($user_id) || !filter_var(\Config::get('df.app_role_fallback', false), FILTER_VALIDATE_BOOLEAN)) {
            return null;
        }

        return static::whereUserId($user_id)->orderBy('id')->value('role_id');
    }

    /**
     * @param $app_id
     * @param $user_id
     * @param $role_id
     */
    public static function setRoleIdByAppIdAndUserId($app_id, $user_id, $role_id)
    {
        $cacheKey = static::makeRoleIdCacheKey($app_id, $user_id);
        \Cache::put($cacheKey, $role_id, \Config::get('df.default_cache_ttl'));
    }

    /**
     * Cache key for the role assigned to the user for the app. Entries that earlier
     * releases cached under the key suffix ":role_id" are not read.
     *
     * @param $app_id
     * @param $user_id
     * @return string
     */
    public static function makeRoleIdCacheKey($app_id, $user_id)
    {
        return "app-$app_id:user-$user_id:app_role_id";
    }
}