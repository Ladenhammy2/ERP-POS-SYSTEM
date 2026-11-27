<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\PayslipItem;
use App\Support\TableParams;

class DeductionReportController extends Controller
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

        $totalTypes = Deduction::where('company_id', $cid)->count();
        $activeTypes = Deduction::where('company_id', $cid)->where('status', 'active')->count();
        $pretaxCount = Deduction::where('company_id', $cid)->where('is_pretax', true)->count();
        $posttaxCount = Deduction::where('company_id', $cid)->where('is_pretax', false)->count();

        $activeAssignments = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            })
            ->count();

        // Effective currency: assignment override, else the deduction type's.
        $totalAmounts = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            })
            ->selectRaw('COALESCE(employee_deduction.currency_code, deductions.currency_code) as curr, SUM(employee_deduction.amount) as total')
            ->groupBy('curr')
            ->get();

        // What actually ran through payslips this year, per item currency —
        // shows every currency even when no assignment is currently active.
        $executedAmounts = PayslipItem::query()
            ->join('payslips', 'payslip_items.payslip_id', '=', 'payslips.id')
            ->join('employees', 'payslips.employee_id', '=', 'employees.id')
            ->leftJoin('payroll_periods', 'payslips.payroll_period_id', '=', 'payroll_periods.id')
            ->where('employees.company_id', $cid)
            ->where('payslip_items.type', 'deduction')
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
            'pretax_count' => $pretaxCount,
            'posttax_count' => $posttaxCount,
        ]]);
    }

    public function charts(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        // Monthly deduction trends from payslips — paid/approved only,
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
            ->where('payslip_items.type', 'deduction')
            ->whereRaw("{$bucketYearSql} = ?", [$year])
            ->whereIn('payslips.status', ['paid', 'approved'])
            ->selectRaw("{$monthExpr} as month, payslip_items.currency_code, SUM(payslip_items.amount) as total")
            ->groupBy('month', 'payslip_items.currency_code')
            ->get();

        $currencies = $monthly->pluck('currency_code')->unique()->filter()->values();
        $colors = ['#ef4444', '#f59e0b', '#6366f1', '#22c55e', '#a855f7'];
        $monthlySeries = [];
        foreach ($currencies as $idx => $curr) {
            $data = [];
            for ($i = 1; $i <= 12; $i++) {
                $label = date('M', mktime(0, 0, 0, $i, 1));
                $val = (float) ($monthly->where('month', $i)->where('currency_code', $curr)->first()?->total ?? 0);
                $data[] = ['label' => $label, 'value' => $val];
            }
            $monthlySeries[] = ['name' => 'Deductions', 'color' => $colors[$idx % count($colors)], 'currency' => $curr, 'data' => $data];
        }

        // Amount by deduction type — grouped per effective currency
        // (assignment override, else the type's own) so mixed-currency
        // totals never blend into one meaningless sum.
        $byType = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            })
            ->selectRaw('deductions.name, COALESCE(employee_deduction.currency_code, deductions.currency_code) as curr, SUM(employee_deduction.amount) as total')
            ->groupBy('deductions.id', 'deductions.name', 'curr')
            ->get();

        // Amount by department — same per-currency grouping
        $byDept = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            })
            ->selectRaw('COALESCE(departments.name, "Unassigned") as dept, COALESCE(employee_deduction.currency_code, deductions.currency_code) as curr, SUM(employee_deduction.amount) as total')
            ->groupBy('dept', 'curr')
            ->get();

        $perCurrency = fn ($rows, $label) => $rows->groupBy('curr')
            ->map(fn ($g, $curr) => [
                'currency_code' => $curr ?? '—',
                'labels' => $g->pluck($label)->values(),
                'values' => $g->pluck('total')->map(fn ($v) => (float) $v)->values(),
            ])->values();

        // Pre-tax vs post-tax pie
        $pretaxPie = Deduction::where('company_id', $cid)
            ->selectRaw('is_pretax, COUNT(*) as cnt')
            ->groupBy('is_pretax')
            ->pluck('cnt', 'is_pretax');

        return response()->json(['data' => [
            'monthly' => $monthlySeries,
            'by_type' => $perCurrency($byType, 'name'),
            'by_dept' => $perCurrency($byDept, 'dept'),
            'pretax_pie' => [
                ['label' => __('Pre-tax'), 'value' => (int) ($pretaxPie->get(1, 0))],
                ['label' => __('Post-tax'), 'value' => (int) ($pretaxPie->get(0, 0))],
            ],
        ]]);
    }

    public function byType(): JsonResponse
    {
        $cid = session('current_company_id');

        $rows = Deduction::where('deductions.company_id', $cid)
            ->leftJoin('employee_deduction', function ($join) {
                $join->on('deductions.id', '=', 'employee_deduction.deduction_id')
                    ->where(function ($q) {
                        $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
                    });
            })
            ->leftJoin('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->selectRaw('
                deductions.id, deductions.name, deductions.code, deductions.type,
                deductions.amount, deductions.percentage, deductions.currency_code,
                deductions.calculation_base, deductions.is_recurring, deductions.is_pretax, deductions.status,
                COUNT(DISTINCT employee_deduction.employee_id) as employee_count
            ')
            ->groupBy('deductions.id', 'deductions.name', 'deductions.code', 'deductions.type', 'deductions.amount', 'deductions.percentage', 'deductions.currency_code', 'deductions.calculation_base', 'deductions.is_recurring', 'deductions.is_pretax', 'deductions.status')
            ->get();

        // Per-currency totals — an assignment may override its type's
        // currency, so one SUM per type would blend currencies.
        $currTotals = EmployeeDeduction::query()
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('deductions.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            })
            ->selectRaw('employee_deduction.deduction_id, COALESCE(employee_deduction.currency_code, deductions.currency_code) as curr, SUM(employee_deduction.amount) as total')
            ->groupBy('employee_deduction.deduction_id', 'curr')
            ->get()
            ->groupBy('deduction_id');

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
                'is_pretax' => (bool) $r->is_pretax,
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

        $rows = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employees.company_id', $cid)
            ->where(function ($q) {
                $q->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            })
            ->selectRaw('
                COALESCE(departments.name, "Unassigned") as department,
                COALESCE(employee_deduction.currency_code, deductions.currency_code) as curr,
                COUNT(DISTINCT employees.id) as employee_count,
                COUNT(deductions.id) as deduction_count,
                SUM(employee_deduction.amount) as total_amount
            ')
            ->groupBy('department', 'curr')
            ->orderBy('department')
            ->orderBy('curr')
            ->get()
            ->map(fn ($r) => [
                'department' => $r->department,
                'currency_code' => $r->curr ?? '—',
                'employee_count' => (int) $r->employee_count,
                'deduction_count' => (int) $r->deduction_count,
                'total_amount' => (float) $r->total_amount,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function allAssignments(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $cid = session('current_company_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employees.company_id', $cid)
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('employee_deduction.start_date', [$startDate, $endDate]))
            ->select(
                'employee_deduction.id', 'employees.first_name', 'employees.last_name',
                'employees.employee_number', 'employees.job_title',
                'departments.name as department',
                'deductions.name as deduction_name', 'deductions.code as deduction_code',
                'deductions.type as deduction_type',
                'employee_deduction.amount', 'employee_deduction.currency_code',
                'employee_deduction.start_date', 'employee_deduction.end_date',
                'employee_deduction.notes'
            );

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('departments.name', 'like', "%{$search}%")
                    ->orWhere('deductions.name', 'like', "%{$search}%")
                    ->orWhere('deductions.code', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'employee_name' => 'employees.last_name',
            'department' => 'departments.name',
            'deduction_name' => 'deductions.name',
            'deduction_type' => 'deductions.type',
            'amount' => 'employee_deduction.amount',
            'currency_code' => 'employee_deduction.currency_code',
            'start_date' => 'employee_deduction.start_date',
            'end_date' => 'employee_deduction.end_date',
            'status' => 'employee_deduction.end_date',
        ], 'employee_deduction.start_date', 'desc');

        $mapRow = fn ($r) => [
            'id' => $r->id,
            'employee_name' => trim($r->first_name . ' ' . $r->last_name),
            'employee_number' => $r->employee_number,
            'position' => $r->job_title ?? '—',
            'department' => $r->department ?? 'Unassigned',
            'deduction_name' => $r->deduction_name,
            'deduction_code' => $r->deduction_code,
            'deduction_type' => $r->deduction_type,
            'amount' => (float) $r->amount,
            'currency_code' => $r->currency_code ?? '—',
            'start_date' => $r->start_date ? \Carbon\Carbon::parse($r->start_date)->format('Y-m-d') : null,
            'end_date' => $r->end_date ? \Carbon\Carbon::parse($r->end_date)->format('Y-m-d') : null,
            'status' => (!$r->end_date || \Carbon\Carbon::parse($r->end_date)->gte(now())) ? 'Active' : 'Expired',
            'notes' => $r->notes,
        ];

        if ($response = $this->exportTable($request, clone $query, 'deduction_assignments', [
            ['key' => 'employee_name', 'label' => __('Employee'), 'accessor' => fn ($row) => $mapRow($row)['employee_name']],
            ['key' => 'department', 'label' => __('Department'), 'accessor' => fn ($row) => $mapRow($row)['department']],
            ['key' => 'deduction_name', 'label' => __('Deduction'), 'accessor' => fn ($row) => $mapRow($row)['deduction_name']],
            ['key' => 'deduction_type', 'label' => __('Type'), 'accessor' => fn ($row) => $mapRow($row)['deduction_type']],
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
            ->where('payslip_items.type', 'deduction')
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
            'deduction_name' => 'payslip_items.name',
            'amount' => 'payslip_items.amount',
            'currency_code' => 'payslip_items.currency_code',
            'pay_date' => 'payslips.pay_date',
        ], 'payslips.pay_date', 'desc');

        $mapRow = fn ($r) => [
            'id' => $r->id,
            'employee_name' => trim($r->first_name . ' ' . $r->last_name),
            'payslip_number' => $r->payslip_number,
            'period_name' => $r->period_name ?? '—',
            'deduction_name' => $r->name,
            'amount' => (float) $r->amount,
            'currency_code' => $r->currency_code ?? '—',
            'pay_date' => $r->pay_date ? \Carbon\Carbon::parse($r->pay_date)->format('Y-m-d') : null,
        ];

        if ($response = $this->exportTable($request, clone $query, 'deduction_payslip_execution', [
            ['key' => 'employee_name', 'label' => __('Employee'), 'accessor' => fn ($row) => $mapRow($row)['employee_name']],
            ['key' => 'payslip_number', 'label' => __('Payslip #'), 'accessor' => fn ($row) => $row->payslip_number],
            ['key' => 'period_name', 'label' => __('Payroll Period'), 'accessor' => fn ($row) => $row->period_name],
            ['key' => 'deduction_name', 'label' => __('Deduction'), 'accessor' => fn ($row) => $row->name],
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
        $startDate = request()->query('start_date');
        $endDate = request()->query('end_date');

        $rows = EmployeeDeduction::query()
            ->join('employees', 'employee_deduction.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->join('deductions', 'employee_deduction.deduction_id', '=', 'deductions.id')
            ->where('employees.company_id', $cid)
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('employee_deduction.start_date', [$startDate, $endDate]))
            ->when(!($startDate && $endDate), fn ($q) => $q->where(function ($q2) {
                $q2->whereNull('employee_deduction.end_date')->orWhere('employee_deduction.end_date', '>=', now());
            }))
            ->selectRaw('
                employees.id, employees.first_name, employees.last_name, employees.employee_number,
                employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                COALESCE(employee_deduction.currency_code, deductions.currency_code) as curr,
                SUM(employee_deduction.amount) as total_amount,
                COUNT(*) as deduction_count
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
                'deduction_count' => (int) $r->deduction_count,
            ]))
            ->values();

        return response()->json(['data' => $rows]);
    }
}
