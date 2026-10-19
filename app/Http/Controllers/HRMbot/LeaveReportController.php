<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\Employee;

class LeaveReportController extends Controller
{
    public function charts(): JsonResponse
    {
        $year = (int) date('Y');

        // Monthly leave requests for current year
        $monthly = LeaveRequest::query()
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->where('employees.company_id', session('current_company_id'))
            ->whereYear('leave_requests.start_date', $year)
            ->selectRaw('MONTH(leave_requests.start_date) as month, leave_requests.status')
            ->get();

        $months = [];
        for ($i = 1; $i <= 12; $i++) {
            $monthName = date('M', mktime(0, 0, 0, $i, 1));
            $months[$i] = $monthName;
        }

        $monthlyData = [];
        for ($i = 1; $i <= 12; $i++) {
            $monthName = $months[$i];
            $rows = $monthly->where('month', $i);
            $monthlyData['total'][] = ['label' => $monthName, 'value' => $rows->count()];
            $monthlyData['approved'][] = ['label' => $monthName, 'value' => $rows->where('status', 'approved')->count()];
            $monthlyData['pending'][] = ['label' => $monthName, 'value' => $rows->where('status', 'pending')->count()];
            $monthlyData['rejected'][] = ['label' => $monthName, 'value' => $rows->where('status', 'rejected')->count()];
        }

        // Yearly leave requests (last 5 years)
        $yearlyRaw = LeaveRequest::query()
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->where('employees.company_id', session('current_company_id'))
            ->whereYear('leave_requests.start_date', '>=', $year - 4)
            ->selectRaw('YEAR(leave_requests.start_date) as yr, leave_requests.status')
            ->get();

        $yearlyData = [];
        for ($y = $year - 4; $y <= $year; $y++) {
            $rows = $yearlyRaw->where('yr', $y);
            $yearlyData['total'][] = ['label' => (string) $y, 'value' => $rows->count()];
            $yearlyData['approved'][] = ['label' => (string) $y, 'value' => $rows->where('status', 'approved')->count()];
            $yearlyData['pending'][] = ['label' => (string) $y, 'value' => $rows->where('status', 'pending')->count()];
            $yearlyData['rejected'][] = ['label' => (string) $y, 'value' => $rows->where('status', 'rejected')->count()];
        }

        $seriesMap = [
            'total' => ['name' => 'Total Requests', 'color' => '#6366f1'],
            'approved' => ['name' => 'Approved', 'color' => '#22c55e'],
            'pending' => ['name' => 'Pending', 'color' => '#f59e0b'],
            'rejected' => ['name' => 'Rejected', 'color' => '#ef4444'],
        ];

        $monthlySeries = [];
        $yearlySeries = [];
        foreach (['total', 'approved', 'pending', 'rejected'] as $key) {
            $monthlySeries[] = [
                'name' => $seriesMap[$key]['name'],
                'color' => $seriesMap[$key]['color'],
                'data' => $monthlyData[$key],
            ];
            $yearlySeries[] = [
                'name' => $seriesMap[$key]['name'],
                'color' => $seriesMap[$key]['color'],
                'data' => $yearlyData[$key],
            ];
        }

        return response()->json([
            'data' => [
                'monthly' => $monthlySeries,
                'yearly' => $yearlySeries,
            ],
        ]);
    }

    public function leaveBalanceSummary(): JsonResponse
    {
        $year = (int) date('Y');

        $balances = LeaveBalance::query()
            ->join('employees', 'leave_balances.employee_id', '=', 'employees.id')
            ->join('leave_types', 'leave_balances.leave_type_id', '=', 'leave_types.id')
            ->where('employees.company_id', session('current_company_id'))
            ->where('leave_balances.year', $year)
            ->selectRaw('
                leave_types.name as leave_type,
                leave_types.code as leave_code,
                SUM(leave_balances.allocated_days) as total_allocated,
                SUM(leave_balances.used_days) as total_used,
                SUM(leave_balances.carried_forward_days) as total_carried_forward,
                COUNT(DISTINCT leave_balances.employee_id) as employee_count
            ')
            ->groupBy('leave_types.id', 'leave_types.name', 'leave_types.code')
            ->get()
            ->map(function ($row) {
                return [
                    'leave_type' => $row->leave_type,
                    'leave_code' => $row->leave_code,
                    'total_allocated' => (float) $row->total_allocated,
                    'total_used' => (float) $row->total_used,
                    'total_carried_forward' => (float) $row->total_carried_forward,
                    'total_remaining' => (float) $row->total_allocated - (float) $row->total_used + (float) $row->total_carried_forward,
                    'employee_count' => (int) $row->employee_count,
                ];
            });

        return response()->json(['data' => $balances]);
    }

    public function leaveRequestStatistics(): JsonResponse
    {
        $year = (int) date('Y');

        $stats = LeaveRequest::query()
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->where('employees.company_id', session('current_company_id'))
            ->whereYear('leave_requests.start_date', $year)
            ->selectRaw('
                leave_requests.status,
                COUNT(*) as count,
                SUM(leave_requests.total_days) as total_days
            ')
            ->groupBy('leave_requests.status')
            ->get()
            ->keyBy('status');

        $leaveTypeStats = LeaveRequest::query()
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->join('leave_types', 'leave_requests.leave_type_id', '=', 'leave_types.id')
            ->where('employees.company_id', session('current_company_id'))
            ->whereYear('leave_requests.start_date', $year)
            ->selectRaw('
                leave_types.name as leave_type,
                leave_types.code as leave_code,
                COUNT(*) as count,
                SUM(leave_requests.total_days) as total_days
            ')
            ->groupBy('leave_types.id', 'leave_types.name', 'leave_types.code')
            ->get()
            ->map(function ($row) {
                return [
                    'leave_type' => $row->leave_type,
                    'leave_code' => $row->leave_code,
                    'count' => (int) $row->count,
                    'total_days' => (float) $row->total_days,
                ];
            });

        return response()->json([
            'data' => [
                'summary' => [
                    // Total counts every status — cancelled rows exist too.
                    'total' => (int) $stats->sum('count'),
                    'approved' => (int) ($stats->get('approved')?->count ?? 0),
                    'pending' => (int) ($stats->get('pending')?->count ?? 0),
                    'rejected' => (int) ($stats->get('rejected')?->count ?? 0),
                    'cancelled' => (int) ($stats->get('cancelled')?->count ?? 0),
                    'total_days' => (float) ($stats->sum('total_days') ?? 0),
                    'approved_days' => (float) ($stats->get('approved')?->total_days ?? 0),
                ],
                'by_leave_type' => $leaveTypeStats,
            ],
        ]);
    }

    public function topLeaveUsers(): JsonResponse
    {
        $year = (int) date('Y');

        $topUsers = LeaveRequest::query()
            ->join('employees', 'leave_requests.employee_id', '=', 'employees.id')
            ->leftJoin('departments', 'employees.department_id', '=', 'departments.id')
            ->where('employees.company_id', session('current_company_id'))
            ->whereYear('leave_requests.start_date', $year)
            ->where('leave_requests.status', 'approved')
            ->selectRaw('
                employees.id,
                employees.first_name,
                employees.last_name,
                employees.employee_number,
                employees.job_title,
                departments.name as department,
                SUM(leave_requests.total_days) as total_days,
                COUNT(*) as request_count
            ')
            ->groupBy('employees.id', 'employees.first_name', 'employees.last_name', 'employees.employee_number', 'employees.job_title', 'departments.name')
            ->orderByDesc('total_days')
            ->limit(10)
            ->get()
            ->map(function ($row) {
                return [
                    'id' => $row->id,
                    'name' => $row->first_name . ' ' . $row->last_name,
                    'employee_number' => $row->employee_number,
                    'position' => $row->job_title ?? '—',
                    'department' => $row->department ?? 'Unassigned',
                    'total_days' => (float) $row->total_days,
                    'request_count' => (int) $row->request_count,
                ];
            });

        return response()->json(['data' => $topUsers]);
    }
}
