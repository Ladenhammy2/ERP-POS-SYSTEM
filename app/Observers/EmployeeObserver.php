<?php

namespace App\Observers;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveType;

class EmployeeObserver
{
    /**
     * When an employee is created, auto-create leave balances
     * for all active leave types in the employee's company
     * for the current year, using each leave type's default_days.
     */
    public function created(Employee $employee): void
    {
        if (!$employee->company_id) {
            return;
        }

        $year = now()->year;

        $leaveTypes = LeaveType::where('company_id', $employee->company_id)
            ->where('status', 'active')
            ->get();

        foreach ($leaveTypes as $leaveType) {
            $exists = LeaveBalance::where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->where('year', $year)
                ->exists();

            if (!$exists) {
                LeaveBalance::create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $leaveType->id,
                    'company_id' => $employee->company_id,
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
