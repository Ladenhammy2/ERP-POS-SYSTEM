<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\InvoiceDiscount;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\Customer;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use App\Support\TableParams;

class SaleReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    use \App\Http\Controllers\Concerns\SortsTable;

    protected function detailExportColumns(): array
    {
        return [
            ['key' => 'invoice_no', 'label' => __('Invoice No')],
            ['key' => 'sale_date', 'label' => __('Date'), 'format' => 'date'],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['key' => 'sales_person.name', 'label' => __('Sales Person')],
            ['key' => 'branch.name', 'label' => __('Branch')],
            ['key' => 'status', 'label' => __('Status')],
            ['key' => 'payment_status', 'label' => __('Payment Status')],
            ['key' => 'total_discount', 'label' => __('Discount'), 'format' => 'money'],
            ['key' => 'grand_total', 'label' => __('Total'), 'format' => 'money'],
            ['key' => 'amount_paid', 'label' => __('Paid'), 'format' => 'money'],
            ['key' => 'balance_due', 'label' => __('Balance'), 'format' => 'money'],
        ];
    }
    /**
     * Apply common filters to the sales query.
     */
    protected function applyFilters(Request $request, $query)
    {
        if ($request->filled('date_from')) {
            $query->where('sale_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('sale_date', '<=', $request->date_to);
        }
        // Default to COMPLETED sales only; allow override via explicit status filter
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        } else {
            $query->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }
        if ($request->filled('payment_method')) {
            $method = $request->payment_method;
            $query->whereHas('payments', fn ($q) => $q->where('payment_method', $method));
        }
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }
        if ($request->filled('sales_person_id')) {
            $query->where('sales_person_id', $request->sales_person_id);
        }
        if ($request->filled('branch_id')) {
                BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('branch_id', $request->branch_id);
        }
        // Category / brand scope sales to those containing matching items
        if ($request->filled('category_id')) {
            $query->whereHas('items.product', fn ($q) => $q->where('category_id', $request->category_id));
        }
        if ($request->filled('brand_id')) {
            $query->whereHas('items.product', fn ($q) => $q->where('brand_id', $request->brand_id));
        }
        return $query;
    }

    /**
     * Apply category / brand filters to a line-item query (SaleItem / SalesReturnItem)
     * so item-level aggregates only count items of the matching products.
     */
    protected function applyProductFilters(Request $request, $query)
    {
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
        return $this->applyFilters($request, Sale::query())->select('id');
    }

    /**
     * Get aggregate return item totals for a set of sale IDs.
     * Only includes returns with status = COMPLETED.
     *
     * @return object|null Object with gross_revenue, net_revenue, total_cogs, total_qty, return_count
     */
    protected function getReturnItemTotalsForSales($salesSub, Request $request): ?object
    {
        return $this->applyProductFilters($request, SalesReturnItem::query())
            ->whereHas('salesReturn', function ($q) use ($salesSub) {
                $q->where('status', 'COMPLETED')
                  ->whereIn('original_sale_id', $salesSub);
            })
            ->selectRaw("
                SUM(quantity * unit_price) as gross_revenue,
                SUM(discount_amount) as line_discounts,
                SUM(invoice_discount_share) as invoice_discount_share,
                SUM(net_base) as net_revenue,
                SUM(quantity * unit_cost) as total_cogs,
                SUM(line_total) as total_line_total,
                SUM(quantity) as total_qty
            ")
            ->first();
    }

    /**
     * KPI summary — includes profitability metrics from sale_items.
     */
    public function summary(Request $request): JsonResponse
    {
        $query = Sale::query();
        $query = $this->applyFilters($request, $query);

        // Sale-level totals
        $totals = (clone $query)->selectRaw("
            COUNT(*) as total_sales,
            SUM(grand_total) as total_revenue,
            SUM(amount_paid) as total_collected,
            SUM(balance_due) as total_outstanding,
            SUM(discount_total + COALESCE(invoice_discount_amount, 0)) as total_discount,
            SUM(tax_total + COALESCE(order_tax_amount, 0)) as total_tax,
            SUM(shipping_charges) as total_shipping,
            AVG(grand_total) as avg_sale_value
        ")->first();

        // Line-item profitability totals
        $saleIds = $this->filteredSalesQuery($request);
        $itemTotals = $this->applyProductFilters($request, SaleItem::query())
            ->whereIn('sale_id', $saleIds)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->selectRaw("
                SUM(quantity * unit_price) as gross_revenue,
                SUM(discount_amount) as line_discounts,
                SUM(" . InvoiceDiscount::saleItemShareSql() . ") as invoice_discounts,
                SUM(net_base - " . InvoiceDiscount::saleItemShareSql() . ") as net_revenue,
                SUM(quantity * unit_cost) as total_cogs,
                SUM(line_total) as total_line_total
            ")->first();

        $grossRevenue = (float) ($itemTotals->gross_revenue ?? 0);
        $lineDiscounts = (float) ($itemTotals->line_discounts ?? 0);
        $invoiceDiscounts = (float) ($itemTotals->invoice_discounts ?? 0);
        $netRevenue = (float) ($itemTotals->net_revenue ?? 0);
        $cogs = (float) ($itemTotals->total_cogs ?? 0);

        // Subtract sales returns
        $returnTotals = $this->getReturnItemTotalsForSales($saleIds, $request);
        $returnGrossRevenue = (float) ($returnTotals->gross_revenue ?? 0);
        $returnNetRevenue = (float) ($returnTotals->net_revenue ?? 0);
        $returnCogs = (float) ($returnTotals->total_cogs ?? 0);
        // Return items' net_base already nets their invoice_discount_share —
        // subtract the released share so discount KPIs stay net of returns.
        $lineDiscounts -= (float) ($returnTotals->line_discounts ?? 0);
        $invoiceDiscounts -= (float) ($returnTotals->invoice_discount_share ?? 0);
        $returnCount = $this->applyProductFilters($request, SalesReturnItem::query())
            ->whereHas('salesReturn', function ($q) use ($saleIds) {
                $q->where('status', 'COMPLETED')->whereIn('original_sale_id', clone $saleIds);
            })
            ->count();

        $grossRevenue -= $returnGrossRevenue;
        $netRevenue -= $returnNetRevenue;
        $cogs -= $returnCogs;

        $grossProfit = $netRevenue - $cogs;
        $margin = $netRevenue > 0 ? ($grossProfit / $netRevenue) * 100 : 0;

        $statusCounts = (clone $query)
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->pluck('count', 'status');

        $paymentStatusCounts = (clone $query)
            ->select('payment_status', DB::raw('COUNT(*) as count'))
            ->groupBy('payment_status')
            ->pluck('count', 'payment_status');

        return response()->json([
            'data' => [
                'total_sales' => (int) ($totals->total_sales ?? 0),
                'total_revenue' => (float) ($totals->total_revenue ?? 0),
                'total_collected' => (float) ($totals->total_collected ?? 0),
                'total_outstanding' => (float) ($totals->total_outstanding ?? 0),
                'total_discount' => (float) ($totals->total_discount ?? 0),
                'total_tax' => (float) ($totals->total_tax ?? 0),
                'total_shipping' => (float) ($totals->total_shipping ?? 0),
                'avg_sale_value' => (float) ($totals->avg_sale_value ?? 0),
                'gross_revenue' => $grossRevenue,
                'line_discounts' => $lineDiscounts,
                'invoice_discounts' => $invoiceDiscounts,
                'net_revenue' => $netRevenue,
                'cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'gross_profit_margin' => round($margin, 2),
                'sales_returns_gross' => $returnGrossRevenue,
                'sales_returns_net' => $returnNetRevenue,
                'sales_returns_cogs' => $returnCogs,
                'sales_returns_count' => $returnCount,
                'status_counts' => $statusCounts,
                'payment_status_counts' => $paymentStatusCounts,
            ],
        ]);
    }

    /**
     * Chart data: trends (with COGS/profit), status distribution, top customers, top products.
     * Supports group_by: daily, weekly, monthly, yearly.
     */
    public function charts(Request $request): JsonResponse
    {
        $query = Sale::query();
        $query = $this->applyFilters($request, $query);

        $groupBy = $request->get('group_by', 'monthly');
        $saleIds = $this->filteredSalesQuery($request);

        // --- Trend data (revenue, collected, COGS, gross profit) ---
        $trend = $this->buildTrend($request, $groupBy, $saleIds);

        // --- Sales by status (pie) ---
        $statusData = (clone $query)
            ->select('status', DB::raw('COUNT(*) as count'))
            ->groupBy('status')
            ->get()
            ->map(function ($row) {
                return ['label' => ucfirst(strtolower($row->status)), 'value' => (int) $row->count];
            });

        // --- Sales by payment status (pie) ---
        $paymentStatusData = (clone $query)
            ->select('payment_status', DB::raw('COUNT(*) as count'))
            ->groupBy('payment_status')
            ->get()
            ->map(function ($row) {
                $label = str_replace('_', ' ', $row->payment_status);
                return ['label' => ucwords($label), 'value' => (int) $row->count];
            });

        // --- Top 5 customers by revenue (bar) ---
        $topCustomers = (clone $query)
            ->with('customer:id,name')
            ->select('customer_id', DB::raw('SUM(grand_total) as total'))
            ->groupBy('customer_id')
            ->orderByDesc('total')
            ->limit(5)
            ->get()
            ->map(function ($row) {
                return [
                    'label' => $row->customer?->name ?: 'Walk-in Customer',
                    'value' => (float) $row->total,
                ];
            });

        // --- Top 5 products by quantity sold (bar) ---
        $topProducts = $this->applyProductFilters($request, SaleItem::query())
                ->whereIn('sale_id', clone $saleIds)
                ->with('product:id,name')
                ->select('product_id', DB::raw('SUM(quantity) as total_qty'))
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
                'top_customers' => $topCustomers,
                'top_products' => $topProducts,
            ],
        ]);
    }

    /**
     * Build trend series based on group_by granularity.
     * Returns series: Revenue, Collected, COGS, Gross Profit.
     */
    protected function buildTrend(Request $request, string $groupBy, $saleIds): array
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
        // so the x-axis always shows every interval (e.g. Jan–Dec).
        $allPeriods = $this->generatePeriodRange($dateFrom, $dateTo, $groupBy);

        // Sale-level trend (revenue + collected). Empty filters yield empty
        // collections — the period loop below fills every slot with 0 anyway.
        $saleTrend = Sale::query()
            ->whereIn('id', clone $saleIds)
            ->selectRaw("{$periodSql('sale_date')} as period")
            ->selectRaw('SUM(grand_total) as revenue')
            ->selectRaw('SUM(amount_paid) as collected')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        // Item-level trend (COGS + gross profit)
        $itemTrend = $this->applyProductFilters($request, SaleItem::query())
            ->whereIn('sale_id', clone $saleIds)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->selectRaw("{$periodSql('sales.sale_date')} as period")
            ->selectRaw('SUM(sale_items.quantity * sale_items.unit_cost) as cogs')
            ->selectRaw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        // Return item trend (subtract from COGS + revenue)
        $returnTrend = $this->applyProductFilters($request, SalesReturnItem::query())
            ->whereHas('salesReturn', function ($q) use ($saleIds) {
                $q->where('status', 'COMPLETED')->whereIn('original_sale_id', clone $saleIds);
            })
            ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')->whereNull('sales_returns.deleted_at')
            ->join('sales', 'sales_returns.original_sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->selectRaw("{$periodSql('sales.sale_date')} as period")
            ->selectRaw('SUM(sales_return_items.quantity * sales_return_items.unit_cost) as return_cogs')
            ->selectRaw('SUM(sales_return_items.net_base) as return_net_revenue')
            ->groupBy('period')
            ->orderBy('period')
            ->get()
            ->keyBy('period');

        // Build series data, filling missing periods with 0
        $revenueData = [];
        $collectedData = [];
        $cogsData = [];
        $profitData = [];

        foreach ($allPeriods as $period) {
            $label = $this->formatPeriodLabel($period, $groupBy);
            $saleRow = $saleTrend->get($period);
            $itemRow = $itemTrend->get($period);
            $returnRow = $returnTrend->get($period);

            $revenue = (float) ($saleRow->revenue ?? 0);
            $collected = (float) ($saleRow->collected ?? 0);
            $cogs = (float) ($itemRow->cogs ?? 0) - (float) ($returnRow->return_cogs ?? 0);
            $netRev = (float) ($itemRow->net_revenue ?? 0) - (float) ($returnRow->return_net_revenue ?? 0);
            $profit = $netRev - $cogs;

            $revenueData[] = ['label' => $label, 'value' => $revenue];
            $collectedData[] = ['label' => $label, 'value' => $collected];
            $cogsData[] = ['label' => $label, 'value' => $cogs];
            $profitData[] = ['label' => $label, 'value' => $profit];
        }

        return [
            ['name' => 'Revenue', 'color' => '#6366f1', 'data' => $revenueData],
            ['name' => 'Collected', 'color' => '#22c55e', 'data' => $collectedData],
            ['name' => 'COGS', 'color' => '#ef4444', 'data' => $cogsData],
            ['name' => 'Gross Profit', 'color' => '#f59e0b', 'data' => $profitData],
        ];
    }

    /**
     * Generate a complete list of period strings between two dates,
     * ensuring every interval is represented (e.g. all 12 months of a year).
     *
     * @return string[]
     */
    protected function generatePeriodRange(string $dateFrom, string $dateTo, string $groupBy): array
    {
        try {
            $start = \Carbon\Carbon::parse($dateFrom);
            $end = \Carbon\Carbon::parse($dateTo);
        } catch (\Throwable $e) {
            // Fallback: current year
            $start = now()->startOfYear();
            $end = now();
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
                    // 2026-08-19 → Aug 19
                    $date = \Carbon\Carbon::createFromFormat('Y-m-d', $period);
                    return $date->format('M d');
                case 'weekly':
                    // 2026-W34 → W34
                    return $period;
                case 'yearly':
                    return $period;
                case 'monthly':
                default:
                    // 2026-08 → Aug 2026
                    $date = \Carbon\Carbon::createFromFormat('Y-m-d', $period . '-01');
                    return $date->format('M Y');
            }
        } catch (\Throwable $e) {
            return $period;
        }
    }

    /**
     * Sales breakdown by customer — with profitability.
     */
    public function byCustomer(Request $request): JsonResponse
    {
        $query = Sale::query();
        $query = $this->applyFilters($request, $query);

        $saleIds = $this->filteredSalesQuery($request);

        $rows = (clone $query)
            ->with('customer:id,name,code')
            ->select(
                'customer_id',
                DB::raw('COUNT(*) as sale_count'),
                DB::raw('SUM(grand_total) as total_revenue'),
                DB::raw('SUM(amount_paid) as total_paid'),
                DB::raw('SUM(balance_due) as outstanding')
            )
            ->groupBy('customer_id')
            ->orderByDesc('total_revenue')
            ->get();

        // Subtract returns per customer
        $returnByCustomer = \App\Models\POSbot\SalesReturn::query()
            ->where('status', 'COMPLETED')
            ->whereIn('original_sale_id', clone $saleIds)
            ->select('customer_id', DB::raw('SUM(return_total) as return_total'))
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        $rows = $rows->map(function ($row, $idx) use ($returnByCustomer) {
            $returnRow = $returnByCustomer->get($row->customer_id);
            $returnTotal = (float) ($returnRow->return_total ?? 0);
            return [
                'id' => $row->customer_id ?? ('null-' . $idx),
                'customer_name' => $row->customer?->name ?: 'Walk-in Customer',
                'customer_code' => $row->customer?->code ?: '—',
                'sale_count' => (int) $row->sale_count,
                'total_revenue' => (float) $row->total_revenue - $returnTotal,
                'total_paid' => (float) $row->total_paid,
                'outstanding' => (float) $row->outstanding,
                'returns_total' => $returnTotal,
            ];
        });

        return response()->json(['data' => $rows]);
    }

    /**
     * Sales breakdown by sales person.
     */
    public function bySalesPerson(Request $request): JsonResponse
    {
        $query = Sale::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with('salesPerson:id,name')
            ->select(
                'sales_person_id',
                DB::raw('COUNT(*) as sale_count'),
                DB::raw('SUM(grand_total) as total_revenue'),
                DB::raw('SUM(amount_paid) as total_paid'),
                DB::raw('SUM(balance_due) as outstanding')
            )
            ->groupBy('sales_person_id')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->sales_person_id ?? ('null-' . $idx),
                    'sales_person_name' => $row->salesPerson?->name ?: 'Unassigned',
                    'sale_count' => (int) $row->sale_count,
                    'total_revenue' => (float) $row->total_revenue,
                    'total_paid' => (float) $row->total_paid,
                    'outstanding' => (float) $row->outstanding,
                ];
            });

        return response()->json(['data' => $rows]);
    }

    /**
     * Sales breakdown by branch / location — with profitability.
     */
    public function byBranch(Request $request): JsonResponse
    {
        $query = Sale::query();
        $query = $this->applyFilters($request, $query);

        $rows = (clone $query)
            ->with('branch:id,name,code')
            ->select(
                'branch_id',
                DB::raw('COUNT(*) as sale_count'),
                DB::raw('SUM(grand_total) as total_revenue'),
                DB::raw('SUM(amount_paid) as total_paid'),
                DB::raw('SUM(balance_due) as outstanding')
            )
            ->groupBy('branch_id')
            ->orderByDesc('total_revenue')
            ->get()
            ->map(function ($row, $idx) {
                return [
                    'id' => $row->branch_id ?? ('null-' . $idx),
                    'branch_name' => $row->branch?->name ?: 'Unassigned',
                    'branch_code' => $row->branch?->code ?: '—',
                    'sale_count' => (int) $row->sale_count,
                    'total_revenue' => (float) $row->total_revenue,
                    'total_paid' => (float) $row->total_paid,
                    'outstanding' => (float) $row->outstanding,
                ];
            });

        // Add profitability per branch from sale_items, minus returns
        $saleIds = $this->filteredSalesQuery($request);
        $branchProfit = $this->applyProductFilters($request, SaleItem::query())
            ->whereIn('sale_items.sale_id', clone $saleIds)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->select('sales.branch_id')
            ->selectRaw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue')
            ->selectRaw('SUM(sale_items.quantity * sale_items.unit_cost) as cogs')
            ->groupBy('sales.branch_id')
            ->get()
            ->keyBy('branch_id');

        // Subtract returns per branch
        $branchReturns = $this->applyProductFilters($request, SalesReturnItem::query())
            ->whereHas('salesReturn', function ($q) use ($saleIds) {
                $q->where('status', 'COMPLETED')->whereIn('original_sale_id', clone $saleIds);
            })
            ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')->whereNull('sales_returns.deleted_at')
            ->join('sales', 'sales_returns.original_sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->select('sales.branch_id')
            ->selectRaw('SUM(sales_return_items.net_base) as return_net_revenue')
            ->selectRaw('SUM(sales_return_items.quantity * sales_return_items.unit_cost) as return_cogs')
            ->groupBy('sales.branch_id')
            ->get()
            ->keyBy('branch_id');

        $rows = $rows->map(function ($row) use ($branchProfit, $branchReturns) {
            $bid = $row['id'];
            $numericBid = is_numeric($bid) ? $bid : null;
            $profitRow = $branchProfit->get($numericBid);
            $returnRow = $branchReturns->get($numericBid);
            $netRev = (float) ($profitRow->net_revenue ?? 0) - (float) ($returnRow->return_net_revenue ?? 0);
            $cogs = (float) ($profitRow->cogs ?? 0) - (float) ($returnRow->return_cogs ?? 0);
            $profit = $netRev - $cogs;
            $margin = $netRev > 0 ? ($profit / $netRev) * 100 : 0;
            $row['net_revenue'] = $netRev;
            $row['cogs'] = $cogs;
            $row['gross_profit'] = $profit;
            $row['margin'] = round($margin, 2);
            return $row;
        });

        return response()->json(['data' => $rows]);
    }

    /**
     * Sales breakdown by payment method — from sale_payments.
     */
    public function byPaymentMethod(Request $request): JsonResponse
    {
        $saleIds = $this->filteredSalesQuery($request);

        // Apply date filter on payment_date too if provided
        $paymentQuery = SalePayment::query()
            ->whereIn('sale_id', $saleIds);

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
     * Per-product sales aggregates (net of returns) for the filtered sale set —
     * shared by the by-product, by-category, and by-brand breakdowns.
     */
    protected function productAggregates(Request $request): \Illuminate\Support\Collection
    {
        $saleIds = $this->filteredSalesQuery($request);

        $rows = $this->applyProductFilters($request, SaleItem::query())
            ->whereIn('sale_id', clone $saleIds)
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
            ->with(['product:id,name,sku,category_id,brand_id', 'product.category:id,name', 'product.brand:id,name'])
            ->select(
                'sale_items.product_id',
                DB::raw('SUM(sale_items.quantity) as total_qty'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_price) as gross_sales'),
                DB::raw('SUM(sale_items.discount_amount + ' . InvoiceDiscount::saleItemShareSql() . ') as total_discounts'),
                DB::raw('SUM(sale_items.net_base - ' . InvoiceDiscount::saleItemShareSql() . ') as net_revenue'),
                DB::raw('SUM(sale_items.quantity * sale_items.unit_cost) as total_cost')
            )
            ->groupBy('sale_items.product_id')
            ->orderByDesc('net_revenue')
            ->get();

        // Subtract returns per product
        $returnByProduct = $this->applyProductFilters($request, SalesReturnItem::query())
            ->whereHas('salesReturn', function ($q) use ($saleIds) {
                $q->where('status', 'COMPLETED')->whereIn('original_sale_id', clone $saleIds);
            })
            ->select(
                'product_id',
                DB::raw('SUM(quantity) as return_qty'),
                DB::raw('SUM(quantity * unit_price) as return_gross_sales'),
                DB::raw('SUM(discount_amount + COALESCE(invoice_discount_share, 0)) as return_discounts'),
                DB::raw('SUM(net_base) as return_net_revenue'),
                DB::raw('SUM(quantity * unit_cost) as return_cost')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        return $rows->map(function ($row) use ($returnByProduct) {
            $returnRow = $returnByProduct->get($row->product_id);
            $qty = (float) $row->total_qty - (float) ($returnRow->return_qty ?? 0);
            $grossSales = (float) $row->gross_sales - (float) ($returnRow->return_gross_sales ?? 0);
            $discounts = (float) $row->total_discounts - (float) ($returnRow->return_discounts ?? 0);
            $netRevenue = (float) $row->net_revenue - (float) ($returnRow->return_net_revenue ?? 0);
            $cost = (float) $row->total_cost - (float) ($returnRow->return_cost ?? 0);
            $profit = $netRevenue - $cost;

            return (object) [
                'product' => $row->product,
                'product_id' => $row->product_id,
                'total_qty' => $qty,
                'avg_sell_price' => $qty > 0 ? round($grossSales / $qty, 4) : 0,
                'gross_sales' => $grossSales,
                'discounts' => $discounts,
                'net_revenue' => $netRevenue,
                'cogs' => $cost,
                'gross_profit' => $profit,
                'margin' => $netRevenue > 0 ? round(($profit / $netRevenue) * 100, 2) : 0,
            ];
        });
    }

    /**
     * Product performance breakdown — enhanced with avg sell price, discounts, category.
     */
    public function byProduct(Request $request): JsonResponse
    {
        $rows = $this->productAggregates($request)->map(function ($row, $idx) {
            return [
                'id' => $row->product_id ?? ('null-' . $idx),
                'product_name' => $row->product?->name ?: 'Unknown Product',
                'sku' => $row->product?->sku ?: '—',
                'category' => $row->product?->category?->name ?: '—',
                'total_qty' => $row->total_qty,
                'avg_sell_price' => $row->avg_sell_price,
                'gross_sales' => $row->gross_sales,
                'discounts' => $row->discounts,
                'net_revenue' => $row->net_revenue,
                'cogs' => $row->cogs,
                'gross_profit' => $row->gross_profit,
                'margin' => $row->margin,
            ];
        });

        return response()->json(['data' => $rows]);
    }

    /**
     * Product performance rolled up by category.
     */
    public function byCategory(Request $request): JsonResponse
    {
        $rows = $this->productAggregates($request)
            ->groupBy(fn ($row) => $row->product?->category_id ?: 'none')
            ->map(function ($group, $categoryId) {
                $netRevenue = (float) $group->sum('net_revenue');
                $cost = (float) $group->sum('cogs');
                $profit = $netRevenue - $cost;

                return [
                    'id' => $categoryId,
                    'category_name' => $group->first()->product?->category?->name ?: 'Uncategorized',
                    'product_count' => $group->count(),
                    'total_qty' => (float) $group->sum('total_qty'),
                    'gross_sales' => (float) $group->sum('gross_sales'),
                    'discounts' => (float) $group->sum('discounts'),
                    'net_revenue' => $netRevenue,
                    'cogs' => $cost,
                    'gross_profit' => $profit,
                    'margin' => $netRevenue > 0 ? round(($profit / $netRevenue) * 100, 2) : 0,
                ];
            })
            ->sortByDesc('net_revenue')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Product performance rolled up by brand.
     */
    public function byBrand(Request $request): JsonResponse
    {
        $rows = $this->productAggregates($request)
            ->groupBy(fn ($row) => $row->product?->brand_id ?: 'none')
            ->map(function ($group, $brandId) {
                $netRevenue = (float) $group->sum('net_revenue');
                $cost = (float) $group->sum('cogs');
                $profit = $netRevenue - $cost;

                return [
                    'id' => $brandId,
                    'brand_name' => $group->first()->product?->brand?->name ?: 'No Brand',
                    'product_count' => $group->count(),
                    'total_qty' => (float) $group->sum('total_qty'),
                    'gross_sales' => (float) $group->sum('gross_sales'),
                    'discounts' => (float) $group->sum('discounts'),
                    'net_revenue' => $netRevenue,
                    'cogs' => $cost,
                    'gross_profit' => $profit,
                    'margin' => $netRevenue > 0 ? round(($profit / $netRevenue) * 100, 2) : 0,
                ];
            })
            ->sortByDesc('net_revenue')
            ->values();

        return response()->json(['data' => $rows]);
    }

    /**
     * Full sale-level detail (paginated).
     */
    public function details(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = Sale::query()
            ->with(['customer:id,name,code', 'salesPerson:id,name', 'branch:id,name', 'creator:id,name'])
            ->select('sales.*')
            ->addSelect(DB::raw('discount_total + COALESCE(invoice_discount_amount, 0) as total_discount'));
        $query = $this->applyFilters($request, $query);

        $this->applySort($query, $request, [
            'invoice_no' => 'sales.invoice_no',
            'sale_date' => 'sales.sale_date',
            'status' => 'sales.status',
            'payment_status' => 'sales.payment_status',
            'grand_total' => 'sales.grand_total',
            'amount_paid' => 'sales.amount_paid',
            'balance_due' => 'sales.balance_due',
            'created_at' => 'sales.created_at',
        ], 'sales.sale_date', 'desc');

        if ($resp = $this->maybeExport($request, $query, $this->detailExportColumns(), 'sale-report-details', 'Sale Details')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $sales = $query->paginate($perPage);

        return response()->json($sales);
    }
}
