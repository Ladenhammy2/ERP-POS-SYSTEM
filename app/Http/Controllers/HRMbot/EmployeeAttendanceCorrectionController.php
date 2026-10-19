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
        return Employee::where('user_id', Auth::id())->first();
    }

    public function index(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $corrections = AttendanceCorrection::where('employee_id', $employee->id)
            ->orderBy('target_date', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['data' => $corrections]);
    }

    public function store(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'correction_type' => ['required', 'in:MISSING_PUNCH,TIME_ADJUSTMENT,STATUS_OVERRIDE,MANUAL_ENTRY'],
            'target_date' => ['required', 'date'],
            'requested_event_type' => ['nullable', 'in:CLOCK_IN,BREAK_START,BREAK_END,CLOCK_OUT'],
            'requested_time' => ['nullable', 'date'],
            'requested_status' => ['nullable', 'in:PRESENT,ABSENT,LATE,ON_LEAVE,HOLIDAY,INCOMPLETE,MISSED_PUNCH', 'required_if:correction_type,STATUS_OVERRIDE'],
            'reason' => ['required', 'string'],
        ]);

        $correction = DB::transaction(function () use ($validated, $employee) {
            $correction = AttendanceCorrection::create(array_merge($validated, [
                'employee_id' => $employee->id,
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
            'message' => 'Correction request submitted successfully',
            'data' => $correction,
        ], 201);
    }
}
