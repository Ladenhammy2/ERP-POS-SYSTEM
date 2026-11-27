<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Support\BranchScope;

use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\PayslipItem;
use App\Services\HRMbot\PayslipSyncService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\AuditLog;
use App\Support\TableParams;

class EmployeeDeductionController extends Controller
{
    use SortsTable, ExportsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
    ) {}
    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $companyId = BranchScope::applyContext($request);
        $query = EmployeeDeduction::query()
            ->select('employee_deduction.*')
            ->join('employees', 'employees.id', '=', 'employee_deduction.employee_id')
            ->join('deductions', 'deductions.id', '=', 'employee_deduction.deduction_id')
            ->with(['employee.department', 'deduction']);

        if (!$companyId) {
            $query->whereRaw('1 = 0');
        } else {
            $query->where('employees.company_id', $companyId)
                ->where('deductions.company_id', $companyId);
        }

        BranchScope::constrain($query, 'employees.branch_id', $request);
        BranchScope::constrain($query, 'employee_deduction.branch_id', $request, true);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('deductions.name', 'like', "%{$search}%")
                    ->orWhere('deductions.code', 'like', "%{$search}%");
            });
        }

        if ($request->has('employee_id')) {
            $query->where('employee_deduction.employee_id', $request->employee_id);
        }

        if ($request->has('deduction_id')) {
            $query->where('employee_deduction.deduction_id', $request->deduction_id);
        }

        $this->applySort($query, $request, [
            'employee' => 'employees.last_name',
            'employee_number' => 'employees.employee_number',
            'deduction' => 'deductions.name',
            'amount' => 'employee_deduction.amount',
            'start_date' => 'employee_deduction.start_date',
            'end_date' => 'employee_deduction.end_date',
            'created_at' => 'employee_deduction.created_at',
        ], 'employee_deduction.created_at');

        if ($response = $this->exportTable($request, clone $query, 'employee_deductions', [
            ['key' => 'employee', 'label' => __('Employee'), 'accessor' => fn ($row) => trim(($row->employee->first_name ?? '') . ' ' . ($row->employee->last_name ?? ''))],
            ['key' => 'employee_number', 'label' => __('Employee #'), 'accessor' => fn ($row) => $row->employee->employee_number ?? ''],
            ['key' => 'deduction', 'label' => __('Deduction'), 'accessor' => fn ($row) => $row->deduction->name ?? ''],
            ['key' => 'amount', 'label' => __('Amount'), 'accessor' => fn ($row) => $row->amount ?? $row->deduction->amount],
            ['key' => 'currency_code', 'label' => __('Currency'), 'accessor' => fn ($row) => $row->currency_code ?: $row->deduction->currency_code],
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

        $query = EmployeeDeduction::with('deduction')
            ->where('employee_id', $employee->id);
        BranchScope::constrain($query, 'employee_deduction.branch_id', $request, true);

        return response()->json([
            'data' => $query->orderBy('start_date')->orderBy('id')->limit(500)->get(),
        ]);
    }

    public function show(EmployeeDeduction $employeeDeduction): JsonResponse
    {
        $employeeDeduction->load(['employee.department', 'deduction']);

        return response()->json(['data' => $employeeDeduction]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->validationRules());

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

        $this->assertNoOverlappingAssignment($validated);

        $assignment = DB::transaction(function () use ($validated) {
            $assignment = EmployeeDeduction::create($validated);
            $assignment->load(['employee.department', 'deduction']);
            $this->logAudit('created', $assignment, null, $assignment->getAttributes());
            return $assignment;
        });

        // Auto-sync draft payslips for this employee
        $this->payslipSyncService->syncForEmployee($validated['employee_id']);

        return response()->json([
            'message' => __('Deduction assigned to employee successfully'),
            'data' => $assignment->fresh(['employee.department', 'deduction']),
        ], 201);
    }

    public function update(Request $request, EmployeeDeduction $employeeDeduction): JsonResponse
    {
        $validated = $request->validate($this->validationRules($employeeDeduction));

        $this->assertNoOverlappingAssignment($validated, $employeeDeduction->id);
        // Employee may have been re-pointed — re-stamp its branch.
        $validated['branch_id'] = Employee::withoutGlobalScopes()->whereKey($validated['employee_id'])->value('branch_id');
        $oldValues = $employeeDeduction->getAttributes();

        $employeeDeduction = DB::transaction(function () use ($validated, $employeeDeduction, $oldValues) {
            $employeeDeduction->update($validated);
            $employeeDeduction->load(['employee.department', 'deduction']);
            $this->logAudit('updated', $employeeDeduction, $oldValues, $employeeDeduction->getAttributes());
            return $employeeDeduction;
        });

        // Auto-sync draft payslips for this employee
        $this->payslipSyncService->syncForEmployee($validated['employee_id']);

        return response()->json([
            'message' => __('Employee deduction updated successfully'),
            'data' => $employeeDeduction->fresh(['employee.department', 'deduction']),
        ]);
    }

    public function destroy(EmployeeDeduction $employeeDeduction): JsonResponse
    {
        $employeeDeduction->load(['employee', 'deduction']);

        // Never hard-delete an assignment that already reached processed
        // payslips — draft-only usage is fine (re-sync rebuilds drafts).
        $used = PayslipItem::where('type', 'deduction')
            ->where('name', $employeeDeduction->deduction?->name)
            ->whereHas('payslip', fn ($q) => $q
                ->where('employee_id', $employeeDeduction->employee_id)
                ->where('status', '!=', 'draft'))
            ->exists();
        if ($used) {
            abort(422, __('This deduction already appears on processed payslips for the employee — set an end date instead of deleting, so history stays intact.'));
        }

        $employeeId = $employeeDeduction->employee_id;
        $oldValues = $employeeDeduction->getAttributes();

        DB::transaction(function () use ($employeeDeduction, $oldValues) {
            $employeeDeduction->delete();
            $this->logAudit('deleted', $employeeDeduction, $oldValues, null);
        });

        // Auto-sync draft payslips for this employee
        $this->payslipSyncService->syncForEmployee($employeeId);

        return response()->json(['message' => __('Employee deduction removed successfully')]);
    }

    /**
     * Single source of truth for the assignment form's rules — the
     * assistant's get_form_schema tool reads this same method, so the two
     * never diverge.
     */
    public function validationRules(?EmployeeDeduction $assignment = null): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'deduction_id' => ['required', \App\Support\TenantRule::existsForBranch('deductions')],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'currency_code' => ['nullable', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($assignment?->currency_code)],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function logAudit(string $action, ?EmployeeDeduction $assignment, ?array $oldValues = null, ?array $newValues = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $assignment?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'deduction',
            'action' => $action,
            'subject_type' => 'EmployeeDeduction',
            'subject_id' => $assignment?->id,
            'subject_name' => $assignment?->deduction?->name,
            'description' => $this->buildDescription($action, $assignment),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function assertNoOverlappingAssignment(array $validated, ?int $excludeId = null): void
    {
        $start = $validated['start_date'] ?? null;
        $end = $validated['end_date'] ?? null;

        $query = EmployeeDeduction::where('employee_id', $validated['employee_id'])
            ->where('deduction_id', $validated['deduction_id'])
            ->where('company_id', session('current_company_id'));

        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        // Two nullable intervals overlap unless one ends strictly before the other starts.
        $query->whereRaw("
            NOT (
                (employee_deduction.end_date IS NOT NULL AND ? IS NOT NULL AND employee_deduction.end_date < ?)
                OR
                (employee_deduction.start_date IS NOT NULL AND ? IS NOT NULL AND employee_deduction.start_date > ?)
            )
        ", [$start, $start, $end, $end]);

        if ($query->exists()) {
            abort(422, __('This employee already has an overlapping deduction assignment.'));
        }
    }

    private function buildDescription(string $action, ?EmployeeDeduction $assignment): string
    {
        $employeeName = $assignment?->employee?->name ?? 'Unknown employee';
        $deductionName = $assignment?->deduction?->name ?? 'Unknown deduction';

        return match ($action) {
            'created' => "Assigned deduction \"{$deductionName}\" to employee \"{$employeeName}\"",
            'updated' => "Updated deduction assignment \"{$deductionName}\" for employee \"{$employeeName}\"",
            'deleted' => "Removed deduction assignment \"{$deductionName}\" from employee \"{$employeeName}\"",
            default => "{$action} deduction assignment \"{$deductionName}\" for employee \"{$employeeName}\"",
        };
    }
}
