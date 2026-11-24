<?php

namespace Modules\Superadmin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Platform-owner gate — only `is_superadmin` users pass. Tenant admins,
 * despite holding every permission code, are rejected.
 */
class RequireSuperadmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        if (! $user->isSuperadmin()) {
            return response()->json([
                'message' => __('This area is restricted to platform owners.'),
            ], 403);
        }

        return $next($request);
    }
}
