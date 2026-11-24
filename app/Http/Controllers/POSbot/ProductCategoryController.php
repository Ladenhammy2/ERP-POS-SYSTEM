<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductCategory;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\BranchScope;
use App\Support\TableParams;

class ProductCategoryController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = ProductCategory::with('parent')
            ->select('product_categories.*')
            ->leftJoin('product_categories as category_parents', 'category_parents.id', '=', 'product_categories.parent_id');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('product_categories.name', 'like', "%{$search}%")
                    ->orWhere('product_categories.code', 'like', "%{$search}%")
                    ->orWhere('product_categories.description', 'like', "%{$search}%")
                    ->orWhere('category_parents.name', 'like', "%{$search}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('product_categories.is_active', $request->boolean('is_active'));
        }

        if ($request->filled('parent_id')) {
            $parentId = $request->parent_id;
            if ($parentId === 'null' || $parentId === '0') {
                $query->whereNull('product_categories.parent_id');
            } else {
                $query->where('product_categories.parent_id', $parentId);
            }
        }

        $this->applySort($query, $request, [
            'name' => 'product_categories.name',
            'code' => 'product_categories.code',
            'parent' => 'category_parents.name',
            'description' => 'product_categories.description',
            'sort_order' => 'product_categories.sort_order',
            'is_active' => 'product_categories.is_active',
        ], 'product_categories.sort_order', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'product-categories', 'Product Categories')) {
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
            ['name' => 'parent', 'label' => __('Parent'), 'accessor' => fn ($row) => $row->parent?->name],
            ['name' => 'description', 'label' => __('Description'), 'accessor' => fn ($row) => $row->description],
            ['name' => 'sort_order', 'label' => __('Order'), 'accessor' => fn ($row) => $row->sort_order],
            ['name' => 'is_active', 'label' => __('Status'), 'accessor' => fn ($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    public function tree(): JsonResponse
    {
        $categories = ProductCategory::with('children.children')
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $categories]);
    }

    /**
     * Lightweight search endpoint for autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = ProductCategory::query()->where('is_active', true);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('exclude_id')) {
            $query->where('id', '!=', $request->input('exclude_id'));
        }

        $categories = $query->orderBy('sort_order')->orderBy('name')->limit($limit)->get(['id', 'name', 'code', 'parent_id']);

        return response()->json(['data' => $categories]);
    }

    public function lookup(ProductCategory $productCategory): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $productCategory->id,
            'name' => $productCategory->name,
            'code' => $productCategory->code,
            'parent_id' => $productCategory->parent_id,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'parent_id' => ['nullable', \App\Support\TenantRule::exists('product_categories')],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:50'],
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

        $this->assertNoParentCycle(null, $validated['parent_id'] ?? null);

        $slug = Str::slug($validated['name']);

        $category = DB::transaction(function () use ($validated, $slug, $branchId) {
            $category = ProductCategory::create(array_merge($validated, [
                'slug' => $slug,
                'branch_id' => $branchId,
            ]));

            $category->load('parent');

            $this->logAudit('created', $category, null, $category->getAttributes());

            return $category;
        });

        return response()->json([
            'message' => __('Product category created successfully'),
            'data' => $category,
        ], 201);
    }

    public function show(ProductCategory $productCategory): JsonResponse
    {
        $productCategory->load(['parent', 'children']);

        return response()->json(['data' => $productCategory]);
    }

    public function update(Request $request, ProductCategory $productCategory): JsonResponse
    {
        BranchScope::assertWritable($productCategory->branch_id);

        $validated = $request->validate([
            'parent_id' => ['nullable', \App\Support\TenantRule::exists('product_categories')],
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:2000'],
            'icon' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:50'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $this->assertNoParentCycle($productCategory, $validated['parent_id'] ?? null);

        $oldValues = $productCategory->getAttributes();

        $validated['slug'] = Str::slug($validated['name']);

        DB::transaction(function () use ($productCategory, $validated, $oldValues) {
            $productCategory->update($validated);
            $productCategory->load('parent');

            $this->logAudit('updated', $productCategory, $oldValues, $productCategory->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Product category updated successfully'),
            'data' => $productCategory->fresh(['parent']),
        ]);
    }

    public function destroy(ProductCategory $productCategory): JsonResponse
    {
        BranchScope::assertWritable($productCategory->branch_id);

        // Block instead of silently detaching: the FK is nullOnDelete, so
        // deleting would clear the category on every product (including
        // trashed ones) and orphan children with no warning. Scope-free
        // checks — a session pin must not hide foreign-branch usage.
        if (Product::withTrashed()->withoutGlobalScopes()
            ->where('company_id', $productCategory->company_id)
            ->where('category_id', $productCategory->id)->exists()) {
            return response()->json(['message' => __('Cannot delete a category that is in use by products')], 422);
        }

        if ($productCategory->children()->exists()) {
            return response()->json(['message' => __('Cannot delete a category that has child categories')], 422);
        }

        $oldValues = $productCategory->getAttributes();
        $name = $productCategory->name;

        DB::transaction(function () use ($productCategory, $oldValues, $name) {
            $productCategory->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Product category deleted successfully')]);
    }

    /**
     * Server-side guard matching the UI's exclude_id filter — a crafted
     * request must not self-parent a category or reparent it under one
     * of its own descendants (which would cycle the tree).
     */
    private function assertNoParentCycle(?ProductCategory $category, ?int $parentId): void
    {
        if (! $parentId) {
            return;
        }

        if ($category && (int) $category->id === (int) $parentId) {
            abort(422, __('A category cannot be its own parent.'));
        }

        // Walk the proposed parent's ancestor chain. If the category being
        // edited appears among them, the move would create a cycle. The
        // visited-set also protects the walk itself against any cycle that
        // predates this guard.
        $visited = [$parentId => true];
        $cursor = $parentId;

        while ($cursor) {
            $next = ProductCategory::where('id', $cursor)->value('parent_id');
            if (! $next) {
                return;
            }
            if ($category && (int) $next === (int) $category->id) {
                abort(422, __('A category cannot be moved under its own descendant.'));
            }
            if (isset($visited[$next])) {
                // A legacy cycle already exists — refuse to extend it
                // rather than loop forever.
                abort(422, __('The selected parent belongs to a circular category chain.'));
            }
            $visited[$next] = true;
            $cursor = $next;
        }
    }

    private function logAudit(string $action, ?ProductCategory $category, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $category?->company_id ?? session('current_company_id'),
            'branch_id' => $category?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'product_category',
            'action' => $action,
            'subject_type' => 'ProductCategory',
            'subject_id' => $category?->id,
            'subject_name' => $subjectName ?? ($category?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $category?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown category';

        return match ($action) {
            'created' => "Created product category \"{$name}\"",
            'updated' => "Updated product category \"{$name}\"",
            'deleted' => "Deleted product category \"{$name}\"",
            default => "{$action} product category \"{$name}\"",
        };
    }
}
