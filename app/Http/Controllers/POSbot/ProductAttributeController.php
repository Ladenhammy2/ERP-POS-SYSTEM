<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\POSbot\ProductAttribute;
use App\Models\POSbot\ProductAttributeValue;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\BranchScope;
use App\Support\TableParams;

class ProductAttributeController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = ProductAttribute::with(['values' => function ($q) {
            $q->orderBy('sort_order');
        }])->withCount('values');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('label', 'like', "%{$search}%")
                    ->orWhereHas('values', fn ($valueQuery) => $valueQuery->where('value', 'like', "%{$search}%"));
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('display_type')) {
            $query->where('display_type', $request->display_type);
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'label' => __('label'),
            'display_type' => 'display_type',
            'values_count' => 'values_count',
            'sort_order' => 'sort_order',
            'is_active' => 'is_active',
        ], 'sort_order', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'product-attributes', 'Product Attributes')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    public function options(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);

        $limit = min(max((int) $request->input('limit', 100), 1), 500);
        $query = ProductAttribute::with(['values' => fn ($valueQuery) => $valueQuery->where('is_active', true)->orderBy('sort_order')])
            ->where('is_active', true);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('label', 'like', "%{$search}%");
            });
        }

        $attributes = $query
            ->orderBy('sort_order')
            ->orderBy('name')
            ->limit($limit)
            ->get();

        return response()->json(['data' => $attributes]);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['name' => 'label', 'label' => __('Label'), 'accessor' => fn ($row) => $row->label],
            ['name' => 'display_type', 'label' => __('Display Type'), 'accessor' => fn ($row) => $row->display_type],
            ['name' => 'values', 'label' => __('Values'), 'accessor' => fn ($row) => $row->values->pluck('value')->implode(', ')],
            ['name' => 'values_count', 'label' => __('Option Count'), 'accessor' => fn ($row) => $row->values_count],
            ['name' => 'sort_order', 'label' => __('Order'), 'accessor' => fn ($row) => $row->sort_order],
            ['name' => 'is_active', 'label' => __('Status'), 'accessor' => fn ($row) => $row->is_active ? 'Active' : 'Inactive'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'label' => ['nullable', 'string', 'max:255'],
            'display_type' => ['required', 'in:buttons,swatches,dropdown,radio'],
            'category_filter' => ['nullable', 'array', 'max:500'],
            'category_filter.*' => ['integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'values' => ['nullable', 'array', 'max:500'],
            'values.*.value' => ['required', 'string', 'max:255'],
            'values.*.code' => ['nullable', 'string', 'max:100'],
            'values.*.color_hex' => ['nullable', 'string', 'max:20'],
            'values.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'values.*.is_active' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        $attribute = DB::transaction(function () use ($validated, $branchId) {
            $attribute = ProductAttribute::create([
                'company_id' => session('current_company_id'),
                'branch_id' => $branchId,
                'name' => $validated['name'],
                'label' => $validated['label'] ?? null,
                'display_type' => $validated['display_type'],
                'category_filter' => $validated['category_filter'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);

            if (!empty($validated['values'])) {
                $order = 0;
                foreach ($validated['values'] as $val) {
                    ProductAttributeValue::create([
                        'product_attribute_id' => $attribute->id,
                        'company_id' => session('current_company_id'),
                        'branch_id' => $branchId,
                        'value' => $val['value'],
                        'code' => $val['code'] ?? null,
                        'color_hex' => $val['color_hex'] ?? null,
                        'sort_order' => $val['sort_order'] ?? $order,
                        'is_active' => $val['is_active'] ?? true,
                    ]);
                    $order++;
                }
            }

            $this->logAudit('created', $attribute->fresh(), null, $attribute->fresh()->toArray());

            return $attribute;
        });

        return response()->json([
            'message' => __('Product attribute created successfully'),
            'data' => $attribute->fresh()->load('values'),
        ], 201);
    }

    public function show(ProductAttribute $productAttribute): JsonResponse
    {
        return response()->json([
            'data' => $productAttribute->load('values'),
        ]);
    }

    public function update(Request $request, ProductAttribute $productAttribute): JsonResponse
    {
        BranchScope::assertWritable($productAttribute->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'label' => ['nullable', 'string', 'max:255'],
            'display_type' => ['required', 'in:buttons,swatches,dropdown,radio'],
            'category_filter' => ['nullable', 'array', 'max:500'],
            'category_filter.*' => ['integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'values' => ['nullable', 'array', 'max:500'],
            'values.*.id' => ['nullable', 'integer', 'min:1'],
            'values.*.value' => ['required', 'string', 'max:255'],
            'values.*.code' => ['nullable', 'string', 'max:100'],
            'values.*.color_hex' => ['nullable', 'string', 'max:20'],
            'values.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'values.*.is_active' => ['nullable', 'boolean'],
        ]);

        $oldValues = $productAttribute->load('values')->toArray();

        DB::transaction(function () use ($validated, $productAttribute, $oldValues) {
            $productAttribute->update([
                'name' => $validated['name'],
                'label' => $validated['label'] ?? null,
                'display_type' => $validated['display_type'],
                'category_filter' => $validated['category_filter'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'sort_order' => $validated['sort_order'] ?? 0,
            ]);

            $incomingIds = [];
            $order = 0;
            foreach ($validated['values'] ?? [] as $val) {
                $data = [
                    'value' => $val['value'],
                    'code' => $val['code'] ?? null,
                    'color_hex' => $val['color_hex'] ?? null,
                    'sort_order' => $val['sort_order'] ?? $order,
                    'is_active' => $val['is_active'] ?? true,
                ];

                if (!empty($val['id'])) {
                    $existing = ProductAttributeValue::find($val['id']);
                    if ($existing && $existing->product_attribute_id === $productAttribute->id) {
                        $existing->update($data);
                        $incomingIds[] = $existing->id;
                    }
                } else {
                    $created = ProductAttributeValue::create(array_merge($data, [
                        'product_attribute_id' => $productAttribute->id,
                        'company_id' => session('current_company_id'),
                        'branch_id' => $productAttribute->branch_id,
                    ]));
                    $incomingIds[] = $created->id;
                }
                $order++;
            }

            ProductAttributeValue::where('product_attribute_id', $productAttribute->id)
                ->whereNotIn('id', $incomingIds)
                ->delete();

            $newValues = $productAttribute->fresh()->load('values')->toArray();

            $this->logAudit('updated', $productAttribute->fresh(), $oldValues, $newValues);
        });

        return response()->json([
            'message' => __('Product attribute updated successfully'),
            'data' => $productAttribute->fresh()->load('values'),
        ]);
    }

    public function destroy(ProductAttribute $productAttribute): JsonResponse
    {
        BranchScope::assertWritable($productAttribute->branch_id);

        $oldValues = $productAttribute->load('values')->toArray();
        $name = $productAttribute->name;

        DB::transaction(function () use ($productAttribute, $oldValues, $name) {
            $productAttribute->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Product attribute deleted successfully')]);
    }

    public function duplicate(ProductAttribute $productAttribute): JsonResponse
    {
        $clone = DB::transaction(function () use ($productAttribute) {
            $newAttr = ProductAttribute::create([
                'company_id' => $productAttribute->company_id,
                'branch_id' => $productAttribute->branch_id,
                'name' => $productAttribute->name . ' (Copy)',
                'label' => $productAttribute->label,
                'display_type' => $productAttribute->display_type,
                'category_filter' => $productAttribute->category_filter,
                'is_active' => $productAttribute->is_active,
                'sort_order' => $productAttribute->sort_order,
            ]);

            foreach ($productAttribute->values as $val) {
                ProductAttributeValue::create([
                    'product_attribute_id' => $newAttr->id,
                    'company_id' => $val->company_id,
                    'branch_id' => $val->branch_id,
                    'value' => $val->value,
                    'code' => $val->code,
                    'color_hex' => $val->color_hex,
                    'sort_order' => $val->sort_order,
                    'is_active' => $val->is_active,
                ]);
            }

            $this->logAudit('created', $newAttr->fresh(), null, $newAttr->fresh()->load('values')->toArray());

            return $newAttr;
        });

        return response()->json([
            'message' => __('Product attribute duplicated successfully'),
            'data' => $clone->fresh()->load('values'),
        ], 201);
    }

    private function logAudit(string $action, ?ProductAttribute $attr, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $attr?->company_id ?? session('current_company_id'),
            'branch_id' => $attr?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'product_attribute',
            'action' => $action,
            'subject_type' => 'ProductAttribute',
            'subject_id' => $attr?->id,
            'subject_name' => $subjectName ?? ($attr?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $attr?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown attribute';

        return match ($action) {
            'created' => "Created product attribute \"{$name}\"",
            'updated' => "Updated product attribute \"{$name}\"",
            'deleted' => "Deleted product attribute \"{$name}\"",
            default => "{$action} product attribute \"{$name}\"",
        };
    }
}
