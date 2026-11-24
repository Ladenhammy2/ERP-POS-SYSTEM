<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Product Purchase Report (POS Reports → Product Purchase tab) — the
 * assistant reads the SAME endpoints the page does: KPI cards (ordered vs
 * received qty, pending qty, received rate, products/lines/PO counts,
 * gross cost, discounts, net cost, tax, total cost, avg unit cost, avg PO
 * value), the charts (cost trend, category pie, brand pie, top-10 product
 * bars by cost / ordered qty / pending qty), the five by-* breakdown tabs
 * and the line-level Details grid.
 *
 * THE KEY RULE — everything is RECEIVED-BASIS: only stock that actually
 * arrived counts. Each line is prorated by received_qty ÷ ordered_qty, so
 * a half-received line contributes half its value and a line with nothing
 * received is excluded entirely (the page's where received_qty > 0).
 * Quantities stay absolute (ordered 10 / received 6), money is prorated.
 *
 * Formulas (mirror the page):
 *   total_cost  = Σ (line_total − invoice-discount share) × received ratio
 *   gross_cost  = Σ ordered_qty × unit_cost × ratio
 *   net_cost    = Σ (net_cost − invoice-discount share) × ratio
 *   discounts   = Σ (discount_amount + invoice-discount share) × ratio
 *   tax         = Σ tax_amount × ratio
 *   received_rate = total_received_qty ÷ total_ordered_qty × 100
 *   pending_qty = max(0, ordered − received) — units still on the way
 *
 * Date filters land on the PO's order_date, not a receive date.
 */
trait ProductPurchaseReportTools
{
    private const PRODUCT_PURCHASE_REPORT_TOOLS = [
        'product_purchase_report' => [
            'description' => 'The Product Purchase Report top half — EVERY KPI card (ordered qty, received qty, pending qty, received rate %, products purchased, line items, PO count, gross cost, line+invoice discounts, net cost, tax, TOTAL COST, avg unit cost, avg PO value) PLUS the category and brand cost pies and the top-10 product bars (by cost, by ordered qty, by pending qty). All on a RECEIVED basis — money is prorated by received_qty ÷ ordered_qty and lines with zero receipts are excluded. Filter by PO order-date range, PO status, product, category, brand, supplier, location. Answers "what did we buy this month", "how much stock are we still waiting on", "which products cost us most".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters on the PO order_date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'PO status: pending | ordered | partially_received | fully_received | cancelled'],
                'product' => ['type' => 'string', 'description' => 'Product name, SKU or barcode'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name or SP-… code'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'group_by' => ['type' => 'string', 'description' => 'Trend bucketing: daily | weekly | monthly (default) | yearly'],
            ],
            'permission' => 'pos_reports.product_purchase',
            'handler' => 't_product_purchase_report',
        ],
        'product_purchase_report_trend' => [
            'description' => 'The Product Purchase Report trend chart — three series (received-basis Cost, Ordered Qty, Received Qty) bucketed daily, weekly, monthly or yearly across a PO order-date range (defaults to the current full year). Every period on the axis is present — quiet periods show 0. Answers "purchase cost by month", "weekly receiving vs ordering", "how buying ramped through the year".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — defaults to Jan 1 this year'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — defaults to Dec 31 this year'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'status' => ['type' => 'string'], 'product' => ['type' => 'string'],
                'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product_purchase',
            'handler' => 't_product_purchase_report_trend',
        ],
        'product_purchase_report_breakdown' => [
            'description' => 'A Product Purchase Report breakdown tab — dimension: product | category | brand | supplier | branch. Product rows carry ordered/received qty, received %, PO count, avg unit cost, gross cost, discounts, net cost, total cost and last purchase date; category/brand rows carry product count, ordered/received qty and total cost; supplier/branch rows carry code, ordered/received qty and total cost. All received-basis. Answers "spend per supplier", "which category we buy most", "ordered vs received per product", "which branch buys most".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'product | category | brand | supplier | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'product' => ['type' => 'string'],
                'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product_purchase',
            'handler' => 't_product_purchase_report_breakdown',
        ],
        'product_purchase_report_details' => [
            'description' => 'The Product Purchase Details grid — every received purchase LINE: PO number, order date, product, SKU, category, supplier, branch, PO status, ordered qty, received qty, received %, unit cost and the received-prorated discount, tax and line total. Sortable, paginated, searchable (PO #, product, SKU, category, supplier, branch, status), same filters. Answers "show the lines behind that total", "which lines are still partly unreceived".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'product' => ['type' => 'string'],
                'category' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'search' => ['type' => 'string', 'description' => 'Free-text match on PO #, product, SKU, category, supplier, branch or status'],
                'sort' => ['type' => 'string', 'description' => 'po_number | order_date | product_name | category | supplier | branch | status | ordered_qty | received_qty | received_rate | unit_cost | discount_amount | tax_amount | line_total'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.product_purchase',
            'handler' => 't_product_purchase_report_details',
        ],
    ];

    private const PPR_PO_STATUSES = ['PENDING', 'ORDERED', 'PARTIALLY_RECEIVED', 'FULLY_RECEIVED', 'CANCELLED'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_product_purchase_report(array $a): array
    {
        [$params, $err] = $this->productPurchaseReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['group_by'])) {
            $groupBy = mb_strtolower(trim((string) $a['group_by']));
            if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
                return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
            }
            $params['group_by'] = $groupBy;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\ProductPurchaseReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/product-purchase-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_pos']} purchase order(s) with received goods: total cost " . number_format($s['total_cost'], 2)
                . ' (net ' . number_format($s['net_cost'], 2) . ' + tax ' . number_format($s['total_tax'], 2) . ')'
                . " across {$s['total_line_items']} line(s) and {$s['total_products_purchased']} product(s)"
                . ' — avg unit cost ' . number_format($s['avg_unit_cost'], 2)
                . ', avg PO ' . number_format($s['avg_po_value'], 2)
                . "; received {$s['total_received_qty']} of {$s['total_ordered_qty']} ordered units"
                . " ({$s['received_rate']}%), {$s['pending_qty']} still pending.",
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total POs (with received goods)', 'value' => $s['total_pos']],
                ['kpi' => 'Line Items / Products Purchased', 'value' => "{$s['total_line_items']} / {$s['total_products_purchased']}"],
                ['kpi' => 'Ordered Qty', 'value' => $s['total_ordered_qty']],
                ['kpi' => 'Received Qty', 'value' => $s['total_received_qty']],
                ['kpi' => 'Pending Qty (on the way)', 'value' => $s['pending_qty']],
                ['kpi' => 'Received Rate', 'value' => $s['received_rate'] . '%'],
                ['kpi' => 'Gross Cost', 'value' => number_format($s['gross_cost'], 2)],
                ['kpi' => 'Line + Invoice Discounts', 'value' => number_format($s['total_discounts'], 2)],
                ['kpi' => 'Net Cost', 'value' => number_format($s['net_cost'], 2)],
                ['kpi' => 'Total Tax', 'value' => number_format($s['total_tax'], 2)],
                ['kpi' => 'Total Cost (received basis)', 'value' => number_format($s['total_cost'], 2)],
                ['kpi' => 'Average Unit Cost', 'value' => number_format($s['avg_unit_cost'], 4)],
                ['kpi' => 'Average PO Value', 'value' => number_format($s['avg_po_value'], 2)],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/product-purchase-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'category_distribution' => ['By category', 'Cost', 'currency'],
                'brand_distribution' => ['By brand', 'Cost', 'currency'],
                'top_by_cost' => ['Top products by cost', 'Cost', 'currency'],
                'top_by_quantity' => ['Top products by ordered qty', 'Ordered qty', 'number'],
                'top_by_pending' => ['Top products by pending qty', 'Pending qty', 'number'],
            ] as $key => [$label, $valueLabel, $type]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, $type)],
                        $rows
                    );
                }
            }
        }
        return $out;
    }

    private function t_product_purchase_report_trend(array $a): array
    {
        [$params, $err] = $this->productPurchaseReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductPurchaseReportController::class)
            ->charts(Request::create('/api/product-purchase-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $periods = collect($trend)->first()['data'] ?? [];
        $rows = collect($periods)->map(function ($point, $i) use ($trend) {
            return [
                'period' => $point['label'],
                'cost' => (float) ($trend[0]['data'][$i]['value'] ?? 0),
                'ordered' => (float) ($trend[1]['data'][$i]['value'] ?? 0),
                'received' => (float) ($trend[2]['data'][$i]['value'] ?? 0),
            ];
        })->all();
        $nonZero = collect($rows)->filter(fn ($r) => $r['cost'] || $r['ordered'] || $r['received'])->count();
        return [
            'summary' => ucfirst($groupBy) . ' product purchase trend — ' . count($rows) . ' period(s), ' . $nonZero . ' with activity.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('cost', 'Cost (received)', 'currency'),
                    $this->col('ordered', 'Ordered Qty', 'number'), $this->col('received', 'Received Qty', 'number')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_product_purchase_report_breakdown(array $a): array
    {
        [$params, $err] = $this->productPurchaseReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'product' => ['by-product', 'byProduct'],
            'category' => ['by-category', 'byCategory'],
            'brand' => ['by-brand', 'byBrand'],
            'supplier' => ['by-supplier', 'bySupplier'],
            'branch' => ['by-branch', 'byBranch'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductPurchaseReportController::class)
            ->{$method}(Request::create("/api/product-purchase-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'product' => [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('rate', 'Received %', 'percent'), $this->col('pos', 'POs', 'number'),
                    $this->col('avg_cost', 'Avg Unit Cost', 'currency'), $this->col('gross', 'Gross Cost', 'currency'),
                    $this->col('discounts', 'Discounts', 'currency'), $this->col('net', 'Net Cost', 'currency'),
                    $this->col('total', 'Total Cost', 'currency'), $this->col('last', 'Last Purchased', 'date')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'category' => $r['category'],
                    'ordered' => $r['total_ordered_qty'], 'received' => $r['total_received_qty'], 'rate' => $r['received_rate'] . '%',
                    'pos' => $r['po_count'], 'avg_cost' => $r['avg_unit_cost'], 'gross' => $r['gross_cost'],
                    'discounts' => $r['discounts'], 'net' => $r['net_cost'], 'total' => $r['total_cost'],
                    'last' => $r['last_purchased_at'] ? substr((string) $r['last_purchased_at'], 0, 10) : '—'])->all(),
            ],
            'category' => [
                [$this->col('name', 'Category'), $this->col('products', 'Products', 'number'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('cost', 'Total Cost', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['category_name'], 'products' => $r['product_count'],
                    'ordered' => $r['total_qty'], 'received' => $r['received_qty'], 'cost' => $r['total_cost']])->all(),
            ],
            'brand' => [
                [$this->col('name', 'Brand'), $this->col('products', 'Products', 'number'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('cost', 'Total Cost', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['brand_name'], 'products' => $r['product_count'],
                    'ordered' => $r['total_qty'], 'received' => $r['received_qty'], 'cost' => $r['total_cost']])->all(),
            ],
            'supplier' => [
                [$this->col('name', 'Supplier'), $this->col('code', 'Code'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('cost', 'Total Cost', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['supplier_name'], 'code' => $r['supplier_code'],
                    'ordered' => $r['total_qty'], 'received' => $r['received_qty'], 'cost' => $r['total_cost']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('code', 'Code'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('cost', 'Total Cost', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'code' => $r['branch_code'],
                    'ordered' => $r['total_qty'], 'received' => $r['received_qty'], 'cost' => $r['total_cost']])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_product_purchase_report_details(array $a): array
    {
        [$params, $err] = $this->productPurchaseReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            // The grid's SortsTable reads ?dir= (not 'direction').
            $params['dir'] = mb_strtolower((string) ($a['direction'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductPurchaseReportController::class)
            ->details(Request::create('/api/product-purchase-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($p) => [
            'po' => $p['po_number'], 'date' => $p['order_date'] ? substr((string) $p['order_date'], 0, 10) : '—',
            'product' => $p['product_name'] ?? '—', 'sku' => $p['sku'] ?? '—',
            'category' => $p['category'] ?? '—', 'supplier' => $p['supplier'] ?? '—',
            'branch' => $p['branch'] ?? 'Head Office', 'status' => $this->posLabel($p['status']),
            'ordered' => $p['ordered_qty'], 'received' => $p['received_qty'],
            'rate' => ($p['received_rate'] ?? 0) . '%',
            'unit' => (float) $p['unit_cost'], 'discount' => (float) $p['discount_amount'],
            'tax' => (float) $p['tax_amount'], 'total' => (float) $p['line_total'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' purchase line(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('po', 'PO #'), $this->col('date', 'Order Date', 'date'), $this->col('product', 'Product'),
                    $this->col('sku', 'SKU'), $this->col('category', 'Category'), $this->col('supplier', 'Supplier'),
                    $this->col('branch', 'Branch'), $this->col('status', 'Status'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('rate', 'Received %', 'percent'), $this->col('unit', 'Unit Cost', 'currency'),
                    $this->col('discount', 'Discount', 'currency'), $this->col('tax', 'Tax', 'currency'),
                    $this->col('total', 'Line Total', 'currency')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function productPurchaseReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $status = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['status'])));
            if ($status === 'PARTIAL') {
                $status = 'PARTIALLY_RECEIVED';
            }
            if (! in_array($status, self::PPR_PO_STATUSES, true)) {
                return [null, ['summary' => 'PO status is one of: ' . $this->posLabelList(self::PPR_PO_STATUSES) . '.']];
            }
            $params['status'] = $status;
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
