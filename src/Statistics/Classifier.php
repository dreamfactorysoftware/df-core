<?php

namespace DreamFactory\Core\Statistics;

/**
 * Decides the channel of a request, or that it is not recorded, from the matched route's controller class and the
 * decoded request path (Laravel has already normalised /index.php/..., //..., percent-encoding and subdirectory
 * installs). Controller classes are matched by name, so no package is a dependency of df-core.
 *
 * The table and the rules are defined in Recorder, which the request path loads on its own; this class is their
 * documented entry point for everything else.
 */
final class Classifier
{
    /** Controller class base name => channel; null = not recorded. */
    public const ACTION_CHANNELS = Recorder::ACTION_CHANNELS;

    /** Namespace prefixes whose controllers are agent control-plane endpoints. */
    public const AGENT_NAMESPACES = Recorder::AGENT_NAMESPACES;

    /** Paths (decoded, without leading slash) that are never recorded. */
    public const EXCLUDED_PATHS = Recorder::EXCLUDED_PATHS;

    /** Path prefixes that are never recorded. */
    public const EXCLUDED_PREFIXES = Recorder::EXCLUDED_PREFIXES;

    /** Sub-paths of mcp/{service} that belong to the OAuth flow (not recorded). */
    public const MCP_OAUTH_PATHS = Recorder::MCP_OAUTH_PATHS;

    /** Laravel's local-disk file route name. */
    public const EXCLUDED_ROUTE_NAMES = Recorder::EXCLUDED_ROUTE_NAMES;

    /**
     * Boot-time early exit for exact canonical matches only: the path after removing the install subdirectory
     * (dirname of SCRIPT_NAME) and a leading /index.php is /, /status, /up, /setup, /setup_db, or starts with
     * /_internal/ or /aauth/; or the method is OPTIONS. Everything else is decided from the route at the end.
     */
    public static function bootExcluded(string $method, string $requestUri, string $scriptName): bool
    {
        return Recorder::bootExcluded($method, $requestUri, $scriptName);
    }

    /**
     * @param string      $method      HTTP method
     * @param string|null $action      controller class of the matched route (null: no route matched or a closure)
     * @param string|null $routeName   name of the matched route
     * @param bool        $routed      a route matched
     * @param string|null $serviceParam value of the route's {service} parameter
     * @param string      $path        decoded path without the leading slash ('/' for the root)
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
        return Recorder::classify($method, $action, $routeName, $routed, $serviceParam, $path);
    }

    public static function pathExcluded(string $path): bool
    {
        return Recorder::pathExcluded($path);
    }
}
