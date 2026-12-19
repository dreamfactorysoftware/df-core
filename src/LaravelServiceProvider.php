<?php

namespace DreamFactory\Core;

use DreamFactory\Core\Commands\ClearAllFileCache;
use DreamFactory\Core\Commands\Env;
use DreamFactory\Core\Commands\HomesteadConfig;
use DreamFactory\Core\Commands\Import;
use DreamFactory\Core\Commands\ImportPackage;
use DreamFactory\Core\Commands\Request;
use DreamFactory\Core\Commands\Setup;
use DreamFactory\Core\Commands\Stats;
use DreamFactory\Core\Components\DbSchemaExtensions;
use DreamFactory\Core\Database\Connectors\SQLiteConnector;
use DreamFactory\Core\Facades\DbSchemaExtensions as DbSchemaExtensionsFacade;
use DreamFactory\Core\Facades\ServiceManager as ServiceManagerFacade;
use DreamFactory\Core\Facades\SystemTableModelMapper as SystemTableModelMapperFacade;
use DreamFactory\Core\Handlers\Events\ServiceEventHandler;
use DreamFactory\Core\Http\Middleware\AccessCheck;
use DreamFactory\Core\Http\Middleware\AuthCheck;
use DreamFactory\Core\Http\Middleware\FirstUserCheck;
use DreamFactory\Core\Http\Middleware\TraceResponse;
use DreamFactory\Core\Http\Middleware\VerbOverrides;
use DreamFactory\Core\Models\BaseModel;
use DreamFactory\Core\Models\SystemTableModelMapper;
use DreamFactory\Core\Providers\CorsServiceProvider;
use DreamFactory\Core\Services\ServiceManager;
use DreamFactory\Core\Statistics\Config as StatsConfig;
use DreamFactory\Core\Statistics\ConsoleSink;
use DreamFactory\Core\Statistics\Recorder;
use DreamFactory\Core\Statistics\StatContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use MongoDB\Laravel\MongoDBServiceProvider;

class LaravelServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application events.
     *
     */
    public function boot()
    {
        // Force HTTPS if configured in environment
        if (env('FORCE_HTTPS', false)) {
            URL::forceScheme('https');
        }

        // add our df config
        $configPath = __DIR__ . '/../config/df.php';
        if (function_exists('config_path')) {
            $publishPath = config_path('df.php');
        } else {
            $publishPath = base_path('config/df.php');
        }
        $this->publishes([$configPath => $publishPath], 'config');

        $this->registerStatistics();

        $this->addAliases();

        $this->addMiddleware();

        $this->registerOtherProviders();

        // add routes (loadRoutesFrom handles the route-cache check internally)
        $this->loadRoutesFrom(__DIR__ . '/../routes/routes.php');
        $this->loadRoutesFrom(__DIR__ . '/../routes/stats.php');

        // add commands, https://laravel.com/docs/5.4/packages#commands
        $this->addCommands();

        // add migrations, https://laravel.com/docs/5.4/packages#resources
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // subscribe to all listened to events
        Event::subscribe(new ServiceEventHandler());

        // Invalidate cached system table schemas whenever migrations actually
        // run (package upgrades adding config-table columns). MigrationsEnded
        // only fires when pending migrations executed; NoPendingMigrations
        // fires otherwise. Keeps GET system/service_type config_schema fresh
        // after a deploy without any cache:clear.
        Event::listen(MigrationsEnded::class, function () {
            try {
                BaseModel::bumpSchemaVersion();
            } catch (\Throwable $e) {
                // Cache invalidation failure must never fail the migration run;
                // the TTL backstop on the schema caches covers us.
                \Log::warning('Failed to bump schema cache version after migrations: ' . $e->getMessage());
            }
        });
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        // PHP 8.5 + Laravel 13 unserialize-time autoload race fix.
        //
        // Many df-core / df-database / df-* code paths cache typed objects
        // (TableSchema, ColumnSchema, RelationSchema, Eloquent\Collection,
        // CorsConfig models, etc.) via Cache::remember*. On a cache hit the
        // backing store calls unserialize() to rehydrate the payload — and on
        // PHP 8.5 there's a class-load race where the schema/model classes
        // aren't yet known to the autoloader at that exact moment, so PHP
        // returns __PHP_Incomplete_Class. Subsequent property/method access
        // on those instances fatals with errors like:
        //
        //   "tried to access a property on an incomplete object — please
        //   ensure that the class definition X was loaded before
        //   unserialize() gets called"
        //
        // We force-load the classes most commonly cached as objects up front,
        // before any other ServiceProvider can read from the cache. This is a
        // no-op on PHP 8.3 / Laravel 11 where the same class-load order
        // happened to be safe.
        class_exists(\Illuminate\Database\Eloquent\Collection::class);
        class_exists(\DreamFactory\Core\Database\Schema\TableSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\ColumnSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\RelationSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\NamedResourceSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\FunctionSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\ProcedureSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\ParameterSchema::class);
        class_exists(\DreamFactory\Core\Database\Schema\RoutineSchema::class);

        // Register MongoDB provider first (gated — package is optional)
        if (class_exists(MongoDBServiceProvider::class)) {
            $this->app->register(MongoDBServiceProvider::class);
        }

        // merge in df config, https://laravel.com/docs/5.4/packages#resources
        $this->mergeConfigFrom(__DIR__ . '/../config/df.php', 'df');

        $this->registerServices();
        $this->registerExtensions();
    }

    /**
     * Request statistics: arm the recorder for web requests and keep console state per queued job.
     */
    protected function registerStatistics()
    {
        try {
            if ($this->app->runningInConsole()) {
                // queue:work runs many jobs in one process; each job starts with empty request statistics state
                $reset = function () {
                    try {
                        if (StatContext::snapshot()['depth'] === 0) {
                            ConsoleSink::flush();
                            StatContext::reset();
                        }
                    } catch (\Throwable $e) {
                        \DreamFactory\Core\Statistics\Guard::caught('job', $e);
                    }
                };
                Event::listen(JobProcessing::class, $reset);
                Event::listen(JobProcessed::class, $reset);
                Event::listen(JobFailed::class, $reset);
                // where cron runs schedule:run. In the background, so the other scheduled tasks never wait for it; no
                // overlap lock (it would need the cache store; the run lock and the rollup lease prevent overlaps)
                $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                    try {
                        if (StatsConfig::enabled()) {
                            $schedule->command('df:stats rollup --scheduled')->everyFiveMinutes()->runInBackground();
                        }
                    } catch (\Throwable $e) {
                    }
                });
            } else {
                // the request path needs only Recorder and StatContext: their files are loaded directly (no
                // autoloader lookups; Recorder::arm() loads StatContext when it arms)
                if (!class_exists(Recorder::class, false)) {
                    require_once __DIR__ . '/Statistics/Recorder.php';
                }
                if (Recorder::enabled()) {
                    Recorder::arm();
                    Event::listen(RequestHandled::class, [Recorder::class, 'onRequestHandled']);
                }
            }
        } catch (\Throwable $e) {
            // request statistics never prevent the application from starting
        }
    }

    protected function addAliases()
    {
        $this->app->alias('df.service', ServiceManager::class);
        $this->app->alias('df.system.table_model_map', SystemTableModelMapper::class);
        $this->app->alias('df.db.schema', DbSchemaExtensions::class);

        // DreamFactory Specific Facades...
        $loader = AliasLoader::getInstance();
        $loader->alias('ServiceManager', ServiceManagerFacade::class);
        $loader->alias('SystemTableModelMapper', SystemTableModelMapperFacade::class);
        $loader->alias('DbSchemaExtensions', DbSchemaExtensionsFacade::class);
    }

    /**
     * Register any middleware aliases.
     *
     * @return void
     */
    protected function addMiddleware()
    {
        Route::aliasMiddleware('df.trace', TraceResponse::class);
        Route::aliasMiddleware('df.auth_check', AuthCheck::class);
        Route::aliasMiddleware('df.access_check', AccessCheck::class);
        Route::aliasMiddleware('df.verb_override', VerbOverrides::class);

        /** Add the first user check to the web group (gated — `web` may not be defined in API-only apps) */
        if (Route::hasMiddlewareGroup('web')) {
            Route::prependMiddlewareToGroup('web', FirstUserCheck::class);
        }

        $middleware = [
            'df.trace',
            'df.verb_override',
            'df.auth_check',
            'df.access_check'
        ];

        if (Route::hasMiddlewareGroup('df.api')) {
            $apiMiddleware = Arr::get(Route::getMiddlewareGroups(), 'df.api');
            $middleware = array_merge($middleware, $apiMiddleware);
        }
        Route::middlewareGroup('df.api', $middleware);
    }

    protected function addCommands()
    {
        $this->commands([
            ClearAllFileCache::class,
            Env::class,
            HomesteadConfig::class,
            Import::class,
            ImportPackage::class,
            Request::class,
            Setup::class,
            Stats::class,
        ]);
    }

    protected function registerServices()
    {
        // The service manager is used to resolve various services and service types.
        // It also implements the resolver interface which may be used by other components adding service types.
        $this->app->singleton('df.service', function ($app) {
            return new ServiceManager($app);
        });

        // The system table-model mapper is used to resolve various system tables to models.
        // It also implements the resolver interface which may be used by other components adding system table mappings.
        $this->app->singleton('df.system.table_model_map', function ($app) {
            return new SystemTableModelMapper($app);
        });

        // The database schema extension manager is used to resolve various database schema extensions.
        // It also implements the resolver interface which may be used by other components adding schema extensions.
        $this->app->singleton('df.db.schema', function ($app) {
            return new DbSchemaExtensions($app);
        });
    }

    protected function registerExtensions()
    {
        // Add our database drivers.
        $this->app->resolving('db', function (DatabaseManager $db) {
            $db->extend('sqlite', function ($config, $name) {
                $config = Arr::add($config, 'name', $name);
                $connector = new SQLiteConnector();
                $connection = $connector->connect($config);

                return new SQLiteConnection($connection, $config["database"], $config["prefix"], $config);
            });
        });
    }

    protected function registerOtherProviders()
    {
        // use CORS (gated — Laravel HandleCors middleware ships in framework so the
        // provider class is always available, but keep the gate symmetric/defensive)
        if (class_exists(CorsServiceProvider::class)) {
            $this->app->register(CorsServiceProvider::class);
        }
    }
}
