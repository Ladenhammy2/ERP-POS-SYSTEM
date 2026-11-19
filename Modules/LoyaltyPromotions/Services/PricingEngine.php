<?php

namespace Modules\LoyaltyPromotions\Services;

use Carbon\Carbon;

/**
 * Pure calculation engine for Cart Pricing, Promotions & Customer Loyalty.
 *
 * Implements a deterministic 4-phase evaluation pipeline:
 *   Phase 1: Line-level discounts (% / fixed / tier discounts)
 *   Phase 2: Basket-level promotions (BOGO, bundles, cheapest free)
 *   Phase 3: Order-level promotions (order % / spend-X-save-Y, promo codes)
 *   Phase 4: Customer loyalty points redemption
 *
 * Enforces unit consumption tracking, floor caps, and largest-remainder
 * proportional discount allocation so lines, tax and totals reconcile to
 * the exact penny.
 */
class PricingEngine
{
    /**
     * Calculate price breakdown for a cart.
     *
     * @param array $cart Lines: [['id'=>..., 'product_id'=>..., 'sku'=>..., 'quantity'=>..., 'unit_price'=>..., 'cost_price'=>..., 'tax_rate'=>..., 'tax_type'=>..., 'manual_discount_type'=>..., 'manual_discount_value'=>...]]
     * @param array|null $customer Customer: ['id'=>..., 'tier_id'=>..., 'tier_multiplier'=>..., 'current_balance'=>...]
     * @param string|Carbon|null $now Reference timestamp
     * @param array $activePromotions Promos list matching tenant
     * @param array $enteredCodes Codes entered by cashier/customer
     * @param int $pointsToRedeem Points to redeem
     * @param array $loyaltyProgram Program settings
     * @param int $precision Currency decimal precision (default 2)
     * @param int|null $branchId Current branch
     * @param string $channel 'pos' or 'web'
     * @return array
     */
    public function price(
        array $cart,
        ?array $customer = null,
        mixed $now = null,
        array $activePromotions = [],
        array $enteredCodes = [],
        int $pointsToRedeem = 0,
        array $loyaltyProgram = [],
        int $precision = 2,
        ?int $branchId = null,
        string $channel = 'pos'
    ): array {
        $now = $now ? Carbon::parse($now) : Carbon::now();
        $enteredCodes = array_map('strtoupper', array_map('trim', $enteredCodes));

        // 1. Prepare normalized lines
        $lines = [];
        $grossSubtotal = 0.0;
        $manualDiscountTotal = 0.0;

        foreach ($cart as $index => $row) {
            $qty = max(0.0, (float) ($row['quantity'] ?? 0));
            $unitPrice = max(0.0, (float) ($row['unit_price'] ?? 0));
            $costPrice = isset($row['cost_price']) && $row['cost_price'] !== null ? max(0.0, (float) $row['cost_price']) : null;
            $grossBase = round($qty * $unitPrice, 4);

            $manualDiscType = strtoupper($row['manual_discount_type'] ?? 'NONE');
            $manualDiscVal = max(0.0, (float) ($row['manual_discount_value'] ?? 0));
            $manualDiscAmt = 0.0;

            if ($manualDiscType === 'PERCENTAGE') {
                $manualDiscAmt = min($grossBase, round($grossBase * ($manualDiscVal / 100), 4));
            } elseif ($manualDiscType === 'FIXED') {
                $manualDiscAmt = min($grossBase, round($manualDiscVal, 4));
            }

            $lines[$index] = [
                'id' => $row['id'] ?? ($index + 1),
                'product_id' => (int) ($row['product_id'] ?? 0),
                'category_id' => isset($row['category_id']) ? (int) $row['category_id'] : null,
                'sku' => (string) ($row['sku'] ?? ''),
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'cost_price' => $costPrice,
                'tax_rate' => max(0.0, (float) ($row['tax_rate'] ?? 0)),
                'tax_type' => strtolower($row['tax_type'] ?? 'exclusive'),
                'gross_base' => $grossBase,
                'manual_discount_amount' => $manualDiscAmt,
                'line_promo_discount' => 0.0,
                'allocated_order_discount' => 0.0,
                'allocated_loyalty_discount' => 0.0,
                'total_discount' => $manualDiscAmt,
                'net_base' => 0.0,
                'tax_amount' => 0.0,
                'line_total' => 0.0,
                'applied_promotions' => [],
                'available_units' => $qty, // for Phase 2 BOGO unit consumption
            ];

            $grossSubtotal += $grossBase;
            $manualDiscountTotal += $manualDiscAmt;
        }

        $appliedPromotions = [];

        // 2. Filter eligible promotions
        $eligible = $this->filterEligiblePromotions($activePromotions, $customer, $now, $enteredCodes, $branchId, $channel);

        // Sort eligible promos by priority DESC, id ASC
        usort($eligible, fn ($a, $b) => ($b['priority'] ?? 0) <=> ($a['priority'] ?? 0) ?: ($a['id'] ?? 0) <=> ($b['id'] ?? 0));

        // 3. Phase 1: Line-Level Promotions
        $exclusiveApplied = false;
        $stackGroupApplied = [];

        foreach ($eligible as $promo) {
            if ($exclusiveApplied) break;
            if (! in_array($promo['type'], ['PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT', 'TIER_DISCOUNT'], true)) {
                continue;
            }
            if ($this->isOrderLevel($promo)) {
                continue;
            }

            $group = $promo['stack_group'] ?? null;
            $lineDiscountSum = 0.0;
            $candidateLineDiscounts = [];

            foreach ($lines as $idx => $line) {
                if ($line['quantity'] <= 0) continue;
                if (! $this->lineMatchesConditions($line, $promo['conditions_json'] ?? [], true)) {
                    continue;
                }

                $availableBase = max(0.0, $line['gross_base'] - $line['manual_discount_amount'] - $line['line_promo_discount']);
                if ($availableBase <= 0.0001) continue;

                $disc = $this->calculateLineDiscount($line, $promo, $customer);
                $disc = min($disc, $availableBase);

                // Floor protection against cost price if provided
                if ($line['cost_price'] !== null && $line['cost_price'] > 0) {
                    $minFloor = $line['cost_price'] * $line['quantity'];
                    $maxAllowableDisc = max(0.0, $line['gross_base'] - $minFloor);
                    $disc = min($disc, $maxAllowableDisc);
                }

                if ($disc > 0.0001) {
                    $candidateLineDiscounts[$idx] = $disc;
                    $lineDiscountSum += $disc;
                }
            }

            if ($lineDiscountSum > 0.0001) {
                if ($group && isset($stackGroupApplied[$group])) {
                    // A higher priority promo in this stack group already applied
                    continue;
                }

                foreach ($candidateLineDiscounts as $idx => $disc) {
                    $lines[$idx]['line_promo_discount'] += $disc;
                    $lines[$idx]['applied_promotions'][] = [
                        'promotion_id' => $promo['id'],
                        'name' => $promo['name'],
                        'amount' => round($disc, $precision),
                        'type' => $promo['type'],
                    ];
                }

                if ($group) {
                    $stackGroupApplied[$group] = $lineDiscountSum;
                }
                if (! empty($promo['exclusive'])) {
                    $exclusiveApplied = true;
                }

                $appliedPromotions[] = [
                    'promotion_id' => $promo['id'],
                    'name' => $promo['name'],
                    'code' => $this->findMatchingCode($promo, $enteredCodes),
                    'amount' => round($lineDiscountSum, $precision),
                    'phase' => 1,
                    'type' => $promo['type'],
                ];
            }
        }

        // 4. Phase 2: Basket-Level Promotions (BOGO, Bundles, Cheapest Free)
        foreach ($eligible as $promo) {
            if ($exclusiveApplied) break;
            if (! in_array($promo['type'], ['BOGO', 'BUNDLE', 'CHEAPEST_FREE'], true)) {
                continue;
            }

            $group = $promo['stack_group'] ?? null;
            if ($group && isset($stackGroupApplied[$group])) {
                continue;
            }

            $p2Result = $this->evaluateBasketPromo($lines, $promo, $precision);

            if ($p2Result['discount_total'] > 0.0001) {
                $lines = $p2Result['lines'];
                if ($group) {
                    $stackGroupApplied[$group] = $p2Result['discount_total'];
                }
                if (! empty($promo['exclusive'])) {
                    $exclusiveApplied = true;
                }

                $appliedPromotions[] = [
                    'promotion_id' => $promo['id'],
                    'name' => $promo['name'],
                    'code' => $this->findMatchingCode($promo, $enteredCodes),
                    'amount' => round($p2Result['discount_total'], $precision),
                    'phase' => 2,
                    'type' => $promo['type'],
                ];
            }
        }

        // Compute subtotal after Phase 1 and 2
        $postP2Subtotal = 0.0;
        foreach ($lines as $line) {
            $postP2Subtotal += max(0.0, $line['gross_base'] - $line['manual_discount_amount'] - $line['line_promo_discount']);
        }

        // 5. Phase 3: Order-Level Promotions
        $orderPromoDiscount = 0.0;
        foreach ($eligible as $promo) {
            if ($exclusiveApplied) break;
            if (! $this->isOrderLevel($promo) && ! in_array($promo['type'], ['PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT'], true)) {
                continue;
            }
            if (! $this->isOrderLevel($promo)) {
                continue;
            }

            $group = $promo['stack_group'] ?? null;
            if ($group && isset($stackGroupApplied[$group])) {
                continue;
            }

            $cond = $promo['conditions_json'] ?? [];
            $minSpend = (float) ($cond['min_spend'] ?? 0);
            if ($postP2Subtotal < $minSpend - 0.0001) {
                continue;
            }

            $eff = $promo['effects_json'] ?? [];
            $disc = 0.0;
            if ($promo['type'] === 'PERCENTAGE_DISCOUNT' || isset($eff['percent'])) {
                $pct = (float) ($eff['percent'] ?? 0);
                $disc = round($postP2Subtotal * ($pct / 100), 4);
            } elseif ($promo['type'] === 'FIXED_DISCOUNT' || isset($eff['amount'])) {
                $disc = (float) ($eff['amount'] ?? 0);
            }

            $maxCap = isset($eff['max_discount']) && $eff['max_discount'] !== null ? (float) $eff['max_discount'] : null;
            if ($maxCap !== null && $maxCap > 0) {
                $disc = min($disc, $maxCap);
            }
            $disc = min($disc, max(0.0, $postP2Subtotal - $orderPromoDiscount));

            if ($disc > 0.0001) {
                $orderPromoDiscount += $disc;
                if ($group) {
                    $stackGroupApplied[$group] = $disc;
                }
                if (! empty($promo['exclusive'])) {
                    $exclusiveApplied = true;
                }

                $appliedPromotions[] = [
                    'promotion_id' => $promo['id'],
                    'name' => $promo['name'],
                    'code' => $this->findMatchingCode($promo, $enteredCodes),
                    'amount' => round($disc, $precision),
                    'phase' => 3,
                    'type' => $promo['type'],
                ];
            }
        }

        // Subtotal after Phase 3
        $postP3Subtotal = max(0.0, $postP2Subtotal - $orderPromoDiscount);

        // 6. Phase 4: Customer Loyalty Points Redemption
        $pointsRedeemed = 0;
        $loyaltyDiscount = 0.0;
        $loyaltyActive = (bool) ($loyaltyProgram['is_active'] ?? false);
        $pointValue = (float) ($loyaltyProgram['point_value'] ?? 0.01);
        $earnRate = (float) ($loyaltyProgram['earn_rate'] ?? 1.0);
        $minRedeem = (int) ($loyaltyProgram['min_points_to_redeem'] ?? 0);
        $maxPointsOrder = isset($loyaltyProgram['max_points_per_order']) && $loyaltyProgram['max_points_per_order'] !== null ? (int) $loyaltyProgram['max_points_per_order'] : null;
        $maxDiscPct = isset($loyaltyProgram['max_discount_percentage']) ? (float) $loyaltyProgram['max_discount_percentage'] : 100.0;
        $roundingRule = strtoupper($loyaltyProgram['rounding_rule'] ?? 'ROUND');

        if ($loyaltyActive && $customer && $pointsToRedeem > 0 && $pointValue > 0 && $postP3Subtotal > 0.0001) {
            $custBalance = (int) ($customer['current_balance'] ?? 0);
            $availablePoints = min($pointsToRedeem, $custBalance);

            if ($availablePoints >= $minRedeem) {
                if ($maxPointsOrder !== null && $maxPointsOrder > 0) {
                    $availablePoints = min($availablePoints, $maxPointsOrder);
                }

                $cashEquivalent = $availablePoints * $pointValue;
                $maxAllowableByPct = $postP3Subtotal * ($maxDiscPct / 100);
                $actualCashDisc = min($cashEquivalent, $postP3Subtotal, $maxAllowableByPct);

                if ($actualCashDisc > 0.0001) {
                    $loyaltyDiscount = round($actualCashDisc, $precision);
                    $pointsRedeemed = (int) ceil(round($loyaltyDiscount / $pointValue, 6));
                }
            }
        }

        // 7. Proportional Allocation of Order & Loyalty Discounts across lines
        $totalOrderLevelDisc = $orderPromoDiscount + $loyaltyDiscount;
        if ($totalOrderLevelDisc > 0.0001 && $postP2Subtotal > 0.0001) {
            $this->allocateOrderDiscount($lines, $orderPromoDiscount, $loyaltyDiscount, $postP2Subtotal, $precision);
        }

        // 8. Line Net & Tax Calculation
        $promoDiscountTotal = 0.0;
        $netSubtotal = 0.0;
        $taxTotal = 0.0;
        $grandTotal = 0.0;

        foreach ($lines as $idx => $line) {
            $totalLineDisc = $line['manual_discount_amount']
                + $line['line_promo_discount']
                + $line['allocated_order_discount']
                + $line['allocated_loyalty_discount'];

            $taxableBase = max(0.0, $line['gross_base'] - $totalLineDisc);
            $taxRate = $line['tax_rate'];
            $taxType = $line['tax_type'];

            if ($taxType === 'inclusive' && $taxRate > 0) {
                $netBase = $taxableBase / (1 + $taxRate / 100);
                $taxAmt = $taxableBase - $netBase;
                $lineTot = $taxableBase;
            } else {
                $netBase = $taxableBase;
                $taxAmt = $taxableBase * ($taxRate / 100);
                $lineTot = $netBase + $taxAmt;
            }

            $lines[$idx]['total_discount'] = round($totalLineDisc, $precision);
            $lines[$idx]['net_base'] = round($netBase, 4);
            $lines[$idx]['tax_amount'] = round($taxAmt, 4);
            $lines[$idx]['line_total'] = round($lineTot, $precision);

            $promoDiscountTotal += ($line['line_promo_discount'] + $line['allocated_order_discount']);
            $netSubtotal += $netBase;
            $taxTotal += $taxAmt;
            $grandTotal += $lineTot;
        }

        // 9. Customer Points Earning Calculation
        $pointsToEarn = 0;
        $tierMultiplier = (float) ($customer['tier_multiplier'] ?? 1.0);
        if ($loyaltyActive && $earnRate > 0 && $netSubtotal > 0) {
            $rawEarn = $netSubtotal * $earnRate * $tierMultiplier;
            $pointsToEarn = match ($roundingRule) {
                'FLOOR' => (int) floor($rawEarn),
                'CEIL' => (int) ceil($rawEarn),
                default => (int) round($rawEarn),
            };
        }

        return [
            'lines' => array_map(function ($l) use ($precision) {
                unset($l['available_units']);
                $l['gross_base'] = round($l['gross_base'], $precision);
                $l['manual_discount_amount'] = round($l['manual_discount_amount'], $precision);
                $l['line_promo_discount'] = round($l['line_promo_discount'], $precision);
                $l['allocated_order_discount'] = round($l['allocated_order_discount'], $precision);
                $l['allocated_loyalty_discount'] = round($l['allocated_loyalty_discount'], $precision);
                $l['tax_amount'] = round($l['tax_amount'], $precision);
                $l['net_base'] = round($l['net_base'], $precision);
                return $l;
            }, array_values($lines)),
            'applied_promotions' => $appliedPromotions,
            'loyalty' => [
                'points_redeemed' => $pointsRedeemed,
                'redemption_discount' => round($loyaltyDiscount, $precision),
                'qualifying_spend' => round($netSubtotal, $precision),
                'tier_multiplier' => $tierMultiplier,
                'points_to_earn' => $pointsToEarn,
            ],
            'totals' => [
                'gross_subtotal' => round($grossSubtotal, $precision),
                'manual_discount_total' => round($manualDiscountTotal, $precision),
                'promo_discount_total' => round($promoDiscountTotal, $precision),
                'loyalty_discount_total' => round($loyaltyDiscount, $precision),
                'total_discounts' => round($manualDiscountTotal + $promoDiscountTotal + $loyaltyDiscount, $precision),
                'net_subtotal' => round($netSubtotal, $precision),
                'tax_total' => round($taxTotal, $precision),
                'grand_total' => round($grandTotal, $precision),
            ],
        ];
    }

    /**
     * Filter promotions eligible for this cart context.
     */
    private function filterEligiblePromotions(
        array $promotions,
        ?array $customer,
        Carbon $now,
        array $enteredCodes,
        ?int $branchId,
        string $channel
    ): array {
        $eligible = [];

        foreach ($promotions as $promo) {
            if (($promo['status'] ?? 'ACTIVE') !== 'ACTIVE') {
                continue;
            }

            // Starts at / ends at
            if (! empty($promo['starts_at']) && $now->lt(Carbon::parse($promo['starts_at']))) {
                continue;
            }
            if (! empty($promo['ends_at']) && $now->gt(Carbon::parse($promo['ends_at']))) {
                continue;
            }

            // Schedule check (days & hours)
            if (! empty($promo['schedule_json']) && is_array($promo['schedule_json'])) {
                $sched = $promo['schedule_json'];
                if (! empty($sched['days'])) {
                    // Carbon dayOfWeekIso: 1 (Mon) .. 7 (Sun)
                    if (! in_array($now->dayOfWeekIso, (array) $sched['days'], false)) {
                        continue;
                    }
                }
                if (! empty($sched['hours']) && is_array($sched['hours'])) {
                    $currentTime = $now->format('H:i');
                    $inHours = false;
                    foreach ($sched['hours'] as $h) {
                        $start = $h['start'] ?? '00:00';
                        $end = $h['end'] ?? '23:59';
                        if ($currentTime >= $start && $currentTime <= $end) {
                            $inHours = true;
                            break;
                        }
                    }
                    if (! $inHours) {
                        continue;
                    }
                }
            }

            // Scope check (branch_ids, channels)
            if (! empty($promo['scope_json']) && is_array($promo['scope_json'])) {
                $scope = $promo['scope_json'];
                if (! empty($scope['branch_ids']) && $branchId !== null) {
                    if (! in_array($branchId, (array) $scope['branch_ids'], false)) {
                        continue;
                    }
                }
                if (! empty($scope['channels'])) {
                    if (! in_array($channel, (array) $scope['channels'], true)) {
                        continue;
                    }
                }
            }

            // Global redemptions cap
            if (isset($promo['max_redemptions']) && $promo['max_redemptions'] !== null) {
                if (($promo['redemptions_count'] ?? 0) >= (int) $promo['max_redemptions']) {
                    continue;
                }
            }

            // Customer tier check
            if (! empty($promo['min_tier_id'])) {
                $custTierId = $customer['tier_id'] ?? null;
                if (! $custTierId || (int) $custTierId < (int) $promo['min_tier_id']) {
                    continue;
                }
            }

            // Code requirement check
            if (! empty($promo['requires_code'])) {
                $matchingCode = $this->findMatchingCode($promo, $enteredCodes);
                if (! $matchingCode) {
                    continue;
                }
            }

            $eligible[] = $promo;
        }

        return $eligible;
    }

    private function findMatchingCode(array $promo, array $enteredCodes): ?string
    {
        $codes = $promo['codes'] ?? [];
        if (is_array($codes) && ! empty($codes)) {
            foreach ($codes as $c) {
                $codeStr = is_array($c) ? ($c['code'] ?? '') : (string) $c;
                if (in_array(strtoupper(trim($codeStr)), $enteredCodes, true)) {
                    return strtoupper(trim($codeStr));
                }
            }
        }
        return null;
    }

    private function isOrderLevel(array $promo): bool
    {
        $cond = $promo['conditions_json'] ?? [];
        return isset($cond['min_spend']) || ($promo['scope'] ?? '') === 'order' || empty($cond['product_ids']) && empty($cond['category_ids']) && isset($cond['min_spend']);
    }

    private function lineMatchesConditions(array $line, array $conditions, bool $isLineLevel = false): bool
    {
        if (! empty($conditions['product_ids'])) {
            if (! in_array($line['product_id'], (array) $conditions['product_ids'], false)) {
                return false;
            }
        }
        if (! empty($conditions['category_ids']) && $line['category_id']) {
            if (! in_array($line['category_id'], (array) $conditions['category_ids'], false)) {
                return false;
            }
        }
        if ($isLineLevel && ! empty($conditions['min_quantity'])) {
            if ($line['quantity'] < (float) $conditions['min_quantity'] - 0.0001) {
                return false;
            }
        }
        return true;
    }

    private function calculateLineDiscount(array $line, array $promo, ?array $customer): float
    {
        $eff = $promo['effects_json'] ?? [];
        $qty = $line['quantity'];
        $unitPrice = $line['unit_price'];
        $gross = $qty * $unitPrice;

        if ($promo['type'] === 'PERCENTAGE_DISCOUNT' || isset($eff['percent'])) {
            $pct = (float) ($eff['percent'] ?? 0);
            return $gross * ($pct / 100);
        }

        if ($promo['type'] === 'FIXED_DISCOUNT' || isset($eff['amount'])) {
            $amt = (float) ($eff['amount'] ?? 0);
            // Amount off can be per-unit or total
            $perUnit = ! empty($eff['per_unit']);
            return $perUnit ? min($gross, $amt * $qty) : min($gross, $amt);
        }

        if ($promo['type'] === 'TIER_DISCOUNT') {
            $tierMultiplier = (float) ($customer['tier_multiplier'] ?? 1.0);
            $basePct = (float) ($eff['percent'] ?? 5);
            $pct = $basePct * $tierMultiplier;
            return $gross * ($pct / 100);
        }

        return 0.0;
    }

    /**
     * Basket-level evaluations: BOGO, Cheapest Free, Bundles.
     */
    private function evaluateBasketPromo(array $lines, array $promo, int $precision): array
    {
        $type = $promo['type'];
        $cond = $promo['conditions_json'] ?? [];
        $eff = $promo['effects_json'] ?? [];
        $discountTotal = 0.0;

        if ($type === 'BOGO') {
            $buyQty = max(1, (int) ($cond['buy_quantity'] ?? 1));
            $getQty = max(1, (int) ($eff['get_quantity'] ?? 1));
            $discountPct = (float) ($eff['discount_percent'] ?? 100); // 100 = free

            // Find matching trigger items and target items
            $triggerIndices = [];
            $targetIndices = [];

            foreach ($lines as $i => $line) {
                if ($line['available_units'] <= 0) continue;
                if (! $this->lineMatchesConditions($line, $cond)) continue;
                $triggerIndices[] = $i;
                $targetIndices[] = $i;
            }

            // Loop while enough trigger units can be consumed
            while (true) {
                // Count available trigger units
                $availTrigger = array_sum(array_map(fn ($i) => $lines[$i]['available_units'], $triggerIndices));
                if ($availTrigger < $buyQty) break;

                // Consume trigger units
                $needed = $buyQty;
                foreach ($triggerIndices as $ti) {
                    if ($needed <= 0) break;
                    $take = min($lines[$ti]['available_units'], (float) $needed);
                    $lines[$ti]['available_units'] -= $take;
                    $needed -= $take;
                }

                // Consume target units and apply discount
                $neededTarget = $getQty;
                foreach ($targetIndices as $ti) {
                    if ($neededTarget <= 0) break;
                    if ($lines[$ti]['available_units'] <= 0) continue;

                    $take = min($lines[$ti]['available_units'], (float) $neededTarget);
                    $lines[$ti]['available_units'] -= $take;
                    $neededTarget -= $take;

                    $disc = round($take * $lines[$ti]['unit_price'] * ($discountPct / 100), 4);
                    $lines[$ti]['line_promo_discount'] += $disc;
                    $lines[$ti]['applied_promotions'][] = [
                        'promotion_id' => $promo['id'],
                        'name' => $promo['name'],
                        'amount' => round($disc, $precision),
                        'type' => 'BOGO',
                    ];
                    $discountTotal += $disc;
                }

                if ($neededTarget == $getQty) {
                    // No target units were available to discount
                    break;
                }
            }
        } elseif ($type === 'CHEAPEST_FREE') {
            $minQty = max(2, (int) ($cond['min_quantity'] ?? 2));
            $freeCount = max(1, (int) ($eff['free_count'] ?? 1));

            // Collect all matching available units
            $unitList = [];
            foreach ($lines as $i => $line) {
                if ($line['available_units'] <= 0) continue;
                if (! $this->lineMatchesConditions($line, $cond)) continue;
                for ($u = 0; $u < (int) floor($line['available_units']); $u++) {
                    $unitList[] = ['line_idx' => $i, 'unit_price' => $line['unit_price']];
                }
            }

            if (count($unitList) >= $minQty) {
                // Sort by unit_price ASC
                usort($unitList, fn ($a, $b) => $a['unit_price'] <=> $b['unit_price']);

                for ($f = 0; $f < min($freeCount, count($unitList)); $f++) {
                    $freeUnit = $unitList[$f];
                    $i = $freeUnit['line_idx'];
                    $disc = $freeUnit['unit_price'];

                    $lines[$i]['available_units'] = max(0, $lines[$i]['available_units'] - 1);
                    $lines[$i]['line_promo_discount'] += $disc;
                    $lines[$i]['applied_promotions'][] = [
                        'promotion_id' => $promo['id'],
                        'name' => $promo['name'],
                        'amount' => round($disc, $precision),
                        'type' => 'CHEAPEST_FREE',
                    ];
                    $discountTotal += $disc;
                }
            }
        } elseif ($type === 'BUNDLE') {
            $bundleProducts = (array) ($cond['bundle_product_ids'] ?? []);
            $bundlePrice = (float) ($eff['bundle_price'] ?? 0);

            if (! empty($bundleProducts)) {
                // Check if all bundle items exist in cart
                $allPresent = true;
                $bundleLines = [];
                $bundleRegularTotal = 0.0;

                foreach ($bundleProducts as $pid) {
                    $found = false;
                    foreach ($lines as $i => $line) {
                        if ($line['product_id'] == $pid && $line['available_units'] >= 1) {
                            $bundleLines[] = $i;
                            $bundleRegularTotal += $line['unit_price'];
                            $found = true;
                            break;
                        }
                    }
                    if (! $found) {
                        $allPresent = false;
                        break;
                    }
                }

                if ($allPresent && $bundleRegularTotal > $bundlePrice) {
                    $saving = $bundleRegularTotal - $bundlePrice;
                    foreach ($bundleLines as $bi) {
                        $lines[$bi]['available_units'] = max(0, $lines[$bi]['available_units'] - 1);
                        $share = round($saving * ($lines[$bi]['unit_price'] / $bundleRegularTotal), 4);
                        $lines[$bi]['line_promo_discount'] += $share;
                        $lines[$bi]['applied_promotions'][] = [
                            'promotion_id' => $promo['id'],
                            'name' => $promo['name'],
                            'amount' => round($share, $precision),
                            'type' => 'BUNDLE',
                        ];
                    }
                    $discountTotal += $saving;
                }
            }
        }

        return [
            'lines' => $lines,
            'discount_total' => $discountTotal,
        ];
    }

    /**
     * Proportional allocation of Phase 3 Order Discount and Phase 4 Loyalty Discount
     * using the largest-remainder rounding rule.
     */
    private function allocateOrderDiscount(
        array &$lines,
        float $orderDiscount,
        float $loyaltyDiscount,
        float $subtotalBase,
        int $precision
    ): void {
        $scale = pow(10, $precision);
        $totalDisc = $orderDiscount + $loyaltyDiscount;

        $shares = [];
        $allocatedOrderSum = 0.0;
        $allocatedLoyaltySum = 0.0;

        foreach ($lines as $i => $line) {
            $lineNetBeforeOrder = max(0.0, $line['gross_base'] - $line['manual_discount_amount'] - $line['line_promo_discount']);
            $weight = $subtotalBase > 0 ? ($lineNetBeforeOrder / $subtotalBase) : 0;

            $rawOrder = $orderDiscount * $weight;
            $rawLoyalty = $loyaltyDiscount * $weight;

            $baseOrder = floor($rawOrder * $scale) / $scale;
            $baseLoyalty = floor($rawLoyalty * $scale) / $scale;

            $shares[$i] = [
                'line_net' => $lineNetBeforeOrder,
                'base_order' => $baseOrder,
                'remainder_order' => $rawOrder - $baseOrder,
                'base_loyalty' => $baseLoyalty,
                'remainder_loyalty' => $rawLoyalty - $baseLoyalty,
            ];

            $allocatedOrderSum += $baseOrder;
            $allocatedLoyaltySum += $baseLoyalty;
        }

        // Distribute order discount pennies
        $orderPennies = (int) round(($orderDiscount - $allocatedOrderSum) * $scale);
        if ($orderPennies > 0) {
            uasort($shares, fn ($a, $b) => $b['remainder_order'] <=> $a['remainder_order'] ?: $b['line_net'] <=> $a['line_net']);
            foreach (array_keys($shares) as $idx) {
                if ($orderPennies <= 0) break;
                $shares[$idx]['base_order'] += (1 / $scale);
                $orderPennies--;
            }
        }

        // Distribute loyalty discount pennies
        $loyaltyPennies = (int) round(($loyaltyDiscount - $allocatedLoyaltySum) * $scale);
        if ($loyaltyPennies > 0) {
            uasort($shares, fn ($a, $b) => $b['remainder_loyalty'] <=> $a['remainder_loyalty'] ?: $b['line_net'] <=> $a['line_net']);
            foreach (array_keys($shares) as $idx) {
                if ($loyaltyPennies <= 0) break;
                $shares[$idx]['base_loyalty'] += (1 / $scale);
                $loyaltyPennies--;
            }
        }

        // Apply back to lines
        foreach ($lines as $i => $line) {
            $lines[$i]['allocated_order_discount'] = $shares[$i]['base_order'] ?? 0.0;
            $lines[$i]['allocated_loyalty_discount'] = $shares[$i]['base_loyalty'] ?? 0.0;
        }
    }
}
