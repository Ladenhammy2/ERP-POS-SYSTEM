<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\Branch;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use App\Support\BranchScope;
use App\Support\TableParams;

class DepartmentController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = Department::with('headOfDepartment')
            ->select('departments.*')
            ->leftJoin('employees', 'employees.id', '=', 'departments.head_of_department_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('departments.name', 'like', "%{$search}%")
                    ->orWhere('departments.code', 'like', "%{$search}%")
                    ->orWhere('departments.description', 'like', "%{$search}%")
                    ->orWhere('departments.status', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('departments.status', $request->input('status'));
        }

        $this->applySort($query, $request, [
            'name' => 'departments.name',
            'code' => 'departments.code',
            'head_of_department' => 'employees.first_name',
            'status' => 'departments.status',
        ], 'departments.name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'departments', 'Departments')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'value' => fn($row) => $row->name],
            ['name' => 'code', 'label' => __('Code'), 'value' => fn($row) => $row->code],
            ['name' => 'description', 'label' => __('Description'), 'value' => fn($row) => $row->description],
            ['name' => 'head_of_department', 'label' => __('Head'), 'value' => fn($row) => $row->headOfDepartment?->name],
            ['name' => 'status', 'label' => __('Status'), 'value' => fn($row) => $row->status],
        ];
    }

    /**
     * Lightweight search endpoint for autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = Department::query()->where('status', 'active');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%");
            });
        }

        $departments = $query->orderBy('name')->limit($limit)->get(['id', 'name', 'code']);

        return response()->json(['data' => $departments]);
    }

    public function store(Request $request): JsonResponse
    {
        // Idempotent create — a replayed POST returns the original row
        // instead of a duplicate (see App\Support\Idempotent).
        if ($existing = \App\Support\Idempotent::existing(Department::class, $request)) {
            return response()->json([
                'message' => __('Department created successfully'),
                'data' => $existing->load('headOfDepartment'),
            ], 200);
        }

        BranchScope::normalizeBranchField($request);

        $validated = $request->validate($this->validationRules() + [
            \App\Support\Idempotent::FIELD => \App\Support\Idempotent::rule(),
        ]);

        BranchScope::assertCanAccess($validated['branch_id'] ?? null);
        $this->assertActiveHead($validated['head_of_department_id'] ?? null);

        $department = \App\Support\Idempotent::run(
            $request, Department::class, fn () => Department::create($validated)
        );

        $this->logAudit('created', $department, null, $department->getAttributes());

        return response()->json([
            'message' => __('Department created successfully'),
            'data' => $department->load('headOfDepartment'),
        ], 201);
    }

    /**
     * Lightweight label resolution for async selects; unlike show(), this
     * is not an audit-worthy detail view.
     */
    public function lookup(Department $department): JsonResponse
    {
        return response()->json(['data' => $department->only(['id', 'name', 'code'])]);
    }

    public function show(Department $department): JsonResponse
    {
        $this->logAudit('viewed', $department);

        return response()->json(['data' => $department->load('headOfDepartment')]);
    }

    public function update(Request $request, Department $department): JsonResponse
    {
        BranchScope::normalizeBranchField($request);

        $validated = $request->validate($this->validationRules($department));

        BranchScope::assertCanAccess($validated['branch_id'] ?? null);
        $this->assertActiveHead($validated['head_of_department_id'] ?? null);

        $oldValues = $department->getAttributes();

        $department->update($validated);

        $this->logAudit('updated', $department, $oldValues, $department->fresh()->getAttributes());

        return response()->json([
            'message' => __('Department updated successfully'),
            'data' => $department->load('headOfDepartment'),
        ]);
    }

    public function destroy(Department $department): JsonResponse
    {
        // Usage check — deleting nulls employees.department_id and
        // users.department_id (nullOnDelete), silently unassigning every
        // holder. Refuse while anything references the department; the
        // supported "hide it" path is Status = inactive. Branch scope is
        // bypassed so a restricted admin sees the true count.
        $employeeCount = Employee::withoutGlobalScopes()
            ->where('department_id', $department->id)->count();
        $userCount = \App\Models\User::where('department_id', $department->id)->count();

        if ($employeeCount > 0 || $userCount > 0) {
            $parts = [];
            if ($employeeCount) {
                $parts[] = "{$employeeCount} employee" . ($employeeCount === 1 ? '' : 's');
            }
            if ($userCount) {
                $parts[] = "{$userCount} user" . ($userCount === 1 ? '' : 's');
            }
            throw \Illuminate\Validation\ValidationException::withMessages([
                'department' => "This department is assigned to " . implode(' and ', $parts)
                    . ". Reassign them first, or set the department to inactive to hide it from pickers.",
            ]);
        }

        $oldValues = $department->getAttributes();
        $departmentName = $department->name;

        $department->delete();

        $this->logAudit('deleted', null, $oldValues, null, $departmentName);

        return response()->json([
            'message' => __('Department deleted successfully'),
        ]);
    }

    /**
     * Single source of truth for the department form's rules — the assistant's
     * get_form_schema tool reads this same method, so the two never diverge.
     */
    public function validationRules(?Department $department = null): array
    {
        $code = \App\Support\TenantRule::unique('departments', 'code');
        if ($department) {
            $code->ignore($department->id);
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:50', $code],
            'description' => ['nullable', 'string', 'max:1000'],
            'head_of_department_id' => ['nullable', \App\Support\TenantRule::existsForBranch('employees')],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'branch_id' => $this->companyHasBranches()
                ? ['required', 'integer', \App\Support\TenantRule::exists('branches')]
                : ['nullable', 'integer', \App\Support\TenantRule::exists('branches')],
        ];
    }

    /**
     * The head must be an active employee — existsForBranch only proves the
     * person exists in scope, not that they're still employable. Branch
     * scope is bypassed to match how head labels resolve on the list.
     */
    private function assertActiveHead(?int $headId): void
    {
        if ($headId
            && ! Employee::withoutGlobalScope('branch')->whereKey($headId)->where('status', 'active')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'head_of_department_id' => 'The department head must be an active employee.',
            ]);
        }
    }

    private function logAudit(string $action, ?Department $department, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $department?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'department',
            'action' => $action,
            'subject_type' => 'Department',
            'subject_id' => $department?->id,
            'subject_name' => $subjectName ?? ($department?->name ?? null),
            'description' => $this->buildDescription($action, $department?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $departmentName): string
    {
        $name = $departmentName ?? 'Unknown department';

        return match ($action) {
            'created' => "Created department \"{$name}\"",
            'updated' => "Updated department \"{$name}\"",
            'deleted' => "Deleted department \"{$name}\"",
            'viewed' => "Viewed department \"{$name}\"",
            default => "{$action} department \"{$name}\"",
        };
    }

    /**
     * Departments must carry a branch once the company has any — a NULL
     * branch_id would be invisible to every branch-restricted user.
     */
    private function companyHasBranches(): bool
    {
        $companyId = BranchScope::companyId();

        return $companyId !== null
            && Branch::where('company_id', $companyId)->exists();
    }
}
