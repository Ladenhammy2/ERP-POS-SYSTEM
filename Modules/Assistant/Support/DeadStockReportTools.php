<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Dead Stock Report (POS Reports → Dead Stock tab) — the assistant reads
 * the SAME endpoints the page does: KPI cards (dead item count, dead units
 * on hand, value at cost & retail, total inventory value, dead % of
 * inventory, never-sold & critical counts, average days idle), the charts
 * (aging distribution across ALL stocked products, dead value by category,
 * dead value by brand, top-10 dead products by value at cost), the items
 * grid and the category / brand / branch breakdown tabs.
 *
 * Semantics the model must explain correctly:
 *   - A product is DEAD when it has stock on hand AND its last COMPLETED/
 *     returned sale is at least `dead_after` days before the as-of date
 *     (default 90 days before today). "Never sold" counts as dead only
 *     when the product has existed for the whole dead period (created_on
 *     or before the cutoff) — pass include_never_sold=false to drop them.
 *   - days_idle = days since the last sale (or since product creation for
 *     never-sold items). aging_class: NEVER_SOLD | DEAD (≥dead_after) |
 *     CRITICAL (≥180 days idle).
 *   - Value everywhere = on_hand × product cost/retail price.
 *   - The AGING DISTRIBUTION chart covers ALL stocked products (not just
 *     dead ones) — it shows where the whole inventory sits by days-since-
 *     last-sale buckets (0-30 / 31-60 / 61-90 / 91-180 / 180+ / never).
 *   - The by-branch breakdown evaluates dead stock PER BRANCH — a product
 *     selling at one branch can still be dead at another.
 */
trait DeadStockReportTools
{
    private const DEAD_STOCK_REPORT_TOOLS = [
        'dead_stock_report' => [
            'description' => 'The Dead Stock Report top half — EVERY KPI card (dead item count, dead units on hand, value at cost, value at retail, total inventory value at cost, dead % of inventory, never-sold count, critical 180d+ count, average days idle) PLUS the aging-distribution buckets (0-30 / 31-60 / 61-90 / 91-180 / 180+ days / never sold — across ALL stocked products at cost), dead value by category, dead value by brand and the top-10 dead products by value at cost. A product is dead when it has stock on hand and its last sale is at least dead_after days old (default 90), or it never sold and existed for the full period. Filter by as-of date, dead-days threshold, product, category, brand, location, or exclude never-sold items. Answers "how much stock is not moving", "what value is tied up in dead stock", "which category holds the most dead stock", "what % of inventory is dead".',
            'parameters' => [
                'as_of' => ['type' => 'string', 'description' => 'Y-m-d — the snapshot date (default today); idleness is measured against it'],
                'dead_after' => ['type' => 'integer', 'description' => 'Days without a sale before stock counts as dead (default 90)'],
                'include_never_sold' => ['type' => 'boolean', 'description' => 'Include products that never sold (default true — they count once they existed for the full dead period)'],
                'product' => ['type' => 'string', 'description' => 'Product name, SKU or barcode'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.dead_stock',
            'handler' => 't_dead_stock_report',
        ],
        'dead_stock_report_items' => [
            'description' => 'The Dead Stock items grid — every dead product: name, SKU, category, brand, qty on hand, cost & retail price, stock VALUE AT COST and at retail, last sale date, DAYS IDLE, qty sold in the trailing 12 months, last purchase date and aging class (NEVER_SOLD / DEAD / CRITICAL 180d+). Searchable on product/SKU/category/brand, sortable, paginated. Answers "list my dead stock", "which dead items are oldest", "what dead stock does category X hold".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Product name, SKU, category or brand fragment'],
                'as_of' => ['type' => 'string', 'description' => 'Y-m-d — snapshot date (default today)'],
                'dead_after' => ['type' => 'integer', 'description' => 'Days without a sale before stock counts as dead (default 90)'],
                'include_never_sold' => ['type' => 'boolean'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'product_name | category | brand | on_hand | stock_value_cost (default) | stock_value_retail | last_sale_date | days_idle | qty_sold_year | last_purchase_date | aging_class'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc — biggest value first)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.dead_stock',
            'handler' => 't_dead_stock_report_items',
        ],
        'dead_stock_report_breakdown' => [
            'description' => 'A Dead Stock breakdown tab — dimension: category | brand | branch. Each row carries dead item count, total dead units on hand, stock value at cost and at retail, never-sold item count and oldest days idle. Branch rows evaluate dead stock per branch (a product dead at one branch may be alive at another); NULL-branch stock folds into "Head Office". Answers "which category has most dead stock value", "which branch is sitting on dead stock", "dead value per brand".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'category | brand | branch'],
                'as_of' => ['type' => 'string', 'description' => 'Y-m-d — snapshot date (default today)'],
                'dead_after' => ['type' => 'integer', 'description' => 'Days without a sale before stock counts as dead (default 90)'],
                'include_never_sold' => ['type' => 'boolean'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.dead_stock',
            'handler' => 't_dead_stock_report_breakdown',
        ],
    ];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_dead_stock_report(array $a): array
    {
        [$params, $err] = $this->deadStockParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\DeadStockReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/dead-stock-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['dead_items']} dead item(s) — {$s['dead_quantity']} unit(s) on hand worth "
                . number_format($s['dead_value_cost'], 2) . ' at cost (' . number_format($s['dead_value_retail'], 2)
                . ' at retail) = ' . number_format($s['dead_pct_of_inventory'], 1) . '% of the '
                . number_format($s['total_inventory_value_cost'], 2) . ' inventory'
                . " — {$s['never_sold_count']} never sold, {$s['critical_count']} critical (180d+ idle)"
                . ($s['avg_days_idle'] !== null ? ', avg ' . $s['avg_days_idle'] . ' days idle' : '') . '.',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Dead Items', 'value' => $s['dead_items']],
                ['kpi' => 'Dead Quantity On Hand', 'value' => $s['dead_quantity']],
                ['kpi' => 'Dead Value (at cost)', 'value' => number_format($s['dead_value_cost'], 2)],
                ['kpi' => 'Dead Value (at retail)', 'value' => number_format($s['dead_value_retail'], 2)],
                ['kpi' => 'Total Inventory Value (at cost)', 'value' => number_format($s['total_inventory_value_cost'], 2)],
                ['kpi' => 'Dead % Of Inventory', 'value' => number_format($s['dead_pct_of_inventory'], 2) . '%'],
                ['kpi' => 'Never-Sold Items', 'value' => $s['never_sold_count']],
                ['kpi' => 'Critical Items (180d+ idle)', 'value' => $s['critical_count']],
                ['kpi' => 'Average Days Idle (sold items)', 'value' => $s['avg_days_idle'] ?? '—'],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/dead-stock-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'aging_distribution' => ['Aging bucket (all stocked products)', 'Stock Value'],
                'dead_value_by_category' => ['Category', 'Dead Value'],
                'dead_value_by_brand' => ['Brand', 'Dead Value'],
                'top_dead_by_value' => ['Top dead products', 'Dead Value'],
            ] as $key => [$label, $valueLabel]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, 'currency')],
                        $rows
                    );
                }
            }
        }
        return $out;
    }

    private function t_dead_stock_report_items(array $a): array
    {
        [$params, $err] = $this->deadStockParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\DeadStockReportController::class)
            ->items(Request::create('/api/dead-stock-reports/items', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'category' => $r['category'], 'brand' => $r['brand'],
            'on_hand' => (float) $r['on_hand'],
            'cost' => (float) $r['cost_price'], 'retail' => (float) $r['selling_price'],
            'value_cost' => (float) $r['stock_value_cost'],
            'value_retail' => (float) $r['stock_value_retail'],
            'last_sale' => $r['last_sale_date'] ?? '—',
            'days_idle' => (int) $r['days_idle'],
            'sold_year' => (float) $r['qty_sold_year'],
            'last_purchase' => $r['last_purchase_date'] ?? '—',
            'aging' => $r['aging_class'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' dead item(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . ' (sorted by value at cost, biggest first, unless you asked otherwise).',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('category', 'Category'), $this->col('brand', 'Brand'),
                    $this->col('on_hand', 'On Hand', 'number'),
                    $this->col('cost', 'Unit Cost', 'currency'), $this->col('retail', 'Retail', 'currency'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('last_sale', 'Last Sale', 'date'),
                    $this->col('days_idle', 'Days Idle', 'number'),
                    $this->col('sold_year', 'Sold (12mo)', 'number'),
                    $this->col('last_purchase', 'Last Purchase', 'date'),
                    $this->col('aging', 'Status')],
                $rows->all()
            ),
        ];
    }

    private function t_dead_stock_report_breakdown(array $a): array
    {
        [$params, $err] = $this->deadStockParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'category' => ['by-category', 'byCategory'],
            'brand' => ['by-brand', 'byBrand'],
            'branch' => ['by-branch', 'byBranch'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\DeadStockReportController::class)
            ->{$method}(Request::create("/api/dead-stock-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = $dim === 'branch'
            ? [
                [$this->col('name', 'Branch'), $this->col('items', 'Dead Items', 'number'),
                    $this->col('qty', 'Dead Qty', 'number'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('never_sold', 'Never Sold', 'number'),
                    $this->col('oldest', 'Oldest Days Idle', 'number')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'items' => $r['item_count'],
                    'qty' => $r['total_quantity'], 'value_cost' => $r['stock_value_cost'],
                    'value_retail' => $r['stock_value_retail'], 'never_sold' => $r['never_sold_count'],
                    'oldest' => $r['oldest_days_idle']])->all(),
            ]
            : [
                [$this->col('name', ucfirst($dim)), $this->col('items', 'Dead Items', 'number'),
                    $this->col('qty', 'Dead Qty', 'number'),
                    $this->col('value_cost', 'Value (Cost)', 'currency'),
                    $this->col('value_retail', 'Value (Retail)', 'currency'),
                    $this->col('never_sold', 'Never Sold', 'number'),
                    $this->col('oldest', 'Oldest Days Idle', 'number')],
                $rows->map(fn ($r) => ['name' => $r['name'], 'items' => $r['item_count'],
                    'qty' => $r['total_quantity'], 'value_cost' => $r['stock_value_cost'],
                    'value_retail' => $r['stock_value_retail'], 'never_sold' => $r['never_sold_count'],
                    'oldest' => $r['oldest_days_idle']])->all(),
            ];

        return [
            'summary' => ucfirst($dim) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function deadStockParams(array $a): array
    {
        $params = [];
        if (! empty($a['as_of'])) {
            try {
                $params['as_of'] = \Carbon\Carbon::parse((string) $a['as_of'])->toDateString();
            } catch (\Throwable) {
                return [null, ['summary' => 'as_of must be a real date (Y-m-d).']];
            }
        }
        if (isset($a['dead_after']) && $a['dead_after'] !== '') {
            $params['dead_after'] = max(1, (int) $a['dead_after']);
        }
        if (isset($a['include_never_sold']) && $a['include_never_sold'] !== '') {
            $params['include_never_sold'] = in_array($a['include_never_sold'], [false, '0', 0, 'false', 'no'], true) ? '0' : '1';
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
