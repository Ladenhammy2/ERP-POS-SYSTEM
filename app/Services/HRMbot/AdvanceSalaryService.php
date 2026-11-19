<?php

namespace App\Services\HRMbot;

use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\Payslip;
use Carbon\Carbon;

class AdvanceSalaryService
{
    /**
     * Single source for the request policy enforced by the self-service
     * store — the assistant's get_advance_policy tool quotes these
     * constants, never a paraphrased number.
     */
    public const MAX_INSTALLMENTS = 12;

    public const REQUEST_MONTH_WINDOW = 3; // current month + next N months

    public const RECENT_ADVANCE_MONTHS = 6;

    public const NEAR_LIMIT_RATIO = 0.8;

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

    /**
     * Human-review flags for a request — signals for an approver to look
     * twice, never an automatic decision.
     *
     * @return string[]
     */
    public function reviewFlags(AdvanceSalaryRequest $request): array
    {
        $flags = [];

        $recent = AdvanceSalaryRequest::where('employee_id', $request->employee_id)
            ->where('id', '!=', $request->id)
            ->where('created_at', '>=', now()->subMonths(self::RECENT_ADVANCE_MONTHS))
            ->count();
        if ($recent >= 2) {
            $flags[] = 'frequent_requests';
        } elseif ($recent === 1) {
            $flags[] = 'recent_prior_advance';
        }

        $employee = $request->employee;
        if ($employee) {
            $available = $this->availableNetSalary($employee, $request->requested_month, $request->currency_code);
            if ($available <= 0) {
                $flags[] = 'no_available_net';
            } else {
                $first = $this->splitInstallments((float) $request->amount, max(1, (int) $request->installments))[0];
                if ($first >= self::NEAR_LIMIT_RATIO * $available) {
                    $flags[] = 'near_available_net_limit';
                }
            }
        }

        return $flags;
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
