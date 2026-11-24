<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Batch & Expiry Report (POS Reports → Batch & Expiry tab) — the assistant
 * reads the SAME live product_batches queries the page does: KPI cards
 * (batch counts, on-hand qty, stock value at batch cost), the two pies
 * (batch count and stock value across the five expiry buckets), the
 * top-5 product lists, the 12-month expiry forecast, the by-product and
 * by-branch tables, and the batch-level Details grid.
 *
 * BUCKETS (vs today in the COMPANY timezone, mirroring the page):
 *   Expired        = expiry_date < today         (dead stock — write off)
 *   Expiring Soon  = today → +30 days            (the short-expiry window)
 *   Expiring Mid   = +30 → +90 days
 *   Safe           = > +90 days
 *   No Expiry      = NULL expiry_date
 * Derived batch status: DEPLETED = current_quantity ≤ 0; EXPIRED = stock
 * left AND dated in the past; ACTIVE = stock left AND (undated or future).
 * Value everywhere = Σ(current_quantity × unit_cost) — batch cost basis.
 */
trait BatchExpiryReportTools
{
    private const BATCH_EXPIRY_REPORT_TOOLS = [
        'batch_expiry_report' => [
            'description' => 'The Batch & Expiry Report top half — EVERY KPI card (total batches, on-hand qty, stock value at batch cost, active & no-expiry counts, EXPIRED batches/qty/value, expiring-soon batches/qty/value) PLUS both pies (batch count and stock value across the 5 buckets) PLUS the top-5 products by expiring-soon and by expired stock. Filter by expiry-date range, product, location, derived status (active/depleted/expired) or expiry bucket. Answers "how much stock is expired", "value of stock expiring this month", "which products have near-expiry batches".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters the EXPIRY date, not when stock arrived'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — expiry on or before'],
                'expiry_status' => ['type' => 'string', 'description' => 'expired | expiring_soon (≤30d) | expiring_mid (31–90d) | safe (>90d) | no_expiry'],
                'status' => ['type' => 'string', 'description' => 'Derived batch status: active | depleted (qty 0) | expired'],
                'product' => ['type' => 'string', 'description' => 'Product name or SKU'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.batch_expiry',
            'handler' => 't_batch_expiry_report',
        ],
        'batch_expiry_forecast' => [
            'description' => 'The 12-month expiry forecast bar chart — for each of the next 12 months: batches expiring, total units expiring and stock value at risk. Answers "what expires next quarter", "how much stock value expires in March".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — expiry-date filter'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'expiry_status' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'product' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.batch_expiry',
            'handler' => 't_batch_expiry_forecast',
        ],
        'batch_expiry_breakdown' => [
            'description' => 'A Batch & Expiry breakdown tab — dimension: product | branch. Per product: batch count, on-hand qty, stock value, NEAREST expiry date, expired qty, expiring-soon qty. Per branch: batch count, on-hand qty, stock value, expired qty, expiring-soon qty — which branch is sitting on dead/at-risk stock. Answers "which product has the most expiring stock", "which branch holds expired stock".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'product | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'expiry_status' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'product' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.batch_expiry',
            'handler' => 't_batch_expiry_breakdown',
        ],
        'batch_expiry_details' => [
            'description' => 'The Batch & Expiry Details grid — every batch: batch number, product + SKU + category, branch, manufacture date, expiry date, DAYS LEFT (computed vs company today — negative = past), expiry status label (Expired / Expiring Soon / Expiring Mid / Safe / No Expiry), initial vs current qty, consumed %, unit cost, stock value, derived status. Search matches batch no, product, SKU, category or branch. Sortable, paginated. Answers "list the expired batches", "which batches of Amoxicillin are left", "what expires in the next 30 days".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Batch number, product, SKU, category or branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — expiry on or after'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — expiry on or before'],
                'expiry_status' => ['type' => 'string', 'description' => 'expired | expiring_soon | expiring_mid | safe | no_expiry'],
                'status' => ['type' => 'string', 'description' => 'active | depleted | expired'],
                'product' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'batch_number | product | branch | mfg_date | expiry_date | days_until_expiry | initial_quantity | current_quantity | unit_cost | status'],
                'direction' => ['type' => 'string', 'description' => 'asc (default — soonest expiry first) | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.batch_expiry',
            'handler' => 't_batch_expiry_details',
        ],
    ];

    private const BATCH_DERIVED_STATUSES = ['ACTIVE', 'DEPLETED', 'EXPIRED'];
    private const EXPIRY_BUCKETS = ['expired', 'expiring_soon', 'expiring_mid', 'safe', 'no_expiry'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_batch_expiry_report(array $a): array
    {
        [$params, $err] = $this->batchExpiryParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\BatchExpiryReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/batch-expiry-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_batches']} batch(es) — {$s['total_current_quantity']} units worth " . number_format($s['total_stock_value'], 2)
                . " at cost. EXPIRED: {$s['expired_batches']} batch(es), {$s['expired_quantity']} units, " . number_format($s['expired_stock_value'], 2)
                . " — write-off candidates. Expiring soon (≤30d): {$s['expiring_soon_batches']} batch(es), {$s['expiring_soon_quantity']} units, " . number_format($s['expiring_soon_stock_value'], 2) . '.',
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total Batches', 'value' => $s['total_batches']],
                ['kpi' => 'Total On-hand Qty', 'value' => $s['total_current_quantity']],
                ['kpi' => 'Total Stock Value (at cost)', 'value' => number_format($s['total_stock_value'], 2)],
                ['kpi' => 'Active Batches (undated or future)', 'value' => $s['active_batches']],
                ['kpi' => 'No-Expiry Batches', 'value' => $s['no_expiry_batches']],
                ['kpi' => 'Expired — batches / qty / value', 'value' => "{$s['expired_batches']} / {$s['expired_quantity']} / " . number_format($s['expired_stock_value'], 2)],
                ['kpi' => 'Expiring ≤30d — batches / qty / value', 'value' => "{$s['expiring_soon_batches']} / {$s['expiring_soon_quantity']} / " . number_format($s['expiring_soon_stock_value'], 2)],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/batch-expiry-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'status_distribution' => ['By expiry bucket (batch count)', 'number', 'Batches'],
                'value_distribution' => ['By expiry bucket (stock value)', 'currency', 'Value'],
                'top_expiring_soon' => ['Top products expiring ≤30d', 'number', 'Qty'],
                'top_expired' => ['Top expired products', 'number', 'Qty'],
            ] as $key => [$label, $type, $valueLabel]) {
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

    private function t_batch_expiry_forecast(array $a): array
    {
        [$params, $err] = $this->batchExpiryParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\BatchExpiryReportController::class)
            ->charts(Request::create('/api/batch-expiry-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $forecast = $res->getData(true)['data']['monthly_forecast'] ?? [];
        $rows = collect($forecast)->map(fn ($r) => [
            'month' => $r['label'], 'batches' => $r['batch_count'],
            'qty' => (float) $r['value'], 'value' => (float) $r['stock_value'],
        ])->all();
        $atRisk = collect($rows)->sum('value');
        return [
            'summary' => 'Next-12-months expiry forecast — ' . collect($rows)->filter(fn ($r) => $r['qty'] > 0)->count()
                . ' month(s) with expiries, ' . number_format($atRisk, 2) . ' of stock value expiring in the window.',
            'table' => self::tbl(
                [$this->col('month', 'Month'), $this->col('batches', 'Batches', 'number'),
                    $this->col('qty', 'Units Expiring', 'number'), $this->col('value', 'Stock Value at Risk', 'currency')],
                $rows
            ),
            'data' => ['forecast' => $forecast],
        ];
    }

    private function t_batch_expiry_breakdown(array $a): array
    {
        [$params, $err] = $this->batchExpiryParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'product' => ['by-product', 'byProduct'],
            'branch' => ['by-branch', 'byBranch'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is product or branch.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\BatchExpiryReportController::class)
            ->{$method}(Request::create("/api/batch-expiry-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = $dim === 'product'
            ? [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('batches', 'Batches', 'number'), $this->col('qty', 'On-hand', 'number'),
                    $this->col('value', 'Stock Value', 'currency'), $this->col('nearest', 'Nearest Expiry', 'date'),
                    $this->col('expired', 'Expired Qty', 'number'), $this->col('soon', 'Expiring ≤30d', 'number')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'category' => $r['category'],
                    'batches' => $r['batch_count'], 'qty' => $r['total_current_quantity'], 'value' => $r['total_stock_value'],
                    'nearest' => $r['nearest_expiry_date'] ?? '—', 'expired' => $r['expired_quantity'], 'soon' => $r['expiring_soon_quantity']])->all(),
            ]
            : [
                [$this->col('name', 'Branch'), $this->col('batches', 'Batches', 'number'),
                    $this->col('qty', 'On-hand', 'number'), $this->col('value', 'Stock Value', 'currency'),
                    $this->col('expired', 'Expired Qty', 'number'), $this->col('soon', 'Expiring ≤30d', 'number')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'batches' => $r['batch_count'],
                    'qty' => $r['total_current_quantity'], 'value' => $r['total_stock_value'],
                    'expired' => $r['expired_quantity'], 'soon' => $r['expiring_soon_quantity']])->all(),
            ];

        return [
            'summary' => ucfirst($dim) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_batch_expiry_details(array $a): array
    {
        [$params, $err] = $this->batchExpiryParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\BatchExpiryReportController::class)
            ->details(Request::create('/api/batch-expiry-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($b) => [
            'batch' => $b['batch_number'], 'product' => $b['product']['name'] ?? '—',
            'sku' => $b['product']['sku'] ?? '—',
            'branch' => $b['branch']['name'] ?? 'Head Office',
            'mfg' => $b['mfg_date'], 'expiry' => $b['expiry_date'],
            'days' => $b['days_until_expiry'] ?? '—',
            'bucket' => $b['expiry_status_label'],
            'initial' => (float) $b['initial_quantity'], 'current' => (float) $b['current_quantity'],
            'consumed' => $b['consumed_percentage'] . '%',
            'cost' => (float) $b['unit_cost'], 'value' => (float) $b['stock_value'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' batch(es) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . ' (sorted soonest-expiry first by default).',
            'table' => self::tbl(
                [$this->col('batch', 'Batch'), $this->col('product', 'Product'), $this->col('sku', 'SKU'),
                    $this->col('branch', 'Branch'), $this->col('mfg', 'Mfg', 'date'), $this->col('expiry', 'Expiry', 'date'),
                    $this->col('days', 'Days Left', 'number'), $this->col('bucket', 'Expiry Status'),
                    $this->col('initial', 'Initial', 'number'), $this->col('current', 'Current', 'number'),
                    $this->col('consumed', 'Consumed'), $this->col('cost', 'Unit Cost', 'currency'),
                    $this->col('value', 'Stock Value', 'currency')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function batchExpiryParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['expiry_status'])) {
            $es = mb_strtolower(str_replace(['-', ' '], '_', trim((string) $a['expiry_status'])));
            if (! in_array($es, self::EXPIRY_BUCKETS, true)) {
                return [null, ['summary' => 'expiry_status is one of: ' . $this->posLabelList(self::EXPIRY_BUCKETS) . '.']];
            }
            $params['expiry_status'] = $es;
        }
        if (! empty($a['status'])) {
            $st = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['status'])));
            if (! in_array($st, self::BATCH_DERIVED_STATUSES, true)) {
                return [null, ['summary' => 'Batch status is active, depleted or expired (it is derived — not a stored column).']];
            }
            $params['status'] = $st;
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
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }
}
