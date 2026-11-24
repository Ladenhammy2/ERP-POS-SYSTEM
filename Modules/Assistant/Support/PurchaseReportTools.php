<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Purchases Report (POS Reports → Purchases tab) — the assistant reads the
 * SAME endpoints the page does: KPI cards (PO count, total spent, paid,
 * outstanding, discounts, tax, shipping, avg PO) + line-item cost metrics
 * (gross cost, discounts, net cost, ordered vs received qty, fulfilment %)
 * + status/payment-status pies + top-5 suppliers/products, the trend line
 * chart (Spend/Paid/Net Cost/Outstanding), the five by-* breakdown tabs
 * and the PO-level Details grid.
 *
 * THE KEY RULE — everything is RECEIVED-BASIS: only stock that actually
 * arrived counts. Each line is prorated by received_qty ÷ ordered_qty, so
 * a half-received PO contributes half its value and a PO with nothing
 * received yet is excluded entirely (the page's whereHas received_qty>0).
 *
 * Formulas (mirror the page):
 *   spend / received_grand_total = Σ (line_total − invoice-discount share)
 *                                  × received ratio, per PO
 *   gross_cost = Σ(ordered_qty × unit_cost × ratio)
 *   net_cost   = Σ((net_cost − invoice-discount share) × ratio)
 *   outstanding = received value − paid to date
 *   payment_status = UNPAID | PARTIALLY_PAID | PAID (vs RECEIVED value,
 *                    not the ordered grand total)
 *   fulfilment_rate = total_received_qty ÷ total_ordered_qty × 100
 */
trait PurchaseReportTools
{
    private const PURCHASE_REPORT_TOOLS = [
        'purchases_report' => [
            'description' => 'The Purchases Report page top half — EVERY KPI card (PO count, total spent, paid, outstanding, discounts, tax, shipping, avg PO) PLUS the line-item cost block (gross cost, discounts, net cost, ordered vs received qty, fulfilment %) PLUS status and payment-status pie counts and the top-5 suppliers/products chart bars. All on a RECEIVED basis — only stock that actually arrived counts. Filter by date range, status, payment status, payment method, supplier, buyer, location. Answers "how much have we bought this month", "what do we still owe suppliers", "top suppliers", "fulfilment rate".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters on the PO order_date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'pending | ordered | partially_received | fully_received | cancelled'],
                'payment_status' => ['type' => 'string', 'description' => 'paid | partially_paid | unpaid — vs the RECEIVED value, not ordered total'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | bank_transfer | cheque | mobile_money — POs that have a payment with this method'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name or SP-… code'],
                'buyer' => ['type' => 'string', 'description' => 'Staff name — who created the PO'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.purchases',
            'handler' => 't_purchases_report',
        ],
        'purchases_report_trend' => [
            'description' => 'The Purchases Report line chart — four series (Spend, Paid, Net Cost, Outstanding) bucketed daily, weekly, monthly or yearly across a date range (defaults to the current full year). Every period on the axis is present — quiet periods show 0. Answers "spend by month", "payment trend per week", "outstanding over time".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — defaults to Jan 1 this year'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — defaults to Dec 31 this year'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'status' => ['type' => 'string'], 'payment_status' => ['type' => 'string'],
                'payment_method' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.purchases',
            'handler' => 't_purchases_report_trend',
        ],
        'purchases_report_breakdown' => [
            'description' => 'A Purchases Report breakdown tab — dimension: supplier | branch | payment_method | product | buyer. Supplier/branch/buyer rows carry PO count, total spent (received basis), paid and outstanding; payment-method rows count payment records with amounts; product rows carry ordered vs received qty, received rate %, avg unit cost, gross cost, discounts, net cost and line total. Answers "spend per supplier", "which branch buys most", "cash vs bank payments", "what we ordered vs actually got per product".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'supplier | branch | payment_method | product | buyer'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'payment_status' => ['type' => 'string'],
                'payment_method' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.purchases',
            'handler' => 't_purchases_report_breakdown',
        ],
        'purchases_report_details' => [
            'description' => 'The Purchases Report Details grid — the PO-level listing: PO number, order date, supplier, branch, creator, status, RECEIVED-basis grand total, paid, balance due, shipping. Sortable, paginated, same filters as the rest of the page. Answers "show me the orders behind that spend", "list unpaid POs".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string'], 'payment_status' => ['type' => 'string'],
                'payment_method' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'po_number | order_date | status | created_at'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.purchases',
            'handler' => 't_purchases_report_details',
        ],
    ];

    private const PO_STATUSES = ['PENDING', 'ORDERED', 'PARTIALLY_RECEIVED', 'FULLY_RECEIVED', 'CANCELLED'];
    private const PO_PAYMENT_STATUSES = ['PAID', 'PARTIALLY_PAID', 'UNPAID'];
    private const PO_PAYMENT_METHODS = ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_purchases_report(array $a): array
    {
        [$params, $err] = $this->purchaseReportParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\PurchaseReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/purchase-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_pos']} purchase order(s) with received goods: spent " . number_format($s['total_spent'], 2)
                . ', paid ' . number_format($s['total_paid'], 2)
                . ', outstanding ' . number_format($s['total_outstanding'], 2)
                . ', avg PO ' . number_format($s['avg_po_value'], 2)
                . ' — net cost ' . number_format($s['net_cost'], 2)
                . "; received {$s['total_received_qty']} of {$s['total_ordered_qty']} ordered units"
                . " ({$s['fulfilment_rate']}% fulfilment).",
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total POs (with received goods)', 'value' => $s['total_pos']],
                ['kpi' => 'Total Spent (received value)', 'value' => number_format($s['total_spent'], 2)],
                ['kpi' => 'Total Paid', 'value' => number_format($s['total_paid'], 2)],
                ['kpi' => 'Total Outstanding', 'value' => number_format($s['total_outstanding'], 2)],
                ['kpi' => 'Total Discount', 'value' => number_format($s['total_discount'], 2)],
                ['kpi' => 'Total Tax', 'value' => number_format($s['total_tax'], 2)],
                ['kpi' => 'Total Shipping', 'value' => number_format($s['total_shipping'], 2)],
                ['kpi' => 'Average PO Value', 'value' => number_format($s['avg_po_value'], 2)],
                ['kpi' => 'Gross Cost (items)', 'value' => number_format($s['gross_cost'], 2)],
                ['kpi' => 'Line + Invoice Discounts', 'value' => number_format($s['line_discounts'], 2)],
                ['kpi' => 'Net Cost', 'value' => number_format($s['net_cost'], 2)],
                ['kpi' => 'Ordered Qty', 'value' => $s['total_ordered_qty']],
                ['kpi' => 'Received Qty', 'value' => $s['total_received_qty']],
                ['kpi' => 'Fulfilment Rate', 'value' => $s['fulfilment_rate'] . '%'],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/purchase-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach (['status_distribution' => 'By status', 'payment_status_distribution' => 'By payment status', 'top_suppliers' => 'Top 5 suppliers', 'top_products' => 'Top 5 products (by ordered qty)'] as $key => $label) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $type = str_contains($key, 'distribution') ? 'number' : (str_contains($key, 'top_products') ? 'number' : 'currency');
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $type === 'currency' ? 'Spend' : (str_contains($key, 'top_products') ? 'Ordered qty' : 'Count'), $type)],
                        $rows
                    );
                }
            }
        }
        return $out;
    }

    private function t_purchases_report_trend(array $a): array
    {
        [$params, $err] = $this->purchaseReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseReportController::class)
            ->charts(Request::create('/api/purchase-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $periods = collect($trend)->first()['data'] ?? [];
        $rows = collect($periods)->map(function ($point, $i) use ($trend) {
            return [
                'period' => $point['label'],
                'spend' => (float) ($trend[0]['data'][$i]['value'] ?? 0),
                'paid' => (float) ($trend[1]['data'][$i]['value'] ?? 0),
                'net_cost' => (float) ($trend[2]['data'][$i]['value'] ?? 0),
                'outstanding' => (float) ($trend[3]['data'][$i]['value'] ?? 0),
            ];
        })->all();
        $nonZero = collect($rows)->filter(fn ($r) => $r['spend'] || $r['paid'] || $r['net_cost'] || $r['outstanding'])->count();
        return [
            'summary' => ucfirst($groupBy) . ' purchase trend — ' . count($rows) . ' period(s), ' . $nonZero . ' with activity.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('spend', 'Spend', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('net_cost', 'Net Cost', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_purchases_report_breakdown(array $a): array
    {
        [$params, $err] = $this->purchaseReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'supplier' => ['by-supplier', 'bySupplier'],
            'branch' => ['by-branch', 'byBranch'],
            'payment_method' => ['by-payment-method', 'byPaymentMethod'],
            'product' => ['by-product', 'byProduct'],
            'buyer' => ['by-buyer', 'byBuyer'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseReportController::class)
            ->{$method}(Request::create("/api/purchase-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'supplier' => [
                [$this->col('name', 'Supplier'), $this->col('code', 'Code'), $this->col('pos', 'POs', 'number'),
                    $this->col('spent', 'Spent (received)', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['supplier_name'], 'code' => $r['supplier_code'], 'pos' => $r['po_count'],
                    'spent' => $r['total_spent'], 'paid' => $r['total_paid'], 'outstanding' => $r['outstanding']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('pos', 'POs', 'number'),
                    $this->col('spent', 'Spent (received)', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'pos' => $r['po_count'],
                    'spent' => $r['total_spent'], 'paid' => $r['total_paid'], 'outstanding' => $r['outstanding']])->all(),
            ],
            'buyer' => [
                [$this->col('name', 'Buyer'), $this->col('pos', 'POs', 'number'),
                    $this->col('spent', 'Spent (received)', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['buyer_name'], 'pos' => $r['po_count'],
                    'spent' => $r['total_spent'], 'paid' => $r['total_paid'], 'outstanding' => $r['outstanding']])->all(),
            ],
            'payment_method' => [
                [$this->col('method', 'Payment Method'), $this->col('count', 'Payments', 'number'),
                    $this->col('amount', 'Amount Paid', 'currency')],
                $rows->map(fn ($r) => ['method' => $this->posLabel($r['payment_method_label']), 'count' => $r['payment_count'], 'amount' => $r['total_amount']])->all(),
            ],
            'product' => [
                [$this->col('name', 'Product'), $this->col('sku', 'SKU'), $this->col('category', 'Category'),
                    $this->col('ordered', 'Ordered', 'number'), $this->col('received', 'Received', 'number'),
                    $this->col('rate', 'Received %', 'percent'), $this->col('avg_cost', 'Avg Unit Cost', 'currency'),
                    $this->col('gross', 'Gross Cost', 'currency'), $this->col('discounts', 'Discounts', 'currency'),
                    $this->col('net', 'Net Cost', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['product_name'], 'sku' => $r['sku'], 'category' => $r['category'],
                    'ordered' => $r['total_ordered_qty'], 'received' => $r['total_received_qty'], 'rate' => $r['received_rate'] . '%',
                    'avg_cost' => $r['avg_unit_cost'], 'gross' => $r['gross_cost'], 'discounts' => $r['discounts'], 'net' => $r['net_cost']])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_purchases_report_details(array $a): array
    {
        [$params, $err] = $this->purchaseReportParams($a);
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseReportController::class)
            ->details(Request::create('/api/purchase-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($p) => [
            'po' => $p['po_number'], 'date' => $p['order_date'],
            'supplier' => $p['supplier']['name'] ?? '—',
            'branch' => $p['branch']['name'] ?? 'Head Office',
            'buyer' => $p['creator']['name'] ?? '—',
            'status' => $this->posLabel($p['status']), 'pay' => $this->posLabel($p['payment_status']),
            'total' => (float) $p['grand_total'], 'paid' => (float) $p['total_paid'], 'due' => (float) $p['balance_due'],
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' purchase order(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('po', 'PO #'), $this->col('date', 'Order Date', 'date'), $this->col('supplier', 'Supplier'),
                    $this->col('branch', 'Branch'), $this->col('buyer', 'Buyer'), $this->col('status', 'Status'),
                    $this->col('pay', 'Payment'), $this->col('total', 'Received Value', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('due', 'Balance', 'currency')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping — friendly refs → the controller's exact params
    // =====================================================================

    private function purchaseReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['status'])) {
            $status = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['status'])));
            if (! in_array($status, self::PO_STATUSES, true)) {
                return [null, ['summary' => 'PO status is one of: ' . $this->posLabelList(self::PO_STATUSES) . '.']];
            }
            $params['status'] = $status;
        }
        if (! empty($a['payment_status'])) {
            $ps = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['payment_status'])));
            if ($ps === 'PARTIAL') {
                $ps = 'PARTIALLY_PAID';
            }
            if (! in_array($ps, self::PO_PAYMENT_STATUSES, true)) {
                return [null, ['summary' => 'Payment status is paid, partially paid or unpaid (measured against the received value).']];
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
            if (! in_array($pm, self::PO_PAYMENT_METHODS, true)) {
                return [null, ['summary' => 'Payment method is one of: ' . $this->posLabelList(self::PO_PAYMENT_METHODS) . '.']];
            }
            $params['payment_method'] = $pm;
        }
        if (! empty($a['supplier'])) {
            $s = $this->resolveSupplierOrError(['supplier' => $a['supplier']]);
            if (is_array($s)) {
                return [null, $s];
            }
            $params['supplier_id'] = $s->id;
        }
        if (! empty($a['buyer'])) {
            $sp = $this->resolveSalesPerson(trim((string) $a['buyer']));
            if ($sp instanceof \Illuminate\Support\Collection) {
                return [null, ['summary' => "Several staff match '{$a['buyer']}': " . $sp->pluck('name')->implode(', ') . ' — which one?']];
            }
            if (! $sp) {
                return [null, ['summary' => "No staff member matching '{$a['buyer']}'."]];
            }
            $params['buyer_id'] = $sp->id;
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
