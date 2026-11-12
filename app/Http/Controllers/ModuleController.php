<?php

namespace App\Http\Controllers;

use App\Support\Modules;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class ModuleController extends Controller
{
    /**
     * Names of enabled modules — the SPA gates module nav entries and
     * module-provided pickers (e.g. payment accounts) on this list.
     *
     * Bridge for the Superadmin module: when it binds `superadmin.gating`
     * the list is intersected with the current company's subscription
     * package modules. No binding → global behaviour, unchanged.
     *
     * Cached 5 min per company — module toggles are deploy-time changes and
     * subscription package edits are rare; `cache:clear` forces a refresh.
     */
    public function enabled(): JsonResponse
    {
        return response()->json(
            Modules::cachedEnabledNamesFor(session('current_company_id'))
        );
    }

    /**
     * Full manifest metadata (name, alias, version, description) for each
     * enabled module — the footer shows the active module's version.
     * Not subscription-gated — one global entry is enough.
     */
    public function manifests(): JsonResponse
    {
        $manifests = Cache::remember('modules:manifests', now()->addMinutes(5), fn () =>
            collect(Modules::enabled())->map(fn (array $module) => [
                'name' => $module['name'],
                'title' => $module['title'] ?? $module['name'],
                'alias' => $module['alias'] ?? null,
                'version' => $module['version'] ?? null,
                'description' => $module['description'] ?? null,
            ])
            ->merge(Modules::coreManifests())
            ->sortBy('name')
            ->values()
            ->all()
        );

        return response()->json($manifests);
    }
}
