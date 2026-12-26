<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Modules;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Support\SaAudit;

class PackageController extends Controller
{
    /** Public — active packages only, for the registration/pricing page. */
    public function publicIndex(): JsonResponse
    {
        $packages = SaPackage::where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('price')
            ->get(['id', 'name', 'description', 'price', 'interval', 'trial_days', 'branch_limit', 'user_limit', 'product_limit', 'invoice_limit', 'storage_limit_mb', 'enabled_modules']);

        // Public name→title catalog so the pricing grid can spell out each
        // plan's enabled_modules allowlist. Superadmin is the platform
        // console — never a tenant-facing line item.
        $modules = collect(Modules::enabled())
            ->merge(Modules::coreManifests())
            ->filter(fn ($m) => ($m['name'] ?? null) !== 'Superadmin')
            ->map(fn ($m) => ['name' => $m['name'], 'title' => $m['title'] ?? $m['name']])
            ->unique('name')
            ->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json([
            'data' => $packages,
            'modules' => $modules,
            'billing_currency' => SaSetting::billingCurrency(),
        ]);
    }

    /** Superadmin — full list including inactive. */
    public function index(Request $request): JsonResponse
    {
        $query = SaPackage::withCount('subscriptions')->orderBy('sort_order')->orderBy('price');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('name', 'like', "%{$search}%");
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    /** Fields worth diffing in the audit trail. */
    private const AUDITED = ['name', 'description', 'price', 'interval', 'trial_days',
        'grace_days', 'branch_limit', 'user_limit', 'product_limit', 'invoice_limit',
        'storage_limit_mb', 'enabled_modules', 'is_active', 'sort_order'];

    public function store(Request $request): JsonResponse
    {
        $package = SaPackage::create($request->validate($this->rules()));

        SaAudit::write('package_created', 'SaPackage', $package->id, $package->name,
            "Package \"{$package->name}\" created ({$package->price} ".SaSetting::billingCurrency()."/{$package->interval})",
            null, $package->only(self::AUDITED));

        return response()->json(['message' => __('Package created'), 'data' => $package], 201);
    }

    public function update(Request $request, SaPackage $package): JsonResponse
    {
        $before = $package->only(self::AUDITED);
        $package->update($request->validate($this->rules()));

        SaAudit::write('package_updated', 'SaPackage', $package->id, $package->name,
            "Package \"{$package->name}\" updated", $before, $package->fresh()->only(self::AUDITED));

        return response()->json(['message' => __('Package updated'), 'data' => $package]);
    }

    public function destroy(SaPackage $package): JsonResponse
    {
        if ($package->subscriptions()->exists()) {
            return response()->json(['message' => __('Package has subscriptions — deactivate it instead.')], 422);
        }

        SaAudit::write('package_deleted', 'SaPackage', $package->id, $package->name,
            "Package \"{$package->name}\" deleted", $package->only(self::AUDITED), null);

        $package->delete();

        return response()->json(['message' => __('Package deleted')]);
    }

    private function rules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:2000',
            'price' => 'required|numeric|min:0|max:99999999.9999',
            'interval' => 'required|in:month,year',
            'trial_days' => 'nullable|integer|min:0|max:3650',
            'grace_days' => 'nullable|integer|min:0|max:90',
            'branch_limit' => 'nullable|integer|min:1|max:100000',
            'user_limit' => 'nullable|integer|min:1|max:100000',
            'product_limit' => 'nullable|integer|min:1|max:1000000',
            'invoice_limit' => 'nullable|integer|min:1|max:1000000',
            'storage_limit_mb' => 'nullable|integer|min:1|max:10485760',
            'enabled_modules' => 'nullable|array|max:50',
            'enabled_modules.*' => 'string|max:50',
            'is_active' => 'boolean',
            'sort_order' => 'nullable|integer|min:0|max:999999',
        ];
    }
}
