<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBrand;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\BranchScope;
use App\Support\TableParams;

class ProductBrandController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = ProductBrand::query();

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('country', 'like', "%{$search}%")
                    ->orWhere('website', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'code' => 'code',
            'country' => 'country',
            'website' => 'website',
            'sort_order' => 'sort_order',
            'is_active' => 'is_active',
        ], 'sort_order', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'product-brands', 'Product Brands')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['name' => 'code', 'label' => __('Code'), 'accessor' => fn ($row) => $row->code],
            ['name' => 'country', 'label' => __('Country'), 'accessor' => fn ($row) => $row->country],
            ['name' => 'website', 'label' => __('Website'), 'accessor' => fn ($row) => $row->website],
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

        $query = ProductBrand::query()->where('is_active', true);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $brands = $query->orderBy('sort_order')->orderBy('name')->limit($limit)->get(['id', 'name', 'code', 'country']);

        return response()->json(['data' => $brands]);
    }

    public function lookup(ProductBrand $productBrand): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $productBrand->id,
            'name' => $productBrand->name,
            'code' => $productBrand->code,
            'country' => $productBrand->country,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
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

        $slug = Str::slug($validated['name']);

        $brand = DB::transaction(function () use ($validated, $slug, $branchId) {
            $brand = ProductBrand::create(array_merge($validated, [
                'slug' => $slug,
                'branch_id' => $branchId,
            ]));

            $this->logAudit('created', $brand, null, $brand->getAttributes());

            return $brand;
        });

        return response()->json([
            'message' => __('Product brand created successfully'),
            'data' => $brand,
        ], 201);
    }

    public function show(ProductBrand $productBrand): JsonResponse
    {
        return response()->json(['data' => $productBrand]);
    }

    public function update(Request $request, ProductBrand $productBrand): JsonResponse
    {
        BranchScope::assertWritable($productBrand->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'logo' => ['nullable', 'string', 'max:255'],
            'website' => ['nullable', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $oldValues = $productBrand->getAttributes();

        $validated['slug'] = Str::slug($validated['name']);

        DB::transaction(function () use ($productBrand, $validated, $oldValues) {
            $productBrand->update($validated);

            $this->logAudit('updated', $productBrand, $oldValues, $productBrand->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Product brand updated successfully'),
            'data' => $productBrand->fresh(),
        ]);
    }

    public function destroy(ProductBrand $productBrand): JsonResponse
    {
        BranchScope::assertWritable($productBrand->branch_id);

        // The FK is nullOnDelete — deleting would silently clear the brand
        // on every product (including trashed ones) with no warning. The
        // check runs scope-free: a session pin must not hide foreign-branch
        // products still using a shared brand.
        if (Product::withTrashed()->withoutGlobalScopes()
            ->where('company_id', $productBrand->company_id)
            ->where('brand_id', $productBrand->id)->exists()) {
            return response()->json(['message' => __('Cannot delete a brand that is in use by products')], 422);
        }

        $oldValues = $productBrand->getAttributes();
        $name = $productBrand->name;

        DB::transaction(function () use ($productBrand, $oldValues, $name) {
            $productBrand->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Product brand deleted successfully')]);
    }

    private function logAudit(string $action, ?ProductBrand $brand, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $brand?->company_id ?? session('current_company_id'),
            'branch_id' => $brand?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'product_brand',
            'action' => $action,
            'subject_type' => 'ProductBrand',
            'subject_id' => $brand?->id,
            'subject_name' => $subjectName ?? ($brand?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $brand?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown brand';

        return match ($action) {
            'created' => "Created product brand \"{$name}\"",
            'updated' => "Updated product brand \"{$name}\"",
            'deleted' => "Deleted product brand \"{$name}\"",
            default => "{$action} product brand \"{$name}\"",
        };
    }
}
