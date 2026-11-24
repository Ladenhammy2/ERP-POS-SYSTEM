<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\InvoiceDiscount;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class ProductSaleReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'sale.invoice_no', 'label' => __('Invoice #')],
            ['key' => 'sale.sale_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'product.name', 'label' => __('Product')],
            ['key' => 'product.sku', 'label' => 'SKU'],
            ['key' => 'product.category.name', 'label' => __('Category')],
            ['key' => 'sale.branch.name', 'label' => __('Branch')],
            ['label' => __('Customer'), 'value' => fn ($row) => $row->sale?->customer?->name ?: 'Walk-in Customer'],
            ['key' => 'quantity', 'label' => 'Qty'],
            ['key' => 'unit_price', 'label' => __('Unit Price'), 'format' => 'money'],
            ['key' => 'discount_amount', 'label' => __('Discount'), 'format' => 'money'],
            ['key' => 'invoice_discount_share', 'label' => __('Invoice Discount'), 'format' => 'money'],
            ['key' => 'line_total', 'label' => __('Line Total'), 'format' => 'money'],
            ['label' => __('Profit'), 'value' => fn ($row) => ((float) $row->net_base - (float) ($row->invoice_discount_share ?? 0)) - (((float) $row->quantity) * ((float) $row->unit_cost)), 'format' => 'money'],
            ['label' => __('Margin'), 'value' => function ($row) {
                $netBase = (float) $row->net_base - (float) ($row->invoice_discount_share ?? 0);
                $profit = $netBase - (((float) $row->quantity) * ((float) $row->unit_cost));
                return $netBase > 0 ? round(($profit / $netBase) * 100, 2) : 0;
            }],
        ];
    }
    /**
     * Apply common filters to the sale_items query, joined via the sale_id
     * relation so we can filter on sale-level attributes (date, branch, etc).
     */
    protected function applyFilters(Request $request, $query)
    {
        $query->whereHas('sale', function ($q) use ($request) {
            $request->get('status') ? $q->where('status', $request->get('status')) : $q->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            if ($request->filled('date_from')) $q->where('sale_date', '>=', $request->date_from);
            if ($request->filled('date_to')) $q->where('sale_date', '<=', $request->date_to);
            if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $q->where('branch_id', $request->branch_id); }
            if ($request->filled('customer_id')) $q->where('customer_id', $request->customer_id);
            if ($request->filled('sales_person_id')) $q->where('sales_person_id', $request->sales_person_id);
            if ($request->filled('price_type')) $q->where('price_type', $request->price_type);
        });

        if ($request->filled('product_id')) {
            $query->where('product_id', $request->product_id);
        }
        if ($request->filled('category_id')) {
            $query->whereHas('product', fn ($q) => $q->where('category_id', $request->category_id));
        }
        if ($request->filled('brand_id')) {
            $query->whereHas('product', fn ($q) => $q->where('brand_id', $request->brand_id));
        }

        return $query;
    }

    /**
     * Filtered sales subquery (selects id only). Passed to whereIn() so MySQL
     * executes the filter as a derived table instead of materializing tens of
     * thousands of ids into PHP and re-parsing a giant IN list per query.
     */
    protected function filteredSalesQuery(Request $request)
    {
        $query = Sale::query()->whereIn('status', $request->get('status') ? [$request->get('status')] : \App\Models\POSbot\Sale::LIVE_STATUSES);
        if ($request->filled('date_from')) $query->where('sale_date', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->where('sale_date', '<=', $request->date_to);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('branch_id', $request->branch_id); }
        if ($request->filled('customer_id')) $query->where('customer_id', $request->customer_id);
        if ($request->filled('sales_person_id')) $query->where('sales_person_id', $request->sales_person_id);
        if ($request->filled('price_type')) $query->where('price_type', $request->price_type);
        return $query->select('id');
    }

    /**
     * KPI summary — quantity, revenue, cost, profit, discounts.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = SaleItem::query();
        $query = $this->applyFilters($request, $query);

        $totals = (clone $query)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->selectRaw("
            COUNT(*) as total_line_items,
            COUNT(DISTINCT sale_items.product_id) as total_products_sold,
            COUNT(DISTINCT sale_id) as total_orders,
            SUM(sale_items.quantity) as total_qty_sold,
            SUM(sale_items.quantity * sale_items.unit_price) as gross_sales,
            SUM(sale_items.discount_amount + " . InvoiceDiscount::saleItemShareSql() . ") as total_discounts,
            SUM(sale_items.net_base - " . InvoiceDiscount::saleItemShareSql() . ") as net_revenue,
            SUM(sale_items.quantity * sale_items.unit_cost) as total_cost,
            SUM(sale_items.tax_amount) as total_tax
        ")->first();

        $netRevenue = (float) ($totals->net_revenue ?? 0);
        $cost = (float) ($totals->total_cost ?? 0);
        $profit = $netRevenue - $cost;
        $margin = $netRevenue > 0 ? ($profit / $netRevenue) * 100 : 0;
        $qty = (float) ($totals->total_qty_sold ?? 0);
        $avgSellingPrice = $qty > 0 ? ((float) ($totals->gross_sales ?? 0)) / $qty : 0;
        $orders = (int) ($totals->total_orders ?? 0);
        $avgOrderValue = $orders > 0 ? $netRevenue / $orders : 0;

        return response()->json([
            'data' => [
                'total_qty_sold' => $qty,
                'total_products_sold' => (int) ($totals->total_products_sold ?? 0),
                'total_line_items' => (int) ($totals->total_line_items ?? 0),
                'total_orders' => $orders,
                'gross_sales' => (float) ($totals->gross_sales ?? 0),
                'total_discounts' => (float) ($totals->total_discounts ?? 0),
                'net_revenue' => $netRevenue,
                'total_tax' => (float) ($totals->total_tax ?? 0),
                'cogs' => $cost,
                'gross_profit' => $profit,
                'margin' => round($margin, 2),
                'avg_selling_price' => round($avgSellingPrice, 4),
                'avg_order_value' => round($avgOrderValue, 4),
            ],
        ]);
    }

    /**
     * Chart data: revenue trend, category/brand distribution, top products.
     */
    public function charts(Request $request): JsonResponse
    {
        $groupBy = $request->get('group_by', 'monthly');
        $saleIds = $this->filteredSalesQuery($request);

        // One grouped aggregation over sale_items feeds every chart — the
        // previous version ran five separate GROUP BY product_id scans.
        $productAgg = $this->productAggregates($request);

        // Revenue by category (pie)
        $categoryDist = $productAgg
            ->groupBy(fn ($row) => $row->product?->category?->name ?: 'Uncategorized')
            ->map(fn ($rows, $label) => ['label' => $label, 'value' => (float) $rows->sum('net_revenue')])
            ->sortByDesc('value')
            ->values();

        // Revenue by brand (pie)
        $brandDist = $productAgg
            ->groupBy(fn ($row) => $row->product?->brand?->name ?: 'No Brand')
            ->map(fn ($rows, $label) => ['label' => $label, 'value' => (float) $rows->sum('net_revenue')])
            ->sortByDesc('value')
            ->values();

        // Top 10 products by revenue / quantity / profit (bar)
        $toLabelValue = fn ($row, $key) => ['label' => $row->product?->name ?: 'Unknown Product', 'value' => (float) $row->{$key}];
        $topByRevenue = $productAgg->sortByDesc('net_revenue')->take(10)->map(fn ($r) => $toLabelValue($r, 'net_revenue'))->values();
        $topByQuantity = $productAgg->sortByDesc('total_qty')->take(10)->map(fn ($r) => $toLabelValue($r, 'total_qty'))->values();
        $topByProfit = $productAgg->sortByDesc('gross_profit')->take(10)->map(fn ($r) => $toLabelValue($r, 'gross_profit'))->values();

        $trend = $this->buildTrend($request, $groupBy, $saleIds);

        return response()->json([
            'data' => [
                'trend' => $trend,
                'category_distribution' => $categoryDist,
                'brand_distribution' => $brandDist,
                'top_by_revenue' => $topByRevenue,
                'top_by_quantity' => $topByQuantity,
                'top_by_profit' => $topByProfit,
            ],
        ]);
    }

    /**
     * Build revenue/profit trend series.
     */
    protected function buildTrend(Request $request, string $groupBy, $saleIds): array
    {
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        if (!$dateFrom) $dateFrom = now()->startOfYear()->toDateString();
        if (!$dateTo) $dateTo = now()->endOfYear()->toDateString();

        // MySQL-only — SQLite (tests) gets the strftime equivalent.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily': $dateFormat = '%Y-%m-%d'; break;
            case 'weekly': $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v'; break;
            case 'yearly': $dateFormat = '%Y'; break;
            default: $dateFormat = '%Y-%m'; break;
        }
        $periodSql = $sqlite
            ? "strftime('{$dateFormat}', sales.sale_date)"
            : "DATE_FORMAT(sales.sale_date, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        // Subquery stays lazy — an empty sale filter just yields no groups.
        $itemTrend = SaleItem::query()
            ->whereIn('sale_id', $saleIds)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->selectRaw("{$periodSql} as period")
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

    /**
     * Breakdown by product — quantity, revenue, cost, profit, margin.
     */
    public function byProduct(Request $request): JsonResponse
    {
        $query = SaleItem::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->with(['product:id,name,sku,category_id', 'product.category:id,name'])
            ->select(
                'sale_items.product_id',
                DB::raw('SUM(sale_items.quantity) as total_qty'),
                DB::raw('COUNT(DISTINCT sale_id) as order_count'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_price) as gross_sales'),
                DB::raw('SUM(sale_items.discount_amount + ' . InvoiceDiscount::saleItemShareSql() . ') as total_discounts'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as total_cost'),
                DB::raw('MAX(sale_items.created_at) as last_sold_at')
            )
            ->groupBy('sale_items.product_id')
            ->orderByDesc('net_revenue')
            ->get()
            ->map(function ($row, $idx) {
                $qty = (float) $row->total_qty;
                $grossSales = (float) $row->gross_sales;
                $netRevenue = (float) $row->net_revenue;
                $cost = (float) $row->total_cost;
                $profit = $netRevenue - $cost;
                $margin = $netRevenue > 0 ? ($profit / $netRevenue) * 100 : 0;
                $avgPrice = $qty > 0 ? $grossSales / $qty : 0;

                return [
                    'id' => $row->product_id ?? ('null-' . $idx),
                    'product_name' => $row->product?->name ?: 'Unknown Product',
                    'sku' => $row->product?->sku ?: '—',
                    'category' => $row->product?->category?->name ?: '—',
                    'total_qty' => $qty,
                    'order_count' => (int) $row->order_count,
                    'avg_sell_price' => round($avgPrice, 4),
                    'gross_sales' => $grossSales,
                    'discounts' => (float) $row->total_discounts,
                    'net_revenue' => $netRevenue,
                    'cogs' => $cost,
                    'gross_profit' => $profit,
                    'margin' => round($margin, 2),
                    'last_sold_at' => $row->last_sold_at,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Per-product sales aggregates for the filtered sale items —
     * shared by the by-product, by-category, and by-brand breakdowns.
     */
    protected function productAggregates(Request $request)
    {
        $query = SaleItem::query();
        $query = $this->applyFilters($request, $query);

        return (clone $query)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->with(['product:id,name,sku,category_id,brand_id', 'product.category:id,name', 'product.brand:id,name'])
            ->select('sale_items.product_id',
                DB::raw('SUM(sale_items.quantity) as total_qty'),
                DB::raw('COUNT(DISTINCT sale_id) as order_count'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_price) as gross_sales'),
                DB::raw('SUM(sale_items.discount_amount + ' . InvoiceDiscount::saleItemShareSql() . ') as total_discounts'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as total_cost')
            )
            ->groupBy('sale_items.product_id')
            ->get()
            ->map(function ($row) {
                $qty = (float) $row->total_qty;
                $grossSales = (float) $row->gross_sales;
                $netRevenue = (float) $row->net_revenue;
                $cost = (float) $row->total_cost;
                $profit = $netRevenue - $cost;
                $margin = $netRevenue > 0 ? ($profit / $netRevenue) * 100 : 0;

                return (object) [
                    'product' => $row->product,
                    'product_id' => $row->product_id,
                    'total_qty' => $qty,
                    'order_count' => (int) $row->order_count,
                    'avg_sell_price' => $qty > 0 ? round($grossSales / $qty, 4) : 0,
                    'net_revenue' => $netRevenue,
                    'cogs' => $cost,
                    'gross_profit' => $profit,
                    'margin' => round($margin, 2),
                ];
            });
    }

    /**
     * Breakdown by category — lists each sold product with its category so the
     * rows can be narrowed by the category/brand filters.
     */
    public function byCategory(Request $request): JsonResponse
    {
        $rows = $this->productAggregates($request)
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->product_id ?? ('null-' . $idx),
                    'category_name' => $row->product?->category?->name ?: 'Uncategorized',
                    'product_name' => $row->product?->name ?: 'Unknown Product',
                    'sku' => $row->product?->sku ?: '—',
                    'total_qty' => $row->total_qty,
                    'order_count' => $row->order_count,
                    'avg_sell_price' => $row->avg_sell_price,
                    'net_revenue' => $row->net_revenue,
                    'cogs' => $row->cogs,
                    'gross_profit' => $row->gross_profit,
                    'margin' => $row->margin,
                ];
            })
            ->sortBy([['category_name', 'asc'], ['net_revenue', 'desc']])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Breakdown by brand — lists each sold product with its brand so the
     * rows can be narrowed by the category/brand filters.
     */
    public function byBrand(Request $request): JsonResponse
    {
        $rows = $this->productAggregates($request)
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->product_id ?? ('null-' . $idx),
                    'brand_name' => $row->product?->brand?->name ?: 'No Brand',
                    'product_name' => $row->product?->name ?: 'Unknown Product',
                    'sku' => $row->product?->sku ?: '—',
                    'total_qty' => $row->total_qty,
                    'order_count' => $row->order_count,
                    'avg_sell_price' => $row->avg_sell_price,
                    'net_revenue' => $row->net_revenue,
                    'cogs' => $row->cogs,
                    'gross_profit' => $row->gross_profit,
                    'margin' => $row->margin,
                ];
            })
            ->sortBy([['brand_name', 'asc'], ['net_revenue', 'desc']])
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Breakdown by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = SaleItem::query()->whereHas('sale');
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->leftJoin('branches', 'sales.branch_id', '=', 'branches.id')
            ->select('sales.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('SUM(sale_items.quantity) as total_qty'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as total_cost')
            )
            ->groupBy('sales.branch_id', 'branches.name', 'branches.code')
            ->orderByDesc('net_revenue')
            ->get()
            ->map(function ($row, $idx) {
                $netRevenue = (float) $row->net_revenue;
                $cost = (float) $row->total_cost;
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch_name ?: 'Unassigned',
                    'branch_code' => $row->branch_code ?: '—',
                    'total_qty' => (float) $row->total_qty,
                    'net_revenue' => $netRevenue,
                    'cogs' => $cost,
                    'gross_profit' => $netRevenue - $cost,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Full sale line-item detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = SaleItem::query()
            ->with([
                'product:id,name,sku,category_id',
                'product.category:id,name',
                'sale:id,invoice_no,sale_date,branch_id,customer_id',
                'sale.branch:id,name',
                'sale.customer:id,name',
            ])
            ->whereHas('sale')
            ->join('sales as sales', 'sale_items.sale_id', '=', 'sales.id')
            ->leftJoin('products as products', 'sale_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories as categories', 'products.category_id', '=', 'categories.id')
            ->leftJoin('branches as branches', 'sales.branch_id', '=', 'branches.id')
            ->leftJoin('customers as customers', 'sales.customer_id', '=', 'customers.id')
            ->select('sale_items.*')
            ->addSelect(DB::raw(InvoiceDiscount::saleItemShareSql() . ' as invoice_discount_share'));
        $query = $this->applyFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('sales.invoice_no', 'like', "%{$search}%")
                    ->orWhere('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%")
                    ->orWhere('branches.name', 'like', "%{$search}%")
                    ->orWhere('customers.name', 'like', "%{$search}%");
            });
        }

        // Customer grouping is always the primary ordering — every line of
        // one customer stays contiguous regardless of the column sort the
        // user picks (that sort only orders rows within each group).
        // customer_id breaks ties between same-named customers.
        $customerDir = $request->input('sort') === 'customer'
            && strtolower((string) $request->input('dir')) === 'desc' ? 'desc' : 'asc';
        $query->orderBy(DB::raw("COALESCE(customers.name, 'Walk-in Customer')"), $customerDir)
            ->orderBy('sales.customer_id', $customerDir);

        $this->applySort($query, $request, [
            'invoice_no' => 'sales.invoice_no',
            'sale_date' => 'sales.sale_date',
            'product_name' => 'products.name',
            'category' => 'categories.name',
            'branch' => 'branches.name',
            'customer' => 'customers.name',
            'quantity' => 'sale_items.quantity',
            'unit_price' => 'sale_items.unit_price',
            'discount_amount' => 'sale_items.discount_amount',
            'line_total' => 'sale_items.line_total',
            'gross_profit' => 'sale_items.net_base',
            'margin' => 'sale_items.net_base',
        ], 'sales.sale_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'product-sale-details', 'Product Sale Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($item) {
            $qty = (float) $item->quantity;
            $invoiceDiscountShare = (float) ($item->invoice_discount_share ?? 0);
            $netBase = (float) $item->net_base - $invoiceDiscountShare;
            $cost = $qty * (float) $item->unit_cost;
            $profit = $netBase - $cost;
            $margin = $netBase > 0 ? ($profit / $netBase) * 100 : 0;

            return [
                'id' => $item->id,
                'invoice_no' => $item->sale?->invoice_no,
                'sale_date' => $item->sale?->sale_date,
                'branch' => $item->sale?->branch?->name,
                'customer' => $item->sale?->customer?->name ?: 'Walk-in Customer',
                'customer_id' => $item->sale?->customer_id,
                'product_name' => $item->product?->name,
                'sku' => $item->product?->sku,
                'category' => $item->product?->category?->name,
                'quantity' => $qty,
                'unit_price' => (float) $item->unit_price,
                'discount_amount' => (float) $item->discount_amount,
                'invoice_discount_share' => $invoiceDiscountShare,
                'tax_amount' => (float) $item->tax_amount,
                'line_total' => (float) $item->line_total,
                'unit_cost' => (float) $item->unit_cost,
                'cogs' => round($cost, 4),
                'gross_profit' => round($profit, 4),
                'margin' => round($margin, 2),
            ];
        });

        return response()->json($items);
    }
}
