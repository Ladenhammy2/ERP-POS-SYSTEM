<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\POSbot\Product;
use App\Models\POSbot\WarrantyPolicy;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\BranchScope;
use App\Support\TableParams;

class WarrantyPolicyController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = WarrantyPolicy::query();

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('display_name', 'like', "%{$search}%")
                    ->orWhere('terms', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'display_name' => 'display_name',
            'type' => 'type',
            'duration' => 'duration_value',
            'duration_unit' => 'duration_unit',
            'pricing' => 'pricing_value',
            'requires_serial' => 'requires_serial',
            'sort_order' => 'sort_order',
            'is_active' => 'is_active',
        ], 'sort_order', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'warranty-policies', 'Warranty Policies')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['name' => 'display_name', 'label' => __('Display Name'), 'accessor' => fn ($row) => $row->display_name],
            ['name' => 'type', 'label' => __('Type'), 'accessor' => fn ($row) => $row->type],
            ['name' => 'duration', 'label' => __('Duration'), 'accessor' => fn ($row) => "{$row->duration_value} {$row->duration_unit}"],
            ['name' => 'coverage_scope', 'label' => __('Coverage'), 'accessor' => fn ($row) => implode(', ', $row->coverage_scope ?: [])],
            ['name' => 'pricing_type', 'label' => __('Pricing Type'), 'accessor' => fn ($row) => $row->pricing_type],
            ['name' => 'pricing_value', 'label' => __('Pricing Value'), 'accessor' => fn ($row) => $row->pricing_value],
            ['name' => 'requires_serial', 'label' => __('Requires Serial'), 'accessor' => fn ($row) => $row->requires_serial ? 'Yes' : 'No'],
            ['name' => 'sort_order', 'label' => __('Order'), 'accessor' => fn ($row) => $row->sort_order],
            ['name' => 'is_active', 'label' => __('Status'), 'accessor' => fn ($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    public function search(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 100);

        $query = WarrantyPolicy::select(['id', 'name', 'duration_value', 'duration_unit'])
            ->where('is_active', true);

        if ($search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }

        $policies = $query->orderBy('name')->limit($limit)->get();

        return response()->json(['data' => $policies]);
    }

    public function lookup(WarrantyPolicy $warrantyPolicy): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $warrantyPolicy->id,
            'name' => $warrantyPolicy->name,
            'duration_value' => $warrantyPolicy->duration_value,
            'duration_unit' => $warrantyPolicy->duration_unit,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'type' => ['required', 'in:manufacturer,store,extended'],
            'duration_value' => ['required', 'integer', 'min:1'],
            'duration_unit' => ['required', 'in:days,months,years'],
            'coverage_scope' => ['nullable', 'array', 'max:50'],
            'coverage_scope.*' => ['string', 'in:parts_only,labor_only,full_replacement,accidental_damage'],
            'terms' => ['nullable', 'string', 'max:65535'],
            'pricing_type' => ['nullable', 'in:none,fixed,percentage'],
            'pricing_value' => ['nullable', 'numeric', 'min:0'],
            'requires_serial' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        $policy = DB::transaction(function () use ($validated, $branchId) {
            $policy = WarrantyPolicy::create(array_merge($validated, [
                'branch_id' => $branchId,
            ]));

            $this->logAudit('created', $policy, null, $policy->getAttributes());

            return $policy;
        });

        return response()->json([
            'message' => __('Warranty policy created successfully'),
            'data' => $policy,
        ], 201);
    }

    public function show(WarrantyPolicy $warrantyPolicy): JsonResponse
    {
        return response()->json(['data' => $warrantyPolicy]);
    }

    public function update(Request $request, WarrantyPolicy $warrantyPolicy): JsonResponse
    {
        BranchScope::assertWritable($warrantyPolicy->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'display_name' => ['nullable', 'string', 'max:255'],
            'type' => ['required', 'in:manufacturer,store,extended'],
            'duration_value' => ['required', 'integer', 'min:1'],
            'duration_unit' => ['required', 'in:days,months,years'],
            'coverage_scope' => ['nullable', 'array', 'max:50'],
            'coverage_scope.*' => ['string', 'in:parts_only,labor_only,full_replacement,accidental_damage'],
            'terms' => ['nullable', 'string', 'max:65535'],
            'pricing_type' => ['nullable', 'in:none,fixed,percentage'],
            'pricing_value' => ['nullable', 'numeric', 'min:0'],
            'requires_serial' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $oldValues = $warrantyPolicy->getAttributes();

        DB::transaction(function () use ($warrantyPolicy, $validated, $oldValues) {
            $warrantyPolicy->update($validated);

            $this->logAudit('updated', $warrantyPolicy, $oldValues, $warrantyPolicy->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Warranty policy updated successfully'),
            'data' => $warrantyPolicy->fresh(),
        ]);
    }

    public function destroy(WarrantyPolicy $warrantyPolicy): JsonResponse
    {
        BranchScope::assertWritable($warrantyPolicy->branch_id);

        // The FK is nullOnDelete — deleting would silently clear the
        // warranty on every product (including trashed ones) with no
        // warning. Scope-free check so a session pin can't hide usage.
        if (Product::withTrashed()->withoutGlobalScopes()
            ->where('company_id', $warrantyPolicy->company_id)
            ->where('warranty_policy_id', $warrantyPolicy->id)->exists()) {
            return response()->json(['message' => __('Cannot delete a warranty policy that is in use by products')], 422);
        }

        $oldValues = $warrantyPolicy->getAttributes();
        $name = $warrantyPolicy->name;

        DB::transaction(function () use ($warrantyPolicy, $oldValues, $name) {
            $warrantyPolicy->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Warranty policy deleted successfully')]);
    }

    private function logAudit(string $action, ?WarrantyPolicy $policy, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $policy?->company_id ?? session('current_company_id'),
            'branch_id' => $policy?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'warranty_policy',
            'action' => $action,
            'subject_type' => 'WarrantyPolicy',
            'subject_id' => $policy?->id,
            'subject_name' => $subjectName ?? ($policy?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $policy?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown policy';

        return match ($action) {
            'created' => "Created warranty policy \"{$name}\"",
            'updated' => "Updated warranty policy \"{$name}\"",
            'deleted' => "Deleted warranty policy \"{$name}\"",
            default => "{$action} warranty policy \"{$name}\"",
        };
    }
}
