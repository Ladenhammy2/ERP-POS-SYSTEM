<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\InvoiceDiscount;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class PurchaseReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'po_number', 'label' => __('PO Number')],
            ['key' => 'order_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'supplier.name', 'label' => __('Supplier')],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['key' => 'creator.name', 'label' => __('Buyer')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'payment_status', 'label' => __('Payment Status')],
            ['key' => 'grand_total', 'label' => __('Total'), 'format' => 'money'],
            ['key' => 'total_paid', 'label' => __('Paid'), 'format' => 'money'],
            ['key' => 'balance_due', 'label' => __('Balance'), 'format' => 'money'],
        ];
    }
    /**
     * Apply common filters to the purchase orders query.
     */
    protected function applyFilters(Request $request, $query)
    {
        $query->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));

        if ($request->filled('date_from')) {
            $query->where('order_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('order_date', '<=', $request->date_to);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('payment_status')) {
            $paymentStatus = $request->payment_status;
            $matchingIds = PurchaseOrder::receivedMetricsForQuery($query)
                ->filter(fn ($row) => $row->payment_status === $paymentStatus)
                ->keys()
                ->all();
            $query->whereIn('id', !empty($matchingIds) ? $matchingIds : [0]);
        }
        if ($request->filled('payment_method')) {
            $method = $request->payment_method;
            $query->whereHas('payments', fn ($q) => $q->where('payment_method', $method));
        }
        if ($request->filled('supplier_id')) {
            $query->where('supplier_id', $request->supplier_id);
        }
        if ($request->filled('buyer_id')) {
            $query->where('created_by', $request->buyer_id);
        }
        if ($request->filled('branch_id')) {
                BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('branch_id', $request->branch_id);
        }
        return $query;
    }

    /**
     * Filtered purchase-order subquery (selects id only). Passed to whereIn()
     * so MySQL executes the filter as a derived table instead of materializing
     * thousands of ids into PHP and re-parsing a giant IN list per query.
     */
    protected function filteredPoQuery(Request $request)
    {
        $query = PurchaseOrder::query();
        $query = $this->applyFilters($request, $query);
        return $query->select('purchase_orders.id');
    }

    /**
     * KPI summary — procurement spend and cost metrics.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = PurchaseOrder::query();
        $query = $this->applyFilters($request, $query);

        $poMetrics = PurchaseOrder::receivedMetricsForQuery($query);
        $totalSpent = (float) $poMetrics->sum('received_grand_total');
        $totalPos = $poMetrics->count();
        $totalPaid = (float) $poMetrics->sum('total_paid');
        $totalOutstanding = (float) $poMetrics->sum('received_balance_due');
        $totalDiscount = (float) (clone $query)->sum(DB::raw('discount_total + COALESCE(invoice_discount_amount, 0)'));
        $totalTax = (float) (clone $query)->sum(DB::raw('tax_total + COALESCE(order_tax_amount, 0)'));
        $totalShipping = (float) (clone $query)->sum('shipping_charges');
        $avgPoValue = $totalPos > 0 ? $totalSpent / $totalPos : 0;

        // Line-item totals (received lines only, prorated by received ratio)
        $poIds = $this->filteredPoQuery($request);
        $itemTotals = PurchaseOrderItem::query()
            ->whereIn('purchase_order_id', clone $poIds)
            ->where('received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->whereNull('purchase_orders.deleted_at')
            ->selectRaw("
                SUM(ordered_qty * unit_cost * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as gross_cost,
                SUM((discount_amount + " . InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as line_discounts,
                SUM((net_cost - " . InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as net_cost,
                SUM((line_total - " . InvoiceDiscount::purchaseItemShareSql() . ") * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_line_total,
                SUM(ordered_qty) as total_ordered_qty,
                SUM(received_qty) as total_received_qty
            ")->first();

        $grossCost = (float) ($itemTotals->gross_cost ?? 0);
        $lineDiscounts = (float) ($itemTotals->line_discounts ?? 0);
        $netCost = (float) ($itemTotals->net_cost ?? 0);
        $totalOrderedQty = (float) ($itemTotals->total_ordered_qty ?? 0);
        $totalReceivedQty = (float) ($itemTotals->total_received_qty ?? 0);
        $fulfilmentRate = $totalOrderedQty > 0 ? ($totalReceivedQty / $totalOrderedQty) * 100 : 0;

        $statusCounts = (clone $query)
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $paymentStatusCounts = $poMetrics->countBy('payment_status');

        return response()->json([
            'data' => [
                'total_pos' => $totalPos,
                'total_spent' => $totalSpent,
                'total_paid' => $totalPaid,
                'total_outstanding' => $totalOutstanding,
                'total_discount' => $totalDiscount,
                'total_tax' => $totalTax,
                'total_shipping' => $totalShipping,
                'avg_po_value' => $avgPoValue,
                'gross_cost' => $grossCost,
                'line_discounts' => $lineDiscounts,
                'net_cost' => $netCost,
                'total_ordered_qty' => $totalOrderedQty,
                'total_received_qty' => $totalReceivedQty,
                'fulfilment_rate' => round($fulfilmentRate, 2),
                'status_counts' => $statusCounts,
                'payment_status_counts' => $paymentStatusCounts,
            ],
        ]);
    }

    /**
     * Chart data: trends, status distribution, top suppliers, top products.
     * Supports group_by: daily, weekly, monthly, yearly.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = PurchaseOrder::query();
        $query = $this->applyFilters($request, $query);

        $groupBy = $request->get('group_by', 'monthly');
        $poIds = $this->filteredPoQuery($request);

        // --- Trend data (spend, paid, net cost, outstanding) ---
        $trend = $this->buildTrend($request, $groupBy, $poIds);

        // --- PO by status (pie) ---
        $statusData = (clone $query)
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->get()
            ->map(function ($row) {
                $label = str_replace('_', ' ', $row->status);
                return ['label' => ucwords(strtolower($label)), 'value' => (int) $row->count];
            });

        $paymentStatusData = PurchaseOrder::receivedMetricsForIds(clone $poIds)
            ->countBy('payment_status')
            ->map(function ($count, $paymentStatus) {
                $label = str_replace('_', ' ', $paymentStatus);
                return ['label' => ucwords($label), 'value' => (int) $count];
            })
            ->values();

        // --- Top 5 suppliers by spend (bar) — prorated by received ratio ---
        $topSuppliers = PurchaseOrderItem::query()
            ->whereIn('purchase_order_items.purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->select(
                'purchase_orders.supplier_id',
                'suppliers.name as supplier_name',
                DB::raw('SUM((purchase_order_items.line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total')
            )
            ->groupBy('purchase_orders.supplier_id', 'suppliers.name')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(function ($row) {
                return [
                    'label' => $row->supplier_name ?: 'Unknown Supplier',
                    'value' => (float) $row->total,
                ];
            });

        // --- Top 5 products by ordered qty (bar) ---
        $topProducts = PurchaseOrderItem::query()
            ->whereIn('purchase_order_id', clone $poIds)
            ->where('received_qty', '>', 0)
            ->with('product:id,name')
            ->select('product_id', DB::raw('SUM(ordered_qty) as total_qty'))
            ->groupBy('product_id')
            ->orderByDesc('total_qty')
            ->limit(5)
            ->get()
            ->map(function ($row) {
                return [
                    'label' => $row->product?->name ?: 'Unknown Product',
                    'value' => (float) $row->total_qty,
                ];
            });

        return response()->json([
            'data' => [
                'trend' => $trend,
                'status_distribution' => $statusData,
                'payment_status_distribution' => $paymentStatusData,
                'top_suppliers' => $topSuppliers,
                'top_products' => $topProducts,
            ],
        ]);
    }

    /**
     * Build trend series based on group_by granularity.
     * Returns series: Spend, Paid, Net Cost, Outstanding.
     */
    protected function buildTrend(Request $request, string $groupBy, $poIds): array
    {
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        // Default date range: current full year (Jan–Dec)
        if (!$dateFrom) {
            $dateFrom = now()->startOfYear()->toDateString();
        }
        if (!$dateTo) {
            $dateTo = now()->endOfYear()->toDateString();
        }

        // Determine the date format and grouping expression. DATE_FORMAT is
        // MySQL-only — SQLite (tests) gets the strftime equivalent.
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        switch ($groupBy) {
            case 'daily':
                $dateFormat = '%Y-%m-%d';
                break;
            case 'weekly':
                $dateFormat = $sqlite ? '%Y-W%W' : '%x-W%v';
                break;
            case 'yearly':
                $dateFormat = '%Y';
                break;
            case 'monthly':
            default:
                $dateFormat = '%Y-%m';
                break;
        }
        $periodSql = fn (string $column) => $sqlite
            ? "strftime('{$dateFormat}', {$column})"
            : "DATE_FORMAT({$column}, '{$dateFormat}')";

        // Generate the full list of periods between dateFrom and dateTo
        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        // PO-level trend (spend + paid + outstanding) — spend is prorated by received ratio
        // Subqueries stay lazy — an empty PO filter just yields no groups.
        $poTrend = PurchaseOrderItem::query()
            ->whereIn('purchase_order_items.purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at')
            ->selectRaw("{$periodSql('purchase_orders.order_date')} as period")
            ->selectRaw('SUM((purchase_order_items.line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as spend')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        // Item-level trend (net cost) — prorated by received ratio
        $itemTrend = PurchaseOrderItem::query()
            ->whereIn('purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')->whereNull('purchase_orders.deleted_at')
            ->selectRaw("{$periodSql('purchase_orders.order_date')} as period")
            ->selectRaw('SUM((purchase_order_items.net_cost - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as net_cost')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        $poMetrics = PurchaseOrder::receivedMetricsForIds(clone $poIds);
        $poPaidTrend = PurchaseOrder::query()
            ->whereIn('id', clone $poIds)
            ->get(['id', 'order_date'])
            ->groupBy(fn ($po) => match ($groupBy) {
                'daily' => $po->order_date?->format('Y-m-d') ?? '',
                'weekly' => $po->order_date?->format($sqlite ? 'Y-\\WW' : 'o-\\WW') ?? '',
                'yearly' => $po->order_date?->format('Y') ?? '',
                default => $po->order_date?->format('Y-m') ?? '',
            })
            ->map(fn ($rows) => [
                'paid' => (float) $rows->sum(fn ($po) => (float) ($poMetrics->get($po->id)?->total_paid ?? 0)),
                'outstanding' => (float) $rows->sum(fn ($po) => (float) ($poMetrics->get($po->id)?->received_balance_due ?? 0)),
            ]);

        // Build series data, filling missing periods with 0
        $spendData = [];
        $paidData = [];
        $netCostData = [];
        $outstandingData = [];

        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $poRow = $poTrend->get($period);
            $itemRow = $itemTrend->get($period);

            $spend = (float) ($poRow->spend ?? 0);
            $paidRow = $poPaidTrend->get($period, ['paid' => 0, 'outstanding' => 0]);
            $paid = (float) ($paidRow['paid'] ?? 0);
            $outstanding = (float) ($paidRow['outstanding'] ?? 0);
            $netCost = (float) ($itemRow->net_cost ?? 0);

            $spendData[] = ['label' => $label, 'value' => $spend];
            $paidData[] = ['label' => $label, 'value' => $paid];
            $netCostData[] = ['label' => $label, 'value' => $netCost];
            $outstandingData[] = ['label' => $label, 'value' => $outstanding];
        }

        return [
            ['name' => 'Spend', 'color' => '#6366f1', 'data' => $spendData],
            ['name' => 'Paid', 'color' => '#22c55e', 'data' => $paidData],
            ['name' => 'Net Cost', 'color' => '#f59e0b', 'data' => $netCostData],
            ['name' => 'Outstanding', 'color' => '#ef4444', 'data' => $outstandingData],
        ];
    }

    /**
     * Generate a complete list of period strings between two dates.
     *
     * @return string[]
     */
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
                for ($d = $start->copy()->startOfDay(); $d->lte($end); $d->addDay()) {
                    $periods[] = $d->format('Y-m-d');
                }
                break;
            case 'weekly':
                $cursor = $start->copy()->startOfWeek();
                $weekFormat = DB::connection()->getDriverName() === 'sqlite' ? 'Y-\WW' : 'o-\WW';
                while ($cursor->lte($end)) {
                    $periods[] = $cursor->format($weekFormat);
                    $cursor->addWeek();
                }
                break;
            case 'yearly':
                $cursor = $start->copy()->startOfYear();
                while ($cursor->lte($end)) {
                    $periods[] = $cursor->format('Y');
                    $cursor->addYear();
                }
                break;
            case 'monthly':
            default:
                $cursor = $start->copy()->startOfMonth();
                while ($cursor->lte($end)) {
                    $periods[] = $cursor->format('Y-m');
                    $cursor->addMonth();
                }
                break;
        }

        return $periods;
    }

    /**
     * Format a period string into a human-readable label.
     */
    protected function formatPeriodLabel(string $period, string $groupBy): string
    {
        try {
            switch ($groupBy) {
                case 'daily':
                    $date = \Carbon\Carbon::createFromFormat('Y-m-d', $period);
                    return $date->format('M d');
                case 'weekly':
                    return $period;
                case 'yearly':
                    return $period;
                case 'monthly':
                default:
                    $date = \Carbon\Carbon::createFromFormat('Y-m-d', $period . '-01');
                    return $date->format('M Y');
            }
        } catch (\Throwable $e) {
            return $period;
        }
    }

    /**
     * Purchases breakdown by supplier.
     */
    public function bySupplier(Request $request): JsonResponse
    {
        $poIds = $this->filteredPoQuery($request);

        $rows = PurchaseOrderItem::query()
            ->whereIn('purchase_order_items.purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->join('suppliers', 'suppliers.id', '=', 'purchase_orders.supplier_id')
            ->select(
                'purchase_orders.supplier_id',
                'suppliers.name as supplier_name',
                'suppliers.code as supplier_code',
                DB::raw('COUNT(DISTINCT purchase_orders.id) as po_count'),
                DB::raw('SUM((purchase_order_items.line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_spent')
            )
            ->groupBy('purchase_orders.supplier_id', 'suppliers.name', 'suppliers.code')
            ->orderByDesc('total_spent')
            ->get();

        $paidBySupplier = PurchaseOrder::receivedMetricsForIds(clone $poIds)
            ->groupBy('supplier_id')
            ->map(fn ($rows) => (object) [
                'total_paid' => (float) $rows->sum('total_paid'),
                'outstanding' => (float) $rows->sum('received_balance_due'),
            ]);

        $data = $rows->map(function ($row, $idx) use ($paidBySupplier) {
            $paid = $paidBySupplier->get($row->supplier_id);
            return [
                'id' => $row->supplier_id ?? ('null-' . $idx),
                'supplier_name' => $row->supplier_name ?: 'Unknown Supplier',
                'supplier_code' => $row->supplier_code ?: '—',
                'po_count' => (int) $row->po_count,
                'total_spent' => (float) $row->total_spent,
                'total_paid' => (float) ($paid->total_paid ?? 0),
                'outstanding' => (float) ($paid->outstanding ?? 0),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Purchases breakdown by branch.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $poIds = $this->filteredPoQuery($request);

        $rows = PurchaseOrderItem::query()
            ->whereIn('purchase_order_items.purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->join('branches', 'branches.id', '=', 'purchase_orders.branch_id', 'left')
            ->select(
                'purchase_orders.branch_id',
                'branches.name as branch_name',
                'branches.code as branch_code',
                DB::raw('COUNT(DISTINCT purchase_orders.id) as po_count'),
                DB::raw('SUM((purchase_order_items.line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_spent')
            )
            ->groupBy('purchase_orders.branch_id', 'branches.name', 'branches.code')
            ->orderByDesc('total_spent')
            ->get();

        $paidByBranch = PurchaseOrder::receivedMetricsForIds(clone $poIds)
            ->groupBy('branch_id')
            ->map(fn ($rows) => (object) [
                'total_paid' => (float) $rows->sum('total_paid'),
                'outstanding' => (float) $rows->sum('received_balance_due'),
            ]);

        $data = $rows->map(function ($row, $idx) use ($paidByBranch) {
            $paid = $paidByBranch->get($row->branch_id);
            return [
                'id' => $row->branch_id ?? ('null-' . $idx),
                'branch_name' => $row->branch_name ?: 'Unassigned',
                'branch_code' => $row->branch_code ?: '—',
                'po_count' => (int) $row->po_count,
                'total_spent' => (float) $row->total_spent,
                'total_paid' => (float) ($paid->total_paid ?? 0),
                'outstanding' => (float) ($paid->outstanding ?? 0),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Purchases breakdown by payment method — from purchase_payments.
     */
    public function byPaymentMethod(Request $request): JsonResponse
    {
        $paymentQuery = PurchasePayment::query()
            ->whereIn('purchase_order_id', $this->filteredPoQuery($request));

        if ($request->filled('date_from')) {
            $paymentQuery->where('payment_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $paymentQuery->where('payment_date', '<=', $request->date_to);
        }

        $rows = (clone $paymentQuery)
            ->select(
                'payment_method',
                DB::raw('COUNT(*) as payment_count'),
                DB::raw('SUM(amount) as total_amount')
            )
            ->groupBy('payment_method')
            ->orderByDesc('total_amount')
            ->get()
            ->map(function ($row, $idx) {
                $label = str_replace('_', ' ', $row->payment_method);
                return [
                    'id' => $idx,
                    'payment_method' => $row->payment_method,
                    'payment_method_label' => ucwords($label),
                    'payment_count' => (int) $row->payment_count,
                    'total_amount' => (float) $row->total_amount,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Product procurement breakdown — ordered vs received, cost analysis.
     */
    public function byProduct(Request $request): JsonResponse
    {
        $rows = PurchaseOrderItem::query()
            ->whereIn('purchase_order_id', $this->filteredPoQuery($request))
            ->where('received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->whereNull('purchase_orders.deleted_at')
            ->with(['product:id,name,sku,category_id', 'product.category:id,name'])
            ->select(
                'product_id',
                DB::raw('SUM(ordered_qty) as total_ordered_qty'),
                DB::raw('SUM(received_qty) as total_received_qty'),
                DB::raw('SUM(ordered_qty * unit_cost * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as gross_cost'),
                DB::raw('SUM((discount_amount + ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_discounts'),
                DB::raw('SUM((net_cost - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as net_cost'),
                DB::raw('SUM((line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN received_qty >= ordered_qty THEN 1 ELSE received_qty * 1.0 / NULLIF(ordered_qty, 0) END) as total_line_total')
            )
            ->groupBy('product_id')
            ->orderByDesc('total_line_total')
            ->get()
            ->map(function ($row, $idx) {
                $orderedQty = (float) $row->total_ordered_qty;
                $receivedQty = (float) $row->total_received_qty;
                $grossCost = (float) $row->gross_cost;
                $discounts = (float) $row->total_discounts;
                $netCost = (float) $row->net_cost;
                $lineTotal = (float) $row->total_line_total;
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
                    'avg_unit_cost' => round($avgCost, 4),
                    'gross_cost' => $grossCost,
                    'discounts' => $discounts,
                    'net_cost' => $netCost,
                    'line_total' => $lineTotal,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Purchases breakdown by buyer (created_by).
     */
    public function byBuyer(Request $request): JsonResponse
    {
        $poIds = $this->filteredPoQuery($request);

        $rows = PurchaseOrderItem::query()
            ->whereIn('purchase_order_items.purchase_order_id', clone $poIds)
            ->where('purchase_order_items.received_qty', '>', 0)
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->join('users', 'users.id', '=', 'purchase_orders.created_by', 'left')
            ->select(
                'purchase_orders.created_by',
                'users.name as buyer_name',
                DB::raw('COUNT(DISTINCT purchase_orders.id) as po_count'),
                DB::raw('SUM((purchase_order_items.line_total - ' . InvoiceDiscount::purchaseItemShareSql() . ') * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END) as total_spent')
            )
            ->groupBy('purchase_orders.created_by', 'users.name')
            ->orderByDesc('total_spent')
            ->get();

        $paidByBuyer = PurchaseOrder::receivedMetricsForIds(clone $poIds)
            ->groupBy('created_by')
            ->map(fn ($rows) => (object) [
                'total_paid' => (float) $rows->sum('total_paid'),
                'outstanding' => (float) $rows->sum('received_balance_due'),
            ]);

        $data = $rows->map(function ($row, $idx) use ($paidByBuyer) {
            $paid = $paidByBuyer->get($row->created_by);
            return [
                'id' => $row->created_by ?? ('null-' . $idx),
                'buyer_name' => $row->buyer_name ?: 'Unassigned',
                'po_count' => (int) $row->po_count,
                'total_spent' => (float) $row->total_spent,
                'total_paid' => (float) ($paid->total_paid ?? 0),
                'outstanding' => (float) ($paid->outstanding ?? 0),
            ];
        });

        return response()->json(['data' => $data]);
    }

    /**
     * Full PO-level detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = PurchaseOrder::query()
            ->with(['supplier:id,name,code', 'branch:id,name', 'creator:id,name']);
        $query = $this->applyFilters($request, $query);

        $this->applySort($query, $request, [
            'po_number' => 'purchase_orders.po_number',
            'order_date' => 'purchase_orders.order_date',
            'status' => 'purchase_orders.status',
            'created_at' => 'purchase_orders.created_at',
        ], 'purchase_orders.order_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'purchase-report-details', 'Purchase Order Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $orders = $query->paginate($perPage);

        // One grouped metrics query for the page instead of two queries per PO
        $metrics = PurchaseOrder::receivedMetricsForIds($orders->getCollection()->pluck('id')->all());

        // Map to include received value instead of full grand_total
        $data = $orders->getCollection()->map(function ($po) use ($metrics) {
            $m = $metrics->get($po->id);
            $grandTotal = (float) ($m->received_grand_total ?? 0);
            $totalPaid = (float) $po->total_paid;

            return [
                'id' => $po->id,
                'po_number' => $po->po_number,
                'order_date' => $po->order_date?->toDateString(),
                'status' => $po->status,
                'payment_status' => PurchaseOrder::paymentStatusFor($grandTotal, $totalPaid),
                'supplier' => $po->supplier?->only(['id', 'name', 'code']),
                'branch' => $po->branch?->only(['id', 'name', 'code']),
                'creator' => $po->creator?->only(['id', 'name']),
                'created_at' => $po->created_at?->toDateTimeString(),
                'grand_total' => $grandTotal,
                'total_paid' => $totalPaid,
                'balance_due' => (float) ($m->received_balance_due ?? 0),
                'shipping_charges' => (float) $po->shipping_charges,
            ];
        });

        $orders->setCollection($data);

        return response()->json($orders);
    }
}
