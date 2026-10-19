<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // These read the session/Auth, so they must run inside the `web`
        // group (after StartSession) — appended globally they ran before
        // the session started and were effectively no-ops.
        $middleware->appendToGroup('web', \App\Http\Middleware\SetCompanyTimezone::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\EnforceUserScope::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\ApiRateLimit::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckPermission::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->alias([
            'device.auth' => \App\Http\Middleware\DeviceAuthMiddleware::class,
            'permission' => \App\Http\Middleware\CheckPermission::class,
        ]);
        // Hardware can't present an XSRF cookie — devices authenticate with
        // X-Device-Key instead. Session callers are still permission-gated.
        // Hardware can't present an XSRF cookie — devices authenticate with
        // X-Device-Key instead. Session callers are still permission-gated.
        // api/csp-report: browsers POST violation reports without tokens.
        $middleware->validateCsrfTokens(except: ['api/devices/events', 'api/csp-report']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                $retryAfter = $e->getHeaders()['Retry-After'] ?? 60;

                return response()->json([
                    'message' => 'Too many requests. Please slow down.',
                    'retry_after' => (int) $retryAfter,
                ], 429, ['Retry-After' => $retryAfter]);
            }
        });
    })->create();
