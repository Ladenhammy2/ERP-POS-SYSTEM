<?php

namespace App\Services\Attendance;

use App\Models\HRMbot\AttendanceCorrection;
use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\AttendanceDaily;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeShiftAssignment;
use App\Models\HRMbot\Holiday;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\ShiftInstance;
use App\Models\HRMbot\ShiftDefinition;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class AttendanceCalculationEngine
{
    public function __construct(private AnomalyDetector $detector) {}

    public function calculateForDate(Employee $employee, Carbon $date): AttendanceDaily
    {
        $date->startOfDay();

        $assignment = $this->findShiftAssignment($employee, $date);
        $shiftInstance = null;
        $shiftDefinition = null;
        $recordingMethod = 'POSITIVE';

        if ($assignment) {
            $shiftDefinition = $assignment->shiftDefinition;
            $recordingMethod = $assignment->recording_method ?? 'POSITIVE';
            $shiftInstance = $this->resolveShiftInstance($employee, $shiftDefinition, $date);
        }

        // Punches are never stamped with a shift_instance_id — the instance
        // owns the events inside its scheduled window instead (padded by the
        // same ±120 min the OUTSIDE_SCHEDULE anomaly uses, so overnight
        // shifts see post-midnight punches and early arrivals count).
        $events = AttendanceEvent::where('employee_id', $employee->id)
            ->when(
                $shiftInstance,
                fn($q) => $q->whereBetween('event_time', [
                    $shiftInstance->scheduled_start->copy()->subMinutes(120),
                    $shiftInstance->scheduled_end->copy()->addMinutes(120),
                ]),
                fn($q) => $q->whereDate('event_time', $date->toDateString())
            )
            ->orderBy('event_time')
            ->get();

        $isOnLeave = LeaveRequest::where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $date->toDateString())
            ->where('end_date', '>=', $date->toDateString())
            ->exists();

        $isHoliday = Holiday::where('company_id', $employee->company_id)
            ->where(function ($q) use ($date) {
                $q->where('holiday_date', $date->toDateString())
                    ->orWhere(function ($q2) use ($date) {
                        $q2->where('is_recurring', true)
                            ->whereMonth('holiday_date', $date->month)
                            ->whereDay('holiday_date', $date->day);
                    });
            })
            ->exists();

        $clockIns = $events->where('event_type', 'CLOCK_IN');
        $clockOuts = $events->where('event_type', 'CLOCK_OUT');
        $breakStarts = $events->where('event_type', 'BREAK_START');
        $breakEnds = $events->where('event_type', 'BREAK_END');

        $firstIn = $clockIns->first()?->event_time;
        $lastOut = $clockOuts->last()?->event_time;

        $workedMinutes = $this->calculateWorkedMinutes($clockIns, $clockOuts);
        $breakMinutes = $this->calculateBreakMinutes($breakStarts, $breakEnds);
        $workedMinutes = max(0, $workedMinutes - $breakMinutes);

        $scheduledMinutes = 0;
        $lateMinutes = 0;
        $earlyLeaveMinutes = 0;
        $overtimeMinutes = 0;
        $status = 'ABSENT';

        if ($isOnLeave) {
            $status = 'ON_LEAVE';
        } elseif ($isHoliday) {
            $status = 'HOLIDAY';
        } elseif ($shiftInstance && $recordingMethod === 'NEGATIVE') {
            // Negative recording: presence is presumed — punches can never
            // flip the verdict (absence is proven by leave/holiday above).
            // But punches still *measure*: late/early/overtime feed the
            // daily row and anomalies, and a no-punch day records the full
            // schedule as worked — that presumption is the method's point.
            $status = 'PRESENT';
            $scheduledMinutes = $shiftInstance->scheduled_start->diffInMinutes($shiftInstance->scheduled_end);
            if ($events->isEmpty()) {
                $workedMinutes = $scheduledMinutes;
            } else {
                if ($firstIn && $firstIn->gt($shiftInstance->grace_deadline)) {
                    $lateMinutes = $firstIn->diffInMinutes($shiftInstance->scheduled_start);
                }
                if ($lastOut && $lastOut->lt($shiftInstance->scheduled_end)) {
                    $earlyLeaveMinutes = $lastOut->diffInMinutes($shiftInstance->scheduled_end);
                }
                if ($workedMinutes > $scheduledMinutes) {
                    $overtimeMinutes = $workedMinutes - $scheduledMinutes;
                }
            }
        } elseif ($shiftInstance && $recordingMethod === 'OVERTIME_ONLY') {
            $scheduledMinutes = $shiftInstance->scheduled_start->diffInMinutes($shiftInstance->scheduled_end);
            if ($workedMinutes > $scheduledMinutes) {
                $overtimeMinutes = $workedMinutes - $scheduledMinutes;
            }
            $status = $events->isEmpty() ? 'ABSENT' : 'PRESENT';
        } elseif ($shiftInstance) {
            $scheduledMinutes = $shiftInstance->scheduled_start->diffInMinutes($shiftInstance->scheduled_end);

            if ($firstIn) {
                if ($firstIn->gt($shiftInstance->grace_deadline)) {
                    $lateMinutes = $firstIn->diffInMinutes($shiftInstance->scheduled_start);
                    $status = 'LATE';
                } else {
                    $status = 'PRESENT';
                }

                if ($lastOut && $lastOut->lt($shiftInstance->scheduled_end)) {
                    $earlyLeaveMinutes = $lastOut->diffInMinutes($shiftInstance->scheduled_end);
                }

                if ($workedMinutes > $scheduledMinutes) {
                    $overtimeMinutes = $workedMinutes - $scheduledMinutes;
                }

                if (!$lastOut) {
                    $status = 'MISSED_PUNCH';
                }
            } else {
                $status = 'ABSENT';
            }
        } elseif ($events->isNotEmpty()) {
            $status = $lastOut ? 'PRESENT' : ($firstIn ? 'MISSED_PUNCH' : 'INCOMPLETE');
        }

        // An approved STATUS_OVERRIDE correction wins over the computed
        // status — latest approval applies, and it survives every recalc.
        $statusOverride = AttendanceCorrection::where('employee_id', $employee->id)
            ->where('correction_type', 'STATUS_OVERRIDE')
            ->where('status', 'APPROVED')
            ->whereNotNull('requested_status')
            ->whereDate('target_date', $date->toDateString())
            ->latest('approved_at')
            ->value('requested_status');

        if ($statusOverride) {
            $status = $statusOverride;
        }

        $existing = AttendanceDaily::withoutGlobalScopes()
            ->where('employee_id', $employee->id)
            ->where('work_date', $date->toDateString())
            ->first();

        // An approval stamps a verdict on *these* values — if a recalculation
        // produces a different day, the approval is stale and resets.
        $approvalReset = $existing
            && $existing->approval_status !== 'PENDING'
            && ($existing->status !== $status
                || (int) $existing->worked_minutes !== (int) $workedMinutes
                || (int) $existing->late_minutes !== (int) $lateMinutes
                || (int) $existing->overtime_minutes !== (int) $overtimeMinutes);

        $daily = AttendanceDaily::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'work_date' => $date->toDateString(),
            ],
            [
                'company_id' => $employee->company_id,
                'branch_id' => $employee->branch_id,
                'shift_instance_id' => $shiftInstance?->id,
                'first_in' => $firstIn,
                'last_out' => $lastOut,
                'scheduled_minutes' => (int) $scheduledMinutes,
                'worked_minutes' => (int) $workedMinutes,
                'break_minutes' => (int) $breakMinutes,
                'late_minutes' => (int) $lateMinutes,
                'early_leave_minutes' => (int) $earlyLeaveMinutes,
                'overtime_minutes' => (int) $overtimeMinutes,
                'status' => $status,
                'recording_method' => $recordingMethod,
                ...($approvalReset ? ['approval_status' => 'PENDING', 'approved_by' => null, 'approved_at' => null] : []),
                'calculation_version' => AttendanceDaily::where('employee_id', $employee->id)
                    ->where('work_date', $date->toDateString())->value('calculation_version') + 1 ?? 1,
            ]
        );

        // Day-level anomaly scan — missing punches, late/early, long breaks,
        // stray out-of-window punches — linked to the fresh daily row.
        try {
            $this->detector->inspectDay($daily, $events, $shiftInstance, $shiftDefinition?->break_duration_minutes);
        } catch (\Throwable $e) {
            report($e);
        }

        return $daily;
    }

    public function calculateForDateRange(Collection $employees, Carbon $startDate, Carbon $endDate): void
    {
        $current = $startDate->copy();
        while ($current->lte($endDate)) {
            foreach ($employees as $employee) {
                $this->calculateForDate($employee, $current->copy());
            }
            $current->addDay();
        }
    }

    public function resolveShiftInstance(Employee $employee, ShiftDefinition $shiftDefinition, Carbon $date): ?ShiftInstance
    {
        $dateStr = $date->toDateString();
        $startTime = $shiftDefinition->start_time;
        $endTime = $shiftDefinition->end_time;

        $scheduledStart = Carbon::parse("{$dateStr} {$startTime}");
        $scheduledEnd = $shiftDefinition->crosses_midnight
            ? Carbon::parse("{$dateStr} {$endTime}")->addDay()
            : Carbon::parse("{$dateStr} {$endTime}");

        $graceDeadline = (clone $scheduledStart)->addMinutes($shiftDefinition->grace_minutes);

        $instance = ShiftInstance::where('employee_id', $employee->id)
            ->where('instance_date', $dateStr)
            ->first();

        $fields = [
            'shift_definition_id' => $shiftDefinition->id,
            'scheduled_start' => $scheduledStart,
            'scheduled_end' => $scheduledEnd,
            'grace_deadline' => $graceDeadline,
        ];

        if (!$instance) {
            return ShiftInstance::create([
                'company_id' => $employee->company_id,
                'branch_id' => $employee->branch_id,
                'employee_id' => $employee->id,
                'instance_date' => $dateStr,
                'status' => 'SCHEDULED',
                ...$fields,
            ]);
        }

        // The instance mirrors the *current* schedule for that date — a
        // reassignment or an edited definition rewrites it on the next
        // recalculation instead of scoring against frozen times.
        $stale = $instance->shift_definition_id !== $shiftDefinition->id
            || $instance->scheduled_start->ne($scheduledStart)
            || $instance->scheduled_end->ne($scheduledEnd)
            || $instance->grace_deadline->ne($graceDeadline);

        if ($stale) {
            $instance->update($fields);
        }

        return $instance;
    }

    private function findShiftAssignment(Employee $employee, Carbon $date): ?EmployeeShiftAssignment
    {
        $dayOfWeek = $date->dayOfWeek;

        return EmployeeShiftAssignment::where('employee_id', $employee->id)
            ->where('effective_from', '<=', $date->toDateString())
            ->where(function ($q) use ($date) {
                $q->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $date->toDateString());
            })
            ->where(function ($q) use ($dayOfWeek) {
                $q->whereNull('days_of_week')
                    ->orWhereJsonContains('days_of_week', $dayOfWeek);
            })
            // An inactive/deleted definition retires the assignment — the
            // employee falls back to unshifted scoring, not a dead schedule.
            // (withTrashed on the relation means trashed rows still join —
            // exclude them explicitly.)
            ->whereHas('shiftDefinition', fn($q) => $q
                ->where('is_active', true)
                ->whereNull('shift_definitions.deleted_at'))
            ->with('shiftDefinition')
            ->latest('effective_from')
            ->first();
    }

    private function calculateWorkedMinutes(Collection $clockIns, Collection $clockOuts): int
    {
        $totalMinutes = 0;
        $outs = $clockOuts->values();
        $ins = $clockIns->values();

        $pairs = min($ins->count(), $outs->count());
        for ($i = 0; $i < $pairs; $i++) {
            $in = Carbon::parse($ins[$i]->event_time);
            $out = Carbon::parse($outs[$i]->event_time);
            if ($out->gt($in)) {
                $totalMinutes += $out->diffInMinutes($in);
            }
        }

        return $totalMinutes;
    }

    private function calculateBreakMinutes(Collection $breakStarts, Collection $breakEnds): int
    {
        $totalMinutes = 0;
        $starts = $breakStarts->values();
        $ends = $breakEnds->values();

        $pairs = min($starts->count(), $ends->count());
        for ($i = 0; $i < $pairs; $i++) {
            $start = Carbon::parse($starts[$i]->event_time);
            $end = Carbon::parse($ends[$i]->event_time);
            if ($end->gt($start)) {
                $totalMinutes += $end->diffInMinutes($start);
            }
        }

        return $totalMinutes;
    }
}
