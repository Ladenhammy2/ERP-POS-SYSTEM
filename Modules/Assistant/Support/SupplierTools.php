<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\Supplier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Suppliers — the assistant can work the whole Suppliers page: list/detail
 * reads, full supplier CRUD, and the Supplier Reports surface (summary,
 * top suppliers, payment analysis, per-supplier transactions and the
 * running-balance ledger/statement).
 *
 * Writes preview first with a one-time confirm_token, then replay the
 * REAL SupplierController — same validation, branch scoping, auto SUP-
 * code, usage-checked delete and audit trail.
 */
trait SupplierTools
{
    /** The controller's create/update field whitelist (update drops branch_id — immutable). */
    private const SUPPLIER_FIELDS = [
        'name', 'type', 'contact_person', 'email', 'phone', 'alt_phone', 'website',
        'tax_number', 'registration_number', 'address', 'city', 'state', 'postal_code',
        'country', 'opening_balance', 'bank_name', 'bank_account', 'lead_time_days',
        'payment_terms', 'notes', 'is_active', 'notification_opt_out',
    ];

    private const SUPPLIER_TOOLS = [
        'list_suppliers' => [
            'description' => 'List suppliers (the Suppliers page) — name, code, type, contact person, phone/email, city, lead time, active status, location. Filter by search (name/code/phone/email/contact), type individual|business, active status or location. Answers "show all suppliers", "which suppliers are inactive", "find ABACUS".',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Name, code, phone, email or contact person'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean', 'description' => 'true = active only, false = deactivated only'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code — shows its own plus company-level suppliers; "head office" = company-level only'],
                'page' => ['type' => 'integer'],
            ],
            'permission' => 'suppliers.view',
            'handler' => 't_list_suppliers',
        ],
        'get_supplier' => [
            'description' => 'Full detail of one supplier by name or SP-… code — EVERY form field: type, contact person, email/phones/website, tax & registration numbers, full address, opening balance, bank name/account, lead time, payment terms, notes, active/deactivated, notification opt-out, owning location — plus live procurement totals (purchase orders, spend, paid, outstanding, last PO date) and linked-record counts. Use for "tell me about supplier X", "what do we owe them".',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name or SP-… code'],
            ],
            'permission' => 'suppliers.view',
            'handler' => 't_get_supplier',
        ],
        'supplier_ledger' => [
            'description' => 'The supplier statement — chronological ledger entries (debit = received purchases, credit = payments/returns) with opening/closing balance, total debit/credit, PO count and amount, paid amount, advance balance and BALANCE DUE. Filter by date range and location. Answers "how much do we owe ABACUS", "show their statement", "what did we buy from them last quarter".',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name or SP-… code'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'suppliers.reports',
            'handler' => 't_supplier_ledger',
        ],
        'supplier_transactions' => [
            'description' => 'Everything that happened with one supplier: their purchase orders (number, date, status, payment status, totals, balance), payments made (number, date, method, amount, reference) and purchase returns — with rollup totals. Answers "show me ABACUS\'s orders", "what have we paid them", "any returns".',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name or SP-… code'],
            ],
            'permission' => 'suppliers.reports',
            'handler' => 't_supplier_transactions',
        ],
        'suppliers_report' => [
            'description' => 'Supplier analytics (the Supplier Reports page): totals — supplier count, active/business/individual, new this month, average lead time, total POs, procurement spend, paid and OUTSTANDING; the top suppliers by spend; and payment-behaviour analysis (average days-to-pay, last payment per supplier). Filter by date range, type, active status, location. Answers "total we owe all suppliers", "top suppliers", "who delivers fastest", "who do we pay slowest".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'suppliers.reports',
            'handler' => 't_suppliers_report',
        ],
        'suppliers_report_trend' => [
            'description' => 'The Supplier Report SPEND trend chart — received-basis spend per period (daily|weekly|monthly|yearly, defaults to the current full year, zero-filled periods) across the filtered supplier set. Answers "procurement spend by month", "spend per week for business suppliers".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters PO ORDER dates inside the aggregates'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'group_by' => ['type' => 'string', 'description' => 'daily | weekly | monthly (default) | yearly'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
            ],
            'permission' => 'suppliers.reports',
            'handler' => 't_suppliers_report_trend',
        ],
        'suppliers_report_breakdown' => [
            'description' => 'A Supplier Report breakdown tab — dimension: top_suppliers (full ranked table with POs/spend/paid/outstanding/last PO/lead time) | branch (supplier count, spend, outstanding per branch) | type (count, spend, outstanding, avg PO per individual/business) | payment_analysis (suppliers with outstanding — payment terms, last payment date, avg days to pay). Answers "suppliers per branch", "business vs individual spend", "who do we pay slowest", "which supplier has the longest lead time".',
            'parameters' => [
                'dimension' => ['type' => 'string', 'required' => true, 'description' => 'top_suppliers | branch | type | payment_analysis'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters PO ORDER dates inside the aggregates'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Name or SP-… code substring'],
            ],
            'permission' => 'suppliers.reports',
            'handler' => 't_suppliers_report_breakdown',
        ],
        'suppliers_report_details' => [
            'description' => 'The Supplier Report DETAILS grid — every supplier with their aggregated received-basis numbers: name, code, type, contact person, phone, branch, active flag, lead time, PO count, spend, paid, outstanding, last PO date. Searchable, sortable, paginated. Answers "list all suppliers with what we bought and owe".',
            'parameters' => [
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — filters PO ORDER dates inside the aggregates'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'active' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"'],
                'search' => ['type' => 'string', 'description' => 'Search across name/code/type/contact/phone/branch/active'],
                'sort' => ['type' => 'string', 'description' => 'name | type | contact_person | phone | branch | is_active | lead_time_days | total_pos | total_spend | total_outstanding | last_po_date'],
                'direction' => ['type' => 'string', 'description' => 'asc (default) | desc'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer'],
            ],
            'permission' => 'suppliers.reports',
            'handler' => 't_suppliers_report_details',
        ],
        'create_supplier' => [
            'description' => 'Create a supplier — the ENTIRE Suppliers-page form: name (required), type individual|business, contact_person, email, phone, alt_phone, website, tax_number, registration_number, address/city/state/postal_code/country, opening_balance, bank_name, bank_account, lead_time_days, payment_terms, notes, active (default true), notification_opt_out, location (branch or "head office" = company-level). The system assigns the SP-… code automatically. Preview → confirm_token → replays the real controller (validation, branch scoping, audit).',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'type' => ['type' => 'string', 'description' => 'individual | business (default business)'],
                'contact_person' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'phone' => ['type' => 'string'],
                'alt_phone' => ['type' => 'string'],
                'website' => ['type' => 'string'],
                'tax_number' => ['type' => 'string'],
                'registration_number' => ['type' => 'string'],
                'address' => ['type' => 'string'],
                'city' => ['type' => 'string'],
                'state' => ['type' => 'string'],
                'postal_code' => ['type' => 'string'],
                'country' => ['type' => 'string'],
                'opening_balance' => ['type' => 'number', 'description' => 'What you already owe them'],
                'bank_name' => ['type' => 'string'],
                'bank_account' => ['type' => 'string'],
                'lead_time_days' => ['type' => 'integer', 'description' => 'Typical delivery lead time'],
                'payment_terms' => ['type' => 'string', 'description' => 'e.g. "Net 30", "Cash on delivery"'],
                'notes' => ['type' => 'string'],
                'active' => ['type' => 'boolean', 'description' => 'Default true; false = deactivated (hidden from pickers)'],
                'notification_opt_out' => ['type' => 'boolean'],
                'location' => ['type' => 'string', 'description' => 'Branch name/code or "head office"; defaults to your working branch'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'suppliers.create',
            'handler' => 't_create_supplier',
        ],
        'update_supplier' => [
            'description' => 'Edit a supplier — merged fields (only what you name changes; everything else keeps its live value). Same field set as create EXCEPT the owning location is fixed at creation. "Deactivate" = active:false (hides from pickers, history intact — safer than delete). Preview shows exactly which fields change old→new → confirm_token → replays the real controller.',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name or SP-… code'],
                'name' => ['type' => 'string'],
                'type' => ['type' => 'string', 'description' => 'individual | business'],
                'contact_person' => ['type' => 'string'],
                'email' => ['type' => 'string'],
                'phone' => ['type' => 'string'],
                'alt_phone' => ['type' => 'string'],
                'website' => ['type' => 'string'],
                'tax_number' => ['type' => 'string'],
                'registration_number' => ['type' => 'string'],
                'address' => ['type' => 'string'],
                'city' => ['type' => 'string'],
                'state' => ['type' => 'string'],
                'postal_code' => ['type' => 'string'],
                'country' => ['type' => 'string'],
                'opening_balance' => ['type' => 'number'],
                'bank_name' => ['type' => 'string'],
                'bank_account' => ['type' => 'string'],
                'lead_time_days' => ['type' => 'integer'],
                'payment_terms' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'active' => ['type' => 'boolean', 'description' => 'false deactivates (hides from pickers), true reactivates'],
                'notification_opt_out' => ['type' => 'boolean'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'suppliers.edit',
            'handler' => 't_update_supplier',
        ],
        'delete_supplier' => [
            'description' => 'Delete a supplier — soft-deletes to the recycle bin. REFUSED while the supplier is referenced by purchase orders, goods received notes, expenses or products (the preview runs the same usage check and names what blocks it — deactivating via update_supplier is the safe alternative). Preview → confirm_token → replays the real controller.',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name or SP-… code'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'suppliers.delete',
            'handler' => 't_delete_supplier',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_list_suppliers(array $a): array
    {
        $params = ['page' => max(1, (int) ($a['page'] ?? 1)), 'per_page' => 25];
        foreach (['search' => 'search', 'type' => 'type'] as $k => $v) {
            if (! empty($a[$k])) {
                $params[$v] = $a[$k];
            }
        }
        if (isset($params['type']) && ! in_array($params['type'], ['individual', 'business'], true)) {
            return ['summary' => 'Supplier type is individual or business.'];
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierController::class)
            ->index(Request::create('/api/suppliers', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($s) => [
            'name' => $s['name'], 'code' => $s['code'], 'type' => $s['type'] ?? '—',
            'contact' => $s['contact_person'] ?? '—', 'phone' => $s['phone'] ?? '—',
            'email' => $s['email'] ?? '—', 'city' => $s['city'] ?? '—',
            'lead' => $s['lead_time_days'] !== null ? $s['lead_time_days'] . 'd' : '—',
            'status' => $s['is_active'] ? 'active' : 'inactive',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' supplier(s)' . ($rows->isEmpty() ? '.' : " — page {$page['current_page']} of {$page['last_page']}."),
            'table' => self::tbl(
                [$this->col('name', 'Name'), $this->col('code', 'Code'), $this->col('type', 'Type'),
                    $this->col('contact', 'Contact'), $this->col('phone', 'Phone'), $this->col('email', 'Email'),
                    $this->col('city', 'City'), $this->col('lead', 'Lead Time'), $this->col('status', 'Status')],
                $rows->all()
            ),
        ];
    }

    private function t_get_supplier(array $a): array
    {
        $supplier = $this->resolveSupplierOrError($a);
        if (is_array($supplier)) {
            return $supplier;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierController::class)
            ->show($supplier));
        if (is_array($res)) {
            return $res;
        }
        $s = $res->getData(true)['data'];

        // Live procurement totals + linked counts — the "rich data" the page shows.
        $pos = DB::table('purchase_orders')->where('supplier_id', $supplier->id)->whereNull('deleted_at');
        $linked = [
            'purchase_orders' => (clone $pos)->count(),
            'goods_received_notes' => DB::table('goods_received_notes')->where('supplier_id', $supplier->id)->whereNull('deleted_at')->count(),
            'expenses' => DB::table('expenses')->where('supplier_id', $supplier->id)->whereNull('deleted_at')->count(),
            'products' => DB::table('products')->where('supplier_id', $supplier->id)->whereNull('deleted_at')->count(),
        ];
        $totals = (clone $pos)->selectRaw('COALESCE(SUM(grand_total),0) as spend, COALESCE(SUM(total_paid),0) as paid, COALESCE(SUM(balance_due),0) as outstanding, MAX(order_date) as last_po')->first();

        $fieldRows = collect([
            ['field' => 'Code', 'value' => $s['code']], ['field' => 'Type', 'value' => $s['type'] ?? '—'],
            ['field' => 'Contact person', 'value' => $s['contact_person'] ?? '—'],
            ['field' => 'Email', 'value' => $s['email'] ?? '—'], ['field' => 'Phone', 'value' => $s['phone'] ?? '—'],
            ['field' => 'Alt phone', 'value' => $s['alt_phone'] ?? '—'], ['field' => 'Website', 'value' => $s['website'] ?? '—'],
            ['field' => 'Tax number', 'value' => $s['tax_number'] ?? '—'],
            ['field' => 'Registration #', 'value' => $s['registration_number'] ?? '—'],
            ['field' => 'Address', 'value' => collect([$s['address'] ?? null, $s['city'] ?? null, $s['state'] ?? null, $s['postal_code'] ?? null, $s['country'] ?? null])->filter()->implode(', ') ?: '—'],
            ['field' => 'Opening balance', 'value' => number_format((float) ($s['opening_balance'] ?? 0), 2)],
            ['field' => 'Bank', 'value' => collect([$s['bank_name'] ?? null, $s['bank_account'] ?? null])->filter()->implode(' — ') ?: '—'],
            ['field' => 'Lead time', 'value' => $s['lead_time_days'] !== null ? $s['lead_time_days'] . ' days' : '—'],
            ['field' => 'Payment terms', 'value' => $s['payment_terms'] ?? '—'],
            ['field' => 'Location', 'value' => $s['branch_id'] ? (\App\Models\Branch::find($s['branch_id'])?->name ?? "branch #{$s['branch_id']}") : 'Head Office (company-level)'],
            ['field' => 'Status', 'value' => $s['is_active'] ? 'active' : 'deactivated'],
            ['field' => 'Notifications', 'value' => ! empty($s['notification_opt_out']) ? 'opted out' : 'subscribed'],
            ['field' => 'Notes', 'value' => $s['notes'] ?? '—'],
        ]);

        return [
            'summary' => "{$s['name']} [{$s['code']}] — " . ($s['is_active'] ? 'active' : 'deactivated')
                . " {$s['type']} supplier. {$linked['purchase_orders']} purchase order(s): "
                . number_format((float) $totals->spend, 2) . ' spent, ' . number_format((float) $totals->paid, 2)
                . ' paid, ' . number_format((float) $totals->outstanding, 2) . ' outstanding'
                . ($totals->last_po ? "; last order {$totals->last_po}" : '') . '.',
            'table' => self::tbl([$this->col('field', 'Field'), $this->col('value', 'Value')], $fieldRows->all()),
            'data' => [
                'id' => $s['id'], 'linked_records' => $linked,
                'procurement' => [
                    'purchase_orders' => $linked['purchase_orders'],
                    'total_spend' => (float) $totals->spend,
                    'total_paid' => (float) $totals->paid,
                    'outstanding' => (float) $totals->outstanding,
                    'last_po_date' => $totals->last_po,
                ],
            ],
        ];
    }

    private function t_supplier_ledger(array $a): array
    {
        $supplier = $this->resolveSupplierOrError($a);
        if (is_array($supplier)) {
            return $supplier;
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierReportController::class)
            ->ledger(Request::create("/api/supplier-reports/{$supplier->id}/ledger", 'GET', $params), $supplier));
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
            'summary' => "{$supplier->name} statement: opening " . number_format((float) $d['opening_balance'], 2)
                . ', purchases ' . number_format((float) $d['total_debit'], 2)
                . ', payments ' . number_format((float) $d['total_credit'], 2)
                . ' → CLOSING BALANCE ' . number_format((float) $d['closing_balance'], 2)
                . ' owed to them' . ((float) ($d['advance_balance'] ?? 0) > 0 ? ' (advance credit ' . number_format((float) $d['advance_balance'], 2) . ' held)' : '')
                . ' across ' . count($d['entries'] ?? []) . ' entr' . (count($d['entries'] ?? []) === 1 ? 'y' : 'ies') . '.',
            'table' => self::tbl(
                [$this->col('date', 'Date', 'date'), $this->col('ref', 'Reference'), $this->col('type', 'Type'),
                    $this->col('debit', 'Debit', 'currency'), $this->col('credit', 'Credit', 'currency'),
                    $this->col('balance', 'Balance', 'currency'), $this->col('status', 'Pay Status')],
                $entries->all()
            ),
            'data' => \Illuminate\Support\Arr::only($d, ['opening_balance', 'closing_balance', 'total_debit', 'total_credit', 'total_po_count', 'total_po_amount', 'total_paid_amount', 'advance_balance', 'balance_due']),
        ];
    }

    private function t_supplier_transactions(array $a): array
    {
        $supplier = $this->resolveSupplierOrError($a);
        if (is_array($supplier)) {
            return $supplier;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierReportController::class)
            ->transactions($supplier));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'];
        $t = $d['summary']['totals'] ?? [];

        $poRows = collect($d['purchase_orders'] ?? [])->take(15)->map(fn ($p) => [
            'po' => $p['po_number'], 'date' => $p['order_date'], 'status' => $this->posLabel($p['status']),
            'pay' => $this->posLabel($p['payment_status']), 'total' => (float) $p['grand_total'],
            'paid' => (float) $p['total_paid'], 'due' => (float) $p['balance_due'],
            'branch' => $p['branch'] ?? 'Head Office',
        ]);
        $payRows = collect($d['payments'] ?? [])->take(15)->map(fn ($p) => [
            'no' => $p['payment_no'], 'po' => $p['po_number'], 'date' => $p['payment_date'],
            'amount' => (float) $p['amount'], 'method' => $this->posLabel($p['payment_method']), 'ref' => $p['reference_no'] ?? '—',
        ]);

        return [
            'summary' => "{$supplier->name}: " . ($t['total_pos'] ?? 0) . ' purchase order(s) worth '
                . number_format((float) ($t['total_spend'] ?? 0), 2) . ', ' . ($t['total_payments'] ?? 0)
                . ' payment(s) totalling ' . number_format((float) ($t['total_payment_amount'] ?? 0), 2)
                . ', outstanding ' . number_format((float) ($t['total_outstanding'] ?? 0), 2)
                . (($t['total_returns'] ?? 0) ? ', ' . $t['total_returns'] . ' return(s) worth ' . number_format((float) $t['total_return_amount'], 2) : '')
                . '.',
            'table_orders' => self::tbl(
                [$this->col('po', 'PO'), $this->col('date', 'Date', 'date'), $this->col('status', 'Status'),
                    $this->col('pay', 'Payment'), $this->col('total', 'Total', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('due', 'Due', 'currency'), $this->col('branch', 'Location')],
                $poRows->all()
            ),
            'table_payments' => self::tbl(
                [$this->col('no', 'Payment #'), $this->col('po', 'For PO'), $this->col('date', 'Date', 'date'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('method', 'Method'), $this->col('ref', 'Reference')],
                $payRows->all()
            ),
        ];
    }

    private function t_suppliers_report(array $a): array
    {
        [$params, $err] = $this->supplierReportParams($a);
        if ($err) {
            return $err;
        }

        $ctrl = app(\App\Http\Controllers\POSbot\SupplierReportController::class);
        $summaryRes = $this->callSalesEndpoint(fn () => $ctrl->summary(Request::create('/api/supplier-reports/summary', 'GET', $params)));
        if (is_array($summaryRes)) {
            return $summaryRes;
        }
        $s = $summaryRes->getData(true)['data'];

        $out = [
            'summary' => "{$s['total_suppliers']} supplier(s) — {$s['active_suppliers']} active ({$s['business_suppliers']} business, {$s['individual_suppliers']} individual), {$s['new_suppliers_this_month']} new this month, avg lead time {$s['avg_lead_time_days']}d. "
                . "Procurement: {$s['total_pos']} PO(s), " . number_format($s['total_spend'], 2) . ' spend, '
                . number_format($s['total_paid'], 2) . ' paid, ' . number_format($s['total_outstanding'], 2) . ' OUTSTANDING'
                . ', avg PO ' . number_format($s['avg_po_value'], 2) . '.',
            'data' => $this->posTranslateDeep($s),
        ];

        $topRes = $this->callSalesEndpoint(fn () => $ctrl->topSuppliers(Request::create('/api/supplier-reports/top-suppliers', 'GET', $params)));
        if (! is_array($topRes)) {
            $top = collect($topRes->getData(true)['data'] ?? [])->take(10)->map(fn ($r) => [
                'supplier' => $r['name'] ?? $r['supplier_name'] ?? '—',
                'pos' => (int) ($r['total_pos'] ?? $r['po_count'] ?? 0),
                'spend' => (float) ($r['total_spend'] ?? $r['spend'] ?? 0),
                'outstanding' => (float) ($r['total_outstanding'] ?? $r['outstanding'] ?? 0),
            ])->all();
            if ($top) {
                $out['table_top'] = self::tbl(
                    [$this->col('supplier', 'Top Supplier'), $this->col('pos', 'POs', 'number'),
                        $this->col('spend', 'Spend', 'currency'), $this->col('outstanding', 'Outstanding', 'currency')],
                    $top
                );
            }
        }

        // Payment analysis is enrichment — a driver hiccup must not sink the report.
        try {
            $payRes = $this->callSalesEndpoint(fn () => $ctrl->paymentAnalysis(Request::create('/api/supplier-reports/payment-analysis', 'GET', $params)));
        } catch (\Throwable) {
            $payRes = [];
        }
        if (! is_array($payRes)) {
            $pay = collect($payRes->getData(true)['data'] ?? [])->take(10)->map(fn ($r) => [
                'supplier' => $r['name'] ?? $r['supplier_name'] ?? '—',
                'avg_days' => round((float) ($r['avg_days_to_pay'] ?? $r['avg_days'] ?? 0), 1),
                'last_payment' => $r['last_payment_date'] ?? '—',
                'outstanding' => (float) ($r['outstanding'] ?? $r['total_outstanding'] ?? 0),
            ])->all();
            if ($pay) {
                $out['table_payment_analysis'] = self::tbl(
                    [$this->col('supplier', 'Supplier'), $this->col('avg_days', 'Avg Days to Pay', 'number'),
                        $this->col('last_payment', 'Last Payment', 'date'), $this->col('outstanding', 'Outstanding', 'currency')],
                    $pay
                );
            }
        }

        // Charts — the pies and bars the page renders under the KPI cards.
        $chartRes = $this->callSalesEndpoint(fn () => $ctrl->charts(Request::create('/api/supplier-reports/charts', 'GET', $params)));
        if (! is_array($chartRes)) {
            $c = $chartRes->getData(true)['data'];
            foreach ([
                'type_distribution' => ['Supplier type', 'Suppliers'],
                'status_distribution' => ['Status', 'Suppliers'],
                'top_by_spend' => ['Top supplier by spend', 'Spend'],
                'top_by_outstanding' => ['Top supplier by outstanding', 'Outstanding'],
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

    private function t_suppliers_report_trend(array $a): array
    {
        [$params, $err] = $this->supplierReportParams($a);
        if ($err) {
            return $err;
        }
        $groupBy = mb_strtolower(trim((string) ($a['group_by'] ?? 'monthly')));
        if (! in_array($groupBy, ['daily', 'weekly', 'monthly', 'yearly'], true)) {
            return ['summary' => 'group_by is daily, weekly, monthly or yearly.'];
        }
        $params['group_by'] = $groupBy;

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierReportController::class)
            ->charts(Request::create('/api/supplier-reports/charts', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $trend = $res->getData(true)['data']['trend'] ?? [];
        $rows = collect($trend[0]['data'] ?? [])->map(fn ($p) => [
            'period' => $p['label'], 'spend' => (float) $p['value'],
        ])->all();
        return [
            'summary' => ucfirst($groupBy) . ' procurement-spend trend — ' . count($rows) . ' period(s), '
                . collect($rows)->filter(fn ($r) => $r['spend'] > 0)->count() . ' with received purchases.',
            'table' => self::tbl(
                [$this->col('period', 'Period'), $this->col('spend', 'Spend', 'currency')],
                $rows
            ),
            'data' => ['series' => $trend],
        ];
    }

    private function t_suppliers_report_breakdown(array $a): array
    {
        [$params, $err] = $this->supplierReportParams($a);
        if ($err) {
            return $err;
        }
        $dim = mb_strtolower(str_replace(['-', ' '], '_', trim((string) ($a['dimension'] ?? ''))));
        $map = [
            'top_suppliers' => ['top-suppliers', 'topSuppliers'],
            'top' => ['top-suppliers', 'topSuppliers'],
            'branch' => ['by-branch', 'byBranch'],
            'type' => ['by-type', 'byType'],
            'payment_analysis' => ['payment-analysis', 'paymentAnalysis'],
            'payments' => ['payment-analysis', 'paymentAnalysis'],
        ];
        if (! isset($map[$dim])) {
            return ['summary' => 'Breakdown dimension is one of: top_suppliers, branch, type, payment_analysis.'];
        }
        [$path, $method] = $map[$dim];
        if ($dim === 'top') {
            $dim = 'top_suppliers';
        }
        if ($dim === 'payments') {
            $dim = 'payment_analysis';
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierReportController::class)
            ->{$method}(Request::create("/api/supplier-reports/{$path}", 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);

        [$cols, $tableRows] = match ($dim) {
            'top_suppliers' => [
                [$this->col('name', 'Supplier'), $this->col('code', 'Code'), $this->col('type', 'Type'),
                    $this->col('pos', 'POs', 'number'), $this->col('spend', 'Spend', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('outstanding', 'Outstanding', 'currency'),
                    $this->col('last', 'Last PO', 'date'), $this->col('lead', 'Lead days', 'number')],
                $rows->map(fn ($r) => ['name' => $r['supplier_name'], 'code' => $r['supplier_code'], 'type' => $this->posLabel($r['type']),
                    'pos' => $r['total_pos'], 'spend' => $r['total_spend'], 'paid' => $r['total_paid'],
                    'outstanding' => $r['total_outstanding'], 'last' => $r['last_po_date'],
                    'lead' => $r['lead_time_days']])->all(),
            ],
            'branch' => [
                [$this->col('name', 'Branch'), $this->col('count', 'Suppliers', 'number'),
                    $this->col('spend', 'Spend', 'currency'), $this->col('outstanding', 'Outstanding', 'currency')],
                $rows->map(fn ($r) => ['name' => $r['branch_name'], 'count' => $r['supplier_count'],
                    'spend' => $r['total_spend'], 'outstanding' => $r['total_outstanding']])->all(),
            ],
            'type' => [
                [$this->col('type', 'Type'), $this->col('count', 'Suppliers', 'number'),
                    $this->col('spend', 'Spend', 'currency'), $this->col('outstanding', 'Outstanding', 'currency'),
                    $this->col('avg', 'Avg PO', 'currency')],
                $rows->map(fn ($r) => ['type' => $r['type_label'], 'count' => $r['supplier_count'],
                    'spend' => $r['total_spend'], 'outstanding' => $r['total_outstanding'],
                    'avg' => $r['avg_po_value']])->all(),
            ],
            'payment_analysis' => [
                [$this->col('name', 'Supplier'), $this->col('opening', 'Opening Bal', 'currency'),
                    $this->col('outstanding', 'Outstanding', 'currency'), $this->col('paid', 'Paid', 'currency'),
                    $this->col('terms', 'Payment Terms'), $this->col('last', 'Last Payment', 'date'),
                    $this->col('avgdays', 'Avg Days to Pay', 'number')],
                $rows->map(fn ($r) => ['name' => $r['supplier_name'], 'opening' => (float) $r['opening_balance'],
                    'outstanding' => (float) $r['total_outstanding'], 'paid' => (float) $r['total_paid'],
                    'terms' => $r['payment_terms'], 'last' => $r['last_payment_date'],
                    'avgdays' => $r['avg_payment_days']])->all(),
            ],
        };

        return [
            'summary' => ucfirst(str_replace('_', ' ', $dim)) . ' breakdown — ' . count($tableRows) . ' row(s).',
            'table' => self::tbl($cols, $tableRows),
            'data' => $rows->all(),
        ];
    }

    private function t_suppliers_report_details(array $a): array
    {
        [$params, $err] = $this->supplierReportParams($a);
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

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierReportController::class)
            ->details(Request::create('/api/supplier-reports/details', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $page = $res->getData(true);
        $rows = collect($page['data'] ?? [])->map(fn ($s) => [
            'name' => $s['name'], 'code' => $s['code'] ?? '—', 'type' => $s['type'],
            'contact' => $s['contact_person'] ?? '—', 'phone' => $s['phone'] ?? '—',
            'branch' => $s['branch']['name'] ?? 'Company',
            'active' => ! empty($s['is_active']) ? 'yes' : 'no',
            'lead' => (int) $s['lead_time_days'], 'pos' => (int) $s['total_pos'],
            'spend' => (float) $s['total_spend'], 'paid' => (float) $s['total_paid'],
            'outstanding' => (float) $s['total_outstanding'], 'last' => $s['last_po_date'] ?? '—',
        ]);
        return [
            'summary' => ($page['total'] ?? 0) . ' supplier(s) — page ' . ($page['current_page'] ?? 1) . ' of ' . ($page['last_page'] ?? 1) . '.',
            'table' => self::tbl(
                [$this->col('name', 'Supplier'), $this->col('code', 'Code'), $this->col('type', 'Type'),
                    $this->col('contact', 'Contact'), $this->col('phone', 'Phone'), $this->col('branch', 'Branch'),
                    $this->col('active', 'Active'), $this->col('lead', 'Lead days', 'number'),
                    $this->col('pos', 'POs', 'number'), $this->col('spend', 'Spend', 'currency'),
                    $this->col('paid', 'Paid', 'currency'), $this->col('outstanding', 'Outstanding', 'currency'),
                    $this->col('last', 'Last PO', 'date')],
                $rows->all()
            ),
        ];
    }

    /** Map friendly report args → the controller's filter params (identical across every endpoint). */
    private function supplierReportParams(array $a): array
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
                return [null, ['summary' => 'Supplier type is business or individual.']];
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

    private function t_create_supplier(array $a, $user): array
    {
        [$payload, $err] = $this->buildSupplierPayload($a, null);
        if ($err) {
            return ['summary' => $err];
        }

        $scope = 'supp-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_supplier', $scope, $user)) {
            return [
                'summary' => 'PREVIEW ONLY — nothing saved yet: create supplier "' . $payload['name'] . '"'
                    . (! empty($payload['type']) ? " ({$payload['type']})" : '')
                    . ' at ' . $this->locationName((int) ($payload['branch_id'] ?? 0))
                    . (! empty($payload['opening_balance']) ? ' with opening balance ' . number_format((float) $payload['opening_balance'], 2) : '')
                    . '. The system assigns the SP-… code. Show this, ask the user to confirm, then call again with confirm_token.',
                'table' => self::tbl([$this->col('field', 'Field'), $this->col('value', 'Value')],
                    collect($payload)->except(['branch_id'])->map(fn ($v, $k) => ['field' => $k, 'value' => is_bool($v) ? ($v ? 'yes' : 'no') : (string) ($v ?? '—')])->values()->all()),
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->supPending($user, 'create_supplier', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierController::class)
            ->store(Request::create('/api/suppliers', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $s = $res->getData(true)['data'];
        return [
            'summary' => "Created supplier {$s['name']} [{$s['code']}]" . (! ($s['is_active'] ?? true) ? ' (deactivated)' : '')
                . ' — it\'s available to purchase orders and expenses now.',
            'data' => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name']],
        ];
    }

    private function t_update_supplier(array $a, $user): array
    {
        $supplier = $this->resolveSupplierOrError($a);
        if (is_array($supplier)) {
            return $supplier;
        }
        [$payload, $err] = $this->buildSupplierPayload($a, $supplier);
        if ($err) {
            return ['summary' => $err];
        }

        $changes = collect($payload)->filter(fn ($v, $k) => (string) ($supplier->{$k === 'is_active' ? 'is_active' : $k} ?? '') !== (string) ($v ?? ''))->keys()->all();
        $scope = "supp-update:{$supplier->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_supplier', $scope, $user)) {
            $changeRows = collect($payload)->map(fn ($v, $k) => [
                'field' => $k,
                'from' => is_bool($supplier->{$k}) ? ($supplier->{$k} ? 'yes' : 'no') : (string) ($supplier->{$k} ?? '—'),
                'to' => is_bool($v) ? ($v ? 'yes' : 'no') : (string) ($v ?? '—'),
            ])->filter(fn ($r) => $r['from'] !== $r['to'])->values();
            return [
                'summary' => $changeRows->isEmpty()
                    ? "PREVIEW — nothing to change: every field already holds the value you gave for {$supplier->name}."
                    : "PREVIEW ONLY — nothing saved yet: edit {$supplier->name} [{$supplier->code}] — {$changeRows->count()} field(s) change below. The owning location is fixed at creation and can't move. Show this, ask the user to confirm, then call again with confirm_token.",
                'table' => self::tbl([$this->col('field', 'Field'), $this->col('from', 'Now'), $this->col('to', 'Will become')], $changeRows->all()),
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->supPending($user, 'update_supplier', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierController::class)
            ->update(Request::create("/api/suppliers/{$supplier->id}", 'PUT', $payload), $supplier->fresh()));
        if (is_array($res)) {
            return $res;
        }
        $s = $res->getData(true)['data'];
        return [
            'summary' => "Updated {$s['name']} [{$s['code']}]" . (! $s['is_active'] ? ' — now deactivated (hidden from pickers)' : '') . '.',
            'data' => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name'], 'is_active' => (bool) $s['is_active']],
        ];
    }

    private function t_delete_supplier(array $a, $user): array
    {
        $supplier = $this->resolveSupplierOrError($a);
        if (is_array($supplier)) {
            return $supplier;
        }

        // The controller's usage check — surface it BEFORE issuing a token.
        $usage = collect([
            'purchase orders' => DB::table('purchase_orders')->where('supplier_id', $supplier->id)->exists(),
            'goods received notes' => DB::table('goods_received_notes')->where('supplier_id', $supplier->id)->exists(),
            'expenses' => DB::table('expenses')->where('supplier_id', $supplier->id)->exists(),
            'products' => DB::table('products')->where('supplier_id', $supplier->id)->exists(),
        ])->filter()->keys();
        if ($usage->isNotEmpty()) {
            return ['summary' => "{$supplier->name} can't be deleted — it's referenced by {$usage->implode(', ')} (including trashed records, which would resurrect the link). Deactivate it instead: update_supplier with active=false removes it from pickers while keeping history."];
        }

        $scope = "supp-delete:{$supplier->id}";
        if (! self::confirmTokenValid($a, 'delete_supplier', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: delete supplier {$supplier->name} [{$supplier->code}] — it moves to the recycle bin (restorable). Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->supPending($user, 'delete_supplier', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SupplierController::class)
            ->destroy($supplier->fresh()));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Deleted {$supplier->name} [{$supplier->code}] — moved to the recycle bin."];
    }

    // =====================================================================
    // Payload & resolvers
    // =====================================================================

    /**
     * Friendly args → the controller's exact field set. Update merges:
     * absent keys keep live values (name is required by the endpoint, so the
     * existing one is always resent). Returns [payload, ?error].
     */
    private function buildSupplierPayload(array $a, ?Supplier $existing): array
    {
        // Create sends only the keys given — omitted columns take the DB
        // defaults (type=business, opening_balance=0, is_active=1) exactly
        // like the page's untouched fields. Update resends existing values
        // for every field, overriding only what was named.
        $out = $existing
            ? collect(self::SUPPLIER_FIELDS)->mapWithKeys(fn ($f) => [$f => $existing->{$f}])->all()
            : [];

        foreach (self::SUPPLIER_FIELDS as $field) {
            $key = $field === 'is_active' ? 'active' : $field;
            if (array_key_exists($key, $a)) {
                $out[$field] = $a[$key];
            }
        }

        if (trim((string) ($out['name'] ?? '')) === '') {
            return [null, 'The supplier needs a name.'];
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
        if (isset($a['lead_time_days']) && $a['lead_time_days'] !== null && $a['lead_time_days'] !== '') {
            $out['lead_time_days'] = max(0, (int) $a['lead_time_days']);
        }
        if (isset($a['opening_balance']) && $a['opening_balance'] !== null && $a['opening_balance'] !== '') {
            $out['opening_balance'] = (float) $a['opening_balance'];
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
     * Any-status supplier resolver (branch-scoped like the purchase path):
     * reads, edits, ledgers and deletes must all find DEACTIVATED suppliers —
     * only the ordering flow needs active-only matching.
     */
    private function resolveSupplierAny(string $ref): Supplier|\Illuminate\Support\Collection|null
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
        $exact = Supplier::query()
            ->where(fn ($w) => $w->whereRaw('LOWER(code) = ?', [mb_strtolower($ref)])
                ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($ref)]))
            ->where($scoped)->first();
        if ($exact) {
            return $exact;
        }
        if (ctype_digit($ref) && ($byId = Supplier::where('id', (int) $ref)->where($scoped)->first())) {
            return $byId;
        }
        $like = Supplier::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))
            ->where($scoped)->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveSupplierOrError(array $a): Supplier|array
    {
        $ref = trim((string) ($a['supplier'] ?? $a['name'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Which supplier? Give me a name or SP-… code (list_suppliers shows them).'];
        }
        $found = $this->resolveSupplierAny($ref);
        if ($found instanceof Supplier) {
            return $found;
        }
        if ($found instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several suppliers match '{$ref}': " . $found->map(fn ($s) => "{$s->name} [{$s->code}]" . ($s->is_active ? '' : ' (deactivated)'))->implode(', ') . ' — which one?'];
        }
        return ['summary' => "No supplier matching '{$ref}' — list_suppliers shows the real names and SP-… codes."];
    }

    /** Cache a pending write so the token survives tool-budget trimming on "yes". */
    private function supPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-supp-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingSupplierConfirmation($user): ?array
    {
        $pending = Cache::get('assist-supp-pending:' . $user->id . ':' . (int) session('current_company_id'));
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
