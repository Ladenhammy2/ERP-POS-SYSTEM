<?php

namespace App\Models\POSbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class SaleItemBatch extends Model
{
    use BelongsToCompany;

    protected $table = 'sale_item_batches';

    protected $fillable = [
        'company_id',
        'sale_item_id',
        'batch_id',
        'quantity',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
    ];

    public function saleItem()
    {
        return $this->belongsTo(SaleItem::class);
    }

    public function batch()
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }

    /**
     * Persist the per-batch attribution for a sale line.
     * $splits = [['batch_id' => x, 'quantity' => y], ...] — empty rows and
     * zero quantities are skipped; a single-batch line records one row.
     */
    public static function recordFor(SaleItem $item, array $splits): void
    {
        foreach ($splits as $split) {
            $batchId = $split['batch_id'] ?? null;
            $qty = (float) ($split['quantity'] ?? 0);
            if (! $batchId || $qty <= 0) {
                continue;
            }
            static::create([
                'company_id' => $item->sale->company_id,
                'sale_item_id' => $item->id,
                'batch_id' => $batchId,
                'quantity' => $qty,
            ]);
        }
    }

    /**
     * Build one POS_SALE movement payload per consumed portion — every
     * lot's draw gets its own ledger row (a single first-batch row
     * misattributes multi-lot lines). Portions emit in FEFO order; the
     * unbatched remainder (splits covering less than the line) is emitted
     * last with batch_id null. $fields is the shared movement payload;
     * per-portion keys are merged over it.
     */
    public static function movementPayloads(array $splits, float $qty, float $masterAfter, array $fields): array
    {
        $payloads = [];
        $running = $masterAfter + $qty;
        $remaining = $qty;

        foreach ($splits as $split) {
            $portion = min((float) ($split['quantity'] ?? 0), $remaining);
            if ($portion <= 0) {
                continue;
            }
            $remaining -= $portion;
            $payloads[] = array_merge($fields, [
                'batch_id' => $split['batch_id'] ?? null,
                'original_qty' => $running,
                'quantity_delta' => -$portion,
                'new_qty' => $running -= $portion,
                'notes' => ($fields['notes'] ?? '') . (!empty($split['batch_number'])
                    ? ", Batch: {$split['batch_number']}" : ''),
            ]);
        }

        if ($remaining > 0.0001) {
            $payloads[] = array_merge($fields, [
                'batch_id' => null,
                'original_qty' => $running,
                'quantity_delta' => -$remaining,
                'new_qty' => $running - $remaining,
            ]);
        }

        return $payloads;
    }

    /**
     * Batch-stock restore for a sale line: returns each consumed portion
     * to the lot it actually came from. Legacy items (no split rows) fall
     * back to restoring the whole quantity into batch_id.
     */
    public static function restoreFrom(SaleItem $item): void
    {
        $splits = $item->batchSplits;
        if ($splits->isEmpty()) {
            if ($item->batch_id) {
                $batch = ProductBatch::find($item->batch_id);
                $batch?->addQuantity((float) $item->quantity);
            }

            return;
        }

        foreach ($splits as $split) {
            $split->batch?->addQuantity((float) $split->quantity);
        }
    }

    /**
     * Pro-rata allocation of a partial quantity across an item's splits —
     * e.g. returning 4 of a 10-unit line consumed 6+4 across two lots
     * returns 2.4 + 1.6. The last split absorbs the rounding remainder so
     * portions always sum exactly to $qty. Falls back to batch_id (or an
     * empty array when the line is unbatched).
     */
    public static function proportionalAllocations(SaleItem $item, float $qty): array
    {
        $splits = $item->batchSplits;
        if ($splits->isEmpty()) {
            return $item->batch_id && $qty > 0
                ? [['batch_id' => $item->batch_id, 'quantity' => $qty]]
                : [];
        }

        $total = (float) $item->quantity;
        if ($total <= 0 || $qty <= 0) {
            return [];
        }

        $allocations = [];
        $allocated = 0.0;
        $last = $splits->count() - 1;
        foreach ($splits->values() as $i => $split) {
            $portion = $i === $last
                ? $qty - $allocated // last split absorbs rounding remainder
                : round(((float) $split->quantity / $total) * $qty, 4);
            $allocated += $portion;
            if ($portion > 0) {
                $allocations[] = ['batch_id' => $split->batch_id, 'quantity' => $portion];
            }
        }

        return $allocations;
    }
}
