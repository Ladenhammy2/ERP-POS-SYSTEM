<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceDaily;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use App\Services\Attendance\AttendanceCalculationEngine;
use App\Support\BranchScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class AttendanceDailyController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AttendanceDaily::with(['employee.department', 'approver'])
            ->select('attendance_daily.*')
            ->leftJoin('employees', 'employees.id', '=', 'attendance_daily.employee_id');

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
                    ->orWhere('attendance_daily.status', 'like', "%{$search}%")
                    ->orWhere('attendance_daily.approval_status', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('attendance_daily.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('status')) {
            $query->where('attendance_daily.status', $request->input('status'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('attendance_daily.work_date', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('attendance_daily.work_date', '<=', $request->input('to_date'));
        }

        if ($request->filled('approval_status')) {
            $query->where('attendance_daily.approval_status', $request->input('approval_status'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'work_date' => 'attendance_daily.work_date',
            'status' => 'attendance_daily.status',
            'first_in' => 'attendance_daily.first_in',
            'last_out' => 'attendance_daily.last_out',
            'worked_minutes' => 'attendance_daily.worked_minutes',
            'late_minutes' => 'attendance_daily.late_minutes',
            'overtime_minutes' => 'attendance_daily.overtime_minutes',
            'approval_status' => 'attendance_daily.approval_status',
        ], 'attendance_daily.work_date', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-daily', 'Daily Attendance')) {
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
            ['name' => 'work_date', 'label' => __('Date'), 'value' => fn($row) => $row->work_date, 'format' => 'date'],
            ['name' => 'status', 'label' => __('Status'), 'value' => fn($row) => $row->status],
            ['name' => 'first_in', 'label' => __('First In'), 'value' => fn($row) => $row->first_in, 'format' => 'datetime'],
            ['name' => 'last_out', 'label' => __('Last Out'), 'value' => fn($row) => $row->last_out, 'format' => 'datetime'],
            ['name' => 'worked_minutes', 'label' => __('Worked Minutes'), 'value' => fn($row) => $row->worked_minutes],
            ['name' => 'late_minutes', 'label' => __('Late Minutes'), 'value' => fn($row) => $row->late_minutes],
            ['name' => 'overtime_minutes', 'label' => __('Overtime Minutes'), 'value' => fn($row) => $row->overtime_minutes],
            ['name' => 'approval_status', 'label' => __('Approval'), 'value' => fn($row) => $row->approval_status],
        ];
    }

    public function dashboard(): JsonResponse
    {
        $today = now()->toDateString();

        $statuses = AttendanceDaily::whereDate('work_date', $today)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->toArray();

        $events = AttendanceEvent::with('employee:id,first_name,last_name,employee_number')
            ->whereDate('event_time', $today)
            ->orderByDesc('event_time')
            ->limit(20)
            ->get();

        return response()->json([
            'data' => [
                'summary' => [
                    'present' => $statuses['PRESENT'] ?? 0,
                    'late' => $statuses['LATE'] ?? 0,
                    'absent' => $statuses['ABSENT'] ?? 0,
                    'onLeave' => $statuses['ON_LEAVE'] ?? 0,
                    'incomplete' => ($statuses['INCOMPLETE'] ?? 0) + ($statuses['MISSED_PUNCH'] ?? 0),
                ],
                'events' => $events,
            ],
        ]);
    }

    public function show(AttendanceDaily $attendanceDaily): JsonResponse
    {
        $attendanceDaily->load(['employee.department', 'approver']);

        return response()->json(['data' => $attendanceDaily]);
    }

    /**
     * Manager approval lifecycle — stamps the computed verdict. A later
     * recalculation that changes the day resets the row back to PENDING.
     */
    public function update(Request $request, AttendanceDaily $attendanceDaily): JsonResponse
    {
        $validated = $request->validate([
            'approval_status' => ['required', 'in:PENDING,APPROVED,REJECTED'],
        ]);

        DB::transaction(function () use ($validated, $attendanceDaily, $request) {
            $oldValues = $attendanceDaily->getAttributes();

            $attendanceDaily->update(match ($validated['approval_status']) {
                'PENDING' => ['approval_status' => 'PENDING', 'approved_by' => null, 'approved_at' => null],
                default => ['approval_status' => $validated['approval_status'], 'approved_by' => \Illuminate\Support\Facades\Auth::id(), 'approved_at' => now()],
            });

            AuditLog::create([
                'company_id' => $attendanceDaily->company_id,
                'user_id' => \Illuminate\Support\Facades\Auth::id(),
                'module' => 'attendance_daily',
                'action' => match ($validated['approval_status']) {
                    'APPROVED' => 'approved',
                    'REJECTED' => 'rejected',
                    default => 'reset_to_pending',
                },
                'subject_type' => 'AttendanceDaily',
                'subject_id' => $attendanceDaily->id,
                'subject_name' => $attendanceDaily->employee ? trim($attendanceDaily->employee->first_name . ' ' . $attendanceDaily->employee->last_name) : null,
                'description' => "Set daily approval to {$validated['approval_status']} for \"{$attendanceDaily->employee?->first_name} {$attendanceDaily->employee?->last_name}\" ({$attendanceDaily->work_date->toDateString()})",
                'old_values' => $oldValues,
                'new_values' => $attendanceDaily->fresh()->getAttributes(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return response()->json([
            'message' => __('Daily summary marked :p1', ['p1' => $validated['approval_status']]),
            'data' => $attendanceDaily->fresh(['employee.department', 'approver']),
        ]);
    }

    public function recalculate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['nullable', \App\Support\TenantRule::existsForBranch('employees')],
            'from_date' => ['required', 'date'],
            'to_date' => ['required', 'date', 'after_or_equal:from_date'],
        ]);

        $engine = app(AttendanceCalculationEngine::class);
        $startDate = Carbon::parse($validated['from_date']);
        $endDate = Carbon::parse($validated['to_date']);

        if (!empty($validated['employee_id'])) {
            $employees = collect([Employee::find($validated['employee_id'])]);
        } else {
            $employees = Employee::where('status', 'active')->get();
        }

        $engine->calculateForDateRange($employees, $startDate, $endDate);

        return response()->json([
            'message' => __('Recalculation completed for :p1 employee(s).', ['p1' => $employees->count()]),
        ]);
    }
}

