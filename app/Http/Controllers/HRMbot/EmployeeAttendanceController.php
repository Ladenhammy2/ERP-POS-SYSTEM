<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use App\Jobs\CalculateAttendanceJob;
use App\Models\Company;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AttendanceDaily;
use App\Models\HRMbot\AuditLog;
use App\Models\HRMbot\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class EmployeeAttendanceController extends Controller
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

    /**
     * Today's punch state from the event stream — the same open-span logic
     * mySummary reports, reused so the widget's view and the write-side
     * state machine can never disagree.
     */
    private function todayPunchState(int $employeeId, string $today): array
    {
        $events = AttendanceEvent::withoutGlobalScope('branch')->where('employee_id', $employeeId)
            ->whereDate('event_time', $today)
            ->orderBy('event_time')
            ->get();

        $lastIn = $events->where('event_type', 'CLOCK_IN')->last();
        $lastOut = $events->where('event_type', 'CLOCK_OUT')->last();
        $lastBreakStart = $events->where('event_type', 'BREAK_START')->last();
        $lastBreakEnd = $events->where('event_type', 'BREAK_END')->last();

        $isClockedIn = $lastIn && (!$lastOut || $lastIn->event_time->gt($lastOut->event_time));
        $onBreak = $isClockedIn && $lastBreakStart
            && (!$lastBreakEnd || $lastBreakStart->event_time->gt($lastBreakEnd->event_time));

        return [
            'events' => $events,
            'is_clocked_in' => (bool) $isClockedIn,
            'on_break' => (bool) $onBreak,
            'last_event' => $events->last(),
        ];
    }

    private function companyTimezone(?Employee $employee): string
    {
        return $employee ? (Company::find($employee->company_id)?->timezone ?: config('app.timezone', 'UTC')) : config('app.timezone', 'UTC');
    }

    /**
     * When the company requires geofencing AND has active locations, a
     * web punch must carry coordinates that land inside some location's
     * radius — otherwise it's refused outright instead of only flagging
     * a GEO_VIOLATION after the fact.
     */
    private function assertGeofence(Request $request, Employee $employee): void
    {
        $company = Company::find($employee->company_id);
        if (! $company?->attendance_geofence_required) {
            return;
        }

        $lat = $request->input('latitude');
        $lng = $request->input('longitude');
        $hasLocations = \App\Models\HRMbot\AttendanceLocation::withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('is_active', true)
            ->exists();
        if (! $hasLocations) {
            return;
        }

        abort_if($lat === null || $lng === null, 422,
            'This company requires location verification for attendance punches.');

        $result = app(\App\Services\Attendance\GeofenceValidator::class)
            ->validate((float) $lat, (float) $lng, null, $employee->company_id);

        if (! $result['valid']) {
            AuditLog::create([
                'company_id' => $employee->company_id,
                'branch_id' => $employee->branch_id,
                'user_id' => Auth::id(),
                'module' => 'attendance_event',
                'action' => 'geofence_refused',
                'subject_type' => 'Employee',
                'subject_id' => $employee->id,
                'subject_name' => $employee->name,
                'description' => "Refused {$employee->name}'s web punch — outside all geofenced locations",
                'new_values' => ['latitude' => $lat, 'longitude' => $lng],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            abort(422, __('Punch refused — your reported location is outside every configured work site.'));
        }
    }

    private function recordPunch(Request $request, Employee $employee, string $eventType, array $extra = []): AttendanceEvent
    {
        $this->assertGeofence($request, $employee);

        $event = DB::transaction(function () use ($request, $employee, $eventType, $extra) {
            // Serialize punches per employee — concurrent clock-in/out
            // requests can't interleave past the state checks below.
            Employee::withoutGlobalScope('branch')->where('id', $employee->id)->lockForUpdate()->firstOrFail();

            $today = Carbon::today($this->companyTimezone($employee));
            $state = $this->todayPunchState($employee->id, $today->toDateString());

            // State machine — impossible transitions are refused instead of
            // polluting the event stream the calc engine pairs up later.
            $refusal = match ($eventType) {
                'CLOCK_IN' => $state['is_clocked_in'] ? 'You are already clocked in.' : null,
                'CLOCK_OUT' => !$state['is_clocked_in'] ? 'You are not clocked in.' : null,
                'BREAK_START' => !$state['is_clocked_in'] ? 'You are not clocked in.'
                    : ($state['on_break'] ? 'You are already on break.' : null),
                'BREAK_END' => !$state['is_clocked_in'] ? 'You are not clocked in.'
                    : (!$state['on_break'] ? 'You are not on break.' : null),
                default => null,
            };

            // Debounce — a replayed or double-tapped punch of the same type
            // within a minute is a duplicate, not a new event.
            $lastSameType = $state['events']->where('event_type', $eventType)->last();
            if ($refusal === null && $lastSameType && $lastSameType->event_time->diffInSeconds(now()) < 60) {
                $refusal = 'Duplicate punch — the same event was already recorded moments ago.';
            }

            // Approved leave covers today — a punch would double-count the
            // paid day and the worked day. HR cancels the leave on a recall.
            if ($refusal === null && in_array($eventType, ['CLOCK_IN', 'BREAK_START'], true)) {
                $onLeave = \App\Models\HRMbot\LeaveRequest::withoutGlobalScope('branch')->where('employee_id', $employee->id)
                    ->where('status', 'approved')
                    ->whereDate('start_date', '<=', $today->toDateString())
                    ->whereDate('end_date', '>=', $today->toDateString())
                    ->exists();
                if ($onLeave) {
                    $refusal = 'You are on approved leave today — contact HR if this is wrong.';
                }
            }

            if ($refusal !== null) {
                AuditLog::create([
                    'company_id' => $employee->company_id,
                    'branch_id' => $employee->branch_id,
                    'user_id' => Auth::id(),
                    'module' => 'attendance_event',
                    'action' => 'punch_refused',
                    'subject_type' => 'Employee',
                    'subject_id' => $employee->id,
                    'subject_name' => $employee->name,
                    'description' => "Refused {$employee->name}'s {$eventType} web punch — {$refusal}",
                    'ip_address' => $request->ip(),
                    'user_agent' => $request->userAgent(),
                ]);

                abort(422, $refusal);
            }

            $event = AttendanceEvent::create([
                'employee_id' => $employee->id,
                'branch_id' => $employee->branch_id,
                'event_type' => $eventType,
                'event_time' => now(),
                'timezone' => $request->input('timezone'),
                'source' => 'WEB',
                'ip_address' => $request->ip(),
                ...$extra,
            ]);

            AuditLog::create([
                'company_id' => $event->company_id ?? session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'attendance_event',
                'action' => 'created',
                'subject_type' => 'AttendanceEvent',
                'subject_id' => $event->id,
                'subject_name' => $employee->name,
                'description' => "Recorded {$eventType} punch for \"{$employee->name}\" via self-service",
                'new_values' => $event->getAttributes(),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return $event;
        });

        // Self punches recalculate like every other path — a portal-only
        // workforce can't wait for the nightly job. Dispatched after the
        // transaction so the job never reads an uncommitted event.
        CalculateAttendanceJob::dispatch($employee->id, $event->event_time->toDateString());

        return $event;
    }

    public function clockIn(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $validated = $request->validate([
            'timezone' => ['required', 'string', 'max:50'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            // A web punch can never be a biometric verification — the
            // source is WEB, so only GPS/MANUAL claims are legitimate.
            'verification_method' => ['nullable', 'in:GPS,MANUAL'],
        ]);

        $event = $this->recordPunch($request, $employee, 'CLOCK_IN', [
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'verification_method' => $validated['verification_method'] ?? null,
        ]);

        return response()->json([
            'message' => __('Clocked in successfully'),
            'data' => $event,
        ], 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $validated = $request->validate([
            'timezone' => ['required', 'string', 'max:50'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'verification_method' => ['nullable', 'in:GPS,MANUAL'],
        ]);

        $event = $this->recordPunch($request, $employee, 'CLOCK_OUT', [
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'verification_method' => $validated['verification_method'] ?? null,
        ]);

        return response()->json([
            'message' => __('Clocked out successfully'),
            'data' => $event,
        ], 201);
    }

    public function breakStart(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $request->validate(['timezone' => ['required', 'string', 'max:50']]);

        $event = $this->recordPunch($request, $employee, 'BREAK_START');

        return response()->json([
            'message' => __('Break started successfully'),
            'data' => $event,
        ], 201);
    }

    public function breakEnd(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $request->validate(['timezone' => ['required', 'string', 'max:50']]);

        $event = $this->recordPunch($request, $employee, 'BREAK_END');

        return response()->json([
            'message' => __('Break ended successfully'),
            'data' => $event,
        ], 201);
    }

    public function mySummary(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        // "Today" is the company-local day — the employee's punches land on
        // the same date the calculation engine will summarize.
        $today = Carbon::today($this->companyTimezone($employee));

        $state = $this->todayPunchState($employee->id, $today->toDateString());

        $daily = AttendanceDaily::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->whereDate('work_date', $today)
            ->first();

        return response()->json([
            'data' => [
                'events' => $state['events'],
                'daily' => $daily,
                'last_event_type' => $state['last_event']?->event_type,
                'is_clocked_in' => $state['is_clocked_in'],
                'on_break' => $state['on_break'],
            ],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $query = AttendanceDaily::withoutGlobalScope('branch')->where('employee_id', $employee->id);

        if ($request->has('from_date')) {
            $query->whereDate('work_date', '>=', $request->from_date);
        }

        if ($request->has('to_date')) {
            $query->whereDate('work_date', '<=', $request->to_date);
        }

        $records = $query->orderBy('work_date', 'desc')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 200));

        return response()->json($records);
    }
}
