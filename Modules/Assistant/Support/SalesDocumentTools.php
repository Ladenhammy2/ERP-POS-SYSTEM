<?php

namespace Modules\Assistant\Support;

use App\Models\Branch;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Proforma;
use App\Models\POSbot\Product;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Sale;
use App\Models\POSbot\TaxRate;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Sales-document tools — quotations, proformas and every conversion the
 * Sales pages offer:
 *
 *   quotation ──convert──▶ sale (COMPLETED)      sale ──make-draft──▶ DRAFT
 *   proforma  ──convert──▶ sale (COMPLETED)      sale ──convert──▶ quotation
 *   draft     ──complete──▶ sale (COMPLETED)     sale ──convert──▶ proforma
 *
 * Reads replay the real index/show endpoints. Every write is preview →
 * explicit confirm → the SAME request replayed through the real
 * QuotationController / ProformaController / SaleController, so tenant
 * validation, branch scoping, PricingPolicy floors, tax fallback, stock
 * reversal, journal voiding, notifications, idempotency and audit behave
 * identically to the UI buttons. A conversion that moves stock (complete,
 * doc→sale, sale→draft/doc) always shows what it will do before asking.
 */
trait SalesDocumentTools
{
    private const SALES_DOC_TOOLS = [
        // ---- Reads ------------------------------------------------------
        'list_quotations' => [
            'description' => 'List quotations with filters — status, customer, number/customer search, quote-date range, branch. Returns quote number, customer, branch, dates, status and grand total. Requires quotations.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'draft | sent | accepted | converted — comma-separate several'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code fragment'],
                'search' => ['type' => 'string', 'description' => 'Quote number or customer name/code/phone fragment'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — quotes on/after'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — quotes on/before'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'quotations.view',
            'handler' => 't_list_quotations',
        ],
        'get_quotation' => [
            'description' => 'Full detail of ONE quotation by quote number (e.g. QUO-2026-0004): header, customer, branch, every line with qty/price/discount/tax, invoice discount, order tax, totals, status and the sale it converted to (if any). Requires quotations.view.',
            'parameters' => [
                'quote' => ['type' => 'string', 'required' => true, 'description' => 'Quote number, e.g. "QUO-2026-0004" (a unique fragment works)'],
            ],
            'permission' => 'quotations.view',
            'handler' => 't_get_quotation',
        ],
        'list_proformas' => [
            'description' => 'List proforma invoices with filters — status, customer, number/customer search, date range, branch. Returns proforma number, customer, branch, dates, status and grand total. Requires proforma.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'draft | sent | accepted | rejected | converted'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code fragment'],
                'search' => ['type' => 'string', 'description' => 'Proforma number or customer name/code/phone fragment'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'proforma.view',
            'handler' => 't_list_proformas',
        ],
        'get_proforma' => [
            'description' => 'Full detail of ONE proforma invoice by number (e.g. PRO-2026-0002): header, customer, branch, lines, discounts, order tax, totals, status and the sale it converted to. Requires proforma.view.',
            'parameters' => [
                'proforma' => ['type' => 'string', 'required' => true, 'description' => 'Proforma number, e.g. "PRO-2026-0002"'],
            ],
            'permission' => 'proforma.view',
            'handler' => 't_get_proforma',
        ],
        'list_sales' => [
            'description' => 'List sales (including drafts) with filters — status, customer, invoice/draft-number search, sale-date range, branch. Returns invoice number, customer, branch, dates, status, payment status and grand total. Requires sales.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'draft | completed | converted | cancelled | partially returned'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code fragment'],
                'search' => ['type' => 'string', 'description' => 'Invoice/draft number or customer fragment'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'sales.view',
            'handler' => 't_list_sales',
        ],
        'get_sale' => [
            'description' => 'Full detail of ONE sale or draft by invoice/draft number (e.g. INV-2026-0012 or DRF-…): header, customer, branch, lines, discounts, order tax, shipping, totals, payments and status. Requires sales.view.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice or draft number (a unique fragment works)'],
            ],
            'permission' => 'sales.view',
            'handler' => 't_get_sale',
        ],

        // ---- Quotations --------------------------------------------------
        'create_quotation' => [
            'description' => 'Create a quotation — the same fields as the New Quotation form. items are required; each line needs a product (name/SKU) and quantity, optional unit_price (defaults to the product\'s selling price — or wholesale price when price_type=wholesale), per-line discount none|fixed|percentage and per-line tax by rate name. Optional: customer (walk-in when omitted), sales_person, quote_date (default today), valid_until (default +30 days), status draft (default) or sent, branch, invoice-level discount, order_tax_rate percent, notes. First call previews the fully-computed quote and issues a one-time confirm_token — show the preview and wait for explicit confirmation, then call again with the SAME arguments plus confirm_token. A quotation never moves stock; convert_quotation_to_sale does that later. Requires quotations.create.',
            'parameters' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true, 'description' => 'Lines like [{"product":"PRD-0001","quantity":5,"unit_price":12.5,"discount_type":"percentage","discount_value":5,"tax":"VAT 16%"}] — product = name or SKU; unit_price optional (defaults to selling price)'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code fragment — omit for walk-in'],
                'sales_person' => ['type' => 'string', 'description' => 'Staff user name fragment'],
                'quote_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'valid_until' => ['type' => 'string', 'description' => 'Y-m-d the quote expires, default quote_date + 30 days'],
                'status' => ['type' => 'string', 'description' => 'draft (default) | sent'],
                'price_type' => ['type' => 'string', 'description' => 'retail (default) | wholesale — only sets the default unit_price'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code — omit for the session working location; "head office"/"company" = company-level'],
                'invoice_discount_type' => ['type' => 'string', 'description' => 'none | fixed | percentage'],
                'invoice_discount_value' => ['type' => 'number', 'description' => 'Amount (fixed) or percent'],
                'order_tax_rate' => ['type' => 'number', 'description' => 'Order-level tax percent, 0–100'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the quote is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'quotations.create',
            'handler' => 't_create_quotation',
        ],
        'update_quotation' => [
            'description' => 'Edit a draft or sent quotation — any field of the create form. Only fields you pass change; EVERYTHING else is preserved. IMPORTANT: "items" REPLACES the whole line set — include every line that should remain (get_quotation first if unsure). Accepted or converted quotes cannot be edited. First call previews the diff and issues a confirm_token; wait for explicit user confirmation. Requires quotations.edit.',
            'parameters' => [
                'quote' => ['type' => 'string', 'required' => true, 'description' => 'Quote number'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'REPLACES all lines — same shape as create_quotation items'],
                'customer' => ['type' => 'string', 'description' => 'New customer name/code — "walk-in" clears it'],
                'sales_person' => ['type' => 'string', 'description' => 'Staff user name — "none" clears'],
                'quote_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'valid_until' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'draft | sent'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code — "head office"/"company" = company-level'],
                'invoice_discount_type' => ['type' => 'string'],
                'invoice_discount_value' => ['type' => 'number'],
                'order_tax_rate' => ['type' => 'number', 'description' => '0 clears the order tax'],
                'notes' => ['type' => 'string', 'description' => '"clear" removes the note'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'quotations.edit',
            'handler' => 't_update_quotation',
        ],
        'delete_quotation' => [
            'description' => 'Move a quotation to the recycle bin — e.g. "delete QUO-2026-0004". Refused once converted to a sale (the history must stay). Audited; the row stays in the trash. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires quotations.delete.',
            'parameters' => [
                'quote' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'quotations.delete',
            'handler' => 't_delete_quotation',
        ],
        'send_quotation' => [
            'description' => 'Mark a draft quotation as sent — the same as pressing Send on the quote (fires the quotation_sent notification). Does NOT convert it — use convert_quotation_to_sale for that. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires quotations.edit.',
            'parameters' => [
                'quote' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'quotations.edit',
            'handler' => 't_quotation_status',
        ],
        'convert_quotation_to_sale' => [
            'description' => 'Convert a quotation into a completed sale — mints the real invoice number, deducts stock and posts the sales journals, marks the quote as converted. Works on draft, sent or accepted quotes. Show the preview first and wait for explicit user confirmation — this moves stock. An invoice number in the response is the proof of conversion. Requires quotations.edit.',
            'parameters' => [
                'quote' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'quotations.edit',
            'handler' => 't_convert_quotation',
        ],

        // ---- Proformas ---------------------------------------------------
        'create_proforma' => [
            'description' => 'Create a proforma invoice — the same fields as the New Proforma form. items required; each line needs product (name/SKU) + quantity, optional unit_price (defaults to selling price, or wholesale when price_type=wholesale), line discount and line tax. Optional: customer, sales_person, proforma_date (default today), valid_until, status draft (default) or sent, branch, payment_terms, expected_ship_date, invoice-level discount, order_tax_rate percent, notes. First call previews and issues a confirm_token — wait for explicit user confirmation. A proforma never moves stock. Requires proforma.create.',
            'parameters' => [
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true, 'description' => 'Lines like [{"product":"PRD-0001","quantity":5,"unit_price":12.5,"discount_type":"none","discount_value":0,"tax":"VAT 16%"}]'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code fragment — omit for walk-in'],
                'sales_person' => ['type' => 'string'],
                'proforma_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'valid_until' => ['type' => 'string', 'description' => 'Y-m-d'],
                'status' => ['type' => 'string', 'description' => 'draft (default) | sent'],
                'price_type' => ['type' => 'string', 'description' => 'retail (default) | wholesale — default unit_price only'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code — "head office"/"company" = company-level'],
                'payment_terms' => ['type' => 'string'],
                'expected_ship_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'invoice_discount_type' => ['type' => 'string', 'description' => 'none | fixed | percentage'],
                'invoice_discount_value' => ['type' => 'number'],
                'order_tax_rate' => ['type' => 'number', 'description' => 'Percent 0–100'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'proforma.create',
            'handler' => 't_create_proforma',
        ],
        'update_proforma' => [
            'description' => 'Edit a draft or sent proforma — any field of the create form. Only fields you pass change; "items" REPLACES the whole line set. Accepted, rejected or converted proformas cannot be edited. First call previews the diff and issues a confirm_token; wait for explicit user confirmation. Requires proforma.edit.',
            'parameters' => [
                'proforma' => ['type' => 'string', 'required' => true],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'REPLACES all lines'],
                'customer' => ['type' => 'string'],
                'sales_person' => ['type' => 'string'],
                'proforma_date' => ['type' => 'string'],
                'valid_until' => ['type' => 'string', 'description' => 'Y-m-d, "clear" removes'],
                'status' => ['type' => 'string', 'description' => 'draft | sent'],
                'branch' => ['type' => 'string'],
                'payment_terms' => ['type' => 'string', 'description' => '"clear" removes'],
                'expected_ship_date' => ['type' => 'string', 'description' => 'Y-m-d, "clear" removes'],
                'invoice_discount_type' => ['type' => 'string'],
                'invoice_discount_value' => ['type' => 'number'],
                'order_tax_rate' => ['type' => 'number', 'description' => '0 clears'],
                'notes' => ['type' => 'string', 'description' => '"clear" removes'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'proforma.edit',
            'handler' => 't_update_proforma',
        ],
        'delete_proforma' => [
            'description' => 'Move a proforma to the recycle bin. Refused once converted to a sale. Audited. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires proforma.delete.',
            'parameters' => [
                'proforma' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'proforma.delete',
            'handler' => 't_delete_proforma',
        ],
        'proforma_status' => [
            'description' => 'Move a proforma between statuses: sent (draft→sent), accepted (draft/sent→accepted), rejected (draft/sent/accepted→rejected). A proforma must be accepted or sent before convert_proforma_to_sale works. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires proforma.edit.',
            'parameters' => [
                'proforma' => ['type' => 'string', 'required' => true],
                'status' => ['type' => 'string', 'required' => true, 'description' => 'sent | accepted | rejected'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'proforma.edit',
            'handler' => 't_proforma_status',
        ],
        'convert_proforma_to_sale' => [
            'description' => 'Convert an accepted or sent proforma into a completed sale — mints the invoice number, deducts stock, posts the journals, marks the proforma as converted. If the proforma is still a draft use proforma_status (sent/accepted) first. Show the preview and wait for explicit user confirmation — this moves stock. Requires proforma.edit.',
            'parameters' => [
                'proforma' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'proforma.edit',
            'handler' => 't_convert_proforma',
        ],

        // ---- Sale-side conversions ----------------------------------------
        'update_sale' => [
            'description' => 'Edit a draft sale — any field of the draft form: customer, lines (REPLACES the whole set), sale/due dates, price_type retail|wholesale, notes, branch, invoice discount, order tax and the shipping block. Only draft sales edit this way — a completed sale must go through sale_to_draft first (that reverses its stock and payments honestly). First call previews the diff and issues a confirm_token; wait for explicit user confirmation. Requires sales.edit.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Draft number'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'REPLACES all lines — [{product, quantity, unit_price?, discount_type?, discount_value?, tax?}]'],
                'customer' => ['type' => 'string', 'description' => 'New customer — "walk-in" clears'],
                'sales_person' => ['type' => 'string'],
                'sale_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'due_date' => ['type' => 'string', 'description' => 'Y-m-d, "clear" removes'],
                'price_type' => ['type' => 'string', 'description' => 'retail | wholesale'],
                'branch' => ['type' => 'string'],
                'invoice_discount_type' => ['type' => 'string'],
                'invoice_discount_value' => ['type' => 'number'],
                'order_tax' => ['type' => 'string', 'description' => 'Tax rate name — "clear" removes'],
                'notes' => ['type' => 'string', 'description' => '"clear" removes'],
                'shipping_address' => ['type' => 'string'],
                'shipping_charges' => ['type' => 'number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.edit',
            'handler' => 't_update_sale',
        ],
        'complete_sale' => [
            'description' => 'Complete a draft sale — mints the real invoice number, deducts stock (FEFO) and posts the sales journals, exactly like pressing Complete on the Sales page. The preview checks stock availability and the credit gate first and refuses when lines are short or the customer is missing/inactive/over-limit. Show it and wait for explicit user confirmation — this moves stock. Requires sales.edit.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Draft number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.edit',
            'handler' => 't_complete_sale',
        ],
        'sale_to_draft' => [
            'description' => 'Revert a completed sale back to a draft — restores the sold stock to its batches, deletes the payments, voids the accounting journals and re-numbers the record as a draft. The invoice number is released for a fresh one on re-completion. Refused when the sale has recorded returns (cancel those first). Show the preview and wait for explicit user confirmation. Requires sales.edit_completed.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.edit_completed',
            'handler' => 't_sale_to_draft',
        ],
        'sale_to_quotation' => [
            'description' => 'Convert a completed sale into a new draft quotation with the same lines — stock is restored, payments deleted, journals voided, the sale is marked as converted and the quotation carries the items/totals verbatim. Refused when the sale has returns. Show the preview and wait for explicit user confirmation. Requires sales.edit.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.edit',
            'handler' => 't_sale_to_quotation',
        ],
        'sale_to_proforma' => [
            'description' => 'Convert a completed sale into a new draft proforma with the same lines — stock restored, payments deleted, journals voided, sale marked as converted, proforma carries items/totals verbatim. Refused when the sale has returns. Show the preview and wait for explicit user confirmation. Requires sales.edit.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.edit',
            'handler' => 't_sale_to_proforma',
        ],
        'list_sale_payments' => [
            'description' => 'List every payment recorded against a sale — payment number, date, method, amount, collector, account, reference — plus refunds and the balance summary (total, paid, due, payment_status). Answer any "what was paid on invoice X" question with this. Requires sales.payment.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
            ],
            'permission' => 'sales.payment',
            'handler' => 't_list_sale_payments',
        ],
        'record_sale_payment' => [
            'description' => 'Record a payment against a sale — "collect $481.45 cash on INV-2026-00001". Methods: cash, cash unlinked, bank transfer, cheque, mobile money, store credit. Defaults to today and the customer-facing collector. Non-cash amounts cannot exceed the balance due; cash overpayment is recorded as change. Cash needs an open register drawer unless the user holds sales.cash_without_register. PREVIEW ONLY until the user confirms — reply with the preview text. Requires sales.payment.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Amount collected (same currency as the sale)'],
                'payment_method' => ['type' => 'string', 'description' => 'Default cash. cash|cash unlinked|bank transfer|cheque|mobile money|store credit'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d — defaults to today'],
                'reference_no' => ['type' => 'string', 'description' => 'Cheque/transfer/receipt reference'],
                'notes' => ['type' => 'string'],
                'collected_by' => ['type' => 'string', 'description' => 'Staff name whose drawer took the money — only for users with sales.manage; defaults to the current user'],
                'payment_account' => ['type' => 'string', 'description' => 'Deposit-to account name/number (Accounting module) — optional'],
                'client_request_id' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.payment',
            'handler' => 't_record_sale_payment',
        ],
        'update_sale_payment' => [
            'description' => 'Edit an existing sale payment — amount, method, date, reference, notes, collector, deposit account. Only fields passed change. Store-credit and deposit-application payments cannot be edited (locked to their source). Amount may not push total paid above the balance. PREVIEW ONLY until the user confirms. Requires sales.payment.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number, e.g. PAY-2026-00001'],
                'amount' => ['type' => 'number'],
                'payment_method' => ['type' => 'string', 'description' => 'cash|cash unlinked|bank transfer|cheque|mobile money'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'reference_no' => ['type' => 'string'],
                'notes' => ['type' => 'string'],
                'collected_by' => ['type' => 'string'],
                'payment_account' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.payment',
            'handler' => 't_update_sale_payment',
        ],
        'delete_sale_payment' => [
            'description' => 'Delete a sale payment — the balance re-opens, payment_status recalculates, accounting journals are voided, store-credit payments restore the customer credit, and the row is audited. Deposit-application payments cannot be deleted here. PREVIEW ONLY until the user confirms. Requires sales.payment.',
            'parameters' => [
                'sale' => ['type' => 'string', 'required' => true, 'description' => 'Invoice number'],
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number, e.g. PAY-2026-00001'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'sales.payment',
            'handler' => 't_delete_sale_payment',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_list_quotations(array $a): array
    {
        return $this->docList(
            \App\Http\Controllers\POSbot\QuotationController::class,
            '/api/quotations', $a,
            fn ($r) => [
                'quote' => $r['quote_number'],
                'customer' => $r['customer']['name'] ?? 'Walk-in',
                'branch' => $r['branch']['name'] ?? 'Company-level',
                'date' => $r['quote_date'],
                'valid_until' => $r['valid_until'],
                'status' => $this->posLabel($r['status']),
                'total' => round((float) $r['grand_total'], 2),
            ],
            'quote'
        );
    }

    private function t_get_quotation(array $a): array
    {
        $q = $this->resolveQuotation(trim((string) ($a['quote'] ?? '')));
        if (! $q instanceof Quotation) {
            return $this->docResolutionMiss($q, 'quotation', $a['quote'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\QuotationController::class)->show($q));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return $this->docDetail($d, 'quote_number', 'quote_date', 'Quotation');
    }

    private function t_list_proformas(array $a): array
    {
        return $this->docList(
            \App\Http\Controllers\POSbot\ProformaController::class,
            '/api/proformas', $a,
            fn ($r) => [
                'proforma' => $r['proforma_number'],
                'customer' => $r['customer']['name'] ?? 'Walk-in',
                'branch' => $r['branch']['name'] ?? 'Company-level',
                'date' => $r['proforma_date'],
                'valid_until' => $r['valid_until'],
                'status' => $this->posLabel($r['status']),
                'total' => round((float) $r['grand_total'], 2),
            ],
            'proforma'
        );
    }

    private function t_get_proforma(array $a): array
    {
        $p = $this->resolveProforma(trim((string) ($a['proforma'] ?? '')));
        if (! $p instanceof Proforma) {
            return $this->docResolutionMiss($p, 'proforma', $a['proforma'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProformaController::class)->show($p));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return $this->docDetail($d, 'proforma_number', 'proforma_date', 'Proforma');
    }

    private function t_list_sales(array $a): array
    {
        $params = array_filter([
            'search' => $a['search'] ?? null,
            'status' => isset($a['status']) ? $this->posCodeList($a['status']) : null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomer((string) $a['customer']);
            if (! $c instanceof Customer) {
                return $this->docResolutionMiss($c, 'customer', $a['customer']);
            }
            $params['customer_id'] = $c->id;
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleController::class)
            ->index(Request::create('/api/sales', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = $body['data'] ?? [];
        return [
            'summary' => count($rows) . ' sale(s) found.',
            'table' => self::tbl(
                [$this->col('invoice', 'Invoice'), $this->col('customer', 'Customer'), $this->col('branch', 'Branch'),
                    $this->col('date', 'Date', 'date'), $this->col('status', 'Status'), $this->col('payment', 'Payment'), $this->col('total', 'Total', 'currency')],
                array_map(fn ($r) => [
                    'invoice' => $r['invoice_no'],
                    'customer' => $r['customer']['name'] ?? 'Walk-in',
                    'branch' => $r['branch']['name'] ?? 'Company-level',
                    'date' => $r['sale_date'],
                    'status' => $this->posLabel($r['status']),
                    'payment' => $this->posLabel($r['payment_status']),
                    'total' => round((float) $r['grand_total'], 2),
                ], $rows)
            ),
        ];
    }

    private function t_get_sale(array $a): array
    {
        $s = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $s instanceof Sale) {
            return $this->docResolutionMiss($s, 'sale', $a['sale'] ?? '');
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleController::class)->show(Request::create('', 'GET'), $s));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $items = array_map(fn ($i) => [
            'product' => ($i['product']['name'] ?? '?') . ' [' . ($i['product']['sku'] ?? '?') . ']',
            'qty' => (float) $i['quantity'],
            'price' => round((float) $i['unit_price'], 4),
            'discount' => round((float) ($i['discount_amount'] ?? 0), 2),
            'tax' => round((float) ($i['tax_amount'] ?? 0), 2),
            'total' => round((float) $i['line_total'], 2),
        ], $d['items'] ?? []);
        return [
            'summary' => "{$d['invoice_no']} — {$this->posLabel($d['status'])} ({$this->posLabel($d['payment_status'])}), customer "
                . ($d['customer']['name'] ?? 'Walk-in') . ", dated {$d['sale_date']}, grand total "
                . round((float) $d['grand_total'], 4) . ' ' . $this->currency() . ', paid '
                . round((float) $d['amount_paid'], 2) . ', balance ' . round((float) $d['balance_due'], 2) . '.',
            'data' => [
                'invoice_no' => $d['invoice_no'], 'status' => $this->posLabel($d['status']),
                'payment_status' => $this->posLabel($d['payment_status']), 'grand_total' => $d['grand_total'],
                'balance_due' => $d['balance_due'],
                'converted' => $d['status'] === 'CONVERTED',
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'),
                    $this->col('price', 'Price', 'currency'), $this->col('discount', 'Discount', 'currency'),
                    $this->col('tax', 'Tax', 'currency'), $this->col('total', 'Total', 'currency')],
                $items
            ),
        ];
    }

    // =====================================================================
    // Quotation / proforma creates
    // =====================================================================

    private function t_create_quotation(array $a, $user): array
    {
        return $this->createDoc('quotation', $a, $user);
    }

    private function t_create_proforma(array $a, $user): array
    {
        return $this->createDoc('proforma', $a, $user);
    }

    private function createDoc(string $kind, array $a, $user): array
    {
        $isQuote = $kind === 'quotation';
        $dateField = $isQuote ? 'quote_date' : 'proforma_date';

        $items = $a['items'] ?? [];
        if (! is_array($items) || $items === []) {
            return ['summary' => "Tell me the lines — e.g. items=[{\"product\":\"PRD-0001\",\"quantity\":5}]."];
        }
        $priceType = strtolower(trim((string) ($a['price_type'] ?? 'retail'))) === 'wholesale' ? 'wholesale' : 'retail';
        $resolved = $this->resolveDocLines($items, $priceType);
        if ($resolved['unresolved']) {
            return ['summary' => 'Could not resolve: ' . implode('; ', $resolved['unresolved']) . '. Nothing was created — re-check the names and try again.'];
        }
        $lines = $resolved['lines'];

        $customer = null;
        if (($ref = trim((string) ($a['customer'] ?? ''))) !== '') {
            $customer = $this->resolveCustomer($ref);
            if (! $customer instanceof Customer) {
                return $this->docResolutionMiss($customer, 'customer', $ref);
            }
        }
        $salesPerson = null;
        if (($ref = trim((string) ($a['sales_person'] ?? ''))) !== '') {
            $salesPerson = $this->resolveSalesPerson($ref);
            if (! $salesPerson instanceof User) {
                return $this->docResolutionMiss($salesPerson, 'staff user', $ref);
            }
        }
        $branch = $this->docBranch($a);
        if (is_array($branch)) {
            return $branch;
        }

        $status = strtoupper(trim((string) ($a['status'] ?? 'DRAFT')));
        $status = in_array($status, ['SENT', 'DRAFT'], true) ? $status : 'DRAFT';
        $invoiceDiscType = strtoupper(trim((string) ($a['invoice_discount_type'] ?? 'NONE')));
        $invoiceDiscType = in_array($invoiceDiscType, ['NONE', 'FIXED', 'PERCENTAGE'], true) ? $invoiceDiscType : 'NONE';
        $invoiceDiscValue = max(0.0, (float) ($a['invoice_discount_value'] ?? 0));
        if ($invoiceDiscValue > 0 && $invoiceDiscType === 'NONE') {
            $invoiceDiscType = 'FIXED';
        }
        $orderTaxRate = min(100.0, max(0.0, (float) ($a['order_tax_rate'] ?? 0)));
        $docDate = $a[$dateField] ?? now()->toDateString();
        $validUntil = $a['valid_until']
            ?? ($isQuote ? \Carbon\Carbon::parse($docDate)->addDays(30)->toDateString() : null);

        $tot = $this->docTotals($lines, $invoiceDiscType, $invoiceDiscValue, $orderTaxRate);

        // Deterministic idempotency — an identical retry replays, a recycled
        // caller id on different args can't false-replay.
        $reqHash = md5($user->id . '|' . $kind . '|' . json_encode($lines) . '|' . ($customer?->id ?? 0)
            . '|' . $docDate . '|' . $status . '|' . $branch . '|' . $invoiceDiscType . '|' . $invoiceDiscValue
            . '|' . $orderTaxRate . '|' . ($a['notes'] ?? ''));
        $payload = array_filter([
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-' . ($isQuote ? 'quo-' : 'pro-') . $reqHash,
            'customer_id' => $customer?->id,
            'sales_person_id' => $salesPerson?->id,
            $dateField => $docDate,
            'valid_until' => $validUntil,
            'status' => $status,
            'branch_id' => $branch,
            'invoice_discount_type' => $invoiceDiscType,
            'invoice_discount_value' => $invoiceDiscValue,
            'order_tax_rate' => $orderTaxRate,
            'notes' => $a['notes'] ?? null,
            'payment_terms' => $isQuote ? null : ($a['payment_terms'] ?? null),
            'expected_ship_date' => $isQuote ? null : ($a['expected_ship_date'] ?? null),
            'items' => $lines,
        ], fn ($v) => $v !== null);

        $scope = 'doc:' . $kind . ':' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        $label = $isQuote ? 'quotation' : 'proforma';
        if (! self::confirmTokenValid($a, $isQuote ? 'create_quotation' : 'create_proforma', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing has been created yet: {$this->posLabel($status)} {$label} for "
                    . ($customer?->name ?? 'Walk-in Customer') . ', ' . count($lines) . ' line(s), grand total '
                    . round($tot['grand_total'], 4) . ' ' . $this->currency()
                    . ", dated {$docDate}" . ($validUntil ? ", valid until {$validUntil}" : '')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'grand_total' => round($tot['grand_total'], 4),
                    'line_tax' => round($tot['tax_total'], 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, $isQuote ? 'create_quotation' : 'create_proforma', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'),
                        $this->col('price', 'Price', 'currency'), $this->col('discount', 'Discount', 'currency'),
                        $this->col('tax', 'Tax', 'currency'), $this->col('total', 'Total', 'currency')],
                    $tot['preview_lines']
                ),
            ];
        }

        $controller = $isQuote ? \App\Http\Controllers\POSbot\QuotationController::class : \App\Http\Controllers\POSbot\ProformaController::class;
        $res = $this->callSalesEndpoint(fn () => app($controller)->store(Request::create($isQuote ? '/api/quotations' : '/api/proformas', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $doc = $body['data'] ?? [];
        $number = $doc[$isQuote ? 'quote_number' : 'proforma_number'] ?? '?';
        $replayed = ! empty($body['replayed']);
        return [
            'summary' => ($replayed ? "Already existed — {$number} was created by an earlier identical request (no duplicate). " : '')
                . ucfirst($label) . " {$number} created ({$this->posLabel($status)}) for " . ($doc['customer']['name'] ?? 'Walk-in')
                . ', ' . count($doc['items'] ?? $lines) . ' line(s), grand total ' . round((float) ($doc['grand_total'] ?? $tot['grand_total']), 4) . ' ' . $this->currency()
                . '. Review it on the ' . ($isQuote ? 'Quotations' : 'Proformas') . ' page; convert it to a sale when the customer confirms.',
            'data' => [
                ($isQuote ? 'quote_number' : 'proforma_number') => $number,
                'status' => $this->posLabel($doc['status'] ?? $status),
                'grand_total' => $doc['grand_total'] ?? $tot['grand_total'],
                'replayed' => $replayed,
            ],
            'action' => ['type' => 'navigate', 'key' => $isQuote ? 'pos.quotations' : 'pos.proformas', 'label' => 'Open ' . ($isQuote ? 'Quotations' : 'Proformas')],
        ];
    }

    // =====================================================================
    // Quotation / proforma updates + deletes + status
    // =====================================================================

    private function t_update_quotation(array $a, $user): array
    {
        $doc = $this->resolveQuotation(trim((string) ($a['quote'] ?? '')));
        if (! $doc instanceof Quotation) {
            return $this->docResolutionMiss($doc, 'quotation', $a['quote'] ?? '');
        }
        return $this->updateDoc('quotation', $doc, $a, $user);
    }

    private function t_update_proforma(array $a, $user): array
    {
        $doc = $this->resolveProforma(trim((string) ($a['proforma'] ?? '')));
        if (! $doc instanceof Proforma) {
            return $this->docResolutionMiss($doc, 'proforma', $a['proforma'] ?? '');
        }
        return $this->updateDoc('proforma', $doc, $a, $user);
    }

    private function updateDoc(string $kind, $doc, array $a, $user): array
    {
        $isQuote = $kind === 'quotation';
        $dateField = $isQuote ? 'quote_date' : 'proforma_date';
        $number = $isQuote ? $doc->quote_number : $doc->proforma_number;

        if (! in_array($doc->status, ['DRAFT', 'SENT'], true)) {
            return ['summary' => "Cannot edit {$number} — it is {$this->posLabel($doc->status)}; only draft or sent " . ($isQuote ? 'quotations' : 'proformas') . ' can be edited.'];
        }
        $doc->loadMissing('items.product');

        // Merge scalar fields: only passed args change, everything else keeps
        // the stored value. "clear"/"walk-in"/"none" explicitly null fields.
        $customer = $doc->customer_id;
        if (array_key_exists('customer', $a)) {
            $ref = trim((string) $a['customer']);
            if (in_array(mb_strtolower($ref), ['', 'walk-in', 'walk in', 'none', 'clear'], true)) {
                $customer = null;
            } else {
                $c = $this->resolveCustomer($ref);
                if (! $c instanceof Customer) {
                    return $this->docResolutionMiss($c, 'customer', $ref);
                }
                $customer = $c->id;
            }
        }
        $salesPerson = $doc->sales_person_id;
        if (array_key_exists('sales_person', $a)) {
            $ref = trim((string) $a['sales_person']);
            if (in_array(mb_strtolower($ref), ['', 'none', 'clear'], true)) {
                $salesPerson = null;
            } else {
                $s = $this->resolveSalesPerson($ref);
                if (! $s instanceof User) {
                    return $this->docResolutionMiss($s, 'staff user', $ref);
                }
                $salesPerson = $s->id;
            }
        }
        $branch = $doc->branch_id;
        if (array_key_exists('branch', $a)) {
            $branch = $this->docBranch($a);
            if (is_array($branch)) {
                return $branch;
            }
        }

        // Lines: passed → re-resolve and REPLACE; omitted → keep verbatim.
        if (array_key_exists('items', $a) && is_array($a['items']) && $a['items'] !== []) {
            $resolved = $this->resolveDocLines($a['items'], 'retail');
            if ($resolved['unresolved']) {
                return ['summary' => 'Could not resolve: ' . implode('; ', $resolved['unresolved']) . '. Nothing was saved.'];
            }
            $items = $resolved['lines'];
        } else {
            $items = $doc->items->map(fn ($i) => array_filter([
                'product_id' => $i->product_id,
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'discount_type' => $i->discount_type ?: 'NONE',
                'discount_value' => (float) $i->discount_value,
                'tax_rate_id' => $i->tax_rate_id,
            ], fn ($v) => $v !== null))->values()->all();
        }

        $status = array_key_exists('status', $a)
            ? (in_array(strtoupper((string) $a['status']), ['DRAFT', 'SENT'], true) ? strtoupper((string) $a['status']) : $doc->status)
            : $doc->status;
        $invoiceDiscType = array_key_exists('invoice_discount_type', $a)
            ? (in_array(strtoupper((string) $a['invoice_discount_type']), ['NONE', 'FIXED', 'PERCENTAGE'], true) ? strtoupper((string) $a['invoice_discount_type']) : $doc->invoice_discount_type)
            : ($doc->invoice_discount_type ?: 'NONE');
        $invoiceDiscValue = array_key_exists('invoice_discount_value', $a) ? max(0.0, (float) $a['invoice_discount_value']) : (float) $doc->invoice_discount_value;
        $orderTaxRate = array_key_exists('order_tax_rate', $a) ? min(100.0, max(0.0, (float) $a['order_tax_rate'])) : (float) $doc->order_tax_rate;
        $docDate = $a[$dateField] ?? $doc->{$dateField};
        $validUntil = $doc->valid_until;
        if (array_key_exists('valid_until', $a)) {
            $v = trim((string) $a['valid_until']);
            $validUntil = in_array(mb_strtolower($v), ['', 'clear', 'none'], true) ? null : $v;
        }
        $notes = $doc->notes;
        if (array_key_exists('notes', $a)) {
            $notes = in_array(mb_strtolower((string) $a['notes']), ['clear', 'none', 'remove'], true) ? null : (string) $a['notes'];
        }

        $payload = array_filter([
            'customer_id' => $customer,
            'sales_person_id' => $salesPerson,
            $dateField => $docDate,
            'valid_until' => $validUntil,
            'status' => $status,
            'branch_id' => $branch,
            'invoice_discount_type' => $invoiceDiscType,
            'invoice_discount_value' => $invoiceDiscValue,
            'order_tax_rate' => $orderTaxRate,
            'notes' => $notes,
            'items' => $items,
        ], fn ($v) => $v !== null);
        if (! $isQuote) {
            $payload['payment_terms'] = array_key_exists('payment_terms', $a)
                ? (in_array(mb_strtolower((string) $a['payment_terms']), ['clear', 'none'], true) ? null : (string) $a['payment_terms'])
                : $doc->payment_terms;
            $payload['expected_ship_date'] = array_key_exists('expected_ship_date', $a)
                ? (in_array(mb_strtolower((string) $a['expected_ship_date']), ['clear', 'none'], true) ? null : (string) $a['expected_ship_date'])
                : $doc->expected_ship_date;
            $payload = array_filter($payload, fn ($v, $k) => $v !== null || in_array($k, ['payment_terms', 'expected_ship_date', 'valid_until'], true), ARRAY_FILTER_USE_BOTH);
        }

        $tot = $this->docTotalsFromIds($items, $invoiceDiscType, $invoiceDiscValue, $orderTaxRate);
        $tool = $isQuote ? 'update_quotation' : 'update_proforma';
        $scope = 'docupd:' . $kind . ':' . $doc->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: {$number}, new grand total "
                    . round($tot['grand_total'], 4) . ' ' . $this->currency() . " (was {$doc->grand_total}), "
                    . count($items) . ' line(s). Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'number' => $number,
                    'grand_total' => round($tot['grand_total'], 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $controller = $isQuote ? \App\Http\Controllers\POSbot\QuotationController::class : \App\Http\Controllers\POSbot\ProformaController::class;
        $res = $this->callSalesEndpoint(fn () => app($controller)->update(Request::create('', 'PUT', $payload), $doc));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "{$number} updated — status " . $this->posLabel($d['status'] ?? $status) . ', grand total '
                . round((float) ($d['grand_total'] ?? $tot['grand_total']), 4) . ' ' . $this->currency() . '.',
            'data' => ['number' => $number, 'status' => $this->posLabel($d['status'] ?? $status), 'grand_total' => $d['grand_total'] ?? $tot['grand_total']],
        ];
    }

    private function t_delete_quotation(array $a, $user): array
    {
        $doc = $this->resolveQuotation(trim((string) ($a['quote'] ?? '')));
        if (! $doc instanceof Quotation) {
            return $this->docResolutionMiss($doc, 'quotation', $a['quote'] ?? '');
        }
        return $this->deleteDoc($doc, 'quotation', $doc->quote_number, \App\Http\Controllers\POSbot\QuotationController::class, $a, $user);
    }

    private function t_delete_proforma(array $a, $user): array
    {
        $doc = $this->resolveProforma(trim((string) ($a['proforma'] ?? '')));
        if (! $doc instanceof Proforma) {
            return $this->docResolutionMiss($doc, 'proforma', $a['proforma'] ?? '');
        }
        return $this->deleteDoc($doc, 'proforma', $doc->proforma_number, \App\Http\Controllers\POSbot\ProformaController::class, $a, $user);
    }

    private function deleteDoc($doc, string $kind, string $number, string $controller, array $a, $user): array
    {
        if ($doc->status === 'CONVERTED') {
            return ['summary' => "Cannot delete {$number} — it was converted to a sale, and the audit trail needs it."];
        }
        $tool = $kind === 'quotation' ? 'delete_quotation' : 'delete_proforma';
        $scope = 'docdel:' . $kind . ':' . $doc->id;
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: delete {$number} ({$this->posLabel($doc->status)}, "
                    . ($doc->customer?->name ?? 'Walk-in') . ", grand total {$doc->grand_total} {$this->currency()})"
                    . ' — it moves to the recycle bin and stays on record there. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'number' => $number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app($controller)->destroy($doc));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$number} moved to the recycle bin — restore it from there if it was a mistake.", 'data' => ['number' => $number, 'deleted' => true]];
    }

    private function t_quotation_status(array $a, $user): array
    {
        $doc = $this->resolveQuotation(trim((string) ($a['quote'] ?? '')));
        if (! $doc instanceof Quotation) {
            return $this->docResolutionMiss($doc, 'quotation', $a['quote'] ?? '');
        }
        if (! in_array($doc->status, ['DRAFT', 'SENT'], true)) {
            return ['summary' => "{$doc->quote_number} is {$this->posLabel($doc->status)} — only draft quotations can be sent."];
        }
        if ($doc->status === 'SENT') {
            return ['summary' => "{$doc->quote_number} is already sent."];
        }
        $scope = 'docsend:' . $doc->id;
        if (! self::confirmTokenValid($a, 'send_quotation', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing sent yet: mark {$doc->quote_number} as sent to "
                    . ($doc->customer?->name ?? 'Walk-in') . " (fires the quotation_sent notification). Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'number' => $doc->quote_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'send_quotation', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\QuotationController::class)->send($doc));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$doc->quote_number} marked sent.", 'data' => ['number' => $doc->quote_number, 'status' => 'sent']];
    }

    private function t_proforma_status(array $a, $user): array
    {
        $doc = $this->resolveProforma(trim((string) ($a['proforma'] ?? '')));
        if (! $doc instanceof Proforma) {
            return $this->docResolutionMiss($doc, 'proforma', $a['proforma'] ?? '');
        }
        $target = strtoupper(trim((string) ($a['status'] ?? '')));
        [$method, $allowed, $label] = match ($target) {
            'SENT' => ['send', ['DRAFT', 'SENT'], 'sent'],
            'ACCEPTED' => ['accept', ['DRAFT', 'SENT'], 'accepted'],
            'REJECTED' => ['reject', ['DRAFT', 'SENT', 'ACCEPTED'], 'rejected'],
            default => [null, [], ''],
        };
        if ($method === null) {
            return ['summary' => "Status must be one of: sent, accepted, rejected — got '{$a['status']}'."];
        }
        if (! in_array($doc->status, $allowed, true)) {
            return ['summary' => "{$doc->proforma_number} is {$this->posLabel($doc->status)} — cannot mark it {$label} from here."];
        }
        if ($doc->status === $target) {
            return ['summary' => "{$doc->proforma_number} is already {$target}."];
        }
        $tool = 'proforma_status';
        $scope = 'docstat:' . $doc->id . ':' . $target;
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing changed yet: mark {$doc->proforma_number} {$target}"
                    . ($target === 'SENT' ? ' (fires the proforma_sent notification)' : '')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'number' => $doc->proforma_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProformaController::class)->{$method}($doc));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$doc->proforma_number} is now {$target}.", 'data' => ['number' => $doc->proforma_number, 'status' => $target]];
    }

    // =====================================================================
    // Doc → sale conversions
    // =====================================================================

    private function t_convert_quotation(array $a, $user): array
    {
        $doc = $this->resolveQuotation(trim((string) ($a['quote'] ?? '')));
        if (! $doc instanceof Quotation) {
            return $this->docResolutionMiss($doc, 'quotation', $a['quote'] ?? '');
        }
        if (! in_array($doc->status, ['DRAFT', 'SENT', 'ACCEPTED'], true)) {
            return ['summary' => "{$doc->quote_number} is {$this->posLabel($doc->status)} — only draft, sent or accepted quotations convert to a sale."];
        }
        $tool = 'convert_quotation_to_sale';
        $scope = 'docconv:quote:' . $doc->id . ':' . $doc->updated_at;
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return $this->docConvertPreview($doc, $doc->quote_number, 'quotation', $tool, $scope, $a, $user);
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\QuotationController::class)
            ->convertToSale(Request::create('', 'POST', []), $doc));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true)['data'] ?? [];
        $sale = $body['sale'] ?? [];
        return [
            'summary' => "{$doc->quote_number} converted — sale {$sale['invoice_no']} created as a completed sale, stock deducted and journals posted; the quote is now converted.",
            'data' => [
                'invoice_no' => $sale['invoice_no'] ?? null,
                'sale_status' => $this->posLabel($sale['status'] ?? 'COMPLETED'),
                'grand_total' => $sale['grand_total'] ?? $doc->grand_total,
                'quote_number' => $doc->quote_number,
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.sales', 'label' => 'Open Sales'],
        ];
    }

    private function t_convert_proforma(array $a, $user): array
    {
        $doc = $this->resolveProforma(trim((string) ($a['proforma'] ?? '')));
        if (! $doc instanceof Proforma) {
            return $this->docResolutionMiss($doc, 'proforma', $a['proforma'] ?? '');
        }
        if (! in_array($doc->status, ['ACCEPTED', 'SENT'], true)) {
            return ['summary' => "{$doc->proforma_number} is {$this->posLabel($doc->status)} — a proforma must be sent or accepted before it converts. Use proforma_status to move it first."];
        }
        $tool = 'convert_proforma_to_sale';
        $scope = 'docconv:proforma:' . $doc->id . ':' . $doc->updated_at;
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return $this->docConvertPreview($doc, $doc->proforma_number, 'proforma', $tool, $scope, $a, $user);
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\ProformaController::class)
            ->convertToSale(Request::create('', 'POST', []), $doc));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true)['data'] ?? [];
        $sale = $body['sale'] ?? [];
        return [
            'summary' => "{$doc->proforma_number} converted — sale {$sale['invoice_no']} created as a completed sale, stock deducted and journals posted; the proforma is now converted.",
            'data' => [
                'invoice_no' => $sale['invoice_no'] ?? null,
                'sale_status' => $this->posLabel($sale['status'] ?? 'COMPLETED'),
                'grand_total' => $sale['grand_total'] ?? $doc->grand_total,
                'proforma_number' => $doc->proforma_number,
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.sales', 'label' => 'Open Sales'],
        ];
    }

    private function docConvertPreview($doc, string $number, string $kind, string $tool, string $scope, array $a, $user): array
    {
        $doc->loadMissing('items.product', 'customer');
        // The conversion completes an UNPAID sale — the real credit gate
        // (customer required for unpaid, inactive accounts frozen, credit
        // limits) runs before it. Surface a refusal NOW instead of letting
        // the user confirm a write that can never land.
        if ($block = $this->docCreditBlock($doc->customer_id, (float) $doc->grand_total, $kind)) {
            return $block;
        }
        $customerName = $doc->customer?->name ?? 'Walk-in';
        $lines = $doc->items->map(fn ($i) => [
            'product' => ($i->product->name ?? '?') . ' [' . ($i->product->sku ?? '?') . ']',
            'qty' => (float) $i->quantity,
            'price' => round((float) $i->unit_price, 4),
            'discount' => round((float) $i->discount_amount, 2),
            'tax' => round((float) $i->tax_amount, 2),
            'total' => round((float) $i->line_total, 2),
        ])->all();
        return [
            'summary' => "PREVIEW ONLY — nothing converted yet: {$number} ({$customerName}, "
                . count($lines) . ' line(s), grand total ' . round((float) $doc->grand_total, 4) . ' ' . $this->currency() . ')'
                . ' will create a completed sale — stock is deducted and sales journals post, the '
                . $kind . ' is marked as converted. Show this, ask the user to confirm, then call again with confirm_token.',
            'data' => [
                'number' => $number,
                'lines' => count($lines),
                'grand_total' => round((float) $doc->grand_total, 4),
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->salesDocPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'),
                    $this->col('price', 'Price', 'currency'), $this->col('discount', 'Discount', 'currency'),
                    $this->col('tax', 'Tax', 'currency'), $this->col('total', 'Total', 'currency')],
                $lines
            ),
        ];
    }

    // =====================================================================
    // Sale-side: update draft, complete, revert, convert to doc
    // =====================================================================

    private function t_update_sale(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        if ($sale->status !== 'DRAFT') {
            return ['summary' => "{$sale->invoice_no} is {$this->posLabel($sale->status)} — only draft sales edit directly. To change a completed sale use sale_to_draft first (it restores stock and voids payments honestly), then edit and complete_sale."];
        }
        $sale->loadMissing('items.product');

        $customer = $sale->customer_id;
        if (array_key_exists('customer', $a)) {
            $ref = trim((string) $a['customer']);
            if (in_array(mb_strtolower($ref), ['', 'walk-in', 'walk in', 'none', 'clear'], true)) {
                $customer = null;
            } else {
                $c = $this->resolveCustomer($ref);
                if (! $c instanceof Customer) {
                    return $this->docResolutionMiss($c, 'customer', $ref);
                }
                $customer = $c->id;
            }
        }
        $salesPerson = $sale->sales_person_id;
        if (array_key_exists('sales_person', $a)) {
            $ref = trim((string) $a['sales_person']);
            if (in_array(mb_strtolower($ref), ['', 'none', 'clear'], true)) {
                $salesPerson = null;
            } else {
                $s = $this->resolveSalesPerson($ref);
                if (! $s instanceof User) {
                    return $this->docResolutionMiss($s, 'staff user', $ref);
                }
                $salesPerson = $s->id;
            }
        }
        $branch = $sale->branch_id;
        if (array_key_exists('branch', $a)) {
            $branch = $this->docBranch($a);
            if (is_array($branch)) {
                return $branch;
            }
        }
        $priceType = in_array(($a['price_type'] ?? $sale->price_type ?? 'retail'), ['retail', 'wholesale'], true)
            ? ($a['price_type'] ?? $sale->price_type) : ($sale->price_type ?: 'retail');

        if (array_key_exists('items', $a) && is_array($a['items']) && $a['items'] !== []) {
            $resolved = $this->resolveDocLines($a['items'], $priceType);
            if ($resolved['unresolved']) {
                return ['summary' => 'Could not resolve: ' . implode('; ', $resolved['unresolved']) . '. Nothing was saved.'];
            }
            $items = $resolved['lines'];
        } else {
            $items = $sale->items->map(fn ($i) => array_filter([
                'product_id' => $i->product_id,
                'quantity' => (float) $i->quantity,
                'unit_price' => (float) $i->unit_price,
                'discount_type' => $i->discount_type ?: 'NONE',
                'discount_value' => (float) $i->discount_value,
                'tax_rate_id' => $i->tax_rate_id,
            ], fn ($v) => $v !== null))->values()->all();
        }

        $invoiceDiscType = array_key_exists('invoice_discount_type', $a)
            ? (in_array(strtoupper((string) $a['invoice_discount_type']), ['NONE', 'FIXED', 'PERCENTAGE'], true) ? strtoupper((string) $a['invoice_discount_type']) : $sale->invoice_discount_type)
            : ($sale->invoice_discount_type ?: 'NONE');
        $invoiceDiscValue = array_key_exists('invoice_discount_value', $a) ? max(0.0, (float) $a['invoice_discount_value']) : (float) $sale->invoice_discount_value;
        $orderTax = $sale->order_tax_rate_id;
        if (array_key_exists('order_tax', $a)) {
            $ref = trim((string) $a['order_tax']);
            if (in_array(mb_strtolower($ref), ['', 'clear', 'none', '0'], true)) {
                $orderTax = null;
            } else {
                $t = $this->resolveTaxRate($ref);
                if (is_array($t)) {
                    return $t;
                }
                $orderTax = $t->id;
            }
        }
        $orderTaxRow = $orderTax ? TaxRate::find($orderTax) : null;
        $notes = array_key_exists('notes', $a)
            ? (in_array(mb_strtolower((string) $a['notes']), ['clear', 'none', 'remove'], true) ? null : (string) $a['notes'])
            : $sale->notes;
        $dueDate = array_key_exists('due_date', $a)
            ? (in_array(mb_strtolower((string) $a['due_date']), ['', 'clear', 'none'], true) ? null : (string) $a['due_date'])
            : $sale->due_date;

        $tot = $this->docTotalsFromIds($items, $invoiceDiscType, $invoiceDiscValue, $orderTaxRow ? (float) $orderTaxRow->effectiveRate() : 0.0);
        $payload = array_filter([
            'customer_id' => $customer,
            'sales_person_id' => $salesPerson,
            'sale_date' => $a['sale_date'] ?? $sale->sale_date,
            'due_date' => $dueDate,
            'price_type' => $priceType,
            'status' => 'DRAFT',
            'branch_id' => $branch,
            'notes' => $notes,
            'items' => $items,
            'invoice_discount_type' => $invoiceDiscType,
            'invoice_discount_value' => $invoiceDiscValue,
            'order_tax_rate' => $orderTaxRow ? (float) $orderTaxRow->effectiveRate() : 0,
            'order_tax_rate_id' => $orderTax,
            'shipping_address' => $a['shipping_address'] ?? $sale->shipping_address,
            'shipping_charges' => $a['shipping_charges'] ?? $sale->shipping_charges,
        ], fn ($v) => $v !== null);

        $scope = 'saleupd:' . $sale->id . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_sale', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: {$sale->invoice_no}, new grand total "
                    . round($tot['grand_total'], 4) . ' ' . $this->currency() . " (was {$sale->grand_total}), "
                    . count($items) . ' line(s). Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'grand_total' => round($tot['grand_total'], 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'update_sale', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleController::class)
            ->update(Request::create('', 'PUT', $payload), $sale));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "{$sale->invoice_no} updated — grand total " . round((float) ($d['grand_total'] ?? $tot['grand_total']), 4) . ' ' . $this->currency() . ', still a draft.',
            'data' => ['invoice_no' => $d['invoice_no'] ?? $sale->invoice_no, 'status' => $this->posLabel($d['status'] ?? 'DRAFT'), 'grand_total' => $d['grand_total'] ?? $tot['grand_total']],
        ];
    }

    private function t_complete_sale(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        if ($sale->status !== 'DRAFT') {
            return ['summary' => "{$sale->invoice_no} is {$this->posLabel($sale->status)} — only draft sales can be completed."];
        }
        $sale->loadMissing('items.product');

        // Same availability gate the Complete button enforces — refuse early
        // instead of letting the user confirm a doomed write.
        $branchId = $sale->branch_id ?: session('current_branch_id');
        $short = [];
        foreach ($sale->items as $item) {
            $product = $item->product;
            if (! $product || ! $product->track_stock) {
                continue;
            }
            $available = (float) MasterProductStock::getOrCreateForProduct($product->id, $branchId)->available_quantity;
            if ($available < (float) $item->quantity) {
                $short[] = "{$product->name} [{$product->sku}] — needs {$item->quantity}, only {$available} available";
            }
        }
        if ($short) {
            return ['summary' => "Cannot complete {$sale->invoice_no} — insufficient stock: " . implode('; ', $short) . '. Restock or edit the draft first.'];
        }
        if ($block = $this->docCreditBlock($sale->customer_id, (float) $sale->grand_total, 'draft sale')) {
            return $block;
        }

        $scope = 'salecomplete:' . $sale->id . ':' . $sale->updated_at;
        if (! self::confirmTokenValid($a, 'complete_sale', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not completed yet: {$sale->invoice_no} (" . ($sale->customer?->name ?? 'Walk-in') . ', '
                    . $sale->items->count() . ' line(s), grand total ' . round((float) $sale->grand_total, 4) . ' ' . $this->currency() . ')'
                    . ' will mint a new INV- number, deduct stock and post the sales journals. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'grand_total' => round((float) $sale->grand_total, 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'complete_sale', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleController::class)
            ->complete(Request::create('', 'POST', []), $sale));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "Sale completed — invoice {$d['invoice_no']} is now completed, stock deducted and journals posted.",
            'data' => ['invoice_no' => $d['invoice_no'] ?? null, 'status' => 'completed', 'grand_total' => $d['grand_total'] ?? $sale->grand_total],
            'action' => ['type' => 'navigate', 'key' => 'pos.sales', 'label' => 'Open Sales'],
        ];
    }

    private function t_sale_to_draft(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        if ($sale->status !== 'COMPLETED') {
            return ['summary' => "{$sale->invoice_no} is {$this->posLabel($sale->status)} — only completed sales revert to draft."];
        }
        $scope = 'sale2draft:' . $sale->id . ':' . $sale->updated_at;
        if (! self::confirmTokenValid($a, 'sale_to_draft', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing reverted yet: {$sale->invoice_no} (" . ($sale->customer?->name ?? 'Walk-in')
                    . ', grand total ' . round((float) $sale->grand_total, 4) . ' ' . $this->currency() . ')'
                    . ' will restore the sold stock to its batches, DELETE its payments, void the accounting journals and re-number as a draft. '
                    . ($sale->payment_status !== 'UNPAID' ? 'It has payments recorded — those are removed.' : '')
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'payment_status' => $this->posLabel($sale->payment_status),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'sale_to_draft', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SaleController::class)->makeDraft($sale));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => "Reverted — {$d['invoice_no']} is now a draft with stock restored, payments removed and journals voided. Edit it and complete_sale again when ready.",
            'data' => ['invoice_no' => $d['invoice_no'] ?? null, 'status' => 'draft'],
        ];
    }

    private function t_sale_to_quotation(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        return $this->saleToDoc($sale, 'quotation', $a, $user);
    }

    private function t_sale_to_proforma(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        return $this->saleToDoc($sale, 'proforma', $a, $user);
    }

    private function saleToDoc(Sale $sale, string $kind, array $a, $user): array
    {
        if ($sale->status !== 'COMPLETED') {
            return ['summary' => "{$sale->invoice_no} is {$this->posLabel($sale->status)} — only completed sales convert to a {$kind}."];
        }
        $tool = $kind === 'quotation' ? 'sale_to_quotation' : 'sale_to_proforma';
        $scope = 'sale2doc:' . $kind . ':' . $sale->id . ':' . $sale->updated_at;
        if (! self::confirmTokenValid($a, $tool, $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing converted yet: {$sale->invoice_no} (" . ($sale->customer?->name ?? 'Walk-in')
                    . ', grand total ' . round((float) $sale->grand_total, 4) . ' ' . $this->currency() . ')'
                    . " will be marked as converted — its stock is restored, payments deleted and journals voided — while a new draft {$kind} is created with the same lines and totals."
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => $kind === 'quotation'
            ? app(\App\Http\Controllers\POSbot\SaleController::class)->convertToQuotation($sale)
            : app(\App\Http\Controllers\POSbot\SaleController::class)->makeProforma($sale));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true)['data'] ?? [];
        $doc = $body[$kind] ?? [];
        $number = $doc[$kind === 'quotation' ? 'quote_number' : 'proforma_number'] ?? '?';
        return [
            'summary' => "Converted — new {$kind} {$number} (draft) created with the same lines; {$sale->invoice_no} is now converted with stock restored, payments removed and journals voided.",
            'data' => [
                ($kind === 'quotation' ? 'quote_number' : 'proforma_number') => $number,
                'sale_status' => 'converted',
            ],
            'action' => ['type' => 'navigate', 'key' => $kind === 'quotation' ? 'pos.quotations' : 'pos.proformas', 'label' => 'Open ' . ucfirst($kind) . 's'],
        ];
    }

    // =====================================================================
    // Resolvers, payloads, totals
    // =====================================================================

    // =====================================================================
    // Payments
    // =====================================================================

    private function t_list_sale_payments(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentController::class)->index($sale));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($p) => [
            'payment_no' => $p['payment_no'] ?? null,
            'payment_date' => $p['payment_date'] ?? null,
            'payment_method' => $this->posLabel($p['payment_method'] ?? ''),
            'amount' => $p['amount'] ?? null,
            'tendered' => $p['tendered_amount'] ?? null,
            'change_given' => $p['change_given'] ?? null,
            'reference_no' => $p['reference_no'] ?? null,
            'collected_by' => $p['collector']['name'] ?? null,
            'payment_account' => $p['payment_account']['name'] ?? null,
            'notes' => $p['notes'] ?? null,
        ])->values()->all();
        $refunds = collect($body['refunds'] ?? [])->map(fn ($r) => [
            'refund_no' => $r['refund_no'] ?? null,
            'refund_date' => $r['refund_date'] ?? null,
            'amount' => $r['amount'] ?? null,
            'sales_return' => $r['sales_return']['return_number'] ?? null,
        ])->values()->all();
        $s = $body['summary'] ?? [];
        $cur = $this->currency();

        return [
            'summary' => "{$sale->invoice_no}: " . count($rows) . ' payment(s), '
                . round((float) ($s['amount_paid'] ?? 0), 2) . ' of ' . round((float) ($s['grand_total'] ?? 0), 2) . " {$cur} collected — "
                . round((float) ($s['balance_due'] ?? 0), 2) . " {$cur} still due (" . $this->posLabel($s['payment_status'] ?? '') . ').'
                . ($refunds ? ' ' . count($refunds) . ' refund(s) also on record.' : ''),
            'data' => ['payments' => $rows, 'refunds' => $refunds,
                'summary' => array_merge($s, ['payment_status' => $this->posLabel($s['payment_status'] ?? '')])],
        ];
    }

    private function t_record_sale_payment(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        $method = $this->salePaymentMethod((string) ($a['payment_method'] ?? 'cash'));
        if (! $method) {
            return ['summary' => "Unknown payment method '{$a['payment_method']}' — cash, cash unlinked, bank transfer, cheque, mobile money or store credit."];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return ['summary' => 'Tell me the amount collected — e.g. amount=481.45.'];
        }
        $balanceDue = (float) $sale->balance_due;
        if ($balanceDue <= 0) {
            return ['summary' => "{$sale->invoice_no} is already fully paid ({$this->posLabel($sale->payment_status)}) — nothing left to collect."];
        }
        if ($method === 'STORE_CREDIT' && ! $sale->customer_id) {
            return ['summary' => "{$sale->invoice_no} has no customer — store credit can only be redeemed against a named customer."];
        }
        $isCash = in_array($method, ['CASH', 'CASH_UNLINKED'], true);
        if (! $isCash && $amount > $balanceDue + 0.01) {
            return ['summary' => round($amount, 2) . ' exceeds the remaining balance of ' . round($balanceDue, 2)
                . ' ' . $this->currency() . " on {$sale->invoice_no} — only cash can overpay (the excess becomes change)."];
        }
        if ($isCash) {
            try {
                \App\Models\POSbot\PosRegister::assertDrawerForCash($method, $sale->branch_id);
            } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
                $msg = json_decode($e->getResponse()->getContent(), true)['message'] ?? 'An open register is required for cash.';
                return ['summary' => "Cannot take cash — {$msg}"];
            }
        }
        $collectedBy = null;
        if ($ref = trim((string) ($a['collected_by'] ?? ''))) {
            $person = $this->resolveSalesPerson($ref);
            if (! $person instanceof User) {
                return $this->docResolutionMiss($person, 'sales person', $ref);
            }
            $collectedBy = $person->id;
        }
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, $sale->branch_id);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }
        $paymentDate = trim((string) ($a['payment_date'] ?? '')) !== '' ? trim((string) $a['payment_date']) : today()->toDateString();

        $applied = min($amount, $balanceDue);
        $change = round($amount - $applied, 4);
        $newPaid = (float) $sale->amount_paid + $applied;
        $newBalance = round($balanceDue - $applied, 4);
        $cur = $this->currency();
        $payload = \Illuminate\Support\Arr::whereNotNull([
            'client_request_id' => $a['client_request_id'] ?? null,
            'payment_date' => $paymentDate,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $accountId,
            'reference_no' => $a['reference_no'] ?? null,
            'notes' => $a['notes'] ?? null,
            'collected_by' => $collectedBy,
        ]);
        $scope = 'salepay:' . $sale->id . ':' . $sale->updated_at . ':' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'record_sale_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — no payment recorded yet: collect " . round($applied, 2) . " {$cur} "
                    . $this->posLabel($method) . " on {$sale->invoice_no} (" . ($sale->customer?->name ?? 'Walk-in') . ')'
                    . " dated {$paymentDate} — balance " . round($balanceDue, 2) . " → " . $newBalance . " {$cur}"
                    . ($change > 0 ? ', ' . round($change, 2) . ' change to hand back' : '')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'invoice_no' => $sale->invoice_no,
                    'amount' => $applied,
                    'method' => $this->posLabel($method),
                    'balance_after' => $newBalance,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'record_sale_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        if (empty($payload['client_request_id'])) {
            $payload['client_request_id'] = 'assist-salepay-' . substr(hash('sha256', $sale->id . json_encode($payload) . $user->id), 0, 16);
        }
        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentController::class)
            ->store(Request::create('/api/sales/' . $sale->id . '/payments', 'POST', $payload), $sale));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        $s = $body['summary'] ?? [];

        return [
            'summary' => "Payment " . ($d['payment_no'] ?? '') . ' recorded — ' . round((float) ($d['amount'] ?? 0), 2) . " {$cur} "
                . $this->posLabel($d['payment_method'] ?? '') . " on {$sale->invoice_no}. "
                . round((float) ($s['balance_due'] ?? 0), 2) . " {$cur} due (" . $this->posLabel($s['payment_status'] ?? '') . ')'
                . (((float) ($s['change_given'] ?? 0)) > 0 ? ', ' . round((float) $s['change_given'], 2) . ' change returned' : '')
                . (! empty($body['replayed']) ? ' [idempotent replay — already recorded]' : ''),
            'data' => [
                'payment_no' => $d['payment_no'] ?? null,
                'amount' => $d['amount'] ?? null,
                'method' => $this->posLabel($d['payment_method'] ?? ''),
                'balance_due' => $s['balance_due'] ?? null,
                'payment_status' => $this->posLabel($s['payment_status'] ?? ''),
                'replayed' => ! empty($body['replayed']),
            ],
        ];
    }

    private function t_update_sale_payment(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        $payment = $this->resolveSalePayment($sale, trim((string) ($a['payment'] ?? '')));
        if (! $payment instanceof \App\Models\POSbot\SalePayment) {
            return $this->docResolutionMiss($payment, 'payment on ' . $sale->invoice_no, $a['payment'] ?? '');
        }
        if ($payment->payment_method === 'STORE_CREDIT') {
            return ['summary' => "{$payment->payment_no} is a store-credit redemption — it cannot be edited; delete it to restore the credit."];
        }
        if ($payment->payment_method === 'DEPOSIT') {
            return ['summary' => "{$payment->payment_no} applies a customer deposit and is managed by its source document — void that document to reverse it."];
        }

        $newAmount = array_key_exists('amount', $a) ? (float) $a['amount'] : (float) $payment->amount;
        $newMethod = array_key_exists('payment_method', $a) ? $this->salePaymentMethod((string) $a['payment_method']) : $payment->payment_method;
        if (! $newMethod) {
            return ['summary' => "Unknown payment method '{$a['payment_method']}' — cash, cash unlinked, bank transfer, cheque or mobile money."];
        }
        if ($newAmount <= 0) {
            return ['summary' => 'The new amount must be above zero.'];
        }
        $room = (float) $sale->balance_due + (float) $payment->amount;
        if ($newAmount > $room + 0.01) {
            return ['summary' => round($newAmount, 2) . ' is too large — the other payments plus this one would exceed the sale total. Max allowed: ' . round($room, 2) . ' ' . $this->currency() . '.'];
        }
        $newDate = trim((string) ($a['payment_date'] ?? '')) !== '' ? trim((string) $a['payment_date']) : substr((string) $payment->payment_date, 0, 10);
        [$accountId, $acctErr] = $this->resolvePaymentAccount($a['payment_account'] ?? null, $sale->branch_id);
        if ($acctErr) {
            return ['summary' => $acctErr];
        }
        if (! array_key_exists('payment_account', $a)) {
            $accountId = $payment->payment_account_id;
        }
        $collectedBy = $payment->collected_by;
        if ($ref = trim((string) ($a['collected_by'] ?? ''))) {
            $person = $this->resolveSalesPerson($ref);
            if (! $person instanceof User) {
                return $this->docResolutionMiss($person, 'sales person', $ref);
            }
            $collectedBy = $person->id;
        }
        $cur = $this->currency();
        $merged = [
            'payment_date' => $newDate,
            'amount' => $newAmount,
            'payment_method' => $newMethod,
            'payment_account_id' => $accountId,
            'reference_no' => array_key_exists('reference_no', $a) ? $a['reference_no'] : $payment->reference_no,
            'notes' => array_key_exists('notes', $a) ? $a['notes'] : $payment->notes,
            'collected_by' => $collectedBy,
        ];
        $scope = 'payupd:' . $payment->id . ':' . $payment->updated_at . ':' . md5(json_encode($merged));
        if (! self::confirmTokenValid($a, 'update_sale_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not saved yet: update {$payment->payment_no} on {$sale->invoice_no} — "
                    . 'amount ' . round((float) $payment->amount, 2) . ' → ' . round($newAmount, 2) . " {$cur}, "
                    . 'method ' . $this->posLabel($payment->payment_method) . ' → ' . $this->posLabel($newMethod) . ", date {$newDate}. "
                    . 'Balance ' . round((float) $sale->balance_due, 2) . ' → ' . round($room - $newAmount, 2) . " {$cur}. "
                    . 'Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'payment_no' => $payment->payment_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'update_sale_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentController::class)
            ->update(Request::create('', 'PUT', $merged), $sale, $payment));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $s = $body['summary'] ?? [];

        return [
            'summary' => "Payment {$payment->payment_no} updated — {$sale->invoice_no} now owes "
                . round((float) ($s['balance_due'] ?? 0), 2) . ' ' . $this->currency() . ' (' . $this->posLabel($s['payment_status'] ?? '') . ').',
            'data' => ['payment_no' => $payment->payment_no, 'balance_due' => $s['balance_due'] ?? null, 'payment_status' => $this->posLabel($s['payment_status'] ?? '')],
        ];
    }

    private function t_delete_sale_payment(array $a, $user): array
    {
        $sale = $this->resolveSale(trim((string) ($a['sale'] ?? '')));
        if (! $sale instanceof Sale) {
            return $this->docResolutionMiss($sale, 'sale', $a['sale'] ?? '');
        }
        $payment = $this->resolveSalePayment($sale, trim((string) ($a['payment'] ?? '')));
        if (! $payment instanceof \App\Models\POSbot\SalePayment) {
            return $this->docResolutionMiss($payment, 'payment on ' . $sale->invoice_no, $a['payment'] ?? '');
        }
        if ($payment->payment_method === 'DEPOSIT') {
            return ['summary' => "{$payment->payment_no} applies a customer deposit and is managed by its source document — void that document to reverse it."];
        }
        $cur = $this->currency();
        $scope = 'paydel:' . $payment->id . ':' . $payment->updated_at;
        if (! self::confirmTokenValid($a, 'delete_sale_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — not deleted yet: remove {$payment->payment_no} (" . round((float) $payment->amount, 2) . " {$cur} "
                    . $this->posLabel($payment->payment_method) . ") from {$sale->invoice_no} — the balance re-opens to "
                    . round((float) $sale->balance_due + (float) $payment->amount, 2) . " {$cur}, its journal is voided"
                    . ($payment->payment_method === 'STORE_CREDIT' ? ', and the redeemed credit is handed back to the customer' : '')
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'payment_no' => $payment->payment_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->salesDocPending($user, 'delete_sale_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callSalesEndpoint(fn () => app(\App\Http\Controllers\POSbot\SalePaymentController::class)->destroy($sale, $payment));
        if (is_array($res)) {
            return $res;
        }
        $s = $res->getData(true)['summary'] ?? [];

        return [
            'summary' => "Payment {$payment->payment_no} deleted — {$sale->invoice_no} balance is now "
                . round((float) ($s['balance_due'] ?? 0), 2) . ' ' . $this->currency() . ' (' . $this->posLabel($s['payment_status'] ?? '') . '). Journals voided.',
            'data' => ['payment_no' => $payment->payment_no, 'deleted' => true, 'balance_due' => $s['balance_due'] ?? null, 'payment_status' => $this->posLabel($s['payment_status'] ?? '')],
        ];
    }

    private function resolveSalePayment(Sale $sale, string $ref): \App\Models\POSbot\SalePayment|\Illuminate\Support\Collection|null
    {
        if ($ref === '') {
            return null;
        }
        $exact = $sale->payments()->whereRaw('LOWER(payment_no) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = $sale->payments()->where('payment_no', 'like', "%{$ref}%")->orderByDesc('payment_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function salePaymentMethod(string $in): ?string
    {
        $m = strtoupper(str_replace([' ', '-'], '_', trim($in)));
        return [
            'CASH' => 'CASH',
            'CASH_UNLINKED' => 'CASH_UNLINKED', 'UNLINKED' => 'CASH_UNLINKED', 'UNLINKED_CASH' => 'CASH_UNLINKED',
            'BANK' => 'BANK_TRANSFER', 'BANK_TRANSFER' => 'BANK_TRANSFER', 'TRANSFER' => 'BANK_TRANSFER',
            'CHEQUE' => 'CHEQUE', 'CHECK' => 'CHEQUE',
            'MOBILE' => 'MOBILE_MONEY', 'MOBILE_MONEY' => 'MOBILE_MONEY', 'MPESA' => 'MOBILE_MONEY', 'M_PESA' => 'MOBILE_MONEY',
            'STORE_CREDIT' => 'STORE_CREDIT', 'CREDIT' => 'STORE_CREDIT',
        ][$m] ?? null;
    }

    /** Payment account ref → [id|null, error|null]. Only meaningful with Accounting installed. */
    private function resolvePaymentAccount($ref, ?int $branchId): array
    {
        $ref = trim((string) ($ref ?? ''));
        if ($ref === '') {
            return [null, null];
        }
        if (! \App\Support\AccountingPoster::available()) {
            return [null, 'Payment accounts need the Accounting module, which is not installed here — record the payment without one.'];
        }
        $q = fn () => \Modules\Accounting\Models\Account::query()
            ->where('company_id', (int) session('current_company_id'))
            ->where('is_payment_account', true)->where('is_active', true)
            ->when($branchId !== null, fn ($w) => $w->where(fn ($x) => $x->whereNull('branch_id')->orWhere('branch_id', $branchId)));
        $exact = $q()->where('account_number', $ref)->first();
        if ($exact) {
            return [$exact->id, null];
        }
        $like = $q()->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('account_number', 'like', "%{$ref}%"))->limit(8)->get();
        if ($like->isEmpty()) {
            return [null, "No active payment account matching '{$ref}'" . ($branchId !== null ? ' on this branch' : '') . ' — record without one or check the chart of accounts.'];
        }
        if ($like->count() === 1) {
            return [$like->first()->id, null];
        }
        return [null, "Several payment accounts match '{$ref}' — which one? " . $like->map(fn ($x) => "{$x->name} [{$x->account_number}]")->implode(', ')];
    }

    private function callSalesEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        return self::callPurchaseEndpoint($fn);
    }

    /**
     * Dry-run the real credit gate the completion/conversion applies — a
     * refusal means the confirmed call could never land. Returns a refusal
     * response or null.
     */
    private function docCreditBlock(?int $customerId, float $grandTotal, string $label): ?array
    {
        try {
            \App\Support\CreditPolicy::assertCanExtend($customerId, $grandTotal);
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $body = json_decode($e->getResponse()->getContent(), true);
            $msg = $body['message'] ?? 'Credit policy blocks this sale.';
            return ['summary' => "Cannot convert/complete this {$label} — {$msg} Resolve that first (assign a customer via the update tool, or settle the credit), then try again."];
        }
        return null;
    }

    /**
     * Cache a pending write so the token survives tool-budget trimming on
     * "yes". `arguments` is the literal resubmit payload (already carrying
     * the token) — weaker models drop optional params when asked to
     * reconstruct a call, so we hand them the exact object to copy.
     */
    private function salesDocPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-sales-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingSalesDocumentConfirmation($user): ?array
    {
        $pending = Cache::get('assist-sales-pending:' . $user->id . ':' . (int) session('current_company_id'));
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

    private function docList(string $controller, string $path, array $a, callable $row, string $numKey): array
    {
        $params = array_filter([
            'status' => isset($a['status']) ? $this->posCodeList($a['status']) : null,
            'search' => $a['search'] ?? null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomer((string) $a['customer']);
            if (! $c instanceof Customer) {
                return $this->docResolutionMiss($c, 'customer', $a['customer']);
            }
            $params['customer_id'] = $c->id;
        }
        $res = $this->callSalesEndpoint(fn () => app($controller)->index(Request::create($path, 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = $body['data'] ?? [];
        return [
            'summary' => count($rows) . ' found.',
            'table' => self::tbl(
                [$this->col($numKey, 'Number'), $this->col('customer', 'Customer'), $this->col('branch', 'Branch'),
                    $this->col('date', 'Date', 'date'), $this->col('valid_until', 'Valid until', 'date'),
                    $this->col('status', 'Status'), $this->col('total', 'Total', 'currency')],
                array_map($row, $rows)
            ),
        ];
    }

    private function docDetail(array $d, string $numField, string $dateField, string $label): array
    {
        $items = array_map(fn ($i) => [
            'product' => ($i['product']['name'] ?? '?') . ' [' . ($i['product']['sku'] ?? '?') . ']',
            'qty' => (float) $i['quantity'],
            'price' => round((float) $i['unit_price'], 4),
            'discount' => round((float) ($i['discount_amount'] ?? 0), 2),
            'tax' => round((float) ($i['tax_amount'] ?? 0), 2),
            'total' => round((float) $i['line_total'], 2),
        ], $d['items'] ?? []);
        $convertedSale = $d['converted_sale']['invoice_no'] ?? null;
        return [
            'summary' => "{$d[$numField]} — {$this->posLabel($d['status'])}, customer " . ($d['customer']['name'] ?? 'Walk-in')
                . ", dated {$d[$dateField]}" . ($d['valid_until'] ? ", valid until {$d['valid_until']}" : '')
                . ', grand total ' . round((float) $d['grand_total'], 4) . ' ' . $this->currency()
                . ($convertedSale ? ". Converted to sale {$convertedSale}." : '.'),
            'data' => [
                'number' => $d[$numField], 'status' => $this->posLabel($d['status']),
                'grand_total' => $d['grand_total'], 'converted_sale' => $convertedSale,
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'),
                    $this->col('price', 'Price', 'currency'), $this->col('discount', 'Discount', 'currency'),
                    $this->col('tax', 'Tax', 'currency'), $this->col('total', 'Total', 'currency')],
                $items
            ),
        ];
    }

    /** Shared "couldn't resolve" response — null = not found, Collection = ambiguous. */
    private function docResolutionMiss($hit, string $what, $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several {$what}s match '{$ref}' — which one? " . $hit->map(fn ($m) => $m->quote_number ?? $m->proforma_number ?? $m->invoice_no ?? $m->name)->implode(', ')];
        }
        return ['summary' => "No {$what} matching '{$ref}' found in this company."];
    }

    private function resolveQuotation(string $ref): Quotation|\Illuminate\Support\Collection|null
    {
        $exact = Quotation::query()->whereRaw('LOWER(quote_number) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = Quotation::query()->where('quote_number', 'like', "%{$ref}%")->orderByDesc('quote_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveProforma(string $ref): Proforma|\Illuminate\Support\Collection|null
    {
        $exact = Proforma::query()->whereRaw('LOWER(proforma_number) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = Proforma::query()->where('proforma_number', 'like', "%{$ref}%")->orderByDesc('proforma_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveSale(string $ref): Sale|\Illuminate\Support\Collection|null
    {
        $exact = Sale::query()->whereRaw('LOWER(invoice_no) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = Sale::query()->where('invoice_no', 'like', "%{$ref}%")->orderByDesc('sale_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveCustomer(string $ref): Customer|\Illuminate\Support\Collection|null
    {
        $exact = Customer::query()->where('is_active', true)
            ->where(fn ($w) => $w->whereRaw('LOWER(code) = ?', [mb_strtolower($ref)]))->first();
        if ($exact) {
            return $exact;
        }
        $like = Customer::query()->where('is_active', true)
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%")->orWhere('phone', 'like', "%{$ref}%"))
            ->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveSalesPerson(string $ref): User|\Illuminate\Support\Collection|null
    {
        $like = User::query()
            ->whereHas('companies', fn ($q) => $q->where('companies.id', (int) session('current_company_id')))
            ->where('name', 'like', "%{$ref}%")
            ->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    /** Branch ref → id | 0 (company-level) | null (session) | array (error). */
    private function docBranch(array $a): int|array|null
    {
        $ref = trim((string) ($a['branch'] ?? ''));
        if ($ref === '') {
            return null;
        }
        if (in_array(mb_strtolower($ref), self::COMPANY_LEVEL_BRANCH_REFS, true)) {
            return 0;
        }
        $branches = Branch::query()->where('is_active', true)
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))->get();
        if ($branches->isEmpty()) {
            return ['summary' => "No active branch matching '{$ref}' — leave it out to use your current working location."];
        }
        if ($branches->count() > 1) {
            return ['summary' => "Several branches match '{$ref}': " . $branches->map(fn ($b) => $b->name)->implode(', ') . ' — which one?'];
        }
        return $branches->first()->id;
    }

    /**
     * Resolve described lines into controller-ready item payloads.
     * 'tax' resolves a rate name → tax_rate_id (the controller enforces the
     * override permission); omitted → the product's own rate applies.
     */
    private function resolveDocLines(array $items, string $priceType): array
    {
        $lines = [];
        $unresolved = [];
        foreach ($items as $i => $line) {
            if (! is_array($line)) {
                continue;
            }
            $label = trim((string) ($line['product'] ?? $line['name'] ?? $line['sku'] ?? ''));
            $qty = (float) ($line['quantity'] ?? $line['qty'] ?? 0);
            if ($label === '' || $qty <= 0) {
                $unresolved[] = 'line ' . ($i + 1) . ' (needs a product name and a positive quantity)';
                continue;
            }
            $product = $this->resolveProduct($label);
            if ($product instanceof \Illuminate\Support\Collection) {
                $unresolved[] = "'{$label}' is ambiguous: " . $product->map(fn ($p) => "{$p->name} [{$p->sku}]")->implode(', ');
                continue;
            }
            if (! $product) {
                $unresolved[] = "'{$label}' (no active product matches)";
                continue;
            }
            $price = isset($line['unit_price']) && is_numeric($line['unit_price'])
                ? (float) $line['unit_price']
                : (float) ($priceType === 'wholesale' ? ($product->wholesale_price ?? $product->selling_price) : $product->selling_price);
            $discType = strtoupper(trim((string) ($line['discount_type'] ?? 'NONE')));
            $discType = in_array($discType, ['NONE', 'FIXED', 'PERCENTAGE'], true) ? $discType : 'NONE';
            $row = [
                '_product' => $product,
                'product_id' => $product->id,
                'quantity' => $qty,
                'unit_price' => $price,
                'discount_type' => $discType,
                'discount_value' => max(0.0, (float) ($line['discount_value'] ?? 0)),
            ];
            if (! empty($line['tax'])) {
                $tax = $this->resolveTaxRate((string) $line['tax']);
                if (is_array($tax)) {
                    return ['lines' => [], 'unresolved' => [$tax['summary']]];
                }
                $row['tax_rate_id'] = $tax->id;
                $row['_item_tax'] = $tax;
            }
            $lines[] = $row;
        }
        return ['lines' => $lines, 'unresolved' => $unresolved];
    }

    /** Totals for resolved lines carrying _product/_item_tax. */
    private function docTotals(array $lines, string $discType, float $discValue, float $orderTaxRate): array
    {
        $rows = [];
        foreach ($lines as $l) {
            $product = $l['_product'] ?? Product::find($l['product_id']);
            $tax = $l['_item_tax'] ?? null;
            // Explicit rate → its percent on the product's tax_type; otherwise
            // the resolver's per-product default — same precedence the
            // controller's resolveLineTaxes applies.
            $resolved = $tax
                ? ['rate' => $tax->effectiveRate(), 'tax_type' => ($product?->tax_type === 'inclusive' ? 'inclusive' : 'exclusive')]
                : \App\Support\TaxResolver::forItem($product);
            $rate = (float) ($resolved['rate'] ?? 0.0);
            $taxType = (string) ($resolved['tax_type'] ?? 'exclusive');
            $gross = (float) $l['quantity'] * (float) $l['unit_price'];
            $disc = $l['discount_type'] === 'PERCENTAGE' ? min($gross, $gross * (float) $l['discount_value'] / 100)
                : ($l['discount_type'] === 'FIXED' ? min($gross, (float) $l['discount_value']) : 0.0);
            $calc = \App\Support\TaxResolver::computeLine($gross - $disc, $rate, $taxType);
            $rows[] = [
                'product' => $product?->name . ($product ? " [{$product->sku}]" : ''),
                'qty' => (float) $l['quantity'],
                'price' => (float) $l['unit_price'],
                'discount' => $disc,
                'tax' => $calc['tax_amount'],
                'total' => $calc['line_total'],
                '_line_total' => $calc['line_total'],
            ];
        }
        $lineTotal = array_sum(array_column($rows, '_line_total'));
        $invoiceDisc = $discType === 'PERCENTAGE' ? min($lineTotal, $lineTotal * $discValue / 100)
            : ($discType === 'FIXED' ? min($lineTotal, $discValue) : 0.0);
        $after = $lineTotal - $invoiceDisc;
        $orderTax = $after * ($orderTaxRate / 100);
        return [
            'preview_lines' => array_map(fn ($r) => \Illuminate\Support\Arr::except($r, '_line_total'), $rows),
            'tax_total' => array_sum(array_column($rows, 'tax')),
            'grand_total' => $after + $orderTax,
        ];
    }

    /** Totals for payload lines that only carry product_id (update merge). */
    private function docTotalsFromIds(array $items, string $discType, float $discValue, float $orderTaxRate): array
    {
        $products = Product::whereIn('id', collect($items)->pluck('product_id')->filter()->all())->get()->keyBy('id');
        $lines = array_map(function ($l) use ($products) {
            $l['_product'] = $products->get((int) $l['product_id']);
            $l['_item_tax'] = ! empty($l['tax_rate_id']) ? TaxRate::find($l['tax_rate_id']) : null;
            return $l;
        }, $items);
        return $this->docTotals($lines, $discType, $discValue, $orderTaxRate);
    }
}
