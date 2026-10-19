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
        return Employee::where('user_id', Auth::id())->first();
    }

    private function companyTimezone(?Employee $employee): string
    {
        return $employee ? (Company::find($employee->company_id)?->timezone ?: config('app.timezone', 'UTC')) : config('app.timezone', 'UTC');
    }

    private function recordPunch(Request $request, Employee $employee, string $eventType, array $extra = []): AttendanceEvent
    {
        $event = DB::transaction(function () use ($request, $employee, $eventType, $extra) {
            $event = AttendanceEvent::create([
                'employee_id' => $employee->id,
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
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'timezone' => ['required', 'string', 'max:50'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'verification_method' => ['nullable', 'in:GPS,PIN,RFID,FINGERPRINT,FACE,MANUAL'],
        ]);

        $event = $this->recordPunch($request, $employee, 'CLOCK_IN', [
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'verification_method' => $validated['verification_method'] ?? null,
        ]);

        return response()->json([
            'message' => 'Clocked in successfully',
            'data' => $event,
        ], 201);
    }

    public function clockOut(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'timezone' => ['required', 'string', 'max:50'],
            'latitude' => ['nullable', 'numeric'],
            'longitude' => ['nullable', 'numeric'],
            'verification_method' => ['nullable', 'in:GPS,PIN,RFID,FINGERPRINT,FACE,MANUAL'],
        ]);

        $event = $this->recordPunch($request, $employee, 'CLOCK_OUT', [
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'verification_method' => $validated['verification_method'] ?? null,
        ]);

        return response()->json([
            'message' => 'Clocked out successfully',
            'data' => $event,
        ], 201);
    }

    public function breakStart(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $request->validate(['timezone' => ['required', 'string', 'max:50']]);

        $event = $this->recordPunch($request, $employee, 'BREAK_START');

        return response()->json([
            'message' => 'Break started successfully',
            'data' => $event,
        ], 201);
    }

    public function breakEnd(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $request->validate(['timezone' => ['required', 'string', 'max:50']]);

        $event = $this->recordPunch($request, $employee, 'BREAK_END');

        return response()->json([
            'message' => 'Break ended successfully',
            'data' => $event,
        ], 201);
    }

    public function mySummary(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        // "Today" is the company-local day — the employee's punches land on
        // the same date the calculation engine will summarize.
        $today = Carbon::today($this->companyTimezone($employee));

        $events = AttendanceEvent::where('employee_id', $employee->id)
            ->whereDate('event_time', $today)
            ->orderBy('event_time')
            ->get();

        $daily = AttendanceDaily::where('employee_id', $employee->id)
            ->whereDate('work_date', $today)
            ->first();

        $lastEvent = $events->last();

        // Open-span checks compare the *latest* in/out pair within today —
        // a second CLOCK_IN after a CLOCK_OUT still reads "in", while a
        // stale punch from a previous day can't pin the state forever.
        $lastIn = $events->where('event_type', 'CLOCK_IN')->last();
        $lastOut = $events->where('event_type', 'CLOCK_OUT')->last();
        $lastBreakStart = $events->where('event_type', 'BREAK_START')->last();
        $lastBreakEnd = $events->where('event_type', 'BREAK_END')->last();

        $isClockedIn = $lastIn && (!$lastOut || $lastIn->event_time->gt($lastOut->event_time));
        $onBreak = $isClockedIn && $lastBreakStart
            && (!$lastBreakEnd || $lastBreakStart->event_time->gt($lastBreakEnd->event_time));

        return response()->json([
            'data' => [
                'events' => $events,
                'daily' => $daily,
                'last_event_type' => $lastEvent?->event_type,
                'is_clocked_in' => $isClockedIn,
                'on_break' => $onBreak,
            ],
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $query = AttendanceDaily::where('employee_id', $employee->id);

        if ($request->has('from_date')) {
            $query->whereDate('work_date', '>=', $request->from_date);
        }

        if ($request->has('to_date')) {
            $query->whereDate('work_date', '<=', $request->to_date);
        }

        $records = $query->orderBy('work_date', 'desc')->get();

        return response()->json(['data' => $records]);
    }
}
