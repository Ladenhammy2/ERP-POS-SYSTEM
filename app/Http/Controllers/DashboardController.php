<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayrollPeriod;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function stats(Request $request): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        $company = $companyId ? Company::find($companyId) : null;

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $totalEmployees = Employee::count();
        $activeEmployees = Employee::where('status', 'active')->count();

        // Departments are shared masters (NULL-branch rows stay visible to
        // branch pickers elsewhere), but this card must follow the other
        // widgets — drop shared rows whenever a branch context narrows.
        $departmentsQuery = Department::withoutGlobalScope('branch');
        BranchScope::constrain($departmentsQuery, 'departments.branch_id', $request);
        $totalDepartments = (clone $departmentsQuery)->count();
        $activeDepartments = (clone $departmentsQuery)->where('status', 'active')->count();

        $payslipsPaidQuery = Payslip::where('status', 'paid');
        if ($startDate && $endDate) {
            $payslipsPaidQuery->whereBetween('pay_date', [$startDate, $endDate]);
        }
        $payslipsPaid = $payslipsPaidQuery->count();

        if ($startDate && $endDate) {
            $payrollStats = Payslip::whereBetween('pay_date', [$startDate, $endDate])
                ->where('status', 'paid')
                ->selectRaw('COALESCE(SUM(gross_pay), 0) as total_payroll')
                ->selectRaw('COALESCE(SUM(gross_pay_2), 0) as total_payroll_2')
                ->selectRaw('COALESCE(SUM(total_allowances), 0) as total_allowances')
                ->selectRaw('COALESCE(SUM(total_allowances_2), 0) as total_allowances_2')
                ->selectRaw('COALESCE(SUM(total_deductions), 0) as total_deductions')
                ->selectRaw('COALESCE(SUM(total_deductions_2), 0) as total_deductions_2')
                ->selectRaw('COALESCE(SUM(net_pay), 0) as net_payroll')
                ->selectRaw('COALESCE(SUM(net_pay_2), 0) as net_payroll_2')
                ->first();
        } else {
            $monthStart = now()->startOfMonth()->toDateString();
            $monthEnd = now()->endOfMonth()->toDateString();

            $payrollStats = Payslip::whereBetween('pay_date', [$monthStart, $monthEnd])
                ->where('status', 'paid')
                ->selectRaw('COALESCE(SUM(gross_pay), 0) as total_payroll')
                ->selectRaw('COALESCE(SUM(gross_pay_2), 0) as total_payroll_2')
                ->selectRaw('COALESCE(SUM(total_allowances), 0) as total_allowances')
                ->selectRaw('COALESCE(SUM(total_allowances_2), 0) as total_allowances_2')
                ->selectRaw('COALESCE(SUM(total_deductions), 0) as total_deductions')
                ->selectRaw('COALESCE(SUM(total_deductions_2), 0) as total_deductions_2')
                ->selectRaw('COALESCE(SUM(net_pay), 0) as net_payroll')
                ->selectRaw('COALESCE(SUM(net_pay_2), 0) as net_payroll_2')
                ->first();
        }

        $leaveSummaryQuery = DB::table('leave_requests')
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->where('employees.company_id', session('current_company_id'))
            ->select('leave_requests.status', DB::raw('COUNT(*) as count'), DB::raw('COALESCE(SUM(leave_requests.total_days), 0) as total_days'))
            ->groupBy('leave_requests.status');
        BranchScope::constrain($leaveSummaryQuery, 'leave_requests.branch_id', $request);
        $leaveSummary = $leaveSummaryQuery->get()
            ->keyBy('status');

        $recentPayrollsQuery = Payslip::with(['employee:id,first_name,last_name', 'payrollPeriod:id,name,start_date,end_date'])
            ->whereIn('status', ['paid', 'approved']);
        if ($startDate && $endDate) {
            $recentPayrollsQuery->whereBetween('pay_date', [$startDate, $endDate]);
        }
        $recentPayrolls = $recentPayrollsQuery
            ->orderByDesc('pay_date')
            ->limit(8)
            ->get()
            ->map(function ($p) {
                return [
                    'id' => $p->id,
                    'payslip_number' => $p->payslip_number,
                    'employee_name' => $p->employee ? $p->employee->first_name . ' ' . $p->employee->last_name : '—',
                    'period_name' => $p->payrollPeriod?->name ?? '—',
                    'pay_date' => $p->pay_date?->toDateString(),
                    'net_pay' => (float) $p->net_pay,
                    'net_pay_2' => (float) $p->net_pay_2,
                    'currency_code' => $p->currency_code,
                    'currency_code_2' => $p->currency_code_2,
                    'status' => $p->status,
                ];
            });

        $currencyCode = $company?->default_currency_code
            ?: Payslip::where('status', 'paid')
            ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
                $q->whereBetween('pay_date', [$startDate, $endDate]);
            }, function ($q) {
                $q->whereBetween('pay_date', [
                    now()->startOfMonth()->toDateString(),
                    now()->endOfMonth()->toDateString(),
                ]);
            })
            ->value('currency_code');

        $currencyCode2 = Payslip::where('status', 'paid')
            ->when($startDate && $endDate, function ($q) use ($startDate, $endDate) {
                $q->whereBetween('pay_date', [$startDate, $endDate]);
            }, function ($q) {
                $q->whereBetween('pay_date', [
                    now()->startOfMonth()->toDateString(),
                    now()->endOfMonth()->toDateString(),
                ]);
            })
            ->whereNotNull('currency_code_2')
            ->where('currency_code_2', '!=', '')
            ->value('currency_code_2');

        return response()->json([
            'data' => [
                'total_employees' => $totalEmployees,
                'active_employees' => $activeEmployees,
                'total_departments' => $totalDepartments,
                'active_departments' => $activeDepartments,
                'payslips_paid' => $payslipsPaid,
                'total_payroll' => (float) $payrollStats->total_payroll,
                'total_payroll_2' => (float) ($payrollStats->total_payroll_2 ?? 0),
                'total_allowances' => (float) $payrollStats->total_allowances,
                'total_allowances_2' => (float) ($payrollStats->total_allowances_2 ?? 0),
                'total_deductions' => (float) $payrollStats->total_deductions,
                'total_deductions_2' => (float) ($payrollStats->total_deductions_2 ?? 0),
                'net_payroll' => (float) $payrollStats->net_payroll,
                'net_payroll_2' => (float) ($payrollStats->net_payroll_2 ?? 0),
                'currency_code' => $currencyCode,
                'currency_code_2' => $currencyCode2,
                'recent_payrolls' => $recentPayrolls,
                'leave_summary' => [
                    'pending' => ['count' => (int) ($leaveSummary->get('pending')?->count ?? 0), 'days' => (float) ($leaveSummary->get('pending')?->total_days ?? 0)],
                    'approved' => ['count' => (int) ($leaveSummary->get('approved')?->count ?? 0), 'days' => (float) ($leaveSummary->get('approved')?->total_days ?? 0)],
                    'rejected' => ['count' => (int) ($leaveSummary->get('rejected')?->count ?? 0), 'days' => (float) ($leaveSummary->get('rejected')?->total_days ?? 0)],
                ],
            ],
        ]);
    }

    public function payrollOverview(Request $request): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        $company = $companyId ? Company::find($companyId) : null;

        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');
        $year = now()->year;

        $baseQuery = Payslip::where('status', 'paid');
        if ($startDate && $endDate) {
            $baseQuery->whereBetween('pay_date', [$startDate, $endDate]);
        } else {
            $baseQuery->whereYear('pay_date', $year);
        }

        // Group by year+month — MONTH alone merges same-named months of
        // different years when a range spans a year boundary.
        $byMonth = function ($query, string $sumColumn) {
            return $query
                ->selectRaw("YEAR(pay_date) as yr, MONTH(pay_date) as month, COALESCE(SUM({$sumColumn}), 0) as total")
                ->groupBy('yr', 'month')
                ->orderBy('yr')
                ->orderBy('month')
                ->get()
                ->keyBy(fn ($row) => $row->yr . '-' . $row->month);
        };

        $monthlyCurrency1 = $byMonth(clone $baseQuery, 'net_pay');

        $currency1 = $company?->default_currency_code
            ?: (clone $baseQuery)->value('currency_code');

        $currency2 = (clone $baseQuery)
            ->whereNotNull('currency_code_2')
            ->where('currency_code_2', '!=', '')
            ->value('currency_code_2');

        $monthlyCurrency2 = $currency2
            ? $byMonth((clone $baseQuery)->whereNotNull('currency_code_2'), 'net_pay_2')
            : collect();

        $monthlyAllowances = $byMonth(clone $baseQuery, 'total_allowances');
        $monthlyDeductions = $byMonth(clone $baseQuery, 'total_deductions');

        // X-axis slots: the picked range's months ("Dec '25" labels across
        // year boundaries), else the twelve months of the current year.
        if ($startDate && $endDate) {
            $start = \Illuminate\Support\Carbon::parse($startDate)->startOfMonth();
            $last = \Illuminate\Support\Carbon::parse($endDate)->startOfMonth();
            $slots = [];
            for ($cursor = $start->copy(); $cursor->lte($last); $cursor->addMonth()) {
                $slots[] = [$cursor->year, $cursor->month, $cursor->format("M 'y")];
            }
            $chartLabel = $start->year === $last->year
                ? (string) $start->year
                : $start->format("M 'y") . ' – ' . $last->format("M 'y");
        } else {
            $monthNames = [
                1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
                5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
                9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
            ];
            $slots = [];
            foreach ($monthNames as $m => $label) {
                $slots[] = [$year, $m, $label];
            }
            $chartLabel = (string) $year;
        }

        $payrollSeries = [];
        $payrollSeries2 = [];
        $allowanceSeries = [];
        $deductionSeries = [];
        foreach ($slots as [$yr, $m, $label]) {
            $key = $yr . '-' . $m;
            $payrollSeries[] = [
                'label' => $label,
                'value' => (float) ($monthlyCurrency1->get($key)?->total ?? 0),
            ];
            if ($currency2) {
                $payrollSeries2[] = [
                    'label' => $label,
                    'value' => (float) ($monthlyCurrency2->get($key)?->total ?? 0),
                ];
            }
            $allowanceSeries[] = [
                'label' => $label,
                'value' => (float) ($monthlyAllowances->get($key)?->total ?? 0),
            ];
            $deductionSeries[] = [
                'label' => $label,
                'value' => (float) ($monthlyDeductions->get($key)?->total ?? 0),
            ];
        }

        $payrollData = [
            [
                'name' => 'Payroll ' . $chartLabel,
                'color' => '#00b4a0',
                'currency' => $currency1,
                'data' => $payrollSeries,
            ],
        ];

        if ($currency2) {
            $payrollData[] = [
                'name' => 'Payroll ' . $chartLabel . ' (2)',
                'color' => '#6366f1',
                'currency' => $currency2,
                'data' => $payrollSeries2,
            ];
        }

        return response()->json([
            'data' => $payrollData,
            'trends' => [
                [
                    'name' => 'Allowances',
                    'color' => '#22c55e',
                    'data' => $allowanceSeries,
                ],
                [
                    'name' => 'Deductions',
                    'color' => '#ef4444',
                    'data' => $deductionSeries,
                ],
            ],
        ]);
    }
}
