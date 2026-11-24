<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AttendanceOfflineQueue;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\AuditLog;
use App\Jobs\CalculateAttendanceJob;
use App\Support\BranchScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class AttendanceEventController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = AttendanceEvent::with(['employee.department'])
            ->select('attendance_events.*')
            ->leftJoin('employees', 'employees.id', '=', 'attendance_events.employee_id');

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
                    ->orWhere('attendance_events.event_type', 'like', "%{$search}%")
                    ->orWhere('attendance_events.source', 'like', "%{$search}%")
                    ->orWhere('attendance_events.verification_method', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('attendance_events.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('event_type')) {
            $query->where('attendance_events.event_type', $request->input('event_type'));
        }

        if ($request->filled('source')) {
            $query->where('attendance_events.source', $request->input('source'));
        }

        if ($request->filled('from_date')) {
            $query->whereDate('attendance_events.event_time', '>=', $request->input('from_date'));
        }

        if ($request->filled('to_date')) {
            $query->whereDate('attendance_events.event_time', '<=', $request->input('to_date'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'event_type' => 'attendance_events.event_type',
            'event_time' => 'attendance_events.event_time',
            'source' => 'attendance_events.source',
            'timezone' => 'attendance_events.timezone',
            'verification_method' => 'attendance_events.verification_method',
        ], 'attendance_events.event_time', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'attendance-events', 'Attendance Events')) {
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
            ['name' => 'event_type', 'label' => __('Event Type'), 'value' => fn($row) => $row->event_type],
            ['name' => 'event_time', 'label' => __('Time'), 'value' => fn($row) => $row->event_time, 'format' => 'datetime'],
            ['name' => 'source', 'label' => __('Source'), 'value' => fn($row) => $row->source],
            ['name' => 'timezone', 'label' => __('Timezone'), 'value' => fn($row) => $row->timezone],
            ['name' => 'verification_method', 'label' => __('Verification'), 'value' => fn($row) => $row->verification_method],
        ];
    }

    public function show(AttendanceEvent $attendanceEvent): JsonResponse
    {
        $attendanceEvent->load(['employee.department']);

        $this->logAudit('viewed', $attendanceEvent);

        return response()->json(['data' => $attendanceEvent]);
    }

    public function clockIn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'timezone' => ['required', 'string', 'max:50'],
            'source' => ['required', 'in:WEB,MOBILE_APP,KIOSK,BIOMETRIC,MANUAL'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'verification_method' => ['nullable', 'in:GPS,PIN,RFID,FINGERPRINT,FACE,MANUAL'],
        ]);

        $event = DB::transaction(function () use ($validated, $request) {
            // The event belongs to the employee's branch, not the actor's
            // session pin — a company-wide user working from another
            // branch must not misattribute the punch.
            $employee = Employee::withoutGlobalScopes()->find($validated['employee_id']);
            $event = AttendanceEvent::create([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employee?->branch_id,
                'event_type' => 'CLOCK_IN',
                'event_time' => now(),
                'timezone' => $validated['timezone'],
                'source' => $validated['source'],
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'verification_method' => $validated['verification_method'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $event->load(['employee.department']);

            $this->logAudit('created', $event, null, $event->getAttributes(), null, "Clocked in employee \"{$event->employee?->name}\"");

            return $event;
        });

        return response()->json([
            'message' => __('Clocked in successfully'),
            'data' => $event,
        ], 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'timezone' => ['required', 'string', 'max:50'],
            'source' => ['required', 'in:WEB,MOBILE_APP,KIOSK,BIOMETRIC,MANUAL'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'verification_method' => ['nullable', 'in:GPS,PIN,RFID,FINGERPRINT,FACE,MANUAL'],
        ]);

        $event = DB::transaction(function () use ($validated, $request) {
            $employee = Employee::withoutGlobalScopes()->find($validated['employee_id']);
            $event = AttendanceEvent::create([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employee?->branch_id,
                'event_type' => 'CLOCK_OUT',
                'event_time' => now(),
                'timezone' => $validated['timezone'],
                'source' => $validated['source'],
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'verification_method' => $validated['verification_method'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $event->load(['employee.department']);

            $this->logAudit('created', $event, null, $event->getAttributes(), null, "Clocked out employee \"{$event->employee?->name}\"");

            return $event;
        });

        return response()->json([
            'message' => __('Clocked out successfully'),
            'data' => $event,
        ], 201);
    }

    public function breakStart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'timezone' => ['required', 'string', 'max:50'],
            'source' => ['required', 'in:WEB,MOBILE_APP,KIOSK,BIOMETRIC,MANUAL'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'verification_method' => ['nullable', 'in:GPS,PIN,RFID,FINGERPRINT,FACE,MANUAL'],
        ]);

        $event = DB::transaction(function () use ($validated, $request) {
            $employee = Employee::withoutGlobalScopes()->find($validated['employee_id']);
            $event = AttendanceEvent::create([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employee?->branch_id,
                'event_type' => 'BREAK_START',
                'event_time' => now(),
                'timezone' => $validated['timezone'],
                'source' => $validated['source'],
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'verification_method' => $validated['verification_method'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $event->load(['employee.department']);

            $this->logAudit('created', $event, null, $event->getAttributes(), null, "Break started for employee \"{$event->employee?->name}\"");

            return $event;
        });

        return response()->json([
            'message' => __('Break started successfully'),
            'data' => $event,
        ], 201);
    }

    public function breakEnd(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'timezone' => ['required', 'string', 'max:50'],
            'source' => ['required', 'in:WEB,MOBILE_APP,KIOSK,BIOMETRIC,MANUAL'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'verification_method' => ['nullable', 'in:GPS,PIN,RFID,FINGERPRINT,FACE,MANUAL'],
        ]);

        $event = DB::transaction(function () use ($validated, $request) {
            $employee = Employee::withoutGlobalScopes()->find($validated['employee_id']);
            $event = AttendanceEvent::create([
                'employee_id' => $validated['employee_id'],
                'branch_id' => $employee?->branch_id,
                'event_type' => 'BREAK_END',
                'event_time' => now(),
                'timezone' => $validated['timezone'],
                'source' => $validated['source'],
                'latitude' => $validated['latitude'] ?? null,
                'longitude' => $validated['longitude'] ?? null,
                'verification_method' => $validated['verification_method'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $event->load(['employee.department']);

            $this->logAudit('created', $event, null, $event->getAttributes(), null, "Break ended for employee \"{$event->employee?->name}\"");

            return $event;
        });

        return response()->json([
            'message' => __('Break ended successfully'),
            'data' => $event,
        ], 201);
    }

    public function sync(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'events' => ['required', 'array', 'max:2000'],
            'events.*.employee_id' => ['required', \App\Support\TenantRule::existsForBranch('employees')],
            'events.*.event_type' => ['required', 'in:CLOCK_IN,BREAK_START,BREAK_END,CLOCK_OUT'],
            'events.*.client_timestamp' => ['required', 'date'],
            'events.*.timezone' => ['required', 'string', 'max:50'],
            'events.*.client_signature' => ['required', 'string', 'max:255'],
            'events.*.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'events.*.longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $ingested = 0;
        $rejected = 0;
        $errors = [];
        $timestampPolicy = app(\App\Services\Attendance\PunchTimestampPolicy::class);

        foreach ($validated['events'] as $eventData) {
            $employee = Employee::withoutGlobalScopes()->find($eventData['employee_id']);
            if (!$employee) {
                $rejected++;
                $errors[] = "Employee not found for event";
                continue;
            }

            $reject = function (string $reason, ?Carbon $claimedAt = null) use ($eventData, $employee, &$rejected, &$errors) {
                AttendanceOfflineQueue::create([
                    'employee_id' => $eventData['employee_id'],
                    'branch_id' => $employee->branch_id,
                    'payload' => $eventData,
                    'client_signature' => $eventData['client_signature'],
                    'client_timestamp' => $claimedAt,
                    'signature_verified' => false,
                    'sync_status' => 'REJECTED',
                    'rejection_reason' => $reason,
                ]);
                $rejected++;
                $errors[] = $reason;
            };

            // The signature proves the client claims this timestamp — HMAC
            // over "employee|type|client_timestamp|timezone" keyed on APP_KEY.
            $canonical = implode('|', [
                $eventData['employee_id'],
                $eventData['event_type'],
                $eventData['client_timestamp'],
                $eventData['timezone'],
            ]);
            $expected = hash_hmac('sha256', $canonical, (string) config('app.key'));
            if (!hash_equals($expected, (string) $eventData['client_signature'])) {
                $reject('Invalid client_signature');
                continue;
            }

            try {
                $occurredAt = $timestampPolicy->sanitize($eventData['client_timestamp']);
            } catch (\InvalidArgumentException $e) {
                try {
                    $claimedAt = Carbon::parse($eventData['client_timestamp']);
                } catch (\Throwable) {
                    $claimedAt = null;
                }
                $reject($e->getMessage(), $claimedAt);
                continue;
            }

            $queueItem = AttendanceOfflineQueue::create([
                'employee_id' => $eventData['employee_id'],
                'branch_id' => $employee->branch_id,
                'payload' => $eventData,
                'client_signature' => $eventData['client_signature'],
                'client_timestamp' => $occurredAt,
                'signature_verified' => true,
                'sync_status' => 'PENDING',
            ]);

            $event = AttendanceEvent::create([
                'employee_id' => $eventData['employee_id'],
                'branch_id' => $employee->branch_id,
                'event_type' => $eventData['event_type'],
                'event_time' => $occurredAt,
                'timezone' => $eventData['timezone'],
                'source' => 'MOBILE_APP',
                'latitude' => $eventData['latitude'] ?? null,
                'longitude' => $eventData['longitude'] ?? null,
                'ip_address' => $request->ip(),
            ]);

            $queueItem->update([
                'sync_status' => 'SYNCED',
                'synced_event_id' => $event->id,
            ]);

            CalculateAttendanceJob::dispatch(
                $eventData['employee_id'],
                $occurredAt->toDateString()
            );

            $ingested++;
        }

        return response()->json([
            'message' => __('Sync completed: :p1 ingested, :p2 rejected', ['p1' => $ingested, 'p2' => $rejected]),
            'ingested' => $ingested,
            'rejected' => $rejected,
            'errors' => $errors,
        ]);
    }

    private function logAudit(string $action, ?AttendanceEvent $event, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $event?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'attendance_event',
            'action' => $action,
            'subject_type' => 'AttendanceEvent',
            'subject_id' => $event?->id,
            'subject_name' => $subjectName ?? ($event?->employee?->name ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $event?->employee?->name ?? $subjectName),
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
            'created' => "Created attendance event for \"{$name}\"",
            'viewed' => "Viewed attendance event for \"{$name}\"",
            default => "{$action} attendance event for \"{$name}\"",
        };
    }
}
