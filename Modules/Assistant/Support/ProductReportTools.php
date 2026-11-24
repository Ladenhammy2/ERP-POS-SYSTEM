<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Product Report (POS Reports → Product tab) — the general product
 * performance report with stock movements. The assistant reads the SAME
 * endpoints the page does: the KPI cards (product counts, qty sold /
 * purchased / received, net revenue, COGS, gross profit, margin, purchase
 * cost, stock on hand + value, low/out-of-stock counts), every chart
 * (revenue/profit/qty trend, category & brand revenue pies, top-10 by
 * revenue/quantity/profit, stock-status pie), the four breakdown tabs
 * (product / category / brand / branch), the stock-movements ledger and
 * the unified SALE+PURCHASE line-item Details grid.
 *
 * Semantics the model must explain correctly:
 *   - DATE COLUMNS differ per data family — sale figures filter on
 *     sales.sale_date, purchase figures on purchase_orders.order_date,
 *     movement rows on stock_movements.created_at. Stock numbers
 *     (on hand, value, low/out counts, status pie) are CURRENT, never
 *     as-of the date range.
 *   - Default scope = LIVE sales (COMPLETED/PARTIALLY/FULLY_RETURNED);
 *     drafts/cancelled need an explicit status filter.
 *   - net_revenue = Σ(net_base − invoice-discount share); cogs =
 *     Σ(qty × unit_cost); gross_profit = net − cogs; margin = profit/net%.
 *   - Purchase aggregates are RECEIVED-BASIS — items with received_qty 0
 *     contribute nothing and purchase_cost prorates the line total (net
 *     of invoice discount) by received ÷ ordered.
 *   - The Details grid mixes SALE rows (profit = net − qty×cost) and
 *     PURCHASE rows (profit is null — purchases have no sell profit).
 *   - Movement quantity_delta is signed: positive in, negative out.
 */
trait ProductReportTools
{
    private const PRODUCT_REPORT_TOOLS = [
        'product_report' => [
            'description' => 'The Product Report top half — EVERY KPI card (total & active products, products sold & purchased, low/out-of-stock counts, qty sold/ordered/received, net revenue, COGS, gross profit, margin %, purchase cost, stock on hand + value at cost & retail) PLUS every chart: the revenue/profit/qty trend, the category and brand revenue pies, top-10 products by revenue/quantity/profit, and the stock-status pie (In Stock / Low / Out / Overstock). Filter by date range, product, category, brand, location, supplier, sale status, customer, sales person, price type. Answers "how are products performing", "what did we sell this month", "which products are low or out of stock", "top products by profit".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — sale_date for sales, order_date for purchases; stock numbers are always current'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'product' => ['type' => 'string', 'description' => 'Product name, SKU or barcode'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name or SP-… code — filters the PURCHASE side'],
                'status' => ['type' => 'string', 'description' => 'completed | partially_returned | fully_returned | draft | pending | cancelled — default is all LIVE sales'],
                'customer' => ['type' => 'string', 'description' => 'Customer name, CU-… code or phone — filters the SALE side'],
                'sales_person' => ['type' => 'string', 'description' => 'Staff name — the seller on the invoice'],
                'price_type' => ['type' => 'string', 'description' => 'retail | wholesale'],
                'po_status' => ['type' => 'string', 'description' => 'pending | ordered | partially_received | fully_received | cancelled — filters the PURCHASE side'],
            ],
            'permission' => 'pos_reports.product',
            'handler' => 't_product_report',
        ],
        'product_report_trend' => [
            'description' => 'The Product Report trend chart — revenue, gross profit and quantity sold per period bucketed daily, weekly, monthly or yearly (defaults to the current full year, zero-filled periods). Answers "product revenue by month", "weekly units sold", "profit trend this quarter".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'location' => ['type' => 'string'], 'status' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product',
            'handler' => 't_product_report_trend',
        ],
        'product_report_breakdown' => [
            'description' => 'A Product Report breakdown tab — dimension: product | category | brand | branch. Product rows carry on-hand + stock status, qty sold/ordered/received, revenue, COGS, profit, margin, purchase cost and last sold/purchased dates; category & brand rows carry product count, qty sold, revenue, COGS, profit, qty purchased, stock on hand and stock value at cost; branch rows carry qty sold, revenue, profit, qty purchased and stock on hand per location. Answers "best selling products", "revenue per category", "which brand earns most", "stock per branch".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'product | category | brand | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'location' => ['type' => 'string'], 'supplier' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'],
                'price_type' => ['type' => 'string'], 'po_status' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product',
            'handler' => 't_product_report_breakdown',
        ],
        'product_report_movements' => [
            'description' => 'The Stock Movements tab — the per-product in/out ledger: every POS sale drawdown, purchase receipt, GRN reversal, adjustment add/subtract, transfer in/out and opening-stock entry, with signed qty delta, resulting new qty, unit cost, reference (GRN rows also carry the parent PO number), party, branch and user. Filter by movement type, free-text search, product/category/brand/location and date range. Sortable, paginated. Answers "who adjusted stock", "show stock ins for this product", "what movements happened yesterday".',
            'parameters' => [
                'movement_type' => ['type' => 'string', 'description' => 'pos_sale | sale_reversal | sales_return | sales_return_damaged | sales_return_reversal | purchase_receipt | grn_reversal | adjustment_add | adjustment_subtract | transfer_in | transfer_out | opening_stock'],
                'search' => ['type' => 'string', 'description' => 'Free text — reference, party, user, product name/SKU or branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters the movement timestamp'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'date | movement_type | product_name | sku | reference_no | party_name | quantity_delta | new_qty | unit_cost | branch | user_name'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.product',
            'handler' => 't_product_report_movements',
        ],
        'product_report_details' => [
            'description' => 'The Product Report Details grid — the row-level line-item listing mixing SALE rows (invoice no, customer, profit) and PURCHASE rows (PO no, supplier, received qty — no profit): type, reference, date, product, SKU, category, branch, party, quantity, unit price, line discount, invoice-discount share, tax, line total and profit. Sortable, paginated, free-text search, same filters. Answers "show the sale lines behind that product", "list purchase receipts for this category".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'search' => ['type' => 'string', 'description' => 'Free text — type, reference, product, SKU, category, branch or party'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'location' => ['type' => 'string'], 'supplier' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'],
                'price_type' => ['type' => 'string'], 'po_status' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'type | reference | date | product_name | category | branch | party | quantity | unit_price | discount | tax | line_total | profit'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.product',
            'handler' => 't_product_report_details',
        ],
    ];

    private const PR_SALE_STATUSES = ['COMPLETED', 'PARTIALLY_RETURNED', 'FULLY_RETURNED', 'DRAFT', 'PENDING', 'CANCELLED'];
    private const PR_PO_STATUSES = ['PENDING', 'ORDERED', 'PARTIALLY_RECEIVED', 'FULLY_RECEIVED', 'CANCELLED'];
    private const PR_MOVEMENT_TYPES = [
        'POS_SALE', 'SALE_REVERSAL', 'SALES_RETURN', 'SALES_RETURN_DAMAGED', 'SALES_RETURN_REVERSAL',
        'PURCHASE_RECEIPT', 'GRN_REVERSAL', 'ADJUSTMENT_ADD', 'ADJUSTMENT_SUBTRACT',
        'TRANSFER_IN', 'TRANSFER_OUT', 'OPENING_STOCK',
    ];
    private const PR_DETAIL_SORTS = ['type', 'reference', 'date', 'product_name', 'category', 'branch', 'party', 'quantity', 'unit_price', 'discount', 'tax', 'line_total', 'profit'];
    private const PR_MOVEMENT_SORTS = ['date', 'movement_type', 'product_name', 'sku', 'reference_no', 'party_name', 'quantity_delta', 'new_qty', 'unit_cost', 'branch', 'user_name'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_product_report(array $a): array
    {
        [$params, $err] = $this->productReportParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\ProductReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/product-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_products']} product(s) ({$s['active_products']} active): "
                . number_format($s['total_qty_sold'], 2) . ' sold for ' . number_format($s['net_revenue'], 2)
                . ' net revenue, profit ' . number_format($s['gross_profit'], 2) . " ({$s['margin']}% margin)"
                . ' — stock on hand ' . number_format($s['stock_on_hand'], 2)
                . ' worth ' . number_format($s['stock_value_cost'], 2) . ' at cost'
                . " ({$s['low_stock_count']} low, {$s['out_of_stock_count']} out of stock).",
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total / Active Products', 'value' => "{$s['total_products']} / {$s['active_products']}"],
                ['kpi' => 'Products Sold / Purchased', 'value' => "{$s['products_sold']} / {$s['products_purchased']}"],
                ['kpi' => 'Qty Sold', 'value' => number_format($s['total_qty_sold'], 2)],
                ['kpi' => 'Qty Ordered / Received', 'value' => number_format($s['total_qty_purchased'], 2) . ' / ' . number_format($s['total_qty_received'], 2)],
                ['kpi' => 'Net Revenue', 'value' => number_format($s['net_revenue'], 2)],
                ['kpi' => 'COGS', 'value' => number_format($s['cogs'], 2)],
                ['kpi' => 'Gross Profit', 'value' => number_format($s['gross_profit'], 2)],
                ['kpi' => 'Margin', 'value' => $s['margin'] . '%'],
                ['kpi' => 'Purchase Cost (received basis)', 'value' => number_format($s['total_purchase_cost'], 2)],
                ['kpi' => 'Stock On Hand', 'value' => number_format($s['stock_on_hand'], 2)],
                ['kpi' => 'Stock Value at Cost / Retail', 'value' => number_format($s['stock_value_cost'], 2) . ' / ' . number_format($s['stock_value_retail'], 2)],
                ['kpi' => 'Low Stock / Out of Stock', 'value' => "{$s['low_stock_count']} / {$s['out_of_stock_count']}"],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/product-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'category_distribution' => ['By category', 'Revenue'],
                'brand_distribution' => ['By brand', 'Revenue'],
                'top_by_revenue' => ['Top products by revenue', 'Revenue'],
                'top_by_quantity' => ['Top products by qty sold', 'Qty'],
                'top_by_profit' => ['Top products by profit', 'Profit'],
                'stock_status_distribution' => ['Stock status', 'Products'],
            ] as $key => [$label, $valueLabel]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, 'currency')],
                        $rows
                    );
                }
            }
            $trendRows = $this->productTrendRows($c['trend'] ?? []);
            if ($trendRows) {
                $out['table_trend'] = self::tbl($this->productTrendCols(), $trendRows);
            }
        }
        return $out;
    }

    private function t_product_report_trend(array $a): array
    {
        [$params, $err] = $this->productReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductReportController::class)
            ->charts(Request::create('/api/product-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $rows = $this->productTrendRows($trend);
        return [
            'summary' => ucfirst($groupBy) . ' product trend — ' . count($rows) . ' period(s), '
                . collect($rows)->filter(fn ($r) => $r['revenue'] > 0)->count() . ' with sales.',
            'table' => self::tbl($this->productTrendCols(), $rows),
            'data' => ['series' => $trend],
        ];
    }

    private function t_product_report_breakdown(array $a): array
    {
        [$params, $err] = $this->productReportParams($a);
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductReportController::class)
            ->{$method}(Request::create("/api/product-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'product' => [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('brand', 'Brand'), $this->col('onhand', 'On Hand', 'number'),
                    $this->col('stock', 'Stock Status'), $this->col('sold', 'Qty Sold', 'number'),
                    $this->col('received', 'Qty Received', 'number'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('profit', 'Profit', 'currency'), $this->col('margin', 'Margin', 'percent')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'category' => $r['category'],
                    'brand' => $r['brand'], 'onhand' => $r['on_hand'], 'stock' => $this->posLabel($r['stock_status']),
                    'sold' => $r['qty_sold'], 'received' => $r['qty_received'], 'revenue' => $r['net_revenue'],
                    'profit' => $r['gross_profit'], 'margin' => $r['margin'] . '%'])->all(),
            ],
            'category' => [
                [$this->col('name', 'Category'), $this->col('products', 'Products', 'number'),
                    $this->col('sold', 'Qty Sold', 'number'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Profit', 'currency'),
                    $this->col('purchased', 'Qty Purchased', 'number'), $this->col('onhand', 'On Hand', 'number'),
                    $this->col('stockval', 'Stock Value (cost)', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['category_name'], 'products' => $r['product_count'],
                    'sold' => $r['qty_sold'], 'revenue' => $r['net_revenue'], 'cogs' => $r['cogs'],
                    'profit' => $r['gross_profit'], 'purchased' => $r['qty_purchased'],
                    'onhand' => $r['stock_on_hand'], 'stockval' => $r['stock_value_cost']])->all(),
            ],
            'brand' => [
                [$this->col('name', 'Brand'), $this->col('products', 'Products', 'number'),
                    $this->col('sold', 'Qty Sold', 'number'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('cogs', 'COGS', 'currency'), $this->col('profit', 'Profit', 'currency'),
                    $this->col('purchased', 'Qty Purchased', 'number'), $this->col('onhand', 'On Hand', 'number'),
                    $this->col('stockval', 'Stock Value (cost)', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['brand_name'], 'products' => $r['product_count'],
                    'sold' => $r['qty_sold'], 'revenue' => $r['net_revenue'], 'cogs' => $r['cogs'],
                    'profit' => $r['gross_profit'], 'purchased' => $r['qty_purchased'],
                    'onhand' => $r['stock_on_hand'], 'stockval' => $r['stock_value_cost']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('code', 'Code'),
                    $this->col('sold', 'Qty Sold', 'number'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('profit', 'Profit', 'currency'), $this->col('purchased', 'Qty Purchased', 'number'),
                    $this->col('onhand', 'On Hand', 'number')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'code' => $r['branch_code'],
                    'sold' => $r['qty_sold'], 'revenue' => $r['net_revenue'], 'profit' => $r['gross_profit'],
                    'purchased' => $r['qty_purchased'], 'onhand' => $r['stock_on_hand']])->all(),
            ],
        };

        return [
            'summary' => ucfirst($dim) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_product_report_movements(array $a): array
    {
        [$params, $err] = $this->productReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['movement_type'])) {
            $mt = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['movement_type'])));
            if (! in_array($mt, self::PR_MOVEMENT_TYPES, true)) {
                return ['summary' => 'Movement type is one of: ' . $this->posLabelList(self::PR_MOVEMENT_TYPES) . '.'];
            }
            $params['movement_type'] = $mt;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['sort'])) {
            $sort = mb_strtolower(trim((string) $a['sort']));
            if (! in_array($sort, self::PR_MOVEMENT_SORTS, true)) {
                return ['summary' => 'Movement sort is one of: ' . $this->posLabelList(self::PR_MOVEMENT_SORTS) . '.'];
            }
            $params['sort'] = $sort;
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductReportController::class)
            ->movements(Request::create('/api/product-reports/movements', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($m) => [
            'date' => $m['date'], 'type' => $this->posLabel($m['movement_type']),
            'product' => $m['product_name'], 'sku' => $m['sku'],
            'ref' => $m['reference_no'] ?: '—',
            'related' => $m['related_no'] ?? '—',
            'party' => $m['party_name'] ?: '—',
            'delta' => (float) $m['quantity_delta'], 'newqty' => (float) $m['new_qty'],
            'cost' => (float) $m['unit_cost'], 'branch' => $m['branch'] ?: '—', 'user' => $m['user_name'] ?: '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' stock movement(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('date', 'Date'), $this->col('type', 'Type'), $this->col('product', 'Product'),
                    $this->col('sku', 'SKU'), $this->col('ref', 'Reference'), $this->col('related', 'Related Doc'),
                    $this->col('party', 'Party'), $this->col('delta', 'Qty Delta', 'number'),
                    $this->col('newqty', 'New Qty', 'number'), $this->col('cost', 'Unit Cost', 'currency'),
                    $this->col('branch', 'Branch'), $this->col('user', 'User')],
                $rows->all()
            ),
            'data' => $this->posTranslateDeep($page['data'] ?? []),
        ];
    }

    private function t_product_report_details(array $a): array
    {
        [$params, $err] = $this->productReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['sort'])) {
            $sort = mb_strtolower(trim((string) $a['sort']));
            if (! in_array($sort, self::PR_DETAIL_SORTS, true)) {
                return ['summary' => 'Details sort is one of: ' . $this->posLabelList(self::PR_DETAIL_SORTS) . '.'];
            }
            $params['sort'] = $sort;
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductReportController::class)
            ->details(Request::create('/api/product-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'type' => $this->posLabel($r['type']), 'ref' => $r['reference'] ?: '—', 'date' => $r['date'],
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'category' => $r['category'] ?: '—', 'branch' => $r['branch'] ?: '—',
            'party' => $r['party'] ?: '—', 'qty' => (float) $r['quantity'],
            'price' => (float) $r['unit_price'], 'disc' => (float) $r['discount'] + (float) $r['invoice_discount'],
            'tax' => (float) $r['tax'], 'total' => (float) $r['line_total'],
            'profit' => $r['profit'] === null ? '—' : (float) $r['profit'],
        ]);
        $sales = collect($page['data'] ?? [])->where('type', 'SALE')->count();
        $purchases = collect($page['data'] ?? [])->where('type', 'PURCHASE')->count();
        return [
            'summary' => ($page['total'] ?? 0) . " line item(s) ({$sales} sale / {$purchases} purchase this page)"
                . ' — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('type', 'Type'), $this->col('ref', 'Reference'), $this->col('date', 'Date', 'date'),
                    $this->col('product', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('branch', 'Branch'), $this->col('party', 'Party'), $this->col('qty', 'Qty', 'number'),
                    $this->col('price', 'Unit Price', 'currency'), $this->col('disc', 'Discount', 'currency'),
                    $this->col('tax', 'Tax', 'currency'), $this->col('total', 'Line Total', 'currency'),
                    $this->col('profit', 'Profit', 'currency')],
                $rows->all()
            ),
            'data' => $this->posTranslateDeep($page['data'] ?? []),
        ];
    }

    // =====================================================================
    // Chart shaping
    // =====================================================================

    /** Merge the trend's three series (Revenue / Gross Profit / Qty Sold) into per-period rows. */
    private function productTrendRows(array $trend): array
    {
        $byName = collect($trend)->keyBy('name');
        $rev = collect($byName->get('Revenue')['data'] ?? []);
        $profit = collect($byName->get('Gross Profit')['data'] ?? [])->keyBy('label');
        $qty = collect($byName->get('Qty Sold')['data'] ?? [])->keyBy('label');
        return $rev->map(fn ($p) => [
            'period' => $p['label'],
            'revenue' => (float) $p['value'],
            'profit' => (float) ($profit->get($p['label'])['value'] ?? 0),
            'qty' => (float) ($qty->get($p['label'])['value'] ?? 0),
        ])->all();
    }

    private function productTrendCols(): array
    {
        return [$this->col('period', 'Period'), $this->col('revenue', 'Revenue', 'currency'),
            $this->col('profit', 'Gross Profit', 'currency'), $this->col('qty', 'Qty Sold', 'number')];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function productReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $status = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['status'])));
            if (! in_array($status, self::PR_SALE_STATUSES, true)) {
                return [null, ['summary' => 'Sale status is one of: ' . $this->posLabelList(self::PR_SALE_STATUSES) . ' — or leave it off for live sales only.']];
            }
            $params['status'] = $status;
        }
        if (! empty($a['price_type'])) {
            $pt = mb_strtolower(trim((string) $a['price_type']));
            if (! in_array($pt, ['retail', 'wholesale'], true)) {
                return [null, ['summary' => 'Price type is retail or wholesale.']];
            }
            $params['price_type'] = $pt;
        }
        if (! empty($a['po_status'])) {
            $ps = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['po_status'])));
            if (! in_array($ps, self::PR_PO_STATUSES, true)) {
                return [null, ['summary' => 'PO status is one of: ' . $this->posLabelList(self::PR_PO_STATUSES) . '.']];
            }
            $params['po_status'] = $ps;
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
        if (! empty($a['supplier'])) {
            $s = $this->resolveSupplierOrError(['supplier' => $a['supplier']]);
            if (is_array($s)) {
                return [null, $s];
            }
            $params['supplier_id'] = $s->id;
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
