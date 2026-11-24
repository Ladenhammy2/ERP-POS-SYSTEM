<?php

namespace Modules\LoyaltyPromotions\Services;

use App\Models\POSbot\Sale;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\LoyaltyPromotions\Models\LpPromoCode;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Modules\LoyaltyPromotions\Models\LpSaleItemDiscount;
use Modules\LoyaltyPromotions\Models\LpSalePromotion;

class PromotionService
{
    /**
     * Get active promotions formatted for the pricing engine or POS offline catalog.
     */
    public function getActivePromotions(?int $companyId = null, ?int $branchId = null, string $channel = 'pos'): array
    {
        $companyId = $companyId ?: session('current_company_id');

        $promos = LpPromotion::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'ACTIVE')
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })
            ->with(['codes' => fn ($q) => $q->where('is_active', true)])
            ->orderByDesc('priority')
            ->get();

        return $promos->filter(function ($p) use ($branchId, $channel) {
            // Scope check
            $scope = $p->scope_json;
            if (! empty($scope['branch_ids']) && $branchId !== null) {
                if (! in_array($branchId, (array) $scope['branch_ids'], false)) {
                    return false;
                }
            }
            if (! empty($scope['channels'])) {
                if (! in_array($channel, (array) $scope['channels'], true)) {
                    return false;
                }
            }
            return true;
        })->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'type' => $p->type,
            'status' => $p->status,
            'starts_at' => $p->starts_at?->toIso8601String(),
            'ends_at' => $p->ends_at?->toIso8601String(),
            'schedule_json' => $p->schedule_json,
            'scope_json' => $p->scope_json,
            'priority' => (int) $p->priority,
            'stack_group' => $p->stack_group,
            'exclusive' => (bool) $p->exclusive,
            'requires_code' => (bool) $p->requires_code,
            'min_tier_id' => $p->min_tier_id,
            'max_redemptions' => $p->max_redemptions,
            'redemptions_count' => (int) $p->redemptions_count,
            'max_per_customer' => $p->max_per_customer,
            'conditions_json' => $p->conditions_json,
            'effects_json' => $p->effects_json,
            'version' => (int) $p->version,
            'codes' => $p->codes->map(fn ($c) => [
                'id' => $c->id,
                'code' => $c->code,
                'single_use' => (bool) $c->single_use,
                'customer_id' => $c->customer_id,
                'expires_at' => $c->expires_at?->toIso8601String(),
            ])->values()->all(),
        ])->values()->all();
    }

    /**
     * Validate a promo code online.
     */
    public function validatePromoCode(string $code, ?int $customerId = null, ?int $companyId = null): array
    {
        $companyId = $companyId ?: session('current_company_id');
        $code = strtoupper(trim($code));

        $promoCode = LpPromoCode::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->where('is_active', true)
            ->with('promotion')
            ->first();

        if (! $promoCode || ! $promoCode->promotion) {
            return ['valid' => false, 'message' => __('Invalid promotion code.')];
        }

        $promo = $promoCode->promotion;
        if ($promo->status !== 'ACTIVE') {
            return ['valid' => false, 'message' => __('This promotion is no longer active.')];
        }

        if ($promoCode->expires_at && now()->gt($promoCode->expires_at)) {
            return ['valid' => false, 'message' => __('This promotion code has expired.')];
        }

        if ($promo->starts_at && now()->lt($promo->starts_at)) {
            return ['valid' => false, 'message' => __('This promotion has not started yet.')];
        }

        if ($promo->ends_at && now()->gt($promo->ends_at)) {
            return ['valid' => false, 'message' => __('This promotion has ended.')];
        }

        if ($promoCode->single_use && $promoCode->redemptions_count >= 1) {
            return ['valid' => false, 'message' => __('This single-use code has already been redeemed.')];
        }

        if ($promoCode->max_redemptions !== null && $promoCode->redemptions_count >= $promoCode->max_redemptions) {
            return ['valid' => false, 'message' => __('This code has reached its maximum redemptions limit.')];
        }

        if ($promoCode->customer_id && (int) $promoCode->customer_id !== (int) $customerId) {
            return ['valid' => false, 'message' => __('This promotion code is not valid for this customer.')];
        }

        return [
            'valid' => true,
            'code' => $promoCode->code,
            'promotion' => [
                'id' => $promo->id,
                'name' => $promo->name,
                'type' => $promo->type,
                'conditions' => $promo->conditions_json,
                'effects' => $promo->effects_json,
            ],
        ];
    }

    /**
     * Record promotion and line discounts applied on a completed sale.
     */
    public function recordPromotionRedemptions(Sale $sale, array $appliedPromotions): void
    {
        $companyId = (int) $sale->company_id;

        DB::transaction(function () use ($sale, $companyId, $appliedPromotions) {
            foreach ($appliedPromotions as $app) {
                $promoId = (int) $app['promotion_id'];
                $codeStr = $app['code'] ?? null;
                $promoCodeId = null;

                if ($codeStr) {
                    $codeRow = LpPromoCode::withoutGlobalScopes()
                        ->where('company_id', $companyId)
                        ->where('promotion_id', $promoId)
                        ->where('code', $codeStr)
                        ->first();

                    if ($codeRow) {
                        $promoCodeId = $codeRow->id;
                        $codeRow->increment('redemptions_count');
                    }
                }

                LpSalePromotion::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'sale_id' => $sale->id,
                    'promotion_id' => $promoId,
                    'promo_code_id' => $promoCodeId,
                    'code' => $codeStr,
                    'amount' => (float) ($app['amount'] ?? 0),
                    'label' => $app['name'] ?? __('Promotion'),
                    'created_at' => now(),
                ]);

                // Increment promotion redemptions counter
                LpPromotion::withoutGlobalScopes()
                    ->where('id', $promoId)
                    ->increment('redemptions_count');
            }

            // Record line-level item promo allocations
            foreach ($sale->items as $item) {
                if ((float) ($item->promotion_discount_amount ?? 0) > 0) {
                    LpSaleItemDiscount::withoutGlobalScopes()->create([
                        'company_id' => $companyId,
                        'sale_item_id' => $item->id,
                        'promotion_id' => $appliedPromotions[0]['promotion_id'] ?? 1,
                        'amount' => (float) $item->promotion_discount_amount,
                        'type' => 'PROMOTION_DISCOUNT',
                        'created_at' => now(),
                    ]);
                }
            }
        });
    }

    /**
     * Bulk generate promo codes for a promotion.
     */
    public function generatePromoCodes(int $promotionId, array $options): array
    {
        $companyId = (int) session('current_company_id');
        $count = min(1000, max(1, (int) ($options['count'] ?? 1)));
        $prefix = strtoupper(trim((string) ($options['prefix'] ?? '')));
        $length = max(4, min(16, (int) ($options['length'] ?? 8)));
        $singleUse = (bool) ($options['single_use'] ?? false);
        $maxRedemptions = isset($options['max_redemptions']) ? (int) $options['max_redemptions'] : null;
        $expiresAt = ! empty($options['expires_at']) ? $options['expires_at'] : null;

        $created = [];
        for ($i = 0; $i < $count; $i++) {
            $randomPart = strtoupper(Str::random($length - strlen($prefix)));
            $code = $prefix . $randomPart;

            $promoCode = LpPromoCode::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'promotion_id' => $promotionId,
                'code' => $code,
                'single_use' => $singleUse,
                'max_redemptions' => $maxRedemptions,
                'expires_at' => $expiresAt,
                'is_active' => true,
            ]);

            $created[] = $promoCode;
        }

        return $created;
    }

    /**
     * Simulate a promotion against historical completed sales.
     */
    public function simulatePromotion(array $promoData, int $days = 30): array
    {
        $companyId = (int) session('current_company_id');
        $pricingEngine = app('loyalty.pricing');

        $sales = Sale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('status', 'COMPLETED')
            ->where('sale_date', '>=', now()->subDays($days)->toDateString())
            ->with('items')
            ->limit(200)
            ->get();

        $qualifyingSalesCount = 0;
        $totalPotentialDiscount = 0.0;
        $totalOriginalRevenue = 0.0;

        $dummyPromo = [
            'id' => 999999,
            'name' => $promoData['name'] ?? 'Simulation Promo',
            'type' => $promoData['type'] ?? 'PERCENTAGE_DISCOUNT',
            'status' => 'ACTIVE',
            'priority' => 100,
            'conditions_json' => $promoData['conditions_json'] ?? [],
            'effects_json' => $promoData['effects_json'] ?? [],
        ];

        foreach ($sales as $sale) {
            $cart = $sale->items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'quantity' => (float) $item->quantity,
                'unit_price' => (float) $item->unit_price,
                'tax_rate' => (float) $item->tax_rate,
                'tax_type' => 'exclusive',
            ])->all();

            $res = $pricingEngine->price(
                cart: $cart,
                activePromotions: [$dummyPromo],
                precision: 2
            );

            $disc = (float) ($res['totals']['promo_discount_total'] ?? 0);
            if ($disc > 0.0001) {
                $qualifyingSalesCount++;
                $totalPotentialDiscount += $disc;
            }
            $totalOriginalRevenue += (float) $sale->grand_total;
        }

        return [
            'sampled_sales_count' => $sales->count(),
            'qualifying_sales_count' => $qualifyingSalesCount,
            'qualifying_percentage' => $sales->count() > 0 ? round(($qualifyingSalesCount / $sales->count()) * 100, 1) : 0,
            'total_potential_discount' => round($totalPotentialDiscount, 2),
            'total_original_revenue' => round($totalOriginalRevenue, 2),
            'projected_revenue_impact_percent' => $totalOriginalRevenue > 0 ? round(($totalPotentialDiscount / $totalOriginalRevenue) * 100, 2) : 0,
        ];
    }
}
