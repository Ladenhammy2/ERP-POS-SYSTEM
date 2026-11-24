<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Models\POSbot\ExpenseCategory;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\BranchScope;
use App\Support\TableParams;

class ExpenseCategoryController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = ExpenseCategory::query()
            ->select('expense_categories.*')
            ->with('parent:id,name,code')
            ->leftJoin('expense_categories as parent_categories', 'expense_categories.parent_id', '=', 'parent_categories.id');

        if ($request->filled('status')) {
            $query->where('expense_categories.status', $request->status);
        }

        if ($request->filled('parent_id')) {
            $query->where('expense_categories.parent_id', $request->parent_id);
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('expense_categories.name', 'like', "%{$search}%")
                  ->orWhere('expense_categories.code', 'like', "%{$search}%")
                  ->orWhere('expense_categories.description', 'like', "%{$search}%")
                  ->orWhere('parent_categories.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'name' => 'expense_categories.name',
            'code' => 'expense_categories.code',
            'parent' => 'parent_categories.name',
            'parent.name' => 'parent_categories.name',
            'status' => 'expense_categories.status',
            'created_at' => 'expense_categories.created_at',
        ], 'expense_categories.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'expense-categories', 'Expense Categories')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    public function search(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);

        $query = ExpenseCategory::select(['id', 'name', 'code', 'parent_id'])
            ->where('status', 'active')
            ->orderBy('name');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        if ($request->filled('exclude_id')) {
            $query->where('id', '!=', $request->exclude_id);
        }

        $limit = min(max((int) $request->input('limit', 50), 1), 100);

        return response()->json(['data' => $query->limit($limit)->get()]);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn ($row) => $row->name],
            ['name' => 'code', 'label' => __('Code'), 'accessor' => fn ($row) => $row->code],
            ['name' => 'parent', 'label' => __('Parent'), 'accessor' => fn ($row) => $row->parent?->name ?? ''],
            ['name' => 'description', 'label' => __('Description'), 'accessor' => fn ($row) => $row->description],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
            ['name' => 'created_at', 'label' => __('Created'), 'accessor' => fn ($row) => $row->created_at?->toDateTimeString()],
        ];
    }

    public function lookup(ExpenseCategory $expenseCategory): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $expenseCategory->id,
            'name' => $expenseCategory->name,
            'code' => $expenseCategory->code,
            'parent_id' => $expenseCategory->parent_id,
        ]]);
    }

    public function show(ExpenseCategory $expenseCategory): JsonResponse
    {
        $expenseCategory->load('parent:id,name,code');

        return response()->json(['data' => $expenseCategory]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50'],
            'parent_id' => ['nullable', \App\Support\TenantRule::existsForBranch('expense_categories')],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:active,inactive'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        $category = DB::transaction(function () use ($validated, $branchId) {
            $category = ExpenseCategory::create(array_merge($validated, [
                'branch_id' => $branchId,
            ]));

            $this->logAudit('created', $category);

            return $category;
        });

        return response()->json([
            'message' => __('Expense category created successfully'),
            'data' => $category->load('parent:id,name,code'),
        ], 201);
    }

    public function update(Request $request, ExpenseCategory $expenseCategory): JsonResponse
    {
        BranchScope::assertWritable($expenseCategory->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:50'],
            'parent_id' => ['nullable', \App\Support\TenantRule::existsForBranch('expense_categories')],
            'description' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:active,inactive'],
        ]);

        // Prevent setting parent to self
        if (!empty($validated['parent_id']) && (int) $validated['parent_id'] === $expenseCategory->id) {
            return response()->json(['message' => __('A category cannot be its own parent')], 422);
        }

        $oldAttributes = $expenseCategory->getAttributes();

        DB::transaction(function () use ($expenseCategory, $validated, $oldAttributes) {
            $expenseCategory->update($validated);

            $this->logAudit('updated', $expenseCategory, $oldAttributes);
        });

        return response()->json([
            'message' => __('Expense category updated successfully'),
            'data' => $expenseCategory->fresh()->load('parent:id,name,code'),
        ]);
    }

    public function destroy(ExpenseCategory $expenseCategory): JsonResponse
    {
        BranchScope::assertWritable($expenseCategory->branch_id);

        // Scope-free usage check — expenses are branch-owned, so a session
        // pin would hide foreign-branch rows still filed under this category.
        if ($expenseCategory->expenses()->withoutGlobalScopes()
            ->where('company_id', $expenseCategory->company_id)->exists()) {
            return response()->json(['message' => __('Cannot delete a category that is in use by expenses')], 422);
        }

        if ($expenseCategory->children()->exists()) {
            return response()->json(['message' => __('Cannot delete a category that has child categories')], 422);
        }

        DB::transaction(function () use ($expenseCategory) {
            $expenseCategory->delete();

            $this->logAudit('deleted', $expenseCategory);
        });

        return response()->json(['message' => __('Expense category deleted successfully')]);
    }

    private function logAudit(string $action, ExpenseCategory $category, ?array $oldValues = null): void
    {
        AuditLog::create([
            'company_id' => $category->company_id ?? session('current_company_id'),
            'branch_id' => $category->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'expense_category',
            'action' => $action,
            'subject_type' => 'ExpenseCategory',
            'subject_id' => $category->id,
            'subject_name' => $category->name,
            'description' => "Expense category {$category->name} {$action}",
            'old_values' => $oldValues,
            'new_values' => $category->fresh()?->getAttributes() ?? $category->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
