<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceCorrection;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AttendanceException;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use App\Services\Attendance\AttendanceCalculationEngine;
use App\Jobs\CalculateAttendanceJob;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use App\Support\TableParams;

class AttendanceCorrectionController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = AttendanceCorrection::with(['employee.department', 'approver', 'exception'])
            ->select('attendance_corrections.*');

        if ($request->filled('status')) {
            $query->where('attendance_corrections.status', $request->status);
        }

        if ($request->filled('employee_id')) {
            $query->where('attendance_corrections.employee_id', $request->employee_id);
        }

        if ($request->filled('from_date')) {
            $query->whereDate('attendance_corrections.target_date', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('attendance_corrections.target_date', '<=', $request->to_date);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('attendance_corrections.correction_type', 'like', "%{$search}%")
                    ->orWhere('attendance_corrections.requested_event_type', 'like', "%{$search}%")
                    ->orWhere('attendance_corrections.reason', 'like', "%{$search}%")
                    ->orWhere('attendance_corrections.status', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($eq) use ($search) {
                        $eq->where('employees.first_name', 'like', "%{$search}%")
                            ->orWhere('employees.last_name', 'like', "%{$search}%")
                            ->orWhere('employees.employee_number', 'like', "%{$search}%")
                            ->orWhere('employees.email', 'like', "%{$search}%");
                    });
            });
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->leftJoin('employees', 'employees.id', '=', 'attendance_corrections.employee_id')
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'correction_type' => 'attendance_corrections.correction_type',
            'target_date' => 'attendance_corrections.target_date',
            'requested_event_type' => 'attendance_corrections.requested_event_type',
            'requested_time' => 'attendance_corrections.requested_time',
            'status' => 'attendance_corrections.status',
            'created_at' => 'attendance_corrections.created_at',
        ], 'attendance_corrections.target_date');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-corrections', 'Attendance Corrections')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'accessor' => fn($row) => trim(($row->employee?->first_name ?? '') . ' ' . ($row->employee?->last_name ?? ''))],
            ['name' => 'correction_type', 'label' => __('Type'), 'accessor' => fn($row) => $row->correction_type],
            ['name' => 'target_date', 'label' => __('Target Date'), 'accessor' => fn($row) => $row->target_date],
            ['name' => 'requested_event_type', 'label' => __('Event'), 'accessor' => fn($row) => $row->requested_event_type],
            ['name' => 'requested_time', 'label' => __('Requested Time'), 'accessor' => fn($row) => $row->requested_time],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            // Daily/exception rows are pinned to the submitted,
            // branch-checked employee — a foreign branch's row can never
            // be referenced here.
            'attendance_daily_id' => ['nullable', \App\Support\TenantRule::exists('attendance_daily')
                ->where('employee_id', $request->integer('employee_id'))],
            'exception_id' => ['nullable', \App\Support\TenantRule::exists('attendance_exceptions')
                ->where('employee_id', $request->integer('employee_id'))],
            'correction_type' => ['required', 'in:MISSING_PUNCH,TIME_ADJUSTMENT,STATUS_OVERRIDE,MANUAL_ENTRY'],
            'target_date' => ['required', 'date'],
            'requested_event_type' => ['nullable', 'in:CLOCK_IN,BREAK_START,BREAK_END,CLOCK_OUT'],
            'requested_time' => ['nullable', 'date'],
            'requested_status' => ['nullable', 'in:PRESENT,ABSENT,LATE,ON_LEAVE,HOLIDAY,INCOMPLETE,MISSED_PUNCH', 'required_if:correction_type,STATUS_OVERRIDE'],
            'reason' => ['required', 'string'],
        ]);

        // Employee-owned row — stamp the employee's branch, never the
        // actor's session pin.
        $validated['branch_id'] = Employee::withoutGlobalScopes()->whereKey($validated['employee_id'])->value('branch_id');

        $correction = AttendanceCorrection::create($validated);
        $correction->load(['employee.department', 'approver', 'exception']);

        $this->logAudit('created', $correction, null, $correction->getAttributes());

        return response()->json([
            'message' => __('Correction request submitted successfully'),
            'data' => $correction,
        ], 201);
    }

    public function show(AttendanceCorrection $attendanceCorrection): JsonResponse
    {
        $attendanceCorrection->load(['employee.department', 'approver', 'exception']);

        $this->logAudit('viewed', $attendanceCorrection);

        return response()->json(['data' => $attendanceCorrection]);
    }

    public function approve(Request $request, AttendanceCorrection $attendanceCorrection): JsonResponse
    {
        if ($attendanceCorrection->status !== 'PENDING') {
            return response()->json(['message' => __('Correction is not pending.')], 422);
        }

        // Legacy rows predate requested_status — they can never take effect.
        if ($attendanceCorrection->correction_type === 'STATUS_OVERRIDE' && !$attendanceCorrection->requested_status) {
            return response()->json(['message' => __('Status override corrections must specify a requested status.')], 422);
        }

        $validated = $request->validate([
            'rejection_reason' => ['nullable', 'string', 'max:2000'],
        ]);

        $oldValues = $attendanceCorrection->getAttributes();

        $attendanceCorrection->update([
            'status' => 'APPROVED',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
        ]);

        $this->logAudit('approved', $attendanceCorrection, $oldValues, $attendanceCorrection->fresh()->getAttributes());

        if (in_array($attendanceCorrection->correction_type, ['MISSING_PUNCH', 'TIME_ADJUSTMENT', 'MANUAL_ENTRY'])
            && $attendanceCorrection->requested_event_type
            && $attendanceCorrection->requested_time) {
            AttendanceEvent::create([
                'employee_id' => $attendanceCorrection->employee_id,
                'branch_id' => $attendanceCorrection->employee?->branch_id,
                'event_type' => $attendanceCorrection->requested_event_type,
                'event_time' => Carbon::parse($attendanceCorrection->requested_time),
                'timezone' => 'UTC',
                'source' => 'MANUAL',
                'ip_address' => $request->ip(),
            ]);
        }

        CalculateAttendanceJob::dispatch(
            $attendanceCorrection->employee_id,
            $attendanceCorrection->target_date
        );

        if ($attendanceCorrection->exception_id) {
            AttendanceException::where('id', $attendanceCorrection->exception_id)->update([
                'status' => 'RESOLVED',
                'resolved_by' => Auth::id(),
                'resolved_at' => now(),
                'resolution_notes' => 'Resolved via correction #' . $attendanceCorrection->id,
            ]);
        }

        return response()->json([
            'message' => __('Correction approved successfully'),
            'data' => $attendanceCorrection->fresh(['employee.department', 'approver', 'exception']),
        ]);
    }

    public function reject(Request $request, AttendanceCorrection $attendanceCorrection): JsonResponse
    {
        if ($attendanceCorrection->status !== 'PENDING') {
            return response()->json(['message' => __('Correction is not pending.')], 422);
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        $oldValues = $attendanceCorrection->getAttributes();

        $attendanceCorrection->update([
            'status' => 'REJECTED',
            'approved_by' => Auth::id(),
            'approved_at' => now(),
            'rejection_reason' => $validated['rejection_reason'],
        ]);

        $this->logAudit('rejected', $attendanceCorrection, $oldValues, $attendanceCorrection->fresh()->getAttributes());

        return response()->json([
            'message' => __('Correction rejected'),
            'data' => $attendanceCorrection->fresh(['employee.department', 'approver', 'exception']),
        ]);
    }

    private function logAudit(string $action, ?AttendanceCorrection $correction, ?array $oldValues = null, ?array $newValues = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $correction?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'attendance_correction',
            'action' => $action,
            'subject_type' => 'AttendanceCorrection',
            'subject_id' => $correction?->id,
            'subject_name' => $correction?->employee?->name ?? null,
            'description' => $this->buildDescription($action, $correction?->employee?->name),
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
            'created' => "Submitted attendance correction for \"{$name}\"",
            'approved' => "Approved attendance correction for \"{$name}\"",
            'rejected' => "Rejected attendance correction for \"{$name}\"",
            'viewed' => "Viewed attendance correction for \"{$name}\"",
            default => "{$action} attendance correction for \"{$name}\"",
        };
    }
}
