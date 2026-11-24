<?php

namespace Modules\SystemMonitor\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route permission gate for the System Monitor module.
 *
 * Module routes live under system-monitor/api/* so the global
 * CheckPermission ROUTE_MAP — which fail-closes unmapped api/* paths —
 * never sees them. Usage:
 *   ->middleware('system_monitor.permission:system_monitor.view')
 * — the user needs ANY of the listed codes; admins pass unconditionally.
 */
class RequireSystemMonitorPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = Auth::user();

        if (! $user) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        // Package gating is enforced server-side, not just on the nav
        // list: a tenant whose subscription excludes SystemMonitor can
        // still hold granted system_monitor.* codes; the API must refuse
        // them. Same binding ModuleController uses — absent Superadmin,
        // no gate.
        if (app()->bound('superadmin.gating')) {
            $enabled = app('superadmin.gating')->filterEnabled(
                \App\Support\Modules::enabledNames(),
                session('current_company_id')
            );
            if (! in_array('SystemMonitor', $enabled, true)) {
                return response()->json([
                    'message' => __('The System Monitor module is not enabled for this company.'),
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
