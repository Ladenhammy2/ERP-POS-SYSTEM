<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Sale;
use App\Models\POSbot\PurchaseOrder;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class DeadStockReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;

    protected function itemExportColumns(): array
    {
        return [
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'category', 'label' => __('Category')],
            ['key' => 'brand', 'label' => __('Brand')],
            ['key' => 'on_hand', 'label' => __('On Hand')],
            ['key' => 'stock_value_cost', 'label' => __('Value (Cost)'), 'format' => 'money'],
            ['key' => 'stock_value_retail', 'label' => __('Value (Retail)'), 'format' => 'money'],
            ['key' => 'last_sale_date', 'label' => __('Last Sale'), 'format' => 'date'],
            ['key' => 'days_idle', 'label' => __('Days Idle')],
            ['key' => 'qty_sold_year', 'label' => __('Sold (12 mo)')],
            ['key' => 'last_purchase_date', 'label' => __('Last Purchase'), 'format' => 'date'],
            ['key' => 'aging_class', 'label' => __('Status')],
        ];
    }

    /**
     * Resolve the dead-stock parameters from the request.
     * A product counts as dead when it has stock on hand and either its last
     * completed sale is at least `dead_after` days before the as-of date, or it
     * has never sold and has existed for the full dead period.
     */
    protected function params(Request $request): array
    {
        BranchScope::assertCanAccess($request->branch_id);
        $asOf = Carbon::parse($request->get('as_of') ?: now()->toDateString())->startOfDay();
        $days = max(1, (int) $request->get('dead_after', 90));

        return [
            'as_of' => $asOf,
            'days' => $days,
            'cutoff' => $asOf->copy()->subDays($days),
            'year_ago' => $asOf->copy()->subYear()->toDateString(),
            'include_never' => $request->get('include_never_sold', '1') !== '0',
        ];
    }

    /**
     * Base stock query: master_product_stocks joined to products with the
     * shared branch/product/category/brand filters.
     */
    protected function baseStockQuery(Request $request)
    {
        $query = MasterProductStock::query()
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')
            ->whereNull('products.deleted_at');

        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('master_product_stocks.branch_id', $request->branch_id); }
        if ($request->filled('product_id')) $query->where('master_product_stocks.product_id', $request->product_id);
        if ($request->filled('category_id')) $query->where('products.category_id', $request->category_id);
        if ($request->filled('brand_id')) $query->where('products.brand_id', $request->brand_id);

        return $query;
    }

    /**
     * Per-product on-hand rows (on_hand > 0) with descriptive fields.
     */
    protected function stockRows(Request $request)
    {
        return $this->baseStockQuery($request)
            ->leftJoin('product_categories', 'products.category_id', '=', 'product_categories.id')
            ->leftJoin('product_brands', 'products.brand_id', '=', 'product_brands.id')
            ->select(
                'products.id',
                'products.name as product_name',
                'products.sku',
                'product_categories.name as category_name',
                'product_brands.name as brand_name',
                'products.cost_price',
                'products.selling_price',
                'products.created_at as product_created_at',
                DB::raw('SUM(master_product_stocks.quantity) as on_hand')
            )
            ->groupBy(
                'products.id', 'products.name', 'products.sku',
                'product_categories.name', 'product_brands.name',
                'products.cost_price', 'products.selling_price', 'products.created_at'
            )
            ->havingRaw('SUM(master_product_stocks.quantity) > 0')
            ->get();
    }

    /**
     * Per-product sales aggregates: last completed sale date (<= as-of) and
     * quantity sold in the trailing 12 months.
     */
    protected function salesAggregates(Request $request, array $p)
    {
        return Sale::query()
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereDate('sales.sale_date', '<=', $p['as_of']->toDateString())
            ->when($request->filled('branch_id'), fn ($q) => $q->where('sales.branch_id', $request->branch_id))
            ->selectRaw('sale_items.product_id')
            ->selectRaw('MAX(sales.sale_date) as last_sale_date')
            ->selectRaw(
                'SUM(CASE WHEN sales.sale_date >= ? THEN sale_items.quantity ELSE 0 END) as qty_sold_year',
                [$p['year_ago']]
            )
            ->groupBy('sale_items.product_id')
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Per-product last purchase order date.
     */
    protected function purchaseAggregates(Request $request)
    {
        return PurchaseOrder::query()
            ->join('purchase_order_items', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->when($request->filled('branch_id'), fn ($q) => $q->where('purchase_orders.branch_id', $request->branch_id))
            ->selectRaw('purchase_order_items.product_id, MAX(purchase_orders.order_date) as last_purchase_date')
            ->groupBy('purchase_order_items.product_id')
            ->get()
            ->keyBy('product_id');
    }

    /**
     * Build the dead-stock row set shared by items/summary/charts/breakdowns.
     */
    protected function deadRows(Request $request): array
    {
        $p = $this->params($request);
        $asOf = $p['as_of'];
        $cutoff = $p['cutoff'];

        $stockRows = $this->stockRows($request);
        $salesAgg = $this->salesAggregates($request, $p);
        $purchaseAgg = $this->purchaseAggregates($request);

        return $stockRows->map(function ($row) use ($salesAgg, $purchaseAgg, $p, $asOf, $cutoff) {
            $onHand = (float) $row->on_hand;
            $sale = $salesAgg->get($row->id);
            $lastSaleDate = $sale?->last_sale_date;
            $neverSold = $lastSaleDate === null;
            $productCreatedAt = $row->product_created_at ? Carbon::parse($row->product_created_at)->startOfDay() : null;

            if ($neverSold) {
                if (!$p['include_never']) return null;
                // Only counts as dead once it has existed for the full dead period.
                if ($productCreatedAt && $productCreatedAt->gt($cutoff)) return null;
                $daysIdle = $productCreatedAt ? (int) $productCreatedAt->diffInDays($asOf) : $p['days'];
                $aging = 'NEVER_SOLD';
            } else {
                $daysIdle = (int) Carbon::parse($lastSaleDate)->startOfDay()->diffInDays($asOf);
                if ($daysIdle < $p['days']) return null;
                $aging = $daysIdle >= 180 ? 'CRITICAL' : 'DEAD';
            }

            $cost = (float) $row->cost_price;
            $retail = (float) $row->selling_price;

            return [
                'id' => $row->id,
                'product_name' => $row->product_name,
                'sku' => $row->sku ?: '—',
                'category' => $row->category_name ?: 'Uncategorized',
                'brand' => $row->brand_name ?: 'No Brand',
                'on_hand' => $onHand,
                'cost_price' => $cost,
                'selling_price' => $retail,
                'stock_value_cost' => $onHand * $cost,
                'stock_value_retail' => $onHand * $retail,
                'last_sale_date' => $lastSaleDate,
                'days_idle' => $daysIdle,
                'qty_sold_year' => (float) ($sale?->qty_sold_year ?? 0),
                'last_purchase_date' => $purchaseAgg->get($row->id)?->last_purchase_date,
                'product_created_at' => $row->product_created_at,
                'aging_class' => $aging,
            ];
        })->filter()->sortByDesc('stock_value_cost')->values()->all();
    }

    // -----------------------------------------------------------------------
    //  Summary
    // -----------------------------------------------------------------------
    public function summary(Request $request): JsonResponse
    {
        $dead = collect($this->deadRows($request));

        $totalInventoryCost = (float) ($this->baseStockQuery($request)
            ->selectRaw('SUM(master_product_stocks.quantity * products.cost_price) as v')
            ->first()->v ?? 0);

        $deadValueCost = (float) $dead->sum('stock_value_cost');
        $soldDead = $dead->where('aging_class', '!=', 'NEVER_SOLD');

        return response()->json([
            'data' => [
                'dead_items' => $dead->count(),
                'dead_quantity' => (float) $dead->sum('on_hand'),
                'dead_value_cost' => $deadValueCost,
                'dead_value_retail' => (float) $dead->sum('stock_value_retail'),
                'total_inventory_value_cost' => $totalInventoryCost,
                'dead_pct_of_inventory' => $totalInventoryCost > 0 ? ($deadValueCost / $totalInventoryCost) * 100 : 0,
                'never_sold_count' => $dead->where('aging_class', 'NEVER_SOLD')->count(),
                'critical_count' => $dead->where('aging_class', 'CRITICAL')->count(),
                'avg_days_idle' => $soldDead->count() > 0 ? round($soldDead->avg('days_idle'), 1) : null,
            ],
        ]);
    }

    // -----------------------------------------------------------------------
    //  Charts
    // -----------------------------------------------------------------------
    public function charts(Request $request): JsonResponse
    {
        $p = $this->params($request);
        $asOf = $p['as_of'];

        // Aging distribution across ALL stocked products (value at cost).
        $stockRows = $this->stockRows($request);
        $salesAgg = $this->salesAggregates($request, $p);

        $buckets = [
            '0-30' => ['label' => __('0-30 Days'), 'value' => 0.0],
            '31-60' => ['label' => __('31-60 Days'), 'value' => 0.0],
            '61-90' => ['label' => __('61-90 Days'), 'value' => 0.0],
            '91-180' => ['label' => __('91-180 Days'), 'value' => 0.0],
            '180+' => ['label' => __('180+ Days'), 'value' => 0.0],
            'never' => ['label' => __('Never Sold'), 'value' => 0.0],
        ];

        foreach ($stockRows as $row) {
            $value = (float) $row->on_hand * (float) $row->cost_price;
            $lastSale = $salesAgg->get($row->id)?->last_sale_date;
            if ($lastSale === null) {
                $buckets['never']['value'] += $value;
                continue;
            }
            $daysIdle = (int) Carbon::parse($lastSale)->startOfDay()->diffInDays($asOf);
            $key = $daysIdle <= 30 ? '0-30'
                : ($daysIdle <= 60 ? '31-60'
                : ($daysIdle <= 90 ? '61-90'
                : ($daysIdle <= 180 ? '91-180' : '180+')));
            $buckets[$key]['value'] += $value;
        }

        $agingDistribution = collect($buckets)->filter(fn ($b) => $b['value'] > 0)->values()->toArray();

        // Dead rows for value-by-category / brand / top products.
        $dead = collect($this->deadRows($request));

        $deadByCategory = $dead->groupBy('category')
            ->map(fn ($rows, $name) => ['label' => $name, 'value' => (float) $rows->sum('stock_value_cost')])
            ->sortByDesc('value')->values()->toArray();

        $deadByBrand = $dead->groupBy('brand')
            ->map(fn ($rows, $name) => ['label' => $name, 'value' => (float) $rows->sum('stock_value_cost')])
            ->sortByDesc('value')->values()->toArray();

        $topDeadByValue = $dead->sortByDesc('stock_value_cost')->take(10)
            ->map(fn ($r) => ['label' => $r['product_name'], 'value' => (float) $r['stock_value_cost']])
            ->values()->toArray();

        return response()->json([
            'data' => [
                'aging_distribution' => $agingDistribution,
                'dead_value_by_category' => $deadByCategory,
                'dead_value_by_brand' => $deadByBrand,
                'top_dead_by_value' => $topDeadByValue,
            ],
        ]);
    }

    // -----------------------------------------------------------------------
    //  Items (main table)
    // -----------------------------------------------------------------------
    public function items(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $rows = collect($this->deadRows($request));

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $rows = $rows->filter(function ($row) use ($search) {
                return str_contains(strtolower(implode(' ', array_filter([
                    $row['product_name'] ?? '',
                    $row['sku'] ?? '',
                    $row['category'] ?? '',
                    $row['brand'] ?? '',
                ]))), $search);
            })->values();
        }

        $sortable = [
            'product_name' => fn ($row) => strtolower((string) ($row['product_name'] ?? '')),
            'category' => fn ($row) => strtolower((string) ($row['category'] ?? '')),
            'brand' => fn ($row) => strtolower((string) ($row['brand'] ?? '')),
            'on_hand' => fn ($row) => (float) ($row['on_hand'] ?? 0),
            'stock_value_cost' => fn ($row) => (float) ($row['stock_value_cost'] ?? 0),
            'stock_value_retail' => fn ($row) => (float) ($row['stock_value_retail'] ?? 0),
            'last_sale_date' => fn ($row) => (string) ($row['last_sale_date'] ?? ''),
            'days_idle' => fn ($row) => (int) ($row['days_idle'] ?? 0),
            'qty_sold_year' => fn ($row) => (float) ($row['qty_sold_year'] ?? 0),
            'last_purchase_date' => fn ($row) => (string) ($row['last_purchase_date'] ?? ''),
            'aging_class' => fn ($row) => (string) ($row['aging_class'] ?? ''),
        ];
        $sortKey = isset($sortable[$request->input('sort')]) ? $request->input('sort') : 'stock_value_cost';
        $sortDir = strtolower((string) $request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $rows = $rows->sortBy($sortable[$sortKey], SORT_REGULAR, $sortDir === 'desc')->values();

        if ($resp = $this->maybeExport($request, $rows, $this->itemExportColumns(), 'dead-stock-items', 'Dead Stock Items')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);
        $total = $rows->count();
        $offset = ($page - 1) * $perPage;

        return response()->json([
            'data' => $rows->slice($offset, $perPage)->values(),
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'from' => $total > 0 ? $offset + 1 : null,
            'to' => $total > 0 ? min($offset + $perPage, $total) : null,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }

    // -----------------------------------------------------------------------
    //  Breakdowns
    // -----------------------------------------------------------------------
    protected function rollup(Request $request, string $key): JsonResponse
    {
        $data = collect($this->deadRows($request))
            ->groupBy($key)
            ->map(function ($rows, $name) {
                return [
                    'id' => $name,
                    'name' => $name,
                    'item_count' => $rows->count(),
                    'total_quantity' => (float) $rows->sum('on_hand'),
                    'stock_value_cost' => (float) $rows->sum('stock_value_cost'),
                    'stock_value_retail' => (float) $rows->sum('stock_value_retail'),
                    'never_sold_count' => $rows->where('aging_class', 'NEVER_SOLD')->count(),
                    'oldest_days_idle' => (int) $rows->max('days_idle'),
                ];
            })
            ->sortByDesc('stock_value_cost')
            ->values();

        return response()->json(['data' => $data]);
    }

    public function byCategory(Request $request): JsonResponse
    {
        return $this->rollup($request, 'category');
    }

    public function byBrand(Request $request): JsonResponse
    {
        return $this->rollup($request, 'brand');
    }

    /**
     * Per-branch rollup — dead stock is evaluated per product per branch, so a
     * product selling in one branch can still be dead in another.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $p = $this->params($request);
        $asOf = $p['as_of'];
        $cutoff = $p['cutoff'];

        $stockRows = $this->baseStockQuery($request)
            ->select(
                'master_product_stocks.branch_id',
                'products.id',
                'products.created_at as product_created_at',
                'products.cost_price',
                'products.selling_price',
                DB::raw('SUM(master_product_stocks.quantity) as on_hand')
            )
            ->groupBy(
                'master_product_stocks.branch_id', 'products.id',
                'products.created_at', 'products.cost_price', 'products.selling_price'
            )
            ->havingRaw('SUM(master_product_stocks.quantity) > 0')
            ->get();

        // Last completed sale per product per branch.
        $salesAgg = Sale::query()
            ->join('sale_items', 'sale_items.sale_id', '=', 'sales.id')
            ->whereIn('sales.status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->whereDate('sales.sale_date', '<=', $asOf->toDateString())
            ->when($request->filled('branch_id'), fn ($q) => $q->where('sales.branch_id', $request->branch_id))
            ->selectRaw('sale_items.product_id, sales.branch_id, MAX(sales.sale_date) as last_sale_date')
            ->groupBy('sale_items.product_id', 'sales.branch_id')
            ->get()
            ->keyBy(fn ($r) => $r->product_id . '|' . ($r->branch_id ?? '0'));

        $byBranch = [];
        foreach ($stockRows as $row) {
            $key = $row->id . '|' . ($row->branch_id ?? '0');
            $lastSaleDate = $salesAgg->get($key)?->last_sale_date;
            $neverSold = $lastSaleDate === null;
            $productCreatedAt = $row->product_created_at ? Carbon::parse($row->product_created_at)->startOfDay() : null;

            if ($neverSold) {
                if (!$p['include_never']) continue;
                if ($productCreatedAt && $productCreatedAt->gt($cutoff)) continue;
                $daysIdle = $productCreatedAt ? (int) $productCreatedAt->diffInDays($asOf) : $p['days'];
            } else {
                $daysIdle = (int) Carbon::parse($lastSaleDate)->startOfDay()->diffInDays($asOf);
                if ($daysIdle < $p['days']) continue;
            }

            $branchKey = $row->branch_id ?? '0';
            if (!isset($byBranch[$branchKey])) {
                $byBranch[$branchKey] = [
                    'branch_id' => $row->branch_id,
                    'item_count' => 0,
                    'total_quantity' => 0.0,
                    'stock_value_cost' => 0.0,
                    'stock_value_retail' => 0.0,
                    'never_sold_count' => 0,
                    'oldest_days_idle' => 0,
                ];
            }

            $onHand = (float) $row->on_hand;
            $byBranch[$branchKey]['item_count']++;
            $byBranch[$branchKey]['total_quantity'] += $onHand;
            $byBranch[$branchKey]['stock_value_cost'] += $onHand * (float) $row->cost_price;
            $byBranch[$branchKey]['stock_value_retail'] += $onHand * (float) $row->selling_price;
            if ($neverSold) $byBranch[$branchKey]['never_sold_count']++;
            $byBranch[$branchKey]['oldest_days_idle'] = max($byBranch[$branchKey]['oldest_days_idle'], $daysIdle);
        }

        $branchNames = DB::table('branches')
            ->where('company_id', session('current_company_id'))
            ->when(BranchScope::accessibleIds() !== null, fn ($q) => $q->whereIn('id', BranchScope::accessibleIds()))
            ->pluck('name', 'id');

        $data = collect($byBranch)->map(function ($r, $key) use ($branchNames) {
            return [
                'id' => $key,
                'branch_name' => $r['branch_id'] ? ($branchNames[$r['branch_id']] ?? 'Unknown') : 'Head Office',
                'item_count' => $r['item_count'],
                'total_quantity' => $r['total_quantity'],
                'stock_value_cost' => $r['stock_value_cost'],
                'stock_value_retail' => $r['stock_value_retail'],
                'never_sold_count' => $r['never_sold_count'],
                'oldest_days_idle' => $r['oldest_days_idle'],
            ];
        })->sortByDesc('stock_value_cost')->values();

        return response()->json(['data' => $data]);
    }
}
