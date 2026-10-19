<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use Illuminate\Http\JsonResponse;
use Modules\Superadmin\Models\SaAffiliate;
use Modules\Superadmin\Models\SaCommission;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSubscription;

/** Platform KPIs for the superadmin console landing tab. */
class DashboardController extends Controller
{
    public function index(): JsonResponse
    {
        $monthStart = now()->startOfMonth();

        $subscriptionsByStatus = SaSubscription::selectRaw('status, COUNT(*) as total')
            ->groupBy('status')->pluck('total', 'status');

        $expiringSoon = SaSubscription::whereIn('status', [SaSubscription::STATUS_ACTIVE, SaSubscription::STATUS_TRIAL])
            ->whereNotNull('ends_at')
            ->whereBetween('ends_at', [now(), now()->addDays(7)])
            ->count();

        $monthlyRevenue = SaPayment::where('status', SaPayment::STATUS_APPROVED)
            ->where('reviewed_at', '>=', $monthStart)
            ->sum('amount');

        $totalRevenue = SaPayment::where('status', SaPayment::STATUS_APPROVED)->sum('amount');

        // Approved-payments revenue trend, last 12 months — grouped in
        // PHP so the query stays driver-agnostic (sqlite in tests).
        $revenueTrend = SaPayment::where('status', SaPayment::STATUS_APPROVED)
            ->where('reviewed_at', '>=', now()->subMonths(11)->startOfMonth())
            ->get(['amount', 'reviewed_at'])
            ->groupBy(fn ($p) => $p->reviewed_at->format('Y-m'))
            ->map(fn ($rows) => (float) $rows->sum('amount'))
            ->sortKeys();

        return response()->json([
            'data' => [
                'businesses_total' => Company::count(),
                'businesses_active' => Company::where('is_active', true)->count(),
                'businesses_suspended' => Company::where('is_active', false)->count(),
                'registrations_this_month' => Company::where('created_at', '>=', $monthStart)->count(),
                'subscriptions' => $subscriptionsByStatus,
                'payments_pending' => SaPayment::where('status', SaPayment::STATUS_PENDING)->count(),
                'revenue_this_month' => (float) $monthlyRevenue,
                'revenue_total' => (float) $totalRevenue,
                'revenue_trend' => $revenueTrend,
                'expiring_in_7_days' => $expiringSoon,
                'affiliates' => SaAffiliate::where('is_active', true)->count(),
                'commissions_pending' => SaCommission::where('status', 'pending')->sum('amount'),
            ],
        ]);
    }
}
