<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

// Thread-safety: under a threaded SAPI (Apache mpm_winnt + PHP TS) the
// process environment is shared by every concurrent request. Laravel's
// default putenv adapter writes .env values there, and PHP removes them
// when that request ends — a concurrent request that saw them "already
// set" then resolves env('APP_KEY') / DB_* / SESSION_* as null mid-flight
// (random 500 MissingAppKeyException and 401s on valid sessions). Keeping
// the environment in the per-request $_ENV/$_SERVER superglobals only
// removes the shared state. Must run before LoadEnvironmentVariables.
\Illuminate\Support\Env::disablePutenv();

// Global auth helpers used by closure routes. Under `php artisan
// route:cache` the closures are serialized and routes/web.php never runs
// at request time — helpers must be required here, before the app is
// configured, so they exist on every request and in console.
require_once __DIR__.'/../app/helpers.php';

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Client-IP trust for reverse proxies — OFF unless TRUSTED_PROXIES
        // is set. Blank (the default) means direct connections only: a
        // spoofed X-Forwarded-For is ignored, so a client can't rotate
        // per-IP rate-limit buckets (register, send-code, login, api-read)
        // or poison audit IPs. Behind nginx/Cloudflare set the proxy
        // CIDRs in .env — '*' only when the edge guarantees all traffic
        // arrives via the proxy (otherwise '*' lets EVERY client spoof).
        $trustedProxies = trim((string) env('TRUSTED_PROXIES', ''));
        if ($trustedProxies !== '') {
            $middleware->trustProxies(
                at: $trustedProxies === '*' ? '*' : array_map('trim', explode(',', $trustedProxies)),
                // All X-Forwarded-* headers — FOR for rate limits/audits,
                // HOST+PROTO so TLS-terminating proxies still mint https
                // URLs (activation links) and resolve vhosts correctly.
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PROTO
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PREFIX
            );
        }

        // These read the session/Auth, so they must run inside the `web`
        // group (after StartSession) — appended globally they ran before
        // the session started and were effectively no-ops.
        $middleware->appendToGroup('web', \App\Http\Middleware\SetCompanyTimezone::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\EnforceUserScope::class);
        // Unverified self-registered owners are session-logged-in but
        // API-locked — runs after scope resolution, before rate/permission.
        $middleware->appendToGroup('web', \App\Http\Middleware\EnsureEmailVerified::class);
        // Package module gating for core (non-plugin) features — HRM API
        // paths 403 when the session company's package excludes the module.
        $middleware->appendToGroup('web', \App\Http\Middleware\EnforceModuleAccess::class);
        // SA-01 — flagged accounts (seeded platform owner) can only reach
        // the password-change endpoint until they rotate.
        $middleware->appendToGroup('web', \App\Http\Middleware\ForcePasswordChange::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\ApiRateLimit::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\CheckPermission::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->alias([
            'device.auth' => \App\Http\Middleware\DeviceAuthMiddleware::class,
            'permission' => \App\Http\Middleware\CheckPermission::class,
        ]);
        // Hardware can't present an XSRF cookie — devices authenticate with
        // X-Device-Key instead. Session callers are still permission-gated.
        // api/csp-report: browsers POST violation reports without tokens.
        $middleware->validateCsrfTokens(except: ['api/devices/events', 'api/csp-report']);

        // There is no named 'login' route — the SPA renders its own login
        // screen. Guests hitting an authed route with a dead session land on
        // the app shell (which shows login once api/user 401s) instead of a
        // RouteNotFoundException 500.
        $middleware->redirectGuestsTo('/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Expired or tampered email-verification links land on the login
        // screen's error banner instead of a bare 403 page.
        $exceptions->render(function (\Illuminate\Routing\Exceptions\InvalidSignatureException $e, Request $request) {
            if ($request->routeIs('sa.verify-email')) {
                return redirect('/?verify_error=1');
            }
        });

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
