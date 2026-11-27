<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Support\BranchScope;

use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Allowance;
use App\Models\HRMbot\PayslipItem;
use App\Services\HRMbot\PayslipSyncService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\AuditLog;

use App\Support\TableParams;

class EmployeeAllowanceController extends Controller
{
    use SortsTable, ExportsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
    ) {}
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $companyId = BranchScope::applyContext($request);
        $query = EmployeeAllowance::query()
            ->select('employee_allowance.*')
            ->join('employees', 'employees.id', '=', 'employee_allowance.employee_id')
            ->join('allowances', 'allowances.id', '=', 'employee_allowance.allowance_id')
            ->with(['employee.department', 'allowance']);

        if (!$companyId) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('employees.company_id', $companyId)
                ->where('allowances.company_id', $companyId);
        }

        BranchScope::constrain($query, 'employees.branch_id', $request);
        BranchScope::constrain($query, 'employee_allowance.branch_id', $request, true);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('allowances.name', 'like', "%{$search}%")
                    ->orWhere('allowances.code', 'like', "%{$search}%");
            });
        }

        if ($request->has('employee_id')) {
            $query->where('employee_allowance.employee_id', $request->employee_id);
        }

        if ($request->has('allowance_id')) {
            $query->where('employee_allowance.allowance_id', $request->allowance_id);
        }

        $this->applySort($query, $request, [
            'employee' => 'employees.last_name',
            'employee_number' => 'employees.employee_number',
            'allowance' => 'allowances.name',
            'amount' => 'employee_allowance.amount',
            'start_date' => 'employee_allowance.start_date',
            'end_date' => 'employee_allowance.end_date',
            'created_at' => 'employee_allowance.created_at',
        ], 'employee_allowance.created_at');

        if ($response = $this->exportTable($request, clone $query, 'employee_allowances', [
            ['key' => 'employee', 'label' => __('Employee'), 'accessor' => fn ($row) => trim(($row->employee->first_name ?? '') . ' ' . ($row->employee->last_name ?? ''))],
            ['key' => 'employee_number', 'label' => __('Employee #'), 'accessor' => fn ($row) => $row->employee->employee_number ?? ''],
            ['key' => 'allowance', 'label' => __('Allowance'), 'accessor' => fn ($row) => $row->allowance->name ?? ''],
            ['key' => 'amount', 'label' => __('Amount'), 'accessor' => fn ($row) => $row->amount ?? $row->allowance->amount],
            ['key' => 'currency_code', 'label' => __('Currency'), 'accessor' => fn ($row) => $row->currency_code ?: $row->allowance->currency_code],
            ['key' => 'start_date', 'label' => __('Start Date'), 'accessor' => fn ($row) => $row->start_date?->format('Y-m-d')],
            ['key' => 'end_date', 'label' => __('End Date'), 'accessor' => fn ($row) => $row->end_date?->format('Y-m-d')],
        ])) {
            return $response;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    public function forEmployee(Request $request, Employee $employee): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        if (!$companyId || (int) $employee->company_id !== (int) $companyId) {
            abort(404, __('Employee not found.'));
        }

        $query = EmployeeAllowance::with('allowance')
            ->where('employee_id', $employee->id);
        BranchScope::constrain($query, 'employee_allowance.branch_id', $request, true);

        return response()->json([
            'data' => $query->orderBy('start_date')->orderBy('id')->limit(500)->get(),
        ]);
    }

    public function show(EmployeeAllowance $employeeAllowance): JsonResponse
    {
        $employeeAllowance->load(['employee.department', 'allowance']);

        return response()->json(['data' => $employeeAllowance]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->validationRules());

        $validated = $this->applyRecurrenceDefaults($validated);

        $this->assertNoOverlappingAssignment($validated);

        $validated['company_id'] = Session::get('current_company_id');
        // Employee-owned row — the assignment belongs at the employee's
        // branch, not wherever the actor's session happens to be pinned.
        $employee = Employee::findOrFail($validated['employee_id']);
        if ($employee->status !== 'active') {
            return response()->json([
                'message' => __('Only active employees can be processed — :name is :status.', ['name' => $employee->name, 'status' => $employee->status]),
            ], 422);
        }
        $validated['branch_id'] = $employee->branch_id;

        $assignment = DB::transaction(function () use ($validated) {
            $assignment = EmployeeAllowance::create($validated);
            $assignment->load(['employee.department', 'allowance']);
            $this->logAudit('created', $assignment, null, $assignment->getAttributes());
            return $assignment;
        });

        // Auto-sync draft payslips for this employee
        $this->payslipSyncService->syncForEmployee($validated['employee_id']);

        return response()->json([
            'message' => __('Allowance assigned to employee successfully'),
            'data' => $assignment->fresh(['employee.department', 'allowance']),
        ], 201);
    }

    public function update(Request $request, EmployeeAllowance $employeeAllowance): JsonResponse
    {
        $validated = $request->validate($this->validationRules($employeeAllowance));

        $validated = $this->applyRecurrenceDefaults($validated);
        $this->assertNoOverlappingAssignment($validated, $employeeAllowance->id);
        // Employee may have been re-pointed — re-stamp its branch.
        $validated['branch_id'] = Employee::withoutGlobalScopes()->whereKey($validated['employee_id'])->value('branch_id');
        $oldValues = $employeeAllowance->getAttributes();

        $employeeAllowance = DB::transaction(function () use ($validated, $employeeAllowance, $oldValues) {
            $employeeAllowance->update($validated);
            $employeeAllowance->load(['employee.department', 'allowance']);
            $this->logAudit('updated', $employeeAllowance, $oldValues, $employeeAllowance->getAttributes());
            return $employeeAllowance;
        });

        // Auto-sync draft payslips for this employee
        $this->payslipSyncService->syncForEmployee($validated['employee_id']);

        return response()->json([
            'message' => __('Employee allowance updated successfully'),
            'data' => $employeeAllowance->fresh(['employee.department', 'allowance']),
        ]);
    }

    public function destroy(EmployeeAllowance $employeeAllowance): JsonResponse
    {
        $employeeAllowance->load(['employee', 'allowance']);

        // Never hard-delete an assignment that already reached processed
        // payslips — history must survive. Items link by type+name only,
        // so match on the employee's own payslips. Draft-only usage is
        // fine to delete: the re-sync rebuilds drafts anyway.
        $used = PayslipItem::where('type', 'allowance')
            ->where('name', $employeeAllowance->allowance?->name)
            ->whereHas('payslip', fn ($q) => $q
                ->where('employee_id', $employeeAllowance->employee_id)
                ->where('status', '!=', 'draft'))
            ->exists();
        if ($used) {
            abort(422, __('This allowance already appears on processed payslips for the employee — set an end date instead of deleting, so history stays intact.'));
        }

        $employeeId = $employeeAllowance->employee_id;
        $oldValues = $employeeAllowance->getAttributes();

        DB::transaction(function () use ($employeeAllowance, $oldValues) {
            $employeeAllowance->delete();
            $this->logAudit('deleted', $employeeAllowance, $oldValues, null);
        });

        // Auto-sync draft payslips for this employee
        $this->payslipSyncService->syncForEmployee($employeeId);

        return response()->json(['message' => __('Employee allowance removed successfully')]);
    }

    /**
     * Single source of truth for the assignment form's rules — the
     * assistant's get_form_schema tool reads this same method, so the two
     * never diverge.
     */
    public function validationRules(?EmployeeAllowance $assignment = null): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'allowance_id' => ['required', \App\Support\TenantRule::existsForBranch('allowances')],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'currency_code' => ['nullable', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($assignment?->currency_code)],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'recurrence_type' => ['nullable', Rule::in(['forever', 'fixed_period'])],
            'recurrence_months' => ['nullable', 'integer', 'min:1'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function logAudit(string $action, ?EmployeeAllowance $assignment, ?array $oldValues = null, ?array $newValues = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $assignment?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'allowance',
            'action' => $action,
            'subject_type' => 'EmployeeAllowance',
            'subject_id' => $assignment?->id,
            'subject_name' => $assignment?->allowance?->name,
            'description' => $this->buildDescription($action, $assignment),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?EmployeeAllowance $assignment): string
    {
        $employeeName = $assignment?->employee?->name ?? 'Unknown employee';
        $allowanceName = $assignment?->allowance?->name ?? 'Unknown allowance';

        return match ($action) {
            'created' => "Assigned allowance \"{$allowanceName}\" to employee \"{$employeeName}\"",
            'updated' => "Updated allowance assignment \"{$allowanceName}\" for employee \"{$employeeName}\"",
            'deleted' => "Removed allowance assignment \"{$allowanceName}\" from employee \"{$employeeName}\"",
            default => "{$action} allowance assignment \"{$allowanceName}\" for employee \"{$employeeName}\"",
        };
    }

    private function assertNoOverlappingAssignment(array $validated, ?int $excludeId = null): void
    {
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        $query = EmployeeAllowance::where('employee_id', $validated['employee_id'])
            ->where('allowance_id', $validated['allowance_id'])
            ->where('company_id', session('current_company_id'));

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        // Two nullable intervals overlap unless one ends strictly before the other starts.
        $query->whereRaw("
            NOT (
                (employee_allowance.end_date IS NOT NULL AND ? IS NOT NULL AND employee_allowance.end_date < ?)
                OR
                (employee_allowance.start_date IS NOT NULL AND ? IS NOT NULL AND employee_allowance.start_date > ?)
            )
        ", [$start, $start, $end, $end]);

        if ($query->exists()) {
            abort(422, __('This employee already has an overlapping allowance assignment.'));
        }
    }

    private function applyRecurrenceDefaults(array $validated): array
    {
        $recurrenceType = $validated['recurrence_type'] ?? 'forever';
        $recurrenceMonths = $validated['recurrence_months'] ?? null;
        $startDate = $validated['start_date'] ?? null;

        if ($recurrenceType === 'fixed_period' && $recurrenceMonths && $startDate && empty($validated['end_date'])) {
            $validated['end_date'] = Carbon::parse($startDate)->addMonths($recurrenceMonths)->toDateString();
        }

        if ($recurrenceType === 'forever') {
            $validated['end_date'] = null;
            $validated['recurrence_months'] = null;
        }

        return $validated;
    }
}
