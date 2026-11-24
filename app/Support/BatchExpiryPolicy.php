<?php

namespace App\Support;

use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * One expiry policy for every route that moves stock out through a sale:
 * expired stock never leaves the building.
 *
 * - An explicitly chosen batch must not be expired (assertSellable).
 * - Batch selection (FEFO) and POS batch pickers only see unexpired
 *   stock (scopeSellable).
 * - For batch-tracked products, a sale that can only be fulfilled from
 *   expired batches is refused (assertNotOnlyExpiredStock) — the batch
 *   must be written off via a stock adjustment instead.
 *
 * A batch is expired when expiry_date < today; a batch expiring today is
 * still sellable today.
 */
final class BatchExpiryPolicy
{
    /**
     * "Today" for expiry decisions is the company's calendar day, not the
     * server's — the dashboard widget already reports in company time, so
     * the blocking paths must agree with what staff see or a batch can
     * expire on the POS while still showing as expiring on the dashboard.
     * Console contexts without a company fall back to the app timezone.
     */
    public static function today(?int $companyId = null): \Carbon\Carbon
    {
        $companyId = $companyId ?? BranchScope::companyId();
        $timezone = $companyId
            ? (\App\Models\Company::withoutGlobalScopes()->find($companyId)?->timezone ?? config('app.timezone', 'UTC'))
            : config('app.timezone', 'UTC');

        return now($timezone)->startOfDay();
    }

    public static function isExpired(ProductBatch $batch): bool
    {
        return $batch->expiry_date !== null
            && $batch->expiry_date->lt(static::today());
    }

    /** Restrict a product_batches query to sellable (unexpired) stock. */
    public static function scopeSellable(Builder $query): Builder
    {
        $today = static::today();
        return $query->where(function ($q) use ($today) {
            $q->whereNull('expiry_date')
                ->orWhere('expiry_date', '>=', $today);
        });
    }

    /** Hard stop — an explicitly supplied batch must not be expired. */
    public static function assertSellable(?ProductBatch $batch, Product $product): void
    {
        if ($batch && static::isExpired($batch)) {
            throw new HttpResponseException(response()->json([
                'message' => "Batch {$batch->batch_number} for {$product->name} expired on {$batch->expiry_date->format('Y-m-d')}. Expired stock cannot be sold — write it off via a stock adjustment.",
            ], 422));
        }
    }

    /**
     * Expiry-tracked products must carry a date on every batch — an
     * undated batch on an expiry-tracked product never alerts and never
     * blocks, silently defeating the flag.
     */
    public static function assertExpiryRequired(Product $product, ?string $expiryDate): void
    {
        if ($product->expiry_tracking && empty($expiryDate)) {
            throw new HttpResponseException(response()->json([
                'message' => __(':p1 is expiry-tracked — every batch needs an expiry date.', ['p1' => $product->name]),
                'expiry_required' => true,
            ], 422));
        }
    }

    /**
     * For batch/expiry-tracked products whose request can only be covered
     * by expired stock at this location: refuse the sale so the expired
     * units are written off rather than sold.
     *
     * `expiry_tracking` counts even without `lot_batch_tracking` — every
     * inbound path creates batches, so "expiry-tracked" stock that went
     * through GRN/opening stock is batch-visible; letting it sell
     * unbatched would defeat the flag entirely.
     */
    public static function assertNotOnlyExpiredStock(Product $product, ?int $branchId, float $qty): void
    {
        if (!$product->lot_batch_tracking && !$product->expiry_tracking) {
            return;
        }

        $base = ProductBatch::where('product_id', $product->id)
            ->where('current_quantity', '>', 0)
            ->when(
                $branchId !== null,
                fn ($q) => $q->where('branch_id', $branchId),
                fn ($q) => $q->whereNull('branch_id')
            );

        $expired = (float) (clone $base)
            ->whereNotNull('expiry_date')
            ->where('expiry_date', '<', static::today())
            ->sum('current_quantity');

        if ($expired <= 0) {
            return;
        }

        // Refuse only when the request genuinely can't be covered without
        // expired units — total on-hand minus expired is what non-expired
        // stock (batched + any unbatched headroom) contributes. A plain
        // "sellable batch qty < qty" test over-blocks when unbatched
        // units exist.
        $onHand = (float) (MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)
            ->when($branchId !== null,
                fn ($q) => $q->where('branch_id', $branchId),
                fn ($q) => $q->whereNull('branch_id'))
            ->value('quantity') ?? 0);

        if ($onHand - $expired < $qty) {
            throw new HttpResponseException(response()->json([
                'message' => __('Only expired stock remains for :p1 at this location. Write it off via a stock adjustment before selling.', ['p1' => $product->name]),
            ], 422));
        }
    }
}
