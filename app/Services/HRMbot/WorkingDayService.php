<?php

namespace App\Services\HRMbot;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeShiftAssignment;
use App\Models\HRMbot\Holiday;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Working-day engine shared by leave counting and unpaid-leave
 * payroll proration.
 *
 * A day is a working day for an employee when it is:
 *   - not a company holiday (one-off or recurring, same lookup the
 *     attendance engine uses), and
 *   - a scheduled day — an EmployeeShiftAssignment covers the date and
 *     its days_of_week is NULL (every day) or contains it. When NO
 *     assignment covers the date the employee is unrostered and falls
 *     back to the Monday–Friday default so they can still take leave.
 */
class WorkingDayService
{
    /**
     * Count working days in [start, end] inclusive. Two queries
     * (assignments + holidays) regardless of range length.
     */
    public function workingDaysBetween(Employee $employee, Carbon $start, Carbon $end): float
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->startOfDay();
        if ($end->lt($start)) {
            return 0.0;
        }

        $assignments = $this->coveringAssignments($employee, $start, $end);
        [$holidayDates, $recurringKeys] = $this->holidayIndex($employee, $start, $end);

        $days = 0.0;
        $date = $start->copy();
        while ($date->lte($end)) {
            $isHoliday = $holidayDates->has($date->toDateString())
                || $recurringKeys->has($date->format('m-d'));

            if (!$isHoliday && $this->isScheduledDay($assignments, $date)) {
                $days += 1.0;
            }
            $date->addDay();
        }

        return $days;
    }

    /** Single-date check (two small queries). */
    public function isWorkingDay(Employee $employee, Carbon $date): bool
    {
        return $this->workingDaysBetween($employee, $date, $date) === 1.0;
    }

    /**
     * Split [start, end] into per-calendar-year segments, each with
     * its working-day count. Leave balances are year buckets, so a
     * request crossing Dec 31 draws from each year it touches instead
     * of the start year's pool. Segments containing no working days
     * are omitted.
     *
     * @return array<int, array{start: Carbon, end: Carbon, days: float, year: int}>
     */
    public function splitByYear(Employee $employee, Carbon $start, Carbon $end): array
    {
        $segments = [];
        $cursor = $start->copy()->startOfDay();
        $endDay = $end->copy()->startOfDay();

        while ($cursor->lte($endDay)) {
            $yearEnd = $cursor->copy()->endOfYear()->startOfDay();
            $segEnd = $yearEnd->lt($endDay) ? $yearEnd->copy() : $endDay->copy();
            $days = $this->workingDaysBetween($employee, $cursor, $segEnd);
            if ($days > 0) {
                $segments[] = [
                    'start' => $cursor->copy(),
                    'end' => $segEnd,
                    'days' => $days,
                    'year' => $cursor->year,
                ];
            }
            $cursor = $segEnd->copy()->addDay();
        }

        return $segments;
    }

    /**
     * Scheduled-day test mirroring
     * AttendanceCalculationEngine::findShiftAssignment: covering
     * assignment with days_of_week NULL or containing the date's
     * day-of-week. Unrostered days (no covering assignment) fall back
     * to weekday = working.
     *
     * @param Collection<int, EmployeeShiftAssignment> $assignments
     */
    private function isScheduledDay(Collection $assignments, Carbon $date): bool
    {
        $covering = $assignments->filter(function ($a) use ($date) {
            $from = Carbon::parse($a->effective_from)->startOfDay();
            $to = $a->effective_to ? Carbon::parse($a->effective_to)->startOfDay() : null;

            return $from->lte($date) && ($to === null || $to->gte($date));
        });

        if ($covering->isEmpty()) {
            return !$date->isWeekend();
        }

        return $covering->contains(
            fn ($a) => $a->days_of_week === null
                || in_array($date->dayOfWeek, $a->days_of_week)
        );
    }

    private function coveringAssignments(Employee $employee, Carbon $start, Carbon $end): Collection
    {
        return EmployeeShiftAssignment::where('employee_id', $employee->id)
            ->where('effective_from', '<=', $end->toDateString())
            ->where(function ($q) use ($start) {
                $q->whereNull('effective_to')
                    ->orWhere('effective_to', '>=', $start->toDateString());
            })
            ->get(['effective_from', 'effective_to', 'days_of_week']);
    }

    /**
     * Build lookup sets for holidays overlapping [start, end]:
     * exact-date strings for one-offs, 'm-d' keys for recurring rows.
     *
     * @return array{0: Collection<string, bool>, 1: Collection<string, bool>}
     */
    private function holidayIndex(Employee $employee, Carbon $start, Carbon $end): array
    {
        $holidays = Holiday::where('company_id', $employee->company_id)
            ->active()
            ->where(function ($q) use ($start, $end) {
                $q->whereBetween('holiday_date', [$start->toDateString(), $end->toDateString()])
                    ->orWhere('is_recurring', true);
            })
            ->get(['holiday_date', 'is_recurring']);

        $exact = $holidays->where('is_recurring', false)
            ->mapWithKeys(fn ($h) => [Carbon::parse($h->holiday_date)->toDateString() => true]);
        $recurring = $holidays->where('is_recurring', true)
            ->mapWithKeys(fn ($h) => [Carbon::parse($h->holiday_date)->format('m-d') => true]);

        return [$exact, $recurring];
    }
}
