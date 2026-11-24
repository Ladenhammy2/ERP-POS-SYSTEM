<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmLifeStage;
use Modules\Crm\Models\CrmSource;

class ReportController extends Controller
{
    /**
     * Follow-up activity matrix per user (staff performance).
     */
    public function followupMatrix(Request $request): JsonResponse
    {
        $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $start = $request->get('start_date', now()->startOfMonth()->toDateString());
        $end = $request->get('end_date', now()->toDateString());
        $companyId = (int) session('current_company_id');

        $rows = DB::table('users as u')
            ->leftJoin('crm_followups as f', function ($join) use ($start, $end, $companyId, $request) {
                $join->on('u.id', '=', 'f.assigned_to')
                    ->where('f.company_id', $companyId)
                    ->whereBetween('f.start_datetime', ["{$start} 00:00:00", "{$end} 23:59:59"]);

                // DB::table bypasses model scopes — apply the user's branch
                // access (and validated ?branch_id=) on the joined rows.
                BranchScope::constrain($join, 'f.branch_id', $request, includeSharedRows: true);
            })
            // Company members only — via company_user or a branch of this
            // company. users.role is global, so `role = admin` would list
            // every tenant's admins in this company's report.
            ->where(function ($q) use ($companyId) {
                $q->whereExists(function ($sub) use ($companyId) {
                    $sub->from('company_user')
                        ->whereColumn('company_user.user_id', 'u.id')
                        ->where('company_user.company_id', $companyId);
                })->orWhereExists(function ($sub) use ($companyId) {
                    $sub->from('branch_user')
                        ->join('branches', 'branches.id', '=', 'branch_user.branch_id')
                        ->whereColumn('branch_user.user_id', 'u.id')
                        ->where('branches.company_id', $companyId);
                });
            })
            ->groupBy('u.id', 'u.name')
            ->select(
                'u.id as user_id',
                'u.name',
                DB::raw('COUNT(f.id) as total_followups'),
                DB::raw("SUM(CASE WHEN f.status = 'completed' THEN 1 ELSE 0 END) as completed_count"),
                DB::raw("SUM(CASE WHEN f.status = 'overdue' THEN 1 ELSE 0 END) as overdue_count"),
                DB::raw("SUM(CASE WHEN f.status = 'scheduled' THEN 1 ELSE 0 END) as scheduled_count"),
                DB::raw("SUM(CASE WHEN f.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled_count")
            )
            ->orderByDesc('total_followups')
            ->get();

        return response()->json(['data' => $rows, 'range' => ['start' => $start, 'end' => $end]]);
    }

    /**
     * Lead conversion rate by source.
     */
    public function conversionBySource(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $rows = DB::table('crm_sources as s')
            ->leftJoin('crm_leads_and_customers as l', function ($join) use ($companyId, $request) {
                $join->on('s.id', '=', 'l.source_id')->where('l.company_id', $companyId);

                BranchScope::constrain($join, 'l.branch_id', $request, includeSharedRows: true);
            })
            ->where('s.company_id', $companyId)
            ->groupBy('s.id', 's.name')
            ->select(
                's.id as source_id',
                's.name as source_name',
                DB::raw('COUNT(l.id) as total_contacts'),
                DB::raw("SUM(CASE WHEN l.type IN ('customer','both') THEN 1 ELSE 0 END) as converted_count"),
                DB::raw("ROUND(SUM(CASE WHEN l.type IN ('customer','both') THEN 1 ELSE 0 END) * 100.0 / NULLIF(COUNT(l.id),0), 2) as conversion_rate")
            )
            ->orderByDesc('total_contacts')
            ->get();

        return response()->json(['data' => $rows]);
    }

    /**
     * Pipeline stage velocity — deals per stage in display order.
     */
    public function pipeline(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $rows = DB::table('crm_life_stages as ls')
            ->leftJoin('crm_leads_and_customers as l', function ($join) use ($companyId, $request) {
                $join->on('ls.id', '=', 'l.life_stage_id')
                    ->where('l.company_id', $companyId)
                    ->where('l.type', 'lead');

                BranchScope::constrain($join, 'l.branch_id', $request, includeSharedRows: true);
            })
            ->where('ls.company_id', $companyId)
            ->groupBy('ls.id', 'ls.name', 'ls.display_order')
            ->select(
                'ls.id as stage_id',
                'ls.name as stage_name',
                'ls.display_order',
                DB::raw('COUNT(l.id) as total_deals')
            )
            ->orderBy('ls.display_order')
            ->get();

        return response()->json(['data' => $rows]);
    }
}
