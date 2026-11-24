<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\AuditLog;
use App\Services\HRMbot\AdvanceSalaryService;
use App\Services\HRMbot\PayslipSyncService;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

use App\Support\TableParams;

class AdvanceSalaryRequestController extends Controller
{
    use ExportsTable, SortsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
        protected AdvanceSalaryService $advanceSalaryService,
    ) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AdvanceSalaryRequest::with(['employee.department', 'processor'])
            ->select('advance_salary_requests.*')
            ->leftJoin('employees', 'employees.id', '=', 'advance_salary_requests.employee_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "employees.first_name || ' ' || employees.last_name"
                : "CONCAT(employees.first_name, ' ', employees.last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                    ->orWhere('advance_salary_requests.reason', 'like', "%{$search}%")
                    ->orWhere('advance_salary_requests.requested_month', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('advance_salary_requests.employee_id', $request->integer('employee_id'));
        }

        $statusCounts = (clone $query)
            ->select('advance_salary_requests.status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('advance_salary_requests.status')
            ->pluck('aggregate', 'status')
            ->toArray();

        if ($request->filled('status')) {
            $statuses = array_filter(explode(',', (string) $request->input('status')));
            count($statuses) > 1
                ? $query->whereIn('advance_salary_requests.status', $statuses)
                : $query->where('advance_salary_requests.status', $statuses[0] ?? '');
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'amount' => 'advance_salary_requests.amount',
            'requested_month' => 'advance_salary_requests.requested_month',
            'status' => 'advance_salary_requests.status',
            'created_at' => 'advance_salary_requests.created_at',
        ], 'advance_salary_requests.created_at', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'advance-salary-requests', 'Advance Salary Requests')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $paginator = $query->paginate($perPage);

        return response()->json($paginator->toArray() + ['status_counts' => $statusCounts]);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'accessor' => fn($row) => $row->employee ? trim($row->employee->first_name . ' ' . $row->employee->last_name) : null],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'accessor' => fn($row) => $row->employee?->employee_number],
            ['name' => 'amount', 'label' => __('Amount'), 'accessor' => fn($row) => trim($row->amount . ' ' . $row->currency_code)],
            ['name' => 'requested_month', 'label' => __('Month'), 'accessor' => fn($row) => $row->requested_month],
            ['name' => 'reason', 'label' => __('Reason'), 'accessor' => fn($row) => $row->reason],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'created_at', 'label' => __('Requested At'), 'accessor' => fn($row) => $row->created_at],
        ];
    }

    public function show(AdvanceSalaryRequest $advanceSalaryRequest): JsonResponse
    {
        $advanceSalaryRequest->load(['employee.department', 'processor']);

        $this->logAudit('viewed', $advanceSalaryRequest);

        return response()->json(['data' => $advanceSalaryRequest]);
    }

    public function approve(Request $request, AdvanceSalaryRequest $advanceSalaryRequest): JsonResponse
    {
        if (!in_array($advanceSalaryRequest->status, ['pending', 'stalled'])) {
            return response()->json([
                'message' => __('Only pending or stalled requests can be approved.'),
            ], 422);
        }

        // Maker-checker: the requester can never approve their own
        // advance — approval posts the disbursement journal.
        if ($advanceSalaryRequest->employee?->user_id && (int) $advanceSalaryRequest->employee->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot approve your own advance salary request.'),
            ], 422);
        }

        $validated = $request->validate([
            'admin_remarks' => ['nullable', 'string', 'max:2000'],
            'payment_account_id' => ['nullable', \App\Support\AccountingPoster::paymentAccountRule(), \App\Support\AccountingPoster::paymentAccountBranchRule($advanceSalaryRequest->branch_id)],
        ]);

        $installments = max(1, (int) ($advanceSalaryRequest->installments ?: 1));
        $installmentAmounts = $this->advanceSalaryService->splitInstallments(
            (float) $advanceSalaryRequest->amount,
            $installments
        );

        // Resolve every installment's month to its covering active payroll
        // period before writing — all must exist or the approval 422s.
        $periods = [];
        $monthCursor = Carbon::createFromFormat('Y-m', $advanceSalaryRequest->requested_month);
        for ($i = 0; $i < $installments; $i++) {
            $periods[] = $this->resolvePeriodForMonth($advanceSalaryRequest, $monthCursor, $i + 1, $installments);
            $monthCursor->addMonthNoOverflow();
        }

        // Re-check the cap with current data — salary/assignments may have
        // changed since submission. The cap is the monthly installment
        // against the requested month's available net.
        $availableNet = $this->advanceSalaryService->availableNetSalary(
            $advanceSalaryRequest->employee,
            $advanceSalaryRequest->requested_month,
            $advanceSalaryRequest->currency_code
        );
        if ($installmentAmounts[0] > $availableNet) {
            return response()->json([
                'message' => sprintf(
                    'The monthly installment (%.2f %s) exceeds the employee\'s available net salary for %s (%.2f %s). Reject and ask them to reduce the amount or spread it over more months.',
                    $installmentAmounts[0],
                    $advanceSalaryRequest->currency_code,
                    $advanceSalaryRequest->requested_month,
                    $availableNet,
                    $advanceSalaryRequest->currency_code
                ),
            ], 422);
        }

        DB::transaction(function () use ($advanceSalaryRequest, $validated, $periods, $installmentAmounts) {
            $oldValues = $advanceSalaryRequest->getAttributes();

            $advanceSalaryRequest->update([
                'status' => 'approved',
                'admin_remarks' => $validated['admin_remarks'] ?? null,
                'payment_account_id' => $validated['payment_account_id'] ?? $advanceSalaryRequest->payment_account_id,
                'processed_by' => Auth::id(),
                'processed_at' => now(),
            ]);

            $this->createDeductionForAdvance($advanceSalaryRequest, $periods, $installmentAmounts);

            // Money leaves the business on approval — post Dr Employee
            // Advances / Cr payment account.
            app(\App\Support\AccountingPoster::class)
                ->postAdvanceSalaryDisbursement($advanceSalaryRequest->fresh());

            $this->logAudit('approved', $advanceSalaryRequest, $oldValues, $advanceSalaryRequest->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __("Advance salary request approved. A deduction has been added to the employee's payslip."),
            'data' => $advanceSalaryRequest->fresh(['employee.department', 'processor']),
        ]);
    }

    public function reject(Request $request, AdvanceSalaryRequest $advanceSalaryRequest): JsonResponse
    {
        if (!in_array($advanceSalaryRequest->status, ['pending', 'stalled'])) {
            return response()->json([
                'message' => __('Only pending or stalled requests can be rejected.'),
            ], 422);
        }

        // Maker-checker: decision steps belong to a different user.
        if ($advanceSalaryRequest->employee?->user_id && (int) $advanceSalaryRequest->employee->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot reject your own advance salary request.'),
            ], 422);
        }

        $validated = $request->validate([
            'admin_remarks' => ['required', 'string', 'max:2000'],
        ]);

        $oldValues = $advanceSalaryRequest->getAttributes();

        $advanceSalaryRequest->update([
            'status' => 'rejected',
            'admin_remarks' => $validated['admin_remarks'],
            'processed_by' => Auth::id(),
            'processed_at' => now(),
        ]);

        $this->logAudit('rejected', $advanceSalaryRequest, $oldValues, $advanceSalaryRequest->fresh()->getAttributes());

        return response()->json([
            'message' => __('Advance salary request rejected.'),
            'data' => $advanceSalaryRequest->fresh(['employee.department', 'processor']),
        ]);
    }

    public function stall(Request $request, AdvanceSalaryRequest $advanceSalaryRequest): JsonResponse
    {
        if (!in_array($advanceSalaryRequest->status, ['pending', 'stalled'])) {
            return response()->json([
                'message' => __('Only pending or stalled requests can be stalled.'),
            ], 422);
        }

        // Maker-checker: decision steps belong to a different user.
        if ($advanceSalaryRequest->employee?->user_id && (int) $advanceSalaryRequest->employee->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot stall your own advance salary request.'),
            ], 422);
        }

        $validated = $request->validate([
            'admin_remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $advanceSalaryRequest->getAttributes();

        $advanceSalaryRequest->update([
            'status' => 'stalled',
            'admin_remarks' => $validated['admin_remarks'] ?? $advanceSalaryRequest->admin_remarks,
            'processed_by' => Auth::id(),
        ]);

        $this->logAudit('updated', $advanceSalaryRequest, $oldValues, $advanceSalaryRequest->fresh()->getAttributes(), null, 'Stalled advance salary request');

        return response()->json([
            'message' => __('Advance salary request stalled.'),
            'data' => $advanceSalaryRequest->fresh(['employee.department', 'processor']),
        ]);
    }

    public function destroy(AdvanceSalaryRequest $advanceSalaryRequest): JsonResponse
    {
        if ($advanceSalaryRequest->status === 'approved') {
            return response()->json([
                'message' => __('Approved requests cannot be deleted — their deductions are live on payslips.'),
            ], 422);
        }

        DB::transaction(function () use ($advanceSalaryRequest) {
            $oldValues = $advanceSalaryRequest->getAttributes();
            $this->logAudit('deleted', $advanceSalaryRequest, $oldValues, null);
            $advanceSalaryRequest->delete();
        });

        return response()->json(['message' => __('Advance salary request deleted.')]);
    }

    private function logAudit(string $action, ?AdvanceSalaryRequest $request, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $request?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'advance_salary',
            'action' => $action,
            'subject_type' => 'AdvanceSalaryRequest',
            'subject_id' => $request?->id,
            'subject_name' => $subjectName ?? ($request?->employee?->name ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $request?->employee?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $employeeName): string
    {
        $name = $employeeName ?? 'Unknown employee';

        return match ($action) {
            'approved' => "Approved advance salary request for \"{$name}\"",
            'rejected' => "Rejected advance salary request for \"{$name}\"",
            'viewed' => "Viewed advance salary request for \"{$name}\"",
            default => "{$action} advance salary request for \"{$name}\"",
        };
    }

    /**
     * Resolve the payroll period that closes the given month — the one
     * covering the month's last day, in the employee's branch scope
     * (company-level NULL-branch periods included). Periods can't overlap
     * within a scope, so at most one matches. Inactive periods are
     * excluded: an advance can't be approved into a frozen period.
     */
    private function resolvePeriodForMonth(AdvanceSalaryRequest $request, Carbon $month, int $installment, int $total): PayrollPeriod
    {
        $monthEnd = $month->copy()->endOfMonth()->toDateString();
        $monthLabel = $month->format('Y-m');
        $branchId = $request->employee?->branch_id;

        $period = PayrollPeriod::query()
            ->where('status', 'active')
            ->where(function ($q) use ($branchId) {
                $q->whereNull('branch_id');
                if ($branchId) {
                    $q->orWhere('branch_id', $branchId);
                }
            })
            ->where('start_date', '<=', $monthEnd)
            ->where('end_date', '>=', $monthEnd)
            ->orderBy('end_date')
            ->first();

        if (!$period) {
            $suffix = $total > 1 ? " (installment {$installment} of {$total})" : '';
            abort(422, __('No active payroll period covers :p1:p2. Create one before approving this advance.', ['p1' => $monthLabel, 'p2' => $suffix]));
        }

        return $period;
    }

    /**
     * @param  PayrollPeriod[]  $periods  resolved periods, one per installment
     * @param  float[]  $installmentAmounts  split amounts, one per installment
     */
    private function createDeductionForAdvance(AdvanceSalaryRequest $request, array $periods, array $installmentAmounts): void
    {
        $employee = $request->employee;
        $total = count($periods);

        $deduction = Deduction::firstOrCreate(
            [
                'company_id' => $request->company_id,
                'code' => 'ADVANCE_SALARY',
            ],
            [
                'name' => 'Advance Salary',
                'description' => 'Deduction for approved advance salary requests',
                'type' => 'fixed',
                'amount' => 0,
                'currency_code' => $request->currency_code,
                'calculation_base' => 'basic_salary',
                'status' => 'active',
            ]
        );

        // One EmployeeDeduction per installment, windowed to its resolved
        // period's exact dates so each lands on exactly that period's
        // payslips — periods can't overlap within a scope, so an
        // installment can never appear twice.
        foreach ($periods as $i => $period) {
            EmployeeDeduction::create([
                'employee_id' => $employee->id,
                'deduction_id' => $deduction->id,
                'company_id' => $request->company_id,
                'branch_id' => $employee->branch_id,
                'amount' => $installmentAmounts[$i],
                'currency_code' => $request->currency_code,
                'start_date' => $period->start_date,
                'end_date' => $period->end_date,
                'notes' => $total > 1
                    ? "Advance salary request #{$request->id} - {$request->reason} (installment " . ($i + 1) . "/{$total})"
                    : "Advance salary request #{$request->id} - {$request->reason}",
            ]);
        }

        // Sync the new deductions into the employee's existing draft payslips
        $this->payslipSyncService->syncForEmployee($employee->id);
    }
}
