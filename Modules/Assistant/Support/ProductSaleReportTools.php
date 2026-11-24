<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Product Sales Report (POS Reports → Product Sale tab) — the assistant
 * reads the SAME endpoints the page does: KPI cards (qty sold, products
 * sold, line items, orders, gross sales, discounts, net revenue, tax,
 * COGS, gross profit, margin %, avg selling price, avg order value), the
 * charts (category pie, brand pie, top-10 product bars by
 * revenue/quantity/profit, and the revenue/profit/qty trend), the four
 * breakdown tabs (product, category, brand, branch) and the line-item
 * Details grid.
 *
 * Semantics the model must explain correctly:
 *   - ITEM-LEVEL report — every figure comes from sale_items joined to
 *     their sale, so an invoice with 3 lines counts once in "orders"
 *     but three times in "line items".
 *   - NET REVENUE subtracts BOTH the line discount AND the item's
 *     allocated share of the invoice-level discount
 *     (net_base − share; share = net_base × invoice_discount_amount /
 *     net_subtotal). "Discounts" = line discounts + invoice-discount
 *     shares.
 *   - GROSS PROFIT = net revenue − COGS (qty × unit_cost captured at
 *     sale time); MARGIN = profit ÷ net revenue — returns are NOT
 *     netted out here (a returned sale's lines still count; the Sales
 *     Report nets returns, this page reports what was sold).
 *   - SALE-DATE timing — filters and trend bucket on sale_date (when
 *     the sale happened), not payment_date like the Sales Payments tab.
 *   - Live statuses only by default (COMPLETED + the two returned
 *     states); pass status for a single state incl. DRAFT/CANCELLED.
 */
trait ProductSaleReportTools
{
    private const PRODUCT_SALE_REPORT_TOOLS = [
        'product_sale_report' => [
            'description' => 'The Product Sales Report top half — EVERY KPI card (qty sold, products sold, line items, orders, gross sales, discounts, net revenue, tax, COGS, gross profit, margin %, avg selling price, avg order value) PLUS the category and brand revenue pies, the top-10 product bars (by revenue, by quantity, by profit) and the revenue/profit/qty trend. Filter by sale-date range, status, price type, product, category, brand, customer, sales person, location. Answers "what did we sell this month", "which products earn most", "best-selling category", "profit on product X".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters SALE date (when it was sold), not payment date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'completed | partially_returned | fully_returned | draft | cancelled — default is all LIVE sales (completed + returned)'],
                'price_type' => ['type' => 'string', 'description' => 'retail | wholesale'],
                'product' => ['type' => 'string', 'description' => 'Product name, SKU or barcode'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'customer' => ['type' => 'string', 'description' => 'Customer name, CU-… code or phone'],
                'sales_person' => ['type' => 'string', 'description' => 'Staff name — the seller on the invoice'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.product_sale',
            'handler' => 't_product_sale_report',
        ],
        'product_sale_report_trend' => [
            'description' => 'The Product Sales trend chart — net revenue, gross profit and qty sold per period bucketed daily, weekly, monthly or yearly (defaults to the current full year, zero-filled periods). Answers "revenue by month", "units sold per day last week", "profit trend this year".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'status' => ['type' => 'string'], 'price_type' => ['type' => 'string'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product_sale',
            'handler' => 't_product_sale_report_trend',
        ],
        'product_sale_report_breakdown' => [
            'description' => 'A Product Sales Report breakdown tab — dimension: product | category | brand | branch. Product rows carry qty, order count, avg sell price, gross sales, discounts, net revenue, COGS, gross profit, margin % and last-sold date; category/brand rows list each sold product inside its category/brand with qty, revenue, profit and margin; branch rows carry qty, net revenue, COGS and gross profit. Answers "top products by revenue", "which category earns most", "sales per branch", "margin on brand X".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'product | category | brand | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'price_type' => ['type' => 'string'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product_sale',
            'handler' => 't_product_sale_report_breakdown',
        ],
        'product_sale_report_details' => [
            'description' => 'The Product Sales Details grid — every sold line item: invoice number, sale date, customer, branch, product, SKU, category, qty, unit price, line discount, INVOICE DISCOUNT SHARE, tax, line total, unit cost, COGS, gross profit and margin %. Sortable, paginated, searchable (invoice/product/SKU/category/branch/customer), same filters. Answers "show the lines behind that total", "which invoices sold product X", "lines for customer Y".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'price_type' => ['type' => 'string'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'search' => ['type' => 'string', 'description' => 'Matches invoice #, product name/SKU, category, branch or customer'],
                'sort' => ['type' => 'string', 'description' => 'invoice_no | sale_date | product_name | category | branch | customer | quantity | unit_price | discount_amount | line_total | gross_profit | margin'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.product_sale',
            'handler' => 't_product_sale_report_details',
        ],
    ];

    private const PS_SALE_STATUSES = ['COMPLETED', 'PARTIALLY_RETURNED', 'FULLY_RETURNED', 'DRAFT', 'CANCELLED'];
    private const PS_PRICE_TYPES = ['retail', 'wholesale'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_product_sale_report(array $a): array
    {
        [$params, $err] = $this->productSaleParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\ProductSaleReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/product-sale-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_orders']} order(s), {$s['total_line_items']} line(s), "
                . number_format($s['total_qty_sold'], 2) . ' unit(s) across ' . $s['total_products_sold'] . ' product(s): '
                . 'net revenue ' . number_format($s['net_revenue'], 2)
                . ' (gross ' . number_format($s['gross_sales'], 2) . ', discounts ' . number_format($s['total_discounts'], 2) . ')'
                . ', COGS ' . number_format($s['cogs'], 2)
                . ' → gross profit ' . number_format($s['gross_profit'], 2)
                . " (margin {$s['margin']}%, avg order " . number_format($s['avg_order_value'], 2) . ').',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Qty Sold', 'value' => number_format($s['total_qty_sold'], 2)],
                ['kpi' => 'Products Sold', 'value' => $s['total_products_sold']],
                ['kpi' => 'Line Items', 'value' => $s['total_line_items']],
                ['kpi' => 'Orders', 'value' => $s['total_orders']],
                ['kpi' => 'Gross Sales', 'value' => number_format($s['gross_sales'], 2)],
                ['kpi' => 'Total Discounts (line + invoice share)', 'value' => number_format($s['total_discounts'], 2)],
                ['kpi' => 'Net Revenue', 'value' => number_format($s['net_revenue'], 2)],
                ['kpi' => 'Total Tax', 'value' => number_format($s['total_tax'], 2)],
                ['kpi' => 'COGS', 'value' => number_format($s['cogs'], 2)],
                ['kpi' => 'Gross Profit', 'value' => number_format($s['gross_profit'], 2)],
                ['kpi' => 'Margin', 'value' => $s['margin'] . '%'],
                ['kpi' => 'Avg Selling Price', 'value' => number_format($s['avg_selling_price'], 4)],
                ['kpi' => 'Avg Order Value', 'value' => number_format($s['avg_order_value'], 2)],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/product-sale-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'category_distribution' => ['By category', 'Net Revenue', 'currency'],
                'brand_distribution' => ['By brand', 'Net Revenue', 'currency'],
                'top_by_revenue' => ['Top products by revenue', 'Net Revenue', 'currency'],
                'top_by_quantity' => ['Top products by qty', 'Qty Sold', 'number'],
                'top_by_profit' => ['Top products by profit', 'Gross Profit', 'currency'],
            ] as $key => [$label, $valueLabel, $type]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, $type)],
                        $rows
                    );
                }
            }
            // The trend rides along too — pivot the three series to one row per period.
            $trend = $c['trend'] ?? [];
            $periods = collect($trend)->first()['data'] ?? [];
            $trendRows = collect($periods)->map(fn ($p, $i) => [
                'period' => $p['label'],
                'revenue' => (float) ($trend[0]['data'][$i]['value'] ?? 0),
                'profit' => (float) ($trend[1]['data'][$i]['value'] ?? 0),
                'qty' => (float) ($trend[2]['data'][$i]['value'] ?? 0),
            ])->all();
            if ($trendRows) {
                $out['table_trend'] = self::tbl(
                    [$this->col('period', 'Period'), $this->col('revenue', 'Net Revenue', 'currency'),
                        $this->col('profit', 'Gross Profit', 'currency'), $this->col('qty', 'Qty Sold', 'number')],
                    $trendRows
                );
            }
        }
        return $out;
    }

    private function t_product_sale_report_trend(array $a): array
    {
        [$params, $err] = $this->productSaleParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductSaleReportController::class)
            ->charts(Request::create('/api/product-sale-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        // Pivot the 3 series (Revenue / Gross Profit / Qty Sold) into one row per period.
        $periods = collect($trend)->first()['data'] ?? [];
        $rows = collect($periods)->map(fn ($p, $i) => [
            'period' => $p['label'],
            'revenue' => (float) ($trend[0]['data'][$i]['value'] ?? 0),
            'profit' => (float) ($trend[1]['data'][$i]['value'] ?? 0),
            'qty' => (float) ($trend[2]['data'][$i]['value'] ?? 0),
        ])->all();
        $nonZero = collect($rows)->filter(fn ($r) => $r['revenue'] || $r['profit'] || $r['qty'])->count();
        return [
            'summary' => ucfirst($groupBy) . ' product-sales trend — ' . count($rows) . ' period(s), ' . $nonZero . ' with sales.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('revenue', 'Net Revenue', 'currency'),
                    $this->col('profit', 'Gross Profit', 'currency'), $this->col('qty', 'Qty Sold', 'number')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_product_sale_report_breakdown(array $a): array
    {
        [$params, $err] = $this->productSaleParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'product' => ['by-product', 'byProduct'],
            'category' => ['by-category', 'byCategory'],
            'brand' => ['by-brand', 'byBrand'],
            'branch' => ['by-branch', 'byBranch'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductSaleReportController::class)
            ->{$method}(Request::create("/api/product-sale-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'product' => [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('qty', 'Qty', 'number'), $this->col('orders', 'Orders', 'number'),
                    $this->col('avg_price', 'Avg Sell Price', 'currency'), $this->col('gross', 'Gross Sales', 'currency'),
                    $this->col('discounts', 'Discounts', 'currency'), $this->col('net', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Gross Profit', 'currency'),
                    $this->col('margin', 'Margin', 'percent'), $this->col('last_sold', 'Last Sold', 'date')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'category' => $r['category'],
                    'qty' => $r['total_qty'], 'orders' => $r['order_count'], 'avg_price' => $r['avg_sell_price'],
                    'gross' => $r['gross_sales'], 'discounts' => $r['discounts'], 'net' => $r['net_revenue'],
                    'cogs' => $r['cogs'], 'profit' => $r['gross_profit'], 'margin' => $r['margin'] . '%',
                    'last_sold' => $r['last_sold_at']])->all(),
            ],
            'category' => [
                [$this->col('category', 'Category'), $this->col('name', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('qty', 'Qty', 'number'), $this->col('orders', 'Orders', 'number'),
                    $this->col('avg_price', 'Avg Sell Price', 'currency'), $this->col('net', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Gross Profit', 'currency'),
                    $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['category' => $r['category_name'], 'name' => $r['product_name'], 'sku' => $r['sku'],
                    'qty' => $r['total_qty'], 'orders' => $r['order_count'], 'avg_price' => $r['avg_sell_price'],
                    'net' => $r['net_revenue'], 'cogs' => $r['cogs'], 'profit' => $r['gross_profit'],
                    'margin' => $r['margin'] . '%'])->all(),
            ],
            'brand' => [
                [$this->col('brand', 'Brand'), $this->col('name', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('qty', 'Qty', 'number'), $this->col('orders', 'Orders', 'number'),
                    $this->col('avg_price', 'Avg Sell Price', 'currency'), $this->col('net', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Gross Profit', 'currency'),
                    $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['brand' => $r['brand_name'], 'name' => $r['product_name'], 'sku' => $r['sku'],
                    'qty' => $r['total_qty'], 'orders' => $r['order_count'], 'avg_price' => $r['avg_sell_price'],
                    'net' => $r['net_revenue'], 'cogs' => $r['cogs'], 'profit' => $r['gross_profit'],
                    'margin' => $r['margin'] . '%'])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('code', 'Code'),
                    $this->col('qty', 'Qty', 'number'), $this->col('net', 'Net Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Gross Profit', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'code' => $r['branch_code'],
                    'qty' => $r['total_qty'], 'net' => $r['net_revenue'], 'cogs' => $r['cogs'],
                    'profit' => $r['gross_profit']])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_product_sale_report_details(array $a): array
    {
        [$params, $err] = $this->productSaleParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductSaleReportController::class)
            ->details(Request::create('/api/product-sale-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'invoice' => $r['invoice_no'] ?? '—', 'date' => $r['sale_date'],
            'customer' => $r['customer'] ?? 'Walk-in Customer', 'branch' => $r['branch'] ?? 'Head Office',
            'product' => $r['product_name'] ?? '—', 'sku' => $r['sku'] ?? '—',
            'category' => $r['category'] ?? '—',
            'qty' => (float) $r['quantity'], 'price' => (float) $r['unit_price'],
            'discount' => (float) $r['discount_amount'],
            'inv_discount' => (float) $r['invoice_discount_share'],
            'total' => (float) $r['line_total'], 'cost' => (float) $r['unit_cost'],
            'profit' => (float) $r['gross_profit'], 'margin' => $r['margin'] . '%',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' line item(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('invoice', 'Invoice'), $this->col('date', 'Date', 'date'), $this->col('customer', 'Customer'),
                    $this->col('branch', 'Branch'), $this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('category', 'Category'), $this->col('qty', 'Qty', 'number'),
                    $this->col('price', 'Unit Price', 'currency'), $this->col('discount', 'Discount', 'currency'),
                    $this->col('inv_discount', 'Invoice Discount', 'currency'), $this->col('total', 'Line Total', 'currency'),
                    $this->col('cost', 'Unit Cost', 'currency'), $this->col('profit', 'Profit', 'currency'),
                    $this->col('margin', 'Margin', 'percent')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function productSaleParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $status = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['status'])));
            if (! in_array($status, self::PS_SALE_STATUSES, true)) {
                return [null, ['summary' => 'Sale status is one of: ' . $this->posLabelList(self::PS_SALE_STATUSES) . ' — or leave it off for live sales only.']];
            }
            $params['status'] = $status;
        }
        if (! empty($a['price_type'])) {
            $pt = mb_strtolower(trim((string) $a['price_type']));
            if (! in_array($pt, self::PS_PRICE_TYPES, true)) {
                return [null, ['summary' => 'price_type is retail or wholesale.']];
            }
            $params['price_type'] = $pt;
        }
        if (! empty($a['product'])) {
            $p = $this->resolveProduct(trim((string) $a['product']));
            if ($p instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several products match '{$a['product']}': " . $p->map(fn ($x) => "{$x->name} [{$x->sku}]")->implode(', ') . ' — which one?']];
            }
            if (! $p) {
                return [null, ['summary' => "No product matching '{$a['product']}'."]];
            }
            $params['product_id'] = $p->id;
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
        return [$params, null];
    }
}
