<?php

namespace Modules\Labels\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route permission gate for Labels module endpoints.
 *
 * Module routes live under labels/api/* so the global CheckPermission
 * ROUTE_MAP — which fail-closes unmapped api/* paths — never sees them.
 * Usage: ->middleware('label.permission:label.view,label.manage')
 * — the user needs ANY of the listed codes; admins pass unconditionally.
 */
class RequireLabelPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        if ($permissions === [] || $user->hasPermission($permissions)) {
            return $next($request);
        }

        return response()->json([
            'message' => __('You do not have permission to perform this action.'),
        ], 403);
    }
}
