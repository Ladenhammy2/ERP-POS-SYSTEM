<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Models\CrmContact;
use Modules\Crm\Models\CrmFollowup;
use Modules\Crm\Models\CrmLifeStage;
use Modules\Crm\Models\CrmProposal;

class DashboardController extends Controller
{
    /**
     * Pipeline stats for the CRM dashboard / Kanban board.
     *
     * C4 — counts respect the assigned-only visibility tier: without
     * crm.view_all the user sees aggregates over their own contacts,
     * follow-ups and proposals, matching what the list endpoints return.
     */
    public function index(): JsonResponse
    {
        $user = Auth::user();
        $viewAll = $user?->hasPermission('crm.view_all') ?? false;

        $contacts = fn () => CrmContact::query()
            ->when(! $viewAll, function ($q) use ($user) {
                $q->where(fn ($w) => $w->where('assigned_to', $user?->id ?? 0)
                    ->orWhere('created_by', $user?->id ?? 0));
            });

        $followups = fn () => CrmFollowup::query()
            ->when(! $viewAll, function ($q) use ($user) {
                $q->where(fn ($w) => $w->where('assigned_to', $user?->id ?? 0)
                    ->orWhere('created_by', $user?->id ?? 0));
            });

        $proposals = fn () => CrmProposal::query()
            ->leftJoin('crm_leads_and_customers as contacts', 'crm_proposals.contact_id', '=', 'contacts.id')
            ->select('crm_proposals.*')
            ->when(! $viewAll, function ($q) use ($user) {
                $q->where(fn ($w) => $w->where('crm_proposals.created_by', $user?->id ?? 0)
                    ->orWhere('contacts.assigned_to', $user?->id ?? 0)
                    ->orWhere('contacts.created_by', $user?->id ?? 0));
            });

        $stages = CrmLifeStage::orderBy('display_order')->get();

        $counts = $contacts()->where('type', 'lead')
            ->select('life_stage_id', DB::raw('COUNT(*) as total'))
            ->groupBy('life_stage_id')
            ->pluck('total', 'life_stage_id');

        $pipeline = $stages->map(fn ($stage) => [
            'id' => $stage->id,
            'name' => $stage->name,
            'display_order' => $stage->display_order,
            'leads' => (int) ($counts[$stage->id] ?? 0),
        ]);

        return response()->json([
            'data' => [
                'pipeline' => $pipeline,
                'totals' => [
                    'leads' => $contacts()->where('type', 'lead')->count(),
                    'customers' => $contacts()->whereIn('type', ['customer', 'both'])->count(),
                    'converted_this_month' => $contacts()->where('contact_status', 'converted')
                        ->where('converted_at', '>=', now()->startOfMonth())->count(),
                    'followups_today' => $followups()->whereIn('status', ['scheduled', 'overdue'])
                        ->whereDate('start_datetime', '<=', now()->toDateString())->count(),
                    'followups_overdue' => $followups()->where('status', 'overdue')->count(),
                    'proposals_open' => $proposals()->whereIn('crm_proposals.status', ['draft', 'sent', 'revised'])->count(),
                ],
            ],
        ]);
    }
}
