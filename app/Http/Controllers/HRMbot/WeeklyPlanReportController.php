<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\WeeklyPlan;
use App\Models\HRMbot\WeeklyPlanDay;
use App\Models\HRMbot\WeeklyPlanChangeLog;
use App\Support\TableParams;

class WeeklyPlanReportController extends Controller
{
    use SortsTable, ExportsTable;

    public function summary(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        $stats = WeeklyPlan::query()
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('weekly_plans.status, COUNT(*) as count')
            ->groupBy('weekly_plans.status')
            ->pluck('count', 'status');

        $total = $stats->sum();
        return response()->json(['data' => [
            'total' => $total,
            'draft' => (int) ($stats->get('draft', 0)),
            'plan_pending' => (int) ($stats->get('plan_pending', 0)),
            'plan_approved' => (int) ($stats->get('plan_approved', 0)),
            'execution_pending' => (int) ($stats->get('execution_pending', 0)),
            'completed' => (int) ($stats->get('completed', 0)),
            'rejected' => (int) ($stats->get('rejected', 0)),
            'completion_rate' => $total > 0 ? round(($stats->get('completed', 0) / $total) * 100, 1) : 0,
        ]]);
    }

    public function charts(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        // Monthly trends
        $monthly = WeeklyPlan::query()
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('MONTH(weekly_plans.week_start_date) as month, weekly_plans.status')
            ->get();

        // All statuses get a series — same set as the dept bar + pie.
        $seriesMap = [
            'total' => ['name' => 'Total Submitted', 'color' => '#6366f1'],
            'draft' => ['name' => 'Draft', 'color' => '#94a3b8'],
            'plan_pending' => ['name' => 'Plan Pending', 'color' => '#f59e0b'],
            'plan_approved' => ['name' => 'Plan Approved', 'color' => '#3b82f6'],
            'execution_pending' => ['name' => 'Execution Pending', 'color' => '#a855f7'],
            'completed' => ['name' => 'Completed', 'color' => '#22c55e'],
            'rejected' => ['name' => 'Rejected', 'color' => '#ef4444'],
        ];

        $monthlySeries = [];
        foreach ($seriesMap as $key => $meta) {
            $data = [];
            for ($i = 1; $i <= 12; $i++) {
                $label = date('M', mktime(0, 0, 0, $i, 1));
                $rows = $monthly->where('month', $i);
                $val = $key === 'total' ? $rows->count() : $rows->where('status', $meta)->count();
                $data[] = ['label' => $label, 'value' => $val];
            }
            $monthlySeries[] = ['name' => $seriesMap[$key]['name'], 'color' => $seriesMap[$key]['color'], 'data' => $data];
        }

        // Department status distribution
        $deptRaw = WeeklyPlan::query()
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('COALESCE(departments.name, "Unassigned") as dept, weekly_plans.status, COUNT(*) as cnt')
            ->groupBy('dept', 'weekly_plans.status')
            ->get();

        $depts = $deptRaw->pluck('dept')->unique()->values();
        $deptStatuses = ['draft', 'plan_pending', 'plan_approved', 'execution_pending', 'completed', 'rejected'];
        $deptColors = ['#94a3b8', '#f59e0b', '#3b82f6', '#a855f7', '#22c55e', '#ef4444'];

        $deptSeries = [];
        foreach ($deptStatuses as $idx => $st) {
            $data = [];
            foreach ($depts as $d) {
                $data[] = (int) ($deptRaw->where('dept', $d)->where('status', $st)->first()?->cnt ?? 0);
            }
            $deptSeries[] = ['name' => $st, 'color' => $deptColors[$idx], 'data' => $data];
        }

        // Change frequency by field
        $changes = WeeklyPlanChangeLog::query()
            ->join('weekly_plans', 'weekly_plan_change_logs.weekly_plan_id', '=', 'weekly_plans.id')
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('weekly_plan_change_logs.field, COUNT(*) as cnt')
            ->groupBy('weekly_plan_change_logs.field')
            ->pluck('cnt', 'field');

        return response()->json(['data' => [
            'monthly' => $monthlySeries,
            'dept_labels' => $depts,
            'dept_series' => $deptSeries,
            'change_fields' => $changes->keys()->values(),
            'change_counts' => $changes->values(),
        ]]);
    }

    public function byEmployee(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        $rows = WeeklyPlan::query()
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('
                employees.id, employees.first_name, employees.last_name, employees.employee_number,
                employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                COUNT(*) as total_plans,
                SUM(CASE WHEN weekly_plans.status = "completed" THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN weekly_plans.status IN ("plan_pending","execution_pending") THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN weekly_plans.status = "rejected" THEN 1 ELSE 0 END) as rejected
            ')
            ->groupBy('employees.id', 'employees.first_name', 'employees.last_name', 'employees.employee_number', 'employees.job_title', 'departments.name')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->first_name . ' ' . $r->last_name,
                'employee_number' => $r->employee_number,
                'position' => $r->job_title ?? '—',
                'department' => $r->department,
                'total_plans' => (int) $r->total_plans,
                'completed' => (int) $r->completed,
                'pending' => (int) $r->pending,
                'rejected' => (int) $r->rejected,
                'completion_rate' => $r->total_plans > 0 ? round(($r->completed / $r->total_plans) * 100, 1) : 0,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function byDepartment(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        $rows = WeeklyPlan::query()
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('
                COALESCE(departments.name, "Unassigned") as department,
                COUNT(*) as total_plans,
                SUM(CASE WHEN weekly_plans.status = "completed" THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN weekly_plans.status IN ("plan_pending","execution_pending") THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN weekly_plans.status = "rejected" THEN 1 ELSE 0 END) as rejected
            ')
            ->groupBy('department')
            ->get()
            ->map(fn ($r) => [
                'department' => $r->department,
                'total_plans' => (int) $r->total_plans,
                'completed' => (int) $r->completed,
                'pending' => (int) $r->pending,
                'rejected' => (int) $r->rejected,
                'completion_rate' => $r->total_plans > 0 ? round(($r->completed / $r->total_plans) * 100, 1) : 0,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function changeLogs(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        $logs = WeeklyPlanChangeLog::query()
            ->join('weekly_plans', 'weekly_plan_change_logs.weekly_plan_id', '=', 'weekly_plans.id')
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->leftJoin('users', 'weekly_plan_change_logs.changed_by', '=', 'users.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('
                weekly_plan_change_logs.field, weekly_plan_change_logs.old_value, weekly_plan_change_logs.new_value,
                users.name as changed_by_name, weekly_plan_change_logs.changed_at,
                employees.first_name, employees.last_name, weekly_plans.title, weekly_plans.week_start_date
            ')
            ->orderByDesc('weekly_plan_change_logs.changed_at')
            ->limit(50)
            ->get()
            ->map(fn ($r) => [
                'field' => $r->field,
                'old_value' => $r->old_value,
                'new_value' => $r->new_value,
                'changed_by' => $r->changed_by_name ?? '—',
                'changed_at' => $r->changed_at,
                'employee' => $r->first_name . ' ' . $r->last_name,
                'plan_title' => $r->title,
                'week_start' => $r->week_start_date,
            ]);

        return response()->json(['data' => $logs]);
    }

    public function topCompleters(): JsonResponse
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');

        $rows = WeeklyPlan::query()
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', $cid)
            ->whereYear('weekly_plans.week_start_date', $year)
            ->selectRaw('
                employees.id, employees.first_name, employees.last_name, employees.employee_number,
                employees.job_title, COALESCE(departments.name, "Unassigned") as department,
                COUNT(*) as total_plans,
                SUM(CASE WHEN weekly_plans.status = "completed" THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN weekly_plans.status = "rejected" THEN 1 ELSE 0 END) as rejected
            ')
            ->groupBy('employees.id', 'employees.first_name', 'employees.last_name', 'employees.employee_number', 'employees.job_title', 'departments.name')
            ->havingRaw('completed > 0')
            ->orderByDesc('completed')
            ->limit(10)
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => $r->first_name . ' ' . $r->last_name,
                'employee_number' => $r->employee_number,
                'position' => $r->job_title ?? '—',
                'department' => $r->department,
                'total_plans' => (int) $r->total_plans,
                'completed' => (int) $r->completed,
                'rejected' => (int) $r->rejected,
                'completion_rate' => $r->total_plans > 0 ? round(($r->completed / $r->total_plans) * 100, 1) : 0,
            ]);

        return response()->json(['data' => $rows]);
    }

    public function allPlans(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $year = (int) date('Y');
        $cid = session('current_company_id');
        $startDate = $request->query('start_date');
        $endDate = $request->query('end_date');

        $query = WeeklyPlan::query()
            ->select('weekly_plans.*')
            ->join('employees', 'weekly_plans.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->with(['employee.department', 'planApprover', 'executionApprover'])
            ->withCount(['days', 'changeLogs'])
            ->where('employees.company_id', $cid)
            ->when($startDate && $endDate, fn ($q) => $q->whereBetween('weekly_plans.week_start_date', [$startDate, $endDate]))
            ->when(!($startDate && $endDate), fn ($q) => $q->whereYear('weekly_plans.week_start_date', $year));

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('weekly_plans.title', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhere('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('departments.name', 'like', "%{$search}%");
            });
        }
        if ($request->filled('status')) {
            $query->where('weekly_plans.status', $request->status);
        }

        $this->applySort($query, $request, [
            'employee_name' => 'employees.last_name',
            'employee_number' => 'employees.employee_number',
            'department' => 'departments.name',
            'week_start' => 'weekly_plans.week_start_date',
            'week_end' => 'weekly_plans.week_end_date',
            'title' => 'weekly_plans.title',
            'status' => 'weekly_plans.status',
            'day_count' => 'days_count',
            'change_count' => 'change_logs_count',
        ], 'weekly_plans.week_start_date', 'desc');

        if ($response = $this->exportTable($request, clone $query, 'weekly_plan_details', [
            ['key' => 'employee_name', 'label' => __('Employee'), 'accessor' => fn ($row) => trim(($row->employee->first_name ?? '') . ' ' . ($row->employee->last_name ?? ''))],
            ['key' => 'department', 'label' => __('Department'), 'accessor' => fn ($row) => $row->employee->department->name ?? 'Unassigned'],
            ['key' => 'week_start', 'label' => __('Week Start'), 'accessor' => fn ($row) => $row->week_start_date?->format('Y-m-d')],
            ['key' => 'week_end', 'label' => __('Week End'), 'accessor' => fn ($row) => $row->week_end_date?->format('Y-m-d')],
            ['key' => 'title', 'label' => __('Title'), 'accessor' => fn ($row) => $row->title],
            ['key' => 'status', 'label' => __('Status'), 'accessor' => fn ($row) => $row->status],
            ['key' => 'day_count', 'label' => __('Days'), 'accessor' => fn ($row) => $row->days_count],
            ['key' => 'change_count', 'label' => __('Changes'), 'accessor' => fn ($row) => $row->change_logs_count],
        ])) {
            return $response;
        }

        $plans = $query->paginate(TableParams::perPage($request, 25));
        $plans->getCollection()->transform(function ($p) {
            return [
                'id' => $p->id,
                'employee_name' => trim(($p->employee?->first_name ?? '') . ' ' . ($p->employee?->last_name ?? '')),
                'department' => $p->employee?->department?->name ?? 'Unassigned',
                'week_start' => $p->week_start_date?->format('Y-m-d'),
                'week_end' => $p->week_end_date?->format('Y-m-d'),
                'title' => $p->title,
                'status' => $p->status,
                'plan_approved_by' => $p->planApprover?->name ?? '—',
                'execution_approved_by' => $p->executionApprover?->name ?? '—',
                'day_count' => $p->days_count,
                'change_count' => $p->change_logs_count,
            ];
        });

        return response()->json($plans);
    }
}
