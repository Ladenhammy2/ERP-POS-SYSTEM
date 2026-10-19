<?php

namespace Modules\Superadmin\Services;

use App\Models\Company;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSubscription;

/**
 * Subscription lifecycle — lookup, checkout, approval, expiry.
 */
class SubscriptionService
{
    /**
     * The company's live-or-latest subscription. Companies created before
     * the module was installed (or while it was absent) have none — the
     * service treats them as unrestricted so existing installs never lock
     * themselves out.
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
     * May this company write data right now? No subscription → unrestricted
     * (legacy installs); live or in-grace → allowed; expired → blocked.
     */
    public function writable(?int $companyId): bool
    {
        $subscription = $this->currentFor($companyId);
        if ($subscription === null) {
            return true;
        }

        return $subscription->isLive() || $subscription->inGrace();
    }

    /** Effective status for display: live | grace | expired | pending | cancelled | none. */
    public function effectiveStatus(?int $companyId): string
    {
        $subscription = $this->currentFor($companyId);
        if ($subscription === null) {
            return 'none';
        }
        if ($subscription->isLive()) {
            return $subscription->status === SaSubscription::STATUS_TRIAL ? 'trial' : 'live';
        }
        if ($subscription->inGrace()) {
            return 'grace';
        }

        return $subscription->status === SaSubscription::STATUS_PENDING
            ? 'pending'
            : 'expired';
    }

    /** Create a trial subscription for a newly registered company. */
    public function startTrial(Company $company, SaPackage $package): SaSubscription
    {
        $trialDays = (int) $package->trial_days;

        return SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_TRIAL,
            'starts_at' => now(),
            'trial_ends_at' => $trialDays > 0 ? now()->addDays($trialDays) : null,
        ]);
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

        // The subscription stays pending so the tenant can re-submit proof.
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
