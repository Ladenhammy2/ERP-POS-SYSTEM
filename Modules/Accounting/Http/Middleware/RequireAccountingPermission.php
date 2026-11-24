<?php

namespace Modules\Accounting\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route permission gate for Accounting module endpoints.
 *
 * Module routes live under accounting/api/* so the global CheckPermission
 * ROUTE_MAP — which fail-closes unmapped api/* paths — never sees them.
 * Usage: ->middleware('accounting.permission:accounting.view,accounts.manage')
 * — the user needs ANY of the listed codes; admins pass unconditionally.
 */
class RequireAccountingPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        // AC4 — package gating is enforced server-side, not just on the
        // nav list: a tenant whose subscription excludes Accounting can
        // still hold granted accounting.* codes; the API must refuse
        // them. Same binding ModuleController uses — absent Superadmin,
        // no gate.
        if (app()->bound('superadmin.gating')) {
            $enabled = app('superadmin.gating')->filterEnabled(
                \App\Support\Modules::enabledNames(),
                session('current_company_id')
            );
            if (! in_array('Accounting', $enabled, true)) {
                return response()->json([
                    'message' => __('The Accounting module is not enabled for this company.'),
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
