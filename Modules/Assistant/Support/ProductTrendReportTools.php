<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Trending Products Report (POS Reports → Product Trend tab) — the
 * assistant reads the SAME endpoints the page does: the six KPI cards
 * (products tracked, rising, falling, new, lost, stable), the top-gainer
 * banner, every chart (direction pie, top-10 gainers/losers bars, top-5
 * velocity lines), the sortable items grid and the by-category/by-brand
 * rollups.
 *
 * Semantics the model must explain correctly:
 *   - TWO WINDOWS — the selected [date_from, date_to] (default: the last
 *     30 days) is the CURRENT window; the equal-length window immediately
 *     before it is the PRIOR one. Every "change" number is current-minus-
 *     prior over the SAME product set.
 *   - Only LIVE sales count (COMPLETED / PARTIALLY_RETURNED /
 *     FULLY_RETURNED), bucketed on sale_date.
 *   - Direction: NEW = sold in current but not prior; LOST = sold in
 *     prior but not current; otherwise pct = (cur − prior)/prior × 100 —
 *     ≥ +25% RISING, ≤ −25% FALLING, between = STABLE. trend_pct is NULL
 *     when there is no prior baseline (NEW products).
 *   - velocity = qty_current ÷ window days (units per day).
 *   - revenue_current = Σ(item net_base − invoice-discount share) in the
 *     current window — after both discount layers, BEFORE tax.
 *   - on_hand = current stock (master_product_stocks), narrowed to the
 *     branch when a location filter is set — a RISING product with
 *     on_hand ≤ 0 is the page's stock-out warning.
 */
trait ProductTrendReportTools
{
    private const PRODUCT_TREND_REPORT_TOOLS = [
        'product_trend_report' => [
            'description' => 'The Trending Products Report top half — EVERY KPI card (products tracked, rising, falling, new, lost, stable counts) PLUS the top-gainer banner and overall volume change PLUS every chart: the trend-direction pie, the top-10 gainers and losers bars, and the top-5 sales-velocity lines (qty per period, zero-filled). The selected range is the CURRENT window, compared against the equal-length window immediately before it. Filter by sale-date range, product, category, brand, location; group_by buckets the velocity lines. Answers "which products are trending up", "what stopped selling", "top gainers this month vs last", "is X gaining momentum".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — current window start (default: 29 days before date_to); the PRIOR window is the equal-length period immediately before this date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — current window end (default: today)'],
                'product' => ['type' => 'string', 'description' => 'Product name or SKU'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'group_by' => ['type' => 'string', 'description' => 'daily (default) | weekly | monthly | yearly — buckets the velocity lines'],
            ],
            'permission' => 'pos_reports.product_trend',
            'handler' => 't_product_trend_report',
        ],
        'product_trend_items' => [
            'description' => 'The Trending Products grid — every product sold across the window pair: product, SKU, category, brand, qty current vs prior window, change, change %, units/day velocity, current-window revenue, on-hand stock, last sale date and the direction badge (RISING ≥ +25%, FALLING ≤ −25%, STABLE between, NEW = sold now but not before, LOST = sold before but not now). Searchable, sortable, paginated — default sort is biggest qty gain first. Answers "list the falling products", "velocity of X", "which products are new this month", "risers that are out of stock".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — current window start'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — current window end'],
                'direction' => ['type' => 'string', 'description' => 'rising | stable | falling | new | lost — the page\'s direction filter/tabs'],
                'product' => ['type' => 'string', 'description' => 'Product name or SKU'],
                'category' => ['type' => 'string', 'description' => 'Product category name'],
                'brand' => ['type' => 'string', 'description' => 'Product brand name'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Matches product name, SKU, category or brand'],
                'sort' => ['type' => 'string', 'description' => 'product_name | category | brand | qty_current | qty_prior | qty_change | trend_pct | velocity | revenue_current | on_hand | last_sale_date | direction (default qty_change)'],
                'order' => ['type' => 'string', 'description' => 'asc | desc (default desc)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.product_trend',
            'handler' => 't_product_trend_items',
        ],
        'product_trend_report_breakdown' => [
            'description' => 'A Trending Products breakdown tab — dimension: category | brand. Each row rolls up that group\'s products tracked, rising/falling/new counts, qty current vs prior window, change, change % and current-window revenue. Products without a group land in "Uncategorized" / "No Brand". Answers "which category is losing momentum", "brand-level trend", "which category is rising fastest".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'category | brand'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — current window start'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — current window end'],
                'product' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.product_trend',
            'handler' => 't_product_trend_report_breakdown',
        ],
    ];

    private const TREND_DIRECTIONS = ['RISING', 'STABLE', 'FALLING', 'NEW', 'LOST'];
    private const TREND_GROUP_BYS = ['daily', 'weekly', 'monthly', 'yearly'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_product_trend_report(array $a): array
    {
        [$params, $err] = $this->productTrendParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['group_by'])) {
            $groupBy = mb_strtolower(trim((string) $a['group_by']));
            if (! in_array($groupBy, self::TREND_GROUP_BYS, true)) {
                return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
            }
            $params['group_by'] = $groupBy;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\ProductTrendReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/product-trend-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['products_tracked']} product(s) tracked — {$s['current_from']} → {$s['current_to']} ({$s['window_days']}d) vs prior {$s['prior_from']} → {$s['prior_to']}: "
                . "{$s['rising_count']} rising, {$s['falling_count']} falling, {$s['stable_count']} stable, {$s['new_count']} new, {$s['lost_count']} lost. "
                . 'Volume ' . number_format($s['total_qty_current'], 0) . ' vs ' . number_format($s['total_qty_prior'], 0) . ' units'
                . ($s['overall_change_pct'] !== null ? ' (' . number_format($s['overall_change_pct'], 1) . '%)' : '')
                . ($s['top_gainer'] ? "; top gainer {$s['top_gainer']} (+" . number_format($s['top_gainer_change'], 0) . ' units)' : '') . '.',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Products Tracked', 'value' => $s['products_tracked']],
                ['kpi' => 'Rising', 'value' => $s['rising_count']],
                ['kpi' => 'Falling', 'value' => $s['falling_count']],
                ['kpi' => 'Stable', 'value' => $s['stable_count']],
                ['kpi' => 'New', 'value' => $s['new_count']],
                ['kpi' => 'Lost', 'value' => $s['lost_count']],
                ['kpi' => 'Total Qty — current window', 'value' => number_format($s['total_qty_current'], 0)],
                ['kpi' => 'Total Qty — prior window', 'value' => number_format($s['total_qty_prior'], 0)],
                ['kpi' => 'Overall Change', 'value' => $s['overall_change_pct'] !== null ? number_format($s['overall_change_pct'], 1) . '%' : '— (no prior baseline)'],
                ['kpi' => 'Top Gainer', 'value' => $s['top_gainer'] ? "{$s['top_gainer']} (+" . number_format($s['top_gainer_change'], 0) . ' units)' : '—'],
                ['kpi' => 'Windows', 'value' => "{$s['current_from']} → {$s['current_to']} vs {$s['prior_from']} → {$s['prior_to']} ({$s['window_days']}d each)"],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        // Pies + gainer/loser bars + velocity lines from the charts endpoint.
        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/product-trend-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'direction_distribution' => ['Direction', 'Products', 'number'],
                'top_gainers' => ['Top gainers (product)', 'Units Gained', 'number'],
                'top_losers' => ['Top losers (product)', 'Units Lost', 'number'],
            ] as $key => [$label, $valueLabel, $type]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, $type)],
                        $rows
                    );
                }
            }

            // Velocity lines pivoted to one row per period, one column per
            // top-5 product — exactly what the line chart draws.
            $series = $c['velocity_trend'] ?? [];
            if ($series) {
                $cols = [$this->col('period', 'Period')];
                foreach ($series as $i => $ser) {
                    $cols[] = $this->col('s' . $i, $ser['name'] ?? "Product {$i}", 'number');
                }
                $vRows = [];
                foreach (($series[0]['data'] ?? []) as $idx => $point) {
                    $row = ['period' => $point['label']];
                    foreach ($series as $i => $ser) {
                        $row['s' . $i] = (float) ($ser['data'][$idx]['value'] ?? 0);
                    }
                    $vRows[] = $row;
                }
                $out['table_velocity_trend'] = self::tbl($cols, $vRows);
            }
            $out['data']['charts'] = $c;
        }
        return $out;
    }

    private function t_product_trend_items(array $a): array
    {
        [$params, $err] = $this->productTrendParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['direction'])) {
            $d = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['direction'])));
            if (! in_array($d, self::TREND_DIRECTIONS, true)) {
                return ['summary' => 'direction is one of: ' . $this->posLabelList(self::TREND_DIRECTIONS) . '.'];
            }
            $params['direction'] = $d;
        }
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            // The controller's sort-direction param is 'dir' — 'direction'
            // is already the trend badge filter on this report.
            $params['dir'] = mb_strtolower((string) ($a['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductTrendReportController::class)
            ->items(Request::create('/api/product-trend-reports/items', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($r) => [
            'product' => $r['product_name'], 'sku' => $r['sku'],
            'category' => $r['category'], 'brand' => $r['brand'],
            'qty_cur' => (float) $r['qty_current'], 'qty_prior' => (float) $r['qty_prior'],
            'change' => (float) $r['qty_change'],
            'pct' => $r['trend_pct'] === null ? '—' : number_format((float) $r['trend_pct'], 1) . '%',
            'velocity' => (float) $r['velocity'], 'revenue' => (float) $r['revenue_current'],
            'on_hand' => (float) $r['on_hand'], 'last_sale' => $r['last_sale_date'] ?? '—',
            'trend' => $this->posLabel($r['direction']),
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' product(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1)
                . ' (default sort: biggest qty gain first).',
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('category', 'Category'), $this->col('brand', 'Brand'),
                    $this->col('qty_cur', 'Qty (Cur)', 'number'), $this->col('qty_prior', 'Qty (Prior)', 'number'),
                    $this->col('change', 'Change', 'number'), $this->col('pct', 'Change %'),
                    $this->col('velocity', 'Units/Day', 'number'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('on_hand', 'On Hand', 'number'), $this->col('last_sale', 'Last Sale', 'date'),
                    $this->col('trend', 'Trend')],
                $rows->all()
            ),
            'data' => $this->posTranslateDeep($page),
        ];
    }

    private function t_product_trend_report_breakdown(array $a): array
    {
        [$params, $err] = $this->productTrendParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'category' => ['by-category', 'byCategory'],
            'brand' => ['by-brand', 'byBrand'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProductTrendReportController::class)
            ->{$method}(Request::create("/api/product-trend-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        $cols = [$this->col('name', ucfirst($dim)), $this->col('products', 'Products', 'number'),
            $this->col('rising', 'Rising', 'number'), $this->col('falling', 'Falling', 'number'),
            $this->col('new', 'New', 'number'), $this->col('qty_cur', 'Qty (Cur)', 'number'),
            $this->col('qty_prior', 'Qty (Prior)', 'number'), $this->col('change', 'Change', 'number'),
            $this->col('pct', 'Change %'), $this->col('revenue', 'Revenue', 'currency')];
        $tableRows = $rows->map(fn ($r) => [
            'name' => $r['name'], 'products' => $r['products_tracked'],
            'rising' => $r['rising_count'], 'falling' => $r['falling_count'], 'new' => $r['new_count'],
            'qty_cur' => (float) $r['qty_current'], 'qty_prior' => (float) $r['qty_prior'],
            'change' => (float) $r['qty_change'],
            'pct' => $r['change_pct'] === null ? '—' : number_format((float) $r['change_pct'], 1) . '%',
            'revenue' => (float) $r['revenue_current'],
        ])->all();

        return [
            'summary' => ucfirst($dim) . ' trend breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function productTrendParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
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
            [$id, $e] = $this->trendCatalogRef(trim((string) $a['category']), \App\Models\POSbot\ProductCategory::class, 'category');
            if ($e) {
                return [null, $e];
            }
            $params['category_id'] = $id;
        }
        if (! empty($a['brand'])) {
            [$id, $e] = $this->trendCatalogRef(trim((string) $a['brand']), \App\Models\POSbot\ProductBrand::class, 'brand');
            if ($e) {
                return [null, $e];
            }
            $params['brand_id'] = $id;
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }

    /**
     * Category/brand name fragment → id (same like-match + ambiguity rules
     * the sales report tools apply). Returns [id, null] or [null, error].
     */
    private function trendCatalogRef(string $ref, string $model, string $label): array
    {
        $hits = $model::query()->where('name', 'like', '%' . $ref . '%')->orderBy('name')->limit(2)->get();
        if ($hits->isEmpty()) {
            return [null, ['summary' => "No product {$label} matching '{$ref}'."]];
        }
        if ($hits->count() > 1) {
            return [null, ['summary' => "Several product {$label}s match '{$ref}': " . $hits->pluck('name')->implode(', ') . ' — which one?']];
        }
        return [$hits->first()->id, null];
    }
}
