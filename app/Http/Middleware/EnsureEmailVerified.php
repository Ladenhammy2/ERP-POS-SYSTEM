<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Locks a self-registered tenant owner out of the API until their
 * email is verified (SEC-004 — registration abuse control).
 *
 * `email_verification_required` is set ONLY on accounts created by the
 * public RegistrationController — admin-created users never carry the
 * flag and are unaffected. The session stays logged in (the SPA needs
 * /api/user to render the "verify your email" screen and the resend
 * button), but every other api/* endpoint returns 403 email_unverified.
 *
 * Module routes (superadmin/api/*, crm/api/*) intentionally bypass —
 * the owner may still pay for their subscription while unverified.
 */
class EnsureEmailVerified
{
    /** Paths an unverified session must still reach. */
    private const ALLOWED = [
        'api/user',
        'api/logout',
        'api/csrf-token',
        'api/companies/search',
        'api/company/current',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user
            || ! $request->is('api/*')
            || ! $user->email_verification_required
            || $user->email_verified_at !== null) {
            return $next($request);
        }

        $path = ltrim($request->path(), '/');
        foreach (self::ALLOWED as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => __('Please verify your email address to continue. Check your inbox for the verification link.'),
            'code' => 'email_unverified',
        ], 403);
    }
}
