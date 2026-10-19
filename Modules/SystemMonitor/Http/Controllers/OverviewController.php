<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;
use Modules\SystemMonitor\Models\SystemAlert;
use Modules\SystemMonitor\Services\ProbeService;

/**
 * One-shot payload for the KPI row + server panel. All business counts
 * are role-scoped; server metrics are box-wide and labeled as such.
 */
class OverviewController extends Controller
{
    use ScopeCompanies;

    public function index(Request $request, ProbeService $probe)
    {
        $companies = $this->scopeCompanyIds($request);
        $branches = $this->scopeBranchIds($request);
        $activeCut = now()->subSeconds((int) config('systemmonitor.active_window_seconds', 300))->getTimestamp();

        // Online users — sessions joined to presence for the company the
        // session resolved into (membership fallback for never-pulsed rows).
        $sess = DB::table('sessions as s')
            ->leftJoin('sm_user_presence as p', 'p.session_id', '=', 's.id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->whereNotNull('s.user_id')
            ->where('s.last_activity', '>=', $activeCut);
        if ($companies !== null) {
            $sess->where(function ($q) use ($companies) {
                $q->whereIn('p.company_id', $companies)
                    ->orWhere(function ($q2) use ($companies) {
                        $q2->whereNull('p.id');
                        $this->whereSessionMember($q2, $companies, 's.user_id');
                    });
            });
        }
        // Branch restriction also hides never-pulsed rows (a session without
        // presence can't be attributed to a branch — fail closed).
        $this->applyBranchScope($sess, $branches, 'p.branch_id');
        $onlineUsers = (int) $sess->distinct()->count('s.user_id');

        // Open registers (the "shifts" card) — company-scoped.
        $registers = DB::table('pos_registers')->where('status', 'OPEN');
        if ($companies !== null) {
            $registers->whereIn('company_id', $companies);
        }
        $this->applyBranchScope($registers, $branches, 'branch_id');
        $openRegisters = (int) $registers->count();

        // Sales velocity + today's revenue.
        $sales = DB::table('sales')->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
        if ($companies !== null) {
            $sales->whereIn('company_id', $companies);
        }
        $this->applyBranchScope($sales, $branches, 'branch_id');
        $salesLastMin = (int) (clone $sales)->where('created_at', '>=', now()->subMinutes(5))->count();
        $revenueToday = (float) (clone $sales)->whereDate('sale_date', today())->sum('grand_total');

        // Terminals online = OPEN registers whose cashier has a live session.
        $online = DB::table('pos_registers as r')
            ->join('sessions as s', 's.user_id', '=', 'r.user_id')
            ->where('r.status', 'OPEN')
            ->where('s.last_activity', '>=', $activeCut);
        if ($companies !== null) {
            $online->whereIn('r.company_id', $companies);
        }
        $this->applyBranchScope($online, $branches, 'r.branch_id');
        $terminalsOnline = (int) $online->distinct()->count('r.id');

        $alerts = SystemAlert::where('status', 'open');
        if ($companies !== null) {
            $alerts->where(function ($q) use ($companies) {
                $q->whereIn('company_id', $companies)->orWhereNull('company_id');
            });
        }

        $queue = $probe->queue();
        $disk = $probe->disk();

        return response()->json([
            'captured_at' => now()->toIso8601String(),
            'kpis' => [
                'online_users' => $onlineUsers,
                'open_registers' => $openRegisters,
                'sales_per_min' => round($salesLastMin / 5, 1),
                'revenue_today' => $revenueToday,
                'terminals' => ['online' => $terminalsOnline, 'open' => $openRegisters],
                'open_alerts' => (int) $alerts->count(),
            ],
            'server' => [
                'load' => $probe->loadAvg(),          // null on Windows
                'memory' => $probe->memory(),          // null on Windows
                'disk' => $disk,
                'database' => $probe->database(),
                'queue' => $queue,
                'resp_ms_avg' => $probe->currentResponseTimeMs(),
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'env' => config('app.env'),
            ],
        ]);
    }
}
