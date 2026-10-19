<?php

namespace App\Providers;

use Illuminate\Http\Request;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\LeaveType;
use App\Observers\EmployeeObserver;
use App\Observers\LeaveTypeObserver;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Employee::observe(EmployeeObserver::class);
        LeaveType::observe(LeaveTypeObserver::class);

        // High-risk audit events become live security alerts through the
        // Notifications module (no-op when the module is absent).
        \App\Models\HRMbot\AuditLog::created(
            fn (\App\Models\HRMbot\AuditLog $log) => \App\Support\SecurityAlertMap::dispatch($log)
        );

        // Single password policy for every set-site: user self-change,
        // admin assigns, self-registration, portal contacts, and the email
        // reset flow all consume Password::default().
        // uncompromised() calls the HIBP corpus — skipped under tests so the
        // suite doesn't depend on network availability.
        \Illuminate\Validation\Rules\Password::defaults(function () {
            $rule = \Illuminate\Validation\Rules\Password::min(8)->mixedCase()->numbers();
            return app()->runningUnitTests() ? $rule : $rule->uncompromised();
        });

        $this->configureRateLimiting();

        // The Vite dev server (public/hot → localhost:5173) is only reachable
        // from this machine. LAN clients such as the Capacitor app would get
        // script tags pointing at their own localhost and render blank, so
        // they are served the built manifest assets instead.
        if (! $this->app->runningInConsole()
            && ! in_array(request()->getHost(), ['localhost', '127.0.0.1', '::1'], true)) {
            \Illuminate\Support\Facades\Vite::useHotFile(storage_path('framework/vite.hot.disabled'));
        }
    }

    /**
     * Define the named rate limiters used by the throttle middleware
     * across login, password-change, read/write APIs, and device-auth.
     */
    protected function configureRateLimiting(): void
    {
        // Login: 5 attempts per minute per email+IP, plus 20/min per IP.
        // Stops both targeted brute force and broad credential stuffing.
        RateLimiter::for('login', function (Request $request) {
            return [
                Limit::perMinute(5)
                    ->by($request->input('email') . '|' . $request->ip())
                    ->response(function (Request $request, array $headers) {
                        return response()->json([
                            'message' => 'Too many login attempts. Please try again in ' . ($headers['Retry-After'] ?? 60) . ' seconds.',
                            'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                        ], 429, $headers);
                    }),

                Limit::perMinute(20)
                    ->by($request->ip())
                    ->response(function (Request $request, array $headers) {
                        return response()->json([
                            'message' => 'Too many login attempts from this IP. Please try again later.',
                            'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                        ], 429, $headers);
                    }),
            ];
        });

        // Password reset: 5 requests/min per IP and 3/min per email —
        // both forgotten-link spam and token-guessing stay cheap but capped.
        RateLimiter::for('password-reset', function (Request $request) {
            return [
                Limit::perMinute(5)->by($request->ip()),
                Limit::perMinute(3)->by('reset:' . strtolower((string) $request->input('email'))),
            ];
        });

        // Password change: 3 attempts per minute per authenticated user.
        RateLimiter::for('password-change', function (Request $request) {
            return Limit::perMinute(3)
                ->by($request->user()?->id ?: $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Too many password change attempts. Please try again in ' . ($headers['Retry-After'] ?? 60) . ' seconds.',
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                });
        });

        // Authenticated read endpoints (GET): 120 per minute per user.
        RateLimiter::for('api-read', function (Request $request) {
            return Limit::perMinute(120)
                ->by($request->user()?->id ?: $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Too many requests. Please slow down.',
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                });
        });

        // Authenticated write endpoints (POST/PUT/PATCH/DELETE): 60 per minute per user.
        RateLimiter::for('api-write', function (Request $request) {
            return Limit::perMinute(60)
                ->by($request->user()?->id ?: $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Too many requests. Please slow down.',
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                });
        });

        // Device-auth endpoints (X-Device-Key): 30 per minute per IP.
        RateLimiter::for('device', function (Request $request) {
            return Limit::perMinute(30)
                ->by('device:' . $request->ip())
                ->response(function (Request $request, array $headers) {
                    return response()->json([
                        'message' => 'Too many device requests. Please slow down.',
                        'retry_after' => (int) ($headers['Retry-After'] ?? 60),
                    ], 429, $headers);
                });
        });
    }
}
