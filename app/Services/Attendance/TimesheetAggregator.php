<?php

namespace App\Services\Attendance;

use App\Models\HRMbot\AttendanceDaily;
use App\Models\HRMbot\AttendanceTimesheet;
use App\Models\HRMbot\Employee;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class TimesheetAggregator
{
    /**
     * Generates (or refreshes) the timesheet for one employee+period.
     * LOCKED and EXPORTED rows are protected — they are returned untouched
     * as null so the caller can report them as skipped.
     */
    public function generateForPeriod(Employee $employee, Carbon $startDate, Carbon $endDate): ?AttendanceTimesheet
    {
        $existing = AttendanceTimesheet::where('employee_id', $employee->id)
            ->where('period_start', $startDate->toDateString())
            ->where('period_end', $endDate->toDateString())
            ->first();

        if ($existing && $existing->lock_status !== 'OPEN') {
            return null;
        }

        $dailyRecords = AttendanceDaily::where('employee_id', $employee->id)
            ->whereDate('work_date', '>=', $startDate->toDateString())
            ->whereDate('work_date', '<=', $endDate->toDateString())
            ->get();

        return AttendanceTimesheet::updateOrCreate(
            [
                'employee_id' => $employee->id,
                'period_start' => $startDate->toDateString(),
                'period_end' => $endDate->toDateString(),
            ],
            [
                'company_id' => $employee->company_id,
                'branch_id' => $employee->branch_id,
                'total_worked_minutes' => $dailyRecords->sum('worked_minutes'),
                'total_overtime_minutes' => $dailyRecords->sum('overtime_minutes'),
                'total_late_minutes' => $dailyRecords->sum('late_minutes'),
                'total_early_leave_minutes' => $dailyRecords->sum('early_leave_minutes'),
                'days_present' => $dailyRecords->whereIn('status', ['PRESENT', 'LATE'])->count(),
                'days_absent' => $dailyRecords->where('status', 'ABSENT')->count(),
                'days_on_leave' => $dailyRecords->where('status', 'ON_LEAVE')->count(),
            ]
        );
    }

    /**
     * @return array{generated: int, skipped: int, skipped_employees: string[]}
     */
    public function generateForAllEmployees(Collection $employees, Carbon $startDate, Carbon $endDate): array
    {
        $generated = 0;
        $skippedEmployees = [];

        foreach ($employees as $employee) {
            if ($this->generateForPeriod($employee, $startDate, $endDate) === null) {
                $skippedEmployees[] = $employee->name ?? $employee->employee_number ?? "#{$employee->id}";
            } else {
                $generated++;
            }
        }

        return [
            'generated' => $generated,
            'skipped' => count($skippedEmployees),
            'skipped_employees' => $skippedEmployees,
        ];
    }
}
