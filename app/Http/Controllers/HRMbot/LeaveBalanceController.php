<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\BranchScope;
use App\Support\TableParams;

class LeaveBalanceController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $pendingSubquery = LeaveRequest::selectRaw('COALESCE(SUM(leave_requests.total_days), 0)')
            ->whereColumn('leave_requests.employee_id', 'leave_balances.employee_id')
            ->whereColumn('leave_requests.leave_type_id', 'leave_balances.leave_type_id')
            ->where('leave_requests.status', 'pending');

        // Live (pending + approved) requests on the same triple — drives
        // the Remove button's visibility; the server re-checks on write.
        $liveSubquery = LeaveRequest::selectRaw('COUNT(*)')
            ->whereColumn('leave_requests.employee_id', 'leave_balances.employee_id')
            ->whereColumn('leave_requests.leave_type_id', 'leave_balances.leave_type_id')
            ->whereIn('leave_requests.status', ['pending', 'approved']);

        if (DB::getDriverName() === 'sqlite') {
            $pendingSubquery->whereRaw("strftime('%Y', leave_requests.start_date) = CAST(leave_balances.year AS TEXT)");
            $liveSubquery->whereRaw("strftime('%Y', leave_requests.start_date) = CAST(leave_balances.year AS TEXT)");
        } else {
            $pendingSubquery->whereRaw('YEAR(leave_requests.start_date) = leave_balances.year');
            $liveSubquery->whereRaw('YEAR(leave_requests.start_date) = leave_balances.year');
        }

        $query = LeaveBalance::with(['employee.department', 'leaveType'])
            ->select('leave_balances.*')
            ->addSelect(['pending_days' => $pendingSubquery])
            ->addSelect(['live_requests_count' => $liveSubquery])
            ->leftJoin('employees', 'employees.id', '=', 'leave_balances.employee_id')
            ->leftJoin('leave_types', 'leave_types.id', '=', 'leave_balances.leave_type_id');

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
                    ->orWhere('leave_balances.year', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('leave_balances.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('leave_type_id')) {
            $query->where('leave_balances.leave_type_id', $request->integer('leave_type_id'));
        }

        if ($request->filled('year')) {
            $query->where('leave_balances.year', $request->integer('year'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'leave_type' => 'leave_types.name',
            'year' => 'leave_balances.year',
            'allocated_days' => 'leave_balances.allocated_days',
            'used_days' => 'leave_balances.used_days',
            'carried_forward_days' => 'leave_balances.carried_forward_days',
            'pending_days' => 'pending_days',
        ], 'leave_balances.id', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'leave-balances', 'Leave Balances')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'value' => fn($row) => $row->employee?->name],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'value' => fn($row) => $row->employee?->employee_number],
            ['name' => 'leave_type', 'label' => __('Leave Type'), 'value' => fn($row) => $row->leaveType?->name],
            ['name' => 'year', 'label' => __('Year'), 'value' => fn($row) => $row->year],
            ['name' => 'allocated_days', 'label' => __('Allocated'), 'value' => fn($row) => $row->allocated_days],
            ['name' => 'used_days', 'label' => __('Used'), 'value' => fn($row) => $row->used_days],
            ['name' => 'pending_days', 'label' => __('Pending'), 'value' => fn($row) => $row->pending_days],
            ['name' => 'remaining_days', 'label' => __('Remaining'), 'value' => fn($row) => $row->remaining_days],
            ['name' => 'available_days', 'label' => __('Available'), 'value' => fn($row) => $row->available_days],
            ['name' => 'carried_forward_days', 'label' => __('Carried Forward'), 'value' => fn($row) => $row->carried_forward_days],
        ];
    }

    public function employeeBalances(Request $request, Employee $employee): JsonResponse
    {
        $pendingSubquery = LeaveRequest::selectRaw('COALESCE(SUM(leave_requests.total_days), 0)')
            ->whereColumn('leave_requests.employee_id', 'leave_balances.employee_id')
            ->whereColumn('leave_requests.leave_type_id', 'leave_balances.leave_type_id')
            ->where('leave_requests.status', 'pending');

        if (DB::getDriverName() === 'sqlite') {
            $pendingSubquery->whereRaw("strftime('%Y', leave_requests.start_date) = CAST(leave_balances.year AS TEXT)");
        } else {
            $pendingSubquery->whereRaw('YEAR(leave_requests.start_date) = leave_balances.year');
        }

        $query = LeaveBalance::with('leaveType')
            ->select('leave_balances.*')
            ->addSelect(['pending_days' => $pendingSubquery])
            ->where('leave_balances.employee_id', $employee->id);

        if ($request->filled('year')) {
            $query->where('leave_balances.year', $request->integer('year'));
        }

        return response()->json([
            'data' => $query->orderByDesc('leave_balances.year')
                ->orderBy('leave_balances.id')
                ->limit(200)
                ->get(),
        ]);
    }

    public function show(LeaveBalance $leaveBalance): JsonResponse
    {
        $leaveBalance->load(['employee.department', 'leaveType']);

        return response()->json(['data' => $leaveBalance]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'leave_type_id' => ['required', \App\Support\TenantRule::existsForBranch('leave_types')],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'allocated_days' => ['nullable', 'numeric', 'min:0'],
            'carried_forward_days' => ['nullable', 'numeric', 'min:0'],
        ]);

        $employee = Employee::findOrFail($validated['employee_id']);
        if ($employee->status !== 'active') {
            return response()->json([
                'message' => __('Only active employees can be processed — :name is :status.', ['name' => $employee->name, 'status' => $employee->status]),
            ], 422);
        }

        $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
        if ($leaveType->status !== 'active') {
            return response()->json([
                'message' => __('Leave type :name is inactive and cannot be allocated.', ['name' => $leaveType->name]),
            ], 422);
        }

        $existing = LeaveBalance::where('employee_id', $validated['employee_id'])
            ->where('leave_type_id', $validated['leave_type_id'])
            ->where('year', $validated['year'])
            ->first();

        if ($existing) {
            return response()->json([
                'message' => __('Leave balance already exists for this employee, leave type, and year.'),
            ], 409);
        }

        // Default allocated_days from the leave type's default_days if not provided
        if ($validated['allocated_days'] === null || $validated['allocated_days'] === '') {
            $validated['allocated_days'] = (float) ($leaveType->default_days ?? 0);
        }
        if ($validated['carried_forward_days'] === null || $validated['carried_forward_days'] === '') {
            $validated['carried_forward_days'] = $this->carriedForwardFor(
                (int) $validated['employee_id'],
                (int) $validated['leave_type_id'],
                (int) $validated['year'],
            );
        }

        // Land the balance in the employee's branch — a NULL employee
        // branch means a company-level row shared across branches.
        $validated['branch_id'] = $employee->branch_id;

        $balance = DB::transaction(function () use ($validated) {
            $balance = LeaveBalance::create($validated);
            $this->logAudit('created', $balance, null, $balance->getAttributes());
            return $balance;
        });
        $balance->load(['employee.department', 'leaveType']);

        return response()->json([
            'message' => __('Leave balance allocated successfully'),
            'data' => $balance,
        ], 201);
    }

    public function update(Request $request, LeaveBalance $leaveBalance): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'leave_type_id' => ['required', \App\Support\TenantRule::existsForBranch('leave_types')],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'allocated_days' => ['nullable', 'numeric', 'min:0'],
            'carried_forward_days' => ['nullable', 'numeric', 'min:0'],
        ]);

        $tripleChanged =
            (int) $validated['employee_id'] !== (int) $leaveBalance->employee_id
            || (int) $validated['leave_type_id'] !== (int) $leaveBalance->leave_type_id
            || (int) $validated['year'] !== (int) $leaveBalance->year;

        if ($tripleChanged) {
            // Re-pointing strands the live requests that drew from this
            // triple — their pending sums and used_days attribution
            // live on (employee, type, year). Day edits stay free.
            if ($this->liveRequestsCount($leaveBalance) > 0) {
                return response()->json([
                    'message' => __('Cannot change the employee, leave type, or year — pending or approved requests rely on this balance. Edit the days only.'),
                ], 422);
            }

            $duplicate = LeaveBalance::where('employee_id', $validated['employee_id'])
                ->where('leave_type_id', $validated['leave_type_id'])
                ->where('year', $validated['year'])
                ->where('id', '!=', $leaveBalance->id)
                ->exists();

            if ($duplicate) {
                return response()->json([
                    'message' => __('Leave balance already exists for this employee, leave type, and year.'),
                ], 409);
            }
        }

        // Re-pointing the balance at another type requires an active
        // type; the current type is grandfathered (it may have been
        // deactivated since the balance was allocated).
        if ((int) $validated['leave_type_id'] !== (int) $leaveBalance->leave_type_id) {
            $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
            if ($leaveType->status !== 'active') {
                return response()->json([
                    'message' => __('Leave type :name is inactive and cannot be allocated.', ['name' => $leaveType->name]),
                ], 422);
            }
        }

        // Default allocated_days from the leave type's default_days if not provided
        if ($validated['allocated_days'] === null || $validated['allocated_days'] === '') {
            $leaveType = LeaveType::find($validated['leave_type_id']);
            $validated['allocated_days'] = $leaveType?->default_days ?? 0;
        }
        if ($validated['carried_forward_days'] === null || $validated['carried_forward_days'] === '') {
            $validated['carried_forward_days'] = 0;
        }

        $validated['branch_id'] = Employee::withoutGlobalScopes()->whereKey($validated['employee_id'])->value('branch_id');

        $oldValues = $leaveBalance->getAttributes();

        DB::transaction(function () use ($leaveBalance, $validated, $oldValues) {
            $leaveBalance->update($validated);

            $this->logAudit('updated', $leaveBalance, $oldValues, $leaveBalance->fresh()->getAttributes());
        });
        $leaveBalance->load(['employee.department', 'leaveType']);

        return response()->json([
            'message' => __('Leave balance updated successfully'),
            'data' => $leaveBalance->fresh(),
        ]);
    }

    public function destroy(LeaveBalance $leaveBalance): JsonResponse
    {
        // A balance carrying live requests can't be removed — pending
        // requests would lose their budget row (un-approvable) and
        // approved ones would lose the used_days record a cancellation
        // refunds into. Rejected/cancelled/trashed requests don't count.
        $live = $this->liveRequestsCount($leaveBalance);
        if ($live > 0) {
            return response()->json([
                'message' => sprintf(
                    'Cannot remove this balance — %d pending/approved request(s) rely on it.',
                    $live,
                ),
            ], 422);
        }

        $oldValues = $leaveBalance->getAttributes();
        $balanceName = $leaveBalance->employee?->name ?? null;

        DB::transaction(function () use ($leaveBalance, $oldValues, $balanceName) {
            $leaveBalance->delete();

            $this->logAudit('deleted', null, $oldValues, null, $balanceName);
        });

        return response()->json(['message' => __('Leave balance removed successfully')]);
    }

    /**
     * Pending + approved requests on this balance's
     * (employee, leave type, year) triple.
     */
    private function liveRequestsCount(LeaveBalance $balance): int
    {
        return (int) LeaveRequest::where('employee_id', $balance->employee_id)
            ->where('leave_type_id', $balance->leave_type_id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereYear('start_date', $balance->year)
            ->count();
    }

    /**
     * Bulk allocate leave balances for all active employees
     * for the given year, using each leave type's default_days.
     * Skips balances that already exist (does not overwrite).
     */
    public function bulkAllocate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $companyId = Session::get('current_company_id');
        if (!$companyId) {
            return response()->json(['message' => __('No company selected.')], 403);
        }

        $year = $validated['year'] ?? now()->year;

        $leaveTypes = LeaveType::where('company_id', $companyId)
            ->where('status', 'active')
            ->get();

        if ($leaveTypes->isEmpty()) {
            return response()->json(['message' => __('No active leave types found for this company.')], 422);
        }

        $employees = Employee::where('company_id', $companyId)
            ->where('status', 'active')
            ->get();

        if ($employees->isEmpty()) {
            return response()->json(['message' => __('No active employees found for this company.')], 422);
        }

        $created = 0;
        $skipped = 0;

        DB::beginTransaction();
        try {
            foreach ($employees as $employee) {
                foreach ($leaveTypes as $leaveType) {
                    $existing = LeaveBalance::where('employee_id', $employee->id)
                        ->where('leave_type_id', $leaveType->id)
                        ->where('year', $year)
                        ->exists();

                    if ($existing) {
                        $skipped++;
                        continue;
                    }

                    LeaveBalance::create([
                        'employee_id' => $employee->id,
                        'leave_type_id' => $leaveType->id,
                        'company_id' => $companyId,
                        'branch_id' => $employee->branch_id,
                        'year' => $year,
                        'allocated_days' => (float) $leaveType->default_days,
                        'used_days' => 0,
                        'carried_forward_days' => $this->carriedForwardFor($employee->id, $leaveType->id, $year, $leaveType),
                    ]);
                    $created++;
                }
            }
            $this->logAudit('bulk_allocated', null, null, [
                'year' => $year,
                'created' => $created,
                'skipped' => $skipped,
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => __('Bulk allocation failed: ') . $e->getMessage()], 500);
        }

        return response()->json([
            'message' => sprintf(
                'Bulk allocation complete: %d balance(s) created, %d already existed (skipped) for year %d.',
                $created,
                $skipped,
                $year,
            ),
            'created' => $created,
            'skipped' => $skipped,
            'year' => $year,
        ]);
    }

    /**
     * Prior-year remaining days that roll into this balance when the
     * leave type allows carry-forward. Remaining (allocated − used +
     * carried), clamped at 0 — pending requests still owe the prior
     * year's balance, so they don't reduce what carries.
     */
    private function carriedForwardFor(int $employeeId, int $leaveTypeId, int $year, ?LeaveType $leaveType = null): float
    {
        $leaveType ??= LeaveType::find($leaveTypeId);
        if (!$leaveType?->is_carry_forward) {
            return 0.0;
        }

        $previous = LeaveBalance::where('employee_id', $employeeId)
            ->where('leave_type_id', $leaveTypeId)
            ->where('year', $year - 1)
            ->first();

        return $previous ? max(0.0, $previous->remaining_days) : 0.0;
    }

    private function logAudit(string $action, ?LeaveBalance $balance, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $balance?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'leave_balance',
            'action' => $action,
            'subject_type' => 'LeaveBalance',
            'subject_id' => $balance?->id,
            'subject_name' => $subjectName ?? ($balance?->employee?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? ($balance?->employee?->name ?? null)),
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
            'created' => "Allocated leave balance for \"{$name}\"",
            'updated' => "Updated leave balance for \"{$name}\"",
            'deleted' => "Removed leave balance for \"{$name}\"",
            'bulk_allocated' => "Bulk-allocated leave balances",
            default => "{$action} leave balance for \"{$name}\"",
        };
    }
}
