<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceCorrection;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class EmployeeAttendanceCorrectionController extends Controller
{
    private function getEmployee(): ?Employee
    {
        $employee = Employee::withoutGlobalScope('branch')->where('user_id', Auth::id())->first();

        // Inactive (terminated) employees lose ALL portal access even while
        // their user account stays active.
        if ($employee && $employee->status !== 'active') {
            abort(403, __('Your employee account is inactive.'));
        }

        return $employee;
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $corrections = AttendanceCorrection::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->orderBy('target_date', 'desc')
            ->orderBy('id', 'desc')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 200));

        return response()->json($corrections);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $validated = $request->validate([
            'correction_type' => ['required', 'in:MISSING_PUNCH,TIME_ADJUSTMENT,STATUS_OVERRIDE,MANUAL_ENTRY'],
            // Corrections rewrite attendance that feeds payroll — bound the
            // lookback so ancient history can't be re-litigated.
            'target_date' => ['required', 'date', 'after_or_equal:' . now()->subDays(90)->toDateString()],
            'requested_event_type' => ['nullable', 'in:CLOCK_IN,BREAK_START,BREAK_END,CLOCK_OUT'],
            'requested_time' => ['nullable', 'date'],
            'requested_status' => ['nullable', 'in:PRESENT,ABSENT,LATE,ON_LEAVE,HOLIDAY,INCOMPLETE,MISSED_PUNCH', 'required_if:correction_type,STATUS_OVERRIDE'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $correction = DB::transaction(function () use ($validated, $employee, $request) {
            Employee::withoutGlobalScope('branch')->where('id', $employee->id)->lockForUpdate()->firstOrFail();

            // Flood guard — a run of pending corrections is approver spam,
            // not legitimate usage.
            $pending = AttendanceCorrection::withoutGlobalScope('branch')->where('employee_id', $employee->id)
                ->where('status', 'PENDING')
                ->count();
            if ($pending >= 5) {
                abort(422, __('You have too many pending correction requests — wait for review before submitting more.'));
            }

            // A closed payroll period (soft-deleted on close) is locked —
            // corrections into it would re-open settled attendance.
            $closedPeriod = \App\Models\HRMbot\PayrollPeriod::withTrashed()->withoutGlobalScope('branch')
                ->where('start_date', '<=', $validated['target_date'])
                ->where('end_date', '>=', $validated['target_date'])
                ->onlyTrashed()
                ->exists();
            if ($closedPeriod) {
                abort(422, __('The payroll period covering this date is closed — corrections are no longer accepted for it.'));
            }

            $correction = AttendanceCorrection::create(array_merge($validated, [
                'employee_id' => $employee->id,
                'branch_id' => $employee->branch_id,
            ]));

            AuditLog::create([
                'company_id' => $correction->company_id ?? session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'attendance_correction',
                'action' => 'created',
                'subject_type' => 'AttendanceCorrection',
                'subject_id' => $correction->id,
                'subject_name' => $employee->name,
                'description' => "Submitted attendance correction for \"{$employee->name}\" via self-service",
                'new_values' => $correction->getAttributes(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $correction;
        });

        return response()->json([
            'message' => __('Correction request submitted successfully'),
            'data' => $correction,
        ], 201);
    }
}
