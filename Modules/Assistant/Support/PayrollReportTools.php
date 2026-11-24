<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Payroll report tabs — the Payslip Report and Salary Distribution
 * report pages, replayed through the same controller endpoints the UI
 * calls, so filters, currency handling and totals are identical.
 *
 * English-only output: amounts always carry their currency ("12,345.00
 * USD"), the two pay currencies are described as primary/secondary,
 * employment types read as words, and no column names or status codes
 * reach the user.
 */
trait PayrollReportTools
{
    private const EMPLOYMENT_TYPES = [
        'full_time' => 'full-time', 'part_time' => 'part-time',
        'contract' => 'contract', 'intern' => 'intern',
    ];

    private const PAYROLL_REPORT_TOOLS = [
        // ── Payslip report tab ─────────────────────────────────────────
        'payslip_report_summary' => [
            'description' => 'The Payslip Report headliners — payslips processed, employees paid, and the total basic, allowances, deductions and net pay per currency, plus the month-by-month trend for this year and the cost per department. Counts paid and approved payslips only.',
            'parameters' => [],
            'permission' => 'reports.payslips',
            'module' => 'HRM',
            'handler' => 't_payslip_report_summary',
        ],
        'payslip_report_employees' => [
            'description' => 'The Payslip Report employee grid — per-employee totals across their paid/approved payslips (basic, allowances, deductions, net, payslip count, periods covered) with a grand-total line. Search by name, number, title or department; narrow by pay-date range.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Name, employee number, job title or department'],
                'from' => ['type' => 'string', 'description' => 'Pay date on/after Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'Pay date on/before Y-m-d'],
            ],
            'permission' => 'reports.payslips',
            'module' => 'HRM',
            'handler' => 't_payslip_report_employees',
        ],
        'payslip_report_top_earners' => [
            'description' => 'The Payslip Report top-earners card — the ten highest net-pay earners per currency across their paid/approved payslips, with basic pay and payslip counts.',
            'parameters' => [],
            'permission' => 'reports.payslips',
            'module' => 'HRM',
            'handler' => 't_payslip_report_top_earners',
        ],

        // ── Salary distribution tab ────────────────────────────────────
        'salary_distribution_summary' => [
            'description' => 'The Salary Distribution headliners — active headcount, per-currency payroll totals with average/min/max salary, the salary-range spread, payroll share per department, the employment-type and gender mix, and this year\'s monthly gross/net payroll trend.',
            'parameters' => [],
            'permission' => 'reports.salary_distribution',
            'module' => 'HRM',
            'handler' => 't_salary_distribution_summary',
        ],
        'salary_distribution_breakdown' => [
            'description' => 'Salary distribution sliced one way — department, job title or employment type. Each row shows headcount, lowest, average and highest salary and the total payroll for that slice, per currency. Answers "average salary by department", "how much does each job title cost", "full-time vs contract pay".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'department | job title | employment type'],
            ],
            'permission' => 'reports.salary_distribution',
            'module' => 'HRM',
            'handler' => 't_salary_distribution_breakdown',
        ],
        'salary_distribution_employees' => [
            'description' => 'The salary-distribution employee grid — each employee\'s base salary and second-currency salary, department, job title, employment type and hire date. Search by name, number, title or department; narrow by hire-date range.',
            'parameters' => [
                'search' => ['type' => 'string'],
                'hired_from' => ['type' => 'string', 'description' => 'Hired on/after Y-m-d'],
                'hired_to' => ['type' => 'string', 'description' => 'Hired on/before Y-m-d'],
            ],
            'permission' => 'reports.salary_distribution',
            'module' => 'HRM',
            'handler' => 't_salary_distribution_employees',
        ],
        'salary_distribution_top_earners' => [
            'description' => 'The salary-distribution top-earners card — the ten highest total-compensation earners per currency (base salary plus current allowances), ranked within each currency.',
            'parameters' => [
                'hired_from' => ['type' => 'string', 'description' => 'Hired on/after Y-m-d'],
                'hired_to' => ['type' => 'string', 'description' => 'Hired on/before Y-m-d'],
            ],
            'permission' => 'reports.salary_distribution',
            'module' => 'HRM',
            'handler' => 't_salary_distribution_top_earners',
        ],
    ];

    // =====================================================================
    // Payslip report
    // =====================================================================

    private function t_payslip_report_summary(array $a, $user): array
    {
        $sum = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\PayslipReportController::class)->summary());
        if (is_array($sum)) {
            return $sum;
        }
        $d = $sum->getData(true)['data'] ?? [];
        $c1 = $d['c1'] ?? [];
        $c1Code = $d['currency1'] ?? null;
        $c2 = $d['c2'] ?? null;
        $c2Code = $d['currency2'] ?? null;

        $summary = ($d['payslip_count'] ?? 0) . ' payslip(s) covering ' . ($d['employees_processed'] ?? 0) . ' employee(s).';
        if ($c1Code) {
            $summary .= ' ' . $c1Code . ': ' . $this->hrMoney($c1['net_pay'] ?? 0, $c1Code) . ' net from '
                . $this->hrMoney($c1['basic_salary'] ?? 0, $c1Code) . ' basic, +'
                . $this->hrMoney($c1['allowances'] ?? 0, $c1Code) . ' allowances, −'
                . $this->hrMoney($c1['deductions'] ?? 0, $c1Code) . ' deductions.';
        }
        if ($c2 && $c2Code) {
            $summary .= ' Second currency ' . $c2Code . ': ' . $this->hrMoney($c2['net_pay'] ?? 0, $c2Code) . ' net.';
        }

        // Monthly trend this year — months with activity only.
        $charts = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\PayslipReportController::class)->charts());
        $trendRows = [];
        if (! is_array($charts)) {
            $cd = $charts->getData(true)['data'] ?? [];
            $trendRows = array_merge(
                $this->payrollMonthlyRows($cd['line_c1'] ?? [], $cd['currency1'] ?? null),
                $this->payrollMonthlyRows($cd['line_c2'] ?? [], $cd['currency2'] ?? null)
            );
        }

        // Cost per department.
        $dept = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\PayslipReportController::class)->departmentCost());
        $deptRows = [];
        if (! is_array($dept)) {
            $dd = $dept->getData(true)['data'] ?? [];
            $deptRows = $this->payrollDeptRows($dd);
        }

        return [
            'summary' => $summary,
            'table' => self::tbl(
                [
                    $this->col('month', 'Month'), $this->col('currency', 'Currency'),
                    $this->col('basic', 'Basic', 'number'), $this->col('allow', 'Allowances', 'number'),
                    $this->col('deduct', 'Deductions', 'number'), $this->col('net', 'Net pay', 'number'),
                ],
                $trendRows
            ),
            'data' => ['cost per department' => $deptRows],
        ];
    }

    private function payrollMonthlyRows(array $series, ?string $currency): array
    {
        if (! $currency) {
            return [];
        }
        $byName = collect($series)->keyBy('name');
        $months = $byName->get('Net Pay')['data'] ?? $byName->get('Net Pay (2)')['data'] ?? [];
        $rows = [];
        foreach ($months as $i => $m) {
            $net = (float) ($m['value'] ?? 0);
            if ($net <= 0) {
                continue;
            }
            $pick = fn ($n) => (float) (($byName->get($n)['data'][$i]['value'] ?? 0));
            $rows[] = [
                'month' => $m['label'],
                'currency' => $currency,
                'basic' => $pick('Basic Salary') ?: $pick('Basic Salary (2)'),
                'allow' => $pick('Allowances') ?: $pick('Allowances (2)'),
                'deduct' => $pick('Deductions') ?: $pick('Deductions (2)'),
                'net' => $net,
            ];
        }
        return $rows;
    }

    private function payrollDeptRows(array $d): array
    {
        $labels = $d['labels'] ?? [];
        $rows = [];
        foreach ([['dept_c1', $d['currency1'] ?? null, ''], ['dept_c2', $d['currency2'] ?? null, '']] as [$key, $curr, $suffix]) {
            if (! $curr || empty($d[$key])) {
                continue;
            }
            $series = collect($d[$key])->keyBy('name');
            foreach ($labels as $i => $dept) {
                $net = (float) ($series->get('Net Pay')['data'][$i] ?? 0);
                $basic = (float) ($series->get('Basic Salary')['data'][$i] ?? 0);
                if ($net <= 0 && $basic <= 0) {
                    continue;
                }
                $rows[] = [
                    'department' => $dept,
                    'currency' => $curr,
                    'basic' => $basic,
                    'allowances' => (float) ($series->get('Allowances')['data'][$i] ?? 0),
                    'deductions' => (float) ($series->get('Deductions')['data'][$i] ?? 0),
                    'net' => $net,
                ];
            }
        }
        return $rows;
    }

    private function t_payslip_report_employees(array $a, $user): array
    {
        $params = ['per_page' => $this->limit($a, 20), 'sort' => 'name', 'dir' => 'asc'];
        if (($v = trim((string) ($a['search'] ?? ''))) !== '') {
            $params['search'] = $v;
        }
        foreach (['from' => 'start_date', 'to' => 'end_date'] as $arg => $key) {
            if (($v = trim((string) ($a[$arg] ?? ''))) !== '') {
                $params[$key] = $v;
            }
        }
        $res = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\PayslipReportController::class)
            ->employeeDetails(Request::create('/api/payslip-reports/employee-details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? []);
        $total = $page['total'] ?? $rows->count();

        $totals = collect($page['totals']['c1'] ?? [])->merge($page['totals']['c2'] ?? [])
            ->map(fn ($t) => "{$t['currency']}: {$this->hrMoney($t['net'], $t['currency'])} net")
            ->implode(' · ');

        return [
            'summary' => "{$total} employee(s) with paid or approved payslips"
                . ($totals ? " — grand totals {$totals}." : '.')
                . ($total > $rows->count() ? " First {$rows->count()} shown." : ''),
            'table' => self::tbl(
                [
                    $this->col('employee', 'Employee'), $this->col('dept', 'Department'),
                    $this->col('slips', 'Payslips', 'number'), $this->col('net', 'Net pay', 'number'),
                    $this->col('net2', 'Net (2nd curr.)', 'number'), $this->col('periods', 'Periods'),
                ],
                $rows->map(fn ($r) => [
                    'employee' => $r['name'] ?? '—',
                    'dept' => $r['department'] ?? '—',
                    'slips' => (int) ($r['payslip_count'] ?? 0),
                    'net' => $this->hrMoney($r['net_pay'] ?? 0, $r['currency1'] ?? null),
                    'net2' => ($r['currency2'] ?? null) ? $this->hrMoney($r['net_pay_2'] ?? 0, $r['currency2']) : '—',
                    'periods' => $r['payroll_periods'] ?? '—',
                ])->all()
            ),
        ];
    }

    private function t_payslip_report_top_earners(array $a, $user): array
    {
        $res = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\PayslipReportController::class)->topEarners());
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $rows = [];
        foreach (['top_c1', 'top_c2'] as $key) {
            foreach ($d[$key] ?? [] as $r) {
                $curr = $r['currency1'] ?? $r['currency2'] ?? null;
                $rows[] = [
                    'name' => $r['name'] ?? '—',
                    'dept' => $r['department'] ?? '—',
                    'position' => $r['position'] ?? '—',
                    'net' => $this->hrMoney($r['net_pay'] ?? $r['net_pay_2'] ?? 0, $curr),
                    'basic' => $this->hrMoney($r['basic_salary'] ?? 0, $curr),
                    'slips' => (int) ($r['payslip_count'] ?? 0),
                ];
            }
        }
        return [
            'summary' => count($rows) . ' top earner(s) by net pay across paid and approved payslips.',
            'table' => self::tbl(
                [
                    $this->col('name', 'Employee'), $this->col('dept', 'Department'),
                    $this->col('position', 'Position'), $this->col('net', 'Net pay', 'number'),
                    $this->col('basic', 'Basic', 'number'), $this->col('slips', 'Payslips', 'number'),
                ],
                $rows
            ),
        ];
    }

    // =====================================================================
    // Salary distribution
    // =====================================================================

    private function t_salary_distribution_summary(array $a, $user): array
    {
        $sum = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\SalaryDistributionReportController::class)->summary());
        if (is_array($sum)) {
            return $sum;
        }
        $d = $sum->getData(true)['data'] ?? [];
        $curr1 = collect($d['currencies_1'] ?? []);
        $curr2 = collect($d['currencies_2'] ?? []);

        $parts = [($d['total_employees'] ?? 0) . ' active employee(s).'];
        foreach ($curr1 as $c) {
            $parts[] = "{$c['currency']}: {$c['employee_count']} paid, payroll {$this->hrMoney($c['total_payroll'], $c['currency'])}, "
                . "average {$this->hrMoney($c['avg_salary'], $c['currency'])} ({$this->hrMoney($c['min_salary'], $c['currency'])} – {$this->hrMoney($c['max_salary'], $c['currency'])}).";
        }
        foreach ($curr2 as $c) {
            $parts[] = "Second currency {$c['currency']}: {$c['employee_count']} paid, payroll {$this->hrMoney($c['total_payroll'], $c['currency'])}.";
        }

        $charts = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\SalaryDistributionReportController::class)->charts());
        $spreadRows = [];
        $mixRows = [];
        if (! is_array($charts)) {
            $cd = $charts->getData(true)['data'] ?? [];
            $spreadRows = $this->salaryRangeRows($cd);
            $mixRows = $this->employmentMixRows($cd);
        }

        return [
            'summary' => implode(' ', $parts),
            'table' => self::tbl(
                [
                    $this->col('band', 'Salary band'), $this->col('currency', 'Currency'),
                    $this->col('count', 'Employees', 'number'),
                ],
                $spreadRows
            ),
            'data' => ['workforce mix' => $mixRows],
        ];
    }

    private function salaryRangeRows(array $cd): array
    {
        $labels = $cd['range_labels'] ?? [];
        $rows = [];
        foreach ($cd['range_series'] ?? [] as $series) {
            foreach ($labels as $i => $band) {
                $count = (int) ($series['data'][$i] ?? 0);
                if ($count > 0) {
                    $rows[] = ['band' => $band, 'currency' => $series['name'] ?? '—', 'count' => $count];
                }
            }
        }
        return $rows;
    }

    private function employmentMixRows(array $cd): array
    {
        $mix = [];
        foreach ($cd['emp_type_pie'] ?? [] as $r) {
            $label = self::EMPLOYMENT_TYPES[$r['label'] ?? ''] ?? ucfirst((string) ($r['label'] ?? 'unknown'));
            $mix[] = "{$label}: " . (int) ($r['value'] ?? 0);
        }
        foreach ($cd['gender_pie'] ?? [] as $r) {
            $mix[] = ucfirst((string) ($r['label'] ?? 'Unknown')) . ': ' . (int) ($r['value'] ?? 0);
        }
        return $mix;
    }

    private function t_salary_distribution_breakdown(array $a, $user): array
    {
        $dim = strtolower(trim((string) ($a['dimension'] ?? '')));
        $method = match (true) {
            str_contains($dim, 'depart') => 'byDepartment',
            str_contains($dim, 'job') || str_contains($dim, 'title') || str_contains($dim, 'position') => 'byJobTitle',
            str_contains($dim, 'employ') || str_contains($dim, 'type') || str_contains($dim, 'contract') => 'byEmploymentType',
            default => null,
        };
        if (! $method) {
            return ['summary' => 'Slice the distribution by department, job title or employment type — which would you like?'];
        }
        $res = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\SalaryDistributionReportController::class)->{$method}());
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $labelKey = ['byDepartment' => 'department', 'byJobTitle' => 'job_title', 'byEmploymentType' => 'employment_type'][$method];

        return [
            'summary' => $rows->count() . ' ' . str_replace('_', ' ', $labelKey) . ' slice(s).',
            'table' => self::tbl(
                [
                    $this->col('group', 'Group'), $this->col('currency', 'Currency'),
                    $this->col('count', 'Employees', 'number'), $this->col('avg', 'Average', 'number'),
                    $this->col('min', 'Lowest', 'number'), $this->col('max', 'Highest', 'number'),
                    $this->col('total', 'Total payroll', 'number'),
                ],
                $rows->map(fn ($r) => [
                    'group' => self::EMPLOYMENT_TYPES[$r[$labelKey] ?? ''] ?? ($r[$labelKey] ?? '—'),
                    'currency' => $r['currency'] ?? '—',
                    'count' => (int) ($r['employee_count'] ?? 0),
                    'avg' => (float) ($r['avg_salary'] ?? 0),
                    'min' => (float) ($r['min_salary'] ?? 0),
                    'max' => (float) ($r['max_salary'] ?? 0),
                    'total' => (float) ($r['total_payroll'] ?? 0),
                ])->all()
            ),
        ];
    }

    private function t_salary_distribution_employees(array $a, $user): array
    {
        $params = ['per_page' => $this->limit($a, 20), 'sort' => 'employee_name', 'dir' => 'asc'];
        if (($v = trim((string) ($a['search'] ?? ''))) !== '') {
            $params['search'] = $v;
        }
        foreach (['hired_from' => 'start_date', 'hired_to' => 'end_date'] as $arg => $key) {
            if (($v = trim((string) ($a[$arg] ?? ''))) !== '') {
                $params[$key] = $v;
            }
        }
        $res = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\SalaryDistributionReportController::class)
            ->allEmployees(Request::create('/api/salary-distribution-reports/all-employees', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? []);
        $total = $page['total'] ?? $rows->count();

        return [
            'summary' => "{$total} employee(s)" . ($total > $rows->count() ? " — first {$rows->count()} shown." : '.'),
            'table' => self::tbl(
                [
                    $this->col('employee', 'Employee'), $this->col('dept', 'Department'),
                    $this->col('title', 'Job title'), $this->col('type', 'Type'),
                    $this->col('salary', 'Salary', 'number'), $this->col('hired', 'Hired'),
                ],
                $rows->map(fn ($r) => [
                    'employee' => $r['employee_name'] ?? '—',
                    'dept' => $r['department'] ?? '—',
                    'title' => $r['job_title'] ?? '—',
                    'type' => self::EMPLOYMENT_TYPES[$r['employment_type'] ?? ''] ?? ($r['employment_type'] ?? '—'),
                    'salary' => $this->hrMoney($r['salary_1'] ?? 0, $r['currency_1'] ?? null),
                    'hired' => $r['date_of_hire'] ?? '—',
                ])->all()
            ),
        ];
    }

    private function t_salary_distribution_top_earners(array $a, $user): array
    {
        $params = [];
        foreach (['hired_from' => 'start_date', 'hired_to' => 'end_date'] as $arg => $key) {
            if (($v = trim((string) ($a[$arg] ?? ''))) !== '') {
                $params[$key] = $v;
            }
        }
        $res = $this->callPayrollEndpoint(fn () => app(\App\Http\Controllers\HRMbot\SalaryDistributionReportController::class)
            ->topEarners(Request::create('/api/salary-distribution-reports/top-earners', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        return [
            'summary' => $rows->count() . ' top earner(s) by total compensation, ranked within each currency.',
            'table' => self::tbl(
                [
                    $this->col('rank', 'Rank', 'number'), $this->col('name', 'Employee'),
                    $this->col('dept', 'Department'), $this->col('base', 'Base salary', 'number'),
                    $this->col('allow', 'Allowances', 'number'), $this->col('total', 'Total', 'number'),
                ],
                $rows->map(fn ($r) => [
                    'rank' => (int) ($r['rank'] ?? 0),
                    'name' => $r['name'] ?? '—',
                    'dept' => $r['department'] ?? '—',
                    'base' => $this->hrMoney($r['base_salary'] ?? 0, $r['currency'] ?? null),
                    'allow' => $this->hrMoney($r['total_allowances'] ?? 0, $r['currency'] ?? null),
                    'total' => $this->hrMoney($r['total_compensation'] ?? 0, $r['currency'] ?? null),
                ])->all()
            ),
        ];
    }

    // =====================================================================

    /** "12,345.00 USD" — amount always carries its currency. */
    private function hrMoney($amount, ?string $currency): string
    {
        $v = number_format((float) $amount, 2);
        return $currency ? "{$v} {$currency}" : $v;
    }

    private function callPayrollEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        return $this->callPurchaseEndpoint($fn);
    }
}
