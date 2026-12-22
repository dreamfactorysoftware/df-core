<?php

namespace DreamFactory\Core\Statistics;

use DreamFactory\Core\Contracts\ServiceInterface;
use DreamFactory\Core\Contracts\ServiceRequestInterface;

/**
 * Request-scoped facts for request statistics, written by small markers in the request path and read by the
 * Recorder at the end of the request (or by the console sink for console-started service calls).
 *
 * Only static state: PHP-FPM, CGI and mod_php start every request with fresh statics; queue workers and tests call
 * reset(). Every method is constant-time and never throws.
 */
final class StatContext
{
    public const MODE_WEB = 'web';
    public const MODE_CONSOLE = 'console';

    /** Distinct inner-call keys per request, including the overflow key. */
    public const INNER_CAP = 32;
    public const OVERFLOW_KEY = 'internal|0|*|*|0|0';

    /** Inner-call origin that is decided from the request channel when the lines are built. */
    public const ORIGIN_BY_CHANNEL = '';

    private const STOPS = ['auth', 'access', 'limit'];
    private const CONSOLE_ORIGINS = ['scheduler', 'subscription'];
    private const MCP_OUTCOMES = ['ok', 'error', 'denied', 'unknown'];

    private static ?string $mode = null;
    private static ?string $expected = null;
    private static int $depth = 0;
    /** @var array<int,array> frames by token: [is_entry, origin, svc_id, svc_type, verb, cache] */
    private static array $frames = [];
    private static int $nextToken = 0;

    private static ?array $entry = null;          // [id, name, type, verb]
    private static bool $entryCache = false;
    private static bool $reached = false;
    private static ?string $stop = null;
    private static int $depth1Calls = 0;          // depth-1 calls with no designated entry (GraphQL fields)
    private static ?array $mcp = null;
    /** @var array<string,int> */
    private static array $scripts = [];
    /** @var array<string,int> */
    private static array $inner = [];
    private static string $consoleOrigin = 'console';
    private static string $trace8 = '';
    private static int $flags = 0;
    private static int $entryStatus = 0;

    /** Called by the web recorder when it arms for this request; console otherwise decides by runningInConsole(). */
    public static function setMode(?string $mode): void
    {
        self::$mode = $mode;
    }

    public static function mode(): string
    {
        if (self::$mode === null) {
            try {
                self::$mode = app()->runningInConsole() ? self::MODE_CONSOLE : self::MODE_WEB;
            } catch (\Throwable $e) {
                self::$mode = self::MODE_WEB;
            }
        }

        return self::$mode;
    }

    // ---- entry designation and depth -------------------------------------------------------------------------

    /** RestController: the next depth-1 call to this service is the request's entry call. */
    public static function expectEntry(string $serviceName): void
    {
        self::$expected = strtolower($serviceName);
    }

    /**
     * ServiceManager: a service call starts. Returns a token for leave().
     *
     * @param ServiceInterface                    $svc
     * @param ServiceRequestInterface|string|null $req the request, or the verb for calls built from a verb
     */
    public static function enter($svc, $req): int
    {
        try {
            $token = ++self::$nextToken;
            self::$depth++;
            $id = 0;
            $name = '';
            $type = '';
            if (is_object($svc)) {
                $name = method_exists($svc, 'getName') ? (string)$svc->getName() : '';
                $type = method_exists($svc, 'getType') ? (string)$svc->getType() : '';
                $id = method_exists($svc, 'getServiceId') ? (int)$svc->getServiceId() : 0;
            }
            $verb = '';
            if (is_object($req) && method_exists($req, 'getMethod')) {
                $verb = strtoupper((string)$req->getMethod());
            } elseif (is_string($req)) {
                $verb = strtoupper($req);
            }

            $isEntry = false;
            if (self::$depth === 1) {
                if (self::$expected !== null) {
                    if (self::$entry === null && strtolower($name) === self::$expected) {
                        $isEntry = true;
                    }
                } elseif (self::mode() === self::MODE_CONSOLE) {
                    $isEntry = true;
                } else {
                    self::$depth1Calls++;
                }
            }
            if ($isEntry) {
                self::$entry = [$id, $name, $type, $verb];
                self::$reached = true;
            }
            self::$frames[$token] = [$isEntry, $isEntry ? '' : self::innerOrigin($req), $id, $type, $verb, 0];

            return $token;
        } catch (\Throwable $e) {
            // depth stays raised: leave() lowers it for every token, 0 included
            return 0;
        }
    }

    /** ServiceManager: the call started by enter() ended with $status (null when unknown). */
    /**
     * Ends a service call. $result is the call's status (int), its response, or what it threw; anything else (or a
     * response without a usable status) counts as no status. Never throws.
     */
    public static function leave(int $token, mixed $result, bool $threw): void
    {
        try {
            if (self::$depth > 0) {
                self::$depth--;
            }
            if (!isset(self::$frames[$token])) {
                return;
            }
            [$isEntry, $origin, $id, $type, $verb, $cache] = self::$frames[$token];
            unset(self::$frames[$token]);
            $status = self::statusOf($result) ?? ($threw ? 500 : 0);
            if ($isEntry) {
                self::$entryStatus = $status;
                if (self::$depth === 0 && self::mode() === self::MODE_CONSOLE) {
                    self::consoleEntryDone();
                }

                return;
            }
            $key = $origin . '|' . $id . '|' . $type . '|' . $verb . '|' . $status . '|' . $cache;
            if (!isset(self::$inner[$key]) && count(self::$inner) >= self::INNER_CAP - 1) {
                $key = self::OVERFLOW_KEY;
            }
            self::$inner[$key] = (self::$inner[$key] ?? 0) + 1;
        } catch (\Throwable $e) {
            // never interfere with the request
        }
    }

    /** HTTP status of a call result (see leave()), or null. */
    private static function statusOf(mixed $result): ?int
    {
        try {
            return self::readStatus($result);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function readStatus(mixed $result): ?int
    {
        if (is_int($result)) {
            return $result;
        }
        if ($result instanceof \Throwable) {
            $code = method_exists($result, 'getStatusCode') ? $result->getStatusCode() : 500;

            return (is_int($code) || (is_string($code) && ctype_digit($code))) ? (int)$code : 500;
        }
        if (is_object($result) && method_exists($result, 'getStatusCode')) {
            $code = $result->getStatusCode();

            return (is_int($code) || (is_string($code) && ctype_digit($code))) ? (int)$code : null;
        }

        return null;
    }

    private static function innerOrigin($req): string
    {
        if (is_object($req)) {
            $cls = get_class($req);
            if (str_ends_with($cls, '\\ScriptServiceRequest')) {
                return 'script';
            }
            if (str_ends_with($cls, '\\ApiBuilderServiceRequest')) {
                return 'builder';
            }
        }

        return self::ORIGIN_BY_CHANNEL;
    }

    // ---- facts -----------------------------------------------------------------------------------------------

    /** Where a request was rejected before reaching a service: 'auth', 'access' or 'limit'. First call wins. */
    public static function stop(string $where): void
    {
        if (self::$stop === null && in_array($where, self::STOPS, true)) {
            self::$stop = $where;
        }
    }

    /** A request handled outside ServiceManager (MCP proxy, AI gateway, storage route) reached its service. */
    public static function reached(): void
    {
        self::$reached = true;
    }

    /** The service of a request handled outside ServiceManager; also marks it as reached. */
    public static function service(int $id, string $name = '', string $type = ''): void
    {
        if (self::$entry === null) {
            self::$entry = [$id, $name, $type, ''];
        }
        self::$reached = true;
    }

    /** A data-cache hit served the innermost running service call. */
    public static function cacheHit(): void
    {
        if (empty(self::$frames)) {
            self::$entryCache = true;

            return;
        }
        $token = array_key_last(self::$frames);
        self::$frames[$token][5] = 1;
        if (self::$frames[$token][0]) {
            self::$entryCache = true;
        }
    }

    /** MCP facts of this request: JSON-RPC method, tool, outcome and number of tool calls. */
    public static function mcp(
        string $svcName,
        ?int $svcId,
        string $svcType,
        ?string $method,
        ?string $tool,
        string $outcome,
        int $units = 1
    ): void {
        self::$mcp = [
            'svc_name' => $svcName,
            'svc_id'   => (int)$svcId,
            'svc_type' => $svcType,
            'method'   => self::mcpMethod($method),
            'tool'     => (string)$tool,
            'outcome'  => in_array($outcome, self::MCP_OUTCOMES, true) ? $outcome : 'unknown',
            'units'    => max(0, $units),
        ];
    }

    /** Maps a JSON-RPC method to the recorded set. */
    public static function mcpMethod(?string $m): string
    {
        if ($m === null || $m === '') {
            return '';
        }
        if ($m === 'tools/call' || $m === 'initialize' || $m === 'tools/list' || $m === 'ping') {
            return $m;
        }
        if (str_starts_with($m, 'resources/')) {
            return 'resources';
        }
        if (str_starts_with($m, 'prompts/')) {
            return 'prompts';
        }
        if (str_starts_with($m, 'notifications/')) {
            return 'notification';
        }

        return 'other';
    }

    /** One script execution by $engine (event script or scripted service). */
    public static function script(string $engine): void
    {
        $engine = strtolower($engine);
        self::$scripts[$engine] = (self::$scripts[$engine] ?? 0) + 1;
    }

    /** Origin of console-started service calls ('scheduler' or 'subscription'). No effect outside the console. */
    public static function consoleOrigin(string $origin): void
    {
        if (self::mode() === self::MODE_CONSOLE && in_array($origin, self::CONSOLE_ORIGINS, true)) {
            self::$consoleOrigin = $origin;
        }
    }

    /** Set by InternalHop when this request minted an internal-call header. */
    public static function hopMinted(string $trace8): void
    {
        self::$trace8 = substr($trace8, 0, 8);
    }

    /** Adds LineFormat flag bits to this request's entry line. */
    public static function flag(int $bits): void
    {
        self::$flags |= $bits;
    }

    // ---- lifecycle -------------------------------------------------------------------------------------------

    public static function reset(): void
    {
        self::$mode = null;
        self::$expected = null;
        self::$depth = 0;
        self::$frames = [];
        self::$nextToken = 0;
        self::$consoleOrigin = 'console';
        self::resetEntry();
    }

    private static function resetEntry(): void
    {
        self::$entry = null;
        self::$entryCache = false;
        self::$reached = false;
        self::$stop = null;
        self::$depth1Calls = 0;
        self::$mcp = null;
        self::$scripts = [];
        self::$inner = [];
        self::$trace8 = '';
        self::$flags = 0;
        self::$entryStatus = 0;
    }

    public static function snapshot(): array
    {
        return [
            'mode'           => self::$mode,
            'expected'       => self::$expected,
            'depth'          => self::$depth,
            'entry'          => self::$entry,
            'entry_cache'    => self::$entryCache,
            'entry_status'   => self::$entryStatus,
            'reached'        => self::$reached,
            'stop'           => self::$stop,
            'depth1_calls'   => self::$depth1Calls,
            'mcp'            => self::$mcp,
            'scripts'        => self::$scripts,
            'inner'          => self::$inner,
            'console_origin' => self::$consoleOrigin,
            'trace8'         => self::$trace8,
            'flags'          => self::$flags,
        ];
    }

    /** Console: a top-level service call finished; hand its lines to the console sink and start a new entry. */
    private static function consoleEntryDone(): void
    {
        $snap = self::snapshot();
        self::resetEntry();
        self::$expected = null;
        Recorder::consoleEntry($snap);
    }
}
