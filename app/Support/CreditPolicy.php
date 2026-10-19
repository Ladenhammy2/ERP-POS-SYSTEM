<?php

namespace App\Support;

use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;

/**
 * Checkout credit enforcement.
 *
 * A COMPLETED sale with balance_due > 0 extends credit. customers.credit_limit
 * is the ceiling on (opening_balance + Σ unpaid balance_due); before this
 * policy the limit was only reported on, never enforced — and a walk-in
 * (customer_id = null) due sale created an unowned receivable.
 * Deactivated customers cannot take on NEW credit at all — the flag
 * freezes the account, bypassing pickers alone was never a guarantee
 * since a crafted request can still name the customer id.
 *
 * Must be called INSIDE the transaction that writes the sale: the customer
 * row is locked FOR UPDATE so two concurrent checkouts serialize on the
 * same available credit instead of both passing the check.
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
                'message' => "Customer {$customer->name} is inactive and cannot take on new credit.",
            ], 422));
        }

        // Deliberate grant — exact-match (F6): sales.manage does NOT
        // imply it; admins pass via the isAdmin() bypass.
        if (Auth::user()?->hasPermission('sales.credit_override')) {
            return;
        }

        if (! $customerId) {
            throw new HttpResponseException(response()->json([
                'customer_required' => true,
                'message' => 'A customer is required for unpaid or partially paid sales.',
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
            'message' => "Credit limit exceeded for {$customer->name}. Available credit: " . number_format($available, 2) . ".",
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
