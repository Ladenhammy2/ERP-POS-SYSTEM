<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies method-aware rate limiting to authenticated API endpoints by
 * delegating to Laravel's built-in throttle middleware with the appropriate
 * named limiter:
 *  - GET/HEAD/OPTIONS  -> throttle:api-read  (120/min per user)
 *  - POST/PUT/PATCH/DELETE -> throttle:api-write (60/min per user)
 *
 * Covers core `api/*` AND module-prefixed endpoints — a module
 * prefix escapes CheckPermission, but it must NOT escape the read/write
 * ceiling. Routes that declare their own throttle middleware (login,
 * password-change, device-ingest, pulse, backups, …) are skipped so the
 * dedicated budget is not double-hit. Unauthenticated requests are also
 * skipped — public endpoints and device-key callers are not per-user
 * throttlable.
 */
class ApiRateLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $path = $request->path();

        // api/... or <module>/api/... — module prefixes hide the segment.
        if (!str_starts_with($path, 'api/') && !str_contains($path, '/api/')) {
            return $next($request);
        }

        // Skip unauthenticated requests — login has its own limiter and
        // public endpoints shouldn't be throttled by the per-user limiter.
        if (!auth()->check()) {
            return $next($request);
        }

        // A route that declares its own throttle keeps its dedicated budget —
        // applies to `throttle:*` strings and any direct ThrottleRequests use.
        if ($route = $request->route()) {
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && (str_starts_with($m, 'throttle') || str_contains($m, 'ThrottleRequests'))) {
                    return $next($request);
                }
            }
        }

        $limiter = in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'])
            ? 'api-read'
            : 'api-write';

        // Delegate to Laravel's built-in throttle middleware.
        return app(\Illuminate\Routing\Middleware\ThrottleRequests::class)
            ->handle($request, $next, $limiter);
    }
}
