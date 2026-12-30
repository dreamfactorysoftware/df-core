<?php

namespace DreamFactory\Core\Models;

use DreamFactory\Core\Components\KeyOverlap;
use DreamFactory\Core\Enums\AppTypes;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Utility\JWTUtilities;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use ServiceManager;

/**
 * App
 *
 * @property integer $id
 * @property string  $name
 * @property string  $api_key
 * @property string  $description
 * @property boolean $is_active
 * @property integer $role_id
 * @property integer $type
 * @property integer $storage_service_id
 * @property string  $storage_component
 * @property string  $path
 * @property string  $url
 * @property string  $created_date
 * @property string  $last_modified_date
 * @property string  $old_key_until UTC; an earlier key works beside api_key until then, or did (see KeyOverlap)
 * @method static Builder|App whereId($value)
 * @method static Builder|App whereName($value)
 * @method static Builder|App whereApiKey($value)
 * @method static Builder|App whereIsActive($value)
 * @method static Builder|App whereRoleId($value)
 * @method static Builder|App whereStorageServiceId($value)
 * @method static Builder|App whereCreatedDate($value)
 * @method static Builder|App whereLastModifiedDate($value)
 */
class App extends BaseSystemModel
{
    protected $table = 'app';

    protected $fillable = [
        'name',
        'api_key',
        'description',
        'is_active',
        'type',
        'path',
        'url',
        'storage_service_id',
        'storage_container',
        'requires_fullscreen',
        'allow_fullscreen_toggle',
        'toggle_location',
        'role_id'
    ];

    protected $appends = ['launch_url'];

    protected $casts = [
        'is_active'               => 'boolean',
        'requires_fullscreen'     => 'boolean',
        'allow_fullscreen_toggle' => 'boolean',
        'id'                      => 'integer',
        'role_id'                 => 'integer',
        'type'                    => 'integer',
        'storage_service_id'      => 'integer',
        'old_key_until'           => 'datetime:Y-m-d H:i:s',
    ];

    /**
     * Hours the present key goes on working when the next save() gives the app another one. None by default.
     *
     * @var int
     */
    public $oldKeyHours = 0;

    protected $rules = [
        'api_key' => 'min:64|alpha_num'
    ];

    public static function generateApiKey($name)
    {
        $string = gethostname() . $name . time();
        $key = hash('sha256', $string);

        return $key;
    }

    /**
     * @param       $record
     * @param array $params
     *
     * @return array
     */
    protected static function createInternal($record, $params = [])
    {
        try {
            /** @var App $model */
            $key = array_get($record, 'api_key');
            $uniqueKey = static::isApiKeyUnique($key);
            $model = static::create($record);
            if (empty($key) || !$uniqueKey) {
                $apiKey = static::generateApiKey($model->name);
                $model->api_key = $apiKey;
            }
            $model->save();
        } catch (\PDOException $e) {
            throw $e;
        }

        return static::buildResult($model, $params);
    }

    /**
     * Checks to see if an API Key is uniques or not
     *
     * @param $key string
     *
     * @return bool
     */
    public static function isApiKeyUnique($key)
    {
        $model = static::whereApiKey($key)->first(['id']);

        return empty($model) && (empty($key) || !KeyOverlap::isTaken((string)$key));
    }

    public function getLaunchUrlAttribute()
    {
        $launchUrl = '';
        switch ($this->type) {
            case AppTypes::STORAGE_SERVICE:
                if (!empty($this->storage_service_id)) {
                    $service = ServiceManager::getServiceNameById($this->storage_service_id);
                    if (!empty($service)) {
                        $launchUrl .= $service . '/';
                        if (!empty($this->storage_container)) {
                            $launchUrl .= trim($this->storage_container, '/');
                        }
                        if (!empty($this->path)) {
                            $launchUrl .= '/' . ltrim($this->path, '/');
                        }
                        $launchUrl = url($launchUrl);
                    }
                }
                break;

            case AppTypes::PATH:
                // Guard a null/empty path: Laravel's url() with no argument
                // returns the UrlGenerator object, not a string. That object
                // holds closures, so it breaks App::getCachedInfo() the moment
                // a serializing cache store (file/database) tries to cache the
                // app — every request under a headless, path-less app 500s.
                $launchUrl = !empty($this->path) ? url($this->path) : '';
                break;

            case AppTypes::URL:
                $launchUrl = $this->url;
                break;
        }

        return $launchUrl;
    }

    public static function boot()
    {
        parent::boot();

        static::saving(
            function (App $app){
                if ($app->exists && $app->isDirty('api_key')) {
                    if (null !== $until = KeyOverlap::untilAfterReplacing($app, (int)$app->oldKeyHours)) {
                        $app->old_key_until = $until;
                    }
                }
            }
        );

        static::saved(
            function (App $app){
                if (!$app->is_active) {
                    JWTUtilities::invalidateTokenByAppId($app->id);
                }
                \Cache::forget('app:' . $app->id);
                // A refreshed key must stop working at once, not when the cache expires.
                if ($app->wasChanged('api_key')) {
                    // Noted as no app's key for a minute.
                    \Cache::put('apikey2appid:' . $app->getOriginal('api_key'), 0, 60);
                    \Cache::forget('apikey2appid:' . $app->api_key);
                    if (KeyOverlap::available()) {
                        KeyOverlap::replaced($app, (string)$app->getOriginal('api_key'), (int)$app->oldKeyHours);
                    }
                    $app->oldKeyHours = 0;
                }
            }
        );

        static::deleted(
            function (App $app){
                JWTUtilities::invalidateTokenByAppId($app->id);
                \Cache::forget('app:' . $app->id);
                \Cache::forget('apikey2appid:' . $app->api_key);
                if (KeyOverlap::available()) {
                    KeyOverlap::forgetApp($app->id);
                }
            }
        );
    }

    /**
     * Returns app info cached, or reads from db if not present.
     * Pass in a key to return a portion/index of the cached data.
     *
     * @param int         $id
     * @param null|string $key
     * @param null        $default
     *
     * @return mixed|null
     */
    public static function getCachedInfo($id, $key = null, $default = null)
    {
        $cacheKey = 'app:' . $id;
        try {
            $result = \Cache::remember($cacheKey, \Config::get('df.default_cache_ttl'), function () use ($id){
                $app = App::whereId($id)->first();

                if (empty($app)) {
                    throw new NotFoundException("App not found.");
                }

                if (!$app->is_active) {
                    // Also reached without a key in the call, e.g. by a scheduled task set to run as an app.
                    throw new ForbiddenException(
                        'The API key (app) used for this call is switched off. An administrator can switch it on again.'
                    );
                }

                return $app->toArray();
            });

            if (is_null($result)) {
                return $default;
            }
        } catch (ModelNotFoundException $ex) {
            return $default;
        }

        if (is_null($key)) {
            return $result;
        }

        return (isset($result[$key]) ? $result[$key] : $default);
    }

    /**
     * Use this primarily in middle-ware or where no session is established yet.
     *
     * @param string $api_key
     * @param int    $app_id
     */
    public static function setApiKeyToAppId($api_key, $app_id)
    {
        $cacheKey = 'apikey2appid:' . $api_key;
        \Cache::put($cacheKey, $app_id, \Config::get('df.default_cache_ttl'));
    }

    /**
     * Use this primarily in middle-ware or where no session is established yet.
     *
     * @param string $api_key
     *
     * @return int The app id
     */
    public static function getAppIdByApiKey($api_key)
    {
        return static::resolveApiKey($api_key)['app_id'] ?? null;
    }

    /**
     * The app of an API key: its current key, or an earlier one that still works beside it.
     *
     * @param string $api_key
     *
     * @return array{app_id: int, old_key_id: int|null}|null old_key_id is set for an earlier key
     */
    public static function resolveApiKey($api_key)
    {
        // API keys are strings; any other value is treated as no key.
        if (!is_string($api_key) || empty($api_key)) {
            return null;
        }
        $cacheKey = 'apikey2appid:' . $api_key;
        if (!empty($id = \Cache::get($cacheKey))) {
            return ['app_id' => $id, 'old_key_id' => null];
        }
        // Asked before the database, so that calls with an earlier key are as quick as others.
        if (null !== $found = KeyOverlap::find($api_key)) {
            return $found;
        }
        $found = KeyOverlap::look($api_key);
        if (null !== $found && null === $found['old_key_id']) {
            \Cache::add($cacheKey, $found['app_id'], \Config::get('df.default_cache_ttl'));
        }

        return $found;
    }

    /**
     * Use this primarily in middle-ware or where no session is established yet.
     *
     * @param int $id
     *
     * @return string|null The API key for the designated app or null if not found
     */
    public static function getApiKeyByAppId($id)
    {
        if (!empty($id)) {
            // use local app caching
            $key = static::getCachedInfo($id, 'api_key', null);
            if (!is_null($key)) {
                static::setApiKeyToAppId($key, $id);

                return $key;
            }
        }

        return null;
    }

    protected static function getModelFromTable($table)
    {
        if ('lookup' === $table) {
            return AppLookup::class;
        }

        return parent::getModelFromTable($table);
    }
}