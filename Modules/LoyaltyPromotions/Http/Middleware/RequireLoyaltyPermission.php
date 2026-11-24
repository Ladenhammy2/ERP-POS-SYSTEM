<?php

namespace Modules\LoyaltyPromotions\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route permission gate for Loyalty & Promotions module endpoints.
 *
 * Module routes live under loyalty/api/* so the global CheckPermission
 * ROUTE_MAP never sees them.
 * Usage: ->middleware('loyalty.permission:loyalty.view,loyalty.manage')
 * Gating checks subscription package allowlist first, then user permissions.
 */
class RequireLoyaltyPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        // Package gating is enforced server-side
        if (app()->bound('superadmin.gating')) {
            $enabled = app('superadmin.gating')->filterEnabled(
                \App\Support\Modules::enabledNames(),
                session('current_company_id')
            );
            if (! in_array('LoyaltyPromotions', $enabled, true)) {
                return response()->json([
                    'message' => __('The Loyalty & Promotions module is not enabled for this company.'),
                ], 403);
            }
        }

        if ($permissions === [] || $user->hasPermission($permissions)) {
            return $next($request);
        }

        return response()->json([
            'message' => __('You do not have permission to perform this action.'),
        ], 403);
    }
}
