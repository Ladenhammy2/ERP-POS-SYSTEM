<?php

namespace App\Services\HRMbot;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayrollPeriod;
use Illuminate\Support\Facades\DB;

class PayslipSyncService
{
    public function __construct(protected WorkingDayService $workingDays) {}

    /**
     * Assignments skipped by the most recent syncPayslip call because
     * their currency matched neither payslip currency — surfaced to the
     * caller so a dropped allowance is never silent.
     */
    private array $skipped = [];

    /** @return array<int, array{type:string, name:string, currency_code:string}> */
    public function skipped(): array
    {
        return $this->skipped;
    }

    /**
     * Sync payslip items (allowances + deductions) for an employee's draft payslips
     * from their current EmployeeAllowance / EmployeeDeduction assignments.
     *
     * Only payslips with status 'draft' are affected. Approved/paid/cancelled payslips
     * are left untouched (their items are a frozen snapshot).
     *
     * @param int      $employeeId
     * @param int|null $payrollPeriodId  If null, syncs all draft payslips for the employee.
     * @return int  Number of payslips synced.
     */
    public function syncForEmployee(int $employeeId, ?int $payrollPeriodId = null): int
    {
        $employee = Employee::find($employeeId);
        if (!$employee) {
            return 0;
        }

        $query = Payslip::where('employee_id', $employeeId)
            ->where('status', 'draft')
            // Drafts in a deactivated period stay frozen.
            ->where(function ($q) {
                $q->whereNull('payroll_period_id')
                    ->orWhereHas('payrollPeriod', fn ($p) => $p->where('status', 'active'));
            });

        if ($payrollPeriodId !== null) {
            $query->where('payroll_period_id', $payrollPeriodId);
        }

        $payslips = $query->get();
        $synced = 0;

        foreach ($payslips as $payslip) {
            $this->syncPayslip($payslip, $employee);
            $synced++;
        }

        return $synced;
    }

    /**
     * Rebuild the items (allowances + deductions) for a single draft payslip
     * from the employee's current assignments that are active for the payslip's period.
     */
    public function syncPayslip(Payslip $payslip, ?Employee $employee = null): void
    {
        $this->skipped = [];

        if ($payslip->status !== 'draft') {
            return;
        }

        // Drafts in a deactivated period stay frozen — inactive periods
        // take no new payroll work (generate/regenerate/assignment sync).
        $period = $payslip->payrollPeriod;
        if ($period && $period->status !== 'active') {
            return;
        }

        if (!$employee) {
            $employee = Employee::find($payslip->employee_id);
            if (!$employee) {
                return;
            }
        }

        $periodStart = $period?->start_date;
        $periodEnd = $period?->end_date;

        DB::transaction(function () use ($payslip, $employee, $periodStart, $periodEnd) {
            // Rebuild only the auto-populated rows — manually added
            // items (is_manual) survive a re-sync.
            $payslip->items()->where('is_manual', false)->delete();

            // Re-populate allowances — returns the resolved primary-currency
            // gross base (basic + fixed/override + percentage-on-basic
            // allowances) that percentage-on-gross deductions compute on.
            $grossBase = $this->populateAllowances($payslip, $employee, $periodStart, $periodEnd);

            // Re-populate deductions
            $this->populateDeductions($payslip, $employee, $periodStart, $periodEnd, $grossBase);

            // Approved UNPAID leave overlapping the period deducts a
            // prorated slice of basic salary (is_paid=false types only).
            $this->populateUnpaidLeave($payslip, $employee, $periodStart, $periodEnd);

            // Recalculate totals
            $payslip->recalculate();
        });
    }

    /**
     * Populate payslip items from the employee's current allowance assignments.
     * Returns the gross base used by 'gross_salary' percentage items.
     */
    private function populateAllowances(Payslip $payslip, Employee $employee, $periodStart, $periodEnd): float
    {
        $query = EmployeeAllowance::with('allowance')
            ->where('employee_id', $employee->id);

        // Filter by active period if the payslip has a payroll period
        if ($periodStart && $periodEnd) {
            $query->where(function ($q) use ($periodEnd) {
                $q->whereNull('start_date')->orWhere('start_date', '<=', $periodEnd);
            })
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', $periodStart);
            });
        }

        $empAllowances = $query->get();

        // 'gross_salary' percentage items compute on a deterministic gross:
        // basic + every primary-currency allowance that resolves first
        // (fixed, employee overrides, percentage-on-basic). They are
        // deferred to a second pass so ordering never matters, and they
        // never feed the base themselves (that would be circular).
        $grossBase = (float) ($employee->salary_1 ?? 0);
        $grossBased = [];

        foreach ($empAllowances as $empAllowance) {
            $allowance = $empAllowance->allowance;
            if (!$allowance || $allowance->status !== 'active') {
                continue;
            }

            $currency = $empAllowance->currency_code ?: $allowance->currency_code;

            // Only add if currency matches one of the payslip currencies
            if ($currency !== $payslip->currency_code && $currency !== $payslip->currency_code_2) {
                $this->skipped[] = ['type' => 'allowance', 'name' => $allowance->name, 'currency_code' => $currency];
                continue;
            }

            if ($empAllowance->amount === null
                && $allowance->type === 'percentage'
                && $allowance->calculation_base === 'gross_salary') {
                $grossBased[] = [$empAllowance, $allowance, $currency];
                continue;
            }

            $amount = $this->resolveAmount($empAllowance, $allowance, $employee);

            if ($currency === $payslip->currency_code) {
                $grossBase += $amount;
            }

            $payslip->items()->create([
                'type' => 'allowance',
                'branch_id' => $payslip->branch_id,
                'name' => $allowance->name,
                'amount' => $amount,
                'currency_code' => $currency,
                'is_percentage' => $allowance->type === 'percentage',
                'calculation_base' => $allowance->calculation_base,
                'is_manual' => false,
            ]);
        }

        foreach ($grossBased as [$empAllowance, $allowance, $currency]) {
            $payslip->items()->create([
                'type' => 'allowance',
                'branch_id' => $payslip->branch_id,
                'name' => $allowance->name,
                'amount' => $grossBase * ((float) $allowance->percentage / 100),
                'currency_code' => $currency,
                'is_percentage' => true,
                'calculation_base' => 'gross_salary',
                'is_manual' => false,
            ]);
        }

        return $grossBase;
    }

    /**
     * Populate payslip items from the employee's current deduction assignments.
     */
    private function populateDeductions(Payslip $payslip, Employee $employee, $periodStart, $periodEnd, float $grossBase = 0.0): void
    {
        $query = EmployeeDeduction::with('deduction')
            ->where('employee_id', $employee->id);

        if ($periodStart && $periodEnd) {
            $query->where(function ($q) use ($periodEnd) {
                $q->whereNull('start_date')->orWhere('start_date', '<=', $periodEnd);
            })
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', $periodStart);
            });
        }

        $empDeductions = $query->get();

        foreach ($empDeductions as $empDeduction) {
            $deduction = $empDeduction->deduction;
            if (!$deduction || $deduction->status !== 'active') {
                continue;
            }

            $currency = $empDeduction->currency_code ?: $deduction->currency_code;

            if ($currency !== $payslip->currency_code && $currency !== $payslip->currency_code_2) {
                $this->skipped[] = ['type' => 'deduction', 'name' => $deduction->name, 'currency_code' => $currency];
                continue;
            }

            $amount = $this->resolveAmount($empDeduction, $deduction, $employee, $grossBase);

            $payslip->items()->create([
                'type' => 'deduction',
                'branch_id' => $payslip->branch_id,
                'name' => $deduction->name,
                'amount' => $amount,
                'currency_code' => $currency,
                'is_percentage' => $deduction->type === 'percentage',
                'calculation_base' => $deduction->calculation_base,
                'is_manual' => false,
            ]);
        }
    }

    /**
     * Deduct approved unpaid leave overlapping the payslip's period.
     *
     * total_days counts the employee's working days (shift schedule,
     * holidays excluded — see WorkingDayService), so the daily rate is
     * salary ÷ the period's working days: taking every working day off
     * forfeits the full period salary. Half-day requests carry
     * total_days < the span's working-day count — the overlap is
     * prorated by that ratio so a 0.5-day request deducts half a day,
     * not one. Each salary currency is prorated independently: a
     * dual-currency employee loses the same fraction of each salary.
     * Period-less payslips have no window to prorate against and are
     * skipped.
     */
    private function populateUnpaidLeave(Payslip $payslip, Employee $employee, $periodStart, $periodEnd): void
    {
        if (!$periodStart || !$periodEnd) {
            return;
        }

        $periodDays = $this->workingDays->workingDaysBetween(
            $employee,
            \Carbon\Carbon::parse($periodStart),
            \Carbon\Carbon::parse($periodEnd),
        );
        if ($periodDays <= 0) {
            return;
        }

        $requests = LeaveRequest::with('leaveType')
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->where('start_date', '<=', $periodEnd)
            ->where('end_date', '>=', $periodStart)
            ->whereHas('leaveType', fn ($q) => $q->where('is_paid', false))
            ->get();

        foreach ($requests->groupBy('leave_type_id') as $group) {
            $days = $group->sum(function ($request) use ($employee, $periodStart, $periodEnd) {
                $from = $request->start_date->greaterThan($periodStart) ? $request->start_date : \Carbon\Carbon::parse($periodStart);
                $to = $request->end_date->lessThan($periodEnd) ? $request->end_date : \Carbon\Carbon::parse($periodEnd);
                $overlap = $this->workingDays->workingDaysBetween($employee, $from->copy(), $to->copy());
                $span = $this->workingDays->workingDaysBetween($employee, $request->start_date->copy(), $request->end_date->copy());

                return $span > 0 ? min((float) $request->total_days, $span) * $overlap / $span : 0.0;
            });
            $days = min($days, $periodDays);
            if ($days <= 0) {
                continue;
            }

            $label = sprintf(
                'Unpaid leave — %s (%s day%s)',
                $group->first()->leaveType?->name ?? 'Leave',
                rtrim(rtrim(number_format($days, 1), '0'), '.'),
                $days === 1.0 ? '' : 's',
            );

            foreach ([['salary_1', $payslip->currency_code], ['salary_2', $payslip->currency_code_2]] as [$salaryField, $currency]) {
                $salary = (float) ($employee->{$salaryField} ?? 0);
                if ($salary <= 0 || !$currency) {
                    continue;
                }
                $amount = round(min($salary, $salary * $days / $periodDays), 2);
                if ($amount <= 0) {
                    continue;
                }
                $payslip->items()->create([
                    'type' => 'deduction',
                    'branch_id' => $payslip->branch_id,
                    'name' => $label,
                    'amount' => $amount,
                    'currency_code' => $currency,
                    'is_percentage' => false,
                    'calculation_base' => null,
                    'is_manual' => false,
                ]);
            }
        }
    }

    /**
     * Resolve the amount for an employee allowance/deduction assignment.
     * Priority: employee-specific override > fixed allowance amount > percentage-based.
     * 'basic_salary' percentage items compute on salary_1; 'gross_salary'
     * items compute on $grossBase (basic + earlier-resolved allowances —
     * populated by the caller's two-pass ordering).
     */
    private function resolveAmount($empAssignment, $allowanceOrDeduction, Employee $employee, float $grossBase = 0.0): float
    {
        if ($empAssignment->amount !== null) {
            return (float) $empAssignment->amount;
        }

        if ($allowanceOrDeduction->type === 'fixed') {
            return (float) $allowanceOrDeduction->amount;
        }

        $base = $allowanceOrDeduction->calculation_base === 'gross_salary'
            ? ($grossBase ?: (float) $employee->salary_1)
            : (float) $employee->salary_1;

        return $base * ((float) $allowanceOrDeduction->percentage / 100);
    }
}
