<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\Request;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class PayslipReportController extends Controller
{
    use SortsTable, ExportsTable;

    public function summary(): JsonResponse
    {
        $base = Payslip::whereIn('status', ['paid', 'approved']);
        $c1Row = (clone $base)->whereNotNull('currency_code')
            ->selectRaw('currency_code, SUM(net_pay) as net_pay, SUM(total_allowances) as allowances, SUM(total_deductions) as deductions, SUM(basic_salary) as basic_salary')
            ->groupBy('currency_code')->orderByDesc('net_pay')->first();
        $c2Row = (clone $base)->whereNotNull('currency_code_2')->where('currency_code_2', '!=', '')
            ->selectRaw('currency_code_2, SUM(net_pay_2) as net_pay, SUM(total_allowances_2) as allowances, SUM(total_deductions_2) as deductions, SUM(basic_salary_2) as basic_salary')
            ->groupBy('currency_code_2')->orderByDesc('net_pay')->first();

        return response()->json([
            'data' => [
                'currency1' => $c1Row?->currency_code,
                'currency2' => $c2Row?->currency_code_2,
                'employees_processed' => (int) (clone $base)->distinct('employee_id')->count('employee_id'),
                'payslip_count' => (clone $base)->count(),
                'c1' => $c1Row ? [
                    'net_pay' => (float) $c1Row->net_pay,
                    'allowances' => (float) $c1Row->allowances,
                    'deductions' => (float) $c1Row->deductions,
                    'basic_salary' => (float) $c1Row->basic_salary,
                ] : ['net_pay' => 0, 'allowances' => 0, 'deductions' => 0, 'basic_salary' => 0],
                'c2' => $c2Row ? [
                    'net_pay' => (float) $c2Row->net_pay,
                    'allowances' => (float) $c2Row->allowances,
                    'deductions' => (float) $c2Row->deductions,
                    'basic_salary' => (float) $c2Row->basic_salary,
                ] : null,
            ],
        ]);
    }

    public function charts(): JsonResponse
    {
        $year = now()->year;

        // Dominant currency by net pay within the year — same pick rule
        // as summary() so chart and KPI currency labels agree.
        $currency1 = Payslip::whereYear('pay_date', $year)
            ->whereIn('status', ['paid', 'approved'])
            ->whereNotNull('currency_code')
            ->selectRaw('currency_code, SUM(net_pay) as net')
            ->groupBy('currency_code')->orderByDesc('net')
            ->first()?->currency_code;
        $currency2 = Payslip::whereYear('pay_date', $year)
            ->whereIn('status', ['paid', 'approved'])
            ->whereNotNull('currency_code_2')
            ->where('currency_code_2', '!=', '')
            ->selectRaw('currency_code_2, SUM(net_pay_2) as net')
            ->groupBy('currency_code_2')->orderByDesc('net')
            ->first()?->currency_code_2;

        $months = [
            1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
            5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
            9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec',
        ];

        $monthExpr = DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%m', pay_date) AS INTEGER)"
            : 'MONTH(pay_date)';

        $monthlyRows = function ($currencyField, $currency) use ($year, $monthExpr) {
            if (!$currency) return collect();
            return Payslip::whereYear('pay_date', $year)
                ->whereIn('status', ['paid', 'approved'])
                ->where($currencyField, $currency)
                ->selectRaw("{$monthExpr} as month, SUM(basic_salary) as basic, SUM(basic_salary_2) as basic_2, SUM(total_allowances) as allowances, SUM(total_allowances_2) as allowances_2, SUM(total_deductions) as deductions, SUM(total_deductions_2) as deductions_2, SUM(net_pay) as net, SUM(net_pay_2) as net_2")
                ->groupBy('month')
                ->get()
                ->keyBy('month');
        };
        $monthlyC1 = $monthlyRows('currency_code', $currency1);
        $monthlyC2 = $monthlyRows('currency_code_2', $currency2);

        $buildSeries = function ($field, $color, $name, $monthly) use ($months) {
            $data = [];
            foreach ($months as $num => $label) {
                $data[] = [
                    'label' => $label,
                    'value' => (float) ($monthly->get($num)?->{$field} ?? 0),
                ];
            }
            return ['name' => $name, 'color' => $color, 'data' => $data];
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

        $barC2 = null;
        if ($currency2) {
            $barC2 = [
                $buildBarSeries('allowances_2', '#22c55e', 'Allowances (2)', $monthlyC2),
                $buildBarSeries('deductions_2', '#ef4444', 'Deductions (2)', $monthlyC2),
            ];
        }

        $lineC1 = [
            $buildSeries('basic', '#6366f1', 'Basic Salary', $monthlyC1),
            $buildSeries('allowances', '#22c55e', 'Allowances', $monthlyC1),
            $buildSeries('deductions', '#ef4444', 'Deductions', $monthlyC1),
            $buildSeries('net', '#00b4a0', 'Net Pay', $monthlyC1),
        ];

        $lineC2 = null;
        if ($currency2) {
            $lineC2 = [
                $buildSeries('basic_2', '#6366f1', 'Basic Salary (2)', $monthlyC2),
                $buildSeries('allowances_2', '#22c55e', 'Allowances (2)', $monthlyC2),
                $buildSeries('deductions_2', '#ef4444', 'Deductions (2)', $monthlyC2),
                $buildSeries('net_2', '#00b4a0', 'Net Pay (2)', $monthlyC2),
            ];
        }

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

    public function departmentCost(): JsonResponse
    {
        $base = Payslip::query()
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->whereIn('payslips.status', ['paid', 'approved']);

        // Dominant currency by net pay — same pick rule as summary().
        $currency1 = (clone $base)->whereNotNull('payslips.currency_code')
            ->selectRaw('payslips.currency_code, SUM(payslips.net_pay) as net')
            ->groupBy('payslips.currency_code')->orderByDesc('net')
            ->first()?->currency_code;
        $currency2 = (clone $base)->whereNotNull('payslips.currency_code_2')
            ->where('payslips.currency_code_2', '!=', '')
            ->selectRaw('payslips.currency_code_2, SUM(payslips.net_pay_2) as net')
            ->groupBy('payslips.currency_code_2')->orderByDesc('net')
            ->first()?->currency_code_2;

        $departmentRows = function ($currencyField, $currency) use ($base) {
            if (!$currency) return collect();
            return (clone $base)
                ->where("payslips.$currencyField", $currency)
                ->selectRaw('
                    COALESCE(departments.name, "Unassigned") as department,
                    SUM(payslips.basic_salary) as basic,
                    SUM(payslips.basic_salary_2) as basic_2,
                    SUM(payslips.total_allowances) as allowances,
                    SUM(payslips.total_allowances_2) as allowances_2,
                    SUM(payslips.total_deductions) as deductions,
                    SUM(payslips.total_deductions_2) as deductions_2,
                    SUM(payslips.net_pay) as net,
                    SUM(payslips.net_pay_2) as net_2
                ')
                ->groupBy('department')
                ->get()
                ->keyBy('department');
        };

        $c1Rows = $departmentRows('currency_code', $currency1);
        $c2Rows = $departmentRows('currency_code_2', $currency2);
        $labels = $c1Rows->keys()->merge($c2Rows->keys())->unique()->values();

        $buildSeries = function ($field, $color, $name, $rows) use ($labels) {
            return [
                'name' => $name,
                'color' => $color,
                'data' => $labels->map(fn ($label) => (float) ($rows->get($label)?->{$field} ?? 0))->values(),
            ];
        };

        $deptC1 = [
            $buildSeries('basic', '#6366f1', 'Basic Salary', $c1Rows),
            $buildSeries('allowances', '#22c55e', 'Allowances', $c1Rows),
            $buildSeries('deductions', '#ef4444', 'Deductions', $c1Rows),
            $buildSeries('net', '#00b4a0', 'Net Pay', $c1Rows),
        ];

        $deptC2 = $currency2 ? [
            $buildSeries('basic_2', '#6366f1', 'Basic Salary', $c2Rows),
            $buildSeries('allowances_2', '#22c55e', 'Allowances', $c2Rows),
            $buildSeries('deductions_2', '#ef4444', 'Deductions', $c2Rows),
            $buildSeries('net_2', '#00b4a0', 'Net Pay', $c2Rows),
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

        $query = Employee::query()
            ->select('employees.*')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->with('department:id,name')
            ->whereHas('payslips', function ($q) use ($startDate, $endDate) {
                $q->whereIn('status', ['paid', 'approved']);
                if ($startDate && $endDate) {
                    $q->whereBetween('pay_date', [$startDate, $endDate]);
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
        $employeeIds = (clone $query)->select('employees.id');
        $totalsQuery = fn ($currCol, $cols) => Payslip::query()
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('payslips.pay_date', [$startDate, $endDate]))
            ->whereNotNull("payslips.$currCol")->where("payslips.$currCol", '!=', '')
            ->whereIn('payslips.employee_id', $employeeIds)
            ->selectRaw("payslips.$currCol as currency, SUM(payslips.{$cols[0]}) as basic, SUM(payslips.{$cols[1]}) as allowances, SUM(payslips.{$cols[2]}) as deductions, SUM(payslips.{$cols[3]}) as net")
            ->groupBy("payslips.$currCol")
            ->orderByDesc('net')
            ->get();

        $totals = [
            'c1' => $totalsQuery('currency_code', ['basic_salary', 'total_allowances', 'total_deductions', 'net_pay'])
                ->map(fn ($r) => ['currency' => $r->currency, 'basic' => (float) $r->basic, 'allowances' => (float) $r->allowances, 'deductions' => (float) $r->deductions, 'net' => (float) $r->net])->values(),
            'c2' => $totalsQuery('currency_code_2', ['basic_salary_2', 'total_allowances_2', 'total_deductions_2', 'net_pay_2'])
                ->map(fn ($r) => ['currency' => $r->currency, 'basic' => (float) $r->basic, 'allowances' => (float) $r->allowances, 'deductions' => (float) $r->deductions, 'net' => (float) $r->net])->values(),
        ];

        $this->applySort($query, $request, [
            'name' => 'employees.last_name',
            'employee_number' => 'employees.employee_number',
            'position' => 'employees.job_title',
            'department' => 'departments.name',
        ], 'employees.last_name', 'asc');

        $employeePayslips = function ($employeeIds) use ($startDate, $endDate) {
            return Payslip::query()
                ->with('payrollPeriod:id,name')
                ->whereIn('employee_id', $employeeIds)
                ->whereIn('status', ['paid', 'approved'])
                ->when($startDate && $endDate, fn ($q) => $q->whereBetween('pay_date', [$startDate, $endDate]))
                ->get()
                ->groupBy('employee_id');
        };

        $mapEmployee = function ($emp, $payslips) {
            $periods = $payslips->map(fn ($p) => $p->payrollPeriod?->name)->filter()->unique()->implode(', ');

            return [
                'id' => $emp->id,
                'employee_number' => $emp->employee_number,
                'name' => trim($emp->first_name . ' ' . $emp->last_name),
                'position' => $emp->job_title ?? '—',
                'department' => $emp->department?->name ?? 'Unassigned',
                'currency1' => $payslips->firstWhere('currency_code', '!=', null)?->currency_code,
                'currency2' => $payslips->firstWhere(fn ($p) => $p->currency_code_2 && $p->currency_code_2 !== '')?->currency_code_2,
                'basic_salary' => (float) $payslips->sum('basic_salary'),
                'allowances' => (float) $payslips->sum('total_allowances'),
                'deductions' => (float) $payslips->sum('total_deductions'),
                'net_pay' => (float) $payslips->sum('net_pay'),
                'basic_salary_2' => (float) $payslips->sum('basic_salary_2'),
                'allowances_2' => (float) $payslips->sum('total_allowances_2'),
                'deductions_2' => (float) $payslips->sum('total_deductions_2'),
                'net_pay_2' => (float) $payslips->sum('net_pay_2'),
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

    public function topEarners(): JsonResponse
    {
        $base = Payslip::query()
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->groupBy(
                'employees.id', 'employees.first_name', 'employees.last_name',
                'employees.employee_number', 'employees.job_title', 'departments.name',
                'payslips.currency_code', 'payslips.currency_code_2'
            );

        $topC1 = (clone $base)
            ->whereNotNull('payslips.currency_code')
            ->selectRaw('
                employees.id, employees.first_name, employees.last_name, employees.employee_number,
                employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                payslips.currency_code as currency1,
                SUM(payslips.net_pay) as net_pay,
                SUM(payslips.basic_salary) as basic_salary,
                COUNT(*) as payslip_count
            ')
            ->orderByDesc('net_pay')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'name' => trim($row->first_name . ' ' . $row->last_name),
                'employee_number' => $row->employee_number,
                'department' => $row->department,
                'position' => $row->job_title ?? '—',
                'currency1' => $row->currency1,
                'net_pay' => (float) $row->net_pay,
                'basic_salary' => (float) $row->basic_salary,
                'payslip_count' => (int) $row->payslip_count,
            ]);

        $topC2 = (clone $base)
            ->whereNotNull('payslips.currency_code_2')
            ->where('payslips.currency_code_2', '!=', '')
            ->selectRaw('
                employees.id, employees.first_name, employees.last_name, employees.employee_number,
                employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                payslips.currency_code_2 as currency2,
                SUM(payslips.net_pay_2) as net_pay_2,
                SUM(payslips.basic_salary_2) as basic_salary_2,
                COUNT(*) as payslip_count
            ')
            ->orderByDesc('net_pay_2')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'name' => trim($row->first_name . ' ' . $row->last_name),
                'employee_number' => $row->employee_number,
                'department' => $row->department,
                'position' => $row->job_title ?? '—',
                'currency2' => $row->currency2,
                'net_pay_2' => (float) $row->net_pay_2,
                'basic_salary_2' => (float) $row->basic_salary_2,
                'payslip_count' => (int) $row->payslip_count,
            ]);

        return response()->json([
            'data' => [
                'currency1' => $topC1->first()['currency1'] ?? null,
                'currency2' => $topC2->first()['currency2'] ?? null,
                'top_c1' => $topC1,
                'top_c2' => $topC2,
            ],
        ]);
    }
}
