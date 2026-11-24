<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\InvoiceDiscount;
use App\Models\POSbot\Product;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductBrand;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class ProductReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function movementExportColumns(): array
    {
        return [
            ['key' => 'created_at', 'label' => __('Date'), 'format' => 'datetime'],
            ['key' => 'movement_type', 'label' => __('Type')],
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'product_sku', 'label' => 'SKU'],
            ['key' => 'reference_no', 'label' => __('Reference')],
            ['key' => 'party_name', 'label' => __('Party')],
            ['key' => 'quantity_delta', 'label' => __('Qty Delta')],
            ['key' => 'new_qty', 'label' => __('New Qty')],
            ['key' => 'unit_cost', 'label' => __('Unit Cost'), 'format' => 'money'],
            ['key' => 'branch_name', 'label' => __('Branch')],
            ['key' => 'user_name', 'label' => __('User')],
        ];
    }

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'type', 'label' => __('Type')],
            ['key' => 'reference', 'label' => __('Reference')],
            ['key' => 'date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'category', 'label' => __('Category')],
            ['key' => 'branch', 'label' => __('Branch')],
            ['key' => 'party', 'label' => __('Party')],
            ['key' => 'quantity', 'label' => 'Qty'],
            ['key' => 'unit_price', 'label' => __('Unit Price'), 'format' => 'money'],
            ['key' => 'discount', 'label' => __('Discount'), 'format' => 'money'],
            ['key' => 'invoice_discount', 'label' => __('Invoice Discount'), 'format' => 'money'],
            ['key' => 'tax', 'label' => 'Tax', 'format' => 'money'],
            ['key' => 'line_total', 'label' => __('Line Total'), 'format' => 'money'],
            ['key' => 'profit', 'label' => __('Profit'), 'format' => 'money'],
        ];
    }
    /**
     * Build a base Product query filtered by category/brand/product_id.
     */
    protected function productQuery(Request $request)
    {
        $query = Product::query();
        if ($request->filled('category_id')) $query->where('category_id', $request->category_id);
        if ($request->filled('brand_id')) $query->where('brand_id', $request->brand_id);
        if ($request->filled('product_id')) $query->where('id', $request->product_id);
        return $query;
    }

    /**
     * Apply sale-level filters (date, branch, status, customer, sales person, price type)
     * to a SaleItem query via the sale relation.
     */
    protected function applySaleFilters(Request $request, $query)
    {
        return $query->whereHas('sale', function ($q) use ($request) {
            $request->get('status') ? $q->where('status', $request->get('status')) : $q->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            if ($request->filled('date_from')) $q->where('sale_date', '>=', $request->date_from);
            if ($request->filled('date_to')) $q->where('sale_date', '<=', $request->date_to);
            if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $q->where('branch_id', $request->branch_id); }
            if ($request->filled('customer_id')) $q->where('customer_id', $request->customer_id);
            if ($request->filled('sales_person_id')) $q->where('sales_person_id', $request->sales_person_id);
            if ($request->filled('price_type')) $q->where('price_type', $request->price_type);
        });
    }

    /**
     * Apply purchase-level filters (date, branch, supplier, status) to a
     * PurchaseOrderItem query via the purchaseOrder relation.
     */
    protected function applyPurchaseFilters(Request $request, $query)
    {
        $query->where('received_qty', '>', 0);

        return $query->whereHas('purchaseOrder', function ($q) use ($request) {
            if ($request->filled('date_from')) $q->where('order_date', '>=', $request->date_from);
            if ($request->filled('date_to')) $q->where('order_date', '<=', $request->date_to);
            if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $q->where('branch_id', $request->branch_id); }
            if ($request->filled('supplier_id')) $q->where('supplier_id', $request->supplier_id);
            if ($request->filled('po_status')) $q->where('status', $request->po_status);
        });
    }

    /**
     * Apply product-level filters (category, brand, product_id) to a query that
     * has a product relation (SaleItem, PurchaseOrderItem, StockMovement).
     */
    protected function applyProductRelationFilters(Request $request, $query)
    {
        if ($request->filled('product_id')) $query->where('product_id', $request->product_id);
        if ($request->filled('category_id')) $query->whereHas('product', fn ($q) => $q->where('category_id', $request->category_id));
        if ($request->filled('brand_id')) $query->whereHas('product', fn ($q) => $q->where('brand_id', $request->brand_id));
        return $query;
    }

    // -----------------------------------------------------------------------
    //  KPI Summary
    // -----------------------------------------------------------------------
    public function summary(Request $request): JsonResponse
    {
        // --- Product counts ---
        $productQuery = $this->productQuery($request);
        $totalProducts = (clone $productQuery)->count();
        $activeProducts = (clone $productQuery)->where('is_active', true)->count();
        $productIds = (clone $productQuery)->pluck('id')->toArray();

        // --- Sales aggregates ---
        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        if (!empty($productIds)) $saleQuery->whereIn('product_id', $productIds);

        $saleTotals = (clone $saleQuery)->selectRaw("
            COUNT(DISTINCT product_id) as products_sold,
            SUM(quantity) as qty_sold,
            SUM(net_base - " . InvoiceDiscount::saleItemShareSql() . ") as net_revenue,
            SUM(quantity * unit_cost) as cogs,
            SUM(discount_amount + " . InvoiceDiscount::saleItemShareSql() . ") as total_discounts
        ")->first();

        $netRevenue = (float) ($saleTotals->net_revenue ?? 0);
        $cogs = (float) ($saleTotals->cogs ?? 0);
        $grossProfit = $netRevenue - $cogs;
        $margin = $netRevenue > 0 ? ($grossProfit / $netRevenue) * 100 : 0;

        // --- Purchase aggregates ---
        $purchaseQuery = PurchaseOrderItem::query();
        $purchaseQuery = $this->applyPurchaseFilters($request, $purchaseQuery);
        if (!empty($productIds)) $purchaseQuery->whereIn('product_id', $productIds);

        $purchaseTotals = (clone $purchaseQuery)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->whereNull('purchase_orders.deleted_at')
            ->selectRaw("
            COUNT(DISTINCT product_id) as products_purchased,
            SUM(ordered_qty) as qty_ordered,
            SUM(received_qty) as qty_received,
            SUM((line_total - " . InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as purchase_cost
        ")->first();

        // --- Stock aggregates ---
        $stockQuery = MasterProductStock::query();
        if (!empty($productIds)) $stockQuery->whereIn('product_id', $productIds);
        // Qualified — this query is cloned into a products join below, and
        // both tables carry branch_id.
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $stockQuery->where('master_product_stocks.branch_id', $request->branch_id); }

        $stockTotals = (clone $stockQuery)
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->selectRaw("
                SUM(master_product_stocks.quantity) as stock_on_hand,
                SUM(master_product_stocks.quantity * products.cost_price) as stock_value_cost,
                SUM(master_product_stocks.quantity * products.selling_price) as stock_value_retail
            ")->first();

        // --- Low / out of stock counts ---
        $stockRows = (clone $stockQuery)
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->selectRaw("
                product_id,
                SUM(master_product_stocks.quantity) as on_hand,
                MAX(products.reorder_level) as reorder_level
            ")
            ->groupBy('product_id')
            ->get();

        $lowStock = 0;
        $outOfStock = 0;
        foreach ($stockRows as $row) {
            $onHand = (float) $row->on_hand;
            $reorder = (float) $row->reorder_level;
            if ($onHand <= 0) $outOfStock++;
            elseif ($reorder > 0 && $onHand <= $reorder) $lowStock++;
        }

        return response()->json([
            'data' => [
                'total_products' => $totalProducts,
                'active_products' => $activeProducts,
                'products_sold' => (int) ($saleTotals->products_sold ?? 0),
                'products_purchased' => (int) ($purchaseTotals->products_purchased ?? 0),
                'low_stock_count' => $lowStock,
                'out_of_stock_count' => $outOfStock,
                'total_qty_sold' => (float) ($saleTotals->qty_sold ?? 0),
                'total_qty_purchased' => (float) ($purchaseTotals->qty_ordered ?? 0),
                'total_qty_received' => (float) ($purchaseTotals->qty_received ?? 0),
                'net_revenue' => $netRevenue,
                'cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'margin' => round($margin, 2),
                'total_purchase_cost' => (float) ($purchaseTotals->purchase_cost ?? 0),
                'stock_on_hand' => (float) ($stockTotals->stock_on_hand ?? 0),
                'stock_value_cost' => (float) ($stockTotals->stock_value_cost ?? 0),
                'stock_value_retail' => (float) ($stockTotals->stock_value_retail ?? 0),
            ],
        ]);
    }

    // -----------------------------------------------------------------------
    //  Charts
    // -----------------------------------------------------------------------
    public function charts(Request $request): JsonResponse
    {
        $groupBy = $request->get('group_by', 'monthly');
        $productIds = $this->productQuery($request)->pluck('id')->toArray();

        // --- Trend (revenue, profit, qty sold) ---
        $trend = $this->buildTrend($request, $groupBy, $productIds);

        // --- Category distribution (by revenue) ---
        $categoryDist = $this->buildDistribution($request, $productIds, 'category');

        // --- Brand distribution (by revenue) ---
        $brandDist = $this->buildDistribution($request, $productIds, 'brand');

        // --- Top by revenue / quantity / profit ---
        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        if (!empty($productIds)) $saleQuery->whereIn('product_id', $productIds);

        $topByRevenue = (clone $saleQuery)
            ->with('product:id,name')
            ->select('product_id', DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as total'))
            ->groupBy('product_id')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['label' => $r->product?->name ?: 'Unknown', 'value' => (float) $r->total]);

        $topByQuantity = (clone $saleQuery)
            ->with('product:id,name')
            ->select('product_id', DB::raw('SUM(quantity) as total_qty'))
            ->groupBy('product_id')
            ->orderByDesc('total_qty')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['label' => $r->product?->name ?: 'Unknown', 'value' => (float) $r->total_qty]);

        $topByProfit = (clone $saleQuery)
            ->with('product:id,name')
            ->select('product_id',
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(quantity * unit_cost) as cost')
            )
            ->groupBy('product_id')
            ->get()
            ->map(fn ($r) => ['label' => $r->product?->name ?: 'Unknown', 'value' => (float) $r->net_revenue - (float) $r->cost])
            ->sortByDesc('value')
            ->take(10)
            ->values();

        // --- Stock status distribution ---
        $stockStatusDist = $this->buildStockStatusDistribution($request, $productIds);

        return response()->json([
            'data' => [
                'trend' => $trend,
                'category_distribution' => $categoryDist,
                'brand_distribution' => $brandDist,
                'top_by_revenue' => $topByRevenue,
                'top_by_quantity' => $topByQuantity,
                'top_by_profit' => $topByProfit,
                'stock_status_distribution' => $stockStatusDist,
            ],
        ]);
    }

    protected function buildTrend(Request $request, string $groupBy, array $productIds): array
    {
        $dateFrom = $request->get('date_from') ?: now()->startOfYear()->toDateString();
        $dateTo = $request->get('date_to') ?: now()->endOfYear()->toDateString();

        // MySQL-only — SQLite (tests) gets the strftime equivalent.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily': $dateFormat = '%Y-%m-%d'; break;
            case 'weekly': $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v'; break;
            case 'yearly': $dateFormat = '%Y'; break;
            default: $dateFormat = '%Y-%m'; break;
        }
        $periodExpr = $sqlite
            ? "strftime('{$dateFormat}', sales.sale_date)"
            : "DATE_FORMAT(sales.sale_date, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->whereIn('sales.status', $request->get('status') ? [$request->get('status')] : \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereBetween('sales.sale_date', [$dateFrom, $dateTo]);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $saleQuery->where('sales.branch_id', $request->branch_id); }
        if (!empty($productIds)) $saleQuery->whereIn('sale_items.product_id', $productIds);

        $itemTrend = $saleQuery
            ->selectRaw("{$periodExpr} as period")
            ->selectRaw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue')
            ->selectRaw('SUM(sale_items.quantity * sale_items.unit_cost) as cogs')
            ->selectRaw('SUM(sale_items.quantity) as qty')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $revenueData = [];
        $profitData = [];
        $qtyData = [];

        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $row = $itemTrend->get($period);
            $netRev = (float) ($row->net_revenue ?? 0);
            $cogs = (float) ($row->cogs ?? 0);

            $revenueData[] = ['label' => $label, 'value' => $netRev];
            $profitData[] = ['label' => $label, 'value' => $netRev - $cogs];
            $qtyData[] = ['label' => $label, 'value' => (float) ($row->qty ?? 0)];
        }

        return [
            ['name' => 'Revenue', 'color' => '#6366f1', 'data' => $revenueData],
            ['name' => 'Gross Profit', 'color' => '#22c55e', 'data' => $profitData],
            ['name' => 'Qty Sold', 'color' => '#f59e0b', 'data' => $qtyData],
        ];
    }

    protected function buildDistribution(Request $request, array $productIds, string $type): array
    {
        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        if (!empty($productIds)) $saleQuery->whereIn('product_id', $productIds);

        $relation = $type === 'category' ? 'product.category:id,name' : 'product.brand:id,name';
        $fallback = $type === 'category' ? 'Uncategorized' : 'No Brand';

        return (clone $saleQuery)
            ->with($relation)
            ->select('product_id', DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as total'))
            ->groupBy('product_id')
            ->get()
            ->groupBy(fn ($row) => ($type === 'category' ? $row->product?->category?->name : $row->product?->brand?->name) ?: $fallback)
            ->map(fn ($rows, $label) => ['label' => $label, 'value' => (float) $rows->sum('total')])
            ->values()
            ->sortByDesc('value')
            ->values()
            ->toArray();
    }

    protected function buildStockStatusDistribution(Request $request, array $productIds): array
    {
        $stockQuery = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at');
        if (!empty($productIds)) $stockQuery->whereIn('master_product_stocks.product_id', $productIds);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $stockQuery->where('master_product_stocks.branch_id', $request->branch_id); }

        $rows = $stockQuery
            ->selectRaw("
                master_product_stocks.product_id,
                SUM(master_product_stocks.quantity) as on_hand,
                MAX(products.reorder_level) as reorder_level
            ")
            ->groupBy('master_product_stocks.product_id')
            ->get();

        $inStock = 0;
        $lowStock = 0;
        $outOfStock = 0;
        $overstock = 0;

        foreach ($rows as $row) {
            $onHand = (float) $row->on_hand;
            $reorder = (float) $row->reorder_level;
            if ($onHand <= 0) $outOfStock++;
            elseif ($reorder > 0 && $onHand <= $reorder) $lowStock++;
            elseif ($reorder > 0 && $onHand > $reorder * 2) $overstock++;
            else $inStock++;
        }

        return [
            ['label' => __('In Stock'), 'value' => $inStock],
            ['label' => __('Low Stock'), 'value' => $lowStock],
            ['label' => __('Out of Stock'), 'value' => $outOfStock],
            ['label' => __('Overstock'), 'value' => $overstock],
        ];
    }

    protected function generatePeriodRange(string $dateFrom, string $dateTo, string $groupBy): array
    {
        try {
            $start = \Carbon\Carbon::parse($dateFrom);
            $end = \Carbon\Carbon::parse($dateTo);
        } catch (\Throwable $e) {
            $start = now()->startOfYear();
            $end = now()->endOfYear();
        }

        $periods = [];
        switch ($groupBy) {
            case 'daily':
                for ($d = $start->copy()->startOfDay(); $d->lte($end); $d->addDay()) $periods[] = $d->format('Y-m-d');
                break;
            case 'weekly':
                $cursor = $start->copy()->startOfWeek();
                // strftime('%Y-W%W') yields a calendar-year week key — match
                // it here on sqlite ('Y-WW'), ISO week ('o-WW') on MySQL.
                $weekFormat = DB::connection()->getDriverName() === 'sqlite' ? 'Y-\WW' : 'o-\WW';
                while ($cursor->lte($end)) { $periods[] = $cursor->format($weekFormat); $cursor->addWeek(); }
                break;
            case 'yearly':
                $cursor = $start->copy()->startOfYear();
                while ($cursor->lte($end)) { $periods[] = $cursor->format('Y'); $cursor->addYear(); }
                break;
            default:
                $cursor = $start->copy()->startOfMonth();
                while ($cursor->lte($end)) { $periods[] = $cursor->format('Y-m'); $cursor->addMonth(); }
                break;
        }
        return $periods;
    }

    protected function formatPeriodLabel(string $period, string $groupBy): string
    {
        try {
            switch ($groupBy) {
                case 'daily':
                    return \Carbon\Carbon::createFromFormat('Y-m-d', $period)->format('M d');
                case 'weekly': return $period;
                case 'yearly': return $period;
                default:
                    return \Carbon\Carbon::createFromFormat('Y-m-d', $period . '-01')->format('M Y');
            }
        } catch (\Throwable $e) {
            return $period;
        }
    }

    // -----------------------------------------------------------------------
    //  Breakdown — By Product (the main combined table)
    // -----------------------------------------------------------------------
    public function byProduct(Request $request): JsonResponse
    {
        $productQuery = $this->productQuery($request);
        $productIds = (clone $productQuery)->pluck('id')->toArray();
        if (empty($productIds)) {
            return response()->json(['data' => []]);
        }

        // --- Sales aggregates per product ---
        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        $saleAgg = (clone $saleQuery)
            ->whereIn('product_id', $productIds)
            ->select(
                'product_id',
                DB::raw('SUM(quantity) as qty_sold'),
                DB::raw('COUNT(DISTINCT sale_id) as order_count'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(quantity * unit_cost) as cogs'),
                DB::raw('MAX(sale_items.created_at) as last_sold_at')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // --- Purchase aggregates per product ---
        $purchaseQuery = PurchaseOrderItem::query();
        $purchaseQuery = $this->applyPurchaseFilters($request, $purchaseQuery);
        $purchaseAgg = (clone $purchaseQuery)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->whereNull('purchase_orders.deleted_at')
            ->whereIn('product_id', $productIds)
            ->select(
                'product_id',
                DB::raw('SUM(ordered_qty) as qty_ordered'),
                DB::raw('SUM(received_qty) as qty_received'),
                DB::raw('SUM((line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as purchase_cost'),
                DB::raw('MAX(purchase_order_items.created_at) as last_purchased_at')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // --- Stock per product ---
        $stockQuery = MasterProductStock::query();
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $stockQuery->where('branch_id', $request->branch_id); }
        $stockAgg = (clone $stockQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('SUM(quantity) as on_hand'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // --- Build rows ---
        $products = (clone $productQuery)
            ->with(['category:id,name', 'brand:id,name', 'unit:id,short_name'])
            ->select('id', 'name', 'sku', 'category_id', 'brand_id', 'unit_id', 'cost_price', 'selling_price', 'reorder_level', 'is_active')
            ->orderBy('name')
            ->get();

        $rows = $products->map(function ($product) use ($saleAgg, $purchaseAgg, $stockAgg) {
            $sale = $saleAgg->get($product->id);
            $purchase = $purchaseAgg->get($product->id);
            $stock = $stockAgg->get($product->id);

            $onHand = (float) ($stock?->on_hand ?? 0);
            $reorder = (float) $product->reorder_level;
            $netRevenue = (float) ($sale?->net_revenue ?? 0);
            $cogs = (float) ($sale?->cogs ?? 0);
            $grossProfit = $netRevenue - $cogs;
            $margin = $netRevenue > 0 ? ($grossProfit / $netRevenue) * 100 : 0;

            return [
                'id' => $product->id,
                'product_name' => $product->name,
                'sku' => $product->sku ?: '—',
                'category' => $product->category?->name ?: '—',
                'brand' => $product->brand?->name ?: '—',
                'unit' => $product->unit?->short_name,
                'cost_price' => (float) $product->cost_price,
                'selling_price' => (float) $product->selling_price,
                'on_hand' => $onHand,
                'reorder_level' => $reorder,
                'stock_status' => $this->classifyStockStatus($onHand, $reorder),
                'qty_sold' => (float) ($sale?->qty_sold ?? 0),
                'order_count' => (int) ($sale?->order_count ?? 0),
                'qty_ordered' => (float) ($purchase?->qty_ordered ?? 0),
                'qty_received' => (float) ($purchase?->qty_received ?? 0),
                'net_revenue' => $netRevenue,
                'cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'margin' => round($margin, 2),
                'purchase_cost' => (float) ($purchase?->purchase_cost ?? 0),
                'last_sold_at' => $sale?->last_sold_at,
                'last_purchased_at' => $purchase?->last_purchased_at,
            ];
        });

        return response()->json(['data' => $rows]);
    }

    protected function classifyStockStatus(float $onHand, float $reorder): string
    {
        if ($onHand <= 0) return 'OUT_OF_STOCK';
        if ($reorder > 0 && $onHand <= $reorder) return 'LOW_STOCK';
        if ($reorder > 0 && $onHand > $reorder * 2) return 'OVERSTOCK';
        return 'IN_STOCK';
    }

    // -----------------------------------------------------------------------
    //  Breakdown — By Category
    // -----------------------------------------------------------------------
    public function byCategory(Request $request): JsonResponse
    {
        $productIds = $this->productQuery($request)->pluck('id')->toArray();
        if (empty($productIds)) return response()->json(['data' => []]);

        $products = Product::whereIn('id', $productIds)
            ->with(['category:id,name'])
            ->select('id', 'category_id', 'cost_price')
            ->get()
            ->keyBy('id');

        // Sales per product
        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        $saleAgg = (clone $saleQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id',
                DB::raw('SUM(quantity) as qty_sold'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(quantity * unit_cost) as cogs')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // Purchases per product
        $purchaseQuery = PurchaseOrderItem::query();
        $purchaseQuery = $this->applyPurchaseFilters($request, $purchaseQuery);
        $purchaseAgg = (clone $purchaseQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('SUM(ordered_qty) as qty_purchased'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // Stock per product
        $stockQuery = MasterProductStock::query();
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $stockQuery->where('branch_id', $request->branch_id); }
        $stockAgg = (clone $stockQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('SUM(quantity) as on_hand'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $rows = $products->groupBy(fn ($p) => $p->category_id ?: 'none')
            ->map(function ($group, $categoryId) use ($saleAgg, $purchaseAgg, $stockAgg) {
                $product = $group->first();
                $category = $product->category_id ? ProductCategory::find($product->category_id) : null;

                $qtySold = 0; $netRev = 0; $cogs = 0; $qtyPurch = 0; $onHand = 0; $stockValueCost = 0;
                foreach ($group as $p) {
                    $sale = $saleAgg->get($p->id);
                    $purch = $purchaseAgg->get($p->id);
                    $stock = $stockAgg->get($p->id);
                    $qtySold += (float) ($sale?->qty_sold ?? 0);
                    $netRev += (float) ($sale?->net_revenue ?? 0);
                    $cogs += (float) ($sale?->cogs ?? 0);
                    $qtyPurch += (float) ($purch?->qty_purchased ?? 0);
                    $onHand += (float) ($stock?->on_hand ?? 0);
                    $stockValueCost += (float) ($stock?->on_hand ?? 0) * (float) $p->cost_price;
                }

                return [
                    'id' => $categoryId,
                    'category_name' => $category?->name ?: 'Uncategorized',
                    'product_count' => $group->count(),
                    'qty_sold' => $qtySold,
                    'net_revenue' => $netRev,
                    'cogs' => $cogs,
                    'gross_profit' => $netRev - $cogs,
                    'qty_purchased' => $qtyPurch,
                    'stock_on_hand' => $onHand,
                    'stock_value_cost' => $stockValueCost,
                ];
            })
            ->sortByDesc('net_revenue')
            ->values();

        return response()->json(['data' => $rows]);
    }

    // -----------------------------------------------------------------------
    //  Breakdown — By Brand
    // -----------------------------------------------------------------------
    public function byBrand(Request $request): JsonResponse
    {
        $productIds = $this->productQuery($request)->pluck('id')->toArray();
        if (empty($productIds)) return response()->json(['data' => []]);

        $products = Product::whereIn('id', $productIds)
            ->with(['brand:id,name'])
            ->select('id', 'brand_id', 'cost_price')
            ->get()
            ->keyBy('id');

        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        $saleAgg = (clone $saleQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id',
                DB::raw('SUM(quantity) as qty_sold'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(quantity * unit_cost) as cogs')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $purchaseQuery = PurchaseOrderItem::query();
        $purchaseQuery = $this->applyPurchaseFilters($request, $purchaseQuery);
        $purchaseAgg = (clone $purchaseQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('SUM(ordered_qty) as qty_purchased'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $stockQuery = MasterProductStock::query();
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $stockQuery->where('branch_id', $request->branch_id); }
        $stockAgg = (clone $stockQuery)
            ->whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('SUM(quantity) as on_hand'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $rows = $products->groupBy(fn ($p) => $p->brand_id ?: 'none')
            ->map(function ($group, $brandId) use ($saleAgg, $purchaseAgg, $stockAgg) {
                $product = $group->first();
                $brand = $product->brand_id ? ProductBrand::find($product->brand_id) : null;

                $qtySold = 0; $netRev = 0; $cogs = 0; $qtyPurch = 0; $onHand = 0; $stockValueCost = 0;
                foreach ($group as $p) {
                    $sale = $saleAgg->get($p->id);
                    $purch = $purchaseAgg->get($p->id);
                    $stock = $stockAgg->get($p->id);
                    $qtySold += (float) ($sale?->qty_sold ?? 0);
                    $netRev += (float) ($sale?->net_revenue ?? 0);
                    $cogs += (float) ($sale?->cogs ?? 0);
                    $qtyPurch += (float) ($purch?->qty_purchased ?? 0);
                    $onHand += (float) ($stock?->on_hand ?? 0);
                    $stockValueCost += (float) ($stock?->on_hand ?? 0) * (float) $p->cost_price;
                }

                return [
                    'id' => $brandId,
                    'brand_name' => $brand?->name ?: 'No Brand',
                    'product_count' => $group->count(),
                    'qty_sold' => $qtySold,
                    'net_revenue' => $netRev,
                    'cogs' => $cogs,
                    'gross_profit' => $netRev - $cogs,
                    'qty_purchased' => $qtyPurch,
                    'stock_on_hand' => $onHand,
                    'stock_value_cost' => $stockValueCost,
                ];
            })
            ->sortByDesc('net_revenue')
            ->values();

        return response()->json(['data' => $rows]);
    }

    // -----------------------------------------------------------------------
    //  Breakdown — By Branch
    // -----------------------------------------------------------------------
    public function byBranch(Request $request): JsonResponse
    {
        $productIds = $this->productQuery($request)->pluck('id')->toArray();

        // Sales by branch
        $saleQuery = SaleItem::query()->whereHas('sale');
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        if (!empty($productIds)) $saleQuery->whereIn('sale_items.product_id', $productIds);

        $saleByBranch = (clone $saleQuery)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->leftJoin('branches', 'sales.branch_id', '=', 'branches.id')
            ->select('sales.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('SUM(sale_items.quantity) as qty_sold'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as cogs')
            )
            ->groupBy('sales.branch_id', 'branches.name', 'branches.code')
            ->get()
            ->keyBy('branch_id');

        // Purchases by branch
        $purchaseQuery = PurchaseOrderItem::query()->whereHas('purchaseOrder');
        $purchaseQuery = $this->applyPurchaseFilters($request, $purchaseQuery);
        if (!empty($productIds)) $purchaseQuery->whereIn('purchase_order_items.product_id', $productIds);

        $purchaseByBranch = (clone $purchaseQuery)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at')
            ->select('purchase_orders.branch_id',
                DB::raw('SUM(purchase_order_items.ordered_qty) as qty_purchased')
            )
            ->groupBy('purchase_orders.branch_id')
            ->get()
            ->keyBy('branch_id');

        // Stock by branch
        $stockQuery = MasterProductStock::query();
        if (!empty($productIds)) $stockQuery->whereIn('product_id', $productIds);
        $stockByBranch = (clone $stockQuery)
            ->leftJoin('branches', 'master_product_stocks.branch_id', '=', 'branches.id')
            ->select('master_product_stocks.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('SUM(master_product_stocks.quantity) as on_hand')
            )
            ->groupBy('master_product_stocks.branch_id', 'branches.name', 'branches.code')
            ->get()
            ->keyBy('branch_id');

        // Merge all branch IDs
        $allBranchIds = $saleByBranch->keys()
            ->merge($purchaseByBranch->keys())
            ->merge($stockByBranch->keys())
            ->unique();

        $rows = $allBranchIds->map(function ($branchId, $idx) use ($saleByBranch, $purchaseByBranch, $stockByBranch) {
            $sale = $saleByBranch->get($branchId);
            $purch = $purchaseByBranch->get($branchId);
            $stock = $stockByBranch->get($branchId);
            $branchName = $sale?->branch_name ?: $stock?->branch_name ?: 'Unassigned';
            $branchCode = $sale?->branch_code ?: $stock?->branch_code ?: '—';
            $netRev = (float) ($sale?->net_revenue ?? 0);
            $cogs = (float) ($sale?->cogs ?? 0);

            return [
                'id' => $branchId ?? ('null-' . $idx),
                'branch_name' => $branchName ?: 'Unassigned',
                'branch_code' => $branchCode,
                'qty_sold' => (float) ($sale?->qty_sold ?? 0),
                'net_revenue' => $netRev,
                'gross_profit' => $netRev - $cogs,
                'qty_purchased' => (float) ($purch?->qty_purchased ?? 0),
                'stock_on_hand' => (float) ($stock?->on_hand ?? 0),
            ];
        })
            ->sortByDesc('net_revenue')
            ->values();

        return response()->json(['data' => $rows]);
    }

    // -----------------------------------------------------------------------
    //  Stock Movements
    // -----------------------------------------------------------------------
    public function movements(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = StockMovement::query()
            ->leftJoin('products as movement_products', 'stock_movements.product_id', '=', 'movement_products.id')
            ->leftJoin('branches as movement_branches', 'stock_movements.branch_id', '=', 'movement_branches.id')
            ->select(
                'stock_movements.*',
                'movement_products.name as product_name',
                'movement_products.sku as product_sku',
                'movement_branches.name as branch_name'
            );

        if ($request->filled('product_id')) $query->where('stock_movements.product_id', $request->product_id);
        if ($request->filled('category_id')) $query->where('movement_products.category_id', $request->category_id);
        if ($request->filled('brand_id')) $query->where('movement_products.brand_id', $request->brand_id);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('stock_movements.branch_id', $request->branch_id); }
        if ($request->filled('movement_type')) $query->where('stock_movements.movement_type', $request->movement_type);
        if ($request->filled('date_from')) $query->whereDate('stock_movements.created_at', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->whereDate('stock_movements.created_at', '<=', $request->date_to);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('stock_movements.reference_no', 'like', "%{$search}%")
                    ->orWhere('stock_movements.party_name', 'like', "%{$search}%")
                    ->orWhere('stock_movements.user_name', 'like', "%{$search}%")
                    ->orWhere('stock_movements.movement_type', 'like', "%{$search}%")
                    ->orWhere('movement_products.name', 'like', "%{$search}%")
                    ->orWhere('movement_products.sku', 'like', "%{$search}%")
                    ->orWhere('movement_branches.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'date' => 'stock_movements.created_at',
            'movement_type' => 'stock_movements.movement_type',
            'product_name' => 'movement_products.name',
            'sku' => 'movement_products.sku',
            'reference_no' => 'stock_movements.reference_no',
            'party_name' => 'stock_movements.party_name',
            'quantity_delta' => 'stock_movements.quantity_delta',
            'new_qty' => 'stock_movements.new_qty',
            'unit_cost' => 'stock_movements.unit_cost',
            'branch' => 'movement_branches.name',
            'user_name' => 'stock_movements.user_name',
        ], 'stock_movements.created_at');

        if ($resp = $this->maybeExport($request, $query, $this->movementExportColumns(), 'product-report-movements', 'Product Stock Movements')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        // Resolve the purchase doc behind GRN-type references so the grid
        // shows the entry number the user actually created (PO) next to
        // the receiving document (GRN).
        $grnRefs = collect($items->items())
            ->whereIn('reference_type', ['GRN', 'GRN_DELETE', 'PO_DELETE'])
            ->pluck('reference_no')->unique()->filter();
        $poByGrn = $grnRefs->isEmpty()
            ? collect()
            : \App\Models\POSbot\GoodsReceivedNote::withoutGlobalScopes()
                ->with('purchaseOrder:id,po_number')
                // GRN numbers restart per company — pin the tenant so a
                // colliding foreign GRN can't shadow the local lookup.
                ->where('company_id', session('current_company_id'))
                ->whereIn('grn_number', $grnRefs)->get()
                ->mapWithKeys(fn ($g) => [$g->grn_number => $g->purchaseOrder?->po_number]);

        $items->getCollection()->transform(function ($m) use ($poByGrn) {
            return [
                'id' => $m->id,
                'date' => $m->created_at?->toDateTimeString(),
                'movement_type' => $m->movement_type,
                'reference_no' => $m->reference_no,
                'reference_type' => $m->reference_type,
                'related_no' => $poByGrn[$m->reference_no] ?? null,
                'party_name' => $m->party_name,
                'quantity_delta' => (float) $m->quantity_delta,
                'new_qty' => (float) $m->new_qty,
                'unit_cost' => (float) $m->unit_cost,
                'user_name' => $m->user_name,
                'branch' => $m->branch_name,
                'product_name' => $m->product_name,
                'sku' => $m->product_sku,
            ];
        });

        return response()->json($items);
    }

    // -----------------------------------------------------------------------
    //  Details — unified sale + purchase line items
    // -----------------------------------------------------------------------
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $productIds = $this->productQuery($request)->pluck('id')->toArray();

        $saleQuery = SaleItem::query()
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->select('sale_items.*')
            ->addSelect(DB::raw(InvoiceDiscount::saleItemShareSql() . ' as invoice_discount_share'))
            ->with([
                'product:id,name,sku,category_id',
                'product.category:id,name',
                'sale:id,invoice_no,sale_date,branch_id,customer_id',
                'sale.branch:id,name',
                'sale.customer:id,name',
            ]);
        $saleQuery = $this->applySaleFilters($request, $saleQuery);
        if (! empty($productIds)) {
            $saleQuery->whereIn('product_id', $productIds);
        }

        $saleRows = (clone $saleQuery)->orderByDesc('sale_items.id')->get()->map(function ($item) {
            $qty = (float) $item->quantity;
            $unitCost = (float) $item->unit_cost;
            $invoiceDiscountShare = (float) ($item->invoice_discount_share ?? 0);
            $netRev = (float) $item->net_base - $invoiceDiscountShare;

            return [
                'id' => 'S' . $item->id,
                'type' => 'SALE',
                'reference' => $item->sale?->invoice_no,
                'date' => $item->sale?->sale_date?->toDateString(),
                'product_name' => $item->product?->name,
                'sku' => $item->product?->sku,
                'category' => $item->product?->category?->name,
                'branch' => $item->sale?->branch?->name,
                'party' => $item->sale?->customer?->name ?: 'Walk-in Customer',
                'quantity' => $qty,
                'unit_price' => (float) $item->unit_price,
                'discount' => (float) $item->discount_amount,
                'invoice_discount' => $invoiceDiscountShare,
                'tax' => (float) $item->tax_amount,
                'line_total' => (float) $item->line_total,
                'profit' => $netRev - ($qty * $unitCost),
            ];
        });

        $purchaseQuery = PurchaseOrderItem::query()
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->whereNull('purchase_orders.deleted_at')
            ->select('purchase_order_items.*')
            ->addSelect(DB::raw(InvoiceDiscount::purchaseItemShareSql() . ' as invoice_discount_share'))
            ->with([
                'product:id,name,sku,category_id',
                'product.category:id,name',
                'purchaseOrder:id,po_number,order_date,branch_id,supplier_id,status',
                'purchaseOrder.branch:id,name',
                'purchaseOrder.supplier:id,name',
            ]);
        $purchaseQuery = $this->applyPurchaseFilters($request, $purchaseQuery);
        if (! empty($productIds)) {
            $purchaseQuery->whereIn('product_id', $productIds);
        }

        $purchaseRows = (clone $purchaseQuery)->orderByDesc('purchase_order_items.id')->get()->map(function ($item) {
            $orderedQty = (float) $item->ordered_qty;
            $receivedQty = (float) $item->received_qty;
            $ratio = $orderedQty > 0 ? min(1, $receivedQty / $orderedQty) : 0;

            return [
                'id' => 'P' . $item->id,
                'type' => 'PURCHASE',
                'reference' => $item->purchaseOrder?->po_number,
                'date' => $item->purchaseOrder?->order_date?->toDateString(),
                'product_name' => $item->product?->name,
                'sku' => $item->product?->sku,
                'category' => $item->product?->category?->name,
                'branch' => $item->purchaseOrder?->branch?->name,
                'party' => $item->purchaseOrder?->supplier?->name,
                'quantity' => $receivedQty,
                'unit_price' => (float) $item->unit_cost,
                'discount' => (float) $item->discount_amount * $ratio,
                'invoice_discount' => (float) ($item->invoice_discount_share ?? 0) * $ratio,
                'tax' => (float) $item->tax_amount * $ratio,
                'line_total' => (float) $item->line_total * $ratio,
                'profit' => null,
            ];
        });

        $rows = collect($saleRows->all())->merge($purchaseRows->all())->values();

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $rows = $rows->filter(function ($row) use ($search) {
                return str_contains(strtolower(implode(' ', array_filter([
                    $row['type'] ?? '',
                    $row['reference'] ?? '',
                    $row['date'] ?? '',
                    $row['product_name'] ?? '',
                    $row['sku'] ?? '',
                    $row['category'] ?? '',
                    $row['branch'] ?? '',
                    $row['party'] ?? '',
                ]))), $search);
            })->values();
        }

        $sortable = [
            'type' => fn ($row) => strtolower((string) ($row['type'] ?? '')),
            'reference' => fn ($row) => strtolower((string) ($row['reference'] ?? '')),
            'date' => fn ($row) => (string) ($row['date'] ?? ''),
            'product_name' => fn ($row) => strtolower((string) ($row['product_name'] ?? '')),
            'category' => fn ($row) => strtolower((string) ($row['category'] ?? '')),
            'branch' => fn ($row) => strtolower((string) ($row['branch'] ?? '')),
            'party' => fn ($row) => strtolower((string) ($row['party'] ?? '')),
            'quantity' => fn ($row) => (float) ($row['quantity'] ?? 0),
            'unit_price' => fn ($row) => (float) ($row['unit_price'] ?? 0),
            'discount' => fn ($row) => (float) ($row['discount'] ?? 0),
            'tax' => fn ($row) => (float) ($row['tax'] ?? 0),
            'line_total' => fn ($row) => (float) ($row['line_total'] ?? 0),
            'profit' => fn ($row) => $row['profit'] === null ? -INF : (float) $row['profit'],
        ];
        $sortKey = isset($sortable[$request->input('sort')]) ? $request->input('sort') : 'date';
        $sortDir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $rows = $rows->sortBy($sortable[$sortKey], SORT_REGULAR, $sortDir === 'desc')->values();

        if ($resp = $this->maybeExport($request, $rows, $this->detailExportColumns(), 'product-report-details', 'Product Report Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);
        $total = $rows->count();
        $offset = ($page - 1) * $perPage;
        $data = $rows->slice($offset, $perPage)->values();

        return response()->json([
            'data' => $data,
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $total > 0 ? $offset + 1 : null,
            'to' => $total > 0 ? min($offset + $perPage, $total) : null,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }
}
