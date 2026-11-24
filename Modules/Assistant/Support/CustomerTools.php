<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Customers — the assistant can work the whole Customers page: list/detail
 * reads, full customer CRUD, and the Customer Reports surface (summary,
 * top customers, credit analysis, per-customer transactions and the
 * running-balance ledger/statement) plus the live balance endpoint
 * (outstanding + credit limit + store-credit balance).
 *
 * Writes preview first with a one-time confirm_token, then replay the
 * REAL CustomerController — same validation, branch scoping, auto CU-
 * code, Walk-in protection, usage-checked delete and audit trail.
 */
trait CustomerTools
{
    /** The controller's create/update field whitelist (update drops branch_id — immutable). */
    private const CUSTOMER_FIELDS = [
        'name', 'type', 'email', 'phone', 'alt_phone', 'tax_number', 'registration_number',
        'address', 'city', 'state', 'postal_code', 'country', 'opening_balance',
        'credit_limit', 'payment_terms', 'notes', 'is_active', 'notification_opt_out',
    ];

    private const CUSTOMER_TOOLS = [
        'list_customers' => [
            'description' => 'List customers (the Customers page) — name, code, type, phone, email, city, active status, location. Filter by search (name/code/phone/email), type individual|business, active status or location. Answers "show all customers", "find AARONS CLINIC", "which customers are inactive".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Name, code, phone or email'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean', 'description' => 'true = active only, false = deactivated only'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code — shows its own plus company-level customers; "head office" = company-level only'],
                'page' => ['type' => 'integer'],
            ],
            'permission' => 'customers.view',
            'handler' => 't_list_customers',
        ],
        'get_customer' => [
            'description' => 'Full detail of one customer by name, CU-… code or phone — EVERY form field: type, email/phones, tax & registration numbers, full address, opening balance, credit limit, payment terms, notes, active/deactivated, notification opt-out, owning location — plus LIVE money data (total outstanding vs credit limit, store-credit balance, sales count/revenue/paid, last sale date) and linked-record counts. Use for "tell me about customer X", "how much do they owe", "what is their credit limit".',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name, CU-… code or phone'],
            ],
            'permission' => 'customers.view',
            'handler' => 't_get_customer',
        ],
        'customer_statement' => [
            'description' => 'The customer statement — chronological ledger entries (debit = sales charged to them, credit = payments/returns) with opening/closing balance, total debit/credit, advance/store-credit balance and BALANCE OWED. Filter by date range and location. Answers "how much does AARONS CLINIC owe us", "show their statement", "what did they buy last quarter".',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name, CU-… code or phone'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'customers.reports',
            'handler' => 't_customer_statement',
        ],
        'customer_transactions' => [
            'description' => 'Everything that happened with one customer: their sales invoices (number, date, status, payment status, totals, balance), payments collected (number, date, method, amount, reference) and sales returns — with rollup totals. Answers "show me their invoices", "what have they paid", "any returns".',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name, CU-… code or phone'],
            ],
            'permission' => 'customers.reports',
            'handler' => 't_customer_transactions',
        ],
        'customers_report' => [
            'description' => 'Customer analytics (the Customer Reports page): totals — customer count, active/business/individual, new this month, combined credit limit, sales orders, revenue, collected, OUTSTANDING, credit-utilization % and over-limit count; the top customers by revenue; and the credit analysis (per-customer limit vs outstanding vs utilization). Filter by date range, type, active status, location. Answers "total owed by customers", "top customers", "who is over their credit limit".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'customers.reports',
            'handler' => 't_customers_report',
        ],
        'customers_report_trend' => [
            'description' => 'The Customer Report revenue TREND chart — revenue from live sales per period (daily|weekly|monthly|yearly, defaults to the current full year, zero-filled periods) across the filtered customer set. Answers "revenue by month for business customers", "when did individual customers buy".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters SALE dates inside the aggregates'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'customers.reports',
            'handler' => 't_customers_report_trend',
        ],
        'customers_report_breakdown' => [
            'description' => 'A Customer Report breakdown tab — dimension: top_customers (full ranked table with orders/revenue/paid/outstanding/last order/credit limit/utilization) | branch (customer count, revenue, outstanding per branch) | type (count, revenue, outstanding, avg order per individual/business) | credit_analysis (limit vs outstanding vs utilization with OK/Near Limit/Over Limit/No Limit status). Answers "customers per branch", "business vs individual revenue", "who is near their credit limit".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'top_customers | branch | type | credit_analysis'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters SALE dates inside the aggregates'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Name or CU-… code substring'],
            ],
            'permission' => 'customers.reports',
            'handler' => 't_customers_report_breakdown',
        ],
        'customers_report_details' => [
            'description' => 'The Customer Report DETAILS grid — every customer with their aggregated live-sales numbers: name, code, type, phone, city, branch, active flag, orders, revenue, paid, outstanding, last order date. Searchable (name/code/type/phone/city/branch/status), sortable, paginated. Answers "list all customers with what they bought and owe".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters SALE dates inside the aggregates'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Search across name/code/type/phone/city/branch/active'],
                'sort' => ['type' => 'string', 'description' => 'name | type | phone | city | branch | is_active | total_orders | total_revenue | total_outstanding | last_order_date'],
                'direction' => ['type' => 'string', 'description' => 'asc (default) | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'customers.reports',
            'handler' => 't_customers_report_details',
        ],
        'create_customer' => [
            'description' => 'Create a customer — the ENTIRE Customers-page form: name (required), type individual|business, email, phone, alt_phone, tax_number, registration_number, address/city/state/postal_code/country, opening_balance, credit_limit, payment_terms, notes, active (default true), notification_opt_out, location (branch or "head office" = company-level). The system assigns the CU-… code automatically. Preview → confirm_token → replays the real controller (validation, branch scoping, audit).',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'type' => ['type' => 'string', 'description' => 'individual | business (default business)'],
                'email' => ['type' => 'string'],
                'phone' => ['type' => 'string'],
                'alt_phone' => ['type' => 'string'],
                'tax_number' => ['type' => 'string'],
                'registration_number' => ['type' => 'string'],
                'address' => ['type' => 'string'],
                'city' => ['type' => 'string'],
                'state' => ['type' => 'string'],
                'postal_code' => ['type' => 'string'],
                'country' => ['type' => 'string'],
                'opening_balance' => ['type' => 'number', 'description' => 'What they already owe you'],
                'credit_limit' => ['type' => 'number', 'description' => 'Max unpaid balance allowed'],
                'payment_terms' => ['type' => 'string', 'description' => 'e.g. "Net 30", "Cash"'],
                'notes' => ['type' => 'string'],
                'active' => ['type' => 'boolean', 'description' => 'Default true; false = deactivated (hidden from pickers)'],
                'notification_opt_out' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"; defaults to your working branch'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'customers.create',
            'handler' => 't_create_customer',
        ],
        'update_customer' => [
            'description' => 'Edit a customer — merged fields (only what you name changes; everything else keeps its live value). Same field set as create EXCEPT the owning location is fixed at creation. "Deactivate" = active:false (hides from pickers, history intact — safer than delete). Use it to raise/lower a credit_limit too. Preview shows exactly which fields change old→new → confirm_token → replays the real controller.',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name, CU-… code or phone'],
                'name' => ['type' => 'string'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'email' => ['type' => 'string'],
                'phone' => ['type' => 'string'],
                'alt_phone' => ['type' => 'string'],
                'tax_number' => ['type' => 'string'],
                'registration_number' => ['type' => 'string'],
                'address' => ['type' => 'string'],
                'city' => ['type' => 'string'],
                'state' => ['type' => 'string'],
                'postal_code' => ['type' => 'string'],
                'country' => ['type' => 'string'],
                'opening_balance' => ['type' => 'number'],
                'credit_limit' => ['type' => 'number'],
                'payment_terms' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'active' => ['type' => 'boolean', 'description' => 'false deactivates (hides from pickers), true reactivates'],
                'notification_opt_out' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'customers.edit',
            'handler' => 't_update_customer',
        ],
        'delete_customer' => [
            'description' => 'Delete a customer — soft-deletes to the recycle bin. The Walk-in customer can NEVER be deleted (anonymous sales need it). REFUSED while the customer is referenced by sales, quotations, proformas or sales returns (the preview runs the same usage check and names what blocks it — deactivating via update_customer is the safe alternative). Preview → confirm_token → replays the real controller.',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name, CU-… code or phone'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'customers.delete',
            'handler' => 't_delete_customer',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_list_customers(array $a): array
    {
        $params = ['page' => max(1, (int) ($a['page'] ?? 1)), 'per_page' => 25];
        foreach (['search' => 'search', 'type' => 'type'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (isset($params['type']) && ! in_array($params['type'], ['individual', 'business'], true)) {
            return ['summary' => 'Customer type is individual or business.'];
        }
        if (array_key_exists('active', $a)) {
            $params['is_active'] = $a['active'] ? 1 : 0;
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return $loc;
            }
            $params['branch_id'] = $loc;
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerController::class)
            ->index(Request::create('/api/customers', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($c) => [
            'name' => $c['name'], 'code' => $c['code'], 'type' => $c['type'] ?? '—',
            'phone' => $c['phone'] ?? '—', 'email' => $c['email'] ?? '—',
            'city' => $c['city'] ?? '—',
            'limit' => $c['credit_limit'] !== null ? (float) $c['credit_limit'] : '—',
            'status' => $c['is_active'] ? 'active' : 'inactive',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' customer(s)' . ($rows->isEmpty() ? '.' : " — page {$page['current_page']} of {$page['last_page']}."),
            'table' => self::tbl(
                [$this->col('name', 'Name'), $this->col('code', 'Code'), $this->col('type', 'Type'),
                    $this->col('phone', 'Phone'), $this->col('email', 'Email'), $this->col('city', 'City'),
                    $this->col('limit', 'Credit Limit', 'currency'), $this->col('status', 'Status')],
                $rows->all()
            ),
        ];
    }

    private function t_get_customer(array $a): array
    {
        $customer = $this->resolveCustomerOrError($a);
        if (is_array($customer)) {
            return $customer;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerController::class)
            ->show($customer));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];

        // The live balance endpoint — outstanding, limit, store credit.
        $balance = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerController::class)
            ->balance($customer));
        $b = is_array($balance) ? [] : ($balance->getData(true)['data'] ?? []);

        // Sales totals + linked counts.
        $sales = DB::table('sales')->where('customer_id', $customer->id)->whereNull('deleted_at');
        $linked = [
            'sales' => (clone $sales)->count(),
            'quotations' => DB::table('quotations')->where('customer_id', $customer->id)->whereNull('deleted_at')->count(),
            'proformas' => DB::table('proformas')->where('customer_id', $customer->id)->whereNull('deleted_at')->count(),
            'sales_returns' => DB::table('sales_returns')->where('customer_id', $customer->id)->whereNull('deleted_at')->count(),
        ];
        $totals = (clone $sales)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
            ->selectRaw('COALESCE(SUM(grand_total),0) as revenue, COALESCE(SUM(amount_paid),0) as paid, COALESCE(SUM(balance_due),0) as outstanding, MAX(sale_date) as last_sale')->first();

        $fieldRows = collect([
            ['field' => 'Code', 'value' => $c['code']], ['field' => 'Type', 'value' => $c['type'] ?? '—'],
            ['field' => 'Email', 'value' => $c['email'] ?? '—'], ['field' => 'Phone', 'value' => $c['phone'] ?? '—'],
            ['field' => 'Alt phone', 'value' => $c['alt_phone'] ?? '—'],
            ['field' => 'Tax number', 'value' => $c['tax_number'] ?? '—'],
            ['field' => 'Registration #', 'value' => $c['registration_number'] ?? '—'],
            ['field' => 'Address', 'value' => collect([$c['address'] ?? null, $c['city'] ?? null, $c['state'] ?? null, $c['postal_code'] ?? null, $c['country'] ?? null])->filter()->implode(', ') ?: '—'],
            ['field' => 'Opening balance', 'value' => number_format((float) ($c['opening_balance'] ?? 0), 2)],
            ['field' => 'Credit limit', 'value' => $c['credit_limit'] !== null ? number_format((float) $c['credit_limit'], 2) : 'unlimited'],
            ['field' => 'Store credit', 'value' => number_format((float) ($c['credit_balance'] ?? 0), 2)],
            ['field' => 'Payment terms', 'value' => $c['payment_terms'] ?? '—'],
            ['field' => 'Location', 'value' => $c['branch_id'] ? (\App\Models\Branch::find($c['branch_id'])?->name ?? "branch #{$c['branch_id']}") : 'Head Office (company-level)'],
            ['field' => 'Status', 'value' => $c['is_active'] ? 'active' : 'deactivated'],
            ['field' => 'Notifications', 'value' => ! empty($c['notification_opt_out']) ? 'opted out' : 'subscribed'],
            ['field' => 'Notes', 'value' => $c['notes'] ?? '—'],
        ]);

        $overLimit = isset($b['credit_limit'], $b['total_outstanding'])
            && $b['credit_limit'] !== null && (float) $b['total_outstanding'] > (float) $b['credit_limit'];

        return [
            'summary' => "{$c['name']} [{$c['code']}] — " . ($c['is_active'] ? 'active' : 'deactivated')
                . " {$c['type']} customer. {$linked['sales']} sale(s): " . number_format((float) $totals->revenue, 2)
                . ' revenue, ' . number_format((float) $totals->paid, 2) . ' collected, '
                . number_format((float) ($b['total_outstanding'] ?? $totals->outstanding), 2) . ' OWED'
                . (isset($b['credit_limit']) && $b['credit_limit'] !== null ? ' (limit ' . number_format((float) $b['credit_limit'], 2) . ($overLimit ? ' — OVER LIMIT' : '') . ')' : '')
                . ((float) ($b['credit_balance'] ?? 0) > 0 ? ', store credit ' . number_format((float) $b['credit_balance'], 2) . ' held' : '')
                . ($totals->last_sale ? "; last sale {$totals->last_sale}" : '') . '.',
            'table' => self::tbl([$this->col('field', 'Field'), $this->col('value', 'Value')], $fieldRows->all()),
            'data' => [
                'id' => $c['id'], 'linked_records' => $linked,
                'money' => [
                    'total_outstanding' => (float) ($b['total_outstanding'] ?? $totals->outstanding),
                    'credit_limit' => $b['credit_limit'] ?? ($c['credit_limit'] !== null ? (float) $c['credit_limit'] : null),
                    'credit_balance' => (float) ($b['credit_balance'] ?? 0),
                    'over_limit' => $overLimit,
                    'revenue' => (float) $totals->revenue, 'collected' => (float) $totals->paid,
                    'last_sale_date' => $totals->last_sale,
                ],
            ],
        ];
    }

    private function t_customer_statement(array $a): array
    {
        $customer = $this->resolveCustomerOrError($a);
        if (is_array($customer)) {
            return $customer;
        }
        $params = [];
        foreach (['date_from', 'date_to'] as $k) {
            if (! empty($a[$k])) {
                $params[$k] = $a[$k];
            }
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return $loc;
            }
            $params['branch_id'] = $loc;
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerReportController::class)
            ->ledger(Request::create("/api/customer-reports/{$customer->id}/ledger", 'GET', $params), $customer));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'];
        $entries = collect($d['entries'] ?? [])->take(25)->map(fn ($e) => [
            'date' => $e['date'], 'ref' => $e['reference'], 'type' => $e['type'],
            'debit' => (float) ($e['debit'] ?? 0), 'credit' => (float) ($e['credit'] ?? 0),
            'balance' => (float) ($e['balance'] ?? 0), 'status' => $this->posLabel($e['payment_status'] ?? ''),
        ]);
        return [
            'summary' => "{$customer->name} statement: opening " . number_format((float) $d['opening_balance'], 2)
                . ', sales ' . number_format((float) $d['total_debit'], 2)
                . ', collected ' . number_format((float) $d['total_credit'], 2)
                . ' → CLOSING BALANCE ' . number_format((float) $d['closing_balance'], 2)
                . ' they owe'
                . ((float) ($d['advance_balance'] ?? 0) > 0 ? ' (store credit ' . number_format((float) $d['advance_balance'], 2) . ' held)' : '')
                . ' across ' . count($d['entries'] ?? []) . ' entr' . (count($d['entries'] ?? []) === 1 ? 'y' : 'ies') . '.',
            'table' => self::tbl(
                [$this->col('date', 'Date', 'date'), $this->col('ref', 'Reference'), $this->col('type', 'Type'),
                    $this->col('debit', 'Debit', 'currency'), $this->col('credit', 'Credit', 'currency'),
                    $this->col('balance', 'Balance', 'currency'), $this->col('status', 'Pay Status')],
                $entries->all()
            ),
            'data' => \Illuminate\Support\Arr::only($d, ['opening_balance', 'closing_balance', 'total_debit', 'total_credit', 'total_sale_count', 'total_sale_amount', 'total_paid_amount', 'advance_balance', 'balance_due']),
        ];
    }

    private function t_customer_transactions(array $a): array
    {
        $customer = $this->resolveCustomerOrError($a);
        if (is_array($customer)) {
            return $customer;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerReportController::class)
            ->transactions($customer));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'];
        $t = $d['summary']['totals'] ?? [];

        $saleRows = collect($d['sales'] ?? [])->take(15)->map(fn ($s) => [
            'inv' => $s['invoice_no'], 'date' => $s['sale_date'], 'status' => $this->posLabel($s['status']),
            'pay' => $this->posLabel($s['payment_status']), 'total' => (float) $s['grand_total'],
            'paid' => (float) $s['amount_paid'], 'due' => (float) $s['balance_due'],
            'branch' => $s['branch'] ?? 'Head Office',
        ]);
        $payRows = collect($d['payments'] ?? [])->take(15)->map(fn ($p) => [
            'no' => $p['payment_no'], 'inv' => $p['invoice_no'], 'date' => $p['payment_date'],
            'amount' => (float) $p['amount'], 'method' => $this->posLabel($p['payment_method']), 'ref' => $p['reference_no'] ?? '—',
        ]);

        return [
            'summary' => "{$customer->name}: " . ($t['total_orders'] ?? 0) . ' sale(s) worth '
                . number_format((float) ($t['total_revenue'] ?? 0), 2) . ', ' . ($t['total_payments'] ?? 0)
                . ' payment(s) totalling ' . number_format((float) ($t['total_payment_amount'] ?? 0), 2)
                . ', outstanding ' . number_format((float) ($t['total_outstanding'] ?? 0), 2)
                . (($t['total_returns'] ?? 0) ? ', ' . $t['total_returns'] . ' return(s) worth ' . number_format((float) $t['total_return_amount'], 2) : '')
                . '.',
            'table_sales' => self::tbl(
                [$this->col('inv', 'Invoice'), $this->col('date', 'Date', 'date'), $this->col('status', 'Status'),
                    $this->col('pay', 'Payment'), $this->col('total', 'Total', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('due', 'Due', 'currency'), $this->col('branch', 'Location')],
                $saleRows->all()
            ),
            'table_payments' => self::tbl(
                [$this->col('no', 'Payment #'), $this->col('inv', 'For Invoice'), $this->col('date', 'Date', 'date'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('method', 'Method'), $this->col('ref', 'Reference')],
                $payRows->all()
            ),
        ];
    }

    private function t_customers_report(array $a): array
    {
        [$params, $err] = $this->customerReportParams($a);
        if ($err) {
            return $err;
        }

        $ctrl = app(\App\Http\Controllers\POSbot\CustomerReportController::class);
        $summaryRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/customer-reports/summary', 'GET', $params)));
        if (is_array($summaryRes)) {
            return $summaryRes;
        }
        $s = $summaryRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_customers']} customer(s) — {$s['active_customers']} active ({$s['business_customers']} business, {$s['individual_customers']} individual), {$s['new_customers_this_month']} new this month. "
                . "Sales: {$s['total_orders']} order(s), " . number_format($s['total_revenue'], 2) . ' revenue, '
                . number_format($s['total_collected'], 2) . ' collected, ' . number_format($s['total_outstanding'], 2) . ' OUTSTANDING'
                . ' — credit utilization ' . $s['credit_utilization_pct'] . '%' . ($s['customers_over_credit_limit'] ? ", {$s['customers_over_credit_limit']} OVER their limit" : '') . '.',
            'data' => $this->posTranslateDeep($s),
        ];

        $topRes = $this->callSalesEndpoint(fn () => $ctrl->topCustomers(Request::create('/api/customer-reports/top-customers', 'GET', $params)));
        if (! is_array($topRes)) {
            $top = collect($topRes->getData(true)['data'] ?? [])->take(10)->map(fn ($r) => [
                'customer' => $r['name'] ?? $r['customer_name'] ?? '—',
                'orders' => (int) ($r['total_orders'] ?? $r['order_count'] ?? $r['sales_count'] ?? 0),
                'revenue' => (float) ($r['total_revenue'] ?? $r['revenue'] ?? $r['total_sales'] ?? 0),
                'outstanding' => (float) ($r['total_outstanding'] ?? $r['outstanding'] ?? 0),
            ])->all();
            if ($top) {
                $out['table_top'] = self::tbl(
                    [$this->col('customer', 'Top Customer'), $this->col('orders', 'Orders', 'number'),
                        $this->col('revenue', 'Revenue', 'currency'), $this->col('outstanding', 'Outstanding', 'currency')],
                    $top
                );
            }
        }

        // Credit analysis is enrichment — never let it sink the report.
        try {
            $creditRes = $this->callSalesEndpoint(fn () => $ctrl->creditAnalysis(Request::create('/api/customer-reports/credit-analysis', 'GET', $params)));
        } catch (\Throwable) {
            $creditRes = [];
        }
        if (! is_array($creditRes)) {
            $credit = collect($creditRes->getData(true)['data'] ?? [])->take(10)->map(fn ($r) => [
                'customer' => $r['customer_name'] ?? $r['name'] ?? '—',
                'limit' => $r['credit_limit'] !== null ? (float) $r['credit_limit'] : '—',
                'outstanding' => (float) ($r['total_outstanding'] ?? 0),
                'util' => ($r['credit_utilization_pct'] ?? 0) . '%',
                'status' => $this->posLabel($r['status']) ?? '—',
            ])->all();
            if ($credit) {
                $out['table_credit'] = self::tbl(
                    [$this->col('customer', 'Customer'), $this->col('limit', 'Limit', 'currency'),
                        $this->col('outstanding', 'Outstanding', 'currency'), $this->col('util', 'Utilization'),
                        $this->col('status', 'Status')],
                    $credit
                );
            }
        }

        // Charts — the pies and bars the page renders under the KPI cards.
        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/customer-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'type_distribution' => ['Customer type', 'Customers'],
                'status_distribution' => ['Status', 'Customers'],
                'top_by_revenue' => ['Top customer by revenue', 'Revenue'],
                'top_by_outstanding' => ['Top customer by outstanding', 'Outstanding'],
            ] as $key => [$label, $valueLabel]) {
                $rows = collect($c[$key] ?? [])->map(fn ($r) => ['slice' => $r['label'], 'value' => $r['value']])->all();
                if ($rows) {
                    $out['table_' . $key] = self::tbl(
                        [$this->col('slice', $label), $this->col('value', $valueLabel, $key === 'type_distribution' || $key === 'status_distribution' ? 'number' : 'currency')],
                        $rows
                    );
                }
            }
        }
        return $out;
    }

    private function t_customers_report_trend(array $a): array
    {
        [$params, $err] = $this->customerReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerReportController::class)
            ->charts(Request::create('/api/customer-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $rows = collect($trend[0]['data'] ?? [])->map(fn ($p) => [
            'period' => $p['label'], 'revenue' => (float) $p['value'],
        ])->all();
        return [
            'summary' => ucfirst($groupBy) . ' customer-revenue trend — ' . count($rows) . ' period(s), '
                . collect($rows)->filter(fn ($r) => $r['revenue'] > 0)->count() . ' with sales.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('revenue', 'Revenue', 'currency')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_customers_report_breakdown(array $a): array
    {
        [$params, $err] = $this->customerReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'top_customers' => ['top-customers', 'topCustomers'],
            'top' => ['top-customers', 'topCustomers'],
            'branch' => ['by-branch', 'byBranch'],
            'type' => ['by-type', 'byType'],
            'credit_analysis' => ['credit-analysis', 'creditAnalysis'],
            'credit' => ['credit-analysis', 'creditAnalysis'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: top_customers, branch, type, credit_analysis.'];
        }
        [$path, $method] = $map[$dim];
        if ($dim === 'top') {
            $dim = 'top_customers';
        }
        if ($dim === 'credit') {
            $dim = 'credit_analysis';
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerReportController::class)
            ->{$method}(Request::create("/api/customer-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'top_customers' => [
                [$this->col('name', 'Customer'), $this->col('code', 'Code'), $this->col('type', 'Type'),
                    $this->col('orders', 'Orders', 'number'), $this->col('revenue', 'Revenue', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('outstanding', 'Outstanding', 'currency'),
                    $this->col('last', 'Last Order', 'date'), $this->col('util', 'Credit %')],
                $rows->map(fn ($r) => ['name' => $r['customer_name'], 'code' => $r['customer_code'], 'type' => $this->posLabel($r['type']),
                    'orders' => $r['total_orders'], 'revenue' => $r['total_revenue'], 'paid' => $r['total_paid'],
                    'outstanding' => $r['total_outstanding'], 'last' => $r['last_order_date'],
                    'util' => $r['credit_utilization_pct'] . '%'])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('count', 'Customers', 'number'),
                    $this->col('revenue', 'Revenue', 'currency'), $this->col('outstanding', 'Outstanding', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'count' => $r['customer_count'],
                    'revenue' => $r['total_revenue'], 'outstanding' => $r['total_outstanding']])->all(),
            ],
            'type' => [
                [$this->col('type', 'Type'), $this->col('count', 'Customers', 'number'),
                    $this->col('revenue', 'Revenue', 'currency'), $this->col('outstanding', 'Outstanding', 'currency'),
                    $this->col('avg', 'Avg Order', 'currency')],
                $rows->map(fn ($r) => ['type' => $r['type_label'], 'count' => $r['customer_count'],
                    'revenue' => $r['total_revenue'], 'outstanding' => $r['total_outstanding'],
                    'avg' => $r['avg_order_value']])->all(),
            ],
            'credit_analysis' => [
                [$this->col('name', 'Customer'), $this->col('limit', 'Credit Limit', 'currency'),
                    $this->col('opening', 'Opening Bal', 'currency'), $this->col('outstanding', 'Outstanding', 'currency'),
                    $this->col('util', 'Utilization'), $this->col('status', 'Status')],
                $rows->map(fn ($r) => ['name' => $r['customer_name'],
                    'limit' => $r['credit_limit'] !== null ? (float) $r['credit_limit'] : '—',
                    'opening' => (float) $r['opening_balance'], 'outstanding' => (float) $r['total_outstanding'],
                    'util' => $r['credit_utilization_pct'] . '%', 'status' => $this->posLabel($r['status'])])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $rows->all(),
        ];
    }

    private function t_customers_report_details(array $a): array
    {
        [$params, $err] = $this->customerReportParams($a);
        if ($err) {
            return $err;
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerReportController::class)
            ->details(Request::create('/api/customer-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($c) => [
            'name' => $c['name'], 'code' => $c['code'] ?? '—', 'type' => $c['type'],
            'phone' => $c['phone'] ?? '—', 'city' => $c['city'] ?? '—',
            'branch' => $c['branch']['name'] ?? 'Company',
            'active' => ! empty($c['is_active']) ? 'yes' : 'no',
            'orders' => (int) $c['total_orders'], 'revenue' => (float) $c['total_revenue'],
            'paid' => (float) $c['total_paid'], 'outstanding' => (float) $c['total_outstanding'],
            'last' => $c['last_order_date'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' customer(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('name', 'Customer'), $this->col('code', 'Code'), $this->col('type', 'Type'),
                    $this->col('phone', 'Phone'), $this->col('city', 'City'), $this->col('branch', 'Branch'),
                    $this->col('active', 'Active'), $this->col('orders', 'Orders', 'number'),
                    $this->col('revenue', 'Revenue', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency'), $this->col('last', 'Last Order', 'date')],
                $rows->all()
            ),
        ];
    }

    /** Map friendly report args → the controller's filter params (identical across every endpoint). */
    private function customerReportParams(array $a): array
    {
        $params = [];
        foreach (['date_from', 'date_to', 'search'] as $k) {
            if (! empty($a[$k])) {
                $params[$k] = $a[$k];
            }
        }
        if (! empty($a['type'])) {
            $t = mb_strtolower(trim((string) $a['type']));
            if (! in_array($t, ['business', 'individual'], true)) {
                return [null, ['summary' => 'Customer type is business or individual.']];
            }
            $params['type'] = $t;
        }
        if (array_key_exists('active', $a)) {
            $params['is_active'] = $a['active'] ? 1 : 0;
        }
        if (($loc = $this->adjustmentLocationParam($a)) !== null) {
            if (is_array($loc)) {
                return [null, $loc];
            }
            $params['branch_id'] = $loc;
        }
        return [$params, null];
    }

    // =====================================================================
    // Writes — preview → confirm_token → real controller
    // =====================================================================

    private function t_create_customer(array $a, $user): array
    {
        [$payload, $err] = $this->buildCustomerPayload($a, null);
        if ($err) {
            return ['summary' => $err];
        }

        $scope = 'cust-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_customer', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — nothing saved yet: create customer "' . $payload['name'] . '"'
                    . (! empty($payload['type']) ? " ({$payload['type']})" : '')
                    . ' at ' . $this->locationName((int) ($payload['branch_id'] ?? 0))
                    . (! empty($payload['credit_limit']) ? ', credit limit ' . number_format((float) $payload['credit_limit'], 2) : '')
                    . (! empty($payload['opening_balance']) ? ', opening balance ' . number_format((float) $payload['opening_balance'], 2) : '')
                    . '. The system assigns the CU-… code. Show this, ask the user to confirm, then call again with confirm_token.',
                'table' => self::tbl([$this->col('field', 'Field'), $this->col('value', 'Value')],
                    collect($payload)->except(['branch_id'])->map(fn ($v, $k) => ['field' => $k, 'value' => is_bool($v) ? ($v ? 'yes' : 'no') : (string) ($v ?? '—')])->values()->all()),
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->custPending($user, 'create_customer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerController::class)
            ->store(Request::create('/api/customers', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        return [
            'summary' => "Created customer {$c['name']} [{$c['code']}]" . (! ($c['is_active'] ?? true) ? ' (deactivated)' : '')
                . ' — available to sales, quotations and proformas now.',
            'data' => ['id' => $c['id'], 'code' => $c['code'], 'name' => $c['name']],
        ];
    }

    private function t_update_customer(array $a, $user): array
    {
        $customer = $this->resolveCustomerOrError($a);
        if (is_array($customer)) {
            return $customer;
        }
        [$payload, $err] = $this->buildCustomerPayload($a, $customer);
        if ($err) {
            return ['summary' => $err];
        }

        $scope = "cust-update:{$customer->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_customer', $scope, $user)) {
            $changeRows = collect($payload)->map(fn ($v, $k) => [
                'field' => $k,
                'from' => is_bool($customer->{$k}) ? ($customer->{$k} ? 'yes' : 'no') : (string) ($customer->{$k} ?? '—'),
                'to' => is_bool($v) ? ($v ? 'yes' : 'no') : (string) ($v ?? '—'),
            ])->filter(fn ($r) => $r['from'] !== $r['to'])->values();
            return [
                'summary' => $changeRows->isEmpty()
                    ? "PREVIEW — nothing to change: every field already holds the value you gave for {$customer->name}."
                    : "PREVIEW ONLY — nothing saved yet: edit {$customer->name} [{$customer->code}] — {$changeRows->count()} field(s) change below. The owning location is fixed at creation and can't move. Show this, ask the user to confirm, then call again with confirm_token.",
                'table' => self::tbl([$this->col('field', 'Field'), $this->col('from', 'Now'), $this->col('to', 'Will become')], $changeRows->all()),
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->custPending($user, 'update_customer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerController::class)
            ->update(Request::create("/api/customers/{$customer->id}", 'PUT', $payload), $customer->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $c = $res->getData(true)['data'];
        return [
            'summary' => "Updated {$c['name']} [{$c['code']}]" . (! ($c['is_active'] ?? true) ? ' — now deactivated (hidden from pickers)' : '') . '.',
            'data' => ['id' => $c['id'], 'code' => $c['code'], 'name' => $c['name'], 'is_active' => (bool) ($c['is_active'] ?? true)],
        ];
    }

    private function t_delete_customer(array $a, $user): array
    {
        $customer = $this->resolveCustomerOrError($a);
        if (is_array($customer)) {
            return $customer;
        }

        // The controller's protections — surface them BEFORE issuing a token.
        $walkInId = Customer::withoutGlobalScopes()
            ->where('company_id', $customer->company_id)
            ->where('name', 'like', '%walk%')
            ->value('id');
        if ($walkInId && (int) $customer->id === (int) $walkInId) {
            return ['summary' => 'The Walk-in customer is required for anonymous sales and reports — it can never be deleted. Deactivate it instead if needed.'];
        }
        $usage = collect([
            'sales' => DB::table('sales')->where('customer_id', $customer->id)->exists(),
            'quotations' => DB::table('quotations')->where('customer_id', $customer->id)->exists(),
            'proformas' => DB::table('proformas')->where('customer_id', $customer->id)->exists(),
            'sales returns' => DB::table('sales_returns')->where('customer_id', $customer->id)->exists(),
        ])->filter()->keys();
        if ($usage->isNotEmpty()) {
            return ['summary' => "{$customer->name} can't be deleted — it's referenced by {$usage->implode(', ')} (including trashed records, which would resurrect the link). Deactivate it instead: update_customer with active=false removes it from pickers while keeping history."];
        }

        $scope = "cust-delete:{$customer->id}";
        if (! self::confirmTokenValid($a, 'delete_customer', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: delete customer {$customer->name} [{$customer->code}] — it moves to the recycle bin (restorable). Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->custPending($user, 'delete_customer', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\CustomerController::class)
            ->destroy($customer->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Deleted {$customer->name} [{$customer->code}] — moved to the recycle bin."];
    }

    // =====================================================================
    // Payload & resolvers
    // =====================================================================

    /**
     * Friendly args → the controller's exact field set. Create sends only
     * given keys (DB defaults handle the rest); update resends existing
     * values for every field, overriding only what was named.
     */
    private function buildCustomerPayload(array $a, ?Customer $existing): array
    {
        $out = $existing
            ? collect(self::CUSTOMER_FIELDS)->mapWithKeys(fn ($f) => [$f => $existing->{$f}])->all()
            : [];

        foreach (self::CUSTOMER_FIELDS as $field) {
            $key = $field === 'is_active' ? 'active' : $field;
            if (array_key_exists($key, $a)) {
                $out[$field] = $a[$key];
            }
        }

        if (trim((string) ($out['name'] ?? '')) === '') {
            return [null, 'The customer needs a name.'];
        }
        if (isset($out['type']) && ! in_array(mb_strtolower((string) $out['type']), ['individual', 'business'], true)) {
            return [null, 'type is individual or business.'];
        }
        if (isset($out['type'])) {
            $out['type'] = mb_strtolower((string) $out['type']);
        }
        if (! empty($out['email']) && ! filter_var($out['email'], FILTER_VALIDATE_EMAIL)) {
            return [null, "'{$out['email']}' doesn't look like an email address — check it or leave email off."];
        }
        if (isset($a['opening_balance']) && $a['opening_balance'] !== null && $a['opening_balance'] !== '') {
            $out['opening_balance'] = (float) $a['opening_balance'];
        }
        if (isset($a['credit_limit']) && $a['credit_limit'] !== null && $a['credit_limit'] !== '') {
            $out['credit_limit'] = (float) $a['credit_limit'];
        }

        if (! $existing) {
            $locRef = trim((string) ($a['location'] ?? $a['branch'] ?? ''));
            if ($locRef !== '') {
                $loc = $this->resolveTransferLocation($locRef);
                if (is_array($loc)) {
                    return [null, str_replace('{side}', 'location', $loc['summary'])];
                }
                $out['branch_id'] = $loc;
            } else {
                $out['branch_id'] = session('current_branch_id') ? (int) session('current_branch_id') : 0;
            }
        }

        return [$out, null];
    }

    /**
     * Any-status customer resolver (branch-scoped like the supplier one):
     * reads, edits, ledgers and deletes must all find DEACTIVATED customers —
     * only the sale paths need active-only matching.
     */
    private function resolveCustomerAny(string $ref): Customer|\Illuminate\Support\Collection|null
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        $scoped = fn ($w) => $w
            ->when(\App\Support\BranchScope::accessibleIds() !== null, function ($q) {
                $accessible = \App\Support\BranchScope::accessibleIds();
                $q->where(fn ($x) => $x->whereIn('branch_id', $accessible)->orWhereNull('branch_id'));
            });
        $exact = Customer::query()
            ->where(fn ($w) => $w->whereRaw('LOWER(code) = ?', [mb_strtolower($ref)])
                ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($ref)]))
            ->where($scoped)->first();
        if ($exact) {
            return $exact;
        }
        if (ctype_digit($ref) && ($byId = Customer::where('id', (int) $ref)->where($scoped)->first())) {
            return $byId;
        }
        $like = Customer::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%")->orWhere('phone', 'like', "%{$ref}%"))
            ->where($scoped)->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveCustomerOrError(array $a): Customer|array
    {
        $ref = trim((string) ($a['customer'] ?? $a['name'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Which customer? Give me a name, CU-… code or phone (list_customers shows them).'];
        }
        $found = $this->resolveCustomerAny($ref);
        if ($found instanceof Customer) {
            return $found;
        }
        if ($found instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several customers match '{$ref}': " . $found->map(fn ($c) => "{$c->name} [{$c->code}]" . ($c->is_active ? '' : ' (deactivated)'))->implode(', ') . ' — which one?'];
        }
        return ['summary' => "No customer matching '{$ref}' — list_customers shows the real names and CU-… codes."];
    }

    /** Cache a pending write so the token survives tool-budget trimming on "yes". */
    private function custPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-cust-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingCustomerConfirmation($user): ?array
    {
        $pending = Cache::get('assist-cust-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
