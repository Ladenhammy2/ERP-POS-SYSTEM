<?php

namespace Modules\Localization\Http\Middleware;

use App\Support\Modules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-company module gate — a company whose subscription package excludes
 * Localization gets 403 on module endpoints even though the module is
 * globally enabled. Mirrors RequireAssistantPermission's filterEnabled
 * check; routes under lang/api/* bypass the global ROUTE_MAP so the
 * module owns its own gate.
 */
class RequireLocalizationEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array('Localization', Modules::cachedEnabledNamesFor(session('current_company_id')), true)) {
            return response()->json(['message' => 'The Localization module is not enabled for this company.'], 403);
        }

        return $next($request);
    }
}
