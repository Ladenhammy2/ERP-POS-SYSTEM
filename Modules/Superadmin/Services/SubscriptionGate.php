<?php

namespace Modules\Superadmin\Services;

use App\Models\Branch;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use Illuminate\Support\Facades\DB;
use Modules\Superadmin\Models\SaSubscription;

/**
 * Package-limit and module-visibility enforcement, bound as
 * `superadmin.gating`. Core calls it through
 * ModuleController::enabled() (module filtering); the EnforceSubscription
 * middleware calls limitExceeded()/writable() on mutating requests.
 * Unbound when the module is absent → core behaves as before.
 */
class SubscriptionGate
{
    public function __construct(private SubscriptionService $service) {}

    /**
     * Intersect enabled module names with the company package's
     * `enabled_modules` (null = all modules). Companies with no
     * subscription keep everything (legacy installs).
     *
     * @param array<int, string> $names
     * @return array<int, string>
     */
    public function filterEnabled(array $names, ?int $companyId): array
    {
        // governingFor — a pending checkout never changes the module set
        // until its payment is approved.
        $subscription = $this->service->governingFor($companyId);
        $allowed = $subscription?->package?->enabled_modules;

        if (! is_array($allowed)) {
            return $names;
        }

        // The Superadmin module itself is platform-level — never gated.
        $allowed[] = 'Superadmin';

        return array_values(array_intersect($names, $allowed));
    }

    public function writable(?int $companyId): bool
    {
        return $this->service->writable($companyId);
    }

    /** Display status for the company's latest subscription. */
    public function effectiveStatus(?int $companyId): string
    {
        return $this->service->effectiveStatus($companyId);
    }

    /**
     * Has the company reached its package limit for a resource?
     * Returns a message string when blocked, null when allowed.
     */
    public function limitExceeded(?int $companyId, string $resource): ?string
    {
        // governingFor — a pending row has no billing window (null
        // starts_at/ends_at would make invoiceCount count every sale
        // ever) and its package limits don't apply until approved.
        $subscription = $this->service->governingFor($companyId);
        $package = $subscription?->package;
        $limit = $package?->limitFor($resource);

        if ($limit === null) {
            return null;
        }

        $count = match ($resource) {
            'branch' => Branch::where('company_id', $companyId)->count(),
            'user' => DB::table('company_user')->where('company_id', $companyId)->count(),
            'product' => Product::where('company_id', $companyId)->count(),
            'invoice' => $this->invoiceCount($subscription),
            default => 0,
        };

        if ($count < $limit) {
            return null;
        }

        return __('Your :package package allows at most :limit :resource(s). Upgrade your subscription to continue.', ['package' => $package->name, 'limit' => $limit, 'resource' => $resource]);
    }

    /**
     * Remaining slots for a limited resource — NULL means uncapped
     * (no subscription, or the package doesn't limit that resource).
     * Bulk-create paths (imports, offline-sync replay) bound their
     * batches against this instead of the boolean limitExceeded().
     */
    public function limitHeadroom(?int $companyId, string $resource): ?int
    {
        $subscription = $this->service->governingFor($companyId);
        $package = $subscription?->package;
        $limit = $package?->limitFor($resource);

        if ($limit === null) {
            return null;
        }

        $count = match ($resource) {
            'branch' => Branch::where('company_id', $companyId)->count(),
            'user' => DB::table('company_user')->where('company_id', $companyId)->count(),
            'product' => Product::where('company_id', $companyId)->count(),
            'invoice' => $this->invoiceCount($subscription),
            default => 0,
        };

        return max(0, $limit - $count);
    }

    /**
     * Storage cap in BYTES for the company's governing package —
     * `sa_packages.storage_limit_mb` × 1MiB. NULL = uncapped (no
     * subscription or no limit) — the same fail-open the row-count
     * limits use for legacy installs. Read by StorageUsage's quota.
     */
    public function storageLimitBytes(?int $companyId): ?int
    {
        $subscription = $this->service->governingFor($companyId);
        $mb = $subscription?->package?->storage_limit_mb;

        return $mb === null ? null : (int) $mb * 1048576;
    }

    /** Completed sales inside the current billing window. */
    private function invoiceCount(SaSubscription $subscription): int
    {
        $from = $subscription->starts_at ?? $subscription->created_at;
        $to = $subscription->status === SaSubscription::STATUS_TRIAL
            ? $subscription->trial_ends_at
            : $subscription->ends_at;

        return Sale::where('company_id', $subscription->company_id)
            ->where('status', '!=', 'DRAFT')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->count();
    }
}
