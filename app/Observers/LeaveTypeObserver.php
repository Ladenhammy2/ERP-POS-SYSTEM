<?php

namespace App\Observers;

use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\Employee;

class LeaveTypeObserver
{
    /**
     * When a leave type is created, auto-create leave balances
     * for all active employees in the leave type's company
     * for the current year, using the leave type's default_days.
     */
    public function created(LeaveType $leaveType): void
    {
        if (!$leaveType->company_id) {
            return;
        }

        // Only auto-allocate for active leave types
        if ($leaveType->status !== 'active') {
            return;
        }

        $year = now()->year;

        $employees = Employee::where('company_id', $leaveType->company_id)
            ->where('status', 'active')
            ->get();

        foreach ($employees as $employee) {
            $exists = LeaveBalance::where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('year', $year)
                ->exists();

            if (!$exists) {
                LeaveBalance::create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $leaveType->id,
                    'company_id' => $leaveType->company_id,
                    'branch_id' => $employee->branch_id,
                    'year' => $year,
                    'allocated_days' => (float) $leaveType->default_days,
                    'used_days' => 0,
                    'carried_forward_days' => 0,
                ]);
            }
        }
    }
}
