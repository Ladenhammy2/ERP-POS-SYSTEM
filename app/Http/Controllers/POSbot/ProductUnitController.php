<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductUnit;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\BranchScope;
use App\Support\TableParams;

class ProductUnitController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = ProductUnit::query();

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('short_name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('base_unit', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'short_name' => 'short_name',
            'code' => 'code',
            'base_unit' => 'base_unit',
            'conversion_factor' => 'conversion_factor',
            'sort_order' => 'sort_order',
            'is_active' => 'is_active',
        ], 'sort_order', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'product-units', 'Product Units')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['name' => 'short_name', 'label' => __('Short Name'), 'accessor' => fn ($row) => $row->short_name],
            ['name' => 'code', 'label' => __('Code'), 'accessor' => fn ($row) => $row->code],
            ['name' => 'base_unit', 'label' => __('Base Unit'), 'accessor' => fn ($row) => $row->base_unit],
            ['name' => 'conversion_factor', 'label' => __('Conversion Factor'), 'accessor' => fn ($row) => $row->conversion_factor],
            ['name' => 'description', 'label' => __('Description'), 'accessor' => fn ($row) => $row->description],
            ['name' => 'sort_order', 'label' => __('Order'), 'accessor' => fn ($row) => $row->sort_order],
            ['name' => 'is_active', 'label' => __('Status'), 'accessor' => fn ($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    /**
     * Lightweight search endpoint for autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = ProductUnit::query()->where('is_active', true);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('short_name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $units = $query->orderBy('sort_order')->orderBy('name')->limit($limit)->get(['id', 'name', 'short_name', 'code']);

        return response()->json(['data' => $units]);
    }

    public function lookup(ProductUnit $productUnit): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $productUnit->id,
            'name' => $productUnit->name,
            'short_name' => $productUnit->short_name,
            'code' => $productUnit->code,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:50'],
            'code' => ['nullable', 'string', 'max:100'],
            'base_unit' => ['nullable', 'string', 'max:255'],
            'conversion_factor' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:2000'],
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

        $unit = DB::transaction(function () use ($validated, $branchId) {
            $unit = ProductUnit::create(array_merge($validated, [
                'branch_id' => $branchId,
            ]));

            $this->logAudit('created', $unit, null, $unit->getAttributes());

            return $unit;
        });

        return response()->json([
            'message' => __('Product unit created successfully'),
            'data' => $unit,
        ], 201);
    }

    public function show(ProductUnit $productUnit): JsonResponse
    {
        return response()->json(['data' => $productUnit]);
    }

    public function update(Request $request, ProductUnit $productUnit): JsonResponse
    {
        BranchScope::assertWritable($productUnit->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['required', 'string', 'max:50'],
            'code' => ['nullable', 'string', 'max:100'],
            'base_unit' => ['nullable', 'string', 'max:255'],
            'conversion_factor' => ['nullable', 'numeric', 'min:0'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $oldValues = $productUnit->getAttributes();

        DB::transaction(function () use ($productUnit, $validated, $oldValues) {
            $productUnit->update($validated);

            $this->logAudit('updated', $productUnit, $oldValues, $productUnit->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Product unit updated successfully'),
            'data' => $productUnit->fresh(),
        ]);
    }

    public function destroy(ProductUnit $productUnit): JsonResponse
    {
        BranchScope::assertWritable($productUnit->branch_id);

        // The FK is nullOnDelete — deleting would silently clear the unit
        // on every product (including trashed ones) with no warning. The
        // check runs scope-free so a session pin can't hide foreign usage.
        if (Product::withTrashed()->withoutGlobalScopes()
            ->where('company_id', $productUnit->company_id)
            ->where('unit_id', $productUnit->id)->exists()) {
            return response()->json(['message' => __('Cannot delete a unit that is in use by products')], 422);
        }

        $oldValues = $productUnit->getAttributes();
        $name = $productUnit->name;

        DB::transaction(function () use ($productUnit, $oldValues, $name) {
            $productUnit->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Product unit deleted successfully')]);
    }

    private function logAudit(string $action, ?ProductUnit $unit, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $unit?->company_id ?? session('current_company_id'),
            'branch_id' => $unit?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'product_unit',
            'action' => $action,
            'subject_type' => 'ProductUnit',
            'subject_id' => $unit?->id,
            'subject_name' => $subjectName ?? ($unit?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $unit?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown unit';

        return match ($action) {
            'created' => "Created product unit \"{$name}\"",
            'updated' => "Updated product unit \"{$name}\"",
            'deleted' => "Deleted product unit \"{$name}\"",
            default => "{$action} product unit \"{$name}\"",
        };
    }
}
