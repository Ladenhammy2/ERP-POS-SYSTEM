<?php

namespace Modules\LoyaltyPromotions\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpOfflineAudit;
use Modules\LoyaltyPromotions\Models\LpSalePromotion;

class LoyaltyReportController extends Controller
{
    public function overview(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
        $pointValue = (float) ($program?->point_value ?? 0.01);

        $totalOutstandingPoints = (int) LpLoyaltyAccount::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->sum('current_balance');

        $totalLiability = round($totalOutstandingPoints * $pointValue, 2);

        // Net of clawbacks/restorals: a voided or returned sale must not
        // leave its earn/redeem on the totals. Mirrors lifetime_points —
        // positive manual adjustments count as issued, expiries don't
        // reduce "earned" (they have their own figure below).
        $earnRedeem = LpLoyaltyLedger::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->selectRaw("
                SUM(CASE
                    WHEN reason IN ('EARN','VOID_EARN','REFUND_EARN_REVERSAL') THEN delta
                    WHEN reason = 'MANUAL_ADJUSTMENT' AND delta > 0 THEN delta
                    ELSE 0 END) as net_earned,
                SUM(CASE
                    WHEN reason IN ('REDEEM','VOID_REDEEM','REFUND_REDEEM_RESTORAL') THEN delta
                    ELSE 0 END) as net_redeemed
            ")->first();

        $totalPointsEarned = max(0, (int) $earnRedeem->net_earned);
        $totalPointsRedeemed = abs((int) $earnRedeem->net_redeemed);

        $totalPointsExpired = abs((int) LpLoyaltyLedger::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('reason', 'EXPIRE')
            ->sum('delta'));

        $totalPromoDiscounts = (float) LpSalePromotion::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->sum('amount');

        $flaggedAuditsCount = LpOfflineAudit::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'FLAGGED')
            ->count();

        return response()->json([
            'data' => [
                'total_outstanding_points' => $totalOutstandingPoints,
                'total_financial_liability' => $totalLiability,
                'point_value' => $pointValue,
                'total_points_earned' => $totalPointsEarned,
                'total_points_redeemed' => $totalPointsRedeemed,
                'total_points_expired' => $totalPointsExpired,
                'total_promo_discounts_granted' => round($totalPromoDiscounts, 2),
                'flagged_audits_count' => $flaggedAuditsCount,
            ]
        ]);
    }

    public function audits(Request $request): JsonResponse
    {
        $query = LpOfflineAudit::query()->with('sale:id,invoice_no,grand_total,created_at');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        return response()->json($query->latest()->paginate($perPage));
    }

    public function resolveAudit(Request $request, LpOfflineAudit $audit): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:REVIEWED,RESOLVED'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $details = $audit->details_json ?: [];
        if (! empty($validated['note'])) {
            $details['resolution_note'] = $validated['note'];
            $details['resolved_by'] = auth()->user()?->name;
            $details['resolved_at'] = now()->toIso8601String();
        }

        $audit->update([
            'status' => $validated['status'],
            'details_json' => $details,
        ]);

        return response()->json(['message' => __('Audit status updated successfully'), 'data' => $audit]);
    }
}
