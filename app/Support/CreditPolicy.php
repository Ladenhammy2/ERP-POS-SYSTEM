<?php

namespace App\Support;

use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Checkout credit enforcement.
 *
 * A COMPLETED sale with balance_due > 0 extends credit. customers.credit_limit
 * is the ceiling on (opening_balance + Σ unpaid balance_due); a NULL limit
 * means unlimited. A walk-in (customer_id = null) due sale is rejected —
 * credit needs an identity. Deactivated customers cannot take on NEW
 * credit at all — the flag freezes the account; bypassing pickers alone
 * was never a guarantee since a crafted request can still name the
 * customer id.
 *
 * Must be called INSIDE the transaction that writes the sale: the customer
 * row is locked FOR UPDATE so two concurrent checkouts serialize on the
 * same available credit instead of both passing the check.
 *
 * The limit is a hard ceiling for EVERY account — no permission bypasses
 * it (the old sales.credit_override grant was removed: an admin blanket
 * grant made the limit decorative for exactly the accounts that sell the
 * most). The sanctioned override is raising the customer's credit_limit —
 * an audited master-data change — never a per-sale skip.
 */
class CreditPolicy
{
    /**
     * Assert that leaving $newBalanceDue outstanding on a completed sale is
     * within the customer's credit limit.
     *
     * @param  float  $previousDue   The sale's due before this write — an
     *                               edit that keeps or lowers an already
     *                               over-limit balance is a correction, not
     *                               new credit, and is allowed.
     */
    public static function assertCanExtend(
        ?int $customerId,
        float $newBalanceDue,
        ?int $excludeSaleId = null,
        float $previousDue = 0.0
    ): void {
        if ($newBalanceDue <= 0.0001) {
            return;
        }

        // Lock the customer row up-front — the inactive gate below needs it
        // loaded even for override holders.
        $customer = $customerId
            ? Customer::whereKey($customerId)->lockForUpdate()->first()
            : null;

        // A deactivated account is frozen: no NEW credit, period — not even
        // via sales.credit_override (reactivating is itself a permissioned,
        // audited act). Corrections that keep or lower an existing sale's
        // due are bookkeeping, not new credit, and stay allowed.
        if ($customer && ! $customer->is_active && $newBalanceDue > $previousDue + 0.0001) {
            throw new HttpResponseException(response()->json([
                'customer_inactive' => true,
                'message' => __('Customer :p1 is inactive and cannot take on new credit.', ['p1' => $customer->name]),
            ], 422));
        }

        if (! $customerId) {
            throw new HttpResponseException(response()->json([
                'customer_required' => true,
                'message' => __('A customer is required for unpaid or partially paid sales.'),
            ], 422));
        }

        if (! $customer || $customer->credit_limit === null) {
            // No configured limit = unlimited (same semantics as the reports).
            return;
        }

        $limit = (float) $customer->credit_limit;
        $outstanding = self::outstandingExcluding($customer, $excludeSaleId);

        $projected = $outstanding + $newBalanceDue;
        if ($projected <= $limit + 0.0001 || $projected <= $outstanding + $previousDue + 0.0001) {
            return;
        }

        $available = max(0.0, $limit - $outstanding);
        throw new HttpResponseException(response()->json([
            'credit_limit_exceeded' => true,
            'message' => __('Credit limit exceeded for :p1. Available credit: ', ['p1' => $customer->name]) . number_format($available, 2) . ".",
            'data' => [
                'credit_limit' => $limit,
                'outstanding' => $outstanding,
                'available' => $available,
                'requested' => $newBalanceDue,
            ],
        ], 422));
    }

    /**
     * opening_balance + unpaid due across ALL branches of the customer's
     * company — exposure is company-wide, so this must bypass the branch
     * scope a restricted cashier otherwise sees.
     */
    private static function outstandingExcluding(Customer $customer, ?int $excludeSaleId): float
    {
        return (float) $customer->opening_balance
            + (float) Sale::withoutGlobalScopes()
                ->where('company_id', $customer->company_id)
                ->where('customer_id', $customer->id)
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                ->whereNull('deleted_at')
                ->when($excludeSaleId, fn ($q) => $q->where('id', '!=', $excludeSaleId))
                ->sum('balance_due');
    }
}
