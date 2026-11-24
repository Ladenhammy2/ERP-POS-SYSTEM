<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;

/**
 * "Terminals" = POS registers. An OPEN register whose cashier has a live
 * session is online; OPEN + stale session is idle; CLOSED is offline.
 */
class TerminalsController extends Controller
{
    use ScopeCompanies;

    public function index(Request $request)
    {
        $companies = $this->scopeCompanyIds($request);
        $branches = $this->scopeBranchIds($request);
        $activeCut = now()->subSeconds((int) config('systemmonitor.active_window_seconds', 300))->getTimestamp();

        $rows = DB::table('pos_registers as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('branches as b', 'b.id', '=', 'r.branch_id')
            ->leftJoin('companies as c', 'c.id', '=', 'r.company_id')
            // Cashier's freshest session drives the staleness check.
            ->leftJoin('sessions as s', function ($j) {
                $j->on('s.user_id', '=', 'r.user_id')
                    ->whereRaw('s.last_activity = (SELECT MAX(last_activity) FROM sessions WHERE user_id = r.user_id)');
            })
            ->when($companies !== null, fn ($q) => $q->whereIn('r.company_id', $companies))
            ->when($request->filled('status'), fn ($q) => $q->where('r.status', $request->string('status')))
            // OPEN first — portable across MySQL and SQLite (FIELD() is MySQL-only).
            ->orderByRaw("CASE WHEN r.status = 'OPEN' THEN 0 ELSE 1 END")
            ->orderByDesc('r.opened_at')
            ->select([
                'r.id', 'r.register_no', 'r.status', 'r.opened_at', 'r.closed_at',
                'r.opening_float', 'r.expected_cash', 'r.total_sales',
                'r.total_refunds', 'r.total_payouts', 'r.total_payins', 'r.variance',
                'u.name as cashier', 'u.id as cashier_id',
                'b.name as branch_name', 'c.name as company_name',
                's.last_activity as cashier_last_seen',
            ]);

        $this->applyBranchScope($rows, $branches, 'r.branch_id');

        $rows = $rows->limit(200)->get();

        return response()->json([
            'captured_at' => now()->toIso8601String(),
            'rows' => $rows->map(function ($r) use ($activeCut) {
                $live = $r->status === 'OPEN' && $r->cashier_last_seen !== null && $r->cashier_last_seen >= $activeCut;

                return [
                    'id' => $r->id,
                    'register_no' => $r->register_no,
                    'register_status' => $r->status,
                    // display status the page badges
                    'status' => $r->status !== 'OPEN' ? 'offline' : ($live ? 'online' : 'idle'),
                    'cashier' => $r->cashier,
                    'branch' => $r->branch_name ?? 'Company-level',
                    'company' => $r->company_name,
                    'opened_at' => $r->opened_at,
                    'closed_at' => $r->closed_at,
                    'opening_float' => $r->opening_float,
                    'expected_cash' => $r->expected_cash,
                    'total_sales' => $r->total_sales,
                    'total_refunds' => $r->total_refunds,
                    'total_payins' => $r->total_payins,
                    'total_payouts' => $r->total_payouts,
                    'variance' => $r->variance,
                    'cashier_last_seen' => $r->cashier_last_seen,
                    'cashier_last_seen_seconds' => $r->cashier_last_seen !== null
                        ? now()->getTimestamp() - $r->cashier_last_seen
                        : null,
                ];
            }),
        ]);
    }
}
