<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Models\Company;
use App\Models\POSbot\PurchaseOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class ProfitLossReportController extends Controller
{
    use \App\Http\Controllers\Concerns\ExportsTable;
    /**
     * Apply common date + branch filters to a query.
     */
    protected function applyFilters(Request $request, $query, string $dateColumn = 'sale_date')
    {
        if ($request->filled('date_from')) {
            $query->where($dateColumn, '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where($dateColumn, '<=', $request->date_to);
        }
        BranchScope::constrain($query, 'branch_id', BranchScope::resolvedBranchId($request));
        return $query;
    }

    private function companySettings(): array
    {
        $companyId = session('current_company_id');
        $company = $companyId ? Company::find($companyId) : null;

        return [
            'company_id' => $companyId,
            'branch_id' => session('current_branch_id'),
            'currency_code' => $company?->default_currency_code ?: '',
            'precision' => (int) ($company?->default_currency_precision ?? 2),
            'date_format' => $company?->date_format ?: 'd/m/Y',
            'timezone' => $company?->timezone ?: config('app.timezone', 'UTC'),
        ];
    }

    private function tableExists(string $table): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable($table);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Full P&L summary statement.
     */
    public function summary(Request $request): JsonResponse
    {
        $settings = $this->companySettings();
        $companyId = $settings['company_id'];
        $branchId = BranchScope::resolvedBranchId($request);

        $dateFrom = $request->filled('date_from') ? $request->date_from : null;
        $dateTo = $request->filled('date_to') ? $request->date_to : null;

        $data = [
            'revenue' => [],
            'cogs' => [],
            'operating_expenses' => [],
            'gross_profit' => 0,
            'net_profit' => 0,
            'net_revenue' => 0,
            'total_cogs' => 0,
            'total_operating_expenses' => 0,
            'gross_profit_margin' => 0,
            'net_profit_margin' => 0,
        ];

        // ──────────────────────────────────────────────
        // REVENUE (from sales + sale_items)
        // ──────────────────────────────────────────────
        $grossSales = 0;
        $salesDiscounts = 0;
        $salesShipping = 0;
        $salesTax = 0;
        $netRevenue = 0;
        $salesCogs = 0;
        $salesCount = 0;

        if ($this->tableExists('sales') && $this->tableExists('sale_items')) {
            $saleQuery = DB::table('sales')->whereNull('sales.deleted_at')->where('company_id', $companyId)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            BranchScope::constrain($saleQuery, 'branch_id', $branchId);
            if ($dateFrom) $saleQuery->where('sale_date', '>=', $dateFrom);
            if ($dateTo) $saleQuery->where('sale_date', '<=', $dateTo);

            $saleTotals = (clone $saleQuery)->selectRaw("
                COUNT(*) as cnt,
                SUM(discount_total + COALESCE(invoice_discount_amount, 0)) as discounts,
                SUM(shipping_charges) as shipping,
                SUM(tax_total + COALESCE(order_tax_amount, 0)) as tax
            ")->first();

            $salesCount = (int) ($saleTotals->cnt ?? 0);
            $salesDiscounts = (float) ($saleTotals->discounts ?? 0);
            $salesShipping = (float) ($saleTotals->shipping ?? 0);
            $salesTax = (float) ($saleTotals->tax ?? 0);

            // Line-item totals — subquery keeps tens of thousands of sale ids
            // out of PHP and out of a giant IN (...) literal
            $saleIds = (clone $saleQuery)->select('id');
            $itemTotals = DB::table('sale_items')
                ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
                ->whereIn('sale_id', clone $saleIds)
                ->selectRaw("
                    SUM(quantity * unit_price) as gross_revenue,
                    SUM(discount_amount) as line_discounts,
                    SUM(net_base - " . \App\Support\InvoiceDiscount::saleItemShareSql() . ") as net_revenue,
                    SUM(quantity * unit_cost) as total_cogs
                ")->first();

            $grossSales = (float) ($itemTotals->gross_revenue ?? 0);
            $netRevenue = (float) ($itemTotals->net_revenue ?? 0);
            $salesCogs = (float) ($itemTotals->total_cogs ?? 0);
        }

        // Sales returns (from sales_returns table)
        $salesReturns = 0;
        $salesReturnsCogs = 0;
        if ($this->tableExists('sales_returns')) {
            $retQuery = DB::table('sales_returns')->whereNull('sales_returns.deleted_at')->where('company_id', $companyId)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            BranchScope::constrain($retQuery, 'branch_id', $branchId);
            if ($dateFrom) $retQuery->where('return_date', '>=', $dateFrom);
            if ($dateTo) $retQuery->where('return_date', '<=', $dateTo);
            $salesReturns = (float) $retQuery->sum('return_total');

            // Get the COGS of returned items so we can reverse it
            if ($this->tableExists('sales_return_items')) {
                $returnItemTotals = DB::table('sales_return_items')
                    ->whereIn('sales_return_id', (clone $retQuery)->select('id'))
                    ->selectRaw('SUM(quantity * unit_cost) as return_cogs, SUM(net_base) as return_net_revenue')
                    ->first();
                $salesReturnsCogs = (float) ($returnItemTotals->return_cogs ?? 0);
                // Use net return value (after discounts) instead of gross return_total
                $salesReturns = (float) ($returnItemTotals->return_net_revenue ?? 0);
            }
        }

        $data['revenue'] = [
            ['label' => __('Gross Sales'), 'value' => $grossSales],
            ['label' => __('Less: Sales Returns'), 'value' => -$salesReturns],
            ['label' => __('Less: Sales Discounts'), 'value' => -$salesDiscounts],
            ['label' => __('Shipping Income'), 'value' => $salesShipping],
        ];
        $data['net_revenue'] = $netRevenue;
        $data['revenue_subtotal'] = $netRevenue + $salesShipping;

        // ──────────────────────────────────────────────
        // COGS
        // ──────────────────────────────────────────────
        $purchaseShipping = 0;

        if ($this->tableExists('purchase_orders') && $this->tableExists('purchase_order_items')) {
            $poQuery = PurchaseOrder::query()
                ->where('company_id', $companyId)
                ->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));
            BranchScope::constrain($poQuery, 'branch_id', $branchId);
            if ($dateFrom) $poQuery->where('order_date', '>=', $dateFrom);
            if ($dateTo) $poQuery->where('order_date', '<=', $dateTo);

            // Prorate shipping charges by received value ratio per PO.
            // One grouped metrics query replaces the per-PO receivedValueFor() N+1.
            $poRows = (clone $poQuery)->select(['id', 'grand_total', 'shipping_charges'])->get();
            $poMetrics = PurchaseOrder::receivedMetricsForIds((clone $poQuery)->select('purchase_orders.id'));
            $purchaseShipping = 0.0;
            foreach ($poRows as $po) {
                $grandTotal = (float) $po->grand_total;
                $shipping = (float) $po->shipping_charges;
                if ($grandTotal <= 0 || $shipping <= 0) continue;
                $receivedValue = (float) ($poMetrics->get($po->id)?->received_grand_total ?? 0);
                $ratio = $grandTotal > 0 ? min(1, $receivedValue / $grandTotal) : 0;
                $purchaseShipping += $shipping * $ratio;
            }
        }

        // Purchase returns
        $purchaseReturns = 0;
        foreach (['purchase_returns', 'pos_purchase_returns'] as $retTable) {
            if ($this->tableExists($retTable)) {
                $q = DB::table($retTable)->where('company_id', $companyId);
                BranchScope::constrain($q, 'branch_id', $branchId);
                if ($dateFrom) $q->where('return_date', '>=', $dateFrom);
                if ($dateTo) $q->where('return_date', '<=', $dateTo);
                $purchaseReturns = (float) $q->sum('grand_total');
                break;
            }
        }

        // Inventory write-offs/additions from POSTED stock adjustments.
        // Valued at the batch's own unit cost when the line names a batch —
        // the units' true cost — else the product's current cost price.
        $inventoryWriteOffs = 0;
        $inventoryAdditions = 0;
        if ($this->tableExists('stock_adjustment_headers') && $this->tableExists('stock_adjustment_items') && $this->tableExists('products')) {
            $adjBase = fn () => DB::table('stock_adjustment_headers')->whereNull('stock_adjustment_headers.deleted_at')
                ->join('stock_adjustment_items', 'stock_adjustment_headers.id', '=', 'stock_adjustment_items.stock_adjustment_header_id')
                ->join('products', 'stock_adjustment_items.product_id', '=', 'products.id')->whereNull('products.deleted_at')
                ->leftJoin('product_batches', 'stock_adjustment_items.batch_id', '=', 'product_batches.id')
                ->where('stock_adjustment_headers.company_id', $companyId)
                ->where('stock_adjustment_headers.status', 'posted')
                ->selectRaw('SUM(ABS(stock_adjustment_items.adjusted_quantity) * COALESCE(product_batches.unit_cost, products.cost_price)) as val');

            $adjWriteOff = $adjBase()->where('stock_adjustment_items.direction', 'SUBTRACT');
            $adjAdded = $adjBase()->where('stock_adjustment_items.direction', 'ADD');
            foreach ([$adjWriteOff, $adjAdded] as $q) {
                BranchScope::constrain($q, 'stock_adjustment_headers.branch_id', $branchId);
                if ($dateFrom) $q->where('stock_adjustment_headers.adjustment_date', '>=', $dateFrom);
                if ($dateTo) $q->where('stock_adjustment_headers.adjustment_date', '<=', $dateTo);
            }
            $inventoryWriteOffs = (float) ($adjWriteOff->first()->val ?? 0);
            $inventoryAdditions = (float) ($adjAdded->first()->val ?? 0);
        }

        $totalCogs = $salesCogs + $purchaseShipping - $purchaseReturns + $inventoryWriteOffs - $inventoryAdditions - $salesReturnsCogs;

        $data['cogs'] = [
            ['label' => __('COGS (Sold Items)'), 'value' => $salesCogs],
            ['label' => __('Add: Purchase Shipping'), 'value' => $purchaseShipping],
            ['label' => __('Less: Purchase Returns'), 'value' => -$purchaseReturns],
            ['label' => __('Less: COGS of Sales Returns'), 'value' => -$salesReturnsCogs],
            ['label' => __('Add: Inventory Write-offs'), 'value' => $inventoryWriteOffs],
            ['label' => __('Less: Inventory Additions'), 'value' => -$inventoryAdditions],
        ];
        $data['total_cogs'] = $totalCogs;

        // ──────────────────────────────────────────────
        // GROSS PROFIT
        // ──────────────────────────────────────────────
        $grossProfit = $data['revenue_subtotal'] - $totalCogs;
        $data['gross_profit'] = $grossProfit;
        $data['gross_profit_margin'] = $data['revenue_subtotal'] > 0
            ? round(($grossProfit / $data['revenue_subtotal']) * 100, 2)
            : 0;

        // ──────────────────────────────────────────────
        // OPERATING EXPENSES
        // ──────────────────────────────────────────────
        $operatingExpenses = [];
        $totalOpEx = 0;

        // General expenses — cash-basis: only money that has actually left.
        // UNPAID/draft/rejected/cancelled expenses never carry payments, so
        // amount_paid is 0 for them anyway; the status filter makes the
        // intent explicit. PARTIALLY_PAID contributes only its paid portion.
        if ($this->tableExists('expenses')) {
            $expQuery = DB::table('expenses')->whereNull('expenses.deleted_at')
                ->where('company_id', $companyId)
                ->whereIn('payment_status', ['PARTIALLY_PAID', 'PAID']);
            BranchScope::constrain($expQuery, 'branch_id', $branchId);
            if ($dateFrom) $expQuery->where('expense_date', '>=', $dateFrom);
            if ($dateTo) $expQuery->where('expense_date', '<=', $dateTo);

            // Try grouping by category, fall back to a single line
            $hasCategory = $this->columnExists('expenses', 'category');
            if ($hasCategory) {
                $expGroups = (clone $expQuery)
                    ->select('category', DB::raw('SUM(amount_paid) as total'))
                    ->groupBy('category')
                    ->get();
                foreach ($expGroups as $g) {
                    $val = (float) $g->total;
                    $operatingExpenses[] = ['label' => ucfirst($g->category ?: 'Other'), 'value' => $val];
                    $totalOpEx += $val;
                }
            } else {
                $val = (float) (clone $expQuery)->sum('amount_paid');
                $operatingExpenses[] = ['label' => __('General Expenses'), 'value' => $val];
                $totalOpEx += $val;
            }
        }

        // Payroll expenses (payslips)
        if ($this->tableExists('payslips')) {
            $payQuery = DB::table('payslips')->where('company_id', $companyId);
            BranchScope::constrain($payQuery, 'branch_id', $branchId);
            if ($dateFrom) $payQuery->where('pay_date', '>=', $dateFrom);
            if ($dateTo) $payQuery->where('pay_date', '<=', $dateTo);

            $payrollTotal = (float) (clone $payQuery)->sum('gross_pay');
            if ($payrollTotal > 0) {
                $operatingExpenses[] = ['label' => __('Salaries & Wages'), 'value' => $payrollTotal];
                $totalOpEx += $payrollTotal;
            }
        }

        // Sort operating expenses by amount descending
        usort($operatingExpenses, fn($a, $b) => $b['value'] <=> $a['value']);

        $data['operating_expenses'] = $operatingExpenses;
        $data['total_operating_expenses'] = $totalOpEx;

        // ──────────────────────────────────────────────
        // NET PROFIT
        // ──────────────────────────────────────────────
        $netProfit = $grossProfit - $totalOpEx;
        $data['net_profit'] = $netProfit;
        $data['net_profit_margin'] = $data['revenue_subtotal'] > 0
            ? round(($netProfit / $data['revenue_subtotal']) * 100, 2)
            : 0;

        // Tax info
        $data['sales_tax'] = $salesTax;

        // ──────────────────────────────────────────────
        // INVENTORY VALUATION (Opening & Closing Stock)
        // ──────────────────────────────────────────────
        $stockValuation = $this->computeStockValuation($companyId, $branchId, $dateFrom, $dateTo);
        $data['opening_stock_purchase'] = $stockValuation['opening_purchase'];
        $data['opening_stock_sales'] = $stockValuation['opening_sales'];
        $data['closing_stock_purchase'] = $stockValuation['closing_purchase'];
        $data['closing_stock_sales'] = $stockValuation['closing_sales'];

        $data['currency_code'] = $settings['currency_code'];
        $data['currency_precision'] = $settings['precision'];
        $data['date_format'] = $settings['date_format'];

        $data['sales_count'] = $salesCount;

        return response()->json(['data' => $data]);
    }

    /**
     * Monthly P&L trend chart data.
     */
    public function charts(Request $request): JsonResponse
    {
        $settings = $this->companySettings();
        $companyId = $settings['company_id'];
        $branchId = BranchScope::resolvedBranchId($request);
        $timezone = $settings['timezone'];

        $now = now($timezone);
        $dateFrom = $request->filled('date_from') ? $request->date_from : $now->copy()->subMonths(11)->startOfMonth()->toDateString();
        $dateTo = $request->filled('date_to') ? $request->date_to : $now->toDateString();

        // Build month labels
        $start = \Carbon\Carbon::parse($dateFrom)->startOfMonth();
        $end = \Carbon\Carbon::parse($dateTo)->endOfMonth();
        $months = [];
        $cursor = $start->copy();
        while ($cursor <= $end) {
            $months[] = $cursor->format('M Y');
            $cursor->addMonth();
        }

        $series = [
            ['name' => 'Net Revenue', 'color' => '#6366f1', 'data' => array_fill(0, count($months), 0)],
            ['name' => 'COGS', 'color' => '#ef4444', 'data' => array_fill(0, count($months), 0)],
            ['name' => 'Gross Profit', 'color' => '#10b981', 'data' => array_fill(0, count($months), 0)],
            ['name' => 'Net Profit', 'color' => '#f59e0b', 'data' => array_fill(0, count($months), 0)],
        ];

        // Sales revenue + COGS by month
        if ($this->tableExists('sales') && $this->tableExists('sale_items')) {
            $saleQuery = DB::table('sales')->whereNull('sales.deleted_at')->where('company_id', $companyId)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
            BranchScope::constrain($saleQuery, 'branch_id', $branchId);
            $saleQuery->where('sale_date', '>=', $dateFrom)->where('sale_date', '<=', $dateTo);

            $saleIds = (clone $saleQuery)->select('id');

            // Revenue by month from sale_items joined to sales
            $monthlyRevenue = DB::table('sale_items')
                ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
                ->whereIn('sale_items.sale_id', clone $saleIds)
                ->selectRaw($this->monthLabelSql('sales.sale_date') . " as month, SUM(sale_items.net_base - " . \App\Support\InvoiceDiscount::saleItemShareSql() . ") as revenue, SUM(sale_items.quantity * sale_items.unit_cost) as cogs")
                ->groupBy('month')
                ->get()
                ->keyBy('month');

            // Shipping by month (separate to avoid line-item duplication)
            $monthlyShipping = DB::table('sales')->whereNull('sales.deleted_at')
                ->whereIn('id', clone $saleIds)
                ->selectRaw($this->monthLabelSql('sale_date') . " as month, SUM(COALESCE(shipping_charges, 0)) as shipping")
                ->groupBy('month')
                ->get()
                ->keyBy('month');

            // Sales returns by month (subtract from revenue + cogs)
            $monthlyReturns = collect();
            $monthlyReturnCogs = collect();
            if ($this->tableExists('sales_returns') && $this->tableExists('sales_return_items')) {
                $returnQuery = DB::table('sales_returns')->whereNull('sales_returns.deleted_at')
                    ->where('company_id', $companyId)
                    ->where('status', 'COMPLETED')
                    ->whereIn('original_sale_id', clone $saleIds);
                BranchScope::constrain($returnQuery, 'branch_id', $branchId);
                if ($dateFrom) $returnQuery->where('return_date', '>=', $dateFrom);
                if ($dateTo) $returnQuery->where('return_date', '<=', $dateTo);
                $returnIds = (clone $returnQuery)->select('id');
                $monthlyReturns = DB::table('sales_return_items')
                    ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')->whereNull('sales_returns.deleted_at')
                    ->whereIn('sales_return_items.sales_return_id', clone $returnIds)
                    ->selectRaw($this->monthLabelSql('sales_returns.return_date') . " as month, SUM(sales_return_items.net_base) as return_revenue")
                    ->groupBy('month')
                    ->get()
                    ->keyBy('month');
                $monthlyReturnCogs = DB::table('sales_return_items')
                    ->join('sales_returns', 'sales_return_items.sales_return_id', '=', 'sales_returns.id')->whereNull('sales_returns.deleted_at')
                    ->whereIn('sales_return_items.sales_return_id', clone $returnIds)
                    ->selectRaw($this->monthLabelSql('sales_returns.return_date') . " as month, SUM(sales_return_items.quantity * sales_return_items.unit_cost) as return_cogs")
                    ->groupBy('month')
                    ->get()
                    ->keyBy('month');
            }

            foreach ($months as $i => $m) {
                $row = $monthlyRevenue->get($m);
                $shipping = (float) ($monthlyShipping->get($m)?->shipping ?? 0);
                $retRev = (float) ($monthlyReturns->get($m)?->return_revenue ?? 0);
                $retCogs = (float) ($monthlyReturnCogs->get($m)?->return_cogs ?? 0);
                if ($row) {
                    $revenue = (float) $row->revenue + $shipping - $retRev;
                    $cogs = (float) $row->cogs - $retCogs;
                    $series[0]['data'][$i] = $revenue;
                    $series[1]['data'][$i] = $cogs;
                    $series[2]['data'][$i] = $revenue - $cogs;
                }
            }
        }

        // Net posted stock adjustments by month (SUBTRACT − ADD, batch-cost
        // valued) — keeps monthly COGS consistent with the summary's COGS.
        $monthlyAdj = collect();
        if ($this->tableExists('stock_adjustment_headers') && $this->tableExists('stock_adjustment_items') && $this->tableExists('products')) {
            $adjQuery = DB::table('stock_adjustment_headers')->whereNull('stock_adjustment_headers.deleted_at')
                ->join('stock_adjustment_items', 'stock_adjustment_headers.id', '=', 'stock_adjustment_items.stock_adjustment_header_id')
                ->join('products', 'stock_adjustment_items.product_id', '=', 'products.id')->whereNull('products.deleted_at')
                ->leftJoin('product_batches', 'stock_adjustment_items.batch_id', '=', 'product_batches.id')
                ->where('stock_adjustment_headers.company_id', $companyId)
                ->where('stock_adjustment_headers.status', 'posted')
                ->where('stock_adjustment_headers.adjustment_date', '>=', $dateFrom)
                ->where('stock_adjustment_headers.adjustment_date', '<=', $dateTo);
            BranchScope::constrain($adjQuery, 'stock_adjustment_headers.branch_id', $branchId);
            $monthlyAdj = $adjQuery
                ->selectRaw($this->monthLabelSql('stock_adjustment_headers.adjustment_date') . " as month,
                    SUM(CASE WHEN stock_adjustment_items.direction = 'SUBTRACT' THEN 1 ELSE -1 END
                        * ABS(stock_adjustment_items.adjusted_quantity)
                        * COALESCE(product_batches.unit_cost, products.cost_price)) as net")
                ->groupBy('month')
                ->get()
                ->keyBy('month');
        }

        // Operating expenses by month (payslips + expenses)
        $monthlyOpEx = [];
        if ($this->tableExists('payslips')) {
            $payQuery = DB::table('payslips')->where('company_id', $companyId);
            BranchScope::constrain($payQuery, 'branch_id', $branchId);
            $payQuery->where('pay_date', '>=', $dateFrom)->where('pay_date', '<=', $dateTo);
            $payRows = $payQuery->selectRaw($this->monthLabelSql('pay_date') . " as month, SUM(gross_pay) as total")->groupBy('month')->get();
            foreach ($payRows as $r) {
                $monthlyOpEx[$r->month] = ($monthlyOpEx[$r->month] ?? 0) + (float) $r->total;
            }
        }
        if ($this->tableExists('expenses')) {
            $expQuery = DB::table('expenses')->whereNull('expenses.deleted_at')->where('company_id', $companyId)
                ->whereIn('payment_status', ['PARTIALLY_PAID', 'PAID']);
            BranchScope::constrain($expQuery, 'branch_id', $branchId);
            $expQuery->where('expense_date', '>=', $dateFrom)->where('expense_date', '<=', $dateTo);
            $expRows = $expQuery->selectRaw($this->monthLabelSql('expense_date') . " as month, SUM(amount_paid) as total")->groupBy('month')->get();
            foreach ($expRows as $r) {
                $monthlyOpEx[$r->month] = ($monthlyOpEx[$r->month] ?? 0) + (float) $r->total;
            }
        }

        foreach ($months as $i => $m) {
            $adj = (float) ($monthlyAdj->get($m)?->net ?? 0);
            if ($adj !== 0.0) {
                $series[1]['data'][$i] += $adj;
                $series[2]['data'][$i] = $series[0]['data'][$i] - $series[1]['data'][$i];
            }
            $opex = $monthlyOpEx[$m] ?? 0;
            $series[3]['data'][$i] = $series[2]['data'][$i] - $opex;
        }

        return response()->json(['data' => [
            'series' => $series,
            'labels' => $months,
            'currency_code' => $settings['currency_code'],
        ]]);
    }

    /**
     * Expense breakdown by category.
     */
    public function expenseBreakdown(Request $request): JsonResponse
    {
        $settings = $this->companySettings();
        $companyId = $settings['company_id'];
        $branchId = BranchScope::resolvedBranchId($request);
        $dateFrom = $request->filled('date_from') ? $request->date_from : null;
        $dateTo = $request->filled('date_to') ? $request->date_to : null;

        $rows = [];

        // General expenses — paid portion only (cash basis, matches summary).
        if ($this->tableExists('expenses')) {
            $expQuery = DB::table('expenses')->whereNull('expenses.deleted_at')->where('company_id', $companyId)
                ->whereIn('payment_status', ['PARTIALLY_PAID', 'PAID']);
            BranchScope::constrain($expQuery, 'branch_id', $branchId);
            if ($dateFrom) $expQuery->where('expense_date', '>=', $dateFrom);
            if ($dateTo) $expQuery->where('expense_date', '<=', $dateTo);

            $hasCategory = $this->columnExists('expenses', 'category');
            if ($hasCategory) {
                $groups = (clone $expQuery)
                    ->select('category', DB::raw('SUM(amount_paid) as total'), DB::raw('COUNT(*) as cnt'))
                    ->groupBy('category')
                    ->get();
                foreach ($groups as $g) {
                    $rows[] = [
                        'category' => ucfirst($g->category ?: 'Other'),
                        'amount' => (float) $g->total,
                        'count' => (int) $g->cnt,
                        'type' => 'expense',
                    ];
                }
            } else {
                $total = (float) (clone $expQuery)->sum('amount_paid');
                $cnt = (int) (clone $expQuery)->count();
                if ($total > 0) {
                    $rows[] = ['category' => 'General Expenses', 'amount' => $total, 'count' => $cnt, 'type' => 'expense'];
                }
            }
        }

        // Payroll
        if ($this->tableExists('payslips')) {
            $payQuery = DB::table('payslips')->where('company_id', $companyId);
            BranchScope::constrain($payQuery, 'branch_id', $branchId);
            if ($dateFrom) $payQuery->where('pay_date', '>=', $dateFrom);
            if ($dateTo) $payQuery->where('pay_date', '<=', $dateTo);

            $payTotal = (float) (clone $payQuery)->sum('gross_pay');
            $payCount = (int) (clone $payQuery)->count();
            if ($payTotal > 0) {
                $rows[] = ['category' => 'Salaries & Wages', 'amount' => $payTotal, 'count' => $payCount, 'type' => 'payroll'];
            }
        }

        // Sort by amount desc
        usort($rows, fn($a, $b) => $b['amount'] <=> $a['amount']);

        $total = array_sum(array_column($rows, 'amount'));

        return response()->json(['data' => [
            'rows' => $rows,
            'total' => $total,
            'currency_code' => $settings['currency_code'],
        ]]);
    }

    /**
     * P&L comparison by branch.
     */
    public function branchComparison(Request $request): JsonResponse
    {
        $settings = $this->companySettings();
        $companyId = $settings['company_id'];
        $dateFrom = $request->filled('date_from') ? $request->date_from : null;
        $dateTo = $request->filled('date_to') ? $request->date_to : null;

        $branches = DB::table('branches')->where('company_id', $companyId)->orderBy('name')->get();
        $accessible = BranchScope::accessibleIds();
        if ($accessible !== null) {
            $branches = $branches->whereIn('id', $accessible)->values();
        }

        // Net posted stock adjustments per branch (SUBTRACT − ADD,
        // batch-cost valued) — matches the summary's COGS treatment.
        $branchAdj = collect();
        if ($this->tableExists('stock_adjustment_headers') && $this->tableExists('stock_adjustment_items') && $this->tableExists('products')) {
            $branchAdj = DB::table('stock_adjustment_headers')->whereNull('stock_adjustment_headers.deleted_at')
                ->join('stock_adjustment_items', 'stock_adjustment_headers.id', '=', 'stock_adjustment_items.stock_adjustment_header_id')
                ->join('products', 'stock_adjustment_items.product_id', '=', 'products.id')->whereNull('products.deleted_at')
                ->leftJoin('product_batches', 'stock_adjustment_items.batch_id', '=', 'product_batches.id')
                ->where('stock_adjustment_headers.company_id', $companyId)
                ->where('stock_adjustment_headers.status', 'posted')
                ->when($dateFrom, fn ($q) => $q->where('stock_adjustment_headers.adjustment_date', '>=', $dateFrom))
                ->when($dateTo, fn ($q) => $q->where('stock_adjustment_headers.adjustment_date', '<=', $dateTo))
                ->selectRaw("stock_adjustment_headers.branch_id,
                    SUM(CASE WHEN stock_adjustment_items.direction = 'SUBTRACT' THEN 1 ELSE -1 END
                        * ABS(stock_adjustment_items.adjusted_quantity)
                        * COALESCE(product_batches.unit_cost, products.cost_price)) as net")
                ->groupBy('stock_adjustment_headers.branch_id')
                ->get()
                ->keyBy('branch_id');
        }
        $rows = [];

        foreach ($branches as $branch) {
            $netRevenue = 0;
            $cogs = 0;
            $opex = 0;

            // Sales
            if ($this->tableExists('sales') && $this->tableExists('sale_items')) {
                $sq = DB::table('sales')->whereNull('sales.deleted_at')->where('company_id', $companyId)->where('branch_id', $branch->id)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);
                if ($dateFrom) $sq->where('sale_date', '>=', $dateFrom);
                if ($dateTo) $sq->where('sale_date', '<=', $dateTo);
                $saleIds = (clone $sq)->select('id');
                $it = DB::table('sale_items')
                    ->join('sales', 'sale_items.sale_id', '=', 'sales.id')->whereNull('sales.deleted_at')
                    ->whereIn('sale_id', clone $saleIds)
                    ->selectRaw('SUM(net_base - ' . \App\Support\InvoiceDiscount::saleItemShareSql() . ') as revenue, SUM(quantity * unit_cost) as cogs')->first();
                $netRevenue = (float) ($it->revenue ?? 0);
                $cogs = (float) ($it->cogs ?? 0);

                // Subtract sales returns
                if ($this->tableExists('sales_returns') && $this->tableExists('sales_return_items')) {
                    $rq = DB::table('sales_returns')->whereNull('sales_returns.deleted_at')
                        ->where('company_id', $companyId)
                        ->where('status', 'COMPLETED')
                        ->whereIn('original_sale_id', clone $saleIds);
                    if ($dateFrom) $rq->where('return_date', '>=', $dateFrom);
                    if ($dateTo) $rq->where('return_date', '<=', $dateTo);
                    $rit = DB::table('sales_return_items')->whereIn('sales_return_id', (clone $rq)->select('id'))
                        ->selectRaw('SUM(net_base) as return_revenue, SUM(quantity * unit_cost) as return_cogs')->first();
                    $netRevenue -= (float) ($rit->return_revenue ?? 0);
                    $cogs -= (float) ($rit->return_cogs ?? 0);
                }
            }

            // Expenses — paid portion only (cash basis, matches summary).
            if ($this->tableExists('expenses')) {
                $eq = DB::table('expenses')->whereNull('expenses.deleted_at')->where('company_id', $companyId)->where('branch_id', $branch->id)
                    ->whereIn('payment_status', ['PARTIALLY_PAID', 'PAID']);
                if ($dateFrom) $eq->where('expense_date', '>=', $dateFrom);
                if ($dateTo) $eq->where('expense_date', '<=', $dateTo);
                $opex += (float) (clone $eq)->sum('amount_paid');
            }

            // Payroll
            if ($this->tableExists('payslips')) {
                $pq = DB::table('payslips')->where('company_id', $companyId)->where('branch_id', $branch->id);
                if ($dateFrom) $pq->where('pay_date', '>=', $dateFrom);
                if ($dateTo) $pq->where('pay_date', '<=', $dateTo);
                $opex += (float) (clone $pq)->sum('gross_pay');
            }

            $cogs += (float) ($branchAdj->get($branch->id)?->net ?? 0);
            $grossProfit = $netRevenue - $cogs;
            $netProfit = $grossProfit - $opex;

            $rows[] = [
                'branch' => $branch->name,
                'net_revenue' => $netRevenue,
                'cogs' => $cogs,
                'gross_profit' => $grossProfit,
                'operating_expenses' => $opex,
                'net_profit' => $netProfit,
                'margin' => $netRevenue > 0 ? round(($netProfit / $netRevenue) * 100, 2) : 0,
            ];
        }

        return response()->json(['data' => [
            'rows' => $rows,
            'currency_code' => $settings['currency_code'],
        ]]);
    }

    /**
     * Stock valuation endpoint — per-product detail with opening/closing qty and values.
     */
    public function stockValuation(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $settings = $this->companySettings();
        $companyId = $settings['company_id'];
        $branchId = BranchScope::resolvedBranchId($request);
        $dateFrom = $request->filled('date_from') ? $request->date_from : null;
        $dateTo = $request->filled('date_to') ? $request->date_to : null;

        $allRows = collect($this->computeStockValuationRows($companyId, $branchId, $dateFrom, $dateTo));

        $totals = [
            'opening_purchase' => (float) $allRows->sum('opening_value_purchase'),
            'opening_sales' => (float) $allRows->sum('opening_value_sales'),
            'closing_purchase' => (float) $allRows->sum('closing_value_purchase'),
            'closing_sales' => (float) $allRows->sum('closing_value_sales'),
        ];

        $rows = $allRows;
        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->search));
            $rows = $rows->filter(fn ($r) => str_contains(
                strtolower(($r['product_name'] ?? '') . ' ' . ($r['sku'] ?? '')),
                $search
            ))->values();
        }

        $sortable = [
            'product_name' => fn ($r) => strtolower((string) ($r['product_name'] ?? '')),
            'sku' => fn ($r) => strtolower((string) ($r['sku'] ?? '')),
            'opening_qty' => fn ($r) => (float) ($r['opening_qty'] ?? 0),
            'closing_qty' => fn ($r) => (float) ($r['closing_qty'] ?? 0),
            'cost_price' => fn ($r) => (float) ($r['cost_price'] ?? 0),
            'selling_price' => fn ($r) => (float) ($r['selling_price'] ?? 0),
            'opening_value_purchase' => fn ($r) => (float) ($r['opening_value_purchase'] ?? 0),
            'opening_value_sales' => fn ($r) => (float) ($r['opening_value_sales'] ?? 0),
            'closing_value_purchase' => fn ($r) => (float) ($r['closing_value_purchase'] ?? 0),
            'closing_value_sales' => fn ($r) => (float) ($r['closing_value_sales'] ?? 0),
        ];
        $sortKey = $request->input('sort');
        $desc = strtolower((string) $request->input('dir')) === 'desc';
        $rows = isset($sortable[$sortKey])
            ? $rows->sortBy($sortable[$sortKey], SORT_REGULAR, $desc)->values()
            : $rows->sortBy($sortable['product_name'])->values();

        if ($resp = $this->maybeExport($request, $rows->all(), [
            ['key' => 'product_name', 'label' => __('Product')],
            ['key' => 'sku', 'label' => 'SKU'],
            ['key' => 'opening_qty', 'label' => __('Opening Qty')],
            ['key' => 'closing_qty', 'label' => __('Closing Qty')],
            ['key' => 'cost_price', 'label' => __('Cost Price'), 'format' => 'money'],
            ['key' => 'selling_price', 'label' => __('Selling Price'), 'format' => 'money'],
            ['key' => 'opening_value_purchase', 'label' => __('Opening (Purchase)'), 'format' => 'money'],
            ['key' => 'opening_value_sales', 'label' => __('Opening (Sales)'), 'format' => 'money'],
            ['key' => 'closing_value_purchase', 'label' => __('Closing (Purchase)'), 'format' => 'money'],
            ['key' => 'closing_value_sales', 'label' => __('Closing (Sales)'), 'format' => 'money'],
        ], 'stock-valuation', 'Stock Valuation')) {
            return $resp;
        }

        $perPage = TableParams::perPage($request, 25);
        $page = max((int) $request->get('page', 1), 1);
        $total = $rows->count();
        $offset = ($page - 1) * $perPage;

        return response()->json([
            'data' => $rows->slice($offset, $perPage)->values(),
            'totals' => $totals,
            'currency_code' => $settings['currency_code'],
            'current_page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $perPage > 0 ? (int) ceil($total / $perPage) : 1,
        ]);
    }

    /**
     * Compute aggregate stock valuation (4 summary numbers).
     */
    private function computeStockValuation($companyId, $branchId, $dateFrom, $dateTo): array
    {
        $rows = $this->computeStockValuationRows($companyId, $branchId, $dateFrom, $dateTo);

        return [
            'opening_purchase' => array_sum(array_column($rows, 'opening_value_purchase')),
            'opening_sales' => array_sum(array_column($rows, 'opening_value_sales')),
            'closing_purchase' => array_sum(array_column($rows, 'closing_value_purchase')),
            'closing_sales' => array_sum(array_column($rows, 'closing_value_sales')),
        ];
    }

    /**
     * Compute per-product stock valuation rows.
     *
     * Opening stock = current_qty - SUM(movements from date_from onwards)
     * Closing stock = current_qty - SUM(movements after date_to)
     *
     * Falls back to opening_stock_items baseline when movements don't go far enough back.
     */
    private function computeStockValuationRows($companyId, $branchId, $dateFrom, $dateTo): array
    {
        if (!$this->tableExists('master_product_stocks') || !$this->tableExists('products')) {
            return [];
        }

        // Build the base query: current stock joined with product prices
        $baseQuery = DB::table('master_product_stocks')
            ->join('products', 'master_product_stocks.product_id', '=', 'products.id')->whereNull('products.deleted_at')
            ->where('master_product_stocks.company_id', $companyId)
            ->where('products.track_stock', true)
            ->select(
                'master_product_stocks.product_id',
                'master_product_stocks.branch_id',
                'master_product_stocks.quantity as current_qty',
                'products.name as product_name',
                'products.sku',
                'products.cost_price',
                'products.selling_price'
            );

        BranchScope::constrain($baseQuery, 'master_product_stocks.branch_id', $branchId);

        $stockRows = $baseQuery->get();

        // Aggregate stock movements per product+branch
        $movementMap = [];
        if ($this->tableExists('stock_movements')) {
            $earliestDate = $dateFrom ?: '1970-01-01';
            $closingDate = $dateTo ?: '9999-12-31';

            // Movements from opening date onwards (for computing opening stock)
            $fromOpeningMovements = DB::table('stock_movements')
                ->where('company_id', $companyId)
                ->where('created_at', '>=', $earliestDate);
            BranchScope::constrain($fromOpeningMovements, 'branch_id', $branchId);
            $fromOpeningRows = $fromOpeningMovements
                ->select('product_id', 'branch_id', DB::raw('SUM(quantity_delta) as delta'))
                ->groupBy('product_id', 'branch_id')
                ->get();

            // Movements after closing date (for computing closing stock)
            $afterClosingMovements = DB::table('stock_movements')
                ->where('company_id', $companyId)
                ->where('created_at', '>', $closingDate);
            BranchScope::constrain($afterClosingMovements, 'branch_id', $branchId);
            $afterClosingRows = $afterClosingMovements
                ->select('product_id', 'branch_id', DB::raw('SUM(quantity_delta) as delta'))
                ->groupBy('product_id', 'branch_id')
                ->get();

            foreach ($fromOpeningRows as $m) {
                $key = $m->product_id . '-' . ($m->branch_id ?? 0);
                $movementMap[$key] = [
                    'from_opening_delta' => (float) $m->delta,
                    'after_closing_delta' => 0,
                ];
            }
            foreach ($afterClosingRows as $m) {
                $key = $m->product_id . '-' . ($m->branch_id ?? 0);
                if (!isset($movementMap[$key])) {
                    $movementMap[$key] = ['from_opening_delta' => 0, 'after_closing_delta' => 0];
                }
                $movementMap[$key]['after_closing_delta'] = (float) $m->delta;
            }
        }

        // Aggregate POSTED opening_stock_items as fallback baseline — qty at
        // the price actually paid at intake (unit_cost), not today's catalog
        // cost. Drafts never moved stock, so they can't be a baseline.
        $openingStockMap = [];
        if ($this->tableExists('opening_stock_items') && $this->tableExists('opening_stock_headers')) {
            $osQuery = DB::table('opening_stock_items')
                ->join('opening_stock_headers', 'opening_stock_items.opening_stock_header_id', '=', 'opening_stock_headers.id')
                ->where('opening_stock_headers.company_id', $companyId)
                ->where('opening_stock_headers.status', 'posted');
            BranchScope::constrain($osQuery, 'opening_stock_headers.branch_id', $branchId);
            $osRows = $osQuery->select(
                'opening_stock_items.product_id',
                DB::raw('SUM(opening_stock_items.quantity) as total_qty'),
                DB::raw('SUM(opening_stock_items.quantity * opening_stock_items.unit_cost) as total_cost')
            )->groupBy('opening_stock_items.product_id')->get();

            foreach ($osRows as $os) {
                $openingStockMap[$os->product_id] = [
                    'qty' => (float) $os->total_qty,
                    'cost' => (float) $os->total_cost,
                ];
            }
        }

        $rows = [];
        foreach ($stockRows as $sr) {
            $key = $sr->product_id . '-' . ($sr->branch_id ?? 0);
            $currentQty = (float) $sr->current_qty;
            $costPrice = (float) $sr->cost_price;
            $sellingPrice = (float) $sr->selling_price;

            $fromOpeningDelta = $movementMap[$key]['from_opening_delta'] ?? 0;
            $afterClosingDelta = $movementMap[$key]['after_closing_delta'] ?? 0;

            // Opening qty = current - all movements from opening date onwards
            $openingQty = $currentQty - $fromOpeningDelta;

            // If no date_from specified, use posted opening_stock_items as
            // baseline — the intake docs' own qty and paid cost.
            $openingValuePurchase = $openingQty * $costPrice;
            if (!$dateFrom && isset($openingStockMap[$sr->product_id])) {
                $openingQty = $openingStockMap[$sr->product_id]['qty'];
                $openingValuePurchase = $openingStockMap[$sr->product_id]['cost'];
            }

            // Closing qty = current - movements after closing date
            $closingQty = $currentQty - $afterClosingDelta;

            // If no date_to, closing = current
            if (!$dateTo) {
                $closingQty = $currentQty;
            }

            $rows[] = [
                'product_id' => $sr->product_id,
                'product_name' => $sr->product_name,
                'sku' => $sr->sku,
                'current_qty' => $currentQty,
                'opening_qty' => $openingQty,
                'closing_qty' => $closingQty,
                'cost_price' => $costPrice,
                'selling_price' => $sellingPrice,
                'opening_value_purchase' => $openingValuePurchase,
                'opening_value_sales' => $openingQty * $sellingPrice,
                'closing_value_purchase' => $closingQty * $costPrice,
                'closing_value_sales' => $closingQty * $sellingPrice,
            ];
        }

        return $rows;
    }

    /**
     * 'M Y' month label (e.g. "Nov 2026") for the monthly trend buckets —
     * must match the Carbon->format('M Y') labels built in charts().
     * DATE_FORMAT on MySQL; SQLite (tests) gets the strftime equivalent.
     */
    private function monthLabelSql(string $column): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return "(CASE strftime('%m', {$column})
                WHEN '01' THEN 'Jan' WHEN '02' THEN 'Feb' WHEN '03' THEN 'Mar'
                WHEN '04' THEN 'Apr' WHEN '05' THEN 'May' WHEN '06' THEN 'Jun'
                WHEN '07' THEN 'Jul' WHEN '08' THEN 'Aug' WHEN '09' THEN 'Sep'
                WHEN '10' THEN 'Oct' WHEN '11' THEN 'Nov' WHEN '12' THEN 'Dec'
                ELSE '' END || ' ' || strftime('%Y', {$column}))";
        }
        return "DATE_FORMAT({$column}, '%b %Y')";
    }

    private function columnExists(string $table, string $column): bool
    {
        try {
            return DB::getSchemaBuilder()->hasColumn($table, $column);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
