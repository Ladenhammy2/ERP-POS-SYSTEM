<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Modules\Accounting\Models\Account;
use Modules\Accounting\Models\AccountSubType;

/**
 * Accounting → Reports tab parity — the assistant reads the SAME
 * endpoints the Reports page does (Modules/Accounting/Routes/web.php):
 * trial balance, profit & loss, balance sheet, account ledger, cash
 * flow, receivables ageing, payables ageing. All seven replay the real
 * ReportController/AgeingReportController methods via Request::create,
 * so every calculation, branch-scope check (assertCanAccess), bucket
 * rule and pagination contract is the page's own.
 *
 * English-output contract: the controllers speak backend vocabulary
 * internally — account_type, source_type (pos_sale/manual_journal),
 * bucket keys (range_0/over), journal statuses. All of it is translated
 * or dropped at THIS boundary; payloads sent TO the controllers keep
 * the codes they expect. No source_type, bucket key, enum or schema
 * name ever reaches a summary, table or data block.
 *
 * Restricted data: payment-account rows here expose number/name only —
 * bank account numbers are never selected, never returned.
 */
trait AccountingReportTools
{
    private const ACCOUNTING_REPORT_TOOLS = [
        'accounting_trial_balance' => [
            'description' => 'Accounting → Reports: the Trial Balance — every account\'s debit and credit totals for a period, and the balanced check that total debits equal total credits. Filter by date range and location. Answers "trial balance", "are the books balanced", "debit and credit totals per account". Requires accounting.reports.',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — only entries dated on/after this count'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_trial_balance',
        ],
        'accounting_profit_loss' => [
            'description' => 'Accounting → Reports: the Profit & Loss statement — income accounts vs expense accounts over a period and the net profit/loss, exactly as the page computes it. Filter by date range and location. Answers "profit and loss", "P&L", "did we make money this month", "income vs expenses". Requires accounting.reports.',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_profit_loss',
        ],
        'accounting_balance_sheet' => [
            'description' => 'Accounting → Reports: the Balance Sheet — assets, liabilities and equity as at a date (cumulative, includes the current-period earnings line the page adds to equity so assets always equal liabilities plus equity). Filter by as-of date and location. Answers "balance sheet", "what do we own and owe", "net worth". Requires accounting.reports.',
            'parameters' => [
                'as_of' => ['type' => 'string', 'description' => 'Y-m-d — position as at this date (default today)'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_balance_sheet',
        ],
        'accounting_ledger' => [
            'description' => 'Accounting → Reports: the account Ledger / statement — every posted entry on one account (or a whole account sub-type) in date order with the running balance, opening and closing balances. Filter by date range, location, search, page. Answers "ledger for account X", "statement of account", "transactions on the cash account", "what posted to rent expense". Requires accounting.reports.',
            'parameters' => [
                'account' => ['type' => 'string', 'description' => 'Account name or number, e.g. "1010" or "Cash on Hand" — list_accounts shows them. Give this OR type+sub_type'],
                'account_type' => ['type' => 'string', 'description' => 'With sub_type only: asset | liability | equity | income | expense'],
                'sub_type' => ['type' => 'string', 'description' => 'With account_type only: a sub-type name like "Bank Accounts" — runs the combined ledger for every account in that group'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
                'search' => ['type' => 'string', 'description' => 'Free text over journal no, reference, memo, account'],
                'page' => ['type' => 'integer', 'description' => 'Page number (25 rows/page, default 1)'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_ledger',
        ],
        'accounting_cash_flow' => [
            'description' => 'Accounting → Reports: the Cash Flow statement — money in and out of the payment accounts over a period: opening balance, inflows, outflows, net movement and closing balance, plus the per-account and per-category breakdowns (sales, supplier payments, payroll, register movements…) and the underlying transactions. Filter by date range, location, account, search, page. Answers "cash flow", "where did the money go", "cash in vs cash out". Requires accounting.reports.',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'account' => ['type' => 'string', 'description' => 'Payment account name or number to narrow to one account'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
                'search' => ['type' => 'string', 'description' => 'Free text over the transaction rows'],
                'sort' => ['type' => 'string', 'description' => 'date | journal | category | reference | account | memo | money_in | money_out'],
                'dir' => ['type' => 'string', 'description' => 'asc | desc'],
                'page' => ['type' => 'integer', 'description' => 'Page number (25 rows/page, default 1)'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_cash_flow',
        ],
        'accounting_receivables_ageing' => [
            'description' => 'Accounting → Reports: Receivables Ageing — who owes the company money and how overdue it is, bucketed (current, 1–30, 31–60, 61–90, over 90 days by default; bucket_days changes the width). Only live sales with a positive balance count — same basis as the page. view=summary totals per customer; view=details lists every unpaid invoice. Filter by as-of date, customer, location, search, sort, page. Answers "who owes us", "overdue invoices", "debtors ageing", "AR ageing". Requires accounting.reports.',
            'parameters' => [
                'as_of' => ['type' => 'string', 'description' => 'Y-m-d — age measured against this date (default today)'],
                'view' => ['type' => 'string', 'description' => 'summary (per customer, default) | details (per invoice)'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code to narrow to one debtor'],
                'bucket_days' => ['type' => 'integer', 'description' => 'Bucket width in days (default 30 → Current, 1–30, 31–60, 61–90, >90)'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
                'search' => ['type' => 'string', 'description' => 'Free text (customer/ref/bucket in details view)'],
                'sort' => ['type' => 'string', 'description' => 'summary: customer | total_due | bucket_<key>. details: customer | ref | doc_date | due_date | days_overdue | amount | paid | balance | bucket'],
                'dir' => ['type' => 'string', 'description' => 'asc | desc'],
                'page' => ['type' => 'integer', 'description' => 'Page number (25 rows/page, default 1)'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_ageing_receivable',
        ],
        'accounting_payables_ageing' => [
            'description' => 'Accounting → Reports: Payables Ageing — what the company owes suppliers and how overdue it is, same bucketing as receivables. Only received purchase orders count (the page\'s rule: unordered goods aren\'t payable) and balances use received value minus payments. view=summary per supplier; view=details per PO. Answers "who do we owe", "overdue supplier bills", "creditors ageing", "AP ageing". Requires accounting.reports.',
            'parameters' => [
                'as_of' => ['type' => 'string', 'description' => 'Y-m-d — age measured against this date (default today)'],
                'view' => ['type' => 'string', 'description' => 'summary (per supplier, default) | details (per purchase order)'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name/code to narrow to one creditor'],
                'bucket_days' => ['type' => 'integer', 'description' => 'Bucket width in days (default 30)'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office" = company-level'],
                'search' => ['type' => 'string', 'description' => 'Free text'],
                'sort' => ['type' => 'string', 'description' => 'Same keys as the receivables ageing (supplier instead of customer)'],
                'dir' => ['type' => 'string', 'description' => 'asc | desc'],
                'page' => ['type' => 'integer', 'description' => 'Page number (25 rows/page, default 1)'],
            ],
            'permission' => 'accounting.reports', 'module' => 'Accounting', 'handler' => 't_acc_ageing_payable',
        ],
    ];

    /**
     * Journal source_type → English. Mirrors the controller's own
     * CASH_FLOW_CATEGORIES labels (kept private there) plus the extra
     * sources account_journals can carry; anything unknown falls back
     * to posLabel() so a code never reaches the user verbatim.
     */
    private const ACC_SOURCE_LABELS = [
        'pos_sale' => 'POS sales',
        'pos_sale_payment' => 'sale payments',
        'sales_return' => 'sales refunds',
        'purchase' => 'purchases',
        'purchase_payment' => 'supplier payments',
        'expense' => 'expenses',
        'expense_payment' => 'expense payments',
        'payroll' => 'payroll',
        'payslip_payment' => 'payroll payments',
        'advance_salary' => 'advance salary',
        'stock_adjustment' => 'stock adjustments',
        'register' => 'register activity',
        'pos_register_movement' => 'register cash in/out',
        'pos_register_variance' => 'register short/over',
        'deposit' => 'deposits',
        'withdrawal' => 'withdrawals',
        'fund_transfer' => 'fund transfers',
        'opening_balances' => 'opening balances',
        'manual_journal' => 'manual journals',
        'journal_reversal' => 'reversals',
    ];

    // =====================================================================
    // Handlers
    // =====================================================================

    private function t_acc_trial_balance(array $a): array
    {
        [$params, $err] = $this->accReportParams($a, ['date_from' => 'from', 'date_to' => 'to']);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReportController::class)
            ->trialBalance(Request::create('/accounting/api/accounting/reports/trial-balance', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($r) => [
            'account' => trim("{$r['account_number']} {$r['name']}"),
            'type' => ucfirst((string) $r['account_type']),
            'debit' => (float) $r['total_debit'],
            'credit' => (float) $r['total_credit'],
            'net' => (float) $r['net'],
        ])->all();
        $debit = (float) ($body['totals']['debit'] ?? 0);
        $credit = (float) ($body['totals']['credit'] ?? 0);
        $balanced = abs($debit - $credit) < 0.005;

        return [
            'summary' => count($rows) . ' account(s): total debits ' . number_format($debit, 2)
                . ' vs total credits ' . number_format($credit, 2) . ' — '
                . ($balanced ? 'the books balance.' : 'OUT OF BALANCE by ' . number_format(abs($debit - $credit), 2) . ' — the trial balance should always tie; worth investigating.'),
            'table' => self::tbl([
                $this->col('account', 'Account'), $this->col('type', 'Type'),
                $this->col('debit', 'Total Debits', 'currency'), $this->col('credit', 'Total Credits', 'currency'),
                $this->col('net', 'Net', 'currency'),
            ], $rows),
            'data' => ['rows' => $rows, 'totals' => ['debits' => $debit, 'credits' => $credit, 'balanced' => $balanced]],
        ];
    }

    private function t_acc_profit_loss(array $a): array
    {
        [$params, $err] = $this->accReportParams($a, ['date_from' => 'from', 'date_to' => 'to']);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReportController::class)
            ->profitLoss(Request::create('/accounting/api/accounting/reports/profit-loss', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $income = collect($body['income'] ?? [])->map(fn ($r) => [
            'account' => trim("{$r['account_number']} {$r['name']}"), 'amount' => (float) $r['amount'],
        ])->all();
        $expenses = collect($body['expenses'] ?? [])->map(fn ($r) => [
            'account' => trim("{$r['account_number']} {$r['name']}"), 'amount' => (float) $r['amount'],
        ])->all();
        $ti = (float) ($body['total_income'] ?? 0);
        $te = (float) ($body['total_expenses'] ?? 0);
        $net = (float) ($body['net_profit'] ?? 0);

        return [
            'summary' => 'Income ' . number_format($ti, 2) . ' − expenses ' . number_format($te, 2)
                . ' = ' . ($net >= 0 ? 'net profit ' : 'net loss ') . number_format(abs($net), 2) . '.',
            'table' => self::tbl([$this->col('account', 'Income account'), $this->col('amount', 'Amount', 'currency')], $income),
            'table_expenses' => self::tbl([$this->col('account', 'Expense account'), $this->col('amount', 'Amount', 'currency')], $expenses),
            'data' => [
                'income' => $income, 'expenses' => $expenses,
                'total_income' => $ti, 'total_expenses' => $te, 'net_profit' => $net,
            ],
        ];
    }

    private function t_acc_balance_sheet(array $a): array
    {
        [$params, $err] = $this->accReportParams($a, ['as_of' => 'as_of']);
        if ($err) {
            return $err;
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReportController::class)
            ->balanceSheet(Request::create('/accounting/api/accounting/reports/balance-sheet', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $section = fn (array $rows) => collect($rows)->map(fn ($r) => [
            'account' => trim("{$r['account_number']} {$r['name']}"), 'amount' => (float) $r['amount'],
        ])->all();
        $assets = $section($body['assets'] ?? []);
        $liabilities = $section($body['liabilities'] ?? []);
        $equity = $section($body['equity'] ?? []);
        $ta = (float) ($body['total_assets'] ?? 0);
        $tl = (float) ($body['total_liabilities'] ?? 0);
        $te = (float) ($body['total_equity'] ?? 0);
        $balances = abs($ta - ($tl + $te)) < 0.005;

        return [
            'summary' => 'As at ' . ($body['as_of'] ?? 'today') . ': assets ' . number_format($ta, 2)
                . ', liabilities ' . number_format($tl, 2) . ', equity ' . number_format($te, 2) . ' — '
                . ($balances ? 'the equation holds (assets = liabilities + equity).' : 'assets differ from liabilities + equity by ' . number_format(abs($ta - $tl - $te), 2) . ' — worth investigating.'),
            'table' => self::tbl([$this->col('account', 'Asset'), $this->col('amount', 'Amount', 'currency')], $assets),
            'table_liabilities' => self::tbl([$this->col('account', 'Liability'), $this->col('amount', 'Amount', 'currency')], $liabilities),
            'table_equity' => self::tbl([$this->col('account', 'Equity'), $this->col('amount', 'Amount', 'currency')], $equity),
            'data' => [
                'as_of' => $body['as_of'] ?? null,
                'assets' => $assets, 'liabilities' => $liabilities, 'equity' => $equity,
                'total_assets' => $ta, 'total_liabilities' => $tl, 'total_equity' => $te,
            ],
        ];
    }

    private function t_acc_ledger(array $a): array
    {
        [$params, $err] = $this->accReportParams($a, ['date_from' => 'from', 'date_to' => 'to', 'search' => 'search', 'page' => 'page']);
        if ($err) {
            return $err;
        }
        [$scope, $scopeErr] = $this->accLedgerScope($a);
        if ($scopeErr) {
            return $scopeErr;
        }
        $params += $scope;

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReportController::class)
            ->ledger(Request::create('/accounting/api/accounting/reports/ledger', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $account = $body['account'] ?? null;

        if (! $account) {
            return [
                'summary' => 'Which account should the ledger run for? Give me a name or number ("Cash on Hand", "1010"), or an account_type + sub_type pair. list_accounts shows the chart.',
                'data' => [],
            ];
        }

        $rows = collect($body['data'] ?? [])->map(fn ($l) => [
            'date' => $l['entry_date'],
            'journal' => $l['journal_no'],
            'source' => $this->accSourceLabel($l['source_type'] ?? null),
            'reference' => $l['reference_number'] ?: '—',
            'account' => $l['account'],
            'memo' => $l['memo'] ?: '—',
            'debit' => (float) $l['debit'],
            'credit' => (float) $l['credit'],
            'balance' => (float) $l['balance'],
        ])->all();

        $opening = (float) ($body['opening_balance'] ?? 0);
        $closing = (float) ($body['closing_balance'] ?? 0);
        $label = trim(($account['account_number'] ?? '') . ' ' . ($account['name'] ?? ''));

        return [
            'summary' => "Ledger for {$label}: " . (int) ($body['total'] ?? 0) . ' entr' . (((int) ($body['total'] ?? 0)) === 1 ? 'y' : 'ies')
                . ' — opening ' . number_format($opening, 2) . ', closing ' . number_format($closing, 2)
                . (($body['last_page'] ?? 1) > 1 ? " (page {$body['current_page']} of {$body['last_page']})" : '') . '.',
            'table' => self::tbl([
                $this->col('date', 'Date', 'date'), $this->col('journal', 'Journal'),
                $this->col('source', 'Source'), $this->col('reference', 'Ref'),
                $this->col('account', 'Account'), $this->col('memo', 'Memo'),
                $this->col('debit', 'Debit', 'currency'), $this->col('credit', 'Credit', 'currency'),
                $this->col('balance', 'Balance', 'currency'),
            ], $rows),
            'data' => [
                'account' => ['name' => $account['name'], 'number' => $account['account_number'], 'type' => ucfirst((string) ($account['account_type'] ?? ''))],
                'opening_balance' => $opening, 'closing_balance' => $closing,
                'entries' => $rows,
                'page' => $body['current_page'] ?? 1, 'last_page' => $body['last_page'] ?? 1,
                'total' => $body['total'] ?? 0,
            ],
        ];
    }

    private function t_acc_cash_flow(array $a): array
    {
        [$params, $err] = $this->accReportParams($a, [
            'date_from' => 'from', 'date_to' => 'to', 'search' => 'search', 'page' => 'page',
        ]);
        if ($err) {
            return $err;
        }
        if (! empty($a['account'])) {
            $acc = $this->accAccountResolve((string) $a['account']);
            if (is_array($acc)) {
                return $acc;
            }
            $params['account_id'] = $acc->id;
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $this->accSortMap((string) $a['sort'], [
                'date' => 'entry_date', 'journal' => 'journal_no', 'category' => 'category',
                'reference' => 'reference_number', 'account' => 'account', 'memo' => 'memo',
                'money_in' => 'money_in', 'money_out' => 'money_out',
            ]);
        }
        if (! empty($a['dir'])) {
            $params['dir'] = strtolower((string) $a['dir']) === 'desc' ? 'desc' : 'asc';
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\ReportController::class)
            ->cashFlow(Request::create('/accounting/api/accounting/reports/cash-flow', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $t = $body['totals'] ?? [];

        $accountRows = collect($body['accounts'] ?? [])->map(fn ($r) => [
            'account' => trim("{$r['account_number']} {$r['name']}"),
            'opening' => (float) $r['opening'], 'in' => (float) $r['inflow'],
            'out' => (float) $r['outflow'], 'net' => (float) $r['net'], 'closing' => (float) $r['closing'],
        ])->all();
        $categoryRows = collect($body['categories'] ?? [])->map(fn ($c) => [
            'category' => $c['label'],
            'in' => (float) $c['inflow'], 'out' => (float) $c['outflow'], 'net' => (float) $c['net'],
        ])->all();
        $txRows = collect($body['data'] ?? [])->map(fn ($r) => [
            'date' => $r['entry_date'],
            'journal' => $r['journal_no'],
            'category' => $r['category'],
            'reference' => $r['reference_number'] ?: '—',
            'account' => $r['account'],
            'memo' => $r['memo'] ?: '—',
            'in' => (float) $r['money_in'],
            'out' => (float) $r['money_out'],
        ])->all();

        $opening = (float) ($t['opening'] ?? 0);
        $closing = (float) ($t['closing'] ?? 0);
        $net = (float) ($t['net'] ?? 0);

        return [
            'summary' => 'Cash flow ' . (($body['from'] ?? null) ? "{$body['from']} → " . ($body['to'] ?? '…') : 'to date')
                . ': opening ' . number_format($opening, 2) . ', in ' . number_format((float) ($t['inflow'] ?? 0), 2)
                . ', out ' . number_format((float) ($t['outflow'] ?? 0), 2) . ', net ' . number_format($net, 2)
                . ', closing ' . number_format($closing, 2) . ' across ' . count($accountRows) . ' payment account(s).',
            'table' => self::tbl([
                $this->col('account', 'Payment account'), $this->col('opening', 'Opening', 'currency'),
                $this->col('in', 'Money In', 'currency'), $this->col('out', 'Money Out', 'currency'),
                $this->col('net', 'Net', 'currency'), $this->col('closing', 'Closing', 'currency'),
            ], $accountRows),
            'table_categories' => self::tbl([
                $this->col('category', 'Category'), $this->col('in', 'Money In', 'currency'),
                $this->col('out', 'Money Out', 'currency'), $this->col('net', 'Net', 'currency'),
            ], $categoryRows),
            'table_transactions' => self::tbl([
                $this->col('date', 'Date', 'date'), $this->col('journal', 'Journal'),
                $this->col('category', 'Category'), $this->col('reference', 'Ref'),
                $this->col('account', 'Account'), $this->col('memo', 'Memo'),
                $this->col('in', 'Money In', 'currency'), $this->col('out', 'Money Out', 'currency'),
            ], $txRows),
            'data' => [
                'from' => $body['from'] ?? null, 'to' => $body['to'] ?? null,
                'totals' => [
                    'opening' => $opening, 'in' => (float) ($t['inflow'] ?? 0),
                    'out' => (float) ($t['outflow'] ?? 0), 'net' => $net, 'closing' => $closing,
                ],
                'accounts' => $accountRows, 'categories' => $categoryRows, 'transactions' => $txRows,
                'page' => $body['current_page'] ?? 1, 'last_page' => $body['last_page'] ?? 1, 'total' => $body['total'] ?? 0,
            ],
        ];
    }

    private function t_acc_ageing_receivable(array $a): array
    {
        return $this->accAgeing($a, 'receivable');
    }

    private function t_acc_ageing_payable(array $a): array
    {
        return $this->accAgeing($a, 'payable');
    }

    // =====================================================================
    // Ageing shared handler
    // =====================================================================

    private function accAgeing(array $a, string $side): array
    {
        $isAr = $side === 'receivable';
        [$params, $err] = $this->accReportParams($a, [
            'as_of' => 'as_of', 'search' => 'search', 'page' => 'page',
        ]);
        if ($err) {
            return $err;
        }
        if (! empty($a['view'])) {
            $view = strtolower(trim((string) $a['view']));
            if (! in_array($view, ['summary', 'details'], true)) {
                return ['summary' => 'view is "summary" (per ' . ($isAr ? 'customer' : 'supplier') . ') or "details" (per ' . ($isAr ? 'invoice' : 'purchase order') . ').'];
            }
            $params['view'] = $view;
        }
        if (! empty($a['bucket_days'])) {
            $params['bucket_days'] = (int) $a['bucket_days'];
        }
        $contactRef = trim((string) ($a[$isAr ? 'customer' : 'supplier'] ?? ''));
        if ($contactRef !== '') {
            $found = $isAr ? $this->resolveCustomerAny($contactRef) : $this->resolveSupplierAny($contactRef);
            if ($found instanceof \Illuminate\Support\Collection) {
                return ['summary' => "Several " . ($isAr ? 'customers' : 'suppliers') . " match '{$contactRef}': "
                    . $found->map(fn ($c) => $c->name)->implode(', ') . ' — which one?'];
            }
            if (! $found) {
                return ['summary' => "No " . ($isAr ? 'customer' : 'supplier') . " matching '{$contactRef}'."];
            }
            $params['contact_id'] = $found->id;
        }
        if (! empty($a['sort'])) {
            $params['sort'] = $this->accSortMap((string) $a['sort'], [
                'customer' => 'contact_name', 'supplier' => 'contact_name', 'contact' => 'contact_name',
                'total_due' => 'total_due', 'ref' => 'ref', 'doc_date' => 'doc_date', 'date' => 'doc_date',
                'due_date' => 'due_date', 'days_overdue' => 'days_overdue', 'days overdue' => 'days_overdue',
                'amount' => 'amount', 'paid' => 'paid', 'balance' => 'balance', 'bucket' => 'bucket',
            ], allowPrefix: 'bucket_');
        }
        if (! empty($a['dir'])) {
            $params['dir'] = strtolower((string) $a['dir']) === 'desc' ? 'desc' : 'asc';
        }

        $url = '/accounting/api/accounting/reports/ageing-' . $side;
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Accounting\Http\Controllers\AgeingReportController::class)
            ->{$side}(Request::create($url, 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $view = $body['view'] ?? 'summary';
        $buckets = collect($body['buckets'] ?? [])->map(fn ($b) => ['key' => $b['key'], 'label' => $b['label']])->all();
        $who = $isAr ? 'customer' : 'supplier';
        $doc = $isAr ? 'invoice' : 'purchase order';
        $totals = $this->accAgeingTotals($body['totals'] ?? [], $buckets, $view);

        if ($view === 'details') {
            $rows = collect($body['data'] ?? [])->map(fn ($r) => [
                'date' => $r['doc_date'], 'ref' => $r['ref'], $who => $r['contact_name'],
                'due' => $r['due_date'], 'days_overdue' => (int) $r['days_overdue'],
                'amount' => (float) $r['amount'], 'paid' => (float) $r['paid'],
                'balance' => (float) $r['balance'], 'bucket' => $r['bucket_label'],
            ])->all();
            $cols = [
                $this->col('date', 'Date', 'date'), $this->col('ref', 'Ref'), $this->col($who, ucfirst($who)),
                $this->col('due', 'Due Date', 'date'), $this->col('days_overdue', 'Days Overdue', 'number'),
                $this->col('amount', 'Amount', 'currency'), $this->col('paid', 'Paid', 'currency'),
                $this->col('balance', 'Balance', 'currency'), $this->col('bucket', 'Bucket'),
            ];
            $summaryLine = count($rows) . ' open ' . $doc . (count($rows) === 1 ? '' : 's')
                . ' totalling ' . number_format((float) ($totals['Balance'] ?? 0), 2)
                . ' outstanding as at ' . ($body['as_of'] ?? 'today')
                . (($body['last_page'] ?? 1) > 1 ? " (page {$body['current_page']} of {$body['last_page']})" : '') . '.';
            $data = ['view' => 'details', 'as_of' => $body['as_of'] ?? null, 'rows' => $rows, 'totals' => $totals,
                'page' => $body['current_page'] ?? 1, 'last_page' => $body['last_page'] ?? 1, 'total' => $body['total'] ?? 0];
        } else {
            $rows = collect($body['data'] ?? [])->map(function ($r) use ($buckets, $who) {
                $row = [$who => $r['contact_name']];
                foreach (array_values($buckets) as $i => $b) {
                    $row['bucket_' . $i] = (float) ($r['buckets'][$b['key']] ?? 0);
                }
                $row['total_due'] = (float) $r['total_due'];
                return $row;
            })->all();
            $cols = array_merge(
                [$this->col($who, ucfirst($who))],
                array_map(fn ($i, $b) => $this->col('bucket_' . $i, $b['label'], 'currency'), array_keys(array_values($buckets)), array_values($buckets)),
                [$this->col('total_due', 'Total Due', 'currency')]
            );
            $summaryLine = count($rows) . ' ' . $who . (count($rows) === 1 ? '' : 's')
                . ' owed a total of ' . number_format((float) ($totals['Total due'] ?? 0), 2)
                . ' as at ' . ($body['as_of'] ?? 'today')
                . (($body['last_page'] ?? 1) > 1 ? " (page {$body['current_page']} of {$body['last_page']})" : '') . '.';
            $data = ['view' => 'summary', 'as_of' => $body['as_of'] ?? null,
                'bucket_labels' => array_column($buckets, 'label'), 'rows' => $rows, 'totals' => $totals,
                'page' => $body['current_page'] ?? 1, 'last_page' => $body['last_page'] ?? 1, 'total' => $body['total'] ?? 0];
        }

        $noun = $isAr ? 'receivable' : 'payable';
        return [
            'summary' => ucfirst($noun) . "s ageing ({$view}) — {$summaryLine}",
            'table' => self::tbl($cols, $rows),
            'data' => $data,
        ];
    }

    /** Totals keyed by backend bucket keys → keyed by the display labels. */
    private function accAgeingTotals(array $totals, array $buckets, string $view): array
    {
        $out = [];
        foreach ($buckets as $b) {
            if (array_key_exists($b['key'], $totals)) {
                $out[$b['label']] = (float) $totals[$b['key']];
            }
        }
        foreach (['total_due' => 'Total due', 'balance' => 'Balance', 'amount' => 'Amount', 'paid' => 'Paid'] as $k => $label) {
            if (array_key_exists($k, $totals)) {
                $out[$label] = (float) $totals[$k];
            }
        }
        return $out;
    }

    // =====================================================================
    // Shared plumbing
    // =====================================================================

    /**
     * Map assistant args → controller params. `location` resolves through
     * the shared "head office"/branch-name helper (0 = company-level, the
     * same convention the page's branch filter uses).
     */
    private function accReportParams(array $a, array $map): array
    {
        $params = [];
        foreach ($map as $arg => $param) {
            if (isset($a[$arg]) && $a[$arg] !== '') {
                $params[$param] = $a[$arg];
            }
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }

    /** Ledger scope: explicit account ref, or an account_type + sub_type group. */
    private function accLedgerScope(array $a): array
    {
        $accountRef = trim((string) ($a['account'] ?? ''));
        $subTypeRef = trim((string) ($a['sub_type'] ?? ''));
        $typeRef = strtolower(trim((string) ($a['account_type'] ?? '')));

        if ($accountRef !== '') {
            $acc = $this->accAccountResolve($accountRef);
            if (is_array($acc)) {
                return [null, $acc];
            }
            return [['account_id' => $acc->id], null];
        }
        if ($subTypeRef !== '' || $typeRef !== '') {
            if ($typeRef === '' || ! in_array($typeRef, ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
                return [null, ['summary' => 'A sub-type ledger needs account_type too — asset, liability, equity, income or expense.']];
            }
            if ($subTypeRef === '') {
                return [null, ['summary' => 'Which sub-type? e.g. "Bank Accounts" — or give me a single account name/number instead.']];
            }
            $companyId = (int) session('current_company_id');
            $sub = AccountSubType::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('account_type', $typeRef)
                ->where(fn ($w) => $w->where('name', 'like', "%{$subTypeRef}%")->orWhere('code', 'like', "%{$subTypeRef}%"))
                ->get();
            if ($sub->isEmpty()) {
                return [null, ['summary' => "No {$typeRef} sub-type matching '{$subTypeRef}'."]];
            }
            if ($sub->count() > 1) {
                return [null, ['summary' => "Several {$typeRef} sub-types match '{$subTypeRef}': " . $sub->map(fn ($s) => $s->name)->implode(', ') . ' — which one?']];
            }
            return [['account_type' => $typeRef, 'account_sub_type' => $sub->first()->code], null];
        }
        return [[], null];
    }

    /** Account name/number → Account; error array on miss/ambiguous. */
    private function accAccountResolve(string $ref): Account|array
    {
        $ref = trim($ref);
        $q = fn () => Account::query()->where('is_active', true)
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('account_number', 'like', "%{$ref}%"))
            ->orderBy('account_number')->limit(8)->get();
        $found = $q();
        if ($found->isEmpty() && ctype_digit($ref)) {
            $byId = Account::where('id', (int) $ref)->where('is_active', true)->first();
            $found = $byId ? collect([$byId]) : $found;
        }
        return match (true) {
            $found->isEmpty() => ['summary' => "No active account matching '{$ref}' — list_accounts searches the chart."],
            $found->count() === 1 => $found->first(),
            default => ['summary' => "Several accounts match '{$ref}': "
                . $found->map(fn ($x) => "{$x->account_number} {$x->name}")->implode(', ') . ' — which one?'],
        };
    }

    /** English sort word → the controller's sort key; unknown → null (ignored). */
    private function accSortMap(string $word, array $map, ?string $allowPrefix = null): ?string
    {
        $w = strtolower(trim(str_replace('-', '_', $word)));
        if ($allowPrefix && str_starts_with($w, $allowPrefix)) {
            return $w; // bucket_<key> passthrough — the controller understands it
        }
        return $map[$w] ?? null;
    }

    /** source_type code → English label (never a raw code to the user). */
    private function accSourceLabel(?string $sourceType): string
    {
        $st = strtolower(trim((string) $sourceType));
        if ($st === '') {
            return 'manual journals';
        }
        return self::ACC_SOURCE_LABELS[$st] ?? $this->posLabel($st);
    }
}
