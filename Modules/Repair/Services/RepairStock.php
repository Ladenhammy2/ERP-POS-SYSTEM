<?php

namespace Modules\Repair\Services;

use App\Models\POSbot\MasterProductStock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Repair\Models\RepJobPart;
use Modules\Repair\Models\RepJobSheet;

/**
 * Stock reservation for allocated job parts (R18).
 *
 * `allocated` = the unit is spoken for: `reserved_quantity` goes up so POS
 * sales can't sell it. On invoicing the reservation converts to a real
 * deduction; on removal/close/archive it releases.
 */
class RepairStock
{
    /**
     * Reserve `qty` of a tracked part at the job's branch.
     *
     * Runs inside the caller's transaction: the guarded UPDATE takes the
     * stock row lock, so concurrent allocations can't both win the last
     * unit — the loser throws and its transaction rolls back.
     */
    public static function reserve(RepJobPart $part, RepJobSheet $job): void
    {
        $product = $part->product;
        if (! $product?->track_stock) {
            return; // services and untracked parts hold no reservation
        }

        $qty = (float) $part->quantity;
        if ($qty <= 0) {
            return;
        }

        $stock = MasterProductStock::getOrCreateForProduct($part->product_id, $job->branch_id);

        if (! $stock->reserve($qty)) {
            throw ValidationException::withMessages([
                'parts' => __('Not enough free stock for :name — :available available (:qty requested, rest already reserved).', ['name' => $product->name, 'available' => (float) $stock->fresh()->available_quantity, 'qty' => $qty]),
            ]);
        }

        RepairAudit::log(
            'part_stock_reserved', $job,
            "{$job->job_sheet_no} — reserved {$qty} × {$product->name}",
            null,
            ['part_id' => $part->id, 'product_id' => $part->product_id, 'quantity' => $qty, 'available_after' => (float) $stock->available_quantity]
        );
    }

    /**
     * Reserve without throwing — for corrective flows (invoice void) where
     * a shortfall must not block the void itself. Returns false when free
     * stock can't cover the reservation; the caller may log and continue.
     */
    public static function tryReserve(RepJobPart $part, RepJobSheet $job): bool
    {
        try {
            self::reserve($part, $job);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    /** Release a part's reservation (removal, cancellation, conversion to `used`). */
    public static function release(RepJobPart $part, RepJobSheet $job): void
    {
        $product = $part->product;
        if (! $product?->track_stock) {
            return;
        }

        $qty = (float) $part->quantity;
        if ($qty <= 0) {
            return;
        }

        $stock = MasterProductStock::getOrCreateForProduct($part->product_id, $job->branch_id);
        $stock->releaseReservation($qty);

        RepairAudit::log(
            'part_stock_released', $job,
            "{$job->job_sheet_no} — released {$qty} × {$product->name}",
            null,
            ['part_id' => $part->id, 'product_id' => $part->product_id, 'quantity' => $qty, 'available_after' => (float) $stock->available_quantity]
        );
    }

    /**
     * Release every open reservation on a job (parts still `allocated` —
     * `estimated` never reserved, `used` was already released at billing).
     */
    public static function releaseAll(RepJobSheet $job): void
    {
        $job->parts()->where('status', 'allocated')->with('product')->get()
            ->each(fn (RepJobPart $part) => self::release($part, $job));
    }

    /**
     * Re-reserve parts that went back to `allocated` — used when an invoice
     * void returns their units to the shelf; keeping them reserved means
     * another sale can't walk off with the part the workshop still needs.
     */
    public static function reserveAllAllocated(RepJobSheet $job): void
    {
        $job->parts()->where('status', 'allocated')->with('product')->get()
            ->each(fn (RepJobPart $part) => self::tryReserve($part, $job));
    }

    /**
     * Units of `$productId` this job already holds in reserve — invoicing a
     * billed part must count them as available *to this job* (the stock is
     * unavailable to everyone else only because this job reserved it).
     */
    public static function reservedForJob(RepJobSheet $job, int $productId): float
    {
        return (float) $job->parts()
            ->where('product_id', $productId)
            ->where('status', 'allocated')
            ->sum('quantity');
    }
}
