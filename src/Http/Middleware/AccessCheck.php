<?php

namespace DreamFactory\Core\Http\Middleware;

use Closure;
use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Statistics\StatContext;
use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Enums\Verbs;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

class AccessCheck
{
    /**
     * @param Request $request
     * @param Closure $next
     *
     * @return array|mixed|string
     */
    public function handle($request, Closure $next)
    {
        if (!in_array($method = \Request::getMethod(), Verbs::getDefinedConstants())) {
            throw new MethodNotAllowedHttpException(Verbs::getDefinedConstants(),
                "Invalid or unsupported verb '$method' used in request.");
        }

        //  Allow console requests through
        if (env('DF_IS_VALID_CONSOLE_REQUEST', false)) {
            return $next($request);
        }

        try {
            // if the request provides a JWT and it is bad, throw reason first
            if (Session::getBool('token_expired')) {
                throw new UnauthorizedException(Session::get('token_expired_msg'));
            } elseif (Session::getBool('token_blacklisted')) {
                throw new ForbiddenException(Session::get('token_blacklisted_msg'));
            } elseif (Session::getBool('token_invalid')) {
                throw new UnauthorizedException(Session::get('token_invalid_msg'));
            }

            /** @var Router $router */
            $router = app('router');
            // root of API gives available service listing
            if (empty($service = strtolower($router->input('service')))) {
                return $next($request);
            }

            $component = strtolower($router->input('resource'));
            $requestor = Session::getRequestor();
            $permException = null;
            try {
                if ($this->isOAuthCallback($service, $method, $component)){
                    return $next($request);
                }
                Session::checkServicePermission($method, $service, $component, $requestor);

                return $next($request);
            } catch (RestException $e) {
                // Try schema access fallback for GET requests to _schema
                if ($method === Verbs::GET && $component === '_schema') {
                    \Log::info('Attempting schema access fallback for _schema request');
                    $fallbackResponse = $this->handleSchemaAccessFallback($service, $method, $component, $requestor);
                    if ($fallbackResponse !== null) {
                        return $next($request);
                    } else {
                        $permException = $e;
                    }
                } else {
                    $permException = $e;
                }
            }

            // No access allowed, figure out the best error response
            $apiKey = Session::getApiKey();
            $token = Session::getSessionToken();
            $roleId = Session::getRoleId();
            $callFromLocalScript = (ServiceRequestorTypes::SCRIPT == $requestor);

            if (!$callFromLocalScript && empty($apiKey) && empty($token)) {
                $msg = 'No session token (JWT) or API Key detected in request. ' .
                    'Please send in X-DreamFactory-Session-Token and/or X-DreamFactory-API-Key request header. ' .
                    'You can also use URL query parameters session_token and/or api_key.';
                throw new BadRequestException($msg);
            } elseif (empty($roleId)) {
                if (null !== $msg = Session::getMissingAppRoleMessage()) {
                    throw new ForbiddenException($msg);
                } elseif (empty($apiKey)) {
                    throw new BadRequestException(
                        "No API Key provided. Please provide a valid API Key using X-DreamFactory-API-Key request header or 'api_key' url query parameter."
                    );
                } elseif (Session::getBool('api_key_unknown')) {
                    $msg = 'The API key is not valid. It may have been replaced or deleted.';
                    throw empty($token) ? new BadRequestException($msg) : new ForbiddenException($msg);
                } elseif (empty($token)) {
                    throw new BadRequestException(
                        "No session token (JWT) provided. Please provide a valid JWT using X-DreamFactory-Session-Token request header or 'session_token' url query parameter. " .
                        'Without a session token, the API key needs a role.'
                    );
                } else {
                    throw new ForbiddenException(
                        "Role not found. A role may not be assigned to you or your application."
                    );
                }
            } elseif (!Role::getCachedInfo($roleId, 'is_active')) {
                throw new ForbiddenException(
                    'Access Forbidden. ' .
                    (Session::isAuthenticated() ? 'The role that applies to this user' : "This API key's role") .
                    ' is switched off. An administrator can switch it on again.'
                );
            } elseif (!Session::isAuthenticated()) {
                // The key is fine, its role does not cover the call. Clients that read the text take
                // "Access forbidden" as a matter of the role, not of the credentials (df-mcp-server).
                throw new UnauthorizedException(
                    'Access forbidden. ' . Session::getKeyRoleMessage($method, $service, $component) .
                    ' An administrator can change the role, or the call can add the session token of a user who has ' .
                    'access (X-DreamFactory-Session-Token request header).'
                );
            } else {
                if ($permException) {
                    // Try to get a detail error message if possible.
                    $permException->setMessage('Access Forbidden. ' . $permException->getMessage());
                    throw $permException;
                }
                $msg = 'Access Forbidden. You do not have enough privileges to access this resource.';
                throw new ForbiddenException($msg);
            }
        } catch (\Exception $e) {
            // The codes above are the classic ones; the standard ones follow from who is calling.
            $e = AccessStatusCodes::refused($e);
            // 401: the caller is not authenticated (bad or expired JWT, no user); otherwise access was refused
            try {
                StatContext::stop($e instanceof RestException && 401 === $e->getStatusCode() ? 'auth' : 'access');
            } catch (\Throwable $e2) {
            }

            return ResponseFactory::sendException($e);
        }
    }

    /**
     * Check if this request targets an OAuth service.
     * OAuth services (suffixed with _oauth) handle their own auth flows
     * and need to bypass DreamFactory's access checks.
     */
    private function isOAuthCallback($service, $method, $component)
    {
        // An OAuth/SSO callback service handles its own auth flow, so it is
        // exempt from the access check. Matching the "_oauth" name suffix ALONE
        // let ANY service (e.g. an API Builder API whose URL segment ends in
        // "_oauth") bypass authentication entirely — so also require the service
        // to genuinely be an OAuth/SSO service type.
        if (!str_ends_with((string)$service, '_oauth')) {
            return false;
        }

        try {
            $typeName = \ServiceManager::getServiceTypeByName($service);
            $typeInfo = $typeName ? \ServiceManager::getServiceType($typeName) : null;
            $group = $typeInfo ? $typeInfo->getGroup() : null;

            return in_array(
                $group,
                [ServiceTypeGroups::OAUTH, ServiceTypeGroups::SSO],
                true
            );
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Handle schema access fallback for GET requests to _schema endpoints
     * 
     * @param string $service Service name
     * @param string $method HTTP method
     * @param string $component Component name
     * @param int $requestor Requestor type
     * @return mixed Response or null if fallback not possible
     */
    private function handleSchemaAccessFallback($service, $method, $component, $requestor)
    {
        // Only handle GET requests to _schema endpoints
        if ($method !== Verbs::GET || $component !== '_schema') {
            return null;
        }
        
        $allowedComponents = Session::getAllowedComponentsForGet($service, $requestor);
        
        if (empty($allowedComponents)) {
            return null;
        }

        return $allowedComponents;
    }
}
