<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\Product;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\StockTransfer;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\PurchaseOrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class StockReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function stockLevelExportColumns(): array
    {
        return [
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'category_name', 'label' => __('Category')],
            ['key' => 'brand_name', 'label' => __('Brand')],
            ['key' => 'on_hand', 'label' => __('On Hand')],
            ['key' => 'reserved', 'label' => __('Reserved')],
            ['key' => 'available', 'label' => __('Available')],
            ['key' => 'reorder_level', 'label' => __('Reorder Level')],
            ['key' => 'stock_status', 'label' => __('Status'), 'value' => fn ($row) => $this->classifyStockStatus((float) $row->on_hand, (float) $row->reorder_level)],
            ['key' => 'cost_price', 'label' => __('Cost Price'), 'format' => 'money'],
            ['key' => 'selling_price', 'label' => __('Retail Price'), 'format' => 'money'],
            ['key' => 'wholesale_price', 'label' => __('Wholesale Price'), 'format' => 'money'],
            ['key' => 'stock_value_cost', 'label' => __('Value (Cost)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->cost_price],
            ['key' => 'stock_value_retail', 'label' => __('Value (Retail)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->selling_price],
            ['key' => 'stock_value_wholesale', 'label' => __('Value (Wholesale)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->wholesale_price],
            ['key' => 'potential_profit_retail', 'label' => __('Profit (Retail)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * ((float) $row->selling_price - (float) $row->cost_price)],
            ['key' => 'potential_profit_wholesale', 'label' => __('Profit (Wholesale)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * ((float) $row->wholesale_price - (float) $row->cost_price)],
            ['key' => 'batch_count', 'label' => __('Batches')],
        ];
    }

    protected function movementExportColumns(): array
    {
        return [
            ['key' => 'created_at', 'label' => __('Date'), 'format' => 'datetime'],
            ['key' => 'movement_type', 'label' => __('Type')],
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'product_sku', 'label' => 'SKU'],
            ['key' => 'reference_no', 'label' => __('Reference')],
            ['key' => 'party_name', 'label' => __('Party')],
            ['key' => 'batch_number', 'label' => __('Batch')],
            ['key' => 'quantity_delta', 'label' => __('Qty Delta')],
            ['key' => 'new_qty', 'label' => __('New Qty')],
            ['key' => 'unit_cost', 'label' => __('Unit Cost'), 'format' => 'money'],
            ['key' => 'branch_name', 'label' => __('Branch')],
            ['key' => 'user_name', 'label' => __('User')],
        ];
    }

    protected function transferExportColumns(): array
    {
        return [
            ['key' => 'transfer_number', 'label' => __('Transfer #')],
            ['key' => 'dispatch_date', 'label' => __('Dispatch Date'), 'format' => 'date'],
            ['key' => 'received_date', 'label' => __('Received Date'), 'format' => 'date'],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'source_branch_name', 'label' => __('From'), 'value' => fn ($row) => $row->source_branch_name ?: 'Head Office'],
            ['key' => 'destination_branch_name', 'label' => 'To', 'value' => fn ($row) => $row->destination_branch_name ?: 'Head Office'],
            ['key' => 'total_items', 'label' => __('Items')],
            ['key' => 'total_quantity', 'label' => __('Total Qty')],
            ['key' => 'total_value', 'label' => __('Total Value'), 'format' => 'money'],
            ['key' => 'carrier_name', 'label' => __('Carrier')],
            ['key' => 'created_by_name', 'label' => __('Created By')],
        ];
    }

    protected function lowStockExportColumns(): array
    {
        return [
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'category_name', 'label' => __('Category')],
            ['key' => 'brand_name', 'label' => __('Brand')],
            ['key' => 'on_hand', 'label' => __('On Hand')],
            ['key' => 'reorder_level', 'label' => __('Reorder Level')],
            ['key' => 'stock_status', 'label' => __('Status'), 'value' => fn ($row) => $this->classifyStockStatus((float) $row->on_hand, (float) $row->reorder_level)],
            ['key' => 'shortfall', 'label' => __('Shortfall'), 'value' => fn ($row) => (float) $row->on_hand <= 0 ? (float) $row->reorder_quantity : max(0, (float) $row->reorder_level - (float) $row->on_hand)],
            ['key' => 'suggested_order', 'label' => __('Suggested Order'), 'value' => fn ($row) => max((float) $row->reorder_quantity, (float) $row->on_hand <= 0 ? (float) $row->reorder_quantity : max(0, (float) $row->reorder_level - (float) $row->on_hand))],
            ['key' => 'supplier_name', 'label' => __('Supplier')],
            ['key' => 'stock_value_cost', 'label' => __('Value (Cost)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->cost_price],
            ['key' => 'stock_value_retail', 'label' => __('Value (Retail)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->selling_price],
            ['key' => 'stock_value_wholesale', 'label' => __('Value (Wholesale)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->wholesale_price],
        ];
    }

    protected function valuationExportColumns(): array
    {
        return [
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'category_name', 'label' => __('Category')],
            ['key' => 'brand_name', 'label' => __('Brand')],
            ['key' => 'branch_name', 'label' => __('Branch'), 'value' => fn ($row) => $row->branch_name ?: 'Head Office'],
            ['key' => 'on_hand', 'label' => __('On Hand')],
            ['key' => 'cost_price', 'label' => __('Cost Price'), 'format' => 'money'],
            ['key' => 'selling_price', 'label' => __('Retail Price'), 'format' => 'money'],
            ['key' => 'wholesale_price', 'label' => __('Wholesale Price'), 'format' => 'money'],
            ['key' => 'stock_value_cost', 'label' => __('Value (Cost)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->cost_price],
            ['key' => 'stock_value_retail', 'label' => __('Value (Retail)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->selling_price],
            ['key' => 'stock_value_wholesale', 'label' => __('Value (Wholesale)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * (float) $row->wholesale_price],
            ['key' => 'potential_profit_retail', 'label' => __('Profit (Retail)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * ((float) $row->selling_price - (float) $row->cost_price)],
            ['key' => 'potential_profit_wholesale', 'label' => __('Profit (Wholesale)'), 'format' => 'money', 'value' => fn ($row) => (float) $row->on_hand * ((float) $row->wholesale_price - (float) $row->cost_price)],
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
     * Apply stock-level filters to a MasterProductStock query.
     */
    protected function applyStockFilters(Request $request, $query)
    {
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('master_product_stocks.branch_id', $request->branch_id); }
        if ($request->filled('product_id')) $query->where('master_product_stocks.product_id', $request->product_id);
        if ($request->filled('category_id')) $query->whereHas('product', fn ($q) => $q->where('category_id', $request->category_id));
        if ($request->filled('brand_id')) $query->whereHas('product', fn ($q) => $q->where('brand_id', $request->brand_id));
        return $query;
    }

    /**
     * Apply filters to a StockMovement query.
     */
    protected function applyMovementFilters(Request $request, $query)
    {
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('stock_movements.branch_id', $request->branch_id); }
        if ($request->filled('product_id')) $query->where('stock_movements.product_id', $request->product_id);
        if ($request->filled('movement_type')) $query->where('stock_movements.movement_type', $request->movement_type);
        if ($request->filled('category_id')) $query->whereHas('product', fn ($q) => $q->where('category_id', $request->category_id));
        if ($request->filled('brand_id')) $query->whereHas('product', fn ($q) => $q->where('brand_id', $request->brand_id));
        if ($request->filled('date_from')) $query->whereDate('stock_movements.created_at', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->whereDate('stock_movements.created_at', '<=', $request->date_to);
        return $query;
    }

    /**
     * Apply filters to a StockTransfer query.
     */
    protected function applyTransferFilters(Request $request, $query)
    {
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $branchId = $request->branch_id;
            $query->where(function ($q) use ($branchId) {
                $q->where('stock_transfers.source_branch_id', $branchId)->orWhere('stock_transfers.destination_branch_id', $branchId);
            });
        }
        if ($request->filled('transfer_status')) $query->where('stock_transfers.status', $request->transfer_status);
        if ($request->filled('date_from')) $query->whereDate('stock_transfers.dispatch_date', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->whereDate('stock_transfers.dispatch_date', '<=', $request->date_to);
        return $query;
    }

    protected function classifyStockStatus(float $onHand, float $reorder): string
    {
        if ($onHand <= 0) return 'OUT_OF_STOCK';
        if ($reorder > 0 && $onHand <= $reorder) return 'LOW_STOCK';
        if ($reorder > 0 && $onHand > $reorder * 2) return 'OVERSTOCK';
        return 'IN_STOCK';
    }

    // -----------------------------------------------------------------------
    //  Summary
    // -----------------------------------------------------------------------
    public function summary(Request $request): JsonResponse
    {
        // --- Stock aggregates ---
        $stockQuery = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at');
        $stockQuery = $this->applyStockFilters($request, $stockQuery);

        $stockTotals = (clone $stockQuery)->selectRaw("
            COUNT(DISTINCT master_product_stocks.product_id) as total_products,
            SUM(master_product_stocks.quantity) as total_quantity,
            SUM(master_product_stocks.reserved_quantity) as total_reserved,
            SUM(master_product_stocks.available_quantity) as total_available,
            SUM(master_product_stocks.quantity * products.cost_price) as stock_value_cost,
            SUM(master_product_stocks.quantity * products.selling_price) as stock_value_retail,
            SUM(master_product_stocks.quantity * products.wholesale_price) as stock_value_wholesale
        ")->first();

        // --- Stock status counts ---
        $stockRows = (clone $stockQuery)
            ->selectRaw("
                master_product_stocks.product_id,
                SUM(master_product_stocks.quantity) as on_hand,
                MAX(products.reorder_level) as reorder_level
            ")
            ->groupBy('master_product_stocks.product_id')
            ->get();

        $lowStock = 0;
        $outOfStock = 0;
        $overstock = 0;
        foreach ($stockRows as $row) {
            $status = $this->classifyStockStatus((float) $row->on_hand, (float) $row->reorder_level);
            if ($status === 'LOW_STOCK') $lowStock++;
            elseif ($status === 'OUT_OF_STOCK') $outOfStock++;
            elseif ($status === 'OVERSTOCK') $overstock++;
        }

        // --- Movement aggregates ---
        $movementQuery = StockMovement::query();
        $movementQuery = $this->applyMovementFilters($request, $movementQuery);

        $movementTotals = (clone $movementQuery)->selectRaw("
            COUNT(*) as total_movements,
            SUM(CASE WHEN quantity_delta > 0 THEN quantity_delta ELSE 0 END) as total_inflow,
            SUM(CASE WHEN quantity_delta < 0 THEN ABS(quantity_delta) ELSE 0 END) as total_outflow
        ")->first();

        // --- Transfer aggregates ---
        $transferQuery = StockTransfer::query();
        $transferQuery = $this->applyTransferFilters($request, $transferQuery);

        $transferTotals = (clone $transferQuery)->selectRaw("
            COUNT(*) as total_transfers,
            SUM(CASE WHEN status = 'IN_TRANSIT' THEN 1 ELSE 0 END) as transfers_in_transit,
            SUM(total_quantity) as total_transfer_qty
        ")->first();

        $stockValueCost = (float) ($stockTotals->stock_value_cost ?? 0);
        $stockValueRetail = (float) ($stockTotals->stock_value_retail ?? 0);
        $stockValueWholesale = (float) ($stockTotals->stock_value_wholesale ?? 0);
        $totalInflow = (float) ($movementTotals->total_inflow ?? 0);
        $totalOutflow = (float) ($movementTotals->total_outflow ?? 0);

        return response()->json([
            'data' => [
                'total_products' => (int) ($stockTotals->total_products ?? 0),
                'total_stock_quantity' => (float) ($stockTotals->total_quantity ?? 0),
                'total_reserved' => (float) ($stockTotals->total_reserved ?? 0),
                'total_available' => (float) ($stockTotals->total_available ?? 0),
                'stock_value_cost' => $stockValueCost,
                'stock_value_retail' => $stockValueRetail,
                'stock_value_wholesale' => $stockValueWholesale,
                'potential_profit_retail' => $stockValueRetail - $stockValueCost,
                'potential_profit_wholesale' => $stockValueWholesale - $stockValueCost,
                'low_stock_count' => $lowStock,
                'out_of_stock_count' => $outOfStock,
                'overstock_count' => $overstock,
                'total_movements' => (int) ($movementTotals->total_movements ?? 0),
                'total_inflow' => $totalInflow,
                'total_outflow' => $totalOutflow,
                'net_movement' => $totalInflow - $totalOutflow,
                'total_transfers' => (int) ($transferTotals->total_transfers ?? 0),
                'transfers_in_transit' => (int) ($transferTotals->transfers_in_transit ?? 0),
                'total_transfer_qty' => (float) ($transferTotals->total_transfer_qty ?? 0),
            ],
        ]);
    }

    // -----------------------------------------------------------------------
    //  Charts
    // -----------------------------------------------------------------------
    public function charts(Request $request): JsonResponse
    {
        $groupBy = $request->get('group_by', 'monthly');

        // --- Stock status distribution ---
        $stockQuery = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at');
        $stockQuery = $this->applyStockFilters($request, $stockQuery);

        $stockRows = (clone $stockQuery)
            ->selectRaw("
                master_product_stocks.product_id,
                SUM(master_product_stocks.quantity) as on_hand,
                MAX(products.reorder_level) as reorder_level
            ")
            ->groupBy('master_product_stocks.product_id')
            ->get();

        $inStock = 0; $lowStock = 0; $outOfStock = 0; $overstock = 0;
        foreach ($stockRows as $row) {
            $status = $this->classifyStockStatus((float) $row->on_hand, (float) $row->reorder_level);
            match ($status) {
                'LOW_STOCK' => $lowStock++,
                'OUT_OF_STOCK' => $outOfStock++,
                'OVERSTOCK' => $overstock++,
                default => $inStock++,
            };
        }

        $stockStatusDist = collect([
            ['label' => __('In Stock'), 'value' => $inStock],
            ['label' => __('Low Stock'), 'value' => $lowStock],
            ['label' => __('Out of Stock'), 'value' => $outOfStock],
            ['label' => __('Overstock'), 'value' => $overstock],
        ])->filter(fn ($r) => $r['value'] > 0)->values()->toArray();

        // --- Stock value by category (retail) ---
        $categoryDistRetail = (clone $stockQuery)
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->select('product_categories.id', 'product_categories.name',
                DB::raw('SUM(master_product_stocks.quantity * products.selling_price) as total'))
            ->groupBy('product_categories.id', 'product_categories.name')
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'Uncategorized', 'value' => (float) $r->total])
            ->sortByDesc('value')
            ->values()
            ->toArray();

        // --- Stock value by category (wholesale) ---
        $categoryDistWholesale = (clone $stockQuery)
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->select('product_categories.id', 'product_categories.name',
                DB::raw('SUM(master_product_stocks.quantity * products.wholesale_price) as total'))
            ->groupBy('product_categories.id', 'product_categories.name')
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'Uncategorized', 'value' => (float) $r->total])
            ->sortByDesc('value')
            ->values()
            ->toArray();

        // --- Stock value by brand (retail) ---
        $brandDistRetail = (clone $stockQuery)
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id')
            ->select('product_brands.id', 'product_brands.name',
                DB::raw('SUM(master_product_stocks.quantity * products.selling_price) as total'))
            ->groupBy('product_brands.id', 'product_brands.name')
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'No Brand', 'value' => (float) $r->total])
            ->sortByDesc('value')
            ->values()
            ->toArray();

        // --- Stock value by brand (wholesale) ---
        $brandDistWholesale = (clone $stockQuery)
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id')
            ->select('product_brands.id', 'product_brands.name',
                DB::raw('SUM(master_product_stocks.quantity * products.wholesale_price) as total'))
            ->groupBy('product_brands.id', 'product_brands.name')
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'No Brand', 'value' => (float) $r->total])
            ->sortByDesc('value')
            ->values()
            ->toArray();

        // --- Top 10 by stock value (cost) ---
        $topByValue = (clone $stockQuery)
            ->select('products.id', 'products.name',
                DB::raw('SUM(master_product_stocks.quantity * products.cost_price) as total'))
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'Unknown', 'value' => (float) $r->total]);

        // --- Top 10 by stock value (retail) ---
        $topByValueRetail = (clone $stockQuery)
            ->select('products.id', 'products.name',
                DB::raw('SUM(master_product_stocks.quantity * products.selling_price) as total'))
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'Unknown', 'value' => (float) $r->total]);

        // --- Top 10 by stock value (wholesale) ---
        $topByValueWholesale = (clone $stockQuery)
            ->select('products.id', 'products.name',
                DB::raw('SUM(master_product_stocks.quantity * products.wholesale_price) as total'))
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'Unknown', 'value' => (float) $r->total]);

        // --- Top 10 by quantity ---
        $topByQty = (clone $stockQuery)
            ->select('products.id', 'products.name',
                DB::raw('SUM(master_product_stocks.quantity) as total_qty'))
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total_qty')
            ->limit(10)
            ->get()
            ->map(fn ($r) => ['label' => $r->name ?: 'Unknown', 'value' => (float) $r->total_qty]);

        // --- Movement trend ---
        $movementTrend = $this->buildMovementTrend($request, $groupBy);

        // --- Movement type distribution ---
        $movementQuery = StockMovement::query();
        $movementQuery = $this->applyMovementFilters($request, $movementQuery);

        $typeDist = (clone $movementQuery)
            ->select('movement_type', DB::raw('COUNT(*) as count'))
            ->groupBy('movement_type')
            ->get()
            ->map(fn ($r) => ['label' => ucwords(strtolower(str_replace('_', ' ', $r->movement_type))), 'value' => (int) $r->count])
            ->filter(fn ($r) => $r['value'] > 0)
            ->sortByDesc('value')
            ->values()
            ->toArray();

        return response()->json([
            'data' => [
                'stock_status_distribution' => $stockStatusDist,
                'stock_value_by_category_retail' => $categoryDistRetail,
                'stock_value_by_category_wholesale' => $categoryDistWholesale,
                'stock_value_by_brand_retail' => $brandDistRetail,
                'stock_value_by_brand_wholesale' => $brandDistWholesale,
                'top_by_stock_value' => $topByValue,
                'top_by_stock_value_retail' => $topByValueRetail,
                'top_by_stock_value_wholesale' => $topByValueWholesale,
                'top_by_quantity' => $topByQty,
                'movement_trend' => $movementTrend,
                'movement_type_distribution' => $typeDist,
            ],
        ]);
    }

    protected function buildMovementTrend(Request $request, string $groupBy): array
    {
        $dateFrom = $request->get('date_from') ?: now()->startOfYear()->toDateString();
        $dateTo = $request->get('date_to') ?: now()->endOfYear()->toDateString();

        // MySQL-only DATE_FORMAT — SQLite (tests) gets the strftime equivalent.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily': $dateFormat = '%Y-%m-%d'; break;
            case 'weekly': $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v'; break;
            case 'yearly': $dateFormat = '%Y'; break;
            default: $dateFormat = '%Y-%m'; break;
        }
        $periodSql = $sqlite
            ? "strftime('{$dateFormat}', created_at)"
            : "DATE_FORMAT(created_at, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        $movementQuery = StockMovement::query()
            ->whereBetween('created_at', [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59']);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $movementQuery->where('branch_id', $request->branch_id); }
        if ($request->filled('product_id')) $movementQuery->where('product_id', $request->product_id);
        if ($request->filled('category_id')) $movementQuery->whereHas('product', fn ($q) => $q->where('category_id', $request->category_id));
        if ($request->filled('brand_id')) $movementQuery->whereHas('product', fn ($q) => $q->where('brand_id', $request->brand_id));
        if ($request->filled('movement_type')) $movementQuery->where('movement_type', $request->movement_type);

        $trendData = $movementQuery
            ->selectRaw("{$periodSql} as period")
            ->selectRaw("SUM(CASE WHEN quantity_delta > 0 THEN quantity_delta ELSE 0 END) as inflow")
            ->selectRaw("SUM(CASE WHEN quantity_delta < 0 THEN ABS(quantity_delta) ELSE 0 END) as outflow")
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $inflowData = [];
        $outflowData = [];

        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $row = $trendData->get($period);
            $inflowData[] = ['label' => $label, 'value' => (float) ($row->inflow ?? 0)];
            $outflowData[] = ['label' => $label, 'value' => (float) ($row->outflow ?? 0)];
        }

        return [
            ['name' => 'Inflow', 'color' => '#22c55e', 'data' => $inflowData],
            ['name' => 'Outflow', 'color' => '#ef4444', 'data' => $outflowData],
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
    //  Stock Levels (main table)
    // -----------------------------------------------------------------------
    public function stockLevels(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id')
            ->leftJoin('product_units', 'products.unit_id', '=', 'product_units.id');
        $query = $this->applyStockFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('product_categories.name', 'like', "%{$search}%")
                    ->orWhere('product_brands.name', 'like', "%{$search}%");
            });
        }

        $query->select(
            'products.id',
            'products.name as product_name',
            'products.sku',
            'product_categories.name as category_name',
            'product_brands.name as brand_name',
            'product_units.short_name as unit_name',
            'products.cost_price',
            'products.selling_price',
            'products.wholesale_price',
            'products.reorder_level',
            'products.reorder_quantity',
            'products.track_stock',
            DB::raw('SUM(master_product_stocks.quantity) as on_hand'),
            DB::raw('SUM(master_product_stocks.reserved_quantity) as reserved'),
            DB::raw('SUM(master_product_stocks.available_quantity) as available')
        )->selectSub(
            \App\Models\POSbot\ProductBatch::query()
                ->selectRaw('COUNT(*)')
                ->whereColumn('product_batches.product_id', 'products.id'),
            'batch_count'
        )->groupBy('products.id', 'products.name', 'products.sku', 'product_categories.name', 'product_brands.name', 'product_units.short_name', 'products.cost_price', 'products.selling_price', 'products.wholesale_price', 'products.reorder_level', 'products.reorder_quantity', 'products.track_stock');

        $qty = 'COALESCE(SUM(master_product_stocks.quantity), 0)';
        $reorder = 'COALESCE(MAX(products.reorder_level), 0)';
        match ($request->input('stock_status')) {
            'out_of_stock' => $query->havingRaw("{$qty} <= 0"),
            'low_stock' => $query->havingRaw("{$qty} > 0 AND {$reorder} > 0 AND {$qty} <= {$reorder}"),
            'overstock' => $query->havingRaw("{$reorder} > 0 AND {$qty} > ({$reorder} * 2)"),
            'in_stock' => $query->havingRaw("{$qty} > 0 AND ({$reorder} <= 0 OR ({$qty} > {$reorder} AND {$qty} <= ({$reorder} * 2)))"),
            default => null,
        };

        $this->applySort($query, $request, [
            'product_name' => 'products.name',
            'sku' => 'products.sku',
            'on_hand' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity) {$dir}"),
            'reserved' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.reserved_quantity) {$dir}"),
            'available' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.available_quantity) {$dir}"),
            'reorder_level' => 'products.reorder_level',
            'stock_status' => fn ($q, $dir) => $q->orderByRaw("CASE WHEN {$qty} <= 0 THEN 0 WHEN {$reorder} > 0 AND {$qty} <= {$reorder} THEN 1 WHEN {$reorder} > 0 AND {$qty} > ({$reorder} * 2) THEN 3 ELSE 2 END {$dir}"),
            'cost_price' => 'products.cost_price',
            'selling_price' => 'products.selling_price',
            'wholesale_price' => 'products.wholesale_price',
            'stock_value_cost' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * products.cost_price) {$dir}"),
            'stock_value_retail' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * products.selling_price) {$dir}"),
            'stock_value_wholesale' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * products.wholesale_price) {$dir}"),
            'potential_profit_retail' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * (products.selling_price - products.cost_price)) {$dir}"),
            'potential_profit_wholesale' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * (products.wholesale_price - products.cost_price)) {$dir}"),
            'batch_count' => 'batch_count',
        ], 'products.name', 'asc', 'products.id');

        if ($resp = $this->maybeExport($request, $query, $this->stockLevelExportColumns(), 'stock-report-levels', 'Stock Levels')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($row) {
            $onHand = (float) $row->on_hand;
            $reorder = (float) $row->reorder_level;
            $costPrice = (float) $row->cost_price;
            $sellingPrice = (float) $row->selling_price;
            $wholesalePrice = (float) $row->wholesale_price;

            return [
                'id' => $row->id,
                'product_name' => $row->product_name,
                'sku' => $row->sku ?: '—',
                'category' => $row->category_name ?: '—',
                'brand' => $row->brand_name ?: '—',
                'unit' => $row->unit_name,
                'on_hand' => $onHand,
                'reserved' => (float) $row->reserved,
                'available' => (float) $row->available,
                'reorder_level' => $reorder,
                'reorder_quantity' => (float) $row->reorder_quantity,
                'stock_status' => $this->classifyStockStatus($onHand, $reorder),
                'cost_price' => $costPrice,
                'selling_price' => $sellingPrice,
                'wholesale_price' => $wholesalePrice,
                'stock_value_cost' => $onHand * $costPrice,
                'stock_value_retail' => $onHand * $sellingPrice,
                'stock_value_wholesale' => $onHand * $wholesalePrice,
                'potential_profit_retail' => $onHand * ($sellingPrice - $costPrice),
                'potential_profit_wholesale' => $onHand * ($wholesalePrice - $costPrice),
                'batch_count' => (int) ($row->batch_count ?? 0),
                'track_stock' => (bool) $row->track_stock,
            ];
        });

        return response()->json($items);
    }

    // -----------------------------------------------------------------------
    //  By Branch
    // -----------------------------------------------------------------------
    public function byBranch(Request $request): JsonResponse
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->leftJoin('branches', 'master_product_stocks.branch_id', '=', 'branches.id');
        $query = $this->applyStockFilters($request, $query);

        $rows = (clone $query)
            ->select(
                'master_product_stocks.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('COUNT(DISTINCT master_product_stocks.product_id) as product_count'),
                DB::raw('SUM(master_product_stocks.quantity) as total_quantity'),
                DB::raw('SUM(master_product_stocks.quantity * products.cost_price) as stock_value_cost'),
                DB::raw('SUM(master_product_stocks.quantity * products.selling_price) as stock_value_retail'),
                DB::raw('SUM(master_product_stocks.quantity * products.wholesale_price) as stock_value_wholesale')
            )
            ->groupBy('master_product_stocks.branch_id', 'branches.name', 'branches.code')
            ->orderByDesc('stock_value_cost')
            ->get();

        // Low/out of stock per branch
        $lowStockPerBranch = (clone $query)
            ->select(
                'master_product_stocks.branch_id',
                'master_product_stocks.product_id',
                DB::raw('SUM(master_product_stocks.quantity) as on_hand'),
                DB::raw('MAX(products.reorder_level) as reorder_level')
            )
            ->groupBy('master_product_stocks.branch_id', 'master_product_stocks.product_id')
            ->get()
            ->groupBy('branch_id')
            ->map(function ($products) {
                $low = 0; $out = 0;
                foreach ($products as $p) {
                    $status = $this->classifyStockStatus((float) $p->on_hand, (float) $p->reorder_level);
                    if ($status === 'LOW_STOCK') $low++;
                    elseif ($status === 'OUT_OF_STOCK') $out++;
                }
                return ['low' => $low, 'out' => $out];
            });

        $data = $rows->map(function ($row, $idx) use ($lowStockPerBranch) {
            $branchKey = $row->branch_id;
            $lowStockInfo = $lowStockPerBranch->get($branchKey) ?? ['low' => 0, 'out' => 0];
            return [
                'id' => $row->branch_id ?? ('null-' . $idx),
                'branch_name' => $row->branch_name ?: 'Head Office',
                'branch_code' => $row->branch_code ?: 'HO',
                'product_count' => (int) $row->product_count,
                'total_quantity' => (float) $row->total_quantity,
                'stock_value_cost' => (float) $row->stock_value_cost,
                'stock_value_retail' => (float) $row->stock_value_retail,
                'stock_value_wholesale' => (float) $row->stock_value_wholesale,
                'low_stock_count' => $lowStockInfo['low'],
                'out_of_stock_count' => $lowStockInfo['out'],
            ];
        });

        return response()->json(['data' => $data]);
    }

    // -----------------------------------------------------------------------
    //  By Category
    // -----------------------------------------------------------------------
    public function byCategory(Request $request): JsonResponse
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id');
        $query = $this->applyStockFilters($request, $query);

        $rows = (clone $query)
            ->select(
                'product_categories.id',
                'product_categories.name as category_name',
                DB::raw('COUNT(DISTINCT master_product_stocks.product_id) as product_count'),
                DB::raw('SUM(master_product_stocks.quantity) as total_quantity'),
                DB::raw('SUM(master_product_stocks.quantity * products.cost_price) as stock_value_cost'),
                DB::raw('SUM(master_product_stocks.quantity * products.selling_price) as stock_value_retail'),
                DB::raw('SUM(master_product_stocks.quantity * products.wholesale_price) as stock_value_wholesale')
            )
            ->groupBy('product_categories.id', 'product_categories.name')
            ->orderByDesc('stock_value_cost')
            ->get();

        // Low stock per category
        $lowStockPerCat = (clone $query)
            ->select(
                'product_categories.id as cat_id',
                'master_product_stocks.product_id',
                DB::raw('SUM(master_product_stocks.quantity) as on_hand'),
                DB::raw('MAX(products.reorder_level) as reorder_level')
            )
            ->groupBy('product_categories.id', 'master_product_stocks.product_id')
            ->get()
            ->groupBy('cat_id')
            ->map(function ($products) {
                $low = 0;
                foreach ($products as $p) {
                    $status = $this->classifyStockStatus((float) $p->on_hand, (float) $p->reorder_level);
                    if ($status === 'LOW_STOCK' || $status === 'OUT_OF_STOCK') $low++;
                }
                return $low;
            });

        $data = $rows->map(function ($row, $idx) use ($lowStockPerCat) {
            $cost = (float) $row->stock_value_cost;
            $retail = (float) $row->stock_value_retail;
            $wholesale = (float) $row->stock_value_wholesale;
            return [
                'id' => $row->id ?? ('null-' . $idx),
                'category_name' => $row->category_name ?: 'Uncategorized',
                'product_count' => (int) $row->product_count,
                'total_quantity' => (float) $row->total_quantity,
                'stock_value_cost' => $cost,
                'stock_value_retail' => $retail,
                'stock_value_wholesale' => $wholesale,
                'potential_profit_retail' => $retail - $cost,
                'potential_profit_wholesale' => $wholesale - $cost,
                'low_stock_count' => $lowStockPerCat->get($row->id, 0),
            ];
        });

        return response()->json(['data' => $data]);
    }

    // -----------------------------------------------------------------------
    //  By Brand
    // -----------------------------------------------------------------------
    public function byBrand(Request $request): JsonResponse
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id');
        $query = $this->applyStockFilters($request, $query);

        $rows = (clone $query)
            ->select(
                'product_brands.id',
                'product_brands.name as brand_name',
                DB::raw('COUNT(DISTINCT master_product_stocks.product_id) as product_count'),
                DB::raw('SUM(master_product_stocks.quantity) as total_quantity'),
                DB::raw('SUM(master_product_stocks.quantity * products.cost_price) as stock_value_cost'),
                DB::raw('SUM(master_product_stocks.quantity * products.selling_price) as stock_value_retail'),
                DB::raw('SUM(master_product_stocks.quantity * products.wholesale_price) as stock_value_wholesale')
            )
            ->groupBy('product_brands.id', 'product_brands.name')
            ->orderByDesc('stock_value_cost')
            ->get();

        $lowStockPerBrand = (clone $query)
            ->select(
                'product_brands.id as brand_id',
                'master_product_stocks.product_id',
                DB::raw('SUM(master_product_stocks.quantity) as on_hand'),
                DB::raw('MAX(products.reorder_level) as reorder_level')
            )
            ->groupBy('product_brands.id', 'master_product_stocks.product_id')
            ->get()
            ->groupBy('brand_id')
            ->map(function ($products) {
                $low = 0;
                foreach ($products as $p) {
                    $status = $this->classifyStockStatus((float) $p->on_hand, (float) $p->reorder_level);
                    if ($status === 'LOW_STOCK' || $status === 'OUT_OF_STOCK') $low++;
                }
                return $low;
            });

        $data = $rows->map(function ($row, $idx) use ($lowStockPerBrand) {
            $cost = (float) $row->stock_value_cost;
            $retail = (float) $row->stock_value_retail;
            $wholesale = (float) $row->stock_value_wholesale;
            return [
                'id' => $row->id ?? ('null-' . $idx),
                'brand_name' => $row->brand_name ?: 'No Brand',
                'product_count' => (int) $row->product_count,
                'total_quantity' => (float) $row->total_quantity,
                'stock_value_cost' => $cost,
                'stock_value_retail' => $retail,
                'stock_value_wholesale' => $wholesale,
                'potential_profit_retail' => $retail - $cost,
                'potential_profit_wholesale' => $wholesale - $cost,
                'low_stock_count' => $lowStockPerBrand->get($row->id, 0),
            ];
        });

        return response()->json(['data' => $data]);
    }

    // -----------------------------------------------------------------------
    //  Movements
    // -----------------------------------------------------------------------
    public function movements(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = StockMovement::query()
            ->leftJoin('products as movement_products', 'stock_movements.product_id', '=', 'movement_products.id')
            ->leftJoin('product_batches as movement_batches', 'stock_movements.batch_id', '=', 'movement_batches.id')
            ->leftJoin('branches as movement_branches', 'stock_movements.branch_id', '=', 'movement_branches.id')
            ->select(
                'stock_movements.*',
                'movement_products.name as product_name',
                'movement_products.sku as product_sku',
                'movement_batches.batch_number',
                'movement_branches.name as branch_name'
            );
        $query = $this->applyMovementFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('stock_movements.reference_no', 'like', "%{$search}%")
                    ->orWhere('stock_movements.party_name', 'like', "%{$search}%")
                    ->orWhere('stock_movements.user_name', 'like', "%{$search}%")
                    ->orWhere('stock_movements.movement_type', 'like', "%{$search}%")
                    ->orWhere('movement_products.name', 'like', "%{$search}%")
                    ->orWhere('movement_products.sku', 'like', "%{$search}%")
                    ->orWhere('movement_batches.batch_number', 'like', "%{$search}%")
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
            'batch_number' => 'movement_batches.batch_number',
            'quantity_delta' => 'stock_movements.quantity_delta',
            'new_qty' => 'stock_movements.new_qty',
            'unit_cost' => 'stock_movements.unit_cost',
            'branch' => 'movement_branches.name',
            'user_name' => 'stock_movements.user_name',
        ], 'stock_movements.created_at');

        if ($resp = $this->maybeExport($request, $query, $this->movementExportColumns(), 'stock-report-movements', 'Stock Movements')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        // Resolve the purchase doc behind GRN-type references so the grid
        // shows the entry the user created (PO) beside the receipt (GRN).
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
                'product_name' => $m->product_name,
                'sku' => $m->product_sku,
                'batch_number' => $m->batch_number,
                'original_qty' => (float) $m->original_qty,
                'quantity_delta' => (float) $m->quantity_delta,
                'new_qty' => (float) $m->new_qty,
                'unit_cost' => (float) $m->unit_cost,
                'branch' => $m->branch_name,
                'user_name' => $m->user_name,
                'notes' => $m->notes,
            ];
        });

        return response()->json($items);
    }

    // -----------------------------------------------------------------------
    //  Transfers
    // -----------------------------------------------------------------------
    public function transfers(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = StockTransfer::query()
            ->leftJoin('branches as source_branches', 'stock_transfers.source_branch_id', '=', 'source_branches.id')
            ->leftJoin('branches as destination_branches', 'stock_transfers.destination_branch_id', '=', 'destination_branches.id')
            ->leftJoin('users as transfer_creators', 'stock_transfers.created_by', '=', 'transfer_creators.id')
            ->select(
                'stock_transfers.*',
                'source_branches.name as source_branch_name',
                'destination_branches.name as destination_branch_name',
                'transfer_creators.name as created_by_name'
            );
        $query = $this->applyTransferFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('stock_transfers.transfer_number', 'like', "%{$search}%")
                    ->orWhere('stock_transfers.status', 'like', "%{$search}%")
                    ->orWhere('stock_transfers.carrier_name', 'like', "%{$search}%")
                    ->orWhere('source_branches.name', 'like', "%{$search}%")
                    ->orWhere('destination_branches.name', 'like', "%{$search}%")
                    ->orWhere('transfer_creators.name', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'transfer_number' => 'stock_transfers.transfer_number',
            'dispatch_date' => 'stock_transfers.dispatch_date',
            'received_date' => 'stock_transfers.received_date',
            'status' => 'stock_transfers.status',
            'source_branch' => 'source_branches.name',
            'destination_branch' => 'destination_branches.name',
            'total_items' => 'stock_transfers.total_items',
            'total_quantity' => 'stock_transfers.total_quantity',
            'total_value' => 'stock_transfers.total_value',
            'carrier_name' => 'stock_transfers.carrier_name',
            'created_by' => 'transfer_creators.name',
        ], 'stock_transfers.dispatch_date');

        if ($resp = $this->maybeExport($request, $query, $this->transferExportColumns(), 'stock-report-transfers', 'Stock Transfers')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($t) {
            return [
                'id' => $t->id,
                'transfer_number' => $t->transfer_number,
                'dispatch_date' => $t->dispatch_date?->toDateString(),
                'received_date' => $t->received_date?->toDateString(),
                'status' => $t->status,
                'source_branch' => $t->source_branch_name ?: 'Head Office',
                'destination_branch' => $t->destination_branch_name ?: 'Head Office',
                'total_items' => (int) $t->total_items,
                'total_quantity' => (float) $t->total_quantity,
                'total_value' => (float) $t->total_value,
                'carrier_name' => $t->carrier_name,
                'created_by' => $t->created_by_name,
            ];
        });

        return response()->json($items);
    }

    // -----------------------------------------------------------------------
    //  Low Stock Alerts
    // -----------------------------------------------------------------------
    public function lowStock(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id')
            ->leftJoin('suppliers', 'products.supplier_id', '=', 'suppliers.id');
        $query = $this->applyStockFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('product_categories.name', 'like', "%{$search}%")
                    ->orWhere('product_brands.name', 'like', "%{$search}%")
                    ->orWhere('suppliers.name', 'like', "%{$search}%");
            });
        }

        $query->select(
            'products.id',
            'products.name as product_name',
            'products.sku',
            'product_categories.name as category_name',
            'product_brands.name as brand_name',
            'products.reorder_level',
            'products.reorder_quantity',
            'products.cost_price',
            'products.selling_price',
            'products.wholesale_price',
            'suppliers.name as supplier_name',
            DB::raw('SUM(master_product_stocks.quantity) as on_hand')
        )->selectSub(
            PurchaseOrderItem::query()
                ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
                ->whereColumn('purchase_order_items.product_id', 'products.id')
                ->orderByDesc('purchase_order_items.created_at')
                ->limit(1)
                ->select('purchase_order_items.unit_cost'),
            'last_purchase_cost'
        )->groupBy('products.id', 'products.name', 'products.sku', 'product_categories.name', 'product_brands.name', 'products.reorder_level', 'products.reorder_quantity', 'products.cost_price', 'products.selling_price', 'products.wholesale_price', 'suppliers.name')
            ->havingRaw('SUM(master_product_stocks.quantity) <= MAX(products.reorder_level)');

        $qty = 'COALESCE(SUM(master_product_stocks.quantity), 0)';
        $reorder = 'COALESCE(MAX(products.reorder_level), 0)';
        match ($request->input('stock_status')) {
            'out_of_stock' => $query->havingRaw("{$qty} <= 0"),
            'low_stock' => $query->havingRaw("{$qty} > 0 AND {$reorder} > 0 AND {$qty} <= {$reorder}"),
            'overstock' => $query->havingRaw("{$reorder} > 0 AND {$qty} > ({$reorder} * 2)"),
            'in_stock' => $query->havingRaw("{$qty} > 0 AND ({$reorder} <= 0 OR ({$qty} > {$reorder} AND {$qty} <= ({$reorder} * 2)))"),
            default => null,
        };

        $scalarMax = DB::connection()->getDriverName() === 'mysql' ? 'GREATEST' : 'MAX';
        $this->applySort($query, $request, [
            'product_name' => 'products.name',
            'sku' => 'products.sku',
            'category' => 'product_categories.name',
            'brand' => 'product_brands.name',
            'on_hand' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity) {$dir}"),
            'reorder_level' => 'products.reorder_level',
            'stock_status' => fn ($q, $dir) => $q->orderByRaw("CASE WHEN {$qty} <= 0 THEN 0 ELSE 1 END {$dir}"),
            'shortfall' => fn ($q, $dir) => $q->orderByRaw("CASE WHEN {$qty} <= 0 THEN MAX(products.reorder_quantity) ELSE {$scalarMax}(0, {$reorder} - {$qty}) END {$dir}"),
            'suggested_order' => fn ($q, $dir) => $q->orderByRaw("{$scalarMax}(MAX(products.reorder_quantity), CASE WHEN {$qty} <= 0 THEN MAX(products.reorder_quantity) ELSE {$scalarMax}(0, {$reorder} - {$qty}) END) {$dir}"),
            'last_purchase_cost' => 'last_purchase_cost',
            'supplier' => 'suppliers.name',
            'stock_value_cost' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * products.cost_price) {$dir}"),
            'stock_value_retail' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * products.selling_price) {$dir}"),
            'stock_value_wholesale' => fn ($q, $dir) => $q->orderByRaw("SUM(master_product_stocks.quantity * products.wholesale_price) {$dir}"),
        ], 'products.name', 'asc', 'products.id');

        if ($resp = $this->maybeExport($request, $query, $this->lowStockExportColumns(), 'stock-report-low-stock-alerts', 'Low Stock Alerts')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($row) {
            $onHand = (float) $row->on_hand;
            $reorder = (float) $row->reorder_level;
            $reorderQty = (float) $row->reorder_quantity;
            $status = $this->classifyStockStatus($onHand, $reorder);
            $shortfall = $onHand <= 0 ? $reorderQty : max(0, $reorder - $onHand);
            $suggestedOrder = max($reorderQty, $shortfall);

            return [
                'id' => $row->id,
                'product_name' => $row->product_name,
                'sku' => $row->sku ?: '—',
                'category' => $row->category_name ?: '—',
                'brand' => $row->brand_name ?: '—',
                'on_hand' => $onHand,
                'reorder_level' => $reorder,
                'reorder_quantity' => $reorderQty,
                'stock_status' => $status,
                'shortfall' => round($shortfall, 4),
                'suggested_order' => round($suggestedOrder, 4),
                'last_purchase_cost' => $row->last_purchase_cost !== null ? (float) $row->last_purchase_cost : null,
                'supplier' => $row->supplier_name,
                'cost_price' => (float) $row->cost_price,
                'selling_price' => (float) $row->selling_price,
                'wholesale_price' => (float) $row->wholesale_price,
                'stock_value_cost' => $onHand * (float) $row->cost_price,
                'stock_value_retail' => $onHand * (float) $row->selling_price,
                'stock_value_wholesale' => $onHand * (float) $row->wholesale_price,
            ];
        });

        return response()->json($items);
    }

    // -----------------------------------------------------------------------
    //  Valuation Detail (per product per branch)
    // -----------------------------------------------------------------------
    public function valuationDetail(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->leftJoin('branches', 'master_product_stocks.branch_id', '=', 'branches.id')
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id');
        $query = $this->applyStockFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('product_categories.name', 'like', "%{$search}%")
                    ->orWhere('product_brands.name', 'like', "%{$search}%")
                    ->orWhere('branches.name', 'like', "%{$search}%");
            });
        }

        $query->select(
            'master_product_stocks.id',
            'products.name as product_name',
            'products.sku',
            'product_categories.name as category_name',
            'product_brands.name as brand_name',
            'branches.name as branch_name',
            'master_product_stocks.quantity as on_hand',
            'products.cost_price',
            'products.selling_price',
            'products.wholesale_price'
        );

        $this->applySort($query, $request, [
            'product_name' => 'products.name',
            'sku' => 'products.sku',
            'category' => 'product_categories.name',
            'brand' => 'product_brands.name',
            'branch' => 'branches.name',
            'on_hand' => 'master_product_stocks.quantity',
            'cost_price' => 'products.cost_price',
            'selling_price' => 'products.selling_price',
            'wholesale_price' => 'products.wholesale_price',
            'stock_value_cost' => fn ($q, $dir) => $q->orderByRaw("master_product_stocks.quantity * products.cost_price {$dir}"),
            'stock_value_retail' => fn ($q, $dir) => $q->orderByRaw("master_product_stocks.quantity * products.selling_price {$dir}"),
            'stock_value_wholesale' => fn ($q, $dir) => $q->orderByRaw("master_product_stocks.quantity * products.wholesale_price {$dir}"),
            'potential_profit_retail' => fn ($q, $dir) => $q->orderByRaw("master_product_stocks.quantity * (products.selling_price - products.cost_price) {$dir}"),
            'potential_profit_wholesale' => fn ($q, $dir) => $q->orderByRaw("master_product_stocks.quantity * (products.wholesale_price - products.cost_price) {$dir}"),
        ], 'products.name', 'asc');

        if ($resp = $this->maybeExport($request, $query, $this->valuationExportColumns(), 'stock-report-valuation-detail', 'Stock Valuation Detail')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($row) {
            $onHand = (float) $row->on_hand;
            $cost = (float) $row->cost_price;
            $retail = (float) $row->selling_price;
            $wholesale = (float) $row->wholesale_price;
            return [
                'id' => $row->id,
                'product_name' => $row->product_name,
                'sku' => $row->sku ?: '—',
                'category' => $row->category_name ?: '—',
                'brand' => $row->brand_name ?: '—',
                'branch' => $row->branch_name ?: 'Head Office',
                'on_hand' => $onHand,
                'cost_price' => $cost,
                'selling_price' => $retail,
                'wholesale_price' => $wholesale,
                'stock_value_cost' => $onHand * $cost,
                'stock_value_retail' => $onHand * $retail,
                'stock_value_wholesale' => $onHand * $wholesale,
                'potential_profit_retail' => $onHand * ($retail - $cost),
                'potential_profit_wholesale' => $onHand * ($wholesale - $cost),
            ];
        });

        return response()->json($items);
    }
}
