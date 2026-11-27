<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\Request;
use App\Models\Company;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\Employee;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class PayslipReportController extends Controller
{
    use SortsTable, ExportsTable;

    /**
     * Second currency = dominant non-default code across BOTH salary legs.
     * A payslip may be SSP-primary with a USD second leg (or vice versa), so
     * neither currency_code nor currency_code_2 alone is authoritative.
     */
    private function secondCurrency($baseQuery, string $currency1): ?string
    {
        $c2 = (clone $baseQuery)
            ->whereNotNull('payslips.currency_code_2')
            ->where('payslips.currency_code_2', '!=', '')
            ->where('payslips.currency_code_2', '!=', $currency1)
            ->selectRaw('payslips.currency_code_2 as code, SUM(payslips.net_pay_2) as net')
            ->groupBy('payslips.currency_code_2')
            ->orderByDesc('net')
            ->first()?->code;

        if ($c2) {
            return $c2;
        }

        return (clone $baseQuery)
            ->whereNotNull('payslips.currency_code')
            ->where('payslips.currency_code', '!=', '')
            ->where('payslips.currency_code', '!=', $currency1)
            ->selectRaw('payslips.currency_code as code, SUM(payslips.net_pay) as net')
            ->groupBy('payslips.currency_code')
            ->orderByDesc('net')
            ->first()?->code;
    }

    /**
     * Sum a currency wherever it appears — primary leg when currency_code
     * matches, secondary leg when currency_code_2 matches. Deductions
     * include tax so basic + allowances − deductions = net reconciles.
     */
    private function selectCurrencySums($query, string $currency, string $prefix = '')
    {
        $sql = '
            COALESCE(SUM(CASE WHEN payslips.currency_code = ? THEN payslips.net_pay WHEN payslips.currency_code_2 = ? THEN payslips.net_pay_2 ELSE 0 END), 0) as net_pay,
            COALESCE(SUM(CASE WHEN payslips.currency_code = ? THEN payslips.total_allowances WHEN payslips.currency_code_2 = ? THEN payslips.total_allowances_2 ELSE 0 END), 0) as allowances,
            COALESCE(SUM(CASE WHEN payslips.currency_code = ? THEN (payslips.total_deductions + COALESCE(payslips.tax_amount, 0)) WHEN payslips.currency_code_2 = ? THEN (payslips.total_deductions_2 + COALESCE(payslips.tax_amount_2, 0)) ELSE 0 END), 0) as deductions,
            COALESCE(SUM(CASE WHEN payslips.currency_code = ? THEN payslips.tax_amount WHEN payslips.currency_code_2 = ? THEN payslips.tax_amount_2 ELSE 0 END), 0) as tax,
            COALESCE(SUM(CASE WHEN payslips.currency_code = ? THEN payslips.basic_salary WHEN payslips.currency_code_2 = ? THEN payslips.basic_salary_2 ELSE 0 END), 0) as basic_salary
        ';

        return $query->selectRaw(($prefix ? $prefix . ', ' : '') . $sql, array_fill(0, 10, $currency));
    }

    public function summary(Request $request): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        $currency1 = Company::find($companyId)?->default_currency_code ?: 'USD';

        $base = Payslip::whereIn('payslips.status', ['paid', 'approved']);
        $currency2 = $this->secondCurrency($base, $currency1);

        $c1Row = $this->selectCurrencySums(clone $base, $currency1)->first();
        $c2Row = $currency2 ? $this->selectCurrencySums(clone $base, $currency2)->first() : null;

        return response()->json([
            'data' => [
                'currency1' => $currency1,
                'currency2' => $currency2,
                'employees_processed' => (int) (clone $base)->distinct('employee_id')->count('employee_id'),
                'payslip_count' => (clone $base)->count(),
                'c1' => [
                    'net_pay' => (float) $c1Row->net_pay,
                    'allowances' => (float) $c1Row->allowances,
                    'deductions' => (float) $c1Row->deductions,
                    'basic_salary' => (float) $c1Row->basic_salary,
                ],
                'c2' => $c2Row ? [
                    'net_pay' => (float) $c2Row->net_pay,
                    'allowances' => (float) $c2Row->allowances,
                    'deductions' => (float) $c2Row->deductions,
                    'basic_salary' => (float) $c2Row->basic_salary,
                ] : null,
            ],
        ]);
    }

    public function charts(Request $request): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        $currency1 = Company::find($companyId)?->default_currency_code ?: 'USD';

        $year = now()->year;

        // Same bucketing rule as the dashboard: a payslip belongs to its
        // payroll period's month (start_date), falling back to pay_date.
        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';
        $isSqlite = DB::getDriverName() === 'sqlite';
        $bucketYearSql = $isSqlite
            ? "CAST(strftime('%Y', {$bucketExpr}) AS INTEGER)"
            : "YEAR({$bucketExpr})";
        $monthExpr = $isSqlite
            ? "CAST(strftime('%m', {$bucketExpr}) AS INTEGER)"
            : "MONTH({$bucketExpr})";

        $base = Payslip::whereIn('payslips.status', ['paid', 'approved'])
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
            ->whereRaw("{$bucketYearSql} = ?", [$year]);

        $currency2 = $this->secondCurrency($base, $currency1);

        $months = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
            9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
        ];

        $monthlyRows = function ($currency) use ($base, $monthExpr) {
            if (!$currency) return collect();
            return $this->selectCurrencySums(clone $base, $currency, "{$monthExpr} as month")
                ->groupBy('month')
                ->get()
                ->keyBy('month');
        };
        $monthlyC1 = $monthlyRows($currency1);
        $monthlyC2 = $monthlyRows($currency2);

        $buildSeries = function ($field, $color, $name, $monthly, $currency) use ($months) {
            $data = [];
            foreach ($months as $num => $label) {
                $data[] = [
                    'label' => $label,
                    'value' => (float) ($monthly->get($num)?->{$field} ?? 0),
                ];
            }
            return ['name' => $name, 'color' => $color, 'currency' => $currency, 'data' => $data];
        };

        $buildBarSeries = function ($field, $color, $name, $monthly) use ($months) {
            $data = [];
            foreach ($months as $num => $label) {
                $data[] = (float) ($monthly->get($num)?->{$field} ?? 0);
            }
            return ['name' => $name, 'color' => $color, 'data' => $data];
        };

        $barLabels = array_values($months);

        $barC1 = [
            $buildBarSeries('allowances', '#22c55e', 'Allowances', $monthlyC1),
            $buildBarSeries('deductions', '#ef4444', 'Deductions', $monthlyC1),
        ];

        $barC2 = $currency2 ? [
            $buildBarSeries('allowances', '#22c55e', 'Allowances', $monthlyC2),
            $buildBarSeries('deductions', '#ef4444', 'Deductions', $monthlyC2),
        ] : null;

        $lineC1 = [
            $buildSeries('basic_salary', '#6366f1', 'Basic Salary', $monthlyC1, $currency1),
            $buildSeries('allowances', '#22c55e', 'Allowances', $monthlyC1, $currency1),
            $buildSeries('deductions', '#ef4444', 'Deductions', $monthlyC1, $currency1),
            $buildSeries('net_pay', '#00b4a0', 'Net Pay', $monthlyC1, $currency1),
        ];

        $lineC2 = $currency2 ? [
            $buildSeries('basic_salary', '#6366f1', 'Basic Salary', $monthlyC2, $currency2),
            $buildSeries('allowances', '#22c55e', 'Allowances', $monthlyC2, $currency2),
            $buildSeries('deductions', '#ef4444', 'Deductions', $monthlyC2, $currency2),
            $buildSeries('net_pay', '#00b4a0', 'Net Pay', $monthlyC2, $currency2),
        ] : null;

        return response()->json([
            'data' => [
                'currency1' => $currency1,
                'currency2' => $currency2,
                'bar_labels' => $barLabels,
                'bar_c1' => $barC1,
                'bar_c2' => $barC2,
                'line_c1' => $lineC1,
                'line_c2' => $lineC2,
            ],
        ]);
    }

    public function departmentCost(Request $request): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        $currency1 = Company::find($companyId)?->default_currency_code ?: 'USD';

        $base = Payslip::query()
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->whereIn('payslips.status', ['paid', 'approved']);

        $currency2 = $this->secondCurrency($base, $currency1);

        $departmentRows = function ($currency) use ($base) {
            if (!$currency) return collect();
            return $this->selectCurrencySums(clone $base, $currency, 'COALESCE(departments.name, "Unassigned") as department')
                ->groupBy('department')
                ->get()
                ->keyBy('department');
        };

        $c1Rows = $departmentRows($currency1);
        $c2Rows = $departmentRows($currency2);
        $labels = $c1Rows->keys()->merge($c2Rows->keys())->unique()->values();

        $buildSeries = function ($field, $color, $name, $rows) use ($labels) {
            return [
                'name' => $name,
                'color' => $color,
                'data' => $labels->map(fn ($label) => (float) ($rows->get($label)?->{$field} ?? 0))->values(),
            ];
        };

        $deptC1 = [
            $buildSeries('basic_salary', '#6366f1', 'Basic Salary', $c1Rows),
            $buildSeries('allowances', '#22c55e', 'Allowances', $c1Rows),
            $buildSeries('deductions', '#ef4444', 'Deductions', $c1Rows),
            $buildSeries('net_pay', '#00b4a0', 'Net Pay', $c1Rows),
        ];

        $deptC2 = $currency2 ? [
            $buildSeries('basic_salary', '#6366f1', 'Basic Salary', $c2Rows),
            $buildSeries('allowances', '#22c55e', 'Allowances', $c2Rows),
            $buildSeries('deductions', '#ef4444', 'Deductions', $c2Rows),
            $buildSeries('net_pay', '#00b4a0', 'Net Pay', $c2Rows),
        ] : null;

        return response()->json([
            'data' => [
                'currency1' => $currency1,
                'currency2' => $currency2,
                'labels' => $labels,
                'dept_c1' => $deptC1,
                'dept_c2' => $deptC2,
            ],
        ]);
    }

    public function employeeDetails(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        // Same bucketing rule as the dashboard: a payslip belongs to its
        // payroll period's start month, falling back to pay_date.
        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';

        $query = Employee::query()
            ->select('employees.*')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->with('department:id,name')
            ->whereHas('payslips', function ($q) use ($startDate, $endDate, $bucketExpr) {
                $q->whereIn('payslips.status', ['paid', 'approved']);
                if ($startDate && $endDate) {
                    $q->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
                        ->whereBetween(DB::raw($bucketExpr), [$startDate, $endDate]);
                }
            });

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.job_title', 'like', "%{$search}%")
                    ->orWhere('departments.name', 'like', "%{$search}%");
            });
        }

        // Grand-total sums over the FULL filtered set (search + dates, all
        // pages) per currency — the page banner must not be a sum of the
        // 25 rendered rows, and currencies never blend under one label.
        // Both legs are merged per currency code: a USD code appearing as
        // one payslip's primary leg and another's second leg sums into ONE
        // "Total (USD)" group.
        $employeeIds = (clone $query)->select('employees.id');
        $legTotals = fn ($currCol, $cols) => Payslip::query()
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween(DB::raw($bucketExpr), [$startDate, $endDate]))
            ->whereNotNull("payslips.$currCol")->where("payslips.$currCol", '!=', '')
            ->whereIn('payslips.employee_id', $employeeIds)
            ->selectRaw("payslips.$currCol as currency, SUM(payslips.{$cols[0]}) as basic, SUM(payslips.{$cols[1]}) as allowances, SUM({$cols[2]}) as deductions, SUM(payslips.{$cols[3]}) as net")
            ->groupBy("payslips.$currCol")
            ->get();

        $mergedTotals = [];
        foreach ([
            ['currency_code', ['basic_salary', 'total_allowances', 'payslips.total_deductions + COALESCE(payslips.tax_amount, 0)', 'net_pay']],
            ['currency_code_2', ['basic_salary_2', 'total_allowances_2', 'payslips.total_deductions_2 + COALESCE(payslips.tax_amount_2, 0)', 'net_pay_2']],
        ] as [$currCol, $cols]) {
            foreach ($legTotals($currCol, $cols) as $row) {
                $slot = $mergedTotals[$row->currency] ??= ['currency' => $row->currency, 'basic' => 0.0, 'allowances' => 0.0, 'deductions' => 0.0, 'net' => 0.0];
                $slot['basic'] += (float) $row->basic;
                $slot['allowances'] += (float) $row->allowances;
                $slot['deductions'] += (float) $row->deductions;
                $slot['net'] += (float) $row->net;
                $mergedTotals[$row->currency] = $slot;
            }
        }
        usort($mergedTotals, fn ($a, $b) => $b['net'] <=> $a['net']);
        $totals = array_values($mergedTotals);

        $this->applySort($query, $request, [
            'name' => 'employees.last_name',
            'employee_number' => 'employees.employee_number',
            'position' => 'employees.job_title',
            'department' => 'departments.name',
        ], 'employees.last_name', 'asc');

        $employeePayslips = function ($employeeIds) use ($startDate, $endDate, $bucketExpr) {
            return Payslip::query()
                ->select('payslips.*')
                ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
                ->with('payrollPeriod:id,name')
                ->whereIn('payslips.employee_id', $employeeIds)
                ->whereIn('payslips.status', ['paid', 'approved'])
                ->when($startDate && $endDate, fn ($q) => $q->whereBetween(DB::raw($bucketExpr), [$startDate, $endDate]))
                ->get()
                ->groupBy('employee_id');
        };

        $mapEmployee = function ($emp, $payslips) {
            $periods = $payslips->map(fn ($p) => $p->payrollPeriod?->name)->filter()->unique()->implode(', ');

            // Per-currency sums across BOTH legs — a payslip can carry the
            // same code in either leg, so columns alone can't define the
            // row's currency.
            $byCurrency = [];
            foreach ($payslips as $p) {
                if ($p->currency_code) {
                    $slot = $byCurrency[$p->currency_code] ??= ['basic' => 0.0, 'allowances' => 0.0, 'deductions' => 0.0, 'net' => 0.0];
                    $slot['basic'] += (float) $p->basic_salary;
                    $slot['allowances'] += (float) $p->total_allowances;
                    $slot['deductions'] += (float) $p->total_deductions + (float) $p->tax_amount;
                    $slot['net'] += (float) $p->net_pay;
                    $byCurrency[$p->currency_code] = $slot;
                }
                if ($p->currency_code_2) {
                    $slot = $byCurrency[$p->currency_code_2] ??= ['basic' => 0.0, 'allowances' => 0.0, 'deductions' => 0.0, 'net' => 0.0];
                    $slot['basic'] += (float) $p->basic_salary_2;
                    $slot['allowances'] += (float) $p->total_allowances_2;
                    $slot['deductions'] += (float) $p->total_deductions_2 + (float) $p->tax_amount_2;
                    $slot['net'] += (float) $p->net_pay_2;
                    $byCurrency[$p->currency_code_2] = $slot;
                }
            }

            // The employee's configured salary leg order leads; any other
            // codes seen on payslips follow by net size.
            $codes = array_keys($byCurrency);
            usort($codes, function ($a, $b) use ($emp, $byCurrency) {
                if ($a === $emp->currency_1) return -1;
                if ($b === $emp->currency_1) return 1;
                if ($a === $emp->currency_2) return -1;
                if ($b === $emp->currency_2) return 1;
                return $byCurrency[$b]['net'] <=> $byCurrency[$a]['net'];
            });
            $c1Code = $codes[0] ?? null;
            $c2Code = $codes[1] ?? null;
            $r1 = $c1Code ? $byCurrency[$c1Code] : ['basic' => 0, 'allowances' => 0, 'deductions' => 0, 'net' => 0];
            $r2 = $c2Code ? $byCurrency[$c2Code] : ['basic' => 0, 'allowances' => 0, 'deductions' => 0, 'net' => 0];

            return [
                'id' => $emp->id,
                'employee_number' => $emp->employee_number,
                'name' => trim($emp->first_name . ' ' . $emp->last_name),
                'position' => $emp->job_title ?? '—',
                'department' => $emp->department?->name ?? 'Unassigned',
                'currency1' => $c1Code,
                'currency2' => $c2Code,
                'basic_salary' => $r1['basic'],
                'allowances' => $r1['allowances'],
                'deductions' => $r1['deductions'],
                'net_pay' => $r1['net'],
                'basic_salary_2' => $r2['basic'],
                'allowances_2' => $r2['allowances'],
                'deductions_2' => $r2['deductions'],
                'net_pay_2' => $r2['net'],
                'payslip_count' => $payslips->count(),
                'payroll_periods' => $periods ?: '—',
            ];
        };

        if ($response = $this->exportTable($request, clone $query, 'payslip_employee_details', [
            ['key' => 'name', 'label' => __('Employee'), 'accessor' => fn ($row) => trim($row->first_name . ' ' . $row->last_name)],
            ['key' => 'employee_number', 'label' => __('Employee ID'), 'accessor' => fn ($row) => $row->employee_number],
            ['key' => 'position', 'label' => __('Position'), 'accessor' => fn ($row) => $row->job_title],
            ['key' => 'department', 'label' => __('Department'), 'accessor' => fn ($row) => $row->department?->name],
        ])) {
            return $response;
        }

        $employees = $query->paginate(TableParams::perPage($request, 25));
        $payslips = $employeePayslips($employees->getCollection()->pluck('id'));
        $employees->getCollection()->transform(fn ($emp) => $mapEmployee($emp, $payslips->get($emp->id, collect())));

        // Totals ride as a paginator sibling — useServerTable surfaces them
        // via `extra` for the grand-total banner.
        $payload = $employees->toArray();
        $payload['totals'] = $totals;

        return response()->json($payload);
    }

    public function topEarners(Request $request): JsonResponse
    {
        $companyId = BranchScope::applyContext($request);
        $currency1 = Company::find($companyId)?->default_currency_code ?: 'USD';
        $currency2 = $this->secondCurrency(Payslip::whereIn('payslips.status', ['paid', 'approved']), $currency1);

        // Top employees per currency, summed across whichever leg carries
        // that code — payslip_count counts only payslips holding the code.
        $topFor = function (string $currency) {
            return Payslip::query()
                ->join('employees', 'payslips.employee_id', '=', 'employees.id')
                ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
                ->whereIn('payslips.status', ['paid', 'approved'])
                ->selectRaw('
                    employees.id, employees.first_name, employees.last_name, employees.employee_number,
                    employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                    SUM(CASE WHEN payslips.currency_code = ? THEN payslips.net_pay WHEN payslips.currency_code_2 = ? THEN payslips.net_pay_2 ELSE 0 END) as net_pay,
                    SUM(CASE WHEN payslips.currency_code = ? THEN payslips.basic_salary WHEN payslips.currency_code_2 = ? THEN payslips.basic_salary_2 ELSE 0 END) as basic_salary,
                    SUM(CASE WHEN payslips.currency_code = ? OR payslips.currency_code_2 = ? THEN 1 ELSE 0 END) as payslip_count
                ', array_fill(0, 6, $currency))
                ->groupBy(
                    'employees.id', 'employees.first_name', 'employees.last_name',
                    'employees.employee_number', 'employees.job_title', 'departments.name'
                )
                ->havingRaw('net_pay > 0')
                ->orderByDesc('net_pay')
                ->limit(10)
                ->get()
                ->map(fn ($row) => [
                    'id' => $row->id,
                    'name' => trim($row->first_name . ' ' . $row->last_name),
                    'employee_number' => $row->employee_number,
                    'department' => $row->department,
                    'position' => $row->job_title ?? '—',
                    'net_pay' => (float) $row->net_pay,
                    'basic_salary' => (float) $row->basic_salary,
                    'payslip_count' => (int) $row->payslip_count,
                ]);
        };

        return response()->json([
            'data' => [
                'currency1' => $currency1,
                'currency2' => $currency2,
                'top_c1' => $topFor($currency1),
                'top_c2' => $currency2 ? $topFor($currency2) : [],
            ],
        ]);
    }
}
