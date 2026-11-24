<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Adjustment Report (POS Reports → Adjustment tab) — the assistant reads
 * the SAME endpoints the page does: the KPI cards (adjustments, line
 * items, products affected, qty added/removed, net change, draft/posted/
 * cancelled counts, this month), the charts (reason pie, added-vs-removed
 * pie, top products, the document-count trend), the three breakdown tabs
 * (reason | branch | product) and the line-level Details grid.
 *
 * Semantics the model must explain correctly:
 *   - Quantities aggregate stock_adjustment_ITEMS (each line's
 *     adjusted_quantity); counts aggregate HEADERS (documents). One
 *     adjustment with 3 lines counts once in total_adjustments but three
 *     times in total_line_items / the reason pie.
 *   - net_quantity_change = added − removed: a write-off-heavy period is
 *     NEGATIVE.
 *   - Status counts, "this month" and the TREND come from a header-level
 *     query that honours only date/branch/status — the item-level
 *     product/reason/direction filters do NOT narrow them.
 *   - The Details grid is LINE-level: one row per item showing
 *     current_quantity → ±adjusted_quantity → new_quantity (stock before
 *     → change → stock after).
 *   - Status is lowercase draft|posted|cancelled; direction is
 *     ADD|SUBTRACT; reasons are DAMAGED|EXPIRED|FOUND|SHRINKAGE|
 *     INTERNAL_USE|CORRECTION.
 */
trait AdjustmentReportTools
{
    private const ADJUSTMENT_REPORT_TOOLS = [
        'adjustment_report' => [
            'description' => 'The Adjustment Report top half — EVERY KPI card (total adjustments, line items, products affected, qty added, qty removed, NET quantity change, draft/posted/cancelled counts, adjustments this month) PLUS the reason pie, the added-vs-removed quantity pie, the top-5 adjusted products and the document-count trend. Filter by adjustment-date range, location, status, reason, direction or product. Answers "how much stock did we write off", "what is net stock change this quarter", "which reasons dominate our adjustments".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters the ADJUSTMENT date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'status' => ['type' => 'string', 'description' => 'draft | posted | cancelled'],
                'reason' => ['type' => 'string', 'description' => 'damaged | expired | found | shrinkage | internal_use | correction'],
                'direction' => ['type' => 'string', 'description' => 'add (stock in) | subtract (write-off/out)'],
                'product' => ['type' => 'string', 'description' => 'Product name or SKU'],
            ],
            'permission' => 'pos_reports.adjustment',
            'handler' => 't_adjustment_report',
        ],
        'adjustment_report_trend' => [
            'description' => 'The Adjustment Report trend — the COUNT of adjustment documents per period, bucketed daily, weekly, monthly or yearly (defaults to the current full year, zero-filled periods, honouring only date/branch/status filters). Answers "adjustments per month", "weekly write-off documents".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'location' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'reason' => ['type' => 'string'], 'direction' => ['type' => 'string'], 'product' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.adjustment',
            'handler' => 't_adjustment_report_trend',
        ],
        'adjustment_report_breakdown' => [
            'description' => 'An Adjustment Report breakdown tab — dimension: reason | branch | product. Reason rows carry line count + added/removed/net qty; branch and product rows carry adjustment count + added/removed/net qty. Answers "which reason burns the most stock", "which branch adjusts most", "which products keep getting written off".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'reason | branch | product'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'reason' => ['type' => 'string'], 'direction' => ['type' => 'string'], 'product' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.adjustment',
            'handler' => 't_adjustment_report_breakdown',
        ],
        'adjustment_report_details' => [
            'description' => 'The Adjustment Report Details grid — every adjustment LINE: reference #, date, branch, product + SKU, batch, direction (ADD = added / SUBTRACT = removed), reason, stock before (current qty) → adjusted qty → stock after (new qty), header status, creator, notes. Search matches reference, product, SKU, batch, branch, creator, reason or notes. Sortable, paginated, same filters. Answers "list the damage write-offs", "show the lines inside that total", "who adjusted Paracetamol".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Reference, product, SKU, batch, branch, creator, reason or notes'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string'], 'status' => ['type' => 'string'],
                'reason' => ['type' => 'string'], 'direction' => ['type' => 'string'], 'product' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'reference_no | adjustment_date | branch | product_name | batch_number | direction | reason | current_quantity | adjusted_quantity | new_quantity | status | created_by'],
                'direction_sort' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.adjustment',
            'handler' => 't_adjustment_report_details',
        ],
    ];

    private const ADJ_REPORT_STATUSES = ['draft', 'posted', 'cancelled'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_adjustment_report(array $a): array
    {
        [$params, $err] = $this->adjustmentReportParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\AdjustmentReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/adjustment-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_adjustments']} adjustment(s) across {$s['total_line_items']} line(s) touching {$s['total_products_affected']} product(s)"
                . ' — ' . number_format($s['total_added_qty'], 2) . ' added vs ' . number_format($s['total_removed_qty'], 2) . ' removed'
                . ' (net ' . number_format($s['net_quantity_change'], 2) . ')'
                . " — {$s['posted_count']} posted / {$s['draft_count']} draft / {$s['cancelled_count']} cancelled, {$s['adjustments_this_month']} this month.",
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total Adjustments', 'value' => $s['total_adjustments']],
                ['kpi' => 'Line Items', 'value' => $s['total_line_items']],
                ['kpi' => 'Products Affected', 'value' => $s['total_products_affected']],
                ['kpi' => 'Qty Added', 'value' => number_format($s['total_added_qty'], 2)],
                ['kpi' => 'Qty Removed', 'value' => number_format($s['total_removed_qty'], 2)],
                ['kpi' => 'Net Quantity Change', 'value' => number_format($s['net_quantity_change'], 2)],
                ['kpi' => 'Draft / Posted / Cancelled', 'value' => "{$s['draft_count']} / {$s['posted_count']} / {$s['cancelled_count']}"],
                ['kpi' => 'Adjustments This Month', 'value' => $s['adjustments_this_month']],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/adjustment-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'reason_distribution' => ['By reason', 'Line Items'],
                'direction_distribution' => ['Direction (qty)', 'Qty'],
                'top_products' => ['Top adjusted products', 'Qty'],
            ] as $key => [$label, $valueLabel]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, 'number')],
                        $rows
                    );
                }
            }
            $trend = collect($c['trend'][0]['data'] ?? [])->map(fn ($p) => [
                'period' => $p['label'], 'adjustments' => (int) $p['value'],
            ])->all();
            if ($trend) {
                $out['table_trend'] = self::tbl(
                    [$this->col('period', 'Period'), $this->col('adjustments', 'Adjustments', 'number')],
                    $trend
                );
            }
        }
        return $out;
    }

    private function t_adjustment_report_trend(array $a): array
    {
        [$params, $err] = $this->adjustmentReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\AdjustmentReportController::class)
            ->charts(Request::create('/api/adjustment-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $rows = collect($trend[0]['data'] ?? [])->map(fn ($p) => [
            'period' => $p['label'], 'adjustments' => (int) $p['value'],
        ])->all();
        return [
            'summary' => ucfirst($groupBy) . ' adjustment-count trend — ' . count($rows) . ' period(s), '
                . collect($rows)->filter(fn ($r) => $r['adjustments'] > 0)->count() . ' with documents.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('adjustments', 'Adjustments', 'number')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_adjustment_report_breakdown(array $a): array
    {
        [$params, $err] = $this->adjustmentReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'reason' => ['by-reason', 'byReason'],
            'branch' => ['by-branch', 'byBranch'],
            'product' => ['by-product', 'byProduct'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\AdjustmentReportController::class)
            ->{$method}(Request::create("/api/adjustment-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'reason' => [
                [$this->col('reason', 'Reason'), $this->col('lines', 'Line Items', 'number'),
                    $this->col('added', 'Added Qty', 'number'), $this->col('removed', 'Removed Qty', 'number'),
                    $this->col('net', 'Net Qty', 'number')],
                $rows->map(fn ($r) => ['reason' => $r['reason_label'], 'lines' => $r['line_count'],
                    'added' => $r['total_added_qty'], 'removed' => $r['total_removed_qty'], 'net' => $r['net_qty']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('code', 'Code'), $this->col('count', 'Adjustments', 'number'),
                    $this->col('added', 'Added Qty', 'number'), $this->col('removed', 'Removed Qty', 'number'),
                    $this->col('net', 'Net Qty', 'number')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'code' => $r['branch_code'], 'count' => $r['adjustment_count'],
                    'added' => $r['total_added_qty'], 'removed' => $r['total_removed_qty'], 'net' => $r['net_qty']])->all(),
            ],
            'product' => [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('count', 'Adjustments', 'number'),
                    $this->col('added', 'Added Qty', 'number'), $this->col('removed', 'Removed Qty', 'number'),
                    $this->col('net', 'Net Qty', 'number')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'count' => $r['adjustment_count'],
                    'added' => $r['total_added_qty'], 'removed' => $r['total_removed_qty'], 'net' => $r['net_qty']])->all(),
            ],
        };

        return [
            'summary' => ucfirst($dim) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_adjustment_report_details(array $a): array
    {
        [$params, $err] = $this->adjustmentReportParams($a);
        if ($err) {
            return $err;
        }
        if (! empty($a['search'])) {
            $params['search'] = $a['search'];
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $a['sort'];
            $params['dir'] = mb_strtolower((string) ($a['direction_sort'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        }
        if (! empty($a['page'])) {
            $params['page'] = max(1, (int) $a['page']);
        }
        if (! empty($a['per_page'])) {
            $params['per_page'] = min(100, max(1, (int) $a['per_page']));
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\AdjustmentReportController::class)
            ->details(Request::create('/api/adjustment-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($i) => [
            'ref' => $i['reference_no'], 'date' => $i['adjustment_date'],
            'branch' => $i['branch'] ?? 'Head Office',
            'product' => $i['product_name'] ?? '—', 'sku' => $i['sku'] ?? '—',
            'batch' => $i['batch_number'] ?? '—',
            'direction' => $this->posLabel($i['direction']), 'reason' => $this->posLabel($i['reason']),
            'before' => (float) $i['current_quantity'],
            'adjusted' => (float) $i['adjusted_quantity'],
            'after' => (float) $i['new_quantity'],
            'status' => $this->posLabel($i['status']), 'created_by' => $i['created_by'] ?? '—',
            'notes' => $i['notes'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' adjustment line(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('ref', 'Reference #'), $this->col('date', 'Date', 'date'), $this->col('branch', 'Branch'),
                    $this->col('product', 'Product'), $this->col('sku', 'SKU'), $this->col('batch', 'Batch'),
                    $this->col('direction', 'Direction'), $this->col('reason', 'Reason'),
                    $this->col('before', 'Before', 'number'), $this->col('adjusted', 'Adjusted', 'number'),
                    $this->col('after', 'After', 'number'), $this->col('status', 'Status'),
                    $this->col('created_by', 'Created By'), $this->col('notes', 'Notes')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function adjustmentReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $st = mb_strtolower(trim((string) $a['status']));
            if (! in_array($st, self::ADJ_REPORT_STATUSES, true)) {
                return [null, ['summary' => 'Adjustment status is ' . $this->posLabelList(self::ADJ_REPORT_STATUSES) . '.']];
            }
            $params['status'] = $st;
        }
        if (! empty($a['reason'])) {
            $r = $this->adjustmentReason($a['reason']);
            if (! $r) {
                return [null, ['summary' => 'Reason is one of: damaged, expired, found, shrinkage, internal_use, correction.']];
            }
            $params['reason'] = $r;
        }
        if (! empty($a['direction'])) {
            $d = $this->adjustmentDirection($a['direction']);
            if (! $d) {
                return [null, ['summary' => 'Direction is add or subtract.']];
            }
            $params['direction'] = $d;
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
