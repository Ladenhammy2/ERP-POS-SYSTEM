<?php

namespace Modules\Superadmin\Services;

use App\Models\Company;
use Illuminate\Database\UniqueConstraintViolationException;
use Modules\Superadmin\Models\SaCoupon;
use Modules\Superadmin\Models\SaCouponRedemption;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSubscription;

/**
 * Subscription lifecycle — lookup, checkout, approval, expiry.
 */
class SubscriptionService
{
    /**
     * The company's live-or-latest subscription — DISPLAY semantics
     * ("what was last requested"). Pending checkout rows are included so
     * the billing page can show the in-flight payment.
     * Companies created before the module was installed (or while it was
     * absent) have none — the service treats them as unrestricted so
     * existing installs never lock themselves out.
     */
    public function currentFor(?int $companyId): ?SaSubscription
    {
        if (! $companyId) {
            return null;
        }

        return SaSubscription::with('package')
            ->where('company_id', $companyId)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * The subscription that GOVERNS access — the latest row in a real
     * state (active | trial | expired). A pending row is an in-flight
     * payment request and a cancelled row is a dead attempt: neither is
     * billing state, and neither may shadow the last real plan (a
     * pending upgrade can't lock a paying tenant mid-review; a rejected
     * attempt must let the prior plan resurface).
     */
    public function governingFor(?int $companyId): ?SaSubscription
    {
        if (! $companyId) {
            return null;
        }

        // Real states outrank dead rows; within each tier, latest wins.
        // A cancelled-only company still governs as 'expired' (locked) —
        // never mistaken for a legacy no-subscription install.
        return SaSubscription::with('package')
            ->where('company_id', $companyId)
            ->orderByRaw(
                'CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END ASC',
                [SaSubscription::STATUS_PENDING, SaSubscription::STATUS_CANCELLED]
            )
            ->orderByDesc('id')
            ->first();
    }

    /** Is a checkout payment currently awaiting superadmin review? */
    public function hasPendingCheckout(?int $companyId): bool
    {
        if (! $companyId) {
            return false;
        }

        return SaSubscription::where('company_id', $companyId)
            ->where('status', SaSubscription::STATUS_PENDING)
            ->exists();
    }

    /**
     * May this company write data right now? No governing subscription →
     * unrestricted (legacy installs); live or in-grace → allowed;
     * expired → blocked. A pending checkout never blocks writes on its
     * own — read-only pending enforcement is expressed through
     * effectiveStatus(), not here.
     */
    public function writable(?int $companyId): bool
    {
        $subscription = $this->governingFor($companyId);
        if ($subscription === null) {
            return true;
        }

        return $subscription->isLive() || $subscription->inGrace();
    }

    /** Effective status for display: live | grace | expired | pending | none. */
    public function effectiveStatus(?int $companyId): string
    {
        $subscription = $this->governingFor($companyId);
        if ($subscription?->isLive()) {
            return $subscription->status === SaSubscription::STATUS_TRIAL ? 'trial' : 'live';
        }
        if ($subscription?->inGrace()) {
            return 'grace';
        }

        // A checkout awaiting review reads as 'pending' (read-only, not
        // full lockout) — even when an older expired row governs, so the
        // tenant that just paid isn't hit with the hard-expired screen
        // while their payment is in the queue.
        if ($this->hasPendingCheckout($companyId)) {
            return 'pending';
        }

        if ($subscription === null) {
            return 'none';
        }

        return 'expired';
    }

    /** Create a trial subscription for a newly registered company. */
    public function startTrial(Company $company, SaPackage $package): SaSubscription
    {
        // trial_ends_at is NEVER null — a null trial end reads as a
        // permanent trial under isLive(), so trial_days = 0 ("no trial")
        // would hand out free access forever. Zero days means the trial
        // ends at registration: the tenant gets the package's grace
        // window to pay, then locks like any expired subscription.
        $trialDays = max(0, (int) $package->trial_days);

        return SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_TRIAL,
            'starts_at' => now(),
            'trial_ends_at' => now()->addDays($trialDays),
        ]);
    }

    /**
     * Atomically consume one coupon use — a conditional UPDATE carrying
     * the same rules as isUsable(), PLUS a per-company ledger row
     * (SA-08): the unique (coupon_id, company_id) key makes "one
     * redemption per tenant" atomic, so neither a race nor a repeat
     * billing-cycle re-entry can redeem twice. On ledger collision the
     * increment is undone and false returned, leaving consistent state
     * even if the caller forgot its transaction.
     */
    public function consumeCoupon(SaCoupon $coupon, int $companyId, ?int $subscriptionId = null): bool
    {
        $consumed = (bool) SaCoupon::where('id', $coupon->id)
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(fn ($q) => $q->whereNull('max_uses')->orWhereColumn('used_count', '<', 'max_uses'))
            ->increment('used_count');

        if (! $consumed) {
            return false;
        }

        try {
            SaCouponRedemption::create([
                'coupon_id' => $coupon->id,
                'company_id' => $companyId,
                'subscription_id' => $subscriptionId,
            ]);
        } catch (UniqueConstraintViolationException) {
            SaCoupon::where('id', $coupon->id)
                ->where('used_count', '>', 0)
                ->decrement('used_count');

            return false;
        }

        return true;
    }

    /**
     * Return the coupon use a subscription held — decrement used_count,
     * drop the ledger row (a declined redemption doesn't bar a retry),
     * and clear coupon_id so a second release can't double-count.
     */
    private function releaseCoupon(SaSubscription $subscription): void
    {
        if (! $subscription->coupon_id) {
            return;
        }

        SaCoupon::where('id', $subscription->coupon_id)
            ->where('used_count', '>', 0)
            ->decrement('used_count');
        SaCouponRedemption::where('coupon_id', $subscription->coupon_id)
            ->where('company_id', $subscription->company_id)
            ->where('subscription_id', $subscription->id)
            ->delete();
        $subscription->update(['coupon_id' => null]);
    }

    /**
     * Cancel a pending subscription and release the coupon use it held.
     * The conditional update only fires once per row — the request that
     * actually flips the status owns the release, so concurrent
     * supersessions can't double-decrement a coupon.
     */
    public function cancelPending(SaSubscription $subscription): void
    {
        $cancelled = SaSubscription::whereKey($subscription->id)
            ->where('status', SaSubscription::STATUS_PENDING)
            ->update(['status' => SaSubscription::STATUS_CANCELLED]);

        if ($cancelled) {
            $this->releaseCoupon($subscription);
        }
    }

    /**
     * Record a pending checkout — a subscription parked on `pending` until
     * the offline payment proof is approved.
     */
    public function checkout(Company $company, SaPackage $package, ?int $couponId, float $discount, float $price): SaSubscription
    {
        return SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_PENDING,
            'coupon_id' => $couponId,
            'discount_amount' => $discount,
            'price_paid' => $price,
        ]);
    }

    /**
     * Approve a payment → activate the subscription for the package's
     * interval starting now (or extending from the current end date when
     * still live).
     */
    public function approvePayment(SaPayment $payment, int $reviewerId, ?string $note = null): void
    {
        $payment->update([
            'status' => SaPayment::STATUS_APPROVED,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
            'review_note' => $note,
        ]);

        $subscription = $payment->subscription()->with('package')->firstOrFail();
        $package = $subscription->package;

        $base = $subscription->ends_at && $subscription->ends_at->isFuture()
            ? $subscription->ends_at
            : now();

        $end = $package->interval === 'year'
            ? $base->copy()->addYear()
            : $base->copy()->addMonth();

        $subscription->update([
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => $end,
            'expiry_notice_stage' => 0,
        ]);
    }

    public function rejectPayment(SaPayment $payment, int $reviewerId, ?string $note = null): void
    {
        $payment->update([
            'status' => SaPayment::STATUS_REJECTED,
            'reviewed_by' => $reviewerId,
            'reviewed_at' => now(),
            'review_note' => $note,
        ]);

        // Cancel the rejected attempt's pending subscription so the
        // company's previous plan resurfaces — a declined upgrade must
        // not leave a live tenant permanently read-only behind a
        // checkout that will never complete. When the pending row is
        // the company's ONLY subscription (never had a plan), it stays
        // pending: cancelling it would leave zero rows, which the
        // service reads as a legacy install = unrestricted access.
        // A fresh checkout supersedes it anyway.
        $subscription = $payment->subscription;
        if ($subscription && $subscription->status === SaSubscription::STATUS_PENDING) {
            $hasPriorPlan = SaSubscription::where('company_id', $subscription->company_id)
                ->where('id', '!=', $subscription->id)
                ->whereNotIn('status', [SaSubscription::STATUS_PENDING, SaSubscription::STATUS_CANCELLED])
                ->exists();

            if ($hasPriorPlan) {
                $this->cancelPending($subscription);
            } else {
                // Pending row kept for gating, but a declined payment must
                // not burn the coupon use — release it so the tenant can
                // retry the same code on a corrected proof.
                $this->releaseCoupon($subscription);
            }
        }
    }

    /**
     * Daily sweep — flip live subscriptions past their end (and grace) to
     * `expired`, and return the ones that just expired for notifications.
     *
     * @return \Illuminate\Support\Collection<int, SaSubscription>
     */
    public function expireOverdue()
    {
        return SaSubscription::with(['package', 'company'])
            ->whereIn('status', [SaSubscription::STATUS_ACTIVE, SaSubscription::STATUS_TRIAL])
            ->get()
            ->filter(function (SaSubscription $sub) {
                if ($sub->isLive() || $sub->inGrace()) {
                    return false;
                }
                $sub->update(['status' => SaSubscription::STATUS_EXPIRED]);

                return true;
            })
            ->values();
    }

    /** Subscriptions expiring within N days (for warning mail), live only. */
    public function expiringIn(int $days)
    {
        return SaSubscription::with(['package', 'company'])
            ->whereIn('status', [SaSubscription::STATUS_ACTIVE, SaSubscription::STATUS_TRIAL])
            ->get()
            ->filter(fn (SaSubscription $sub) => $sub->isLive() && $sub->daysUntilExpiry() === $days)
            ->values();
    }
}
