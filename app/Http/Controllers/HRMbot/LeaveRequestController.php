<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\HRMbot\PayslipSyncService;
use App\Services\HRMbot\WorkingDayService;
use App\Support\BranchScope;
use Carbon\Carbon;
use App\Support\TableParams;

class LeaveRequestController extends Controller
{
    use ExportsTable, SortsTable;

    public function __construct(
        protected PayslipSyncService $payslipSyncService,
        protected WorkingDayService $workingDays,
    ) {}

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = LeaveRequest::with(['employee.department', 'leaveType', 'approver'])
            ->select('leave_requests.*')
            ->leftJoin('employees', 'employees.id', '=', 'leave_requests.employee_id')
            ->leftJoin('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id');

        $statusCounts = (clone $query)
            ->select('leave_requests.status')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('leave_requests.status')
            ->pluck('aggregate', 'leave_requests.status');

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
                    ->orWhere('leave_types.name', 'like', "%{$search}%")
                    ->orWhere('leave_types.code', 'like', "%{$search}%")
                    ->orWhere('leave_requests.status', 'like', "%{$search}%")
                    ->orWhere('leave_requests.reason', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('leave_requests.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('leave_type_id')) {
            $query->where('leave_requests.leave_type_id', $request->integer('leave_type_id'));
        }

        if ($request->filled('status')) {
            $query->where('leave_requests.status', $request->input('status'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('leave_requests.end_date', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('leave_requests.start_date', '<=', $request->input('to_date'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'leave_type' => 'leave_types.name',
            'start_date' => 'leave_requests.start_date',
            'end_date' => 'leave_requests.end_date',
            'total_days' => 'leave_requests.total_days',
            'status' => 'leave_requests.status',
            'approved_at' => 'leave_requests.approved_at',
            'created_at' => 'leave_requests.created_at',
        ], 'leave_requests.id', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'leave-requests', 'Leave Requests')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $paginator = $query->paginate($perPage);

        return response()->json($paginator->toArray() + [
            'status_counts' => $statusCounts,
        ]);
    }

    public function analytics(Request $request): JsonResponse
    {
        BranchScope::applyContext($request);

        $requestQuery = LeaveRequest::query();
        $statusCounts = (clone $requestQuery)
            ->select('leave_requests.status')
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('leave_requests.status')
            ->pluck('aggregate', 'leave_requests.status');

        $typeDistribution = (clone $requestQuery)
            ->leftJoin('leave_types', 'leave_types.id', '=', 'leave_requests.leave_type_id')
            ->selectRaw("COALESCE(leave_types.name, 'Unknown') as label, COUNT(*) as value")
            ->groupBy('label')
            ->orderByDesc('value')
            ->limit(12)
            ->get();

        $monthExpression = DB::getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', leave_requests.created_at)"
            : "DATE_FORMAT(leave_requests.created_at, '%Y-%m')";

        $monthStart = now()->startOfMonth()->subMonths(11);
        $monthlyCounts = (clone $requestQuery)
            ->where('leave_requests.created_at', '>=', $monthStart)
            ->selectRaw("{$monthExpression} as month_key, COUNT(*) as aggregate")
            ->groupBy('month_key')
            ->pluck('aggregate', 'month_key');

        $monthlyTrend = collect(range(11, 0))->map(function ($monthsAgo) use ($monthlyCounts) {
            $month = now()->startOfMonth()->subMonths($monthsAgo);
            $key = $month->format('Y-m');

            return [
                'label' => $month->format('M y'),
                'value' => (int) ($monthlyCounts[$key] ?? 0),
            ];
        })->values();

        return response()->json([
            'data' => [
                'total_types' => \App\Models\HRMbot\LeaveType::count(),
                'total_requests' => (clone $requestQuery)->count(),
                'pending' => (int) ($statusCounts['pending'] ?? 0),
                'approved' => (int) ($statusCounts['approved'] ?? 0),
                'rejected' => (int) ($statusCounts['rejected'] ?? 0),
                'cancelled' => (int) ($statusCounts['cancelled'] ?? 0),
                'total_days' => (float) (clone $requestQuery)->sum('total_days'),
                'type_distribution' => $typeDistribution,
                'status_distribution' => [
                    ['label' => __('Pending'), 'value' => (int) ($statusCounts['pending'] ?? 0)],
                    ['label' => __('Approved'), 'value' => (int) ($statusCounts['approved'] ?? 0)],
                    ['label' => __('Rejected'), 'value' => (int) ($statusCounts['rejected'] ?? 0)],
                    ['label' => __('Cancelled'), 'value' => (int) ($statusCounts['cancelled'] ?? 0)],
                ],
                'monthly_trend' => [[
                    'name' => 'Leave Requests',
                    'color' => '#6366f1',
                    'data' => $monthlyTrend,
                ]],
            ],
        ]);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'value' => fn($row) => $row->employee?->name],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'value' => fn($row) => $row->employee?->employee_number],
            ['name' => 'leave_type', 'label' => __('Leave Type'), 'value' => fn($row) => $row->leaveType?->name],
            ['name' => 'start_date', 'label' => __('Start Date'), 'value' => fn($row) => $row->start_date, 'format' => 'date'],
            ['name' => 'end_date', 'label' => __('End Date'), 'value' => fn($row) => $row->end_date, 'format' => 'date'],
            ['name' => 'total_days', 'label' => __('Days'), 'value' => fn($row) => $row->total_days],
            ['name' => 'status', 'label' => __('Status'), 'value' => fn($row) => $row->status],
            ['name' => 'approved_by', 'label' => __('Approved By'), 'value' => fn($row) => $row->approver?->name],
            ['name' => 'reason', 'label' => __('Reason'), 'value' => fn($row) => $row->reason],
        ];
    }

    /**
     * Working-day count for the request form's live counter —
     * the same engine store()/update() use server-side.
     */
    public function workingDays(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'day_part' => ['nullable', \Illuminate\Validation\Rule::in(['full', 'first_half', 'second_half'])],
        ]);

        $dayPart = $validated['day_part'] ?? 'full';
        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);

        if ($dayPart !== 'full' && !$startDate->isSameDay($endDate)) {
            return response()->json([
                'message' => __('A half-day request must be a single date.'),
            ], 422);
        }

        $employee = Employee::findOrFail($validated['employee_id']);
        $days = $this->workingDays->workingDaysBetween($employee, $startDate, $endDate);

        return response()->json([
            'data' => [
                'working_days' => $dayPart !== 'full' ? $days / 2 : $days,
                'calendar_days' => (int) $startDate->diffInDays($endDate) + 1,
            ],
        ]);
    }

    /**
     * The store/update field rules — shared by the form, the assistant's
     * get_form_schema tool and both mutating endpoints.
     */
    public function validationRules(): array
    {
        return [
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'leave_type_id' => ['required', \App\Support\TenantRule::existsForBranch('leave_types')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'day_part' => ['nullable', \Illuminate\Validation\Rule::in(['full', 'first_half', 'second_half'])],
            'reason' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate($this->validationRules());

        $dayPart = $validated['day_part'] ?? 'full';

        $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
        if ($leaveType->status !== 'active') {
            return response()->json([
                'message' => __('Leave type :name is inactive and cannot be requested.', ['name' => $leaveType->name]),
            ], 422);
        }

        $employee = Employee::findOrFail($validated['employee_id']);
        if ($employee->status !== 'active') {
            return response()->json([
                'message' => __('Only active employees can be processed — :name is :status.', ['name' => $employee->name, 'status' => $employee->status]),
            ], 422);
        }
        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);

        // A half-day request covers one date — the first or second
        // half of a single working day.
        if ($dayPart !== 'full' && !$startDate->isSameDay($endDate)) {
            return response()->json([
                'message' => __('A half-day request must be a single date — set Start and End to the same day.'),
            ], 422);
        }

        // Split the span at calendar-year boundaries: leave balances
        // are year buckets, so a Dec 28 → Jan 3 request becomes one
        // request per year — each segment draws from its own year's
        // allocation instead of the start year's.
        $segments = $this->workingDays->splitByYear($employee, $startDate, $endDate);
        if (empty($segments)) {
            return response()->json([
                'message' => __('The selected date range contains no working days for this employee.'),
            ], 422);
        }

        // Every segment year needs a balance with enough room.
        foreach ($segments as $segment) {
            $segDays = $dayPart !== 'full' ? $segment['days'] / 2 : $segment['days'];
            $balance = LeaveBalance::where('employee_id', $validated['employee_id'])
                ->where('leave_type_id', $validated['leave_type_id'])
                ->where('year', $segment['year'])
                ->first();

            if (!$balance) {
                return response()->json([
                    'message' => sprintf(
                        'No leave balance allocated for this leave type in %d. Please allocate a balance first.',
                        $segment['year'],
                    ),
                ], 422);
            }

            $available = $balance->available_days;
            if ($segDays > $available) {
                return response()->json([
                    'message' => sprintf(
                        'Requested %s days in %d but only %s days available (allocated %s + carried forward %s - used %s - pending %s).',
                        number_format($segDays, 1),
                        $segment['year'],
                        number_format($available, 1),
                        number_format((float) $balance->allocated_days, 1),
                        number_format((float) $balance->carried_forward_days, 1),
                        number_format((float) $balance->used_days, 1),
                        number_format((float) $balance->pending_days, 1),
                    ),
                ], 422);
            }
        }

        $created = DB::transaction(function () use ($validated, $segments, $dayPart, $employee) {
            $requests = collect();
            foreach ($segments as $segment) {
                $segDays = $dayPart !== 'full' ? $segment['days'] / 2 : $segment['days'];
                $leaveRequest = LeaveRequest::create([
                    'employee_id' => $validated['employee_id'],
                    'leave_type_id' => $validated['leave_type_id'],
                    'branch_id' => $employee->branch_id,
                    'start_date' => $segment['start']->toDateString(),
                    'end_date' => $segment['end']->toDateString(),
                    'total_days' => $segDays,
                    'day_part' => $dayPart,
                    'reason' => $validated['reason'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'status' => 'pending',
                ]);
                $this->logAudit('created', $leaveRequest, null, $leaveRequest->getAttributes());
                $requests->push($leaveRequest);
            }

            return $requests;
        });

        $created->each->load(['employee.department', 'leaveType', 'approver']);

        return response()->json([
            'message' => $created->count() > 1
                ? sprintf(
                    'Leave request submitted — split into %d year segments (each draws from its own year\'s balance).',
                    $created->count(),
                )
                : 'Leave request submitted successfully',
            'data' => $created->count() === 1 ? $created->first() : $created->values(),
        ], 201);
    }

    public function show(LeaveRequest $leaveRequest): JsonResponse
    {
        $leaveRequest->load(['employee.department', 'leaveType', 'approver']);

        $this->logAudit('viewed', $leaveRequest);

        return response()->json(['data' => $leaveRequest]);
    }

    public function update(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->status !== 'pending') {
            return response()->json([
                'message' => __('Only pending leave requests can be edited.'),
            ], 403);
        }

        $validated = $request->validate($this->validationRules());

        $dayPart = $validated['day_part'] ?? 'full';

        // Switching the type mid-edit must land on an active type;
        // the existing type is grandfathered (it may have been
        // deactivated since the request was filed).
        if ((int) $validated['leave_type_id'] !== (int) $leaveRequest->leave_type_id) {
            $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
            if ($leaveType->status !== 'active') {
                return response()->json([
                    'message' => __('Leave type :name is inactive and cannot be requested.', ['name' => $leaveType->name]),
                ], 422);
            }
        }

        $employee = Employee::findOrFail($validated['employee_id']);
        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);

        // A stored request is always year-bound (submission splits at
        // Dec 31). Keep edits within one year too — spanning it would
        // orphan the second year's balance attribution.
        if ($startDate->year !== $endDate->year) {
            return response()->json([
                'message' => __("A leave request cannot span two leave years — edit it back within one year or file the other year's portion as a separate request."),
            ], 422);
        }

        if ($dayPart !== 'full' && !$startDate->isSameDay($endDate)) {
            return response()->json([
                'message' => __('A half-day request must be a single date — set Start and End to the same day.'),
            ], 422);
        }

        $totalDays = $this->workingDays->workingDaysBetween($employee, $startDate, $endDate);
        if ($dayPart !== 'full') {
            $totalDays /= 2;
        }

        if ($totalDays <= 0) {
            return response()->json([
                'message' => __('The selected date range contains no working days for this employee.'),
            ], 422);
        }

        // Check available balance (remaining - pending), excluding this request's own pending days
        $year = $startDate->year;
        $balance = LeaveBalance::where('employee_id', $validated['employee_id'])
            ->where('leave_type_id', $validated['leave_type_id'])
            ->where('year', $year)
            ->first();

        if ($balance) {
            // Exclude the current request's days from pending since it's being edited
            $otherPendingDays = (float) LeaveRequest::where('employee_id', $validated['employee_id'])
                ->where('leave_type_id', $validated['leave_type_id'])
                ->where('status', 'pending')
                ->where('id', '!=', $leaveRequest->id)
                ->whereYear('start_date', $year)
                ->sum('total_days');
            $available = $balance->remaining_days - $otherPendingDays;
            if ($totalDays > $available) {
                return response()->json([
                    'message' => sprintf(
                        'Requested %s days but only %s days available (allocated %s + carried forward %s - used %s - other pending %s).',
                        number_format($totalDays, 1),
                        number_format($available, 1),
                        number_format((float) $balance->allocated_days, 1),
                        number_format((float) $balance->carried_forward_days, 1),
                        number_format((float) $balance->used_days, 1),
                        number_format($otherPendingDays, 1),
                    ),
                ], 422);
            }
        } else {
            return response()->json([
                'message' => sprintf(
                    'No leave balance allocated for this leave type in %d. Please allocate a balance first.',
                    $year,
                ),
            ], 422);
        }

        $oldValues = $leaveRequest->getAttributes();

        $leaveRequest->update([
            'employee_id' => $validated['employee_id'],
            'leave_type_id' => $validated['leave_type_id'],
            'branch_id' => $employee->branch_id,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'total_days' => $totalDays,
            'day_part' => $dayPart,
            'reason' => $validated['reason'] ?? null,
            'notes' => $validated['notes'] ?? null,
        ]);

        $leaveRequest->load(['employee.department', 'leaveType', 'approver']);

        $this->logAudit('updated', $leaveRequest, $oldValues, $leaveRequest->fresh()->getAttributes());

        return response()->json([
            'message' => __('Leave request updated successfully'),
            'data' => $leaveRequest->fresh(),
        ]);
    }

    public function destroy(LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->status === 'approved') {
            return response()->json([
                'message' => __('Cannot delete an approved leave request.'),
            ], 403);
        }

        $oldValues = $leaveRequest->getAttributes();
        $employeeName = $leaveRequest->employee?->name ?? null;

        DB::transaction(function () use ($leaveRequest, $oldValues, $employeeName) {
            $leaveRequest->delete();

            // Pass the model so the audit row keeps subject_id — a soft-deleted
            // row still identifies what was removed.
            $this->logAudit('deleted', $leaveRequest, $oldValues, null, $employeeName);
        });

        return response()->json(['message' => __('Leave request deleted successfully')]);
    }

    public function approve(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->status !== 'pending') {
            return response()->json([
                'message' => __('Only pending leave requests can be approved.'),
            ], 403);
        }

        // Maker-checker: a requester can never decide their own leave.
        if ($leaveRequest->employee?->user_id && (int) $leaveRequest->employee->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot approve your own leave request.'),
            ], 422);
        }

        // The year's balance must exist — submission required one, and
        // approving without it would mean approving into a phantom
        // budget. (A balance deleted after submission strands its
        // pending requests here; that's why deletion is guarded.)
        $year = Carbon::parse($leaveRequest->start_date)->year;
        $balance = LeaveBalance::where('employee_id', $leaveRequest->employee_id)
            ->where('leave_type_id', $leaveRequest->leave_type_id)
            ->where('year', $year)
            ->first();

        if (!$balance) {
            return response()->json([
                'message' => sprintf(
                    'No leave balance allocated for this leave type in %d. Allocate one before approving.',
                    $year,
                ),
            ], 422);
        }

        $totalAllocated = (float) $balance->allocated_days + (float) $balance->carried_forward_days;
        $usedDays = (float) $balance->used_days;
        $remainingAfterApproval = $totalAllocated - ($usedDays + (float) $leaveRequest->total_days);

        if ($remainingAfterApproval < 0) {
            $available = $totalAllocated - $usedDays;
            return response()->json([
                'message' => sprintf(
                    'Cannot approve: requested %s days but only %s days remaining (allocated %s + carried forward %s - used %s).',
                    number_format((float) $leaveRequest->total_days, 1),
                    number_format($available, 1),
                    number_format($balance->allocated_days, 1),
                    number_format($balance->carried_forward_days, 1),
                    number_format($usedDays, 1),
                ),
            ], 422);
        }

        $oldValues = $leaveRequest->getAttributes();

        DB::transaction(function () use ($leaveRequest, $balance, $oldValues) {
            $leaveRequest->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
            ]);

            // Auto-deduct from leave balance — locked so two approvers
            // can't lost-update used_days on concurrent approvals.
            $lockedBalance = LeaveBalance::whereKey($balance->id)->lockForUpdate()->firstOrFail();
            $lockedBalance->used_days += (float) $leaveRequest->total_days;
            $lockedBalance->save();

            $this->logAudit('approved', $leaveRequest, $oldValues, $leaveRequest->fresh()->getAttributes());
        });

        $leaveRequest->load(['employee.department', 'leaveType', 'approver']);

        // An approved UNPAID leave adds its prorated deduction to the
        // employee's draft payslips (no-op for paid types — the item
        // population reads is_paid live).
        $this->payslipSyncService->syncForEmployee((int) $leaveRequest->employee_id);

        return response()->json([
            'message' => __('Leave request approved successfully'),
            'data' => $leaveRequest->fresh(),
        ]);
    }

    /**
     * Reverse an approved request: status → cancelled, the consumed
     * days are refunded to the year's balance, and the employee's
     * draft payslips re-sync (an unpaid-leave deduction drops out).
     * Already-paid payslips keep the frozen deduction by design.
     */
    public function cancel(LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->status !== 'approved') {
            return response()->json([
                'message' => __('Only approved leave requests can be cancelled.'),
            ], 403);
        }

        // Maker-checker: reversing an approval is a decision step too.
        if ($leaveRequest->employee?->user_id && (int) $leaveRequest->employee->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot cancel your own approved leave through this action — ask a different approver.'),
            ], 422);
        }

        $oldValues = $leaveRequest->getAttributes();

        DB::transaction(function () use ($leaveRequest, $oldValues) {
            $leaveRequest->update(['status' => 'cancelled']);

            // Refund the days the approval consumed — clamp at 0 in
            // case the balance was manually edited down since.
            $year = Carbon::parse($leaveRequest->start_date)->year;
            $balance = LeaveBalance::where('employee_id', $leaveRequest->employee_id)
                ->where('leave_type_id', $leaveRequest->leave_type_id)
                ->where('year', $year)
                ->first();
            if ($balance) {
                $balance->used_days = max(0.0, (float) $balance->used_days - (float) $leaveRequest->total_days);
                $balance->save();
            }

            $this->logAudit('cancelled', $leaveRequest, $oldValues, $leaveRequest->fresh()->getAttributes());
        });

        $this->payslipSyncService->syncForEmployee((int) $leaveRequest->employee_id);

        $leaveRequest->load(['employee.department', 'leaveType', 'approver']);

        return response()->json([
            'message' => __('Leave request cancelled — the days were returned to the balance.'),
            'data' => $leaveRequest->fresh(),
        ]);
    }

    public function reject(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        if ($leaveRequest->status !== 'pending') {
            return response()->json([
                'message' => __('Only pending leave requests can be rejected.'),
            ], 403);
        }

        // Maker-checker: a requester can never decide their own leave.
        if ($leaveRequest->employee?->user_id && (int) $leaveRequest->employee->user_id === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot reject your own leave request.'),
            ], 422);
        }

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $leaveRequest->getAttributes();

        DB::transaction(function () use ($leaveRequest, $validated, $oldValues) {
            $leaveRequest->update([
                'status' => 'rejected',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'rejection_reason' => $validated['rejection_reason'] ?? null,
            ]);

            $this->logAudit('rejected', $leaveRequest, $oldValues, $leaveRequest->fresh()->getAttributes());
        });

        $leaveRequest->load(['employee.department', 'leaveType', 'approver']);

        return response()->json([
            'message' => __('Leave request rejected'),
            'data' => $leaveRequest->fresh(),
        ]);
    }

    private function logAudit(string $action, ?LeaveRequest $leaveRequest, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $leaveRequest?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'leave_request',
            'action' => $action,
            'subject_type' => 'LeaveRequest',
            'subject_id' => $leaveRequest?->id,
            'subject_name' => $subjectName ?? ($leaveRequest?->employee?->name ?? null),
            'description' => $this->buildDescription($action, $leaveRequest?->employee?->name ?? $subjectName),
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
            'created' => "Submitted leave request for \"{$name}\"",
            'updated' => "Updated leave request for \"{$name}\"",
            'deleted' => "Deleted leave request for \"{$name}\"",
            'viewed' => "Viewed leave request for \"{$name}\"",
            'approved' => "Approved leave request for \"{$name}\"",
            'rejected' => "Rejected leave request for \"{$name}\"",
            'cancelled' => "Cancelled approved leave request for \"{$name}\" (days refunded)",
            default => "{$action} leave request for \"{$name}\"",
        };
    }
}
