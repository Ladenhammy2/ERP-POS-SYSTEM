<?php

namespace App\Services\HRMbot;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\Payslip;
use Carbon\Carbon;

class AdvanceSalaryService
{
    /**
     * Available net salary for the month in the given currency: the payslip's
     * net pay when a period covering the month has a payslip, otherwise an
     * estimate from salary + active allowances − active deductions. Either
     * way, already-committed advance deductions that land in the month are
     * subtracted.
     */
    public function availableNetSalary(Employee $employee, string $requestedMonth, string $currencyCode): float
    {
        $monthStart = Carbon::createFromFormat('Y-m', $requestedMonth)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $existingAdvances = (float) EmployeeDeduction::query()
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employee_deduction.employee_id', $employee->id)
            ->where('deductions.code', 'ADVANCE_SALARY')
            ->where('employee_deduction.start_date', '<=', $monthEnd)
            ->where('employee_deduction.end_date', '>=', $monthStart)
            ->where('employee_deduction.currency_code', $currencyCode)
            ->sum('employee_deduction.amount');

        $payslip = Payslip::where('employee_id', $employee->id)
            ->whereHas('payrollPeriod', function ($q) use ($monthStart, $monthEnd) {
                $q->where('start_date', '<=', $monthEnd)
                  ->where('end_date', '>=', $monthStart);
            })
            ->where(function ($q) use ($currencyCode) {
                $q->where('currency_code', $currencyCode)
                  ->orWhere('currency_code_2', $currencyCode);
            })
            ->first();

        if ($payslip) {
            $netPay = $payslip->currency_code_2 === $currencyCode
                ? (float) $payslip->net_pay_2
                : (float) $payslip->net_pay;

            return max(0, $netPay - $existingAdvances);
        }

        $basicSalary = 0;
        if ($employee->currency_1 === $currencyCode) {
            $basicSalary = (float) ($employee->salary_1 ?? 0);
        } elseif ($employee->currency_2 === $currencyCode) {
            $basicSalary = (float) ($employee->salary_2 ?? 0);
        }

        $estimatedNet = $basicSalary
            + $this->sumAllowanceWindow($employee, $monthStart, $monthEnd, $currencyCode)
            - $this->sumDeductionWindow($employee, $monthStart, $monthEnd, $currencyCode);

        return max(0, $estimatedNet - $existingAdvances);
    }

    /**
     * Split an advance into N installments; the last one absorbs rounding so
     * the parts always re-sum to the total.
     *
     * @return float[]
     */
    public function splitInstallments(float $amount, int $installments): array
    {
        $installments = max(1, $installments);
        $split = round($amount / $installments, 2);
        $parts = array_fill(0, $installments, $split);
        $parts[$installments - 1] = round($amount - $split * ($installments - 1), 2);

        return $parts;
    }

    private function sumAllowanceWindow(Employee $employee, $monthStart, $monthEnd, string $currencyCode): float
    {
        $empAllowances = EmployeeAllowance::with('allowance')
            ->where('employee_id', $employee->id)
            ->where(function ($q) use ($monthEnd) {
                $q->whereNull('start_date')->orWhere('start_date', '<=', $monthEnd);
            })
            ->where(function ($q) use ($monthStart) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', $monthStart);
            })
            ->get();

        $total = 0;
        foreach ($empAllowances as $empAllowance) {
            $allowance = $empAllowance->allowance;
            if (!$allowance || $allowance->status !== 'active') continue;

            $currency = $empAllowance->currency_code ?: $allowance->currency_code;
            if ($currency !== $currencyCode) continue;

            if ($empAllowance->amount !== null) {
                $total += (float) $empAllowance->amount;
            } elseif ($allowance->type === 'fixed') {
                $total += (float) $allowance->amount;
            } else {
                $base = (float) $employee->salary_1;
                $total += $base * ((float) $allowance->percentage / 100);
            }
        }

        return $total;
    }

    private function sumDeductionWindow(Employee $employee, $monthStart, $monthEnd, string $currencyCode): float
    {
        $empDeductions = EmployeeDeduction::with('deduction')
            ->where('employee_id', $employee->id)
            ->where(function ($q) use ($monthEnd) {
                $q->whereNull('start_date')->orWhere('start_date', '<=', $monthEnd);
            })
            ->where(function ($q) use ($monthStart) {
                $q->whereNull('end_date')->orWhere('end_date', '>=', $monthStart);
            })
            ->get();

        $total = 0;
        foreach ($empDeductions as $empDeduction) {
            $deduction = $empDeduction->deduction;
            if (!$deduction || $deduction->status !== 'active') continue;

            $currency = $empDeduction->currency_code ?: $deduction->currency_code;
            if ($currency !== $currencyCode) continue;

            if ($empDeduction->amount !== null) {
                $total += (float) $empDeduction->amount;
            } elseif ($deduction->type === 'fixed') {
                $total += (float) $deduction->amount;
            } else {
                $base = (float) $employee->salary_1;
                $total += $base * ((float) $deduction->percentage / 100);
            }
        }

        return $total;
    }
}
