<?php

namespace Modules\LoyaltyPromotions\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\POSbot\Customer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;
use Modules\LoyaltyPromotions\Services\LoyaltyService;
use Modules\LoyaltyPromotions\Services\PromotionService;

class LoyaltyPosApiController extends Controller
{
    public function __construct(
        private readonly PromotionService $promotionService,
        private readonly LoyaltyService $loyaltyService
    ) {}

    /**
     * Complete synchronization payload for the POS terminal (online and offline caching).
     */
    public function sync(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $branchId = $request->has('branch_id') ? (int) $request->input('branch_id') : session('current_branch_id');

        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
        $tiers = LpLoyaltyTier::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('priority')->get();
        $promotions = $this->promotionService->getActivePromotions($companyId, $branchId, 'pos');

        // Customer balances snapshot
        $accounts = LpLoyaltyAccount::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->with('tier:id,name,earn_multiplier,color')
            ->get(['id', 'customer_id', 'tier_id', 'current_balance']);

        return response()->json([
            'data' => [
                'synced_at' => now()->toIso8601String(),
                'program' => $program ? [
                    'is_active' => (bool) $program->is_active,
                    'program_name' => $program->program_name,
                    'earn_rate' => (float) $program->earn_rate,
                    'point_value' => (float) $program->point_value,
                    'min_points_to_redeem' => (int) $program->min_points_to_redeem,
                    'max_points_per_order' => $program->max_points_per_order ? (int) $program->max_points_per_order : null,
                    'max_discount_percentage' => (float) $program->max_discount_percentage,
                    'offline_max_points' => $program->offline_max_points ? (int) $program->offline_max_points : null,
                    'rounding_rule' => $program->rounding_rule,
                ] : null,
                'tiers' => $tiers->map(fn ($t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'threshold' => (float) $t->threshold,
                    'earn_multiplier' => (float) $t->earn_multiplier,
                    'color' => $t->color,
                ])->all(),
                'promotions' => $promotions,
                'customer_balances' => $accounts->mapWithKeys(fn ($a) => [
                    (string) $a->customer_id => [
                        'current_balance' => (int) $a->current_balance,
                        'tier_id' => $a->tier_id,
                        'tier_name' => $a->tier?->name,
                        'tier_multiplier' => (float) ($a->tier?->earn_multiplier ?? 1.0),
                        'tier_color' => $a->tier?->color,
                    ]
                ])->all(),
            ]
        ]);
    }

    /**
     * Fast customer points & tier lookup for POS.
     */
    public function lookupCustomer(Request $request): JsonResponse
    {
        $customerId = $request->input('customer_id');
        $phone = $request->input('phone');

        if (! $customerId && ! $phone) {
            return response()->json(['message' => __('customer_id or phone is required')], 422);
        }

        $customer = Customer::query();
        if ($customerId) {
            $customer->where('id', $customerId);
        } else {
            $customer->where('phone', $phone);
        }
        $cust = $customer->first();

        if (! $cust) {
            return response()->json(['message' => __('Customer not found')], 404);
        }

        return response()->json(['data' => $this->loyaltyService->getCustomerSummary($cust->id)]);
    }

    /**
     * Online promo code validation.
     */
    public function validateCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'customer_id' => ['nullable', 'integer'],
        ]);

        $res = $this->promotionService->validatePromoCode(
            $validated['code'],
            $validated['customer_id'] ?? null
        );

        if (! $res['valid']) {
            return response()->json(['message' => $res['message']], 422);
        }

        return response()->json(['data' => $res]);
    }
}
