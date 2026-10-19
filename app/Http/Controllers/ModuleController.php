<?php

namespace App\Http\Controllers;

use App\Support\Modules;
use Illuminate\Http\JsonResponse;

class ModuleController extends Controller
{
    /**
     * Names of enabled modules — the SPA gates module nav entries and
     * module-provided pickers (e.g. payment accounts) on this list.
     *
     * Bridge for the Superadmin module: when it binds `superadmin.gating`
     * the list is intersected with the current company's subscription
     * package modules. No binding → global behaviour, unchanged.
     */
    public function enabled(): JsonResponse
    {
        $names = Modules::enabledNames();

        if (app()->bound('superadmin.gating')) {
            $names = app('superadmin.gating')->filterEnabled(
                $names,
                session('current_company_id')
            );
        }

        return response()->json($names);
    }

    /**
     * Full manifest metadata (name, alias, version, description) for each
     * enabled module — the footer shows the active module's version.
     */
    public function manifests(): JsonResponse
    {
        $manifests = collect(Modules::enabled())->map(fn (array $module) => [
            'name' => $module['name'],
            'title' => $module['title'] ?? $module['name'],
            'alias' => $module['alias'] ?? null,
            'version' => $module['version'] ?? null,
            'description' => $module['description'] ?? null,
        ])->values();

        return response()->json($manifests);
    }
}
