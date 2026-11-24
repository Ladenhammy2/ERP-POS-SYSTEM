<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Sales Report (POS Reports → Sales tab) — the assistant reads the SAME
 * endpoints the page does, so every KPI card, line chart, pie chart and
 * breakdown table it quotes is the live filtered truth: summary (KPIs +
 * profit block + returns + status counts), charts (revenue/collected/COGS/
 * profit trend, status & payment-status pies, top-5 customers/products),
 * the seven by-* breakdown tabs, and the invoice-level Details grid.
 *
 * Formulas the model can quote back to the user (mirroring the page):
 *   gross_revenue = Σ(qty × unit_price) over sale items
 *   net_revenue   = Σ(net_base − invoice-discount share) — after BOTH
 *                   discount layers, before tax
 *   cogs          = Σ(qty × unit_cost)
 *   gross_profit  = net_revenue − cogs   margin = profit ÷ net × 100
 *   total_discount = Σ(line discounts + invoice discount)
 * All net of COMPLETED sales returns (returned qty, gross/net revenue,
 * cogs and released discount share are subtracted back out).
 * Default scope = LIVE sales (COMPLETED/PARTIALLY/FULLY_RETURNED) —
 * drafts/cancelled need an explicit status filter.
 */
trait SalesReportTools
{
    private const SALES_REPORT_TOOLS = [
        'sales_report' => [
            'description' => 'The Sales Report page top half — EVERY KPI card (invoice count, total revenue, collected, outstanding, discounts, tax, shipping, average sale) PLUS the profit block (gross revenue, line+invoice discounts, net revenue, COGS, gross profit, margin %) PLUS returns impact, the status and payment-status pie counts, and the top-5 customers/products chart bars. Filter by date range, status, payment status, payment method, customer, sales person, location, category, brand. Answers "sales this month", "what was our gross profit", "top customers", "how much is still owed".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'completed | partially_returned | fully_returned | draft | cancelled — default is all LIVE sales (completed + returned)'],
                'payment_status' => ['type' => 'string', 'description' => 'paid | partial | unpaid'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | card | bank_transfer | mobile_money | cheque | store_credit — sales that have a payment with this method'],
                'customer' => ['type' => 'string', 'description' => 'Customer name, CU-… code or phone'],
                'sales_person' => ['type' => 'string', 'description' => 'Employee name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
            ],
            'permission' => 'pos_reports.sales',
            'handler' => 't_sales_report',
        ],
        'sales_report_trend' => [
            'description' => 'The Sales Report line chart — four series (Revenue, Collected, COGS, Gross Profit) bucketed daily, weekly, monthly or yearly across a date range (defaults to the current full year). Every period on the axis is present — quiet periods show 0, not a gap. Answers "revenue by month this year", "profit trend per week", "daily collections".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — defaults to Jan 1 this year'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — defaults to Dec 31 this year'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'status' => ['type' => 'string'], 'payment_status' => ['type' => 'string'],
                'payment_method' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'],
                'location' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.sales',
            'handler' => 't_sales_report_trend',
        ],
        'sales_report_breakdown' => [
            'description' => 'A Sales Report breakdown tab — dimension: customer | sales_person | branch | payment_method | product | category | brand. Each row carries sale/item count, quantity, gross sales, discounts, net revenue, COGS, gross profit, margin %, paid and outstanding as the dimension provides (customer rows net out returns; branch/product/category/brand rows carry full profitability; payment-method rows count payment records). Answers "revenue per branch", "which category earns most", "cash vs card share", "who sold what".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'customer | sales_person | branch | payment_method | product | category | brand'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'payment_status' => ['type' => 'string'],
                'payment_method' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'],
                'location' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.sales',
            'handler' => 't_sales_report_breakdown',
        ],
        'sales_report_details' => [
            'description' => 'The Sales Report Details grid — the invoice-level listing: invoice number, date, customer (Walk-in when anonymous), sales person, branch, status, payment status, total discount, grand total, paid, balance. Sortable, paginated, same filters as the rest of the page. Answers "show me the invoices behind that total", "list unpaid sales last week".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'payment_status' => ['type' => 'string'],
                'payment_method' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'],
                'location' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'invoice_no | sale_date | status | payment_status | grand_total | amount_paid | balance_due | created_at'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.sales',
            'handler' => 't_sales_report_details',
        ],
    ];

    private const SALE_STATUSES = ['COMPLETED', 'PARTIALLY_RETURNED', 'FULLY_RETURNED', 'DRAFT', 'CANCELLED'];
    private const SALE_PAYMENT_STATUSES = ['PAID', 'PARTIAL', 'UNPAID'];
    private const SALE_PAYMENT_METHODS = ['CASH', 'CARD', 'BANK_TRANSFER', 'MOBILE_MONEY', 'CHEQUE', 'CASH_UNLINKED', 'STORE_CREDIT'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_sales_report(array $a): array
    {
        [$params, $err] = $this->salesReportParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\SaleReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/sales-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_sales']} sale(s): revenue " . number_format($s['total_revenue'], 2)
                . ', collected ' . number_format($s['total_collected'], 2)
                . ', outstanding ' . number_format($s['total_outstanding'], 2)
                . ', avg sale ' . number_format($s['avg_sale_value'], 2)
                . ' — net revenue ' . number_format($s['net_revenue'], 2)
                . ', COGS ' . number_format($s['cogs'], 2)
                . ' → gross profit ' . number_format($s['gross_profit'], 2)
                . " (margin {$s['gross_profit_margin']}%)"
                . ($s['sales_returns_count'] ? "; {$s['sales_returns_count']} return line(s) netted out (" . number_format($s['sales_returns_net'], 2) . ' net)' : '')
                . '.',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total Sales (invoices)', 'value' => $s['total_sales']],
                ['kpi' => 'Total Revenue', 'value' => number_format($s['total_revenue'], 2)],
                ['kpi' => 'Total Collected', 'value' => number_format($s['total_collected'], 2)],
                ['kpi' => 'Total Outstanding', 'value' => number_format($s['total_outstanding'], 2)],
                ['kpi' => 'Total Discount', 'value' => number_format($s['total_discount'], 2)],
                ['kpi' => 'Total Tax', 'value' => number_format($s['total_tax'], 2)],
                ['kpi' => 'Total Shipping', 'value' => number_format($s['total_shipping'], 2)],
                ['kpi' => 'Average Sale Value', 'value' => number_format($s['avg_sale_value'], 2)],
                ['kpi' => 'Gross Revenue (items)', 'value' => number_format($s['gross_revenue'], 2)],
                ['kpi' => 'Line Discounts', 'value' => number_format($s['line_discounts'], 2)],
                ['kpi' => 'Invoice Discounts', 'value' => number_format($s['invoice_discounts'], 2)],
                ['kpi' => 'Net Revenue', 'value' => number_format($s['net_revenue'], 2)],
                ['kpi' => 'COGS', 'value' => number_format($s['cogs'], 2)],
                ['kpi' => 'Gross Profit', 'value' => number_format($s['gross_profit'], 2)],
                ['kpi' => 'Gross Profit Margin', 'value' => $s['gross_profit_margin'] . '%'],
                ['kpi' => 'Returns — count / gross / net / cogs', 'value' => "{$s['sales_returns_count']} / " . number_format($s['sales_returns_gross'], 2) . ' / ' . number_format($s['sales_returns_net'], 2) . ' / ' . number_format($s['sales_returns_cogs'], 2)],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        // Pies + top-5 bars from the charts endpoint.
        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/sales-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach (['status_distribution' => 'By status', 'payment_status_distribution' => 'By payment status', 'top_customers' => 'Top 5 customers', 'top_products' => 'Top 5 products (by qty)'] as $key => $label) {
                $isDist = str_contains($key, 'distribution');
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $isDist ? $this->posLabel($r['label']) : $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', str_contains($key, 'top_customers') ? 'Revenue' : (str_contains($key, 'top_products') ? 'Qty sold' : 'Count'), str_contains($key, 'distribution') ? 'number' : (str_contains($key, 'top_products') ? 'number' : 'currency'))],
                        $rows
                    );
                }
            }
        }
        return $out;
    }

    private function t_sales_report_trend(array $a): array
    {
        [$params, $err] = $this->salesReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleReportController::class)
            ->charts(Request::create('/api/sales-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        // Pivot the 4 series into one row per period.
        $periods = collect($trend)->first()['data'] ?? [];
        $rows = collect($periods)->map(function ($point, $i) use ($trend) {
            return [
                'period' => $point['label'],
                'revenue' => (float) ($trend[0]['data'][$i]['value'] ?? 0),
                'collected' => (float) ($trend[1]['data'][$i]['value'] ?? 0),
                'cogs' => (float) ($trend[2]['data'][$i]['value'] ?? 0),
                'profit' => (float) ($trend[3]['data'][$i]['value'] ?? 0),
            ];
        })->all();
        $nonZero = collect($rows)->filter(fn ($r) => $r['revenue'] || $r['collected'] || $r['cogs'] || $r['profit'])->count();
        return [
            'summary' => ucfirst($groupBy) . " trend — " . count($rows) . ' period(s), ' . $nonZero . ' with activity.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('collected', 'Collected', 'currency'), $this->col('cogs', 'COGS', 'currency'),
                    $this->col('profit', 'Gross Profit', 'currency')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_sales_report_breakdown(array $a): array
    {
        [$params, $err] = $this->salesReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'customer' => ['by-customer', 'byCustomer'],
            'sales_person' => ['by-sales-person', 'bySalesPerson'],
            'branch' => ['by-branch', 'byBranch'],
            'payment_method' => ['by-payment-method', 'byPaymentMethod'],
            'product' => ['by-product', 'byProduct'],
            'category' => ['by-category', 'byCategory'],
            'brand' => ['by-brand', 'byBrand'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleReportController::class)
            ->{$method}(Request::create("/api/sales-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'customer' => [
                [$this->col('name', 'Customer'), $this->col('code', 'Code'), $this->col('sales', 'Sales', 'number'),
                    $this->col('revenue', 'Revenue (net of returns)', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency'), $this->col('returns', 'Returns', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['customer_name'], 'code' => $r['customer_code'], 'sales' => $r['sale_count'],
                    'revenue' => $r['total_revenue'], 'paid' => $r['total_paid'], 'outstanding' => $r['outstanding'], 'returns' => $r['returns_total']])->all(),
            ],
            'sales_person' => [
                [$this->col('name', 'Sales Person'), $this->col('sales', 'Sales', 'number'),
                    $this->col('revenue', 'Revenue', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['sales_person_name'], 'sales' => $r['sale_count'],
                    'revenue' => $r['total_revenue'], 'paid' => $r['total_paid'], 'outstanding' => $r['outstanding']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('sales', 'Sales', 'number'),
                    $this->col('revenue', 'Revenue', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency'), $this->col('cogs', 'COGS', 'currency'),
                    $this->col('profit', 'Gross Profit', 'currency'), $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'sales' => $r['sale_count'],
                    'revenue' => $r['total_revenue'], 'paid' => $r['total_paid'], 'outstanding' => $r['outstanding'],
                    'cogs' => $r['cogs'] ?? 0, 'profit' => $r['gross_profit'] ?? 0, 'margin' => ($r['margin'] ?? 0) . '%'])->all(),
            ],
            'payment_method' => [
                [$this->col('method', 'Payment Method'), $this->col('count', 'Payments', 'number'),
                    $this->col('amount', 'Amount Collected', 'currency')],
                $rows->map(fn ($r) => ['method' => $this->posLabel($r['payment_method_label']), 'count' => $r['payment_count'], 'amount' => $r['total_amount']])->all(),
            ],
            'product' => [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('qty', 'Qty', 'number'), $this->col('avg_price', 'Avg Price', 'currency'),
                    $this->col('gross', 'Gross Sales', 'currency'), $this->col('discounts', 'Discounts', 'currency'),
                    $this->col('net', 'Net Revenue', 'currency'), $this->col('cogs', 'COGS', 'currency'),
                    $this->col('profit', 'Profit', 'currency'), $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'category' => $r['category'],
                    'qty' => $r['total_qty'], 'avg_price' => $r['avg_sell_price'], 'gross' => $r['gross_sales'],
                    'discounts' => $r['discounts'], 'net' => $r['net_revenue'], 'cogs' => $r['cogs'],
                    'profit' => $r['gross_profit'], 'margin' => $r['margin'] . '%'])->all(),
            ],
            'category' => [
                [$this->col('name', 'Category'), $this->col('products', 'Products', 'number'),
                    $this->col('qty', 'Qty', 'number'), $this->col('gross', 'Gross', 'currency'),
                    $this->col('discounts', 'Discounts', 'currency'), $this->col('net', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Profit', 'currency'), $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['name' => $r['category_name'], 'products' => $r['product_count'],
                    'qty' => $r['total_qty'], 'gross' => $r['gross_sales'], 'discounts' => $r['discounts'],
                    'net' => $r['net_revenue'], 'cogs' => $r['cogs'], 'profit' => $r['gross_profit'], 'margin' => $r['margin'] . '%'])->all(),
            ],
            'brand' => [
                [$this->col('name', 'Brand'), $this->col('products', 'Products', 'number'),
                    $this->col('qty', 'Qty', 'number'), $this->col('gross', 'Gross', 'currency'),
                    $this->col('discounts', 'Discounts', 'currency'), $this->col('net', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Profit', 'currency'), $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['name' => $r['brand_name'], 'products' => $r['product_count'],
                    'qty' => $r['total_qty'], 'gross' => $r['gross_sales'], 'discounts' => $r['discounts'],
                    'net' => $r['net_revenue'], 'cogs' => $r['cogs'], 'profit' => $r['gross_profit'], 'margin' => $r['margin'] . '%'])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_sales_report_details(array $a): array
    {
        [$params, $err] = $this->salesReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleReportController::class)
            ->details(Request::create('/api/sales-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($s) => [
            'invoice' => $s['invoice_no'], 'date' => $s['sale_date'],
            'customer' => $s['customer']['name'] ?? 'Walk-in Customer',
            'person' => $s['sales_person']['name'] ?? '—',
            'branch' => $s['branch']['name'] ?? 'Head Office',
            'status' => $this->posLabel($s['status']), 'pay' => $this->posLabel($s['payment_status']),
            'discount' => (float) ($s['total_discount'] ?? 0),
            'total' => (float) $s['grand_total'], 'paid' => (float) $s['amount_paid'], 'due' => (float) $s['balance_due'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' invoice(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('invoice', 'Invoice'), $this->col('date', 'Date', 'date'), $this->col('customer', 'Customer'),
                    $this->col('person', 'Sales Person'), $this->col('branch', 'Branch'), $this->col('status', 'Status'),
                    $this->col('pay', 'Payment'), $this->col('discount', 'Discount', 'currency'),
                    $this->col('total', 'Total', 'currency'), $this->col('paid', 'Paid', 'currency'), $this->col('due', 'Balance', 'currency')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function salesReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $status = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['status'])));
            if (! in_array($status, self::SALE_STATUSES, true)) {
                return [null, ['summary' => 'Sale status is one of: ' . $this->posLabelList(self::SALE_STATUSES) . ' — or leave it off for live sales only.']];
            }
            $params['status'] = $status;
        }
        if (! empty($a['payment_status'])) {
            $ps = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['payment_status'])));
            if ($ps === 'PARTIALLY_PAID') {
                $ps = 'PARTIAL';
            }
            if (! in_array($ps, self::SALE_PAYMENT_STATUSES, true)) {
                return [null, ['summary' => 'Payment status is paid, partially paid or unpaid.']];
            }
            $params['payment_status'] = $ps;
        }
        if (! empty($a['payment_method'])) {
            $pm = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['payment_method'])));
            if ($pm === 'MOBILE') {
                $pm = 'MOBILE_MONEY';
            }
            if ($pm === 'BANK') {
                $pm = 'BANK_TRANSFER';
            }
            if (! in_array($pm, self::SALE_PAYMENT_METHODS, true)) {
                return [null, ['summary' => 'Payment method is one of: ' . $this->posLabelList(self::SALE_PAYMENT_METHODS) . '.']];
            }
            $params['payment_method'] = $pm;
        }
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomerOrError(['customer' => $a['customer']]);
            if (is_array($c)) {
                return [null, $c];
            }
            $params['customer_id'] = $c->id;
        }
        if (! empty($a['sales_person'])) {
            $sp = $this->resolveSalesPerson(trim((string) $a['sales_person']));
            if ($sp instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several staff match '{$a['sales_person']}': " . $sp->pluck('name')->implode(', ') . ' — which one?']];
            }
            if (! $sp) {
                return [null, ['summary' => "No staff member matching '{$a['sales_person']}'."]];
            }
            $params['sales_person_id'] = $sp->id;
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        if (! empty($a['category'])) {
            $cat = \App\Models\POSbot\ProductCategory::query()->where('name', 'like', '%' . trim((string) $a['category']) . '%')->orderBy('name')->limit(2)->get();
            if ($cat->isEmpty()) {
                return [null, ['summary' => "No product category matching '{$a['category']}'."]];
            }
            if ($cat->count() > 1) {
                return [null, ['summary' => "Several categories match '{$a['category']}': " . $cat->pluck('name')->implode(', ') . ' — which one?']];
            }
            $params['category_id'] = $cat->first()->id;
        }
        if (! empty($a['brand'])) {
            $br = \App\Models\POSbot\ProductBrand::query()->where('name', 'like', '%' . trim((string) $a['brand']) . '%')->orderBy('name')->limit(2)->get();
            if ($br->isEmpty()) {
                return [null, ['summary' => "No product brand matching '{$a['brand']}'."]];
            }
            if ($br->count() > 1) {
                return [null, ['summary' => "Several brands match '{$a['brand']}': " . $br->pluck('name')->implode(', ') . ' — which one?']];
            }
            $params['brand_id'] = $br->first()->id;
        }
        return [$params, null];
    }
}
