<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SA-01 — accounts flagged `force_password_change` (seeded platform
 * owner, anything an operator flags later) are session-logged-in but
 * API-locked until they rotate via api/auth/change-password. A known
 * shipped credential can then only ever open the change screen — never
 * the console.
 *
 * Matches EnsureEmailVerified's pattern: every api-prefixed path is
 * gated (module prefixes like superadmin/api/ included — the seeded
 * account is exactly who we must block there); page loads pass so the
 * SPA boots and renders the forced-change screen.
 */
class ForcePasswordChange
{
    /** Paths a must-rotate session still needs. */
    private const ALLOWED = [
        'api/user',
        'api/logout',
        'api/csrf-token',
        'api/csp-report',
        'api/auth/change-password',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->force_password_change) {
            return $next($request);
        }

        $path = ltrim($request->path(), '/');
        if (! str_starts_with($path, 'api/') && ! str_contains($path, '/api/')) {
            return $next($request);
        }

        foreach (self::ALLOWED as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => __('You must change your password before continuing.'),
            'code' => 'password_change_required',
        ], 403);
    }
}
