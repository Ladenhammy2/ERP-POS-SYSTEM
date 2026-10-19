<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;
use Modules\SystemMonitor\Models\SystemMetric;

/**
 * Chart series from sm_system_metrics — global rows (server) plus the
 * in-scope company rows (business counters) for the same window.
 */
class MetricsController extends Controller
{
    use ScopeCompanies;

    public function index(Request $request)
    {
        $minutes = min(max($request->integer('minutes', 60), 5), 24 * 60);
        $since = now()->subMinutes($minutes);
        $companies = $this->scopeCompanyIds($request);

        $global = SystemMetric::whereNull('company_id')
            ->where('captured_at', '>=', $since)
            ->orderBy('captured_at')
            ->get();

        $business = SystemMetric::whereNotNull('company_id')
            ->where('captured_at', '>=', $since)
            ->when($companies !== null, fn ($q) => $q->whereIn('company_id', $companies))
            ->orderBy('captured_at')
            ->get();

        $labels = $global->map(fn ($m) => $m->captured_at->format('H:i'))->values();

        $series = [
            'labels' => $labels,
            'server' => [
                'cpu' => $global->pluck('cpu_load_1'),
                'mem' => $global->pluck('mem_pct'),
                'disk' => $global->pluck('disk_used_pct'),
                'queue' => $global->pluck('queue_pending'),
                'resp_ms' => $global->pluck('resp_ms_avg'),
                'active_sessions' => $global->pluck('active_sessions'),
            ],
            // Business series keyed by company id → per-company lines.
            'business' => $business->groupBy('company_id')->map(fn ($rows) => [
                'labels' => $rows->map(fn ($m) => $m->captured_at->format('H:i'))->values(),
                'active_users' => $rows->pluck('active_users'),
                'open_registers' => $rows->pluck('open_registers'),
                'sales_last_min' => $rows->pluck('sales_last_min'),
            ]),
        ];

        return response()->json([
            'captured_at' => now()->toIso8601String(),
            'minutes' => $minutes,
            'series' => $series,
        ]);
    }
}
