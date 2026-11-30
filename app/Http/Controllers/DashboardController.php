<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayrollPeriod;
use App\Support\BranchScope;
use Carbon\Carbon;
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

        // Bucket each payslip by the payroll period it was earned in
        // (period start_date), falling back to pay_date for payslips with
        // no period — pay_date is when cash moved, which routinely lands a
        // month after the period the payroll actually belongs to.
        $periodJoin = function ($q) {
            return $q->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id');
        };
        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';

        // Resolved period — explicit range wins, else the current month.
        // Kept in variables so the previous-window comparison below uses
        // the exact same bounds.
        $periodStart = ($startDate && $endDate) ? $startDate : now()->startOfMonth()->toDateString();
        $periodEnd = ($startDate && $endDate) ? $endDate : now()->endOfMonth()->toDateString();

        $payslipDateFilter = function ($q) use ($periodStart, $periodEnd, $bucketExpr) {
            $q->whereBetween(DB::raw($bucketExpr), [$periodStart, $periodEnd]);
        };

        $payslipsPaid = $periodJoin(Payslip::where('payslips.status', 'paid'))
            ->where($payslipDateFilter)
            ->count();

        $basePayslipQuery = $periodJoin(Payslip::whereIn('payslips.status', ['paid', 'approved']))
            ->where($payslipDateFilter);

        $payslipsCount = (clone $basePayslipQuery)->count();

        $currencyCode = $company?->default_currency_code ?: 'USD';

        $currencyCode2 = (clone $basePayslipQuery)
            ->whereNotNull('payslips.currency_code_2')
            ->where('payslips.currency_code_2', '!=', '')
            ->where('payslips.currency_code_2', '!=', $currencyCode)
            ->selectRaw('payslips.currency_code_2, SUM(payslips.net_pay_2) as net')
            ->groupBy('payslips.currency_code_2')
            ->orderByDesc('net')
            ->first()?->currency_code_2;

        if (!$currencyCode2) {
            $currencyCode2 = (clone $basePayslipQuery)
                ->whereNotNull('payslips.currency_code')
                ->where('payslips.currency_code', '!=', $currencyCode)
                ->value('payslips.currency_code');
        }

        $c1Select = "
            COALESCE(SUM(CASE WHEN currency_code = ? THEN gross_pay WHEN currency_code_2 = ? THEN gross_pay_2 ELSE 0 END), 0) as total_payroll,
            COALESCE(SUM(CASE WHEN currency_code = ? THEN total_allowances WHEN currency_code_2 = ? THEN total_allowances_2 ELSE 0 END), 0) as total_allowances,
            COALESCE(SUM(CASE WHEN currency_code = ? THEN (total_deductions + tax_amount) WHEN currency_code_2 = ? THEN (total_deductions_2 + tax_amount_2) ELSE 0 END), 0) as total_deductions,
            COALESCE(SUM(CASE WHEN currency_code = ? THEN tax_amount WHEN currency_code_2 = ? THEN tax_amount_2 ELSE 0 END), 0) as total_tax,
            COALESCE(SUM(CASE WHEN currency_code = ? THEN net_pay WHEN currency_code_2 = ? THEN net_pay_2 ELSE 0 END), 0) as net_payroll
        ";
        $c1Bindings = array_fill(0, 10, $currencyCode);

        $c1Stats = (clone $basePayslipQuery)->selectRaw($c1Select, $c1Bindings)->first();

        $c2Stats = null;
        if ($currencyCode2) {
            $c2Stats = (clone $basePayslipQuery)
                ->selectRaw("
                    COALESCE(SUM(CASE WHEN currency_code_2 = ? THEN gross_pay_2 WHEN currency_code = ? THEN gross_pay ELSE 0 END), 0) as total_payroll_2,
                    COALESCE(SUM(CASE WHEN currency_code_2 = ? THEN total_allowances_2 WHEN currency_code = ? THEN total_allowances ELSE 0 END), 0) as total_allowances_2,
                    COALESCE(SUM(CASE WHEN currency_code_2 = ? THEN (total_deductions_2 + tax_amount_2) WHEN currency_code = ? THEN (total_deductions + tax_amount) ELSE 0 END), 0) as total_deductions_2,
                    COALESCE(SUM(CASE WHEN currency_code_2 = ? THEN tax_amount_2 WHEN currency_code = ? THEN tax_amount ELSE 0 END), 0) as total_tax_2,
                    COALESCE(SUM(CASE WHEN currency_code_2 = ? THEN net_pay_2 WHEN currency_code = ? THEN net_pay ELSE 0 END), 0) as net_payroll_2
                ", [
                    $currencyCode2, $currencyCode2,
                    $currencyCode2, $currencyCode2,
                    $currencyCode2, $currencyCode2,
                    $currencyCode2, $currencyCode2,
                    $currencyCode2, $currencyCode2,
                ])
                ->first();
        }

        $leaveSummaryQuery = DB::table('leave_requests')
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->where('employees.company_id', $companyId)
            ->select('leave_requests.status', DB::raw('COUNT(*) as count'), DB::raw('COALESCE(SUM(leave_requests.total_days), 0) as total_days'))
            ->groupBy('leave_requests.status');
        BranchScope::constrain($leaveSummaryQuery, 'leave_requests.branch_id', $request);
        $leaveSummary = $leaveSummaryQuery->get()
            ->keyBy('status');

        // KPI deltas vs the immediately-preceding window of equal length —
        // the default month compares to last month, an explicit range to
        // the same-length span before it. Headcount/department cards get
        // none: they are snapshot totals, not period flows, so a period %
        // on them would be invented rather than measured.
        $windowDays = Carbon::parse($periodStart)->diffInDays(Carbon::parse($periodEnd)) + 1;
        $prevTo = Carbon::parse($periodStart)->subDay()->toDateString();
        $prevFrom = Carbon::parse($periodStart)->subDays($windowDays)->toDateString();

        $prevPayslipsPaid = $periodJoin(Payslip::where('payslips.status', 'paid'))
            ->whereBetween(DB::raw($bucketExpr), [$prevFrom, $prevTo])
            ->count();

        $prevC1Stats = $periodJoin(Payslip::whereIn('payslips.status', ['paid', 'approved']))
            ->whereBetween(DB::raw($bucketExpr), [$prevFrom, $prevTo])
            ->selectRaw($c1Select, $c1Bindings)
            ->first();

        $recentPayrollsQuery = $periodJoin(
            Payslip::with(['employee:id,first_name,last_name', 'payrollPeriod:id,name,start_date,end_date'])
                ->whereIn('payslips.status', ['paid', 'approved'])
                ->select('payslips.*')
        )->where($payslipDateFilter);

        $recentPayrolls = $recentPayrollsQuery
            ->orderByDesc(DB::raw($bucketExpr))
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

        return response()->json([
            'data' => [
                'total_employees' => $totalEmployees,
                'active_employees' => $activeEmployees,
                'total_departments' => $totalDepartments,
                'active_departments' => $activeDepartments,
                'payslips_paid' => $payslipsPaid,
                'payslips_count' => $payslipsCount,
                'total_payroll' => (float) ($c1Stats->total_payroll ?? 0),
                'total_payroll_2' => (float) ($c2Stats->total_payroll_2 ?? 0),
                'total_allowances' => (float) ($c1Stats->total_allowances ?? 0),
                'total_allowances_2' => (float) ($c2Stats->total_allowances_2 ?? 0),
                'total_deductions' => (float) ($c1Stats->total_deductions ?? 0),
                'total_deductions_2' => (float) ($c2Stats->total_deductions_2 ?? 0),
                'total_tax' => (float) ($c1Stats->total_tax ?? 0),
                'total_tax_2' => (float) ($c2Stats->total_tax_2 ?? 0),
                'net_payroll' => (float) ($c1Stats->net_payroll ?? 0),
                'net_payroll_2' => (float) ($c2Stats->net_payroll_2 ?? 0),
                'currency_code' => $currencyCode,
                'currency_code_2' => $currencyCode2,
                'deltas' => [
                    'payslips_paid' => self::pctChange($payslipsPaid, $prevPayslipsPaid),
                    'total_payroll' => self::pctChange((float) ($c1Stats->total_payroll ?? 0), (float) ($prevC1Stats->total_payroll ?? 0)),
                    'total_allowances' => self::pctChange((float) ($c1Stats->total_allowances ?? 0), (float) ($prevC1Stats->total_allowances ?? 0)),
                    'total_deductions' => self::pctChange((float) ($c1Stats->total_deductions ?? 0), (float) ($prevC1Stats->total_deductions ?? 0)),
                    'net_payroll' => self::pctChange((float) ($c1Stats->net_payroll ?? 0), (float) ($prevC1Stats->net_payroll ?? 0)),
                ],
                'prev_from' => $prevFrom,
                'prev_to' => $prevTo,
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

        // Same bucketing rule as stats(): the payroll period's start_date,
        // falling back to pay_date for period-less payslips.
        $baseQuery = Payslip::whereIn('payslips.status', ['paid', 'approved'])
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id');
        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';

        $isSqlite = DB::getDriverName() === 'sqlite';
        $bucketYearSql = $isSqlite
            ? "CAST(strftime('%Y', {$bucketExpr}) AS INTEGER)"
            : "YEAR({$bucketExpr})";

        if ($startDate && $endDate) {
            $baseQuery->whereBetween(DB::raw($bucketExpr), [$startDate, $endDate]);
        } else {
            $baseQuery->whereRaw("{$bucketYearSql} = ?", [$year]);
        }

        $currency1 = $company?->default_currency_code ?: 'USD';

        $currency2 = (clone $baseQuery)
            ->whereNotNull('payslips.currency_code_2')
            ->where('payslips.currency_code_2', '!=', '')
            ->where('payslips.currency_code_2', '!=', $currency1)
            ->selectRaw('payslips.currency_code_2, SUM(payslips.net_pay_2) as net')
            ->groupBy('payslips.currency_code_2')
            ->orderByDesc('net')
            ->first()?->currency_code_2;

        if (!$currency2) {
            $currency2 = (clone $baseQuery)
                ->whereNotNull('payslips.currency_code')
                ->where('payslips.currency_code', '!=', $currency1)
                ->value('payslips.currency_code');
        }

        $yearExpr = $bucketYearSql;
        $monthExpr = $isSqlite
            ? "CAST(strftime('%m', {$bucketExpr}) AS INTEGER)"
            : "MONTH({$bucketExpr})";

        $byMonth = function ($query, string $selectExpr) use ($yearExpr, $monthExpr) {
            return $query
                ->selectRaw("{$yearExpr} as yr, {$monthExpr} as month, COALESCE(SUM({$selectExpr}), 0) as total")
                ->groupBy('yr', 'month')
                ->orderBy('yr')
                ->orderBy('month')
                ->get()
                ->keyBy(fn ($row) => $row->yr . '-' . $row->month);
        };

        $monthlyCurrency1 = $byMonth(clone $baseQuery, "CASE WHEN currency_code = '{$currency1}' THEN net_pay WHEN currency_code_2 = '{$currency1}' THEN net_pay_2 ELSE 0 END");

        $monthlyCurrency2 = $currency2
            ? $byMonth(clone $baseQuery, "CASE WHEN currency_code_2 = '{$currency2}' THEN net_pay_2 WHEN currency_code = '{$currency2}' THEN net_pay ELSE 0 END")
            : collect();

        $monthlyAllowances1 = $byMonth(clone $baseQuery, "CASE WHEN currency_code = '{$currency1}' THEN total_allowances WHEN currency_code_2 = '{$currency1}' THEN total_allowances_2 ELSE 0 END");
        $monthlyDeductions1 = $byMonth(clone $baseQuery, "CASE WHEN currency_code = '{$currency1}' THEN (total_deductions + tax_amount) WHEN currency_code_2 = '{$currency1}' THEN (total_deductions_2 + tax_amount_2) ELSE 0 END");

        $monthlyAllowances2 = $currency2
            ? $byMonth(clone $baseQuery, "CASE WHEN currency_code_2 = '{$currency2}' THEN total_allowances_2 WHEN currency_code = '{$currency2}' THEN total_allowances ELSE 0 END")
            : collect();
        $monthlyDeductions2 = $currency2
            ? $byMonth(clone $baseQuery, "CASE WHEN currency_code_2 = '{$currency2}' THEN (total_deductions_2 + tax_amount_2) WHEN currency_code = '{$currency2}' THEN (total_deductions + tax_amount) ELSE 0 END")
            : collect();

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
        $allowanceSeries2 = [];
        $deductionSeries2 = [];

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
                'value' => (float) ($monthlyAllowances1->get($key)?->total ?? 0),
            ];
            $deductionSeries[] = [
                'label' => $label,
                'value' => (float) ($monthlyDeductions1->get($key)?->total ?? 0),
            ];
            if ($currency2) {
                $allowanceSeries2[] = [
                    'label' => $label,
                    'value' => (float) ($monthlyAllowances2->get($key)?->total ?? 0),
                ];
                $deductionSeries2[] = [
                    'label' => $label,
                    'value' => (float) ($monthlyDeductions2->get($key)?->total ?? 0),
                ];
            }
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
                'name' => 'Payroll ' . $chartLabel,
                'color' => '#6366f1',
                'currency' => $currency2,
                'data' => $payrollSeries2,
            ];
        }

        $trendsData = [
            [
                'name' => 'Allowances',
                'color' => '#22c55e',
                'currency' => $currency1,
                'data' => $allowanceSeries,
            ],
            [
                'name' => 'Deductions',
                'color' => '#ef4444',
                'currency' => $currency1,
                'data' => $deductionSeries,
            ],
        ];

        if ($currency2) {
            $trendsData[] = [
                'name' => 'Allowances',
                'color' => '#86efac',
                'currency' => $currency2,
                'data' => $allowanceSeries2,
            ];
            $trendsData[] = [
                'name' => 'Deductions',
                'color' => '#fca5a5',
                'currency' => $currency2,
                'data' => $deductionSeries2,
            ];
        }

        return response()->json([
            'data' => $payrollData,
            'trends' => $trendsData,
            'label' => $chartLabel,
        ]);
    }

    /**
     * Percent change vs the previous window. A zero baseline returns null —
     * the card hides the delta rather than showing an invented percentage.
     */
    private static function pctChange(float $current, float $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }
}
