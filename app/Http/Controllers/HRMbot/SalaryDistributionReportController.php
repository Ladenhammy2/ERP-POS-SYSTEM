<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Payslip;
use App\Support\TableParams;

class SalaryDistributionReportController extends Controller
{
    use SortsTable, ExportsTable;

    public function summary(): JsonResponse
    {
        $cid = session('current_company_id');

        $employees = Employee::where('company_id', $cid)->where('status', 'active')->get();
        $totalEmployees = $employees->count();

        // Group by currency_1
        $byCurrency1 = $employees->where('salary_1', '>', 0)->groupBy('currency_1');
        $currencies1 = [];
        foreach ($byCurrency1 as $curr => $emps) {
            $salaries = $emps->pluck('salary_1');
            $currencies1[] = [
                'currency' => $curr ?? '—',
                'employee_count' => $salaries->count(),
                'total_payroll' => (float) $salaries->sum(),
                'avg_salary' => round((float) ($salaries->sum() / $salaries->count()), 2),
                'min_salary' => (float) $salaries->min(),
                'max_salary' => (float) $salaries->max(),
            ];
        }

        // Group by currency_2
        $byCurrency2 = $employees->where('salary_2', '>', 0)->groupBy('currency_2');
        $currencies2 = [];
        foreach ($byCurrency2 as $curr => $emps) {
            $salaries = $emps->pluck('salary_2');
            $currencies2[] = [
                'currency' => $curr ?? '—',
                'employee_count' => $salaries->count(),
                'total_payroll' => (float) $salaries->sum(),
                'avg_salary' => round((float) ($salaries->sum() / $salaries->count()), 2),
                'min_salary' => (float) $salaries->min(),
                'max_salary' => (float) $salaries->max(),
            ];
        }

        return response()->json(['data' => [
            'total_employees' => $totalEmployees,
            'currencies_1' => $currencies1,
            'currencies_2' => $currencies2,
        ]]);
    }

    public function charts(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        $currList = Employee::where('company_id', $cid)
            ->where('status', 'active')
            ->where('salary_1', '>', 0)
            ->pluck('currency_1')
            ->unique()
            ->filter()
            ->values();

        $colors = ['#6366f1', '#22c55e', '#f59e0b', '#ef4444', '#a855f7', '#06b6d4'];

        // Average salary by department per currency
        $avgDeptSeries = [];
        $deptLabels = [];
        foreach ($currList as $idx => $curr) {
            $rows = Employee::where('employees.company_id', $cid)
                ->where('employees.status', 'active')
                ->where('employees.currency_1', $curr)
                ->where('employees.salary_1', '>', 0)
                ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
                ->selectRaw('COALESCE(departments.name, "Unassigned") as dept, AVG(employees.salary_1) as avg_salary')
                ->groupBy('dept')
                ->get();
            if ($idx === 0) $deptLabels = $rows->pluck('dept')->values()->toArray();
            $avgDeptSeries[] = [
                'name' => $curr,
                'color' => $colors[$idx % count($colors)],
                'data' => $rows->pluck('avg_salary')->map(fn ($v) => round((float) $v, 2))->values()->toArray(),
            ];
        }

        // Salary range distribution per currency
        $ranges = [
            '0 - 1K' => [0, 1000],
            '1K - 3K' => [1000, 3000],
            '3K - 5K' => [3000, 5000],
            '5K - 10K' => [5000, 10000],
            '10K - 20K' => [10000, 20000],
            '20K+' => [20000, 999999999],
        ];
        $rangeLabels = array_keys($ranges);
        $rangeSeries = [];
        foreach ($currList as $idx => $curr) {
            $data = [];
            foreach ($ranges as $label => [$min, $max]) {
                $count = Employee::where('company_id', $cid)
                    ->where('status', 'active')
                    ->where('currency_1', $curr)
                    ->where('salary_1', '>=', $min)
                    ->where('salary_1', '<', $max)
                    ->count();
                $data[] = $count;
            }
            $rangeSeries[] = [
                'name' => $curr,
                'color' => $colors[$idx % count($colors)],
                'data' => $data,
            ];
        }

        // Payroll distribution by department per currency
        $deptPayrollPies = [];
        foreach ($currList as $curr) {
            $rows = Employee::where('employees.company_id', $cid)
                ->where('employees.status', 'active')
                ->where('employees.currency_1', $curr)
                ->where('employees.salary_1', '>', 0)
                ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
                ->selectRaw('COALESCE(departments.name, "Unassigned") as dept, SUM(employees.salary_1) as total')
                ->groupBy('dept')
                ->get();
            $deptPayrollPies[$curr] = $rows->map(fn ($r) => ['label' => $r->dept, 'value' => (float) $r->total])->values()->toArray();
        }

        // Employment type distribution (headcount - currency agnostic)
        $empTypes = Employee::where('company_id', $cid)
            ->where('status', 'active')
            ->selectRaw('employment_type, COUNT(*) as cnt')
            ->groupBy('employment_type')
            ->get();
        $empTypePie = $empTypes->map(fn ($r) => ['label' => $r->employment_type ?? 'Unknown', 'value' => (int) $r->cnt])->values();

        // Gender distribution (headcount - currency agnostic)
        $genders = Employee::where('company_id', $cid)
            ->where('status', 'active')
            ->selectRaw('gender, COUNT(*) as cnt')
            ->groupBy('gender')
            ->get();
        $genderPie = $genders->map(fn ($r) => ['label' => ucfirst($r->gender ?? 'Unknown'), 'value' => (int) $r->cnt])->values();

        // Monthly payroll trend from payslips per currency — paid/approved
        // only, matching the payslip report's base filter.
        $monthExpr = DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%m', payslips.pay_date) AS INTEGER)"
            : 'MONTH(payslips.pay_date)';
        $monthlyData = Payslip::query()
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->where('employees.company_id', $cid)
            ->whereYear('payslips.pay_date', $year)
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->selectRaw("{$monthExpr} as month, payslips.currency_code, SUM(payslips.gross_pay) as gross, SUM(payslips.net_pay) as net")
            ->groupBy('month', 'payslips.currency_code')
            ->get();

        $payslipCurrencies = $monthlyData->pluck('currency_code')->unique()->filter()->values();
        $monthlySeries = [];
        foreach ($payslipCurrencies as $idx => $curr) {
            $currData = $monthlyData->where('currency_code', $curr);
            $monthlySeries[] = [
                'name' => "Gross ($curr)",
                'color' => $colors[$idx % count($colors)],
                'data' => array_map(fn ($i) => [
                    'label' => date('M', mktime(0, 0, 0, $i, 1)),
                    'value' => (float) ($currData->where('month', $i)->first()?->gross ?? 0),
                ], range(1, 12)),
            ];
            $monthlySeries[] = [
                'name' => "Net ($curr)",
                'color' => $colors[($idx + 3) % count($colors)],
                'data' => array_map(fn ($i) => [
                    'label' => date('M', mktime(0, 0, 0, $i, 1)),
                    'value' => (float) ($currData->where('month', $i)->first()?->net ?? 0),
                ], range(1, 12)),
            ];
        }

        return response()->json(['data' => [
            'currencies' => $currList,
            'avg_dept_labels' => $deptLabels,
            'avg_dept_series' => $avgDeptSeries,
            'range_labels' => $rangeLabels,
            'range_series' => $rangeSeries,
            'dept_payroll_pies' => $deptPayrollPies,
            'emp_type_pie' => $empTypePie,
            'gender_pie' => $genderPie,
            'monthly' => $monthlySeries,
        ]]);
    }

    public function byDepartment(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = Employee::where('employees.company_id', $cid)
            ->where('employees.status', 'active')
            ->where('employees.salary_1', '>', 0)
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->selectRaw('
                COALESCE(departments.name, "Unassigned") as department,
                employees.currency_1 as currency,
                COUNT(*) as employee_count,
                MIN(employees.salary_1) as min_salary,
                MAX(employees.salary_1) as max_salary,
                AVG(employees.salary_1) as avg_salary,
                SUM(employees.salary_1) as total_payroll
            ')
            ->groupBy('department', 'currency')
            ->orderBy('department')
            ->orderBy('currency')
            ->get()
            ->map(fn ($r) => [
                'department' => $r->department,
                'currency' => $r->currency ?? '—',
                'employee_count' => (int) $r->employee_count,
                'min_salary' => (float) $r->min_salary,
                'max_salary' => (float) $r->max_salary,
                'avg_salary' => round((float) $r->avg_salary, 2),
                'total_payroll' => (float) $r->total_payroll,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function byJobTitle(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = Employee::where('company_id', $cid)
            ->where('status', 'active')
            ->where('salary_1', '>', 0)
            ->selectRaw('
                COALESCE(job_title, "Unspecified") as job_title,
                currency_1 as currency,
                COUNT(*) as employee_count,
                MIN(salary_1) as min_salary,
                MAX(salary_1) as max_salary,
                AVG(salary_1) as avg_salary,
                SUM(salary_1) as total_payroll
            ')
            ->groupBy('job_title', 'currency')
            ->orderByDesc('total_payroll')
            ->get()
            ->map(fn ($r) => [
                'job_title' => $r->job_title,
                'currency' => $r->currency ?? '—',
                'employee_count' => (int) $r->employee_count,
                'min_salary' => (float) $r->min_salary,
                'max_salary' => (float) $r->max_salary,
                'avg_salary' => round((float) $r->avg_salary, 2),
                'total_payroll' => (float) $r->total_payroll,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function byEmploymentType(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = Employee::where('company_id', $cid)
            ->where('status', 'active')
            ->where('salary_1', '>', 0)
            ->selectRaw('
                COALESCE(employment_type, "Unknown") as employment_type,
                currency_1 as currency,
                COUNT(*) as employee_count,
                MIN(salary_1) as min_salary,
                MAX(salary_1) as max_salary,
                AVG(salary_1) as avg_salary,
                SUM(salary_1) as total_payroll
            ')
            ->groupBy('employment_type', 'currency')
            ->orderByDesc('total_payroll')
            ->get()
            ->map(fn ($r) => [
                'employment_type' => $r->employment_type,
                'currency' => $r->currency ?? '—',
                'employee_count' => (int) $r->employee_count,
                'min_salary' => (float) $r->min_salary,
                'max_salary' => (float) $r->max_salary,
                'avg_salary' => round((float) $r->avg_salary, 2),
                'total_payroll' => (float) $r->total_payroll,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function allEmployees(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $cid = session('current_company_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = Employee::where('employees.company_id', $cid)
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('employees.date_of_hire', [$startDate, $endDate]))
            ->select(
                'employees.id', 'employees.first_name', 'employees.last_name',
                'employees.employee_number', 'employees.job_title', 'employees.employment_type',
                'employees.salary_1', 'employees.currency_1', 'employees.salary_2', 'employees.currency_2',
                'employees.gender', 'employees.status', 'employees.date_of_hire',
                'departments.name as department'
            );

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

        $this->applySort($query, $request, [
            'employee_name' => 'employees.last_name',
            'department' => 'departments.name',
            'job_title' => 'employees.job_title',
            'employment_type' => 'employees.employment_type',
            'salary_1' => 'employees.salary_1',
            'currency_1' => 'employees.currency_1',
            'salary_2' => 'employees.salary_2',
            'currency_2' => 'employees.currency_2',
            'gender' => 'employees.gender',
            'status' => 'employees.status',
            'date_of_hire' => 'employees.date_of_hire',
        ], 'employees.salary_1', 'desc');

        $mapRow = fn ($r) => [
            'id' => $r->id,
            'employee_name' => trim($r->first_name . ' ' . $r->last_name),
            'employee_number' => $r->employee_number,
            'department' => $r->department ?? 'Unassigned',
            'job_title' => $r->job_title ?? '—',
            'employment_type' => $r->employment_type ?? '—',
            'salary_1' => (float) $r->salary_1,
            'currency_1' => $r->currency_1 ?? '—',
            'salary_2' => (float) ($r->salary_2 ?? 0),
            'currency_2' => $r->currency_2 ?? '—',
            'gender' => ucfirst($r->gender ?? '—'),
            'status' => $r->status,
            'date_of_hire' => $r->date_of_hire ? \Carbon\Carbon::parse($r->date_of_hire)->format('Y-m-d') : null,
        ];

        if ($response = $this->exportTable($request, clone $query, 'employee_salaries', [
            ['key' => 'employee_name', 'label' => __('Employee'), 'accessor' => fn ($row) => $mapRow($row)['employee_name']],
            ['key' => 'department', 'label' => __('Department'), 'accessor' => fn ($row) => $mapRow($row)['department']],
            ['key' => 'job_title', 'label' => __('Job Title'), 'accessor' => fn ($row) => $mapRow($row)['job_title']],
            ['key' => 'employment_type', 'label' => __('Type'), 'accessor' => fn ($row) => $mapRow($row)['employment_type']],
            ['key' => 'salary_1', 'label' => __('Salary'), 'accessor' => fn ($row) => $mapRow($row)['salary_1']],
            ['key' => 'currency_1', 'label' => __('Currency'), 'accessor' => fn ($row) => $mapRow($row)['currency_1']],
            ['key' => 'date_of_hire', 'label' => __('Hired'), 'accessor' => fn ($row) => $mapRow($row)['date_of_hire']],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $mapRow($row)['status']],
        ])) {
            return $response;
        }

        $rows = $query->paginate(TableParams::perPage($request, 25));
        $rows->getCollection()->transform($mapRow);

        return response()->json($rows);
    }

    public function topEarners(): JsonResponse
    {
        $cid = session('current_company_id');
        $startDate = request()->query('start_date');
        $endDate = request()->query('end_date');

        $currList = Employee::where('company_id', $cid)
            ->where('status', 'active')
            ->where('salary_1', '>', 0)
            ->pluck('currency_1')
            ->unique()
            ->filter()
            ->values();

        $allRows = collect();

        foreach ($currList as $curr) {
            $rows = Employee::where('employees.company_id', $cid)
                ->where('employees.status', 'active')
                ->where('employees.currency_1', $curr)
                ->where('employees.salary_1', '>', 0)
                ->when($startDate && $endDate, fn ($q) => $q->whereBetween('employees.date_of_hire', [$startDate, $endDate]))
                ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
                ->leftJoin('employee_allowance', function ($join) {
                    $join->on('employees.id', '=', 'employee_allowance.employee_id')
                        ->where(function ($q) {
                            $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
                        });
                })
                ->leftJoin('allowances', 'allowances.id', '=', 'employee_allowance.allowance_id')
                ->selectRaw('
                    employees.id, employees.first_name, employees.last_name, employees.employee_number,
                    employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                    employees.salary_1,
                    COALESCE(SUM(CASE WHEN COALESCE(employee_allowance.currency_code, allowances.currency_code) = ? THEN employee_allowance.amount ELSE 0 END), 0) as total_allowances,
                    employees.salary_1 + COALESCE(SUM(CASE WHEN COALESCE(employee_allowance.currency_code, allowances.currency_code) = ? THEN employee_allowance.amount ELSE 0 END), 0) as total_compensation
                ', [$curr, $curr])
                ->groupBy('employees.id', 'employees.first_name', 'employees.last_name', 'employees.employee_number', 'employees.job_title', 'departments.name', 'employees.salary_1')
                ->orderByDesc('total_compensation')
                ->limit(10)
                ->get()
                ->values()
                // Rank is per currency — a global rank across currencies
                // would compare raw numbers (10,000 KES vs 500 USD).
                ->map(fn ($r, $i) => [
                    'id' => $r->id,
                    'rank' => $i + 1,
                    'name' => $r->first_name . ' ' . $r->last_name,
                    'employee_number' => $r->employee_number,
                    'position' => $r->job_title ?? '—',
                    'department' => $r->department,
                    'base_salary' => (float) $r->salary_1,
                    'currency' => $curr,
                    'total_allowances' => (float) $r->total_allowances,
                    'total_compensation' => (float) $r->total_compensation,
                ]);
            $allRows = $allRows->merge($rows);
        }

        return response()->json(['data' => $allRows->values()]);
    }
}
