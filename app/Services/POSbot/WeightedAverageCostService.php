<?php

namespace App\Services\POSbot;

use App\Models\POSbot\Product;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\ProductBatch;
use Illuminate\Support\Facades\DB;

class WeightedAverageCostService
{
    /**
     * Apply a purchase receipt to the product's weighted average cost.
     *
     * Formula:
     *   newWAC = (existingQty * existingWAC + receivedQty * netUnitCost)
     *            / (existingQty + receivedQty)
     *
     * The denominator is TOTAL company stock across every location —
     * weighted_average_cost lives on the product (one value per product),
     * so weighing a branch-scoped quantity against a company-wide average
     * corrupts the blend whenever stock spans more than one location.
     *
     * The product row is locked for the read-modify-write so concurrent
     * receipts serialize instead of overwriting each other's weight.
     *
     * @param int   $productId
     * @param float $receivedQty
     * @param float $netUnitCost
     * @return float The new weighted average cost.
     */
    public function applyReceipt(int $productId, float $receivedQty, float $netUnitCost): float
    {
        if ($receivedQty <= 0) {
            return $this->getCurrentWac($productId);
        }

        return DB::transaction(function () use ($productId, $receivedQty, $netUnitCost) {
            $product = Product::lockForUpdate()->find($productId);
            if (!$product) {
                return 0.0;
            }

            $existingQty = $this->getStockQuantity($productId);
            $existingWac = (float) $product->weighted_average_cost;

            // Oversold (negative) or empty stock holds no meaningful
            // valuation basis — the receipt restarts the average at its
            // own cost rather than blending against phantom quantities.
            if ($existingQty <= 0) {
                $newWac = $netUnitCost;
            } else {
                $totalValue = ($existingQty * $existingWac) + ($receivedQty * $netUnitCost);
                $newWac = $totalValue / ($existingQty + $receivedQty);
            }

            $product->weighted_average_cost = round($newWac, 4);
            $product->save();

            return (float) $product->weighted_average_cost;
        });
    }

    /**
     * Reverse a purchase receipt from the product's weighted average cost.
     * Used when a GRN is deleted.
     *
     * Formula:
     *   existingQty  = currentStock + reversedQty  (stock already subtracted)
     *   totalValue   = existingQty * currentWac
     *   removedValue = reversedQty * originalNetUnitCost
     *   remainingQty = existingQty - reversedQty
     *   newWac = remainingQty > 0 ? (totalValue - removedValue) / remainingQty : 0
     *
     * Same company-wide denominator as applyReceipt — the stored WAC is a
     * single per-product value, so the reversal basis must match the basis
     * it was computed on.
     *
     * @param int   $productId
     * @param float $reversedQty
     * @param float $originalNetUnitCost
     * @return float The new weighted average cost.
     */
    public function reverseReceipt(int $productId, float $reversedQty, float $originalNetUnitCost): float
    {
        if ($reversedQty <= 0) {
            return $this->getCurrentWac($productId);
        }

        return DB::transaction(function () use ($productId, $reversedQty, $originalNetUnitCost) {
            $product = Product::lockForUpdate()->find($productId);
            if (!$product) {
                return 0.0;
            }

            $currentStock = $this->getStockQuantity($productId);
            $existingQty = $currentStock + $reversedQty; // before reversal
            $currentWac = (float) $product->weighted_average_cost;

            $remainingQty = $existingQty - $reversedQty;
            if ($remainingQty <= 0) {
                $newWac = 0.0;
            } else {
                $totalValue = $existingQty * $currentWac;
                $removedValue = $reversedQty * $originalNetUnitCost;
                $remainingValue = $totalValue - $removedValue;
                $newWac = $remainingValue / $remainingQty;
            }

            $product->weighted_average_cost = round($newWac, 4);
            $product->save();

            return (float) $product->weighted_average_cost;
        });
    }

    /**
     * Recalculate the WAC from scratch using all batches holding stock.
     * Reconciliation / backfill path.
     *
     * For lot-tracked products (lot_batch_tracking = true) every
     * stock-moving sale deducts a specific batch (FEFO), so batch
     * quantities are authoritative and this figure is exact.
     *
     * For non-lot products sale lines may carry batch_id = NULL — those
     * deductions never touched a batch row, so Σ batch.current_quantity
     * can exceed real stock. The weighted average is still a valid
     * *estimate* (it equals the value under proportional consumption
     * across batches), but RecalculateWacCommand reports the divergence
     * so operators know which products are estimates, not reconstructions.
     *
     * @param int $productId
     * @return float
     */
    public function recalculate(int $productId): float
    {
        return DB::transaction(function () use ($productId) {
            $product = Product::lockForUpdate()->find($productId);
            if (!$product) {
                return 0.0;
            }

            $batches = ProductBatch::where('product_id', $productId)
                ->where('current_quantity', '>', 0)
                ->get(['current_quantity', 'unit_cost']);

            if ($batches->isEmpty()) {
                $product->weighted_average_cost = 0;
                $product->save();
                return 0.0;
            }

            $totalQty = 0;
            $totalValue = 0;
            foreach ($batches as $batch) {
                $qty = (float) $batch->current_quantity;
                $cost = (float) $batch->unit_cost;
                $totalQty += $qty;
                $totalValue += $qty * $cost;
            }

            $newWac = $totalQty > 0 ? $totalValue / $totalQty : 0;
            $product->weighted_average_cost = round($newWac, 4);
            $product->save();

            return (float) $product->weighted_average_cost;
        });
    }

    /**
     * Get the current weighted average cost for a product.
     */
    public function getCurrentWac(int $productId): float
    {
        $product = Product::find($productId);
        return $product ? (float) $product->weighted_average_cost : 0.0;
    }

    /**
     * Total company stock for a product across every stock location
     * (all branch rows plus the company-level NULL row) — the correct
     * weighting basis for a per-product WAC.
     */
    private function getStockQuantity(int $productId): float
    {
        return (float) MasterProductStock::where('product_id', $productId)->sum('quantity');
    }
}
