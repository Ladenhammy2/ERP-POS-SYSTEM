<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Stock Report (POS Reports → Stock tab) — the assistant reads the SAME
 * endpoints the page does: KPI cards (distinct products, on-hand/reserved/
 * available units, stock value at cost/retail/wholesale, potential profit,
 * low/out-of/overstock counts) plus the movement & transfer aggregates
 * (movement count, inflow, outflow, net; transfer count, in-transit count,
 * transferred qty), every chart (status pie, value by category & brand at
 * retail and wholesale, top-10s, movement trend, movement-type pie), the
 * Stock Levels grid, the branch/category/brand breakdown tabs, the
 * Movements ledger, the Transfers tab, the Low Stock alerts grid and the
 * per-product-per-branch Valuation grid.
 *
 * Semantics the model must explain correctly:
 *   - STOCK BUCKETS are point-in-time (master_product_stocks NOW) — the
 *     date range only affects the movement & transfer aggregates and the
 *     movement trend, never the stock levels or values.
 *   - Status classes: OUT_OF_STOCK = qty ≤ 0; LOW_STOCK = qty > 0, reorder
 *     level set and qty ≤ reorder; OVERSTOCK = reorder set and qty > 2×
 *     reorder; otherwise IN_STOCK.
 *   - Value = on_hand × the PRODUCT's price (cost / retail / wholesale) —
 *     not batch cost. potential_profit_* = on_hand × (price − cost).
 *   - The Levels grid groups by PRODUCT (qty summed across locations);
 *     the Valuation grid is per product × location row. The Low Stock tab
 *     lists every product whose on-hand ≤ reorder level (out-of-stock
 *     included): shortfall = reorder − on_hand (reorder_quantity when
 *     empty), suggested_order = max(reorder_quantity, shortfall).
 *   - Movement quantity_delta sign: positive = inflow, negative = outflow;
 *     net_movement = inflow − outflow.
 *   - Transfer date filters apply to the DISPATCH date; a location filter
 *     matches transfers where it is the source OR the destination.
 */
trait StockReportTools
{
    private const STOCK_REPORT_TOOLS = [
        'stock_report' => [
            'description' => 'The Stock Report top half — EVERY KPI card (distinct products in stock, total on-hand units, reserved, available, stock value at cost/retail/wholesale, potential profit at retail & wholesale, low-stock / out-of-stock / overstock product counts) PLUS the movement & transfer aggregates (movement count, units in, units out, net movement; transfer count, in-transit count, transferred units) PLUS every chart: stock-status pie, stock value by category and by brand (retail and wholesale), top-10 products by value at cost/retail/wholesale, top-10 by quantity, the inflow-vs-outflow movement trend and the movement-type pie. Stock numbers are CURRENT stock — the date range only narrows movements/transfers. Filter by date range, location, product, category, brand, movement type, transfer status. Answers "what is my stock worth", "how many products are low or out", "stock value per category", "stock movement this month".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — narrows the movement & transfer aggregates/trend only, never the stock levels'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'Movement trend bucketing: daily | weekly | monthly (default) | yearly'],
                'movement_type' => ['type' => 'string', 'description' => 'POS_SALE | PURCHASE_RECEIPT | OPENING_STOCK | CUSTOMER_RETURN | SUPPLIER_RETURN | ADJUSTMENT_ADD | ADJUSTMENT_SUBTRACT | TRANSFER_IN | TRANSFER_OUT — narrows movement aggregates'],
                'transfer_status' => ['type' => 'string', 'description' => 'DRAFT | IN_TRANSIT | PARTIALLY_RECEIVED | COMPLETED — narrows transfer aggregates'],
                'product' => ['type' => 'string', 'description' => 'Product name, SKU or barcode'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report',
        ],
        'stock_report_levels' => [
            'description' => 'The Stock Levels grid — one row per PRODUCT (quantities summed across locations unless a location filter is set): product, SKU, category, brand, on-hand, reserved, available, reorder level, derived status (in stock / low stock / out of stock / overstocked), cost / retail / wholesale prices, value at each price, potential profit and batch count. Searchable on product/SKU/category/brand, filterable by status, sortable, paginated. Answers "how much of product X do we have", "what is reserved", "stock value at retail per product".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Product name, SKU, category or brand fragment'],
                'stock_status' => ['type' => 'string', 'description' => 'in_stock | low_stock | out_of_stock | overstock'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'product_name | sku | on_hand | reserved | available | reorder_level | stock_status | cost_price | selling_price | wholesale_price | stock_value_cost | stock_value_retail | stock_value_wholesale | batch_count'],
                'direction' => ['type' => 'string', 'description' => 'asc (default by product name) | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report_levels',
        ],
        'stock_report_breakdown' => [
            'description' => 'A Stock Report breakdown tab — dimension: branch | category | brand. Every row carries distinct product count, total units on hand and stock value at cost, retail and wholesale; category/brand rows add potential profit at retail & wholesale plus the count of low-or-out products; branch rows add separate low-stock and out-of-stock counts. NULL-branch stock folds into "Head Office". Answers "stock value per branch", "which category holds the most stock value", "stock per brand", "where is my low stock".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'branch | category | brand'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report_breakdown',
        ],
        'stock_report_movements' => [
            'description' => 'The Stock Movements ledger — every stock_movements row: date, movement type (POS_SALE / PURCHASE_RECEIPT / OPENING_STOCK / returns / ADJUSTMENT_ADD / ADJUSTMENT_SUBTRACT / TRANSFER_IN / TRANSFER_OUT …), product + SKU, reference number (with the related PO resolved behind GRN references), party, batch, original qty, SIGNED qty delta (+ in / − out), resulting balance (new_qty), unit cost, branch and user. Filter by date range, type, product, category, brand, location; searchable; sortable; paginated. Answers "show stock ins and outs", "what moved yesterday", "who received that stock".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Reference, party, user, type, product, SKU, batch or branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — movement date'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'movement_type' => ['type' => 'string', 'description' => 'POS_SALE | PURCHASE_RECEIPT | OPENING_STOCK | CUSTOMER_RETURN | SUPPLIER_RETURN | SALES_RETURN | ADJUSTMENT_ADD | ADJUSTMENT_SUBTRACT | TRANSFER_IN | TRANSFER_OUT | GRN_REVERSAL'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'date (default) | movement_type | product_name | sku | reference_no | party_name | quantity_delta | new_qty | unit_cost | branch | user_name'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report_movements',
        ],
        'stock_report_transfers' => [
            'description' => 'The Stock Transfers tab — every transfer: transfer number, dispatch & received dates, status (DRAFT / IN_TRANSIT / PARTIALLY_RECEIVED / COMPLETED), FROM → TO locations (Head Office for company-level), item count, total quantity, total value, carrier and creator. Date filters apply to the DISPATCH date; a location filter matches it as either source or destination. Searchable, sortable, paginated. Answers "what is in transit", "transfers into Downtown", "transfers dispatched this week".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Transfer number, status, carrier or branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — DISPATCH date'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'transfer_status' => ['type' => 'string', 'description' => 'DRAFT | IN_TRANSIT | PARTIALLY_RECEIVED | COMPLETED'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code — matches transfers FROM or TO it'],
                'sort' => ['type' => 'string', 'description' => 'transfer_number | dispatch_date (default) | received_date | status | source_branch | destination_branch | total_items | total_quantity | total_value | carrier_name | created_by'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by dispatch date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report_transfers',
        ],
        'stock_report_low_stock' => [
            'description' => 'The Low Stock alerts grid — every product whose on-hand ≤ reorder level (OUT-OF-STOCK items included): product, SKU, category, brand, on-hand, reorder level & reorder quantity, derived status, SHORTFALL (reorder − on_hand, or the full reorder_quantity when empty), SUGGESTED ORDER (max of reorder_quantity and shortfall), last purchase cost, supplier and stock values. Searchable, filterable by status, sortable, paginated. Answers "what do I need to reorder", "which products are out of stock", "suggested purchase quantities".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Product name, SKU, category, brand or supplier'],
                'stock_status' => ['type' => 'string', 'description' => 'low_stock | out_of_stock'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'product_name | sku | category | brand | on_hand | reorder_level | stock_status | shortfall | suggested_order | supplier | stock_value_cost'],
                'direction' => ['type' => 'string', 'description' => 'asc (default by product name) | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report_low_stock',
        ],
        'stock_report_valuation' => [
            'description' => 'The Stock Valuation Detail grid — one row per product × location: product, SKU, category, brand, branch, on-hand, cost / retail / wholesale price, stock value at cost / retail / wholesale and potential profit at both prices (on_hand × (price − cost)). Searchable, sortable, paginated. Answers "stock value at Downtown", "per-branch inventory valuation", "value of each product at cost".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Product name, SKU, category, brand or branch'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'product_name | sku | category | brand | branch | on_hand | cost_price | stock_value_cost | stock_value_retail | stock_value_wholesale'],
                'direction' => ['type' => 'string', 'description' => 'asc (default by product name) | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.stock',
            'handler' => 't_stock_report_valuation',
        ],
    ];

    private const STOCK_MOVEMENT_TYPES = [
        'OPENING_STOCK', 'PURCHASE_RECEIPT', 'POS_SALE', 'CUSTOMER_RETURN', 'SUPPLIER_RETURN',
        'SALES_RETURN', 'SALES_RETURN_DAMAGED', 'SALES_RETURN_REVERSAL', 'GRN_REVERSAL',
        'ADJUSTMENT_ADD', 'ADJUSTMENT_SUBTRACT', 'TRANSFER_IN', 'TRANSFER_OUT',
    ];

    private const STOCK_TRANSFER_STATUSES = ['DRAFT', 'IN_TRANSIT', 'PARTIALLY_RECEIVED', 'COMPLETED'];

    private const STOCK_STATUS_FILTERS = ['in_stock', 'low_stock', 'out_of_stock', 'overstock'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_stock_report(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\StockReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/stock-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_products']} product(s), {$s['total_stock_quantity']} units on hand"
                . ' (available ' . $s['total_available'] . ', reserved ' . $s['total_reserved'] . ') worth '
                . number_format($s['stock_value_cost'], 2) . ' at cost / ' . number_format($s['stock_value_retail'], 2)
                . ' at retail — low ' . $s['low_stock_count'] . ', out ' . $s['out_of_stock_count']
                . ', overstocked ' . $s['overstock_count'] . '. Movements: ' . $s['total_movements']
                . ' (in ' . $s['total_inflow'] . ' / out ' . $s['total_outflow'] . '); transfers: '
                . $s['total_transfers'] . ' (' . $s['transfers_in_transit'] . ' in transit).',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Products In Stock', 'value' => $s['total_products']],
                ['kpi' => 'Units On Hand', 'value' => $s['total_stock_quantity']],
                ['kpi' => 'Reserved / Available', 'value' => "{$s['total_reserved']} / {$s['total_available']}"],
                ['kpi' => 'Stock Value (at cost)', 'value' => number_format($s['stock_value_cost'], 2)],
                ['kpi' => 'Stock Value (at retail)', 'value' => number_format($s['stock_value_retail'], 2)],
                ['kpi' => 'Stock Value (at wholesale)', 'value' => number_format($s['stock_value_wholesale'], 2)],
                ['kpi' => 'Potential Profit (retail / wholesale)', 'value' => number_format($s['potential_profit_retail'], 2) . ' / ' . number_format($s['potential_profit_wholesale'], 2)],
                ['kpi' => 'Low / Out / Overstock products', 'value' => "{$s['low_stock_count']} / {$s['out_of_stock_count']} / {$s['overstock_count']}"],
                ['kpi' => 'Movements — count / in / out / net', 'value' => "{$s['total_movements']} / {$s['total_inflow']} / {$s['total_outflow']} / {$s['net_movement']}"],
                ['kpi' => 'Transfers — count / in-transit / units', 'value' => "{$s['total_transfers']} / {$s['transfers_in_transit']} / {$s['total_transfer_qty']}"],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/stock-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'stock_status_distribution' => ['Stock status', 'number', 'Products'],
                'stock_value_by_category_retail' => ['Category — value at retail', 'currency', 'Value'],
                'stock_value_by_category_wholesale' => ['Category — value at wholesale', 'currency', 'Value'],
                'stock_value_by_brand_retail' => ['Brand — value at retail', 'currency', 'Value'],
                'stock_value_by_brand_wholesale' => ['Brand — value at wholesale', 'currency', 'Value'],
                'top_by_stock_value' => ['Top products by value (cost)', 'currency', 'Value'],
                'top_by_stock_value_retail' => ['Top products by value (retail)', 'currency', 'Value'],
                'top_by_stock_value_wholesale' => ['Top products by value (wholesale)', 'currency', 'Value'],
                'top_by_quantity' => ['Top products by quantity', 'number', 'Units'],
                'movement_type_distribution' => ['Movement type', 'number', 'Movements'],
            ] as $key => [$label, $type, $valueLabel]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, $type)],
                        $rows
                    );
                }
            }

            // Inflow vs outflow series share the same period buckets — merge.
            $trend = collect($c['movement_trend'] ?? []);
            $trendRows = collect($trend->get(0)['data'] ?? [])->map(function ($p, $i) use ($trend) {
                return [
                    'period' => $p['label'],
                    'inflow' => (float) $p['value'],
                    'outflow' => (float) ($trend->get(1)['data'][$i]['value'] ?? 0),
                ];
            })->all();
            if ($trendRows) {
                $out['table_movement_trend'] = self::tbl(
                    [$this->col('period', 'Period'), $this->col('inflow', 'Units In', 'number'),
                        $this->col('outflow', 'Units Out', 'number')],
                    $trendRows
                );
            }
        }
        return $out;
    }

    private function t_stock_report_levels(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
        }
        $this->stockReportPaging($a, $params, 'asc');

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockReportController::class)
            ->stockLevels(Request::create('/api/stock-reports/stock-levels', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'category' => $r['category'], 'brand' => $r['brand'],
            'on_hand' => (float) $r['on_hand'], 'reserved' => (float) $r['reserved'],
            'available' => (float) $r['available'], 'reorder' => (float) $r['reorder_level'],
            'status' => $this->posLabel($r['stock_status']),
            'cost' => (float) $r['cost_price'],
            'value_cost' => (float) $r['stock_value_cost'],
            'value_retail' => (float) $r['stock_value_retail'],
            'batches' => $r['batch_count'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' product(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('category', 'Category'), $this->col('brand', 'Brand'),
                    $this->col('on_hand', 'On Hand', 'number'), $this->col('reserved', 'Reserved', 'number'),
                    $this->col('available', 'Available', 'number'), $this->col('reorder', 'Reorder Lvl', 'number'),
                    $this->col('status', 'Status'), $this->col('cost', 'Cost', 'currency'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('batches', 'Batches', 'number')],
                $rows->all()
            ),
        ];
    }

    private function t_stock_report_breakdown(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'branch' => ['by-branch', 'byBranch'],
            'category' => ['by-category', 'byCategory'],
            'brand' => ['by-brand', 'byBrand'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockReportController::class)
            ->{$method}(Request::create("/api/stock-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = $dim === 'branch'
            ? [
                [$this->col('name', 'Branch'), $this->col('products', 'Products', 'number'),
                    $this->col('qty', 'Units', 'number'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('value_wholesale', 'Value (Wholesale)', 'currency'),
                    $this->col('low', 'Low', 'number'), $this->col('out', 'Out', 'number')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'products' => $r['product_count'],
                    'qty' => $r['total_quantity'], 'value_cost' => $r['stock_value_cost'],
                    'value_retail' => $r['stock_value_retail'], 'value_wholesale' => $r['stock_value_wholesale'],
                    'low' => $r['low_stock_count'], 'out' => $r['out_of_stock_count']])->all(),
            ]
            : [
                [$this->col('name', ucfirst($dim)), $this->col('products', 'Products', 'number'),
                    $this->col('qty', 'Units', 'number'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('value_wholesale', 'Value (Wholesale)', 'currency'),
                    $this->col('profit_retail', 'Profit (Retail)', 'currency'),
                    $this->col('low_out', 'Low+Out', 'number')],
                $rows->map(fn ($r) => ['name' => $r["{$dim}_name"], 'products' => $r['product_count'],
                    'qty' => $r['total_quantity'], 'value_cost' => $r['stock_value_cost'],
                    'value_retail' => $r['stock_value_retail'], 'value_wholesale' => $r['stock_value_wholesale'],
                    'profit_retail' => $r['potential_profit_retail'], 'low_out' => $r['low_stock_count']])->all(),
            ];

        return [
            'summary' => ucfirst($dim) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_stock_report_movements(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
        }
        $this->stockReportPaging($a, $params);

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockReportController::class)
            ->movements(Request::create('/api/stock-reports/movements', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($m) => [
            'date' => $m['date'], 'type' => $this->posLabel($m['movement_type']),
            'product' => $m['product_name'] ?? '—', 'sku' => $m['sku'] ?? '—',
            'ref' => ($m['reference_no'] ?? '—') . (! empty($m['related_no']) ? " ({$m['related_no']})" : ''),
            'party' => $m['party_name'] ?? '—', 'batch' => $m['batch_number'] ?? '—',
            'delta' => (float) $m['quantity_delta'], 'new_qty' => (float) $m['new_qty'],
            'cost' => (float) $m['unit_cost'], 'branch' => $m['branch'] ?? 'Head Office',
            'user' => $m['user_name'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' movement(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('date', 'Date', 'datetime'), $this->col('type', 'Type'),
                    $this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('ref', 'Reference'), $this->col('party', 'Party'),
                    $this->col('batch', 'Batch'), $this->col('delta', 'Qty Δ', 'number'),
                    $this->col('new_qty', 'New Qty', 'number'), $this->col('cost', 'Unit Cost', 'currency'),
                    $this->col('branch', 'Branch'), $this->col('user', 'User')],
                $rows->all()
            ),
        ];
    }

    private function t_stock_report_transfers(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
        }
        $this->stockReportPaging($a, $params);

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockReportController::class)
            ->transfers(Request::create('/api/stock-reports/transfers', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($t) => [
            'no' => $t['transfer_number'],
            'dispatch' => $t['dispatch_date'], 'received' => $t['received_date'] ?? '—',
            'status' => $this->posLabel($t['status']),
            'from' => $t['source_branch'], 'to' => $t['destination_branch'],
            'items' => $t['total_items'], 'qty' => (float) $t['total_quantity'],
            'value' => (float) $t['total_value'],
            'carrier' => $t['carrier_name'] ?? '—', 'by' => $t['created_by'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' transfer(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('no', 'Transfer #'), $this->col('dispatch', 'Dispatched', 'date'),
                    $this->col('received', 'Received', 'date'), $this->col('status', 'Status'),
                    $this->col('from', 'From'), $this->col('to', 'To'),
                    $this->col('items', 'Items', 'number'), $this->col('qty', 'Total Qty', 'number'),
                    $this->col('value', 'Total Value', 'currency'),
                    $this->col('carrier', 'Carrier'), $this->col('by', 'Created By')],
                $rows->all()
            ),
        ];
    }

    private function t_stock_report_low_stock(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
        }
        $this->stockReportPaging($a, $params, 'asc');

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockReportController::class)
            ->lowStock(Request::create('/api/stock-reports/low-stock', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'category' => $r['category'], 'brand' => $r['brand'],
            'on_hand' => (float) $r['on_hand'], 'reorder' => (float) $r['reorder_level'],
            'status' => $this->posLabel($r['stock_status']),
            'shortfall' => (float) $r['shortfall'],
            'suggested' => (float) $r['suggested_order'],
            'last_cost' => $r['last_purchase_cost'] !== null ? (float) $r['last_purchase_cost'] : '—',
            'supplier' => $r['supplier'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' product(s) at or below reorder level — page '
                . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('category', 'Category'), $this->col('brand', 'Brand'),
                    $this->col('on_hand', 'On Hand', 'number'), $this->col('reorder', 'Reorder Lvl', 'number'),
                    $this->col('status', 'Status'), $this->col('shortfall', 'Shortfall', 'number'),
                    $this->col('suggested', 'Suggested Order', 'number'),
                    $this->col('last_cost', 'Last Cost', 'currency'), $this->col('supplier', 'Supplier')],
                $rows->all()
            ),
        ];
    }

    private function t_stock_report_valuation(array $a): array
    {
        [$params, $err] = $this->stockReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
        }
        $this->stockReportPaging($a, $params, 'asc');

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\StockReportController::class)
            ->valuationDetail(Request::create('/api/stock-reports/valuation-detail', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'category' => $r['category'], 'brand' => $r['brand'], 'branch' => $r['branch'],
            'on_hand' => (float) $r['on_hand'],
            'cost' => (float) $r['cost_price'], 'retail' => (float) $r['selling_price'],
            'wholesale' => (float) $r['wholesale_price'],
            'value_cost' => (float) $r['stock_value_cost'],
            'value_retail' => (float) $r['stock_value_retail'],
            'value_wholesale' => (float) $r['stock_value_wholesale'],
            'profit_retail' => (float) $r['potential_profit_retail'],
        ]);
        $total = collect($page['data'] ?? [])->sum('stock_value_cost');
        return [
            'summary' => ($page['total'] ?? 0) . ' stock row(s) — page ' . ($page['current_page'] ?? 1) . ' of '
                . ($page['last_page'] ?? 1) . ' (' . number_format((float) $total, 2) . ' at cost on this page).',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('category', 'Category'), $this->col('brand', 'Brand'),
                    $this->col('branch', 'Branch'), $this->col('on_hand', 'On Hand', 'number'),
                    $this->col('cost', 'Cost', 'currency'), $this->col('retail', 'Retail', 'currency'),
                    $this->col('wholesale', 'Wholesale', 'currency'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('value_wholesale', 'Value (Wholesale)', 'currency'),
                    $this->col('profit_retail', 'Profit (Retail)', 'currency')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    /** Sort/dir/page/per_page pass-through shared by the grid tools. */
    private function stockReportPaging(array $a, array &$params, string $defaultDir = 'desc'): void
    {
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? $defaultDir)) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }
    }

    private function stockReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['group_by'])) {
            $gb = mb_strtolower(trim((string) $a['group_by']));
            if (! in_array($gb, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
                return [null, ['summary' => 'group_by is daily, weekly, monthly or yearly.']];
            }
            $params['group_by'] = $gb;
        }
        if (! empty($a['movement_type'])) {
            $mt = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['movement_type'])));
            $mt = [
                'SALE' => 'POS_SALE', 'POS' => 'POS_SALE',
                'PURCHASE' => 'PURCHASE_RECEIPT', 'GRN' => 'PURCHASE_RECEIPT', 'RECEIPT' => 'PURCHASE_RECEIPT',
                'OPENING' => 'OPENING_STOCK', 'IN' => 'TRANSFER_IN', 'OUT' => 'TRANSFER_OUT',
                'RETURN' => 'CUSTOMER_RETURN', 'SALE_RETURN' => 'SALES_RETURN',
            ][$mt] ?? $mt;
            if (! in_array($mt, self::STOCK_MOVEMENT_TYPES, true)) {
                return [null, ['summary' => 'Movement type is one of: ' . $this->posLabelList(self::STOCK_MOVEMENT_TYPES) . '.']];
            }
            $params['movement_type'] = $mt;
        }
        if (! empty($a['transfer_status'])) {
            $ts = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['transfer_status'])));
            $ts = ['PARTIAL' => 'PARTIALLY_RECEIVED', 'RECEIVED' => 'COMPLETED', 'TRANSIT' => 'IN_TRANSIT'][$ts] ?? $ts;
            if (! in_array($ts, self::STOCK_TRANSFER_STATUSES, true)) {
                return [null, ['summary' => 'Transfer status is one of: ' . $this->posLabelList(self::STOCK_TRANSFER_STATUSES) . '.']];
            }
            $params['transfer_status'] = $ts;
        }
        if (! empty($a['stock_status'])) {
            $ss = mb_strtolower(str_replace(['-', ' '], '_', trim((string) $a['stock_status'])));
            $ss = ['out' => 'out_of_stock', 'oos' => 'out_of_stock', 'low' => 'low_stock', 'over' => 'overstock'][$ss] ?? $ss;
            if (! in_array($ss, self::STOCK_STATUS_FILTERS, true)) {
                return [null, ['summary' => 'stock_status is one of: ' . $this->posLabelList(self::STOCK_STATUS_FILTERS) . '.']];
            }
            $params['stock_status'] = $ss;
        }
        if (! empty($a['product'])) {
            $p = $this->resolveProduct(trim((string) $a['product']));
            if ($p instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several products match '{$a['product']}': " . $p->map(fn ($x) => "{$x->name} ({$x->sku})")->implode(', ') . ' — which one?']];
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
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }
}
