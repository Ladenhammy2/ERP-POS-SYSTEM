<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class ProductPurchaseReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'purchaseOrder.po_number', 'label' => __('PO #')],
            ['key' => 'purchaseOrder.order_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'product.name', 'label' => __('Product')],
            ['key' => 'product.sku', 'label' => 'SKU'],
            ['key' => 'product.category.name', 'label' => __('Category')],
            ['key' => 'purchaseOrder.supplier.name', 'label' => __('Supplier')],
            ['key' => 'purchaseOrder.branch.name', 'label' => __('Branch')],
            ['key' => 'purchaseOrder.status', 'label' => __('Status')],
            ['key' => 'ordered_qty', 'label' => __('Ordered')],
            ['key' => 'received_qty', 'label' => __('Received')],
            ['label' => __('Recv. %'), 'value' => fn ($row) => (float) $row->ordered_qty > 0 ? round(((float) $row->received_qty / (float) $row->ordered_qty) * 100, 2) : 0],
            ['key' => 'unit_cost', 'label' => __('Unit Cost'), 'format' => 'money'],
            ['label' => __('Discount'), 'value' => function ($row) {
                $orderedQty = (float) $row->ordered_qty;
                $receivedQty = (float) $row->received_qty;
                $ratio = $orderedQty > 0 ? min(1, $receivedQty / $orderedQty) : 0;
                return (float) $row->discount_amount * $ratio;
            }, 'format' => 'money'],
            ['label' => 'Tax', 'value' => function ($row) {
                $orderedQty = (float) $row->ordered_qty;
                $receivedQty = (float) $row->received_qty;
                $ratio = $orderedQty > 0 ? min(1, $receivedQty / $orderedQty) : 0;
                return (float) $row->tax_amount * $ratio;
            }, 'format' => 'money'],
            ['label' => __('Line Total'), 'value' => function ($row) {
                $orderedQty = (float) $row->ordered_qty;
                $receivedQty = (float) $row->received_qty;
                $ratio = $orderedQty > 0 ? min(1, $receivedQty / $orderedQty) : 0;
                return (float) $row->line_total * $ratio;
            }, 'format' => 'money'],
        ];
    }
    /**
     * Apply common filters to the purchase_order_items query, joined via the
     * purchaseOrder relation so we can filter on PO-level attributes.
     */
    protected function applyFilters(Request $request, $query)
    {
        // The invoice discount lives on the PO header — monetary aggregates
        // need the parent row joined for the allocated share. details()
        // already joins the table under the `orders` alias, so the guard
        // matches any `purchase_orders*` join, not just the canonical name.
        $hasPoJoin = collect($query->getQuery()->joins ?? [])->contains(function ($j) {
            return is_string($j->table ?? null) && str_starts_with($j->table, 'purchase_orders');
        });
        if (! $hasPoJoin) {
            $query->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
                ->whereNull('purchase_orders.deleted_at');
        }

        $query->whereHas('purchaseOrder', function ($q) use ($request) {
            if ($request->filled('date_from')) $q->where('order_date', '>=', $request->date_from);
            if ($request->filled('date_to')) $q->where('order_date', '<=', $request->date_to);
            if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $q->where('branch_id', $request->branch_id); }
            if ($request->filled('supplier_id')) $q->where('supplier_id', $request->supplier_id);
            if ($request->filled('status')) $q->where('status', $request->status);
        });

        $query->where('received_qty', '>', 0);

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
     * Filtered PO subquery (selects id only) — passed to whereIn() as a
     * derived table instead of materializing ids into PHP.
     */
    protected function filteredPoQuery(Request $request)
    {
        $query = PurchaseOrder::query()
            ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

        if ($request->filled('date_from')) $query->where('order_date', '>=', $request->date_from);
        if ($request->filled('date_to')) $query->where('order_date', '<=', $request->date_to);
        if ($request->filled('branch_id')) { BranchScope::assertCanAccess((int) $request->branch_id); $query->where('branch_id', $request->branch_id); }
        if ($request->filled('supplier_id')) $query->where('supplier_id', $request->supplier_id);
        if ($request->filled('status')) $query->where('status', $request->status);
        return $query->select('purchase_orders.id');
    }

    /**
     * KPI summary — ordered/received quantities and cost metrics.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query();
        $query = $this->applyFilters($request, $query);

        $totals = (clone $query)->selectRaw("
            COUNT(*) as total_line_items,
            COUNT(DISTINCT product_id) as total_products_purchased,
            COUNT(DISTINCT purchase_order_id) as total_pos,
            SUM(ordered_qty) as total_ordered_qty,
            SUM(received_qty) as total_received_qty,
            SUM(ordered_qty * unit_cost * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as gross_cost,
            SUM((discount_amount + " . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_discounts,
            SUM((net_cost - " . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_net_cost,
            SUM(tax_amount * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_tax,
            SUM((line_total - " . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_cost
        ")->first();

        $orderedQty = (float) ($totals->total_ordered_qty ?? 0);
        $receivedQty = (float) ($totals->total_received_qty ?? 0);
        $receivedRate = $orderedQty > 0 ? ($receivedQty / $orderedQty) * 100 : 0;
        $grossCost = (float) ($totals->gross_cost ?? 0);
        $avgUnitCost = $orderedQty > 0 ? $grossCost / $orderedQty : 0;
        $pos = (int) ($totals->total_pos ?? 0);
        $totalCost = (float) ($totals->total_cost ?? 0);
        $avgPoValue = $pos > 0 ? $totalCost / $pos : 0;

        return response()->json([
            'data' => [
                'total_ordered_qty' => $orderedQty,
                'total_received_qty' => $receivedQty,
                'pending_qty' => round(max(0, $orderedQty - $receivedQty), 4),
                'received_rate' => round($receivedRate, 2),
                'total_products_purchased' => (int) ($totals->total_products_purchased ?? 0),
                'total_line_items' => (int) ($totals->total_line_items ?? 0),
                'total_pos' => $pos,
                'gross_cost' => $grossCost,
                'total_discounts' => (float) ($totals->total_discounts ?? 0),
                'net_cost' => (float) ($totals->total_net_cost ?? 0),
                'total_tax' => (float) ($totals->total_tax ?? 0),
                'total_cost' => $totalCost,
                'avg_unit_cost' => round($avgUnitCost, 4),
                'avg_po_value' => round($avgPoValue, 4),
            ],
        ]);
    }

    /**
     * Chart data: cost trend, category/brand distribution, top products.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query();
        $query = $this->applyFilters($request, $query);

        $groupBy = $request->get('group_by', 'monthly');
        $poIds = $this->filteredPoQuery($request);

        // One grouped aggregation feeds all four charts — the previous version
        // ran four separate GROUP BY product_id scans over the same items.
        $productAgg = (clone $query)
            ->with('product:id,name,category_id,brand_id', 'product.category:id,name', 'product.brand:id,name')
            ->select('product_id',
                DB::raw('SUM((line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_cost'),
                DB::raw('SUM(ordered_qty) as total_ordered'),
                DB::raw('SUM(received_qty) as total_received')
            )
            ->groupBy('product_id')
            ->get();

        $toLabelValue = fn ($row, $key) => ['label' => $row->product?->name ?: 'Unknown Product', 'value' => (float) $row->{$key}];

        // Cost by category (pie) — prorated by received ratio
        $categoryDist = $productAgg
            ->groupBy(fn ($row) => $row->product?->category?->name ?: 'Uncategorized')
            ->map(fn ($rows, $label) => ['label' => $label, 'value' => (float) $rows->sum('total_cost')])
            ->sortByDesc('value')
            ->values();

        // Cost by brand (pie) — prorated by received ratio
        $brandDist = $productAgg
            ->groupBy(fn ($row) => $row->product?->brand?->name ?: 'No Brand')
            ->map(fn ($rows, $label) => ['label' => $label, 'value' => (float) $rows->sum('total_cost')])
            ->sortByDesc('value')
            ->values();

        // Top 10 products by cost / ordered qty / pending qty (bar)
        $topByCost = $productAgg->sortByDesc('total_cost')->take(10)->map(fn ($r) => $toLabelValue($r, 'total_cost'))->values();
        $topByQuantity = $productAgg->sortByDesc('total_ordered')->take(10)->map(fn ($r) => $toLabelValue($r, 'total_ordered'))->values();
        $topByPending = $productAgg
            ->map(fn ($row) => ['label' => $row->product?->name ?: 'Unknown Product', 'value' => max(0, (float) $row->total_ordered - (float) $row->total_received)])
            ->filter(fn ($r) => $r['value'] > 0)
            ->sortByDesc('value')
            ->take(10)
            ->values();

        $trend = $this->buildTrend($request, $groupBy, $poIds);

        return response()->json([
            'data' => [
                'trend' => $trend,
                'category_distribution' => $categoryDist,
                'brand_distribution' => $brandDist,
                'top_by_cost' => $topByCost,
                'top_by_quantity' => $topByQuantity,
                'top_by_pending' => $topByPending,
            ],
        ]);
    }

    /**
     * Build cost/quantity trend series.
     */
    protected function buildTrend(Request $request, string $groupBy, $poIds): array
    {
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        if (!$dateFrom) $dateFrom = now()->startOfYear()->toDateString();
        if (!$dateTo) $dateTo = now()->endOfYear()->toDateString();

        // DATE_FORMAT is MySQL-only — SQLite (tests) gets the strftime
        // equivalent. Weekly pairs strftime('%W') with the calendar year,
        // matching the 'Y-\WW' periods generatePeriodRange emits on sqlite.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily': $dateFormat = '%Y-%m-%d'; break;
            case 'weekly': $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v'; break;
            case 'yearly': $dateFormat = '%Y'; break;
            default: $dateFormat = '%Y-%m'; break;
        }
        $periodSql = $sqlite
            ? "strftime('{$dateFormat}', purchase_orders.order_date)"
            : "DATE_FORMAT(purchase_orders.order_date, '{$dateFormat}')";

        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        // Subquery stays lazy — an empty PO filter just yields no groups.
        $itemTrend = PurchaseOrderItem::query()
            ->whereIn('purchase_order_id', $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at')
            ->selectRaw("{$periodSql} as period")
            ->selectRaw('SUM((purchase_order_items.line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_cost')
            ->selectRaw('SUM(purchase_order_items.ordered_qty) as ordered_qty')
            ->selectRaw('SUM(purchase_order_items.received_qty) as received_qty')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $costData = [];
        $orderedData = [];
        $receivedData = [];

        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $row = $itemTrend->get($period);

            $costData[] = ['label' => $label, 'value' => (float) ($row->total_cost ?? 0)];
            $orderedData[] = ['label' => $label, 'value' => (float) ($row->ordered_qty ?? 0)];
            $receivedData[] = ['label' => $label, 'value' => (float) ($row->received_qty ?? 0)];
        }

        return [
            ['name' => 'Cost', 'color' => '#6366f1', 'data' => $costData],
            ['name' => 'Ordered Qty', 'color' => '#f59e0b', 'data' => $orderedData],
            ['name' => 'Received Qty', 'color' => '#22c55e', 'data' => $receivedData],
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
                // sqlite buckets by calendar-year %W week — pair it with the
                // calendar year ('Y'), not the ISO year ('o') MySQL's %x uses.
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
     * Breakdown by product — ordered/received quantities and cost analysis.
     */
    public function byProduct(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with(['product:id,name,sku,category_id', 'product.category:id,name'])
            ->select(
                'product_id',
                DB::raw('SUM(ordered_qty) as total_ordered_qty'),
                DB::raw('SUM(received_qty) as total_received_qty'),
                DB::raw('COUNT(DISTINCT purchase_order_id) as po_count'),
                DB::raw('SUM(ordered_qty * unit_cost * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as gross_cost'),
                DB::raw('SUM((discount_amount + ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_discounts'),
                DB::raw('SUM((net_cost - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as net_cost'),
                DB::raw('SUM((line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_cost'),
                DB::raw('MAX(purchase_order_items.created_at) as last_purchased_at')
            )
            ->groupBy('product_id')
            ->orderByDesc('total_cost')
            ->get()
            ->map(function ($row, $idx) {
                $orderedQty = (float) $row->total_ordered_qty;
                $receivedQty = (float) $row->total_received_qty;
                $grossCost = (float) $row->gross_cost;
                $avgCost = $orderedQty > 0 ? $grossCost / $orderedQty : 0;
                $receivedRate = $orderedQty > 0 ? ($receivedQty / $orderedQty) * 100 : 0;

                return [
                    'id' => $row->product_id ?? ('null-' . $idx),
                    'product_name' => $row->product?->name ?: 'Unknown Product',
                    'sku' => $row->product?->sku ?: '—',
                    'category' => $row->product?->category?->name ?: '—',
                    'total_ordered_qty' => $orderedQty,
                    'total_received_qty' => $receivedQty,
                    'received_rate' => round($receivedRate, 2),
                    'po_count' => (int) $row->po_count,
                    'avg_unit_cost' => round($avgCost, 4),
                    'gross_cost' => $grossCost,
                    'discounts' => (float) $row->total_discounts,
                    'net_cost' => (float) $row->net_cost,
                    'total_cost' => (float) $row->total_cost,
                    'last_purchased_at' => $row->last_purchased_at,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Breakdown by category.
     */
    public function byCategory(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with('product:id,category_id')
            ->select('product_id',
                DB::raw('SUM(ordered_qty) as total_qty'),
                DB::raw('SUM(received_qty) as received_qty'),
                DB::raw('SUM((line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_cost')
            )
            ->groupBy('product_id')
            ->get()
            ->groupBy(fn ($row) => $row->product?->category_id ?: 'none')
            ->map(function ($rows, $categoryId) {
                $product = $rows->first()->product;
                $category = $product?->category_id ? \App\Models\POSbot\ProductCategory::find($product->category_id) : null;

                return [
                    'id' => $categoryId,
                    'category_name' => $category?->name ?: 'Uncategorized',
                    'product_count' => $rows->count(),
                    'total_qty' => (float) $rows->sum('total_qty'),
                    'received_qty' => (float) $rows->sum('received_qty'),
                    'total_cost' => (float) $rows->sum('total_cost'),
                ];
            })
            ->sortByDesc('total_cost')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Breakdown by brand.
     */
    public function byBrand(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with('product:id,brand_id')
            ->select('product_id',
                DB::raw('SUM(ordered_qty) as total_qty'),
                DB::raw('SUM(received_qty) as received_qty'),
                DB::raw('SUM((line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_cost')
            )
            ->groupBy('product_id')
            ->get()
            ->groupBy(fn ($row) => $row->product?->brand_id ?: 'none')
            ->map(function ($rows, $brandId) {
                $product = $rows->first()->product;
                $brand = $product?->brand_id ? \App\Models\POSbot\ProductBrand::find($product->brand_id) : null;

                return [
                    'id' => $brandId,
                    'brand_name' => $brand?->name ?: 'No Brand',
                    'product_count' => $rows->count(),
                    'total_qty' => (float) $rows->sum('total_qty'),
                    'received_qty' => (float) $rows->sum('received_qty'),
                    'total_cost' => (float) $rows->sum('total_cost'),
                ];
            })
            ->sortByDesc('total_cost')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Breakdown by supplier.
     */
    public function bySupplier(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query()->whereHas('purchaseOrder');
        $query = $this->applyFilters($request, $query);

        // applyFilters already joined purchase_orders (+ the deleted_at
        // guard) — re-joining the same alias is a duplicate-alias SQL error.
        $rows = (clone $query)
            ->leftJoin('suppliers', 'purchase_orders.supplier_id', '=', 'suppliers.id')
            ->select('purchase_orders.supplier_id',
                'suppliers.name as supplier_name',
                'suppliers.code as supplier_code',
                DB::raw('SUM(purchase_order_items.ordered_qty) as total_qty'),
                DB::raw('SUM(purchase_order_items.received_qty) as received_qty'),
                DB::raw('SUM((purchase_order_items.line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_cost')
            )
            ->groupBy('purchase_orders.supplier_id', 'suppliers.name', 'suppliers.code')
            ->orderByDesc('total_cost')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->supplier_id ?? ('null-' . $idx),
                    'supplier_name' => $row->supplier_name ?: 'Unknown Supplier',
                    'supplier_code' => $row->supplier_code ?: '—',
                    'total_qty' => (float) $row->total_qty,
                    'received_qty' => (float) $row->received_qty,
                    'total_cost' => (float) $row->total_cost,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Breakdown by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = PurchaseOrderItem::query()->whereHas('purchaseOrder');
        $query = $this->applyFilters($request, $query);

        // applyFilters already joined purchase_orders (+ the deleted_at
        // guard) — re-joining the same alias is a duplicate-alias SQL error.
        $rows = (clone $query)
            ->leftJoin('branches', 'purchase_orders.branch_id', '=', 'branches.id')
            ->select('purchase_orders.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('SUM(purchase_order_items.ordered_qty) as total_qty'),
                DB::raw('SUM(purchase_order_items.received_qty) as received_qty'),
                DB::raw('SUM((purchase_order_items.line_total - ' . \App\Support\InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_cost')
            )
            ->groupBy('purchase_orders.branch_id', 'branches.name', 'branches.code')
            ->orderByDesc('total_cost')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch_name ?: 'Unassigned',
                    'branch_code' => $row->branch_code ?: '—',
                    'total_qty' => (float) $row->total_qty,
                    'received_qty' => (float) $row->received_qty,
                    'total_cost' => (float) $row->total_cost,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Full purchase line-item detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = PurchaseOrderItem::query()
            ->with([
                'product:id,name,sku,category_id',
                'product.category:id,name',
                'purchaseOrder:id,po_number,order_date,branch_id,supplier_id,status',
                'purchaseOrder.branch:id,name',
                'purchaseOrder.supplier:id,name',
            ])
            ->whereHas('purchaseOrder')
            ->join('purchase_orders as orders', 'purchase_order_items.purchase_order_id', '=', 'orders.id')
            ->leftJoin('products as products', 'purchase_order_items.product_id', '=', 'products.id')
            ->leftJoin('product_categories as categories', 'products.category_id', '=', 'categories.id')
            ->leftJoin('suppliers as suppliers', 'orders.supplier_id', '=', 'suppliers.id')
            ->leftJoin('branches as branches', 'orders.branch_id', '=', 'branches.id')
            ->select('purchase_order_items.*');
        $query = $this->applyFilters($request, $query);

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('orders.po_number', 'like', "%{$search}%")
                    ->orWhere('products.name', 'like', "%{$search}%")
                    ->orWhere('products.sku', 'like', "%{$search}%")
                    ->orWhere('categories.name', 'like', "%{$search}%")
                    ->orWhere('suppliers.name', 'like', "%{$search}%")
                    ->orWhere('branches.name', 'like', "%{$search}%")
                    ->orWhere('orders.status', 'like', "%{$search}%");
            });
        }

        $this->applySort($query, $request, [
            'po_number' => 'orders.po_number',
            'order_date' => 'orders.order_date',
            'product_name' => 'products.name',
            'category' => 'categories.name',
            'supplier' => 'suppliers.name',
            'branch' => 'branches.name',
            'status' => 'orders.status',
            'ordered_qty' => 'purchase_order_items.ordered_qty',
            'received_qty' => 'purchase_order_items.received_qty',
            'received_rate' => 'purchase_order_items.received_qty',
            'unit_cost' => 'purchase_order_items.unit_cost',
            'discount_amount' => 'purchase_order_items.discount_amount',
            'tax_amount' => 'purchase_order_items.tax_amount',
            'line_total' => 'purchase_order_items.line_total',
        ], 'orders.order_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'product-purchase-details', 'Product Purchase Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $items = $query->paginate($perPage);

        $items->getCollection()->transform(function ($item) {
            $orderedQty = (float) $item->ordered_qty;
            $receivedQty = (float) $item->received_qty;
            $ratio = $orderedQty > 0 ? min(1, $receivedQty / $orderedQty) : 0;

            return [
                'id' => $item->id,
                'po_number' => $item->purchaseOrder?->po_number,
                'order_date' => $item->purchaseOrder?->order_date,
                'status' => $item->purchaseOrder?->status,
                'branch' => $item->purchaseOrder?->branch?->name,
                'supplier' => $item->purchaseOrder?->supplier?->name,
                'product_name' => $item->product?->name,
                'sku' => $item->product?->sku,
                'category' => $item->product?->category?->name,
                'ordered_qty' => $orderedQty,
                'received_qty' => $receivedQty,
                'received_rate' => $orderedQty > 0 ? round(($receivedQty / $orderedQty) * 100, 2) : 0,
                'unit_cost' => (float) $item->unit_cost,
                'discount_amount' => (float) $item->discount_amount * $ratio,
                'tax_amount' => (float) $item->tax_amount * $ratio,
                'line_total' => (float) $item->line_total * $ratio,
            ];
        });

        return response()->json($items);
    }
}
