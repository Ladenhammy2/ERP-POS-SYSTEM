<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceTimesheet;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use App\Services\Attendance\TimesheetAggregator;
use App\Support\BranchScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class AttendanceTimesheetController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AttendanceTimesheet::with(['employee.department', 'locker'])
            ->select('attendance_timesheets.*')
            ->leftJoin('employees', 'employees.id', '=', 'attendance_timesheets.employee_id');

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
                    ->orWhere('attendance_timesheets.lock_status', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('attendance_timesheets.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('lock_status')) {
            $query->where('attendance_timesheets.lock_status', $request->input('lock_status'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('attendance_timesheets.period_start', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('attendance_timesheets.period_end', '<=', $request->input('to_date'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'period_start' => 'attendance_timesheets.period_start',
            'period_end' => 'attendance_timesheets.period_end',
            'total_worked_minutes' => 'attendance_timesheets.total_worked_minutes',
            'total_overtime_minutes' => 'attendance_timesheets.total_overtime_minutes',
            'days_present' => 'attendance_timesheets.days_present',
            'days_absent' => 'attendance_timesheets.days_absent',
            'days_on_leave' => 'attendance_timesheets.days_on_leave',
            'lock_status' => 'attendance_timesheets.lock_status',
        ], 'attendance_timesheets.period_start', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-timesheets', 'Attendance Timesheets')) {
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
            ['name' => 'period_start', 'label' => __('Period Start'), 'value' => fn($row) => $row->period_start, 'format' => 'date'],
            ['name' => 'period_end', 'label' => __('Period End'), 'value' => fn($row) => $row->period_end, 'format' => 'date'],
            ['name' => 'total_worked_minutes', 'label' => __('Worked Minutes'), 'value' => fn($row) => $row->total_worked_minutes],
            ['name' => 'total_overtime_minutes', 'label' => __('Overtime Minutes'), 'value' => fn($row) => $row->total_overtime_minutes],
            ['name' => 'days_present', 'label' => __('Present'), 'value' => fn($row) => $row->days_present],
            ['name' => 'days_absent', 'label' => __('Absent'), 'value' => fn($row) => $row->days_absent],
            ['name' => 'days_on_leave', 'label' => __('On Leave'), 'value' => fn($row) => $row->days_on_leave],
            ['name' => 'lock_status', 'label' => __('Status'), 'value' => fn($row) => $row->lock_status],
        ];
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['nullable', \App\Support\TenantRule::existsForBranch('employees')],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
        ]);

        $aggregator = app(TimesheetAggregator::class);
        $startDate = Carbon::parse($validated['from_date']);
        $endDate = Carbon::parse($validated['to_date']);

        if (!empty($validated['employee_id'])) {
            $employees = collect([Employee::find($validated['employee_id'])]);
        } else {
            $employees = Employee::where('status', 'active')->get();
        }

        $result = DB::transaction(function () use ($aggregator, $employees, $startDate, $endDate, $validated) {
            $result = $aggregator->generateForAllEmployees($employees, $startDate, $endDate);

            AuditLog::create([
                'company_id' => session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'attendance_timesheet',
                'action' => 'generated',
                'subject_type' => 'AttendanceTimesheet',
                'subject_name' => 'timesheet generation',
                'description' => "Generated {$result['generated']} timesheet(s) for {$validated['from_date']} → {$validated['to_date']}" .
                    ($result['skipped'] > 0 ? " ({$result['skipped']} skipped — LOCKED/EXPORTED)" : ''),
                'new_values' => [
                    'from_date' => $validated['from_date'],
                    'to_date' => $validated['to_date'],
                    'generated' => $result['generated'],
                    'skipped' => $result['skipped'],
                ],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $result;
        });

        $message = "Timesheets generated for {$result['generated']} employee(s).";
        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} skipped — LOCKED/EXPORTED timesheets are protected (unlock to regenerate).";
        }

        return response()->json([
            'message' => $message,
            'generated' => $result['generated'],
            'skipped' => $result['skipped'],
            'skipped_employees' => $result['skipped_employees'],
        ]);
    }

    public function lock(Request $request, AttendanceTimesheet $attendanceTimesheet): JsonResponse
    {
        if ($attendanceTimesheet->lock_status === 'LOCKED') {
            return response()->json(['message' => __('Timesheet is already locked.')], 422);
        }

        DB::transaction(function () use ($attendanceTimesheet) {
            $oldValues = $attendanceTimesheet->getAttributes();
            $attendanceTimesheet->update([
                'lock_status' => 'LOCKED',
                'locked_by' => Auth::id(),
                'locked_at' => now(),
            ]);
            $this->logAudit('locked', $attendanceTimesheet, $oldValues, $attendanceTimesheet->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Timesheet locked successfully'),
            'data' => $attendanceTimesheet->fresh(['employee.department', 'locker']),
        ]);
    }

    public function unlock(Request $request, AttendanceTimesheet $attendanceTimesheet): JsonResponse
    {
        if ($attendanceTimesheet->lock_status !== 'LOCKED') {
            return response()->json(['message' => __('Timesheet is not locked.')], 422);
        }

        DB::transaction(function () use ($attendanceTimesheet) {
            $oldValues = $attendanceTimesheet->getAttributes();
            $attendanceTimesheet->update([
                'lock_status' => 'OPEN',
                'locked_by' => null,
                'locked_at' => null,
            ]);
            $this->logAudit('unlocked', $attendanceTimesheet, $oldValues, $attendanceTimesheet->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Timesheet unlocked successfully'),
            'data' => $attendanceTimesheet->fresh(['employee.department', 'locker']),
        ]);
    }

    private function logAudit(string $action, AttendanceTimesheet $timesheet, ?array $oldValues, ?array $newValues): void
    {
        $employeeName = $timesheet->employee?->name ?? "employee #{$timesheet->employee_id}";

        AuditLog::create([
            'company_id' => $timesheet->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'attendance_timesheet',
            'action' => $action,
            'subject_type' => 'AttendanceTimesheet',
            'subject_id' => $timesheet->id,
            'subject_name' => $employeeName,
            'description' => ucfirst($action) . " timesheet for \"{$employeeName}\" ({$timesheet->period_start} → {$timesheet->period_end})",
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    public function export(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $validated = $request->validate([
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
        ]);

        $query = AttendanceTimesheet::with(['employee.department'])
            ->whereDate('period_start', '>=', $validated['from_date'])
            ->whereDate('period_end', '<=', $validated['to_date']);

        // Exporting marks LOCKED rows as EXPORTED — the flag flip and the
        // audit row commit together before the file streams.
        [$total, $marked] = DB::transaction(function () use ($query) {
            $total = (clone $query)->count();
            $marked = (clone $query)->where('lock_status', 'LOCKED')->update(['lock_status' => 'EXPORTED']);

            AuditLog::create([
                'company_id' => session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'attendance_timesheet',
                'action' => 'exported',
                'subject_type' => 'AttendanceTimesheet',
                'subject_name' => 'timesheet export',
                'description' => "Exported {$total} timesheet(s) to CSV ({$marked} marked EXPORTED)",
                'new_values' => ['total' => $total, 'marked_exported' => $marked],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return [$total, $marked];
        });

        $filename = "attendance-timesheets-{$validated['from_date']}-to-{$validated['to_date']}";
        $response = \App\Support\TableExport::csv($query, $this->exportColumns(), $filename);
        $response->headers->set('X-Exported-Count', (string) $total);
        $response->headers->set('X-Marked-Exported', (string) $marked);

        return $response;
    }
}
