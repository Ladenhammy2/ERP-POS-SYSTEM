<?php

namespace App\Services\Attendance;

use App\Models\HRMbot\AttendanceDaily;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AttendanceException;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\ShiftInstance;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AnomalyDetector
{
    // A punch further than this from the scheduled window is a stray punch
    // worth reviewing — early arrivals inside the margin are normal.
    private const SCHEDULE_MARGIN_MINUTES = 120;

    public function __construct(private GeofenceValidator $geofence) {}

    /**
     * Punch-time checks — invoked for every created AttendanceEvent (web,
     * portal, offline sync, device ingest, approved corrections).
     */
    public function inspect(AttendanceEvent $event): void
    {
        // Explicit load — device-auth punches run session-less, where the
        // lazy relation's company scope would return null.
        $employee = $event->employee ?? Employee::withoutGlobalScopes()->find($event->employee_id);
        if (!$employee) {
            return;
        }

        $date = Carbon::parse($event->event_time)->toDateString();

        if ($this->checkDuplicatePunch($event)) {
            $this->flag($employee->company_id, $event->employee_id, 'DUPLICATE_PUNCH', $date, 'MEDIUM', null, null, $employee->branch_id);
        }

        if ($this->checkRapidLocationChange($event)) {
            $this->flag($employee->company_id, $event->employee_id, 'RAPID_LOCATION_CHANGE', $date, 'MEDIUM', null, null, $employee->branch_id);
        }

        if ($event->latitude !== null && $event->longitude !== null) {
            $result = $this->geofence->validate(
                (float) $event->latitude,
                (float) $event->longitude,
                $event->location_id,
                $employee->company_id
            );

            if (!$result['valid']) {
                $this->flag($employee->company_id, $event->employee_id, 'GEO_VIOLATION', $date, 'MEDIUM', null, null, $employee->branch_id);
            } elseif (!$event->location_id && $result['location']) {
                $event->location_id = $result['location']->id;
                $event->saveQuietly();
            }
        }
    }

    /**
     * Day-level checks — invoked by the calculation engine after the daily
     * row is written, so exception rows can link to it.
     */
    public function inspectDay(AttendanceDaily $daily, Collection $events, ?ShiftInstance $shiftInstance, ?int $breakDurationMinutes = null): void
    {
        $date = $daily->work_date->toDateString();
        $clockIns = $events->where('event_type', 'CLOCK_IN');
        $clockOuts = $events->where('event_type', 'CLOCK_OUT');

        if ($events->isNotEmpty() && $clockIns->isEmpty()) {
            $this->flag($daily->company_id, $daily->employee_id, 'MISSING_CLOCK_IN', $date, 'HIGH', $daily->id, $shiftInstance?->id, $daily->branch_id);
        }

        if ($clockIns->isNotEmpty() && $clockOuts->isEmpty()) {
            $this->flag($daily->company_id, $daily->employee_id, 'MISSING_CLOCK_OUT', $date, 'MEDIUM', $daily->id, $shiftInstance?->id, $daily->branch_id);
        }

        if ($daily->late_minutes > 0) {
            $this->flag($daily->company_id, $daily->employee_id, 'LATE_ARRIVAL', $date, 'LOW', $daily->id, $shiftInstance?->id, $daily->branch_id);
        }

        if ($daily->early_leave_minutes > 0) {
            $this->flag($daily->company_id, $daily->employee_id, 'EARLY_LEAVE', $date, 'LOW', $daily->id, $shiftInstance?->id, $daily->branch_id);
        }

        if ($breakDurationMinutes !== null && $daily->break_minutes > $breakDurationMinutes) {
            $this->flag($daily->company_id, $daily->employee_id, 'LONG_BREAK', $date, 'LOW', $daily->id, $shiftInstance?->id, $daily->branch_id);
        }

        if ($shiftInstance && $events->isNotEmpty()) {
            $window = collect([[
                'scheduled_start' => Carbon::parse($shiftInstance->scheduled_start)->subMinutes(self::SCHEDULE_MARGIN_MINUTES),
                'scheduled_end' => Carbon::parse($shiftInstance->scheduled_end)->addMinutes(self::SCHEDULE_MARGIN_MINUTES),
            ]]);

            $stray = $events->contains(fn ($e) => $this->checkOutsideSchedule($e, $window));
            if ($stray) {
                $this->flag($daily->company_id, $daily->employee_id, 'OUTSIDE_SCHEDULE', $date, 'MEDIUM', $daily->id, $shiftInstance->id, $daily->branch_id);
            }
        }
    }

    /**
     * One open-or-closed exception per employee/type/day — recalculations
     * never duplicate rows, and a resolved exception stays resolved.
     */
    private function flag(int $companyId, int $employeeId, string $type, string $date, string $severity, ?int $dailyId = null, ?int $shiftInstanceId = null, ?int $branchId = null): void
    {
        // Scope-explicit dedupe: employee ids are globally unique, and the
        // lookup must work the same with or without a session.
        $exists = AttendanceException::withoutGlobalScopes()
            ->where('employee_id', $employeeId)
            ->where('exception_type', $type)
            ->whereDate('exception_date', $date)
            ->exists();

        if ($exists) {
            return;
        }

        AttendanceException::create([
            'company_id' => $companyId,
            // Row belongs to the employee's branch — session-less queue
            // contexts must not produce NULL rows invisible to branch HR.
            'branch_id' => $branchId,
            'employee_id' => $employeeId,
            'attendance_daily_id' => $dailyId,
            'shift_instance_id' => $shiftInstanceId,
            'exception_type' => $type,
            'exception_date' => $date,
            'severity' => $severity,
            'status' => 'OPEN',
        ]);
    }

    public function checkDuplicatePunch(AttendanceEvent $event): bool
    {
        $recentEvent = AttendanceEvent::withoutGlobalScopes()
            ->where('company_id', $event->company_id)
            ->where('employee_id', $event->employee_id)
            ->where('event_type', $event->event_type)
            ->where('id', '!=', $event->id)
            ->where('event_time', '>=', Carbon::parse($event->event_time)->subSeconds(60))
            ->where('event_time', '<=', Carbon::parse($event->event_time)->addSeconds(60))
            ->first();

        if ($recentEvent) {
            return true;
        }

        return false;
    }

    public function checkOutsideSchedule(AttendanceEvent $event, ?Collection $scheduledWindows = null): bool
    {
        if (!$scheduledWindows || $scheduledWindows->isEmpty()) {
            return false;
        }

        $eventTime = Carbon::parse($event->event_time);

        foreach ($scheduledWindows as $window) {
            $start = Carbon::parse($window['scheduled_start']);
            $end = Carbon::parse($window['scheduled_end']);

            if ($eventTime->between($start, $end)) {
                return false;
            }
        }

        return true;
    }

    public function checkRapidLocationChange(AttendanceEvent $event): bool
    {
        $previousEvent = AttendanceEvent::withoutGlobalScopes()
            ->where('company_id', $event->company_id)
            ->where('employee_id', $event->employee_id)
            ->where('id', '!=', $event->id)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('event_time', 'desc')
            ->first();

        if (!$previousEvent || !$event->latitude || !$event->longitude) {
            return false;
        }

        $timeDiffMinutes = Carbon::parse($previousEvent->event_time)
            ->diffInMinutes(Carbon::parse($event->event_time));

        if ($timeDiffMinutes === 0 || $timeDiffMinutes > 60) {
            return false;
        }

        $distance = $this->haversineDistance(
            (float) $previousEvent->latitude,
            (float) $previousEvent->longitude,
            (float) $event->latitude,
            (float) $event->longitude
        );

        $maxPossibleDistance = $timeDiffMinutes * 83;

        return $distance > $maxPossibleDistance;
    }

    private function haversineDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthRadius = 6371000;

        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
            sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }
}
