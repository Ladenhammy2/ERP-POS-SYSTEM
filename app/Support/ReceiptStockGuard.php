<?php

namespace App\Support;

use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\SaleItem;

/**
 * Decide whether stock received on a GRN (or a PO's GRNs) can be safely
 * reversed — i.e. whether any of those specific units have already been
 * sold.
 *
 * The naive check (`sale_items.product_id IN …`) blocked deletion whenever
 * ANY sale — draft, trashed, or a sale of stock from a completely
 * different receipt — touched the product. This version only counts
 * COMPLETED, non-deleted sales, and when the receipt line named a batch
 * it only counts sales drawn from that same batch at the same location.
 * Unnamed lines mint an implicit "GRN-{no}-{product}" batch on receipt,
 * and untracked products sell with batch_id NULL — both are covered.
 */
final class ReceiptStockGuard
{
    /**
     * @param  iterable  $items  GRN item rows (need product_id, batch_no,
     *                           goods_received_note_id)
     * @param  int|null  $branchId  the PO/GRN location
     */
    public static function soldFromReceipt(iterable $items, ?int $branchId): bool
    {
        $grnNumbers = [];

        foreach ($items as $item) {
            $sold = SaleItem::where('sale_items.product_id', $item->product_id)
                ->whereHas('sale', fn ($sale) => $sale
                    ->withoutGlobalScopes()
                    ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                    ->whereNull('sales.deleted_at'));

            $grnNo = $grnNumbers[$item->goods_received_note_id] ??= GoodsReceivedNote::withoutGlobalScopes()
                ->whereKey($item->goods_received_note_id)
                ->value('grn_number');

            // grn_items.batch_no stores the RESOLVED batch number —
            // "GRN-{grn}-{productId}" means the line was auto-named, i.e.
            // its stock has no user-visible batch identity; an unbatched
            // sale (batch_id NULL) could have drawn from it, so stay
            // conservative. Named and derived ("B1-GRN-…") batches match
            // precisely by id.
            $isAutoNamed = ! empty($item->batch_no)
                && $grnNo
                && $item->batch_no === "GRN-{$grnNo}-{$item->product_id}";

            $batchIds = ! empty($item->batch_no)
                ? ProductBatch::where('product_id', $item->product_id)
                    ->where('batch_number', $item->batch_no)
                    ->when($branchId, fn ($b) => $b->where('branch_id', $branchId))
                    ->pluck('id')
                : collect();

            if (! $isAutoNamed && $batchIds->isEmpty()) {
                continue; // No such batch — nothing could have been sold from it.
            }

            if ($isAutoNamed) {
                $sold->where(fn ($q) => $q->whereIn('batch_id', $batchIds)->orWhereNull('batch_id'));
            } else {
                $sold->whereIn('batch_id', $batchIds);
            }

            if ($sold->exists()) {
                return true;
            }
        }

        return false;
    }
}
