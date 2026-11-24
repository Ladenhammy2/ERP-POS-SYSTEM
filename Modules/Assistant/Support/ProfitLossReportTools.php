<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Profit & Loss Report (POS Reports → P&L tab) — the assistant reads the
 * SAME endpoints the page does: the full statement (summary), the monthly
 * trend chart (charts), the expense-category pie (expense-breakdown), the
 * per-branch comparison and the stock-valuation grid the page embeds.
 *
 * The P&L chain the model must explain correctly:
 *   net_revenue      = Σ(net_base − invoice-discount share) over sale items
 *                      of LIVE sales (COMPLETED/PARTIALLY_/FULLY_RETURNED),
 *                      already net of BOTH discount layers, before tax.
 *   revenue_subtotal = net_revenue + shipping income.
 *   total_cogs       = Σ(qty × unit_cost) of sold items
 *                      + purchase shipping (prorated by received value)
 *                      − purchase returns
 *                      − COGS of returned sale items
 *                      + inventory write-offs (posted SUBTRACT stock
 *                        adjustments valued at batch cost, else product cost)
 *                      − inventory additions (posted ADDs).
 *   gross_profit     = revenue_subtotal − total_cogs
 *   opex             = CASH-BASIS spend: Σ(amount_paid) of PAID /
 *                      PARTIALLY_PAID expenses by category + payroll
 *                      (payslip gross_pay). Unpaid/draft/rejected/cancelled
 *                      expenses contribute nothing.
 *   net_profit       = gross_profit − opex
 *   margins          = profit ÷ revenue_subtotal × 100.
 *   Sales tax is shown as a memo — it is NOT part of profit.
 *
 * Each block filters on its own date column internally (sales→sale_date,
 * returns→return_date, POs→order_date, adjustments→adjustment_date,
 * expenses→expense_date, payroll→pay_date) — the user's date_from/date_to
 * is applied to every one of them. Stock valuation is point-in-time:
 * opening qty = current − movements since date_from (posted opening-stock
 * docs are the baseline when no date_from); closing = current − movements
 * after date_to (current when no date_to).
 */
trait ProfitLossReportTools
{
    private const PROFIT_LOSS_REPORT_TOOLS = [
        'profit_loss_report' => [
            'description' => 'The Profit & Loss statement as the page computes it — EVERY line: the revenue block (gross sales, less sales returns, less discounts, shipping income → net revenue → revenue subtotal), the COGS block (sold-items cost, purchase shipping, purchase returns, returns COGS, inventory write-offs/additions → total COGS), gross profit + margin, every operating-expense line (cash-basis paid spend + payroll → total opex), net profit + margin, the sales-tax memo, and opening/closing stock valuation — PLUS the monthly revenue/COGS/profit trend and the expense-category split. Filter by date range and location. Answers "what was our profit last month", "how is net profit derived", "why is gross margin down".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — applied to every block on its own date column (sale/return/order/adjustment/expense/pay date)'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.profit_loss',
            'handler' => 't_profit_loss_report',
        ],
        'profit_loss_trend' => [
            'description' => 'The P&L trend chart — Net Revenue, COGS, Gross Profit and Net Profit per MONTH (the page plots this monthly only; zero-filled months included). Defaults to the last 12 months when no dates are given. Answers "profit by month", "is gross margin improving", "revenue vs cost trend".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — defaults to 12 months back'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — defaults to today'],
                'group_by' => ['type' => 'string', 'description' => 'monthly (default) — the P&L trend is monthly only'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.profit_loss',
            'handler' => 't_profit_loss_trend',
        ],
        'profit_loss_breakdown' => [
            'description' => 'A P&L breakdown view — dimension: expense | branch. expense = the expense pie: per-category paid spend + a payroll line (amounts, counts, % share, largest first). branch = per-branch P&L columns: net revenue, COGS, gross profit, operating expenses, net profit and net margin for every accessible branch. Answers "where does the money go", "rent vs salaries share", "which branch is most profitable", "compare branches".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'expense | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" — only meaningful for the expense dimension'],
            ],
            'permission' => 'pos_reports.profit_loss',
            'handler' => 't_profit_loss_breakdown',
        ],
        'profit_loss_stock_valuation' => [
            'description' => 'The P&L stock-valuation grid — per-product opening/closing quantities and values at cost (purchase) and at selling price, plus the four totals. Opening qty = current stock minus movements since date_from (posted opening-stock docs are the baseline when no date_from); closing = current minus movements after date_to. Searchable, sortable, paginated. Answers "what is my inventory worth", "opening vs closing stock value".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — opening-stock cutoff'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — closing-stock cutoff'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Product name or SKU fragment'],
                'sort' => ['type' => 'string', 'description' => 'product_name | sku | opening_qty | closing_qty | cost_price | selling_price | opening_value_purchase | opening_value_sales | closing_value_purchase | closing_value_sales'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default asc by product name)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.profit_loss',
            'handler' => 't_profit_loss_stock_valuation',
        ],
    ];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_profit_loss_report(array $a): array
    {
        [$params, $err] = $this->profitLossParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\ProfitLossReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/profit-loss-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        // Mirror the statement block-for-block so the model can quote the
        // exact derivation of every subtotal.
        $lines = [];
        foreach ($s['revenue'] as $r) {
            $lines[] = ['line' => $r['label'], 'amount' => number_format((float) $r['value'], 2)];
        }
        $lines[] = ['line' => 'NET REVENUE (after returns & discounts, before tax)', 'amount' => number_format((float) $s['net_revenue'], 2)];
        $lines[] = ['line' => 'REVENUE SUBTOTAL (net revenue + shipping income)', 'amount' => number_format((float) $s['revenue_subtotal'], 2)];
        foreach ($s['cogs'] as $r) {
            $lines[] = ['line' => $r['label'], 'amount' => number_format((float) $r['value'], 2)];
        }
        $lines[] = ['line' => 'TOTAL COGS', 'amount' => number_format((float) $s['total_cogs'], 2)];
        $lines[] = ['line' => 'GROSS PROFIT', 'amount' => number_format((float) $s['gross_profit'], 2)];
        $lines[] = ['line' => 'Gross Profit Margin', 'amount' => $s['gross_profit_margin'] . '%'];
        foreach ($s['operating_expenses'] as $r) {
            $lines[] = ['line' => 'Expense: ' . $r['label'], 'amount' => number_format((float) $r['value'], 2)];
        }
        $lines[] = ['line' => 'TOTAL OPERATING EXPENSES', 'amount' => number_format((float) $s['total_operating_expenses'], 2)];
        $lines[] = ['line' => 'NET PROFIT', 'amount' => number_format((float) $s['net_profit'], 2)];
        $lines[] = ['line' => 'Net Profit Margin', 'amount' => $s['net_profit_margin'] . '%'];
        $lines[] = ['line' => 'Sales tax collected (memo — not part of profit)', 'amount' => number_format((float) $s['sales_tax'], 2)];
        $lines[] = ['line' => 'Live sales counted', 'amount' => $s['sales_count']];
        $lines[] = ['line' => 'Opening stock — at cost', 'amount' => number_format((float) $s['opening_stock_purchase'], 2)];
        $lines[] = ['line' => 'Opening stock — at selling price', 'amount' => number_format((float) $s['opening_stock_sales'], 2)];
        $lines[] = ['line' => 'Closing stock — at cost', 'amount' => number_format((float) $s['closing_stock_purchase'], 2)];
        $lines[] = ['line' => 'Closing stock — at selling price', 'amount' => number_format((float) $s['closing_stock_sales'], 2)];

        $out = [
            'summary' => "{$s['sales_count']} live sale(s): revenue subtotal " . number_format((float) $s['revenue_subtotal'], 2)
                . ' (net revenue ' . number_format((float) $s['net_revenue'], 2) . ' + shipping)'
                . ' − COGS ' . number_format((float) $s['total_cogs'], 2)
                . ' = gross profit ' . number_format((float) $s['gross_profit'], 2) . " ({$s['gross_profit_margin']}%)"
                . ' − opex ' . number_format((float) $s['total_operating_expenses'], 2)
                . ' = NET PROFIT ' . number_format((float) $s['net_profit'], 2) . " ({$s['net_profit_margin']}%).",
            'table' => self::tbl([$this->col('line', 'P&L line'), $this->col('amount', 'Amount')], $lines),
            'data' => $this->posTranslateDeep($s),
        ];

        // Monthly trend chart (revenue vs COGS vs gross vs net).
        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/profit-loss-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            $trendRows = $this->plTrendRows($c['labels'] ?? [], $c['series'] ?? []);
            if ($trendRows) {
                $out['table_trend'] = self::tbl(
                    [$this->col('period', 'Month'), $this->col('net_revenue', 'Net Revenue', 'currency'),
                        $this->col('cogs', 'COGS', 'currency'), $this->col('gross_profit', 'Gross Profit', 'currency'),
                        $this->col('net_profit', 'Net Profit', 'currency')],
                    $trendRows
                );
                $out['data']['monthly_series'] = $c['series'];
            }
        }

        // The expense pie the page draws comes from expense-breakdown.
        $expRes = $this->callSalesEndpoint(fn () => $ctrl->expenseBreakdown(Request::create('/api/profit-loss-reports/expense-breakdown', 'GET', $params)));
        if (! is_array($expRes)) {
            $e = $expRes->getData(true)['data'];
            $rows = collect($e['rows'] ?? [])->map(fn ($r) => [
                'slice' => $r['category'], 'value' => (float) $r['amount'],
                'count' => (int) $r['count'],
            ])->all();
            if ($rows) {
                $out['table_expense_breakdown'] = self::tbl(
                    [$this->col('slice', 'Expense category'), $this->col('value', 'Paid', 'currency'), $this->col('count', 'Expenses', 'number')],
                    $rows
                );
            }
        }

        return $out;
    }

    private function t_profit_loss_trend(array $a): array
    {
        [$params, $err] = $this->profitLossParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['monthly', 'month'], true)) {
            return ['summary' => "The P&L trend is monthly only — group_by accepts 'monthly' (or leave it off)."];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProfitLossReportController::class)
            ->charts(Request::create('/api/profit-loss-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        $rows = $this->plTrendRows($c['labels'] ?? [], $c['series'] ?? []);
        $nonZero = collect($rows)->filter(fn ($r) => $r['net_revenue'] || $r['cogs'] || $r['gross_profit'] || $r['net_profit'])->count();
        return [
            'summary' => 'Monthly P&L trend — ' . count($rows) . ' month(s), ' . $nonZero . ' with activity.',
            'table' => self::tbl(
                [$this->col('period', 'Month'), $this->col('net_revenue', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('gross_profit', 'Gross Profit', 'currency'),
                    $this->col('net_profit', 'Net Profit', 'currency')],
                $rows
            ),
            'data' => ['series' => $c['series'] ?? [], 'labels' => $c['labels'] ?? []],
        ];
    }

    private function t_profit_loss_breakdown(array $a): array
    {
        [$params, $err] = $this->profitLossParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $dim = match ($dim) {
            'expenses', 'expense_category', 'expense_categories', 'category', 'categories' => 'expense',
            'branches', 'location', 'locations' => 'branch',
            default => $dim,
        };
        $map = [
            'expense' => ['expense-breakdown', 'expenseBreakdown'],
            'branch' => ['branch-comparison', 'branchComparison'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProfitLossReportController::class)
            ->{$method}(Request::create("/api/profit-loss-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true)['data'] ?? [];

        if ($dim === 'expense') {
            $rows = collect($body['rows'] ?? []);
            $total = (float) ($body['total'] ?? 0);
            $tableRows = $rows->map(fn ($r) => [
                'category' => $r['category'], 'amount' => (float) $r['amount'],
                'count' => (int) $r['count'], 'type' => $this->posLabel($r['type']),
                'share' => $total > 0 ? round((float) $r['amount'] / $total * 100, 1) . '%' : '0%',
            ])->all();
            return [
                'summary' => 'Expense breakdown (cash-basis paid spend) — ' . count($tableRows)
                    . ' bucket(s), total ' . number_format($total, 2) . '.',
                'table' => self::tbl(
                    [$this->col('category', 'Category'), $this->col('amount', 'Paid', 'currency'),
                        $this->col('count', 'Expenses', 'number'), $this->col('share', 'Share'),
                        $this->col('type', 'Type')],
                    $tableRows
                ),
                'data' => $body,
            ];
        }

        $rows = collect($body['rows'] ?? []);
        $tableRows = $rows->map(fn ($r) => [
            'branch' => $r['branch'], 'net_revenue' => (float) $r['net_revenue'],
            'cogs' => (float) $r['cogs'], 'gross_profit' => (float) $r['gross_profit'],
            'opex' => (float) $r['operating_expenses'], 'net_profit' => (float) $r['net_profit'],
            'margin' => $r['margin'] . '%',
        ])->all();
        return [
            'summary' => 'Branch comparison — ' . count($tableRows) . ' branch(es).',
            'table' => self::tbl(
                [$this->col('branch', 'Branch'), $this->col('net_revenue', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('gross_profit', 'Gross Profit', 'currency'),
                    $this->col('opex', 'OpEx', 'currency'), $this->col('net_profit', 'Net Profit', 'currency'),
                    $this->col('margin', 'Net Margin', 'percent')],
                $tableRows
            ),
            'data' => $body,
        ];
    }

    private function t_profit_loss_stock_valuation(array $a): array
    {
        [$params, $err] = $this->profitLossParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProfitLossReportController::class)
            ->stockValuation(Request::create('/api/profit-loss-reports/stock-valuation', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $totals = $page['totals'] ?? [];
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'open_qty' => (float) $r['opening_qty'], 'close_qty' => (float) $r['closing_qty'],
            'cost' => (float) $r['cost_price'], 'sell' => (float) $r['selling_price'],
            'open_cost' => (float) $r['opening_value_purchase'], 'open_sell' => (float) $r['opening_value_sales'],
            'close_cost' => (float) $r['closing_value_purchase'], 'close_sell' => (float) $r['closing_value_sales'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' product(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1)
                . '. Totals: opening at cost ' . number_format((float) ($totals['opening_purchase'] ?? 0), 2)
                . ' / at selling ' . number_format((float) ($totals['opening_sales'] ?? 0), 2)
                . ' — closing at cost ' . number_format((float) ($totals['closing_purchase'] ?? 0), 2)
                . ' / at selling ' . number_format((float) ($totals['closing_sales'] ?? 0), 2) . '.',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('open_qty', 'Opening Qty', 'number'), $this->col('close_qty', 'Closing Qty', 'number'),
                    $this->col('cost', 'Cost Price', 'currency'), $this->col('sell', 'Selling Price', 'currency'),
                    $this->col('open_cost', 'Opening (Cost)', 'currency'), $this->col('open_sell', 'Opening (Selling)', 'currency'),
                    $this->col('close_cost', 'Closing (Cost)', 'currency'), $this->col('close_sell', 'Closing (Selling)', 'currency')],
                $rows->all()
            ),
            'data' => ['totals' => $totals, 'total' => $page['total'] ?? 0, 'current_page' => $page['current_page'] ?? 1],
        ];
    }

    // =====================================================================
    // Filter mapping — mirrors the controller's date + branch filters
    // (the date range lands on each block's own date column internally).
    // =====================================================================

    private function profitLossParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }

    /** Pivot charts() labels + named series into one row per month. */
    private function plTrendRows(array $labels, array $series): array
    {
        $byName = collect($series)->keyBy('name');
        return collect($labels)->map(fn ($label, $i) => [
            'period' => $label,
            'net_revenue' => (float) ($byName->get('Net Revenue')['data'][$i] ?? 0),
            'cogs' => (float) ($byName->get('COGS')['data'][$i] ?? 0),
            'gross_profit' => (float) ($byName->get('Gross Profit')['data'][$i] ?? 0),
            'net_profit' => (float) ($byName->get('Net Profit')['data'][$i] ?? 0),
        ])->all();
    }
}
