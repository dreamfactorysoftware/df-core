<?php

namespace DreamFactory\Core\Statistics;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Records every inbound HTTP request once, as one line (plus one line per kind of internal call it made) appended
 * to the node's segment file at the end of the request.
 *
 * arm() runs at boot and registers a shutdown function; onRequestHandled() keeps the request and response objects
 * when Laravel has a response; onShutdown() classifies the request, decides the final status and writes. The
 * shutdown function also covers requests that never reach RequestHandled (fatal errors, exit, exceptions inside
 * streamed responses). On php-fpm the shutdown work runs after the response has been sent. Nothing here reads or
 * writes the database, the cache store or the network, and nothing here changes how the request is handled.
 *
 * Everything an ordinary request needs is in this one class (with StatContext for the markers), and the service
 * provider loads both files directly: the request classification table, the v1 line encoder, the node identity and
 * the segment append are defined here, and Classifier, LineFormat, NodeIdentity, SegmentWriter and Config use these
 * definitions. That includes everything done when the storage is slow, full or does not answer (see append()): a class
 * read from a disk that hangs would keep the worker waiting. Only a new segment and an internal-call header load other
 * classes.
 */
final class Recorder
{
    // ---- v1 line format (LineFormat) -----------------------------------------------------------------------------

    public const KIND_ENTRY = 'e';
    public const KIND_INNER = 'i';
    public const KIND_SCRIPT = 'x';

    // flags (bit field)
    public const HOP_INVALID = 1;
    public const UNMARKED_LOOPBACK = 2;
    public const NO_REQUEST_HANDLED = 4;
    public const STREAM_STATUS = 8;
    public const HOP_UNTRUSTED_BASE = 16;
    public const HOP_ORPHAN = 32;
    public const FALLBACK_SAMPLED = 64;
    public const UNRESOLVED_SERVICE = 128;

    /**
     * Request classes of external entry lines, in bits 8-14 of flags (0 = not classified; internal, script and
     * console lines and lines of older versions carry 0). Bit 15 is never used: flags is a signed smallint on
     * PostgreSQL and SQL Server.
     */
    public const AGENT_SHIFT = 8;
    public const AGENT_MASK = 0x0700;
    public const HOST_SHIFT = 11;
    public const HOST_MASK = 0x1800;
    public const CLIENT_SHIFT = 13;
    public const CLIENT_MASK = 0x6000;
    public const CLASS_MASK = 0x7F00;

    /** Agent classes (User-Agent): none, load balancer or platform health check, orchestrator probe, uptime or
     *  synthetic monitor, browser, API development or load-test tool, other. */
    public const AGENT_NONE = 1;
    public const AGENT_HEALTH_CHECK = 2;
    public const AGENT_PROBE = 3;
    public const AGENT_MONITOR = 4;
    public const AGENT_BROWSER = 5;
    public const AGENT_DEV_TOOL = 6;
    public const AGENT_OTHER = 7;

    /** Host classes (the name the client used): address or internal name, non-production-looking name, other. */
    public const HOST_INTERNAL = 1;
    public const HOST_NONPROD = 2;
    public const HOST_NAMED = 3;

    /** Client address classes: loopback, private or reserved, public (direct or the left-most forwarded entry). */
    public const CLIENT_LOOPBACK = 1;
    public const CLIENT_PRIVATE = 2;
    public const CLIENT_PUBLIC = 3;

    /** User agents of load balancer and platform health checks (first match wins: health, probe, monitor). */
    public const UA_HEALTH_CHECK = '~ELB-HealthChecker/|Amazon-Route53-Health-Check-Service|GoogleHC/|Edge Health Probe|' .
        'Load[ +]Balancer[ +]Agent|Cloudflare-Traffic-Manager|AlwaysOn|Envoy/HC~i';
    public const UA_PROBE = '~kube-probe/|kube-lifecycle/|Consul Health Check~i';
    public const UA_MONITOR = '~GoogleStackdriverMonitoring-UptimeChecks|Datadog/?Synthetics|UptimeRobot/|Pingdom|' .
        'StatusCake|Site24x7|Blackbox-Exporter/|NewRelicPinger|check_http/|Zabbix|Uptime-Kuma|Checkly~i';
    public const UA_DEV_TOOL = '~PostmanRuntime/|insomnia/|HTTPie/|Bruno|Thunder Client|RapidAPI|Hoppscotch|' .
        'Apache-JMeter|Gatling|locust|ApacheBench/|(?:^|[\s(;])(?:k6|hey|Paw)/~i';

    /** Name tokens (whole tokens, optional trailing number) that look like a non-production environment. */
    public const NONPROD_TOKENS = [
        'dev' => 1, 'devel' => 1, 'develop' => 1, 'development' => 1, 'test' => 1, 'testing' => 1, 'tst' => 1,
        'qa' => 1, 'uat' => 1, 'sit' => 1, 'stage' => 1, 'staging' => 1, 'stg' => 1, 'sandbox' => 1, 'sbx' => 1,
        'demo' => 1, 'poc' => 1, 'preprod' => 1, 'nonprod' => 1, 'preview' => 1, 'perf' => 1, 'loadtest' => 1,
        'playground' => 1, 'scratch' => 1,
    ];
    /** Name tokens that look like production. */
    public const PROD_TOKENS = ['prod' => 1, 'production' => 1, 'prd' => 1, 'live' => 1];
    /** Second-level labels under which a registrable domain has three labels (co.uk, com.au, ...). */
    public const SECOND_LEVEL = ['co' => 1, 'com' => 1, 'net' => 1, 'org' => 1, 'gov' => 1, 'edu' => 1, 'ac' => 1];

    /** Position of each string field in a v1 line => maximum length; every other position is an integer. */
    public const LINE_STRINGS = [2 => 1, 3 => 16, 4 => 16, 6 => 64, 7 => 40, 8 => 10, 10 => 8, 18 => 16, 19 => 64,
                                 20 => 8, 26 => 8];

    // ---- segment buffer (SegmentWriter) --------------------------------------------------------------------------

    public const FAILED = 0;
    public const APPENDED = 1;
    public const CREATED = 2;
    /** No place took the lines: the request was counted in the gap marker (see countGap()). */
    public const COUNTED = 3;

    public const ROTATE_BYTES = 4194304;
    public const PERIOD_EARLY_FINISH = 60;
    public const PERIOD_OTHER = 300;

    /**
     * First part number of each place, and how many parts a place has. The numbers do not overlap, so a file keeps its
     * name when it moves to another place: the storage, the temp directory, memory while the storage was only busy,
     * and memory while the storage was in trouble (these requests are reported as recorded through the second place).
     */
    public const PART_STORAGE = 0;
    public const PART_TEMP = 30;
    public const PART_MEMORY = 50;
    public const PART_HOLD = 58;
    public const PARTS = [self::PART_STORAGE => 16, self::PART_TEMP => 16, self::PART_MEMORY => 8, self::PART_HOLD => 8];

    // ---- second place: this node's private directory in memory (see memory()) --------------------------------------

    /** Lock files: SLOT . '0' for recorders, SLOT . '1' for maintenance; whoever writes to the storage holds one. */
    public const SLOT = '.slot';
    /** While this file exists requests go to memory; its age decides when the storage is tried again. */
    public const HOLD_FILE = '.hold';
    /** Start of the current hold (its modification time). */
    public const SINCE_FILE = '.since';
    /** Finished holds and other notes for the day's report, one JSON line each (see Pauses). */
    public const NOTES_FILE = '.paused';
    /** Requests that no place could take: GAP_CELLS cells of 16 bytes, reserved in advance (see countGap()). */
    public const GAP_FILE = '.gap';
    public const GAP_CELLS = 256;
    /** Created with the directory: its time tells when the memory of this node began. */
    public const BORN_FILE = '.born';

    /** Seconds after which a hold tries the storage again: when the response is already sent, and when a client waits. */
    public const PROBE = 2;
    public const PROBE_WAITING = 30;
    /** Seconds after which a process that is still in a slot counts as stuck. */
    public const STUCK = 2;
    /** Limits in bytes: buffered files on the storage and the temp directory together, and in memory. */
    public const STORAGE_LIMIT = 67108864;
    public const MEMORY_LIMIT = 16777216;
    /** Seconds the size of a place, as last measured, is used for new files. */
    public const USED_FOR = 120;
    public const NOTES_MAX = 262144;

    /** Internal-call header (InternalHop::HEADER). */
    public const HOP_HEADER = 'X-DreamFactory-Hop';

    // ---- classification (Classifier) -----------------------------------------------------------------------------

    /** Controller class base name => channel; null = not recorded. */
    public const ACTION_CHANNELS = [
        'RestController'             => 'api',
        'McpStreamController'        => 'mcp',
        'McpOAuthController'         => null,
        'OpenAiCompatController'     => 'ai_gw',
        'GraphQLController'          => 'graphql',
        'StorageController'          => 'storage',
        'AgentSelfServiceController' => 'agent',
        'StatusController'           => null,
    ];

    /** Namespace prefixes whose controllers are agent control-plane endpoints. */
    public const AGENT_NAMESPACES = ['DreamFactory\\Core\\Agents\\'];

    /** Paths (decoded, without leading slash) that are never recorded. */
    public const EXCLUDED_PATHS = ['', '/', 'status', 'up', 'setup', 'setup_db', 'metrics'];

    /** Path prefixes that are never recorded. */
    public const EXCLUDED_PREFIXES = ['_internal/', 'aauth/', '.well-known/'];

    /** Sub-paths of mcp/{service} that belong to the OAuth flow (not recorded). */
    public const MCP_OAUTH_PATHS = [
        '.well-known/oauth-protected-resource', '.well-known/oauth-authorization-server', 'register', 'authorize',
        'oauth-callback', 'oauth-complete', 'login', 'df-callback', 'token',
    ];

    /** Laravel's local-disk file route name. */
    public const EXCLUDED_ROUTE_NAMES = ['storage.local', 'storage.local.upload'];

    // ---- state ---------------------------------------------------------------------------------------------------

    private static bool $armed = false;
    private static bool $shutdownRegistered = false;
    private static float $start = 0.0;
    private static ?Request $req = null;
    private static ?Response $res = null;
    private static float $handledAt = 0.0;

    /** @var array|null the df.stats configuration block, read once per process (per request on php-fpm) */
    private static ?array $cfg = null;
    private static ?string $root = null;
    private static ?string $nodeKey = null;
    /** Part number this process last appended to, by segment path (a process that writes many requests, such as a
     *  long-running worker, starts at the part it used last instead of reopening every full part). */
    private static array $parts = [];

    /** Errors swallowed at shutdown (for tests and diagnostics). */
    public static int $errors = 0;

    /** Seconds a write to the storage may take before the following requests go to memory. */
    public static float $slow = 0.25;

    /** File system in memory for the second place (Linux); tests use another directory. */
    public static string $shm = '/dev/shm';
    /** Test hook: returns [total bytes, free bytes] of $shm. */
    public static ?\Closure $shmSpace = null;
    /** User the second place belongs to; null: the user of this process (as root in the console: see Standby::owner()). */
    private static ?int $uid = null;
    /** Name of the private directories, and whether the application key is part of it (see place()). */
    private static ?string $place = null;
    private static bool $keyed = false;
    /** True when the last append found no room or only locked files: that is no fault of the place. */
    private static bool $skipped = false;

    /** Windows file locking rules apply (see appendIn()); a property so that tests can use either. */
    public static bool $windows = PHP_OS_FAMILY === 'Windows';

    /**
     * Test hook: when set, receives (string $lines, int $now) instead of the segment writer.
     *
     * @var \Closure|null
     */
    public static ?\Closure $sink = null;

    /** Result of the last segment write: [status, dir, file]. */
    public static array $lastWrite = [];

    // ---- configuration -------------------------------------------------------------------------------------------

    /** The df.stats configuration block (empty array when missing). */
    public static function cfg(): array
    {
        if (self::$cfg === null) {
            try {
                $b = config()->all()['df']['stats'] ?? null;
            } catch (\Throwable $e) {
                $b = null;
            }
            self::$cfg = is_array($b) ? $b : [];
        }

        return self::$cfg;
    }

    /** Forget the configuration values and the buffer root read so far (Config::reset()). */
    public static function forgetConfig(): void
    {
        self::$cfg = null;
        self::$root = null;
        self::$place = null;
    }

    /** Boolean setting: true/false, or a string such as "false", "0", "yes"; null or "" means the default. */
    public static function toBool(mixed $v, bool $default): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if ($v === null || $v === '') {
            return $default;
        }

        return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** Segment buffer root, without the node directory (df.stats.path, default storage/framework/stats). */
    public static function root(): string
    {
        if (self::$root === null) {
            $v = self::cfg()['path'] ?? '';
            self::$root = self::resolveDir(is_scalar($v) ? trim((string)$v) : '', 'framework/stats');
        }

        return self::$root;
    }

    /**
     * Absolute values (/x, C:\x, C:/x, \\server\share) are used as they are; any other non-empty value is resolved
     * against the install root; an empty value means storage/<fallback>. Trailing separators are removed.
     */
    public static function resolveDir(string $value, string $storageRelative): string
    {
        if ($value === '') {
            try {
                $dir = storage_path($storageRelative);
            } catch (\Throwable $e) {
                $dir = sys_get_temp_dir() . '/' . $storageRelative;
            }
        } elseif ($value[0] === '/' || preg_match('#^([A-Za-z]:[\\\\/]|[\\\\/]{2})#', $value)) {
            $dir = $value;
        } else {
            try {
                $dir = base_path($value);
            } catch (\Throwable $e) {
                $dir = getcwd() . '/' . $value;
            }
        }
        $trimmed = rtrim($dir, '/\\');

        return $trimmed === '' ? $dir : $trimmed;
    }

    // ---- request lifecycle ---------------------------------------------------------------------------------------

    /**
     * Boot: arm the recorder for this web request unless it is one of the exact canonical exclusions.
     */
    public static function arm(): void
    {
        if (self::$armed) {
            return;
        }
        if (self::bootSkip($_SERVER)) {
            return;
        }
        self::$start = defined('LARAVEL_START') ? (float)LARAVEL_START
            : (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        self::$armed = true;
        self::$req = null;
        self::$res = null;
        self::loadContext();
        StatContext::setMode(StatContext::MODE_WEB);
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'onShutdown']);
        }
    }

    /**
     * True when the server variables name one of the boot-time exclusions. Without REQUEST_URI (some servers do not
     * set it) only the method is checked and the route decides at the end of the request.
     */
    public static function bootSkip(array $server): bool
    {
        $method = (string)($server['REQUEST_METHOD'] ?? 'GET');
        $uri = (string)($server['REQUEST_URI'] ?? '');
        if ($uri === '') {
            return strtoupper($method) === 'OPTIONS';
        }

        return self::bootExcluded($method, $uri, (string)($server['SCRIPT_NAME'] ?? ''));
    }

    public static function armed(): bool
    {
        return self::$armed;
    }

    /** Loads StatContext from its file, without an autoloader lookup (as the service provider loads this class). */
    private static function loadContext(): void
    {
        if (!class_exists(StatContext::class, false)) {
            require_once __DIR__ . '/StatContext.php';
        }
    }

    /**
     * Laravel produced a response: keep the request and response objects and the time; they are read at shutdown,
     * which on php-fpm runs after the response has been sent.
     */
    public static function onRequestHandled($e): void
    {
        try {
            if (!self::$armed || !($e instanceof RequestHandled)) {
                return;
            }
            self::$req = $e->request;
            self::$res = $e->response;
            self::$handledAt = microtime(true);
        } catch (\Throwable $x) {
            self::$errors++;
        }
    }

    /**
     * Shutdown: decide the final status and append the lines. Never throws, never writes output and leaves the PHP
     * settings of the request as they were (display_errors is off only while this runs).
     */
    public static function onShutdown(): void
    {
        if (!self::$armed) {
            return;
        }
        self::$armed = false;
        $display = @ini_get('display_errors');
        $now = time();
        self::$lastWrite = [];
        try {
            @ini_set('display_errors', '0');
            $req = self::$req;
            $res = self::$res;
            self::$req = null;
            self::$res = null;
            if (connection_status() & CONNECTION_TIMEOUT) {
                // PHP allows little more work after its time limit: the request is recorded in its short form
                self::write(self::shortLine($_SERVER, $now), $now, false);

                return;
            }
            if ($req !== null) {
                $cap = self::capture($req, $res, self::$handledAt);
            } else {
                $cap = self::fallbackCapture();
            }
            if ($cap === null || $cap['channel'] === null) {
                return;
            }
            $cap = self::finalise($cap, http_response_code(), function_exists('headers_list') ? headers_list() : []);
            // Laravel sends the response (and on php-fpm finishes it) right after RequestHandled; a request that never
            // got there (exit, fatal error) may still have the client waiting
            self::write(self::buildLines($cap, StatContext::snapshot(), $now), $now, $req !== null);
        } catch (\Throwable $e) {
            self::$errors++;
            try {
                if (self::$lastWrite === []) {
                    self::write(self::shortLine($_SERVER, $now), $now, false);
                }
            } catch (\Throwable $e2) {
                self::$errors++;
            }
        } finally {
            if (is_string($display)) {
                @ini_set('display_errors', $display);
            }
        }
    }

    /**
     * A request in its short form, for when its facts could not be read (an error, or PHP's time limit): time, service
     * name from the path, method, status and what the session holds, flagged FALLBACK_SAMPLED. Reads the server
     * variables only. '' for a path that is not recorded.
     */
    public static function shortLine(array $server, int $now): string
    {
        $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
        if ($method === 'OPTIONS') {
            return '';
        }
        $path = ltrim(rawurldecode(self::pathOf((string)($server['REQUEST_URI'] ?? ''),
            (string)($server['SCRIPT_NAME'] ?? ''))), '/');
        try {
            $prefix = trim((string)config('df.api_route_prefix', 'api'), '/');
        } catch (\Throwable $e) {
            $prefix = 'api';
        }
        $svc = '';
        if (preg_match('#^' . preg_quote($prefix, '#') . '(?:/v\d+(?:\.\d+)?)?/([^/]+)#', $path, $m)) {
            $channel = 'api';
            $svc = $m[1];
        } else {
            [$channel, $svc] = self::classify($method, null, null, false, null, $path);
            if ($channel === null) {
                return '';
            }
        }
        $status = http_response_code();
        $status = is_int($status) && $status > 0 ? $status : 500;
        [$requestor, $appId, $roleId, $userId, $admin] = self::sessionFacts();
        try {
            $reached = !empty(StatContext::snapshot()['reached']);
        } catch (\Throwable $e) {
            $reached = $status !== 404;
        }
        $inner = $requestor === ServiceRequestorTypes::SCRIPT;
        if (!$inner && isset($server['HTTP_' . strtoupper(strtr(self::HOP_HEADER, '-', '_'))])) {
            try {
                $inner = InternalHop::verify(app('request')) !== null;
            } catch (\Throwable $e) {
            }
        }

        return self::line([
            1, $now, $inner ? self::KIND_INNER : self::KIND_ENTRY, $channel, $inner ? 'internal' : 'ext', 0,
            self::unresolvedName($svc), '', $method, $status, $reached ? 'service' : 'pre', 0, $requestor, $appId,
            $roleId, $userId, $admin, 0, '', '', '', 1, 0, 0, self::FALLBACK_SAMPLED, 1, '', 0,
        ]);
    }

    /**
     * Facts of a request and its response (null response: no RequestHandled). $handledAt is when the response was
     * ready (default: now); the duration of a non-streamed response is measured to it.
     */
    public static function capture(Request $req, ?Response $res, ?float $handledAt = null): array
    {
        $method = strtoupper($req->getMethod());
        $route = $req->route();
        $action = null;
        $routeName = null;
        $svcParam = null;
        $routed = $route instanceof Route;
        if ($routed) {
            $c = $route->action['controller'] ?? null;
            if (is_string($c) && $c !== '') {
                $action = ($p = strpos($c, '@')) === false ? $c : substr($c, 0, $p);
            }
            $routeName = $route->action['as'] ?? null;
            $params = $route->parameters ?? [];
            foreach (['service', 'mcpService', 'storage'] as $param) {
                $v = $params[$param] ?? null;
                if (is_string($v) && $v !== '') {
                    $svcParam = $v;
                    break;
                }
            }
        }
        [$channel, $pathSvc] = self::classify($method, $action, $routeName, $routed, $svcParam, $req->decodedPath());
        if ($channel === null) {
            return ['channel' => null];
        }

        $status = 0;
        $bytes = 0;
        $streamed = false;
        if ($res !== null) {
            $status = $res->getStatusCode();
            $streamed = ($res instanceof StreamedResponse) || ($res instanceof BinaryFileResponse);
            if (!$streamed) {
                $content = $res->getContent();
                $bytes = is_string($content) ? strlen($content) : 0;
            }
        }

        [$requestor, $appId, $roleId, $userId, $admin] = self::sessionFacts();
        $agentId = 0;
        try {
            $app = app();
            if ($app->bound('df.agent')) {
                $agent = $app->make('df.agent');
                $agentId = is_object($agent) ? (int)($agent->id ?? 0) : (is_numeric($agent) ? (int)$agent : 0);
            }
        } catch (\Throwable $e) {
        }

        $flags = 0;
        $hop = null;
        $trace8In = '';
        $headers = $req->headers;
        if ($headers->has(self::HOP_HEADER)) {
            $hop = InternalHop::verify($req);
            if ($hop === null) {
                $flags |= self::HOP_INVALID;
            } else {
                $trace8In = InternalHop::trace8((string)$headers->get(TraceId::HEADER));
            }
        }
        $cls = 0;
        if ($hop === null && $requestor !== ServiceRequestorTypes::SCRIPT) {
            $ua = (string)$headers->get('User-Agent');
            if (strncasecmp($ua, 'node', 4) === 0 &&
                self::looksLikeUnmarkedLoopback($ua, (string)$req->server->get('REMOTE_ADDR'))) {
                $flags |= self::UNMARKED_LOOPBACK;
            }
            $cls = self::requestClasses($headers, $req->server);
        }

        $durMs = null;
        if ($res !== null && !$streamed) {
            $durMs = self::$start > 0
                ? max(0, (int)round((($handledAt ?? microtime(true)) - self::$start) * 1000)) : 0;
        }

        return [
            'channel'   => $channel,
            'path_svc'  => $pathSvc,
            'routed'    => $routed,
            'verb'      => $method,
            'status'    => $status,
            'bytes'     => $bytes,
            'streamed'  => $streamed,
            'dur_ms'    => $durMs,
            'requestor' => $requestor,
            'app_id'    => $appId,
            'role_id'   => $roleId,
            'user_id'   => $userId,
            'admin'     => $admin,
            'agent_id'  => $agentId,
            'hop'       => $hop,
            'trace8_in' => $trace8In,
            'flags'     => $flags,
            'cls'       => $cls,
        ];
    }

    /**
     * Requestor, app, role, user and sys-admin flag from one read of the session data. The sys-admin flag is taken
     * from the stored values only (Session::isSysAdmin() may query the database to find out about roles).
     *
     * @return array{0:int,1:int,2:int,3:int,4:int}
     */
    public static function sessionFacts(): array
    {
        try {
            $s = app('session.store')->all();
        } catch (\Throwable $e) {
            return [ServiceRequestorTypes::API, 0, 0, 0, 0];
        }
        $requestor = isset($s['requestor']) ? (int)$s['requestor'] : ServiceRequestorTypes::API;
        $appId = (int)($s['app']['id'] ?? 0);
        $roleId = (int)($s['role']['id'] ?? 0);
        $userId = (int)($s['user']['id'] ?? 0);
        $admin = (!empty($s['user']['is_sys_admin']) && empty($s['has_role']) && $roleId === 0) ? 1 : 0;

        return [$requestor, $appId, $roleId, $userId, $admin];
    }

    /** No RequestHandled event: classify from the request object as far as it got. */
    private static function fallbackCapture(): ?array
    {
        try {
            if (!app()->bound('request')) {
                return null;
            }
            $cap = self::capture(app('request'), null);
            if ($cap['channel'] !== null) {
                $cap['flags'] |= self::NO_REQUEST_HANDLED;
            }

            return $cap;
        } catch (\Throwable $e) {
            self::$errors++;

            return null;
        }
    }

    /**
     * Final status, size and duration. The status actually sent (http_response_code(), which includes raw header()
     * codes set inside streamed responses) wins over the response object's status.
     *
     * @param int|bool $sentCode http_response_code()
     */
    public static function finalise(array $cap, $sentCode, array $headers): array
    {
        if (is_int($sentCode) && $sentCode > 0) {
            if ($cap['status'] > 0 && $sentCode !== $cap['status']) {
                $cap['flags'] |= self::STREAM_STATUS;
            }
            $cap['status'] = $sentCode;
        } elseif ($cap['status'] <= 0) {
            $cap['status'] = 500;
            $cap['flags'] |= self::NO_REQUEST_HANDLED;
        }
        foreach ($headers as $h) {
            if (strncasecmp($h, 'Content-Length:', 15) === 0) {
                $cap['bytes'] = (int)trim(substr($h, 15));
                break;
            }
        }
        if ($cap['dur_ms'] === null) {
            $cap['dur_ms'] = self::$start > 0 ? max(0, (int)round((microtime(true) - self::$start) * 1000)) : 0;
        }

        return $cap;
    }

    /**
     * Builds the request's lines: one entry (or internal-call) line, one line per internal-call key and one line
     * per script engine.
     */
    public static function buildLines(array $cap, array $ctx, int $now): string
    {
        $channel = $cap['channel'];
        $mcp = $ctx['mcp'] ?? null;
        if ($channel === 'api' && $mcp !== null) {
            $channel = 'mcp';
        }
        $entry = $ctx['entry'] ?? null;
        $flags = (int)$cap['flags'] | (int)($ctx['flags'] ?? 0);

        $kind = self::KIND_ENTRY;
        $origin = 'ext';
        $parent = 0;
        $trace8 = (string)($ctx['trace8'] ?? '');
        if ($cap['hop'] !== null) {
            [$origin, $parent] = $cap['hop'];
            $kind = self::KIND_INNER;
            $trace8 = $cap['trace8_in'];
        } elseif ($cap['requestor'] === ServiceRequestorTypes::SCRIPT) {
            $origin = 'script';
            $kind = self::KIND_INNER;
        }

        if ($kind === self::KIND_ENTRY && $origin === 'ext') {
            $flags |= ((int)($cap['cls'] ?? 0)) & self::CLASS_MASK;
        }

        $storageWithoutService = false;
        if ($entry !== null) {
            [$svcId, $svcName, $svcType] = $entry;
        } elseif ($mcp !== null) {
            $svcId = $mcp['svc_id'];
            $svcName = $mcp['svc_name'];
            $svcType = $mcp['svc_type'];
        } else {
            $svcId = 0;
            $svcName = self::unresolvedName($cap['path_svc']);
            $svcType = '';
            if ($channel === 'storage') {
                $channel = 'other';
                $svcName = '';
                $storageWithoutService = true;
            }
        }

        $depth1 = (int)($ctx['depth1_calls'] ?? 0);
        $reached = !empty($ctx['reached']) || ($channel === 'graphql' && $depth1 > 0);
        $status = (int)$cap['status'];
        if ($reached) {
            $stop = 'service';
        } elseif (!empty($ctx['stop'])) {
            $stop = $ctx['stop'];
        } elseif ($status === 429) {
            $stop = 'limit';
        } elseif ($storageWithoutService) {
            $stop = 'route';
        } elseif ($cap['routed'] && $cap['channel'] === 'api' && ($ctx['expected'] ?? null) !== null) {
            $stop = 'route';   // the route matched but the service name did not resolve
        } elseif (!$cap['routed'] && $status === 404) {
            $stop = 'route';
        } else {
            $stop = 'pre';     // answered by middleware: maintenance, body size, path encoding, ...
        }

        if ($mcp !== null) {
            $units = (int)$mcp['units'];
        } elseif ($channel === 'graphql' && $depth1 > 0) {
            $units = $depth1;
        } else {
            $units = 1;
        }

        // requestor, app_id, role_id, user_id, admin, agent_id
        $who = [(int)$cap['requestor'], (int)$cap['app_id'], (int)$cap['role_id'], (int)$cap['user_id'],
                (int)$cap['admin'], (int)$cap['agent_id']];

        $out = self::line([
            1, $now, $kind, (string)$channel, (string)$origin, (int)$svcId, (string)$svcName, (string)$svcType,
            (string)$cap['verb'], $status, (string)$stop, empty($ctx['entry_cache']) ? 0 : 1,
            $who[0], $who[1], $who[2], $who[3], $who[4], $who[5],
            (string)($mcp['method'] ?? ''), (string)($mcp['tool'] ?? ''), (string)($mcp['outcome'] ?? ''),
            1, (int)$cap['bytes'], (int)($cap['dur_ms'] ?? 0), $flags, $units, $trace8, (int)$parent,
        ]);
        if (empty($ctx['inner']) && empty($ctx['scripts'])) {
            return $out;
        }

        return $out . self::innerLines($now, (string)$channel, (string)$origin, $who, $ctx);
    }

    /** Lines for internal calls and script executions; shared by web and console. */
    private static function innerLines(int $now, string $channel, string $origin, array $who, array $ctx): string
    {
        $out = '';
        $merged = [];
        foreach (($ctx['inner'] ?? []) as $key => $n) {
            $p = explode('|', $key, 6);
            if (count($p) !== 6) {
                continue;
            }
            if ($p[0] === StatContext::ORIGIN_BY_CHANNEL) {
                $p[0] = in_array($channel, ['graphql', 'mcp', 'ai_gw', 'agent'], true) ? $channel : 'internal';
            }
            $k = implode('|', $p);
            $merged[$k] = ($merged[$k] ?? 0) + $n;
        }
        foreach ($merged as $k => $n) {
            [$o, $id, $type, $verb, $status, $cache] = explode('|', $k, 6);
            $n = (int)$n;
            $out .= self::line([
                1, $now, self::KIND_INNER, $channel, $o, (int)$id, '', $type, $verb, (int)$status, 'service',
                (int)$cache, $who[0], $who[1], $who[2], $who[3], $who[4], $who[5], '', '', '', $n, 0, 0, 0, $n, '', 0,
            ]);
        }
        foreach (($ctx['scripts'] ?? []) as $engine => $n) {
            $n = (int)$n;
            $out .= self::line([
                1, $now, self::KIND_SCRIPT, 'script', $origin, 0, '', (string)$engine, '', 0, 'service', 0,
                $who[0], $who[1], $who[2], $who[3], $who[4], $who[5], '', '', '', $n, 0, 0, 0, $n, '', 0,
            ]);
        }

        return $out;
    }

    /**
     * Console: lines of one finished top-level service call (scheduler, subscriptions, artisan, queue workers).
     * They go to the console sink, which stores them without creating files.
     */
    public static function consoleEntry(array $ctx): void
    {
        try {
            if (empty($ctx['entry'])) {
                return;
            }
            $now = time();
            $lines = self::consoleLines($ctx, $now);
            if (self::$sink !== null) {
                (self::$sink)($lines, $now);
            } elseif (class_exists(ConsoleSink::class)) {
                ConsoleSink::add($lines, $now);
            }
        } catch (\Throwable $e) {
            self::$errors++;
        }
    }

    public static function consoleLines(array $ctx, int $now): string
    {
        [$svcId, $svcName, $svcType, $verb] = $ctx['entry'] + [0, '', '', ''];
        $who = self::sessionFacts();
        $who[] = 0;   // agent_id
        $origin = (string)($ctx['console_origin'] ?? 'console');

        return self::line([
                1, $now, self::KIND_ENTRY, 'api', $origin, (int)$svcId, (string)$svcName, (string)$svcType,
                (string)$verb, (int)($ctx['entry_status'] ?? 0), 'service', empty($ctx['entry_cache']) ? 0 : 1,
                $who[0], $who[1], $who[2], $who[3], $who[4], $who[5], '', '', '', 1, 0, 0, (int)($ctx['flags'] ?? 0),
                1, (string)($ctx['trace8'] ?? ''), 0,
            ]) . self::innerLines($now, 'api', $origin, $who, $ctx);
    }

    /**
     * A user agent of the MCP daemon or a script runtime ("node...") from a loopback or private address, with no
     * internal-call header and no script token: probably an internal call from a component without header support.
     */
    public static function looksLikeUnmarkedLoopback(string $ua, string $remote): bool
    {
        if ($remote === '' || strncasecmp($ua, 'node', 4) !== 0) {
            return false;
        }

        return filter_var($remote, FILTER_VALIDATE_IP) !== false &&
            filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    // ---- request classes ---------------------------------------------------------------------------------------

    /**
     * Agent, host and client address classes of a request, as flag bits 8-14. Only raw header and server values are
     * read (never Request::getHost() or ip(), which can throw or depend on proxy settings), every input is cut to a
     * fixed length, nothing is stored or looked up, and each class that cannot be decided is 0.
     *
     * @param \Symfony\Component\HttpFoundation\HeaderBag    $headers
     * @param \Symfony\Component\HttpFoundation\ParameterBag $server
     */
    public static function requestClasses($headers, $server): int
    {
        $out = 0;
        try {
            $out |= self::agentClass((string)$headers->get('User-Agent')) << self::AGENT_SHIFT;
        } catch (\Throwable $e) {
        }
        try {
            $host = self::hostClass((string)$headers->get('Host'));
            if ($host === self::HOST_INTERNAL) {
                // a proxy that rewrites Host to an address or internal name keeps the original here
                $fwd = (string)$headers->get('X-Forwarded-Host');
                if ($fwd !== '') {
                    $c = self::hostClass(explode(',', substr($fwd, 0, 255), 2)[0]);
                    if ($c > 0) {
                        $host = $c;
                    }
                }
            }
            $out |= $host << self::HOST_SHIFT;
        } catch (\Throwable $e) {
        }
        try {
            $out |= self::clientClass((string)$server->get('REMOTE_ADDR'), (string)$headers->get('X-Forwarded-For'))
                << self::CLIENT_SHIFT;
        } catch (\Throwable $e) {
        }

        return $out;
    }

    /** Agent class of a User-Agent value (first 256 bytes; see the AGENT_* constants). */
    public static function agentClass(string $ua): int
    {
        $ua = trim(substr($ua, 0, 256));
        if ($ua === '') {
            return self::AGENT_NONE;
        }
        if (preg_match(self::UA_HEALTH_CHECK, $ua) === 1) {
            return self::AGENT_HEALTH_CHECK;
        }
        if (preg_match(self::UA_PROBE, $ua) === 1) {
            return self::AGENT_PROBE;
        }
        // monitors that start with Mozilla/ are matched before browsers
        if (preg_match(self::UA_MONITOR, $ua) === 1) {
            return self::AGENT_MONITOR;
        }
        if (strncasecmp($ua, 'Mozilla/', 8) === 0) {
            return self::AGENT_BROWSER;
        }
        if (preg_match(self::UA_DEV_TOOL, $ua) === 1) {
            return self::AGENT_DEV_TOOL;
        }

        return self::AGENT_OTHER;
    }

    /**
     * Host class of a Host (or X-Forwarded-Host) value: 1 an address, localhost, a single label or an internal domain
     * (.local, .internal, .lan, .home.arpa, .svc); 2 a reserved test domain or a name with a non-production token left
     * of its registrable domain; 3 any other name; 0 empty or not a host name. The port is ignored.
     */
    public static function hostClass(string $h): int
    {
        $h = strtolower(trim(substr($h, 0, 255)));
        if ($h === '') {
            return 0;
        }
        if ($h[0] === '[') {
            $end = strpos($h, ']');

            return ($end !== false && filter_var(substr($h, 1, $end - 1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
                ? self::HOST_INTERNAL : 0;
        }
        if (substr_count($h, ':') > 1) {
            return filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? self::HOST_INTERNAL : 0;
        }
        if (($p = strpos($h, ':')) !== false) {
            if (!ctype_digit(substr($h, $p + 1)) && $p + 1 < strlen($h)) {
                return 0;
            }
            $h = substr($h, 0, $p);
        }
        $h = rtrim($h, '.');
        if ($h === '' || strspn($h, 'abcdefghijklmnopqrstuvwxyz0123456789.-_') !== strlen($h)) {
            return 0;
        }
        if (strpos($h, '.') === false || filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return self::HOST_INTERNAL;
        }
        if (preg_match('/\.(?:local|internal|lan|home\.arpa|svc)$/', $h) === 1) {
            return self::HOST_INTERNAL;
        }
        if (preg_match('/\.(?:test|localhost|example|invalid)$/', $h) === 1) {
            return self::HOST_NONPROD;
        }

        return self::nameClass(self::belowRegistrable($h)) === 'nonprod' ? self::HOST_NONPROD : self::HOST_NAMED;
    }

    /**
     * The labels of a DNS name left of its registrable domain: the last two labels are dropped, or the last three when
     * the second-last is co, com, net, org, gov, edu or ac (co.uk, com.au, ...). A company or product name in the
     * registrable domain never decides a class.
     */
    public static function belowRegistrable(string $h): string
    {
        $labels = explode('.', $h);
        $n = count($labels);
        $drop = ($n >= 3 && isset(self::SECOND_LEVEL[$labels[$n - 2]])) ? 3 : 2;

        return implode('.', array_slice($labels, 0, max(0, $n - $drop)));
    }

    /**
     * Class of a name by its tokens (split on . - _ / : and whitespace; whole tokens with an optional trailing
     * number, so dev2 and qa01 match but latest and developer do not; pre or non followed by prod is
     * non-production): 'nonprod', 'prod', 'named' (other tokens, or both kinds) or '' (no tokens).
     */
    public static function nameClass(string $s): string
    {
        $tokens = preg_split('~[.\-_/:\s]+~', strtolower(substr($s, 0, 255)), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($tokens) || $tokens === []) {
            return '';
        }
        $np = false;
        $p = false;
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = rtrim($tokens[$i], '0123456789');
            if ($t === '') {
                continue;
            }
            if (($t === 'pre' || $t === 'non') && $i + 1 < $n &&
                isset(self::PROD_TOKENS[rtrim($tokens[$i + 1], '0123456789')])) {
                $np = true;
                $i++;
                continue;
            }
            if (isset(self::NONPROD_TOKENS[$t])) {
                $np = true;
            } elseif (isset(self::PROD_TOKENS[$t])) {
                $p = true;
            }
        }
        if ($np !== $p) {
            return $np ? 'nonprod' : 'prod';
        }

        return 'named';
    }

    /**
     * Client address class: the connection address (loopback 1, private or reserved 2, public 3); behind a loopback
     * or private address, a public left-most X-Forwarded-For entry (first 64 bytes) gives 3. 0 when the address is
     * missing or not an IP address.
     */
    public static function clientClass(string $remote, string $forwarded): int
    {
        $c = self::ipClass(trim($remote));
        if ($c === 0 || $c === self::CLIENT_PUBLIC || $forwarded === '') {
            return $c;
        }

        return self::ipClass(trim(explode(',', substr($forwarded, 0, 64), 2)[0])) === self::CLIENT_PUBLIC
            ? self::CLIENT_PUBLIC : $c;
    }

    private static function ipClass(string $ip): int
    {
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 0;
        }
        if (str_starts_with($ip, '127.') || $ip === '::1' || stripos($ip, '::ffff:127.') === 0) {
            return self::CLIENT_LOOPBACK;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
            ? self::CLIENT_PRIVATE : self::CLIENT_PUBLIC;
    }

    private static function write(string $lines, int $now, bool $responseSent = true): void
    {
        if ($lines === '') {
            return;
        }
        if (self::$sink !== null) {
            self::$lastWrite = [self::APPENDED, '', ''];
            (self::$sink)($lines, $now);

            return;
        }
        self::$lastWrite = self::append($lines, $now, $responseSent && self::finishesEarly());
        [$status, $dir, $file] = self::$lastWrite;
        if ($status === self::CREATED || ($status === self::COUNTED && self::due($dir . '/.counted', $now))) {
            // the first write of a new segment (or one counted request a minute) stores closed segments in the
            // database, which also makes room again (see Flusher)
            Flusher::onSegmentCreated($file !== '' ? $file : self::segmentName($now, 0, 60), $now, $responseSent);
        }
    }

    /** True once a minute for all processes of the node together: $file is a minute old or missing, and is touched. */
    private static function due(string $file, int $now): bool
    {
        clearstatcache(true, $file);
        $t = @filemtime($file);

        return ($t === false || $now - $t >= 60) && @touch($file);
    }

    // ---- classification ------------------------------------------------------------------------------------------

    /**
     * Boot-time early exit for exact canonical matches only: the path after removing the install subdirectory
     * (dirname of SCRIPT_NAME) and a leading /index.php is /, /status, /up, /setup, /setup_db, or starts with
     * /_internal/ or /aauth/; or the method is OPTIONS. Everything else is decided from the route at the end.
     */
    public static function bootExcluded(string $method, string $requestUri, string $scriptName): bool
    {
        if (strtoupper($method) === 'OPTIONS') {
            return true;
        }
        $path = self::pathOf($requestUri, $scriptName);

        return in_array($path, ['', '/', '/status', '/up', '/setup', '/setup_db'], true)
            || str_starts_with($path, '/_internal/')
            || str_starts_with($path, '/aauth/');
    }

    /** Path of a request URI without the query, the install sub-directory and a leading /index.php. */
    private static function pathOf(string $requestUri, string $scriptName): string
    {
        $q = strpos($requestUri, '?');
        $path = $q === false ? $requestUri : substr($requestUri, 0, $q);
        $base = str_replace('\\', '/', dirname($scriptName));
        if ($base !== '/' && $base !== '.' && $base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        if (str_starts_with($path, '/index.php/')) {
            return substr($path, 10);
        }

        return $path === '/index.php' ? '/' : $path;
    }

    /**
     * Channel of a request, or null when it is not recorded (see Classifier).
     *
     * @return array{0:?string,1:string} [channel or null when not recorded, service name taken from the path]
     */
    public static function classify(
        string $method,
        ?string $action,
        ?string $routeName,
        bool $routed,
        ?string $serviceParam,
        string $path
    ): array {
        if (strtoupper($method) === 'OPTIONS') {
            return [null, ''];
        }
        if ($routed) {
            if ($action !== null && $action !== '') {
                $base = ($p = strrpos($action, '\\')) === false ? $action : substr($action, $p + 1);
                if (array_key_exists($base, self::ACTION_CHANNELS)) {
                    $channel = self::ACTION_CHANNELS[$base];
                    if ($channel === 'api') {
                        $svc = (string)$serviceParam;

                        return $svc === '' ? [null, ''] : ['api', $svc];
                    }
                    if ($channel === 'mcp' || $channel === 'storage') {
                        return [$channel, (string)$serviceParam];
                    }

                    return [$channel, ''];
                }
                foreach (self::AGENT_NAMESPACES as $ns) {
                    if (str_starts_with($action, $ns)) {
                        return ['agent', ''];
                    }
                }
            }
            if ($routeName !== null && in_array($routeName, self::EXCLUDED_ROUTE_NAMES, true)) {
                return [null, ''];
            }

            return self::pathExcluded($path) ? [null, ''] : ['other', ''];
        }

        // No route: answered by global middleware (MCP) or not found.
        if (str_starts_with($path, 'mcp/') && preg_match('#^mcp/([A-Za-z0-9_\-]+)(?:/(.+))?$#', $path, $m)) {
            if (!isset($m[2])) {
                return ['mcp', $m[1]];
            }
            if (in_array($m[2], self::MCP_OAUTH_PATHS, true)) {
                return [null, ''];
            }
        }

        return self::pathExcluded($path) ? [null, ''] : ['other', ''];
    }

    public static function pathExcluded(string $path): bool
    {
        $p = ltrim($path, '/');
        if (in_array($p, self::EXCLUDED_PATHS, true)) {
            return true;
        }
        foreach (self::EXCLUDED_PREFIXES as $prefix) {
            if (str_starts_with($p, $prefix)) {
                return true;
            }
        }

        return false;
    }

    // ---- v1 line encoding ----------------------------------------------------------------------------------------

    /**
     * Encodes one record given as its 28 values in field order (LineFormat::FIELDS), including the trailing "\n".
     * String positions (LINE_STRINGS) must hold strings and every other position an int; string values are stripped
     * of tabs and line breaks and truncated to their maximum length.
     */
    public static function line(array $v): string
    {
        foreach (self::LINE_STRINGS as $i => $max) {
            $x = $v[$i];
            if (isset($x[$max]) || strpbrk($x, "\t\r\n") !== false) {
                $v[$i] = self::clean($x, $max);
            }
        }

        return implode("\t", $v) . "\n";
    }

    /** Removes tabs and line breaks and truncates to $max bytes (without splitting a UTF-8 character). */
    public static function clean(string $s, int $max): string
    {
        if (strpbrk($s, "\t\r\n") !== false) {
            $s = str_replace(["\t", "\r", "\n"], '', $s);
        }
        if (strlen($s) > $max) {
            $s = substr($s, 0, $max);
            // drop a trailing partial UTF-8 sequence
            for ($i = 0; $i < 3 && $s !== '' && preg_match('//u', $s) !== 1; $i++) {
                $s = substr($s, 0, -1);
            }
        }

        return $s;
    }

    /**
     * Normalises a name that has not been resolved against the service table (taken from the URL): lower case,
     * only [a-z0-9_.-], at most 64 characters. The flusher resolves it or drops it.
     */
    public static function unresolvedName(?string $s): string
    {
        if ($s === null || $s === '') {
            return '';
        }
        $s = strtolower($s);
        if (strspn($s, 'abcdefghijklmnopqrstuvwxyz0123456789_.-') !== strlen($s)) {
            $s = preg_replace('/[^a-z0-9_.-]/', '', $s);
        }

        return substr($s, 0, 64);
    }

    // ---- node identity -------------------------------------------------------------------------------------------

    /**
     * Node key: the first 16 hex characters of sha256('df-node-v1|host|machine|install root'), where machine
     * identifies /etc/machine-id by its device, inode, size and modification time (see NodeIdentity).
     */
    public static function nodeKey(): string
    {
        return self::$nodeKey ??= self::nodeKeyOf(self::hostname(), self::machineId(), self::basePath());
    }

    public static function nodeKeyOf(string $host, string $machine, string $base): string
    {
        return substr(hash('sha256', 'df-node-v1|' . $host . '|' . $machine . '|' . $base), 0, 16);
    }

    /** Seconds (0-59) by which this node's segment boundaries are shifted, so nodes do not flush in step. */
    public static function nodeOffset(): int
    {
        return hexdec(substr(self::nodeKey(), 0, 4)) % 60;
    }

    /** Forget the node key (NodeIdentity::reset()). */
    public static function forgetNode(): void
    {
        self::$nodeKey = null;
    }

    public static function hostname(): string
    {
        $h = function_exists('gethostname') ? @gethostname() : false;
        if (!is_string($h) || $h === '') {
            $h = function_exists('php_uname') ? @php_uname('n') : '';
        }
        if (!is_string($h) || $h === '') {
            $h = (string)($_SERVER['COMPUTERNAME'] ?? $_SERVER['SERVER_NAME'] ?? '');
        }

        return $h;
    }

    public static function machineId(): string
    {
        $st = @stat('/etc/machine-id');

        return is_array($st) ? $st['dev'] . ':' . $st['ino'] . ':' . $st['size'] . ':' . $st['mtime'] : '';
    }

    public static function basePath(): string
    {
        try {
            return base_path();
        } catch (\Throwable $e) {
            return (string)getcwd();
        }
    }

    /**
     * True when the SAPI can finish the response before shutdown work runs (php-fpm, LiteSpeed), so that work is
     * not on the client's wait.
     */
    public static function finishesEarly(): bool
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    // ---- segment append ------------------------------------------------------------------------------------------

    /**
     * Records lines in the first place that takes them, without ever waiting: the node's segment file on the storage
     * (see SegmentWriter), else a segment file in memory, else one in the temp directory, else the request is counted
     * in the gap marker.
     *
     * Whoever writes to the storage first takes a lock kept in memory: one for recorders, one for maintenance (and for
     * a recorder whose lines memory refused). So however long the storage hangs, at most two processes of the node
     * wait for it. A write that fails, or takes $slow seconds or more, starts a hold: until the storage answers
     * quickly again, requests go to memory, and one of them tries the storage every PROBE seconds (PROBE_WAITING
     * where the client waits for the end of this work).
     *
     * @return array{0:int,1:string,2:string} [status, directory, segment file name]
     */
    public static function append(string $lines, int $now, bool $responseSent = true): array
    {
        $name = self::segmentName($now, self::nodeOffset(), self::period());
        $dir = self::root() . DIRECTORY_SEPARATOR . self::nodeKey();
        // the usual case, with as few file calls as possible: the directory in memory is there, with its lock files
        $root = self::$windows ? '' : self::$shm . '/' . self::place();
        $mem = $root !== '' && self::isPrivate($root) ? $root . '/' . self::nodeKey() : null;
        $slot = $mem !== null ? @fopen($mem . DIRECTORY_SEPARATOR . self::SLOT . '0', 'r+') : false;
        if ($slot === false) {
            $mem = self::memory();
            if ($mem === null) {
                return self::appendIn($dir, $name, $lines, self::PART_STORAGE);
            }
            $slot = self::slot($mem, 0);
        }
        $file = $mem . DIRECTORY_SEPARATOR . self::HOLD_FILE;
        clearstatcache();
        $hold = @is_file($file);
        $t = $hold ? (int)@filemtime($file) : 0;
        if (!$hold || $now - $t >= ($responseSent ? self::PROBE : self::PROBE_WAITING) || $t > $now + 5) {
            if ($hold) {
                @touch($file);   // the others wait for the outcome
            }
            $r = self::throughSlot($slot, $mem, $dir, $name, $lines, self::PART_STORAGE, $now, $hold);
            if ($r !== null) {
                return $r;
            }
            clearstatcache(true, $file);
            $hold = @is_file($file);
        }
        $r = self::appendIn($mem, $name, $lines, $hold ? self::PART_HOLD : self::PART_MEMORY, $mem);
        if ($r[0] !== self::FAILED) {
            return $r;
        }
        if (!$hold) {
            // memory refused and the storage was only busy: the other lock may be free
            $r = self::throughSlot(self::slot($mem, 1), $mem, $dir, $name, $lines, self::PART_STORAGE, $now, false);
            if ($r !== null) {
                return $r;
            }
        }
        $temp = self::places()[1];
        if ($temp !== null && !str_starts_with($mem, $temp . DIRECTORY_SEPARATOR) && self::isPrivate($temp, true)) {
            $r = self::throughSlot(self::slot($mem, 1), $mem, $temp . DIRECTORY_SEPARATOR . self::nodeKey(), $name,
                $lines, self::PART_TEMP, $now, false);
            if ($r !== null) {
                return $r;
            }
        }

        return [self::countGap($mem, $lines, $now) ? self::COUNTED : self::FAILED, $mem, ''];
    }

    /** Opens the file of lock $slot in $mem, or false. */
    private static function slot(string $mem, int $slot)
    {
        return @fopen($mem . DIRECTORY_SEPARATOR . self::SLOT . $slot, 'c');
    }

    /**
     * Appends in $dir while holding lock file $s; null when the lock is taken or the write failed ($lines then holds
     * what is still to be recorded). The time of the lock file is the time its holder went in, so another process can
     * tell that it is stuck. Starts the hold, and ends it when there is one ($hold, see append()).
     *
     * @return array{0:int,1:string,2:string}|null
     */
    private static function throughSlot($s, string $mem, string $dir, string $name, string &$lines, int $part, int $now,
        bool $hold): ?array
    {
        if ($s === false) {
            return null;
        }
        if (!@flock($s, LOCK_EX | LOCK_NB)) {
            $p = stream_get_meta_data($s)['uri'];
            @fclose($s);
            clearstatcache(true, $p);
            $t = @filemtime($p);
            if ($t !== false && $now - $t >= self::STUCK) {
                self::startHold($mem, 'hung', $now);
            }

            return null;
        }
        // the byte is there already, so this works on a full file system too
        if (self::$windows || @fwrite($s, 'x') !== 1) {
            @touch(stream_get_meta_data($s)['uri']);
        }
        $t0 = hrtime(true);
        $r = self::appendIn($dir, $name, $lines, $part, $mem);
        $ok = $r[0] !== self::FAILED;
        if ($part === self::PART_STORAGE && ($ok || !self::$skipped)) {
            if (!$ok) {
                self::startHold($mem, 'failed', $now);
            } elseif ((hrtime(true) - $t0) / 1e9 >= self::$slow) {
                self::startHold($mem, 'slow', $now);
            } elseif ($hold) {
                self::endHold($mem);
            }
        }
        self::close($s, true);

        return $ok ? $r : null;
    }

    /** Requests go to memory from now on. A hold that exists already keeps its start and reason. */
    public static function startHold(string $mem, string $reason, int $now): void
    {
        $f = $mem . DIRECTORY_SEPARATOR . self::HOLD_FILE;
        $h = @fopen($f, 'x');
        if ($h === false) {
            @touch($f);

            return;
        }
        // both files work without content, which a full file system refuses; the reason is then not known
        @touch($mem . DIRECTORY_SEPARATOR . self::SINCE_FILE, $now);
        @fwrite($h, $reason);
        @fclose($h);
    }

    /** Ends the hold, if there is one, and notes it for the day's report. */
    public static function endHold(string $mem): void
    {
        $f = $mem . DIRECTORY_SEPARATOR . self::HOLD_FILE;
        clearstatcache(true, $f);
        $taken = $f . '.' . getmypid();
        if (!@is_file($f) || !@rename($f, $taken)) {
            return;
        }
        $reason = (string)@file_get_contents($taken);
        $since = $mem . DIRECTORY_SEPARATOR . self::SINCE_FILE;
        clearstatcache(true, $since);
        $from = @filemtime($since);
        $until = time();
        $notes = $mem . DIRECTORY_SEPARATOR . self::NOTES_FILE;
        clearstatcache(true, $notes);
        if ($from !== false && (int)@filesize($notes) < self::NOTES_MAX) {
            @file_put_contents($notes, json_encode(['c' => 'hold', 'r' => $reason === '' ? 'unknown' : $reason,
                'f' => min($from, $until), 'u' => max($until, $from + 1)]) . "\n", FILE_APPEND);
        }
        @unlink($taken);
    }

    /**
     * Notes the hold so far for the day's report and goes on with it from now. For a stop: a hold is otherwise noted
     * when it ends, and memory ends with the container.
     */
    public static function noteHold(string $mem): void
    {
        $f = $mem . DIRECTORY_SEPARATOR . self::HOLD_FILE;
        $since = $mem . DIRECTORY_SEPARATOR . self::SINCE_FILE;
        clearstatcache(true, $f);
        clearstatcache(true, $since);
        $from = @filemtime($since);
        $until = time();
        if (!@is_file($f) || $from === false || $until <= $from) {
            return;
        }
        $reason = (string)@file_get_contents($f);
        $notes = $mem . DIRECTORY_SEPARATOR . self::NOTES_FILE;
        clearstatcache(true, $notes);
        if ((int)@filesize($notes) < self::NOTES_MAX && @file_put_contents($notes, json_encode(['c' => 'hold',
            'r' => $reason === '' ? 'unknown' : $reason, 'f' => $from, 'u' => $until]) . "\n", FILE_APPEND) !== false) {
            self::giveAway($notes);
            @touch($since, $until);
        }
    }

    /**
     * Counts what no place could record: the first and last time, the requests from outside and the other entries, in
     * the cell of this process. The file has its full size from the start, so this works when nothing else can be
     * written; processes use different cells, so no lock is needed.
     */
    public static function countGap(string $mem, string $lines, int $now): bool
    {
        $requests = 0;
        $other = 0;
        foreach (explode("\n", rtrim($lines, "\n")) as $l) {
            $p = explode("\t", $l);
            if (isset($p[21])) {
                if ($p[2] === self::KIND_ENTRY && $p[4] === 'ext') {
                    $requests += (int)$p[21];
                } else {
                    $other += (int)$p[21];
                }
            }
        }

        return self::addGap($mem, $requests, $other, $now, $now);
    }

    /** Adds to the gap marker; false when there is none. */
    public static function addGap(string $mem, int $requests, int $other, int $from, int $to): bool
    {
        $f = @fopen($mem . DIRECTORY_SEPARATOR . self::GAP_FILE, 'r+b');
        if ($f === false) {
            return false;
        }
        $at = 16 * ((PHP_ZTS ? mt_rand() : (int)getmypid()) % self::GAP_CELLS);
        $cell = @fseek($f, $at) === 0 ? @fread($f, 16) : false;
        if (!is_string($cell) || strlen($cell) !== 16) {
            @fclose($f);

            return false;
        }
        [, $first, $last, $n, $o] = unpack('V4', $cell);
        @fseek($f, $at);
        $ok = @fwrite($f, pack('V4', $first > 0 ? min($first, $from) : $from, max($last, $to), $n + $requests,
            $o + $other)) === 16;
        @fclose($f);

        return $ok;
    }

    // ---- second place --------------------------------------------------------------------------------------------

    /**
     * This node's private directory in memory: <shm>/df-stat-<hash>-<user id>/<node key>, created together with its
     * reserved files when missing. Where there is no file system in memory (Windows, macOS), or it has no room for
     * them, or its files cannot be written (a file system mounted read-only, changed permissions), the same directory
     * under the temp directory takes its role. Null when neither can be used: requests are then written to the storage
     * directly.
     */
    public static function memory(bool $create = true): ?string
    {
        foreach (self::places() as $root) {
            if ($root === null || !self::isPrivate($root, $create)) {
                continue;
            }
            $dir = $root . DIRECTORY_SEPARATOR . self::nodeKey();
            $gap = $dir . DIRECTORY_SEPARATOR . self::GAP_FILE;
            clearstatcache(true, $gap);
            if ((@is_file($gap) || ($create && self::makeMemory($dir))) && self::writable($dir)) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * True when the recorders' lock file in $dir opens for writing (and is made again if it was removed). Every request
     * needs that to use a place, and a place where it fails would take no request at all, not even in the gap marker.
     */
    private static function writable(string $dir): bool
    {
        $h = @fopen($dir . DIRECTORY_SEPARATOR . self::SLOT . '0', 'c');
        if ($h === false) {
            return false;
        }
        @fclose($h);

        return true;
    }

    /**
     * The private directories of this installation, [in memory, under the temp directory] (null where there is none).
     *
     * @return array{0:?string,1:?string}
     */
    public static function places(): array
    {
        $name = self::place();
        $temp = rtrim(sys_get_temp_dir(), '/\\');

        return [
            self::$windows ? null : self::$shm . '/' . $name,
            // on Windows permissions cannot be checked: there the directory is used because its name cannot be known
            $temp !== '' && (!self::$windows || self::$keyed) ? $temp . DIRECTORY_SEPARATOR . $name : null,
        ];
    }

    /**
     * Name of the private directories. It covers the install root, the application key and the system database, because
     * installations with the same path can share one /dev/shm, and the user, because only that user may use it.
     */
    private static function place(): string
    {
        if (self::$place === null) {
            $uid = self::uid();
            $app = '';
            $c = [];
            try {
                $all = config()->all();   // one call: this is part of every request
                $app = $all['app']['key'] ?? '';
                $c = $all['database']['connections'][$all['database']['default'] ?? ''] ?? [];
            } catch (\Throwable $e) {
            }
            self::$keyed = is_string($app) && $app !== '';
            self::$place = 'df-stat-' . substr(hash('sha256', 'df-place-v1|' . self::basePath() . '|' .
                serialize([$app, $c['driver'] ?? '', $c['host'] ?? '', $c['port'] ?? '', $c['database'] ?? '',
                    $c['schema'] ?? ''])), 0, 16) . ($uid >= 0 ? '-' . $uid : '');
        }

        return self::$place;
    }

    /** User id the private directories belong to; -1 where there is none (Windows). */
    public static function uid(): int
    {
        if (self::$uid === null) {
            $uid = function_exists('posix_geteuid') ? posix_geteuid() : -1;
            self::$uid = $uid;
            if ($uid === 0 && PHP_SAPI === 'cli') {
                // a console run as root works with the files of the web server's user
                self::$uid = Standby::owner()[0];
                self::$place = null;
            }
        }

        return self::$uid;
    }

    /** The private directories of user $uid are used from now on (null: found out again); returns the user before. */
    public static function asUser(?int $uid): ?int
    {
        $old = self::$uid;
        self::$uid = $uid;
        self::$place = null;

        return $old;
    }

    /**
     * True for a real directory (not a link) that belongs to uid() and is closed to everyone else; created so when
     * missing and $create is true. On Windows any directory with the name.
     */
    public static function isPrivate(string $dir, bool $create = false): bool
    {
        $st = @lstat($dir);
        if ($st === false) {
            if (!$create) {
                return false;
            }
            // the process umask is left as it is, since every thread of a threaded server shares it: mkdir() can only
            // narrow 0700, and chmod() restores the owner's bits that a strict umask removed
            if (@mkdir($dir, 0700)) {
                @chmod($dir, 0700);
                self::giveAway($dir);
            }
            clearstatcache(true, $dir);
            $st = @lstat($dir);
            if ($st === false) {
                return false;
            }
        }
        if (($st['mode'] & 0170000) !== 0040000) {
            return false;
        }

        return self::$windows || (($st['mode'] & 0077) === 0 && (self::uid() < 0 || $st['uid'] === self::uid()));
    }

    /** Creates a node directory in memory with its lock files and gap marker, all at their full size. */
    private static function makeMemory(string $dir): bool
    {
        if (!@is_dir($dir)) {
            if (@mkdir($dir, 0700)) {
                @chmod($dir, 0700);
                self::giveAway($dir);
                @touch($dir . DIRECTORY_SEPARATOR . self::BORN_FILE);
                self::giveAway($dir . DIRECTORY_SEPARATOR . self::BORN_FILE);
            }
        }
        $gap = $dir . DIRECTORY_SEPARATOR . self::GAP_FILE;
        $tmp = $gap . '.' . getmypid() . '.tmp';
        $size = 16 * self::GAP_CELLS;
        if (@file_put_contents($tmp, str_repeat("\0", $size)) === $size) {
            self::giveAway($tmp);
            clearstatcache(true, $gap);
            if (!@is_file($gap)) {
                @rename($tmp, $gap);
            }
        }
        @unlink($tmp);
        clearstatcache(true, $gap);
        if (!@is_file($gap)) {
            return false;
        }
        // made last: a recorder that finds the first lock file looks for nothing else (see append())
        foreach ([self::SLOT . '1', self::SLOT . '0'] as $n) {
            $f = $dir . DIRECTORY_SEPARATOR . $n;
            if (!@is_file($f)) {
                @file_put_contents($f, 'x');
                self::giveAway($f);
            }
        }

        return true;
    }

    /** A file made by a console run as root belongs to the user of the private directory. */
    private static function giveAway(string $path): void
    {
        if (self::uid() > 0 && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            @chown($path, self::uid());
        }
    }

    /**
     * True when a new file may be started in a place: its files are under the limit (STORAGE_LIMIT, more when
     * configured, for the storage and the temp directory together; MEMORY_LIMIT or a quarter of the file system in
     * memory), and a quarter of that file system is free for other programs. The size is measured by the flusher after
     * each run and here when that is more than USED_FOR seconds ago; it is kept in memory.
     */
    public static function hasRoom(string $dir, string $mem, int $part, int $now): bool
    {
        if ($part >= self::PART_MEMORY) {
            $limit = self::memoryLimit($mem, $free);
            if (!$free) {
                return false;
            }
            $used = self::used($mem, self::PART_MEMORY, $dir, $now);
        } else {
            $limit = self::storageLimit();
            $other = $part === self::PART_STORAGE ? self::PART_TEMP : self::PART_STORAGE;
            // only the place that is written now is measured: the other one may not answer
            $used = self::used($mem, $part, $dir, $now) + self::used($mem, $other);
        }

        return $used < $limit;
    }

    public static function storageLimit(): int
    {
        $mb = self::cfg()['segment_cap_mb'] ?? 64;

        return max(self::STORAGE_LIMIT, (is_numeric($mb) ? (int)$mb : 64) * 1048576);
    }

    /** Limit in bytes of buffered files in $mem; $free is false while less than a quarter of memory is free. */
    public static function memoryLimit(string $mem, ?bool &$free = null): int
    {
        $free = true;
        $shm = self::places()[0];
        if ($shm === null || !str_starts_with($mem, $shm . DIRECTORY_SEPARATOR)) {
            return self::MEMORY_LIMIT;   // the temp directory has the role of memory
        }
        [$total, $left] = self::$shmSpace !== null ? (self::$shmSpace)() :
            [@disk_total_space(self::$shm), @disk_free_space(self::$shm)];
        if (!is_numeric($total) || !is_numeric($left) || $total <= 0) {
            return self::MEMORY_LIMIT;
        }
        $free = $left >= $total / 4;

        return (int)min(self::MEMORY_LIMIT, $total / 4);
    }

    /**
     * Bytes used by the files of place $part, as last measured; with $dir, measured now when the figure is older than
     * USED_FOR seconds.
     */
    public static function used(string $mem, int $part, ?string $dir = null, int $now = 0): int
    {
        $f = $mem . DIRECTORY_SEPARATOR . '.used-' . $part;
        clearstatcache(true, $f);
        $t = @filemtime($f);
        if ($dir === null || ($t !== false && abs($now - $t) < self::USED_FOR)) {
            return $t === false ? 0 : (int)@file_get_contents($f);
        }
        $sum = self::sizeOf($dir);
        self::keepUsed($mem, $part, $sum);

        return $sum;
    }

    public static function keepUsed(string $mem, int $part, int $bytes): void
    {
        $f = $mem . DIRECTORY_SEPARATOR . '.used-' . $part;
        @file_put_contents($f, sprintf('%012d', $bytes));
        self::giveAway($f);
    }

    /** Bytes of the buffered files in a node directory. */
    public static function sizeOf(string $dir): int
    {
        $sum = 0;
        foreach (@scandir($dir) ?: [] as $f) {
            if ($f[0] !== '.' && ctype_digit(substr($f, 0, 12))) {
                $sum += (int)@filesize($dir . DIRECTORY_SEPARATOR . $f);
            }
        }

        return $sum;
    }

    /** Segment base name (12 characters, YmdHi) for time $t. */
    public static function segmentName(int $t, int $offset, int $period): string
    {
        $s = $t - $offset;
        $s -= $s % $period;

        return gmdate('YmdHi', $s);
    }

    public static function period(): int
    {
        return self::finishesEarly() ? self::PERIOD_EARLY_FINISH : self::PERIOD_OTHER;
    }

    /**
     * Appends to segment $name in $dir, in the parts of place $first: one fopen('ab') + flock + fstat + fwrite + fclose,
     * never waiting. On Linux and macOS writers share the file (a shared lock; each request is one append) and only the
     * flusher locks it exclusively, after claiming it by renaming: a writer that finds it locked opens the name again
     * (a new file) once, then uses the next part. On Windows a shared lock would deny the owner's own write, so writers
     * lock exclusively and a busy file sends the line to the next part. On Linux and macOS closing the handle releases
     * the lock; on Windows the lock is released explicitly first, because the system may release a lock left on a
     * closed handle only some time later.
     *
     * The first writer of a file starts it with an id line, "#" and 16 hex digits, in the same write: the id tells
     * whether a file has been stored, whatever happens to its content (see Flusher). After a write that ended early,
     * $lines holds only the lines that are not completely in the file.
     *
     * @return array{0:int,1:string,2:string}
     */
    private static function appendIn(string $dir, string $name, string &$lines, int $first, ?string $mem = null): array
    {
        self::$skipped = false;
        $hooks = class_exists(SegmentWriter::class, false) ? SegmentWriter::$hooks : null;
        $reopened = false;
        $base = $dir . DIRECTORY_SEPARATOR . $name;
        $k = $base . '|' . $first;
        for ($part = self::$parts[$k] ?? $first; $part < $first + self::PARTS[$first]; $part++) {
            $file = $part === 0 ? $name . '.seg' : $name . '-' . $part . '.seg';
            $path = $dir . DIRECTORY_SEPARATOR . $file;
            $fh = @fopen($path, 'ab');
            if ($fh === false) {
                if (@is_dir($dir)) {   // suppressed: open_basedir restrictions warn here
                    return [self::FAILED, $dir, ''];
                }
                @mkdir($dir, 0775, true);
                $fh = @fopen($path, 'ab');
                if ($fh === false) {
                    return [self::FAILED, $dir, ''];
                }
            }
            if ($hooks !== null && isset($hooks['after_open'])) {
                ($hooks['after_open'])($path);
            }
            // A false return without "would block" (some network file systems) is tolerated: a single fwrite below
            // 4 KB stays contiguous.
            $wouldBlock = 0;
            if ($hooks !== null && isset($hooks['lock'])) {
                $locked = ($hooks['lock'])($fh);
                if ($locked === 'busy') {
                    $locked = false;
                    $wouldBlock = 1;
                }
            } else {
                $locked = @flock($fh, (self::$windows ? LOCK_EX : LOCK_SH) | LOCK_NB, $wouldBlock);
            }
            if (!$locked && $wouldBlock) {
                @fclose($fh);
                if (!$reopened && !self::$windows) {
                    // claimed by the flusher since it was opened: the name now starts a new file
                    $reopened = true;
                    $part--;
                }
                continue;
            }
            $st = @fstat($fh);
            if ($st === false) {
                self::close($fh, $locked);

                return [self::FAILED, $dir, ''];
            }
            if ($st['nlink'] === 0) {
                // the file was claimed by the flusher between open and lock: open the name again, once
                self::close($fh, $locked);
                if (!$reopened) {
                    $reopened = true;
                    $part--;
                    continue;
                }
                self::$skipped = true;

                return [self::FAILED, $dir, ''];
            }
            $size = $st['size'];
            if ($size >= self::ROTATE_BYTES) {
                self::close($fh, $locked);
                continue;
            }
            $data = $lines;
            if ($size === 0) {
                if ($mem !== null && !self::hasRoom($dir, $mem, $first, time())) {
                    @unlink($path);
                    self::close($fh, $locked);
                    self::$skipped = true;

                    return [self::FAILED, $dir, ''];
                }
                $data = '#' . bin2hex(random_bytes(8)) . "\n" . $lines;
            }
            $w = ($hooks !== null && isset($hooks['write'])) ? ($hooks['write'])($fh, $data) : @fwrite($fh, $data);
            if ($w !== strlen($data)) {
                if (is_int($w) && $w > 0) {
                    $done = (int)strrpos("\n" . substr($data, 0, $w), "\n");   // bytes of complete lines
                    if ($w > $done) {
                        self::endPartial($fh, $locked, $size, $w, $done, $hooks);
                    }
                    $lines = substr($lines, max(0, $done - strlen($data) + strlen($lines)));
                }
                self::close($fh, $locked);

                return [self::FAILED, $dir, ''];
            }
            self::close($fh, $locked);
            if ($part > $first) {
                self::$parts = [$k => $part];
            }

            return [$size === 0 ? self::CREATED : self::APPENDED, $dir, $file];
        }
        self::$skipped = true;   // every part is full or in use

        return [self::FAILED, $dir, ''];
    }

    /**
     * A line that was written only in part would merge with the next request's line: it is ended with "#", so that it
     * can never be read as a complete one (the flusher counts it as a bad line). With the only lock on the file
     * (Windows) it is cut off instead, and so it is when it cannot be ended either (no space left) and nobody has
     * appended since.
     */
    private static function endPartial($fh, $locked, int $size, int $written, int $done, ?array $hooks): void
    {
        if ($locked && self::$windows) {
            @ftruncate($fh, $size + $done);

            return;
        }
        $end = ($hooks !== null && isset($hooks['end'])) ? ($hooks['end'])($fh) : @fwrite($fh, "#\n");
        if ($end !== 2) {
            $st = @fstat($fh);
            if (is_array($st) && $st['size'] === $size + $written + (int)$end) {
                @ftruncate($fh, $size + $done);
            }
        }
    }

    /** Closes a segment handle; on Windows a held lock is released first (see appendIn()). */
    private static function close($fh, $locked): void
    {
        if ($locked && self::$windows) {
            @flock($fh, LOCK_UN);
        }
        @fclose($fh);
    }

    // ---- tests ---------------------------------------------------------------------------------------------------

    /** Testing hook: arm without a shutdown function, as for a web request. */
    public static function armForTest(float $start = 0.0): void
    {
        self::$armed = true;
        self::$req = null;
        self::$res = null;
        self::$start = $start > 0 ? $start : microtime(true);
        self::loadContext();
        StatContext::setMode(StatContext::MODE_WEB);
    }

    /** Testing hook. */
    public static function reset(): void
    {
        self::$armed = false;
        self::$req = null;
        self::$res = null;
        self::$handledAt = 0.0;
        self::$start = 0.0;
        self::$errors = 0;
        self::$slow = 0.25;
        self::$sink = null;
        self::$lastWrite = [];
        self::$parts = [];
        self::$windows = PHP_OS_FAMILY === 'Windows';
        self::$uid = null;
        self::$place = null;
        self::$skipped = false;
    }
}
