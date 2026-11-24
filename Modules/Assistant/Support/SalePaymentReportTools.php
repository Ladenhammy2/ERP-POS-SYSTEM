<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;

/**
 * Sales Payment Report (POS Reports → Sales Payments tab) — the assistant
 * reads the SAME endpoints the page does: KPI cards (payment count,
 * collected, average, this month + the receivables block: invoices,
 * invoiced, received, outstanding, paid/partial/unpaid counts), the
 * charts (collection trend, method pie, RECEIVABLES aging, top customers
 * owed), the four breakdown tabs, the Outstanding (open invoices) tab
 * and the payment-level Details grid.
 *
 * Semantics the model must explain correctly:
 *   - PAYMENT-DATE timing — filters and trend bucket on payment_date:
 *     when money ARRIVED. A sale invoiced in March paid in April lands
 *     in April here, and in March on the Sales Report.
 *   - Receivables aging buckets balance_due on live sales by days since
 *     sale_date (0-30 / 31-60 / 61-90 / 90+).
 *   - The Details grid distinguishes RECORDED BY (who keyed the payment)
 *     from COLLECTED BY (who took the money) — "who collected" questions
 *     mean the collector, not the creator.
 */
trait SalePaymentReportTools
{
    private const SALE_PAYMENT_REPORT_TOOLS = [
        'sale_payments_report' => [
            'description' => 'The Sales Payments Report top half — EVERY KPI card (payment count, total collected, average payment, collected this month) PLUS the receivables block (invoice count, invoiced, received, OUTSTANDING, fully/partial/unpaid counts) PLUS the method pie, the AR aging buckets and top customers owed. Filter by payment-date range, method, collector, customer, sales person, location. Answers "what did we collect this month", "how much are we still owed", "cash vs card collections".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters PAYMENT date (when money arrived), not sale date'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | card | bank_transfer | mobile_money | cheque | store_credit'],
                'collected_by' => ['type' => 'string', 'description' => 'Staff name — who took the money (not who recorded it)'],
                'customer' => ['type' => 'string', 'description' => 'Customer name, CU-… code or phone'],
                'sales_person' => ['type' => 'string', 'description' => 'Staff name — the seller on the invoice'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'pos_reports.sale_payment',
            'handler' => 't_sale_payments_report',
        ],
        'sale_payments_trend' => [
            'description' => 'The Sales Payments trend chart — total collected per period bucketed daily, weekly, monthly or yearly (defaults to the current full year, zero-filled periods). Answers "collections by month", "daily takings last week".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'payment_method' => ['type' => 'string'], 'collected_by' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.sale_payment',
            'handler' => 't_sale_payments_trend',
        ],
        'sale_payments_breakdown' => [
            'description' => 'A Sales Payments breakdown tab — dimension: customer | payment_method | sales_person | branch. Customer rows carry payment count, total paid, last payment date (Walk-in folds anonymous sales); method rows carry count, amount and % share; sales-person and branch rows carry count and collected. Answers "which customer paid most", "cash vs mobile money share", "collections per branch", "whose sales got paid".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'customer | payment_method | sales_person | branch'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string'], 'collected_by' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.sale_payment',
            'handler' => 't_sale_payments_breakdown',
        ],
        'sale_payments_outstanding' => [
            'description' => 'The Outstanding tab — every open invoice: invoice number, sale date, customer, branch, total, paid, BALANCE DUE, payment status, days outstanding and aging bucket (0-30 / 31-60 / 61-90 / 90+ days from sale date), oldest first. Answers "who still owes us", "list overdue invoices", "what is in the 90+ bucket".',
            'parameters' => [
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
            ],
            'permission' => 'pos_reports.sale_payment',
            'handler' => 't_sale_payments_outstanding',
        ],
        'sale_payments_details' => [
            'description' => 'The Sales Payments Details grid — every payment row: payment number, date, invoice, customer, branch, amount, method, reference, RECORDED BY (who keyed it) vs COLLECTED BY (who took the money). Sortable, paginated, same filters. Answers "show the collections behind that total", "who collected the cash payments".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'], 'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string'], 'collected_by' => ['type' => 'string'],
                'customer' => ['type' => 'string'], 'sales_person' => ['type' => 'string'], 'location' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'payment_no | payment_date | amount | payment_method | reference_no | created_at'],
                'direction' => ['type' => 'string', 'description' => 'asc | desc (default desc by date)'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'pos_reports.sale_payment',
            'handler' => 't_sale_payments_details',
        ],
    ];

    private const SP_METHODS = ['CASH', 'CARD', 'BANK_TRANSFER', 'CHEQUE', 'MOBILE_MONEY', 'CASH_UNLINKED', 'STORE_CREDIT'];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_sale_payments_report(array $a): array
    {
        [$params, $err] = $this->salePaymentParams($a);
        if ($err) {
            return $err;
        }
        $ctrl = app(\App\Http\Controllers\POSbot\SalePaymentReportController::class);

        $sumRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/sale-payment-reports/summary', 'GET', $params)));
        if (is_array($sumRes)) {
            return $sumRes;
        }
        $s = $sumRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_payments']} payment(s): " . number_format($s['total_collected'], 2) . ' collected'
                . ' (avg ' . number_format($s['avg_payment_value'], 2) . ', ' . number_format($s['total_this_month'], 2) . ' this month)'
                . " — {$s['total_invoices']} live invoice(s) worth " . number_format($s['total_invoiced'], 2)
                . ', still owed ' . number_format($s['total_outstanding'], 2)
                . " ({$s['fully_paid_count']} paid / {$s['partially_paid_count']} partial / {$s['unpaid_count']} unpaid).",
            'table' => self::tbl([$this->col('kpi', 'KPI card'), $this->col('value', 'Value')], [
                ['kpi' => 'Total Payments', 'value' => $s['total_payments']],
                ['kpi' => 'Total Collected', 'value' => number_format($s['total_collected'], 2)],
                ['kpi' => 'Average Payment', 'value' => number_format($s['avg_payment_value'], 2)],
                ['kpi' => 'Collected This Month', 'value' => number_format($s['total_this_month'], 2)],
                ['kpi' => 'Live Invoices', 'value' => $s['total_invoices']],
                ['kpi' => 'Total Invoiced', 'value' => number_format($s['total_invoiced'], 2)],
                ['kpi' => 'Total Received', 'value' => number_format($s['total_received'], 2)],
                ['kpi' => 'Total Outstanding', 'value' => number_format($s['total_outstanding'], 2)],
                ['kpi' => 'Fully / Partially / Unpaid invoices', 'value' => "{$s['fully_paid_count']} / {$s['partially_paid_count']} / {$s['unpaid_count']}"],
            ]),
            'data' => $this->posTranslateDeep($s),
        ];

        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/sale-payment-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'method_distribution' => ['By payment method', 'Collected'],
                'aging' => ['AR aging bucket', 'Outstanding'],
                'top_customers' => ['Top customers owed', 'Outstanding'],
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

    private function t_sale_payments_trend(array $a): array
    {
        [$params, $err] = $this->salePaymentParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentReportController::class)
            ->charts(Request::create('/api/sale-payment-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $rows = collect($trend[0]['data'] ?? [])->map(fn ($p) => [
            'period' => $p['label'], 'collected' => (float) $p['value'],
        ])->all();
        return [
            'summary' => ucfirst($groupBy) . ' collections trend — ' . count($rows) . ' period(s), '
                . collect($rows)->filter(fn ($r) => $r['collected'] > 0)->count() . ' with payments.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('collected', 'Collected', 'currency')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_sale_payments_breakdown(array $a): array
    {
        [$params, $err] = $this->salePaymentParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'customer' => ['by-customer', 'byCustomer'],
            'payment_method' => ['by-payment-method', 'byPaymentMethod'],
            'sales_person' => ['by-sales-person', 'bySalesPerson'],
            'branch' => ['by-branch', 'byBranch'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: ' . implode(', ', array_keys($map)) . '.'];
        }
        [$path, $method] = $map[$dim];

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentReportController::class)
            ->{$method}(Request::create("/api/sale-payment-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'customer' => [
                [$this->col('name', 'Customer'), $this->col('code', 'Code'), $this->col('count', 'Payments', 'number'),
                    $this->col('paid', 'Total Paid', 'currency'), $this->col('last', 'Last Payment', 'date')],
                $rows->map(fn ($r) => ['name' => $r['customer_name'], 'code' => $r['customer_code'], 'count' => $r['payment_count'],
                    'paid' => $r['total_paid'], 'last' => $r['last_payment_date']])->all(),
            ],
            'payment_method' => [
                [$this->col('method', 'Method'), $this->col('count', 'Payments', 'number'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('share', 'Share', 'percent')],
                $rows->map(fn ($r) => ['method' => $this->posLabel($r['payment_method_label']), 'count' => $r['payment_count'],
                    'amount' => $r['total_amount'], 'share' => $r['percentage'] . '%'])->all(),
            ],
            'sales_person' => [
                [$this->col('name', 'Sales Person'), $this->col('count', 'Payments', 'number'), $this->col('collected', 'Collected', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['sales_person_name'], 'count' => $r['payment_count'], 'collected' => $r['total_collected']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('count', 'Payments', 'number'), $this->col('collected', 'Collected', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'count' => $r['payment_count'], 'collected' => $r['total_collected']])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $this->posTranslateDeep($rows->all()),
        ];
    }

    private function t_sale_payments_outstanding(array $a): array
    {
        [$params, $err] = $this->salePaymentParams($a);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentReportController::class)
            ->outstanding(Request::create('/api/sale-payment-reports/outstanding', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $owed = $rows->sum('balance_due');
        $oldest = $rows->max('days_outstanding') ?? 0;
        return [
            'summary' => count($rows) . ' open invoice(s) — ' . number_format((float) $owed, 2)
                . ' still owed' . ($oldest ? ", oldest debt {$oldest} days" : '') . '.',
            'table' => self::tbl(
                [$this->col('invoice', 'Invoice'), $this->col('date', 'Sale Date', 'date'), $this->col('customer', 'Customer'),
                    $this->col('branch', 'Branch'), $this->col('status', 'Status'), $this->col('total', 'Total', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('due', 'Balance Due', 'currency'),
                    $this->col('days', 'Days', 'number'), $this->col('bucket', 'Aging')],
                $rows->map(fn ($r) => [
                    'invoice' => $r['invoice_no'], 'date' => $r['sale_date'],
                    'customer' => $r['customer']['name'] ?? 'Walk-in Customer', 'branch' => $r['branch']['name'] ?? 'Head Office',
                    'status' => $this->posLabel($r['payment_status']), 'total' => (float) $r['grand_total'],
                    'paid' => (float) $r['amount_paid'], 'due' => (float) $r['balance_due'],
                    'days' => $r['days_outstanding'], 'bucket' => $r['aging_bucket'],
                ])->all()
            ),
            'data' => $rows->map(fn ($r) => \Illuminate\Support\Arr::except($r, ['items', 'payments']))->all(),
        ];
    }

    private function t_sale_payments_details(array $a): array
    {
        [$params, $err] = $this->salePaymentParams($a);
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentReportController::class)
            ->details(Request::create('/api/sale-payment-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($p) => [
            'no' => $p['payment_no'], 'date' => $p['payment_date'],
            'invoice' => $p['sale']['invoice_no'] ?? '—',
            'customer' => $p['sale']['customer']['name'] ?? 'Walk-in Customer',
            'branch' => $p['branch']['name'] ?? 'Head Office',
            'amount' => (float) $p['amount'], 'method' => $this->posLabel($p['payment_method']),
            'ref' => $p['reference_no'] ?? '—',
            'recorded' => $p['creator']['name'] ?? '—', 'collected' => $p['collector']['name'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' payment(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('no', 'Payment #'), $this->col('date', 'Date', 'date'), $this->col('invoice', 'Invoice'),
                    $this->col('customer', 'Customer'), $this->col('branch', 'Branch'), $this->col('amount', 'Amount', 'currency'),
                    $this->col('method', 'Method'), $this->col('ref', 'Reference'),
                    $this->col('recorded', 'Recorded By'), $this->col('collected', 'Collected By')],
                $rows->all()
            ),
        ];
    }

    // =====================================================================
    // Filter mapping
    // =====================================================================

    private function salePaymentParams(array $a): array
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
            if (! in_array($pm, self::SP_METHODS, true)) {
                return [null, ['summary' => 'Payment method is one of: ' . $this->posLabelList(self::SP_METHODS) . '.']];
            }
            $params['payment_method'] = $pm;
        }
        // collected_by filters the COLLECTOR (who took money); sales_person filters the seller.
        foreach (['collected_by' => 'collected_by', 'sales_person' => 'sales_person_id'] as $arg => $param) {
            if (! empty($a[$arg])) {
                $sp = $this->resolveSalesPerson(trim((string) $a[$arg]));
                if ($sp instanceof \Illuminate\Support\Collection) {
                    return [null, ['summary' => "Several staff match '{$a[$arg]}': " . $sp->pluck('name')->implode(', ') . ' — which one?']];
                }
                if (! $sp) {
                    return [null, ['summary' => "No staff member matching '{$a[$arg]}'."]];
                }
                $params[$param] = $sp->id;
            }
        }
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomerOrError(['customer' => $a['customer']]);
            if (is_array($c)) {
                return [null, $c];
            }
            $params['customer_id'] = $c->id;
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
