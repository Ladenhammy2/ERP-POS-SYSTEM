<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceException;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class AttendanceExceptionController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = AttendanceException::with(['employee.department', 'resolver'])
            ->select('attendance_exceptions.*');

        if ($request->filled('status')) {
            $query->where('attendance_exceptions.status', $request->status);
        }

        if ($request->filled('severity')) {
            $query->where('attendance_exceptions.severity', $request->severity);
        }

        if ($request->filled('employee_id')) {
            $query->where('attendance_exceptions.employee_id', $request->employee_id);
        }

        if ($request->filled('from_date')) {
            $query->whereDate('attendance_exceptions.exception_date', '>=', $request->from_date);
        }

        if ($request->filled('to_date')) {
            $query->whereDate('attendance_exceptions.exception_date', '<=', $request->to_date);
        }

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('attendance_exceptions.exception_type', 'like', "%{$search}%")
                    ->orWhere('attendance_exceptions.status', 'like', "%{$search}%")
                    ->orWhere('attendance_exceptions.severity', 'like', "%{$search}%")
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
                ->leftJoin('employees', 'employees.id', '=', 'attendance_exceptions.employee_id')
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'exception_type' => 'attendance_exceptions.exception_type',
            'exception_date' => 'attendance_exceptions.exception_date',
            'severity' => 'attendance_exceptions.severity',
            'status' => 'attendance_exceptions.status',
            'created_at' => 'attendance_exceptions.created_at',
        ], 'attendance_exceptions.exception_date');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-exceptions', 'Attendance Exceptions')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'accessor' => fn($row) => trim(($row->employee?->first_name ?? '') . ' ' . ($row->employee?->last_name ?? ''))],
            ['name' => 'exception_type', 'label' => __('Type'), 'accessor' => fn($row) => $row->exception_type],
            ['name' => 'exception_date', 'label' => __('Date'), 'accessor' => fn($row) => $row->exception_date],
            ['name' => 'severity', 'label' => __('Severity'), 'accessor' => fn($row) => $row->severity],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
        ];
    }

    public function show(AttendanceException $attendanceException): JsonResponse
    {
        $attendanceException->load(['employee.department', 'resolver']);
        return response()->json(['data' => $attendanceException]);
    }

    public function resolve(Request $request, AttendanceException $attendanceException): JsonResponse
    {
        $this->applyResolution($request, $attendanceException, 'RESOLVED');

        return response()->json([
            'message' => __('Exception resolved successfully'),
            'data' => $attendanceException->fresh(['employee.department', 'resolver']),
        ]);
    }

    public function ignore(Request $request, AttendanceException $attendanceException): JsonResponse
    {
        $this->applyResolution($request, $attendanceException, 'IGNORED');

        return response()->json([
            'message' => __('Exception ignored'),
            'data' => $attendanceException->fresh(['employee.department', 'resolver']),
        ]);
    }

    private function applyResolution(Request $request, AttendanceException $attendanceException, string $status): void
    {
        $validated = $request->validate([
            'resolution_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($attendanceException->status !== 'OPEN') {
            abort(422, __('Exception is already :p1 — resolver and timestamp are preserved.', ['p1' => $attendanceException->status]));
        }

        DB::transaction(function () use ($attendanceException, $status, $validated) {
            $oldValues = $attendanceException->getAttributes();
            $attendanceException->update([
                'status' => $status,
                'resolved_by' => Auth::id(),
                'resolved_at' => now(),
                'resolution_notes' => $validated['resolution_notes'] ?? null,
            ]);
            $this->logAudit($status === 'RESOLVED' ? 'resolved' : 'ignored',
                $attendanceException, $oldValues, $attendanceException->fresh()->getAttributes());
        });
    }

    private function logAudit(string $action, AttendanceException $exception, ?array $oldValues, ?array $newValues): void
    {
        $employeeName = trim(($exception->employee?->first_name ?? '') . ' ' . ($exception->employee?->last_name ?? ''));

        AuditLog::create([
            'company_id' => $exception->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'attendance_exception',
            'action' => $action,
            'subject_type' => 'AttendanceException',
            'subject_id' => $exception->id,
            'subject_name' => "{$exception->exception_type} — {$employeeName}",
            'description' => ucfirst($action) . " {$exception->exception_type} exception for \"{$employeeName}\" ({$exception->exception_date})",
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
