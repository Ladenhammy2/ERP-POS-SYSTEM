<?php

namespace Modules\LoyaltyPromotions\Services;

use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalesReturn;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;

class LoyaltyService
{
    /**
     * Commit loyalty transactions for a completed sale.
     */
    public function commitSale(
        Sale $sale,
        array $pricingResult,
        ?string $deviceId = null,
        ?string $idempotencyKey = null
    ): void {
        $customerId = $sale->customer_id;
        if (! $customerId) {
            return;
        }

        $companyId = (int) $sale->company_id;
        $loyaltyData = $pricingResult['loyalty'] ?? [];
        $pointsEarned = (int) ($loyaltyData['points_to_earn'] ?? 0);
        $pointsRedeemed = (int) ($loyaltyData['points_redeemed'] ?? 0);

        if ($pointsEarned <= 0 && $pointsRedeemed <= 0) {
            return;
        }

        DB::transaction(function () use ($sale, $companyId, $customerId, $pointsEarned, $pointsRedeemed, $deviceId, $idempotencyKey) {
            $account = LpLoyaltyAccount::getOrCreateForCustomer($customerId, $companyId);
            $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
            $expiryMonths = $program?->expiry_months ?? 12;

            // 1. Process redemption first (FIFO point deduction)
            if ($pointsRedeemed > 0) {
                $redeemKey = $idempotencyKey ? "{$idempotencyKey}:redeem" : "sale:{$sale->id}:redeem";

                LpLoyaltyLedger::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'account_id' => $account->id,
                    'delta' => -$pointsRedeemed,
                    'reason' => 'REDEEM',
                    'order_id' => $sale->id,
                    'device_id' => $deviceId,
                    'idempotency_key' => $redeemKey,
                    'notes' => "Redeemed {$pointsRedeemed} points on invoice {$sale->invoice_no}",
                    'created_by' => $sale->created_by,
                    'created_at' => now(),
                ]);

                // Consume remaining from oldest earn entries (FIFO)
                $needed = $pointsRedeemed;
                $earnRows = LpLoyaltyLedger::withoutGlobalScopes()
                    ->where('account_id', $account->id)
                    ->where('reason', 'EARN')
                    ->where('remaining', '>', 0)
                    ->orderBy('created_at')
                    ->lockForUpdate()
                    ->get();

                foreach ($earnRows as $row) {
                    if ($needed <= 0) break;
                    $deduct = min((int) $row->remaining, $needed);
                    $row->decrement('remaining', $deduct);
                    $needed -= $deduct;
                }

                $account->decrement('current_balance', $pointsRedeemed);
            }

            // 2. Process points earned
            if ($pointsEarned > 0) {
                $earnKey = $idempotencyKey ? "{$idempotencyKey}:earn" : "sale:{$sale->id}:earn";
                $expiresAt = $expiryMonths > 0 ? now()->addMonths($expiryMonths) : null;

                LpLoyaltyLedger::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'account_id' => $account->id,
                    'delta' => $pointsEarned,
                    'reason' => 'EARN',
                    'order_id' => $sale->id,
                    'device_id' => $deviceId,
                    'idempotency_key' => $earnKey,
                    'expires_at' => $expiresAt,
                    'remaining' => $pointsEarned,
                    'notes' => "Earned {$pointsEarned} points on invoice {$sale->invoice_no}",
                    'created_by' => $sale->created_by,
                    'created_at' => now(),
                ]);

                $account->increment('current_balance', $pointsEarned);
                $account->increment('lifetime_points', $pointsEarned);
            }

            // Update qualifying spend and last activity
            $qualifyingSpend = (float) ($sale->net_subtotal ?? 0);
            $account->increment('lifetime_spent', $qualifyingSpend);
            $account->update(['last_activity_at' => now()]);

            // Recalculate tier
            $this->evaluateCustomerTier($account);
        });
    }

    /**
     * Reverse earned and redeemed points on a sales return.
     */
    public function reverseReturn(Sale $sale, SalesReturn $return, float $returnedNetRatio, float $returnedDiscountRatio): void
    {
        $customerId = $sale->customer_id;
        if (! $customerId) {
            return;
        }

        $companyId = (int) $sale->company_id;
        $account = LpLoyaltyAccount::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->first();

        if (! $account) {
            return;
        }

        DB::transaction(function () use ($sale, $return, $companyId, $account, $returnedNetRatio, $returnedDiscountRatio) {
            $origEarned = (int) ($sale->loyalty_points_earned ?? 0);
            $origRedeemed = (int) ($sale->loyalty_points_redeemed ?? 0);

            // 1. Reverse earned points proportional to returned net
            if ($origEarned > 0 && $returnedNetRatio > 0) {
                $pointsToClawback = (int) round($origEarned * min(1.0, $returnedNetRatio));
                if ($pointsToClawback > 0) {
                    LpLoyaltyLedger::withoutGlobalScopes()->create([
                        'company_id' => $companyId,
                        'account_id' => $account->id,
                        'delta' => -$pointsToClawback,
                        'reason' => 'REFUND_EARN_REVERSAL',
                        'order_id' => $sale->id,
                        'idempotency_key' => "return:{$return->id}:clawback",
                        'notes' => "Clawed back {$pointsToClawback} points for return #{$return->return_number}",
                        'created_by' => auth()->id(),
                        'created_at' => now(),
                    ]);

                    $account->decrement('current_balance', $pointsToClawback);
                    $account->decrement('lifetime_points', $pointsToClawback);
                }
            }

            // 2. Restore redeemed points proportional to returned ratio
            if ($origRedeemed > 0 && $returnedNetRatio > 0) {
                $pointsToRestore = (int) round($origRedeemed * min(1.0, $returnedNetRatio));
                if ($pointsToRestore > 0) {
                    LpLoyaltyLedger::withoutGlobalScopes()->create([
                        'company_id' => $companyId,
                        'account_id' => $account->id,
                        'delta' => $pointsToRestore,
                        'reason' => 'REFUND_REDEEM_RESTORAL',
                        'order_id' => $sale->id,
                        'idempotency_key' => "return:{$return->id}:restoral",
                        'remaining' => $pointsToRestore,
                        'expires_at' => now()->addMonths(12),
                        'notes' => "Restored {$pointsToRestore} redeemed points for return #{$return->return_number}",
                        'created_by' => auth()->id(),
                        'created_at' => now(),
                    ]);

                    $account->increment('current_balance', $pointsToRestore);
                }
            }

            $this->evaluateCustomerTier($account);
        });
    }

    /**
     * Reverse everything a sale posted — used when the document is consumed:
     * reverted to draft, converted to another document, or permanently
     * deleted. Net-aware: only the still-credited earn is clawed back and
     * only the still-consumed redeem is restored, so partial-return
     * reversals already applied are not counted twice. Idempotency keys are
     * sequence-suffixed so a complete→void→complete→void chain stays legal.
     */
    public function reverseSale(Sale $sale, string $memo): void
    {
        $customerId = $sale->customer_id;
        if (! $customerId) {
            return;
        }

        $companyId = (int) $sale->company_id;
        $account = LpLoyaltyAccount::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->first();
        if (! $account) {
            return;
        }

        DB::transaction(function () use ($sale, $companyId, $account, $memo) {
            $posted = LpLoyaltyLedger::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('order_id', $sale->id)
                ->whereIn('reason', [
                    'EARN', 'REFUND_EARN_REVERSAL', 'VOID_EARN',
                    'REDEEM', 'REFUND_REDEEM_RESTORAL', 'VOID_REDEEM',
                ])
                ->selectRaw("
                    SUM(CASE WHEN reason IN ('EARN','REFUND_EARN_REVERSAL','VOID_EARN') THEN delta ELSE 0 END) as net_earn,
                    SUM(CASE WHEN reason IN ('REDEEM','REFUND_REDEEM_RESTORAL','VOID_REDEEM') THEN delta ELSE 0 END) as net_redeem
                ")->first();

            // Earn rows are +delta, reversal rows −delta → net_earn is what
            // is still credited. Redeem rows are −delta, restorals +delta →
            // net_redeem ≤ 0; -net_redeem is what is still consumed.
            $clawback = max(0, (int) round((float) ($posted->net_earn ?? 0)));
            $unredeem = max(0, (int) round(-(float) ($posted->net_redeem ?? 0)));
            if ($clawback <= 0 && $unredeem <= 0) {
                return;
            }

            $seq = LpLoyaltyLedger::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('order_id', $sale->id)
                ->where('reason', 'VOID_EARN')
                ->count() + 1;

            if ($clawback > 0) {
                LpLoyaltyLedger::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'account_id' => $account->id,
                    'delta' => -$clawback,
                    'reason' => 'VOID_EARN',
                    'order_id' => $sale->id,
                    'idempotency_key' => "sale:{$sale->id}:void_earn:{$seq}",
                    'notes' => "{$memo} — clawed back {$clawback} points from {$sale->invoice_no}",
                    'created_by' => auth()->id(),
                    'created_at' => now(),
                ]);

                $account->decrement('current_balance', $clawback);
                $account->decrement('lifetime_points', $clawback);

                // Consume the sale's earn rows' `remaining` so FIFO
                // redemptions never draw from points that no longer exist.
                $toConsume = $clawback;
                foreach (LpLoyaltyLedger::withoutGlobalScopes()
                    ->where('company_id', $companyId)
                    ->where('order_id', $sale->id)
                    ->where('reason', 'EARN')
                    ->where('remaining', '>', 0)
                    ->orderBy('created_at')
                    ->lockForUpdate()
                    ->get() as $earnRow) {
                    if ($toConsume <= 0) {
                        break;
                    }
                    $deduct = min((int) $earnRow->remaining, $toConsume);
                    $earnRow->decrement('remaining', $deduct);
                    $toConsume -= $deduct;
                }
            }

            if ($unredeem > 0) {
                $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
                $expiryMonths = $program?->expiry_months ?? 12;
                LpLoyaltyLedger::withoutGlobalScopes()->create([
                    'company_id' => $companyId,
                    'account_id' => $account->id,
                    'delta' => $unredeem,
                    'reason' => 'VOID_REDEEM',
                    'order_id' => $sale->id,
                    'idempotency_key' => "sale:{$sale->id}:void_redeem:{$seq}",
                    'remaining' => $unredeem,
                    'expires_at' => $expiryMonths > 0 ? now()->addMonths($expiryMonths) : null,
                    'notes' => "{$memo} — restored {$unredeem} redeemed points from {$sale->invoice_no}",
                    'created_by' => auth()->id(),
                    'created_at' => now(),
                ]);

                $account->increment('current_balance', $unredeem);
            }

            // commitSale credits qualifying spend too — the voided sale no
            // longer counts toward it (a recommit re-adds it).
            $account->decrement('lifetime_spent', (float) ($sale->net_subtotal ?? 0));

            $this->evaluateCustomerTier($account);
        });
    }

    /**
     * Manually adjust points on an account.
     */
    public function manualAdjust(int $customerId, int $delta, string $reasonText, ?int $createdBy = null): LpLoyaltyLedger
    {
        $companyId = (int) session('current_company_id');

        return DB::transaction(function () use ($customerId, $companyId, $delta, $reasonText, $createdBy) {
            $account = LpLoyaltyAccount::getOrCreateForCustomer($customerId, $companyId);

            $ledger = LpLoyaltyLedger::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'account_id' => $account->id,
                'delta' => $delta,
                'reason' => 'MANUAL_ADJUSTMENT',
                'idempotency_key' => 'adjust:' . uniqid(),
                'expires_at' => $delta > 0 ? now()->addMonths(12) : null,
                'remaining' => $delta > 0 ? $delta : 0,
                'notes' => $reasonText,
                'created_by' => $createdBy ?: auth()->id(),
                'created_at' => now(),
            ]);

            $account->increment('current_balance', $delta);
            if ($delta > 0) {
                $account->increment('lifetime_points', $delta);
            }

            $this->evaluateCustomerTier($account);

            return $ledger;
        });
    }

    /**
     * Nightly sweep for expired points.
     */
    public function expirePoints(): int
    {
        $expiredCount = 0;
        $now = now();

        $rows = LpLoyaltyLedger::withoutGlobalScopes()
            ->where('reason', 'EARN')
            ->where('remaining', '>', 0)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $now)
            ->lockForUpdate()
            ->get();

        foreach ($rows as $row) {
            $rem = (int) $row->remaining;
            if ($rem <= 0) continue;

            DB::transaction(function () use ($row, $rem, $now) {
                LpLoyaltyLedger::withoutGlobalScopes()->create([
                    'company_id' => $row->company_id,
                    'account_id' => $row->account_id,
                    'delta' => -$rem,
                    'reason' => 'EXPIRE',
                    'notes' => "Expired {$rem} unused points from batch #{$row->id}",
                    'created_at' => $now,
                ]);

                $row->update(['remaining' => 0]);

                LpLoyaltyAccount::withoutGlobalScopes()
                    ->where('id', $row->account_id)
                    ->decrement('current_balance', $rem);
            });

            $expiredCount++;
        }

        return $expiredCount;
    }

    /**
     * Evaluate and update tier for a single customer account.
     */
    public function evaluateCustomerTier(LpLoyaltyAccount $account): void
    {
        $companyId = $account->company_id;

        // Calculate qualifying spend in rolling 12 months
        $rollingSpend = (float) Sale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('customer_id', $account->customer_id)
            ->where('status', 'COMPLETED')
            ->where('sale_date', '>=', now()->subMonths(12)->toDateString())
            ->sum('net_subtotal');

        $eligibleTier = LpLoyaltyTier::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('threshold', '<=', $rollingSpend)
            ->orderByDesc('priority')
            ->first();

        if ($eligibleTier && (int) $account->tier_id !== (int) $eligibleTier->id) {
            $account->update(['tier_id' => $eligibleTier->id]);
        }
    }

    /**
     * Nightly recalculation of tiers across all customer accounts.
     */
    public function recalculateTiers(?int $companyId = null): int
    {
        $query = LpLoyaltyAccount::withoutGlobalScopes();
        if ($companyId) {
            $query->where('company_id', $companyId);
        }

        $count = 0;
        foreach ($query->cursor() as $account) {
            $this->evaluateCustomerTier($account);
            $count++;
        }

        return $count;
    }

    /**
     * Customer loyalty summary for POS or admin view.
     */
    public function getCustomerSummary(int $customerId, ?int $companyId = null): array
    {
        $companyId = $companyId ?: session('current_company_id');
        $customer = Customer::withoutGlobalScopes()->where('id', $customerId)->first();

        if (! $customer) {
            return ['error' => __('Customer not found')];
        }

        $account = LpLoyaltyAccount::getOrCreateForCustomer($customerId, (int) $companyId);
        $account->loadMissing('tier');

        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
        $pointValue = (float) ($program?->point_value ?? 0.01);
        $currentBalance = (int) $account->current_balance;
        $cashValue = round($currentBalance * $pointValue, 2);

        $recentLedger = LpLoyaltyLedger::withoutGlobalScopes()
            ->where('account_id', $account->id)
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
            ],
            'account' => [
                'id' => $account->id,
                'current_balance' => $currentBalance,
                'cash_value' => $cashValue,
                'lifetime_points' => (int) $account->lifetime_points,
                'lifetime_spent' => (float) $account->lifetime_spent,
                'last_activity_at' => $account->last_activity_at?->toIso8601String(),
                'tier' => $account->tier ? [
                    'id' => $account->tier->id,
                    'name' => $account->tier->name,
                    'earn_multiplier' => (float) $account->tier->earn_multiplier,
                    'color' => $account->tier->color,
                ] : null,
            ],
            'recent_transactions' => $recentLedger->map(fn ($r) => [
                'id' => $r->id,
                'delta' => (int) $r->delta,
                'reason' => $r->reason,
                'notes' => $r->notes,
                'expires_at' => $r->expires_at?->toIso8601String(),
                'created_at' => $r->created_at?->toIso8601String(),
            ]),
        ];
    }
}
