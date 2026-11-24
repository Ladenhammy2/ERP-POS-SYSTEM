<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Purchase Payment Report (POS Reports → Purchase Payments tab) — the
 * assistant reads the SAME endpoints the page does: the KPI cards
 * (payment count, total paid, average payment, this month + the
 * received-basis payables block: PO count, ordered value, paid,
 * outstanding, paid/partial/unpaid counts), the charts (paid trend,
 * method pie, AP AGING buckets, top suppliers owed), the four breakdown
 * tabs, the Outstanding (open payables) tab and the payment-level
 * Details grid.
 *
 * Two semantics the model must explain correctly:
 *   - PAYMENT-DATE timing — filters and trend bucket on payment_date:
 *     money OUT. A PO ordered in March paid in April lands in April
 *     here, and in March on the Purchases Report.
 *   - RECEIVED-basis payables — outstanding/aging uses
 *     received_balance_due (money owed for goods actually delivered);
 *     undelivered POs are not debt. Aging buckets = days since order_date
 *     (0-30 / 31-60 / 61-90 / 90+).
 */
trait PurchasePaymentReportTools
{
    private const PURCHASE_PAYMENT_REPORT_TOOLS = [
        'purchase_payments_report' => [
            'description' => 'The Purchase Payments Report top half — EVERY KPI card (payment count, total paid, average payment, paid this month) PLUS the payables block (PO count, received value ordered, paid, OUTSTANDING, fully/partially/unpaid counts) PLUS the method pie, the AP aging buckets and top suppliers owed. Filter by payment-date range, method, supplier, buyer, location. Answers "what did we pay suppliers this month", "how much do we owe", "payment split cash vs bank".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters PAYMENT date (when money left), not order date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | bank_transfer | cheque | mobile_money'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name or SP-… code'],
                'buyer' => ['type' => 'string', 'description' => 'Staff name — who created the PO'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.purchase_payment',
            'handler' => 't_purchase_payments_report',
        ],
        'purchase_payments_trend' => [
            'description' => 'The Purchase Payments trend chart — total paid per period bucketed daily, weekly, monthly or yearly (defaults to the current full year, every period present with zero-fill). Answers "payments by month", "weekly payout trend".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'payment_method' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.purchase_payment',
            'handler' => 't_purchase_payments_trend',
        ],
        'purchase_payments_breakdown' => [
            'description' => 'A Purchase Payments breakdown tab — dimension: supplier | payment_method | buyer | branch. Supplier rows carry payment count, total paid and last payment date; method rows carry count, amount and % share of all payments; buyer/branch rows carry count and total paid. Answers "who did we pay most", "cash vs bank share", "which branch paid most".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'supplier | payment_method | buyer | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.purchase_payment',
            'handler' => 't_purchase_payments_breakdown',
        ],
        'purchase_payments_outstanding' => [
            'description' => 'The Outstanding tab — every open payable: PO number, order date, supplier, branch, buyer, RECEIVED value, paid, BALANCE DUE, payment status, days outstanding and the aging bucket (0-30 / 31-60 / 61-90 / 90+ days from order date). Only POs owing money on a received basis appear — sorted oldest first. Answers "what do we owe and since when", "list overdue supplier bills", "who is in the 90+ bucket".',
            'parameters' => [
                'supplier' => ['type' => 'string', 'description' => 'Supplier name or SP-… code'],
                'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.purchase_payment',
            'handler' => 't_purchase_payments_outstanding',
        ],
        'purchase_payments_details' => [
            'description' => 'The Purchase Payments Details grid — every payment row: payment number, date, PO number, supplier, linked GRN, amount, method, reference, who recorded it. Sortable, paginated, same filters. Answers "show the payment entries behind that total", "list the bank transfers to ABACUS".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string'],
                'supplier' => ['type' => 'string'], 'buyer' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'payment_no | payment_date | amount | payment_method | reference_no | created_at'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.purchase_payment',
            'handler' => 't_purchase_payments_details',
        ],
    ];

    private const PP_METHODS = ['CASH', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_purchase_payments_report(array $a): array
    {
        [$params, $err] = $this->purchasePaymentParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\PurchasePaymentReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/purchase-payment-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_payments']} payment(s): " . number_format($s['total_paid'], 2) . ' paid'
                . ' (avg ' . number_format($s['avg_payment_value'], 2) . ', ' . number_format($s['total_this_month'], 2) . ' this month)'
                . " — {$s['total_pos']} PO(s) with received goods worth " . number_format($s['total_ordered'], 2)
                . ', still owing ' . number_format($s['total_outstanding'], 2)
                . " ({$s['fully_paid_count']} paid / {$s['partially_paid_count']} partial / {$s['unpaid_count']} unpaid).",
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total Payments', 'value' => $s['total_payments']],
                ['kpi' => 'Total Paid', 'value' => number_format($s['total_paid'], 2)],
                ['kpi' => 'Average Payment', 'value' => number_format($s['avg_payment_value'], 2)],
                ['kpi' => 'Paid This Month', 'value' => number_format($s['total_this_month'], 2)],
                ['kpi' => 'POs (with received goods)', 'value' => $s['total_pos']],
                ['kpi' => 'Ordered (received value)', 'value' => number_format($s['total_ordered'], 2)],
                ['kpi' => 'Paid Against POs', 'value' => number_format($s['total_paid_po'], 2)],
                ['kpi' => 'Total Outstanding', 'value' => number_format($s['total_outstanding'], 2)],
                ['kpi' => 'Fully / Partially / Unpaid POs', 'value' => "{$s['fully_paid_count']} / {$s['partially_paid_count']} / {$s['unpaid_count']}"],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/purchase-payment-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'method_distribution' => ['By payment method', 'Paid'],
                'aging' => ['AP aging bucket', 'Outstanding'],
                'top_suppliers' => ['Top suppliers owed', 'Outstanding'],
            ] as $key => [$label, $valueLabel]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $key === 'method_distribution' ? $this->posLabel($r['label']) : $r['label'], 'value' => $r['value']])->all();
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

    private function t_purchase_payments_trend(array $a): array
    {
        [$params, $err] = $this->purchasePaymentParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentReportController::class)
            ->charts(Request::create('/api/purchase-payment-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $rows = collect($trend[0]['data'] ?? [])->map(fn ($p) => [
            'period' => $p['label'], 'paid' => (float) $p['value'],
        ])->all();
        return [
            'summary' => ucfirst($groupBy) . ' payment trend — ' . count($rows) . ' period(s), '
                . collect($rows)->filter(fn ($r) => $r['paid'] > 0)->count() . ' with payments.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('paid', 'Paid', 'currency')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_purchase_payments_breakdown(array $a): array
    {
        [$params, $err] = $this->purchasePaymentParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'supplier' => ['by-supplier', 'bySupplier'],
            'payment_method' => ['by-payment-method', 'byPaymentMethod'],
            'buyer' => ['by-buyer', 'byBuyer'],
            'branch' => ['by-branch', 'byBranch'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentReportController::class)
            ->{$method}(Request::create("/api/purchase-payment-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'supplier' => [
                [$this->col('name', 'Supplier'), $this->col('code', 'Code'), $this->col('count', 'Payments', 'number'),
                    $this->col('paid', 'Total Paid', 'currency'), $this->col('last', 'Last Payment', 'date')],
                $rows->map(fn ($r) => ['name' => $r['supplier_name'], 'code' => $r['supplier_code'], 'count' => $r['payment_count'],
                    'paid' => $r['total_paid'], 'last' => $r['last_payment_date']])->all(),
            ],
            'payment_method' => [
                [$this->col('method', 'Method'), $this->col('count', 'Payments', 'number'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('share', 'Share', 'percent')],
                $rows->map(fn ($r) => ['method' => $this->posLabel($r['payment_method_label']), 'count' => $r['payment_count'],
                    'amount' => $r['total_amount'], 'share' => $r['percentage'] . '%'])->all(),
            ],
            'buyer' => [
                [$this->col('name', 'Buyer'), $this->col('count', 'Payments', 'number'), $this->col('paid', 'Total Paid', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['buyer_name'], 'count' => $r['payment_count'], 'paid' => $r['total_paid']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('count', 'Payments', 'number'), $this->col('paid', 'Total Paid', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'count' => $r['payment_count'], 'paid' => $r['total_paid']])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_purchase_payments_outstanding(array $a): array
    {
        [$params, $err] = $this->purchasePaymentParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentReportController::class)
            ->outstanding(Request::create('/api/purchase-payment-reports/outstanding', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $owed = $rows->sum('balance_due');
        $oldest = $rows->max('days_outstanding') ?? 0;
        return [
            'summary' => count($rows) . ' open payable(s) — ' . number_format((float) $owed, 2)
                . ' owed on a received basis' . ($oldest ? ", oldest debt {$oldest} days" : '') . '.',
            'table' => self::tbl(
                [$this->col('po', 'PO #'), $this->col('date', 'Order Date', 'date'), $this->col('supplier', 'Supplier'),
                    $this->col('branch', 'Branch'), $this->col('status', 'Status'), $this->col('value', 'Received Value', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('due', 'Balance Due', 'currency'),
                    $this->col('days', 'Days', 'number'), $this->col('bucket', 'Aging')],
                $rows->map(fn ($r) => [
                    'po' => $r['po_number'], 'date' => $r['order_date'],
                    'supplier' => $r['supplier']['name'] ?? '—', 'branch' => $r['branch']['name'] ?? 'Head Office',
                    'status' => $this->posLabel($r['payment_status']), 'value' => (float) $r['grand_total'],
                    'paid' => (float) $r['total_paid'], 'due' => (float) $r['balance_due'],
                    'days' => $r['days_outstanding'], 'bucket' => $r['aging_bucket'],
                ])->all()
            ),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_purchase_payments_details(array $a): array
    {
        [$params, $err] = $this->purchasePaymentParams($a);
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentReportController::class)
            ->details(Request::create('/api/purchase-payment-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($p) => [
            'no' => $p['payment_no'], 'date' => $p['payment_date'],
            'po' => $p['purchase_order']['po_number'] ?? '—',
            'supplier' => $p['purchase_order']['supplier']['name'] ?? '—',
            'grn' => $p['goods_received_note']['grn_number'] ?? '—',
            'amount' => (float) $p['amount'], 'method' => $this->posLabel($p['payment_method']),
            'ref' => $p['reference_no'] ?? '—', 'recorded' => $p['creator']['name'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' payment(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('no', 'Payment #'), $this->col('date', 'Date', 'date'), $this->col('po', 'For PO'),
                    $this->col('supplier', 'Supplier'), $this->col('grn', 'GRN'), $this->col('amount', 'Amount', 'currency'),
                    $this->col('method', 'Method'), $this->col('ref', 'Reference'), $this->col('recorded', 'Recorded By')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping
    // =====================================================================

    private function purchasePaymentParams(array $a): array
    {
        $params = [];
        foreach (['date_from' => 'date_from', 'date_to' => 'date_to'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (! empty($a['payment_method'])) {
            $pm = mb_strtoupper(str_replace(['-', ' '], '_', trim((string) $a['payment_method'])));
            if ($pm === 'MOBILE') {
                $pm = 'MOBILE_MONEY';
            }
            if ($pm === 'BANK') {
                $pm = 'BANK_TRANSFER';
            }
            if (! in_array($pm, self::PP_METHODS, true)) {
                return [null, ['summary' => 'Payment method is one of: ' . $this->posLabelList(self::PP_METHODS) . '.']];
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
