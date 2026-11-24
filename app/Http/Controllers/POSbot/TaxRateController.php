<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\TaxRate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\BranchScope;
use App\Support\TableParams;

class TaxRateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);

        $query = TaxRate::query()->with('subTaxes:id,name,rate');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where('name', 'like', "%{$search}%");
        }

        if ($request->has('is_group') && $request->is_group !== null && $request->is_group !== '') {
            $query->where('is_group', $request->boolean('is_group'));
        }

        if ($request->has('is_active') && $request->is_active !== null && $request->is_active !== '') {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $query->orderBy('name');

        $perPage = TableParams::perPage($request, 25);

        $rates = $query->paginate($perPage);
        $rates->getCollection()->transform(fn ($rate) => $this->serialize($rate));

        return response()->json($rates);
    }

    /**
     * Picker endpoint — active rates for dropdowns (product form, order tax).
     */
    public function search(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 50), 100);

        $query = TaxRate::select(['id', 'name', 'rate', 'is_group'])
            ->where('is_active', true);

        if ($search !== '') {
            $query->where('name', 'like', "%{$search}%");
        }

        $rates = $query->orderBy('name')->limit($limit)->get()
            ->map(fn ($rate) => [
                'id' => $rate->id,
                'name' => $rate->name,
                'rate' => $rate->effectiveRate(),
                'is_group' => $rate->is_group,
            ]);

        return response()->json(['data' => $rates]);
    }

    public function store(Request $request): JsonResponse
    {
        [$validated, $subTaxIds] = $this->validatedPayload($request);

        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        $rate = DB::transaction(function () use ($validated, $subTaxIds, $branchId) {
            $rate = TaxRate::create(array_merge($validated, ['branch_id' => $branchId]));
            $this->syncGroup($rate, $subTaxIds);

            $this->logAudit('created', $rate, null, $rate->fresh('subTaxes')->getAttributes());

            return $rate;
        });

        return response()->json([
            'message' => __('Tax rate created successfully'),
            'data' => $this->serialize($rate->fresh('subTaxes')),
        ], 201);
    }

    public function show(TaxRate $taxRate): JsonResponse
    {
        return response()->json(['data' => $this->serialize($taxRate->load('subTaxes:id,name,rate'))]);
    }

    public function update(Request $request, TaxRate $taxRate): JsonResponse
    {
        BranchScope::assertWritable($taxRate->branch_id);

        [$validated, $subTaxIds] = $this->validatedPayload($request, $taxRate);

        // branch_id arrives raw in $validated — resolve it through the
        // writable-branch contract (submitted id gated, '0' unrestricted,
        // absent keeps the row's current ownership).
        $validated['branch_id'] = BranchScope::writableBranchId($request, $taxRate->branch_id);

        $oldValues = $taxRate->getAttributes();
        $oldValues['sub_tax_ids'] = $taxRate->subTaxes()->pluck('tax_rates.id')->all();

        // A rate that is already composed into a group cannot itself become a
        // group — that would create nested composition.
        if (($validated['is_group'] ?? false) && $taxRate->parentGroups()->exists()) {
            return response()->json([
                'message' => __('This rate is a component of a tax group and cannot become a group itself.'),
            ], 422);
        }

        $fresh = DB::transaction(function () use ($taxRate, $validated, $subTaxIds, $oldValues) {
            $taxRate->update($validated);
            $this->syncGroup($taxRate, $subTaxIds);

            $fresh = $taxRate->fresh('subTaxes');
            $newValues = $fresh->getAttributes();
            $newValues['sub_tax_ids'] = $fresh->subTaxes->pluck('id')->all();

            $this->logAudit('updated', $taxRate, $oldValues, $newValues);

            return $fresh;
        });

        return response()->json([
            'message' => __('Tax rate updated successfully'),
            'data' => $this->serialize($fresh),
        ]);
    }

    public function destroy(TaxRate $taxRate): JsonResponse
    {
        BranchScope::assertWritable($taxRate->branch_id);

        $oldValues = $taxRate->getAttributes();
        $name = $taxRate->name;

        // Referenced rates detach via FK NULL on products/items; groups
        // cascade their pivot rows. Refuse deletion of a rate that is a
        // component of an existing group so group math stays intact.
        if ($taxRate->parentGroups()->exists()) {
            return response()->json([
                'message' => __('This rate is a component of a tax group. Remove it from the group first.'),
            ], 422);
        }

        // Deleting a product's default rate would silently untax every
        // product using it — block like the other lookups; deactivate or
        // reassign instead. Historical item/header references stay
        // detached by design: snapshots must never block retirement.
        if ($taxRate->products()->withTrashed()->exists()) {
            return response()->json([
                'message' => __('Cannot delete a tax rate that is in use by products. Reassign products or deactivate the rate instead.'),
            ], 422);
        }

        DB::transaction(function () use ($taxRate, $oldValues, $name) {
            $taxRate->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Tax rate deleted successfully')]);
    }

    /**
     * @return array{0: array, 1: array}
     */
    private function validatedPayload(Request $request, ?TaxRate $existing = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'rate' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_group' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sub_tax_ids' => ['nullable', 'array', 'max:50'],
            'sub_tax_ids.*' => ['integer', \App\Support\TenantRule::exists('tax_rates')],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $isGroup = (bool) ($validated['is_group'] ?? false);
        $subTaxIds = $isGroup ? array_values(array_map('intval', $validated['sub_tax_ids'] ?? [])) : [];

        if ($isGroup) {
            if (empty($subTaxIds)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'sub_tax_ids' => 'A tax group needs at least one component rate.',
                ]);
            }

            $clean = TaxRate::whereIn('id', $subTaxIds)
                ->where('is_group', false)
                ->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))
                ->pluck('id')->all();

            if (count($clean) !== count(array_unique($subTaxIds)) || ($existing && in_array($existing->id, $subTaxIds, true))) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'sub_tax_ids' => 'Components must be regular (non-group) rates and cannot include the group itself.',
                ]);
            }
        }

        $validated['is_group'] = $isGroup;

        return [$validated, $subTaxIds];
    }

    private function syncGroup(TaxRate $rate, array $subTaxIds): void
    {
        if (! $rate->is_group) {
            $rate->subTaxes()->detach();

            return;
        }

        $rate->subTaxes()->sync($subTaxIds);
        // Keep the headline rate as the aggregate so list views and documents
        // show the effective percentage without resolving the pivot.
        $rate->update(['rate' => $rate->effectiveRate()]);
    }

    private function serialize(TaxRate $rate): array
    {
        return [
            'id' => $rate->id,
            'name' => $rate->name,
            'rate' => (float) $rate->rate,
            'effective_rate' => $rate->effectiveRate(),
            'is_group' => $rate->is_group,
            'is_active' => $rate->is_active,
            'sub_taxes' => $rate->relationLoaded('subTaxes')
                ? $rate->subTaxes->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'rate' => (float) $s->rate])->all()
                : [],
            'products_count' => $rate->products()->count(),
            'created_at' => $rate->created_at,
        ];
    }

    private function logAudit(string $action, ?TaxRate $rate, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $rate?->company_id ?? session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'tax_rate',
            'action' => $action,
            'subject_type' => 'TaxRate',
            'subject_id' => $rate?->id,
            'subject_name' => $subjectName ?? ($rate?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $rate?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown tax rate';

        return match ($action) {
            'created' => "Created tax rate \"{$name}\"",
            'updated' => "Updated tax rate \"{$name}\"",
            'deleted' => "Deleted tax rate \"{$name}\"",
            default => "{$action} tax rate \"{$name}\"",
        };
    }
}
