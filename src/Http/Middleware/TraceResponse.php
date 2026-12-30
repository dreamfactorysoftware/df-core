<?php

namespace DreamFactory\Core\Http\Middleware;

use Closure;
use DreamFactory\Core\Utility\LogContext;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Echoes the platform trace id on every API response so callers (and the
 * next hop in an agent chain) can propagate it, and the mark for tests to an
 * administrator who asked for one. Every log line of the call has the id, too.
 * Sits first in df.api.
 */
class TraceResponse
{
    public function handle(Request $request, Closure $next)
    {
        TestMark::isTest($request); // before anything reads or passes on the headers
        LogContext::begin();
        $response = $next($request);

        if (is_object($response) && isset($response->headers)) {
            $response->headers->set(TraceId::HEADER, TraceId::get());
            if ($response instanceof Response) {
                TestMark::issue($request, $response);
            }
        }

        return $response;
    }
}
