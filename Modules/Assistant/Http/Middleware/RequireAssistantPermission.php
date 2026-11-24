<?php

namespace Modules\Assistant\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequireAssistantPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        // Package gating enforced server-side — a tenant whose subscription
        // excludes the module gets 403 even holding granted codes.
        if (app()->bound('superadmin.gating')) {
            $enabled = app('superadmin.gating')->filterEnabled(
                \App\Support\Modules::enabledNames(),
                session('current_company_id')
            );
            if (! in_array('Assistant', $enabled, true)) {
                return response()->json(['message' => __('The Assistant module is not enabled for this company.')], 403);
            }
        }

        if ($permissions === [] || $user->hasPermission($permissions)) {
            return $next($request);
        }

        return response()->json(['message' => __('You do not have permission to perform this action.')], 403);
    }
}
