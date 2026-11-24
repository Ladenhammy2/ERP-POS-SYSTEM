<?php

namespace App\Console\Commands;

use App\Models\POSbot\Product;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\ProductBatch;
use App\Services\POSbot\WeightedAverageCostService;
use Illuminate\Console\Command;

class RecalculateWacCommand extends Command
{
    // scope-exempt: per-product keyed — product_id is tenant-unique; each recalculation stays inside that product's own company.

    protected $signature = 'wac:recalculate {--product-id= : Recalculate for a single product}';

    protected $description = 'Recalculate weighted average cost for all products (or a single product) from existing batch data';

    public function handle(WeightedAverageCostService $wacService): int
    {
        $productId = $this->option('product-id');

        if ($productId) {
            $product = Product::find($productId);
            if (!$product) {
                $this->error(__('Product #:p1 not found.', ['p1' => $productId]));
                return self::FAILURE;
            }
            $this->reportDivergence($product);
            $oldWac = (float) $product->weighted_average_cost;
            $newWac = $wacService->recalculate((int) $productId);
            $this->info(__('Product #:p1 (:p2): WAC :p3 -> :p4', ['p1' => $productId, 'p2' => $product->name, 'p3' => $oldWac, 'p4' => $newWac]));
            return self::SUCCESS;
        }

        $products = Product::all();
        $this->info(__('Recalculating WAC for :p1 products...', ['p1' => $products->count()]));

        $bar = $this->output->createProgressBar($products->count());
        $bar->start();

        $updated = 0;
        $diverged = [];
        foreach ($products as $product) {
            $divergence = $this->divergence($product);
            if (abs($divergence) > 0.0001) {
                $diverged[] = [$product, $divergence];
            }
            $oldWac = (float) $product->weighted_average_cost;
            $newWac = $wacService->recalculate($product->id);
            if (abs($newWac - $oldWac) > 0.0001) {
                $updated++;
            }
            $bar->advance();
        }

        $bar->finish();
        $this->newLine();
        $this->info(__('Done. :p1 product(s) had their WAC updated.', ['p1' => $updated]));

        // Non-lot products sell without batch attribution — their batch
        // totals can exceed real stock, so a recalculated WAC is an
        // estimate under proportional consumption, not a reconstruction.
        // Surface them instead of silently trusting the figure.
        foreach ($diverged as [$product, $divergence]) {
            $this->warn(sprintf(
                "Product #%d (%s): Σ batch qty vs stock qty diverges by %.4f%s — recalculated WAC is an estimate, not an exact reconstruction.",
                $product->id,
                $product->name,
                $divergence,
                $product->lot_batch_tracking ? '' : ' (lot_batch_tracking off)'
            ));
        }

        return self::SUCCESS;
    }

    private function reportDivergence(Product $product): void
    {
        $divergence = $this->divergence($product);
        if (abs($divergence) > 0.0001) {
            $this->warn(sprintf(
                "Batch quantities diverge from master stock by %.4f units — result is an estimate.%s",
                $divergence,
                $product->lot_batch_tracking ? '' : ' (lot_batch_tracking off)'
            ));
        }
    }

    /** Σ batch.current_quantity − Σ master_stock.quantity for the product. */
    private function divergence(Product $product): float
    {
        $batchQty = (float) ProductBatch::where('product_id', $product->id)
            ->where('current_quantity', '>', 0)
            ->sum('current_quantity');
        $stockQty = (float) MasterProductStock::where('product_id', $product->id)
            ->sum('quantity');

        return $batchQty - $stockQty;
    }
}
