<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\Allowance;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\PayslipItem;

use App\Support\TableParams;

class AllowanceReportController extends Controller
{
    use SortsTable, ExportsTable;

    public function summary(): JsonResponse
    {
        $cid = session('current_company_id');
        $year = (int) date('Y');
        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';
        $bucketYearSql = DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', {$bucketExpr}) AS INTEGER)"
            : "YEAR({$bucketExpr})";

        $totalTypes = Allowance::where('company_id', $cid)->count();
        $activeTypes = Allowance::where('company_id', $cid)->where('status', 'active')->count();
        $taxableCount = Allowance::where('company_id', $cid)->where('is_taxable', true)->count();
        $nonTaxableCount = Allowance::where('company_id', $cid)->where('is_taxable', false)->count();

        $activeAssignments = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->count();

        // Effective currency: assignment override, else the allowance type's.
        $totalAmounts = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->selectRaw('COALESCE(employee_allowance.currency_code, allowances.currency_code) as curr, SUM(employee_allowance.amount) as total')
            ->groupBy('curr')
            ->get();

        // What actually ran through payslips this year, per item currency —
        // shows every currency even when no assignment is currently active.
        $executedAmounts = PayslipItem::query()
            ->join('payslips', 'payslip_items.payslip_id', '=', 'payslips.id')
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
            ->where('employees.company_id', $cid)
            ->where('payslip_items.type', 'allowance')
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->whereRaw("{$bucketYearSql} = ?", [$year])
            ->selectRaw('payslip_items.currency_code as curr, SUM(payslip_items.amount) as total')
            ->groupBy('curr')
            ->get();

        return response()->json(['data' => [
            'total_types' => $totalTypes,
            'active_types' => $activeTypes,
            'active_assignments' => $activeAssignments,
            'total_amounts' => $totalAmounts->map(fn ($t) => [
                'currency_code' => $t->curr ?? '—',
                'total' => (float) $t->total,
            ])->values(),
            'executed_year' => $year,
            'executed_amounts' => $executedAmounts->map(fn ($t) => [
                'currency_code' => $t->curr ?? '—',
                'total' => (float) $t->total,
            ])->values(),
            'taxable_count' => $taxableCount,
            'non_taxable_count' => $nonTaxableCount,
        ]]);
    }

    public function charts(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        // Monthly allowance trends from payslips — paid/approved only,
        // matching the payslip report's base filter. Bucketed by the
        // payroll period's month (start_date), falling back to pay_date.
        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';
        $isSqlite = DB::getDriverName() === 'sqlite';
        $bucketYearSql = $isSqlite
            ? "CAST(strftime('%Y', {$bucketExpr}) AS INTEGER)"
            : "YEAR({$bucketExpr})";
        $monthExpr = $isSqlite
            ? "CAST(strftime('%m', {$bucketExpr}) AS INTEGER)"
            : "MONTH({$bucketExpr})";

        $monthly = PayslipItem::query()
            ->join('payslips', 'payslip_items.payslip_id', '=', 'payslips.id')
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
            ->where('employees.company_id', $cid)
            ->where('payslip_items.type', 'allowance')
            ->whereRaw("{$bucketYearSql} = ?", [$year])
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->selectRaw("{$monthExpr} as month, payslip_items.currency_code, SUM(payslip_items.amount) as total")
            ->groupBy('month', 'payslip_items.currency_code')
            ->get();

        $currencies = $monthly->pluck('currency_code')->unique()->filter()->values();
        $colors = ['#6366f1', '#22c55e', '#f59e0b', '#ef4444', '#a855f7'];
        $monthlySeries = [];
        foreach ($currencies as $idx => $curr) {
            $data = [];
            for ($i = 1; $i <= 12; $i++) {
                $label = date('M', mktime(0, 0, 0, $i, 1));
                $val = (float) ($monthly->where('month', $i)->where('currency_code', $curr)->first()?->total ?? 0);
                $data[] = ['label' => $label, 'value' => $val];
            }
            $monthlySeries[] = ['name' => 'Allowances', 'color' => $colors[$idx % count($colors)], 'currency' => $curr, 'data' => $data];
        }

        // Amount by allowance type — grouped per effective currency
        // (assignment override, else the type's own) so mixed-currency
        // totals never blend into one meaningless sum.
        $byType = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->selectRaw('allowances.name, COALESCE(employee_allowance.currency_code, allowances.currency_code) as curr, SUM(employee_allowance.amount) as total')
            ->groupBy('allowances.id', 'allowances.name', 'curr')
            ->get();

        // Amount by department — same per-currency grouping
        $byDept = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->selectRaw('COALESCE(departments.name, "Unassigned") as dept, COALESCE(employee_allowance.currency_code, allowances.currency_code) as curr, SUM(employee_allowance.amount) as total')
            ->groupBy('dept', 'curr')
            ->get();

        $perCurrency = fn ($rows, $label) => $rows->groupBy('curr')
            ->map(fn ($g, $curr) => [
                'currency_code' => $curr ?? '—',
                'labels' => $g->pluck($label)->values(),
                'values' => $g->pluck('total')->map(fn ($v) => (float) $v)->values(),
            ])->values();

        // Taxable vs non-taxable pie
        $taxablePie = Allowance::where('company_id', $cid)
            ->selectRaw('is_taxable, COUNT(*) as cnt')
            ->groupBy('is_taxable')
            ->pluck('cnt', 'is_taxable');

        return response()->json(['data' => [
            'monthly' => $monthlySeries,
            'by_type' => $perCurrency($byType, 'name'),
            'by_dept' => $perCurrency($byDept, 'dept'),
            'taxable_pie' => [
                ['label' => __('Taxable'), 'value' => (int) ($taxablePie->get(1, 0))],
                ['label' => __('Non-Taxable'), 'value' => (int) ($taxablePie->get(0, 0))],
            ],
        ]]);
    }

    public function byType(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = Allowance::where('allowances.company_id', $cid)
            ->leftJoin('employee_allowance', function ($join) {
                $join->on('allowances.id', '=', 'employee_allowance.allowance_id')
                    ->where(function ($q) {
                        $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
                    });
            })
            ->leftJoin('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->selectRaw('
                allowances.id, allowances.name, allowances.code, allowances.type,
                allowances.amount, allowances.percentage, allowances.currency_code,
                allowances.calculation_base, allowances.is_recurring, allowances.is_taxable, allowances.status,
                COUNT(DISTINCT employee_allowance.employee_id) as employee_count
            ')
            ->groupBy('allowances.id', 'allowances.name', 'allowances.code', 'allowances.type', 'allowances.amount', 'allowances.percentage', 'allowances.currency_code', 'allowances.calculation_base', 'allowances.is_recurring', 'allowances.is_taxable', 'allowances.status')
            ->get();

        // Per-currency totals — an assignment may override its type's
        // currency, so one SUM per type would blend currencies.
        $currTotals = EmployeeAllowance::query()
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('allowances.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->selectRaw('employee_allowance.allowance_id, COALESCE(employee_allowance.currency_code, allowances.currency_code) as curr, SUM(employee_allowance.amount) as total')
            ->groupBy('employee_allowance.allowance_id', 'curr')
            ->get()
            ->groupBy('allowance_id');

        $rows = $rows->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->name,
                'code' => $r->code,
                'type' => $r->type,
                'amount' => (float) $r->amount,
                'percentage' => (float) $r->percentage,
                'currency_code' => $r->currency_code ?? '—',
                'calculation_base' => $r->calculation_base ?? '—',
                'is_recurring' => (bool) $r->is_recurring,
                'is_taxable' => (bool) $r->is_taxable,
                'status' => $r->status,
                'employee_count' => (int) $r->employee_count,
                'assigned_by_currency' => ($currTotals->get($r->id) ?? collect())
                    ->map(fn ($t) => ['currency_code' => $t->curr ?? '—', 'total' => (float) $t->total])
                    ->values(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function byDepartment(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->selectRaw('
                COALESCE(departments.name, "Unassigned") as department,
                COALESCE(employee_allowance.currency_code, allowances.currency_code) as curr,
                COUNT(DISTINCT employees.id) as employee_count,
                COUNT(allowances.id) as allowance_count,
                SUM(employee_allowance.amount) as total_amount
            ')
            ->groupBy('department', 'curr')
            ->orderBy('department')
            ->orderBy('curr')
            ->get()
            ->map(fn ($r) => [
                'department' => $r->department,
                'currency_code' => $r->curr ?? '—',
                'employee_count' => (int) $r->employee_count,
                'allowance_count' => (int) $r->allowance_count,
                'total_amount' => (float) $r->total_amount,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function allAssignments(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $cid = session('current_company_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('employees.company_id', $cid)
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('employee_allowance.start_date', [$startDate, $endDate]))
            ->select(
                'employee_allowance.id', 'employees.first_name', 'employees.last_name',
                'employees.employee_number', 'employees.job_title',
                'departments.name as department',
                'allowances.name as allowance_name', 'allowances.code as allowance_code',
                'allowances.type as allowance_type',
                'employee_allowance.amount', 'employee_allowance.currency_code',
                'employee_allowance.start_date', 'employee_allowance.end_date',
                'employee_allowance.notes'
            );

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('departments.name', 'like', "%{$search}%")
                    ->orWhere('allowances.name', 'like', "%{$search}%")
                    ->orWhere('allowances.code', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'employee_name' => 'employees.last_name',
            'department' => 'departments.name',
            'allowance_name' => 'allowances.name',
            'allowance_type' => 'allowances.type',
            'amount' => 'employee_allowance.amount',
            'currency_code' => 'employee_allowance.currency_code',
            'start_date' => 'employee_allowance.start_date',
            'end_date' => 'employee_allowance.end_date',
            'status' => 'employee_allowance.end_date',
        ], 'employee_allowance.start_date', 'desc');

        $mapRow = fn ($r) => [
            'id' => $r->id,
            'employee_name' => trim($r->first_name . ' ' . $r->last_name),
            'employee_number' => $r->employee_number,
            'position' => $r->job_title ?? '—',
            'department' => $r->department ?? 'Unassigned',
            'allowance_name' => $r->allowance_name,
            'allowance_code' => $r->allowance_code,
            'allowance_type' => $r->allowance_type,
            'amount' => (float) $r->amount,
            'currency_code' => $r->currency_code ?? '—',
            'start_date' => $r->start_date ? \Carbon\Carbon::parse($r->start_date)->format('Y-m-d') : null,
            'end_date' => $r->end_date ? \Carbon\Carbon::parse($r->end_date)->format('Y-m-d') : null,
            'status' => (!$r->end_date || \Carbon\Carbon::parse($r->end_date)->gte(now())) ? 'Active' : 'Expired',
            'notes' => $r->notes,
        ];

        if ($response = $this->exportTable($request, clone $query, 'allowance_assignments', [
            ['key' => 'employee_name', 'label' => __('Employee'), 'accessor' => fn ($row) => $mapRow($row)['employee_name']],
            ['key' => 'department', 'label' => __('Department'), 'accessor' => fn ($row) => $mapRow($row)['department']],
            ['key' => 'allowance_name', 'label' => __('Allowance'), 'accessor' => fn ($row) => $mapRow($row)['allowance_name']],
            ['key' => 'allowance_type', 'label' => __('Type'), 'accessor' => fn ($row) => $mapRow($row)['allowance_type']],
            ['key' => 'amount', 'label' => __('Amount'), 'accessor' => fn ($row) => $mapRow($row)['amount']],
            ['key' => 'currency_code', 'label' => __('Currency'), 'accessor' => fn ($row) => $mapRow($row)['currency_code']],
            ['key' => 'start_date', 'label' => __('Start'), 'accessor' => fn ($row) => $mapRow($row)['start_date']],
            ['key' => 'end_date', 'label' => 'End', 'accessor' => fn ($row) => $mapRow($row)['end_date']],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $mapRow($row)['status']],
        ])) {
            return $response;
        }

        $rows = $query->paginate(TableParams::perPage($request, 25));
        $rows->getCollection()->transform($mapRow);

        return response()->json($rows);
    }

    public function payslipExecution(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $bucketExpr = 'COALESCE(payroll_periods.start_date, payslips.pay_date)';
        $bucketYearSql = DB::getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', {$bucketExpr}) AS INTEGER)"
            : "YEAR({$bucketExpr})";

        $query = PayslipItem::query()
            ->join('payslips', 'payslip_items.payslip_id', '=', 'payslips.id')
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
            ->where('employees.company_id', $cid)
            ->where('payslip_items.type', 'allowance')
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween(DB::raw($bucketExpr), [$startDate, $endDate]))
            ->when(!($startDate && $endDate), fn ($q) => $q->whereRaw("{$bucketYearSql} = ?", [$year]))
            ->select(
                'payslip_items.id', 'payslip_items.name', 'payslip_items.amount', 'payslip_items.currency_code',
                'payslips.payslip_number', 'payslips.pay_date',
                'employees.first_name', 'employees.last_name',
                'payroll_periods.name as period_name'
            );

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('payslips.payslip_number', 'like', "%{$search}%")
                    ->orWhere('payroll_periods.name', 'like', "%{$search}%")
                    ->orWhere('payslip_items.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'employee_name' => 'employees.last_name',
            'payslip_number' => 'payslips.payslip_number',
            'period_name' => 'payroll_periods.name',
            'allowance_name' => 'payslip_items.name',
            'amount' => 'payslip_items.amount',
            'currency_code' => 'payslip_items.currency_code',
            'pay_date' => 'payslips.pay_date',
        ], 'payslips.pay_date', 'desc');

        $mapRow = fn ($r) => [
            'id' => $r->id,
            'employee_name' => trim($r->first_name . ' ' . $r->last_name),
            'payslip_number' => $r->payslip_number,
            'period_name' => $r->period_name ?? '—',
            'allowance_name' => $r->name,
            'amount' => (float) $r->amount,
            'currency_code' => $r->currency_code ?? '—',
            'pay_date' => $r->pay_date ? \Carbon\Carbon::parse($r->pay_date)->format('Y-m-d') : null,
        ];

        if ($response = $this->exportTable($request, clone $query, 'allowance_payslip_execution', [
            ['key' => 'employee_name', 'label' => __('Employee'), 'accessor' => fn ($row) => $mapRow($row)['employee_name']],
            ['key' => 'payslip_number', 'label' => __('Payslip #'), 'accessor' => fn ($row) => $row->payslip_number],
            ['key' => 'period_name', 'label' => __('Payroll Period'), 'accessor' => fn ($row) => $row->period_name],
            ['key' => 'allowance_name', 'label' => __('Allowance'), 'accessor' => fn ($row) => $row->name],
            ['key' => 'amount', 'label' => __('Amount'), 'accessor' => fn ($row) => $row->amount],
            ['key' => 'currency_code', 'label' => __('Currency'), 'accessor' => fn ($row) => $row->currency_code],
            ['key' => 'pay_date', 'label' => __('Pay Date'), 'accessor' => fn ($row) => $mapRow($row)['pay_date']],
        ])) {
            return $response;
        }

        $rows = $query->paginate(TableParams::perPage($request, 25));
        $rows->getCollection()->transform($mapRow);

        return response()->json($rows);
    }

    public function topEmployees(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = EmployeeAllowance::query()
            ->join('employees', 'employee_allowance.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->join('allowances', 'employee_allowance.allowance_id', '=', 'allowances.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_allowance.end_date')->orWhere('employee_allowance.end_date', '>=', now());
            })
            ->selectRaw('
                employees.id, employees.first_name, employees.last_name, employees.employee_number,
                employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                COALESCE(employee_allowance.currency_code, allowances.currency_code) as curr,
                SUM(employee_allowance.amount) as total_amount,
                COUNT(*) as allowance_count
            ')
            ->groupBy('employees.id', 'employees.first_name', 'employees.last_name', 'employees.employee_number', 'employees.job_title', 'departments.name', 'curr')
            ->orderBy('curr')
            ->orderByDesc('total_amount')
            ->get()
            ->groupBy('curr')
            ->flatMap(fn ($g) => $g->take(10)->values()->map(fn ($r, $i) => [
                'id' => $r->id,
                'rank' => $i + 1,
                'name' => $r->first_name . ' ' . $r->last_name,
                'employee_number' => $r->employee_number,
                'position' => $r->job_title ?? '—',
                'department' => $r->department,
                'currency_code' => $r->curr ?? '—',
                'total_amount' => (float) $r->total_amount,
                'allowance_count' => (int) $r->allowance_count,
            ]))
            ->values();

        return response()->json(['data' => $rows]);
    }
}
