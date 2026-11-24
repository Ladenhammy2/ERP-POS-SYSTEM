<?php

namespace Modules\Notifications\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route permission gate for the Notifications module.
 *
 * Module routes live under notification/api/* so the global CheckPermission
 * ROUTE_MAP — which fail-closes unmapped api/* paths — never sees them.
 * Usage: ->middleware('notification.permission:notification.view,notification.manage')
 * — the user needs ANY of the listed codes; admins pass unconditionally.
 */
class RequireNotificationPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        // N1 — package gating is enforced server-side, not just on the
        // nav list: a tenant whose subscription excludes Notifications can
        // still hold granted notifications.* codes; the API must refuse
        // them. Same binding ModuleController uses — absent Superadmin,
        // no gate.
        if (app()->bound('superadmin.gating')) {
            $enabled = app('superadmin.gating')->filterEnabled(
                \App\Support\Modules::enabledNames(),
                session('current_company_id')
            );
            if (! in_array('Notifications', $enabled, true)) {
                return response()->json([
                    'message' => __('The Notifications module is not enabled for this company.'),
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
