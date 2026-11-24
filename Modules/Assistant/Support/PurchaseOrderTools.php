<?php

namespace Modules\Assistant\Support;

use App\Models\Branch;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\TaxRate;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Purchases tools — supplier/product/tax lookups, purchase-order reads and
 * the two gated writes (create_purchase_order, update_purchase_order_status).
 *
 * The writes mirror the Create Purchase Order form exactly: the first call
 * resolves every named reference (supplier, products, tax rates, branch),
 * computes the same totals the page shows, then issues a one-time
 * confirm_token. Only a confirmed call executes — and it executes by
 * replaying the request through the real PurchaseOrderController, so
 * tenant validation, active-record checks, branch scoping, tax fallback,
 * idempotency, notifications and the audit trail behave identically to
 * the form. A purchase order never moves stock or posts journals itself —
 * that happens when a GRN receives it.
 */
trait PurchaseOrderTools
{
    /** Refs the assistant resolves to a company-level (NULL branch_id) order. */
    private const COMPANY_LEVEL_BRANCH_REFS = ['0', 'company', 'company level', 'company-level', 'head office', 'headquarters', 'hq', 'main', 'main office', 'all'];

    private const PURCHASE_TOOLS = [
        'search_products' => [
            'description' => 'Search the product catalog by name, SKU or barcode fragment — returns name, SKU, cost price, default tax and stock-tracking flag. Use before composing purchase orders to verify product references resolve.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Product name, SKU or barcode fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
                'include_inactive' => ['type' => 'boolean', 'description' => 'Include deactivated products (default false)'],
            ],
            'permission' => ['products.view', 'purchases.order.view', 'purchases.order.create', 'sales.view', 'sales.create', 'stock_transfer.create', 'stock_adjustment.create'],
            'handler' => 't_search_products',
        ],
        'search_suppliers' => [
            'description' => 'Search suppliers by name, code, contact person, phone or email fragment — returns name, code, contact and active flag. Use before composing purchase orders to verify the supplier reference.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Supplier name/code/contact fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => ['suppliers.view', 'suppliers.create', 'suppliers.edit', 'suppliers.reports', 'products.view', 'products.create', 'products.edit', 'purchases.order.view', 'purchases.order.create', 'purchases.order.edit', 'purchases.receive.view', 'purchases.completed.view'],
            'handler' => 't_search_suppliers',
        ],
        'list_tax_rates' => [
            'description' => 'List the company\'s active purchase/sales tax rates (name, effective %, group composition) — the exact options the order-tax and line-tax dropdowns offer.',
            'parameters' => [],
            'permission' => ['purchases.order.view', 'purchases.order.create', 'sales.view', 'sales.create', 'products.view', 'products.create', 'products.edit', 'quotations.view', 'quotations.create', 'proforma.view', 'proforma.create'],
            'handler' => 't_list_tax_rates',
        ],
        'list_purchase_orders' => [
            'description' => 'List purchase orders with filters — status, supplier, PO number search, order-date range, branch. Returns PO number, supplier, branch, dates, status, payment status, grand total and balance due. Requires purchases.order.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'description' => 'pending | ordered | partially received | received | cancelled — comma-separate several'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name/code fragment'],
                'search' => ['type' => 'string', 'description' => 'PO number, supplier name/code or GRN number fragment'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d — orders on/after'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d — orders on/before'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'purchases.order.view',
            'handler' => 't_list_purchase_orders',
        ],
        'get_purchase_order' => [
            'description' => 'Full detail of ONE purchase order by PO number (e.g. PO-2026-0007): header, supplier, branch, every line item with qty/cost/discount/tax, invoice discount, order tax, shipping, totals, payment status and linked GRNs. Requires purchases.order.view.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007" (a unique fragment works)'],
            ],
            'permission' => 'purchases.order.view',
            'handler' => 't_get_purchase_order',
        ],
        'create_purchase_order' => [
            'description' => 'Create a purchase order — the same fields as the Create Purchase Order form. supplier + items are required; each item needs a product (name/SKU) and quantity, with optional unit_cost (defaults to the product\'s cost price), line discount and line tax. Supports status draft (PENDING — nothing is ordered yet) or ordered (ORDERED — committed order). Optional header fields: branch, order/expected/due dates, notes, invoice-level discount, order tax, and shipping (address, charges, status, delivered_to, delivery_person, document). First call previews the fully-computed order and issues a one-time confirm_token — show the preview and wait for the user\'s explicit confirmation, then call again with the SAME arguments plus confirm_token. A purchase order never moves stock or posts journals; that happens when it is received (GRN).',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name or code fragment — e.g. "ABACUS PHARMA"'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'required' => true, 'description' => 'Lines like [{"product":"PRD-0001","quantity":1000,"unit_cost":12.5,"discount_type":"percentage","discount_value":5,"tax":"VAT 16%"}] — product = name or SKU; unit_cost optional (defaults to product cost); discount_type = none|fixed|percentage; tax = tax rate name'],
                'status' => ['type' => 'string', 'description' => 'draft (default — creates PENDING, review before ordering) or ordered (creates ORDERED)'],
                'order_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'expected_date' => ['type' => 'string', 'description' => 'Expected delivery date Y-m-d'],
                'due_date' => ['type' => 'string', 'description' => 'Payment due date Y-m-d (≥ order date)'],
                'notes' => ['type' => 'string'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code the order belongs to — omit for the session working location; "head office"/"company" = company-level'],
                'invoice_discount_type' => ['type' => 'string', 'description' => 'none (default) | fixed | percentage — invoice-level discount on the line grand total'],
                'invoice_discount_value' => ['type' => 'number', 'description' => 'Invoice discount amount or percent (per type)'],
                'order_tax' => ['type' => 'string', 'description' => 'Order-level tax rate NAME (e.g. "VAT 16%") applied after the invoice discount'],
                'shipping_address' => ['type' => 'string'],
                'shipping_charges' => ['type' => 'number'],
                'shipping_status' => ['type' => 'string', 'description' => 'pending (default) | in_transit | delivered | cancelled'],
                'delivered_to' => ['type' => 'string'],
                'delivery_person' => ['type' => 'string'],
                'shipping_document' => ['type' => 'string', 'description' => 'Shipping/tracking document reference'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id for this creation — reuse the SAME value if retrying after a timeout so no duplicate order is created'],
                'confirm_token' => ['type' => 'string', 'description' => 'One-time token issued by the confirmation step'],
            ],
            'permission' => 'purchases.order.create',
            'handler' => 't_create_purchase_order',
        ],
        'update_purchase_order_status' => [
            'description' => 'Move an existing purchase order between draft (PENDING) and ordered (ORDERED) — e.g. "mark PO-2026-0007 as ordered" or "send it back to draft". Only PENDING and ORDERED orders can transition; received or cancelled ones cannot. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires purchases.order.edit.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007"'],
                'status' => ['type' => 'string', 'required' => true, 'description' => 'draft | ordered'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.order.edit',
            'handler' => 't_update_purchase_order_status',
        ],
        'update_purchase_order' => [
            'description' => 'Edit an existing purchase order — any field of the create form: supplier, line items, status (draft/ordered), order/expected/due dates, notes, branch, invoice-level discount, order tax and the shipping block. Only fields you pass change; EVERYTHING else is preserved. IMPORTANT: when "items" is passed it REPLACES the whole line set — include every line that should remain (fetch get_purchase_order first if unsure). Only PENDING and ORDERED orders with no receipts can be edited; a GRN against the order locks it. First call previews the diff and issues a confirm_token; wait for explicit user confirmation. Requires purchases.order.edit.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007"'],
                'supplier' => ['type' => 'string', 'description' => 'New supplier name/code fragment'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'REPLACES all lines — same shape as create_purchase_order items'],
                'status' => ['type' => 'string', 'description' => 'draft | ordered'],
                'order_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'expected_date' => ['type' => 'string', 'description' => 'Y-m-d — pass "clear" to remove'],
                'due_date' => ['type' => 'string', 'description' => 'Y-m-d — pass "clear" to remove'],
                'notes' => ['type' => 'string', 'description' => 'Pass "clear" to remove'],
                'branch' => ['type' => 'string', 'description' => 'Branch name/code — "head office"/"company" = company-level'],
                'invoice_discount_type' => ['type' => 'string', 'description' => 'none | fixed | percentage'],
                'invoice_discount_value' => ['type' => 'number'],
                'order_tax' => ['type' => 'string', 'description' => 'Order tax rate name — pass "none"/"clear" to remove'],
                'shipping_address' => ['type' => 'string'],
                'shipping_charges' => ['type' => 'number'],
                'shipping_status' => ['type' => 'string', 'description' => 'pending | in_transit | delivered | cancelled'],
                'delivered_to' => ['type' => 'string'],
                'delivery_person' => ['type' => 'string'],
                'shipping_document' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.order.edit',
            'handler' => 't_update_purchase_order',
        ],
        'delete_purchase_order' => [
            'description' => 'Move a purchase order to the recycle bin — e.g. "delete PO-2026-0007". Safe: unreceived orders soft-delete outright; a received order also reverses its GRNs\' stock and voids the linked journals, and is REFUSED once any received stock has been sold. Deletion is audited and the row stays in the trash. First call previews exactly what will be reversed and issues a confirm_token; wait for explicit user confirmation. Requires purchases.order.delete.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.order.delete',
            'handler' => 't_delete_purchase_order',
        ],
        'receive_purchase_order' => [
            'description' => 'Receive goods against a purchase order — creates a Goods Received Note (GRN) that puts the items into stock and posts the inventory/payable journals. The PO must be ORDERED or PARTIALLY_RECEIVED. To receive the whole delivery ("receive it", "receive everything") call with ONLY po — all remaining quantities are received at the ordered cost and batch numbers/manufacture/expiry dates are auto-generated where needed (they show in the preview). Pass an "items" array only when the user gave real line details (receiving_now ≤ remaining, billed gross_unit_cost, discount, batch_no, mfg_date, expiry_date). NEVER invent those values yourself — the tool generates them deterministically instead; set auto_fill_batches=false only if the user insists on entering real batch labels manually. Optionally record an immediate supplier payment on the receipt. First call previews the receipt and issues a confirm_token — a preview records NOTHING; wait for explicit user confirmation and resend the SAME arguments plus confirm_token. A GRN number in the response is the only proof goods were received — if the reply has no GRN number, nothing was received; say so instead of claiming success. Requires purchases.receive.create.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007"'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Optional — only for partial receipts or when the user gave you the real batch/expiry/cost data. NEVER make these values up. Lines like [{"product":"PRD-0001","receiving_now":500,"gross_unit_cost":12.5,"discount_type":"none","discount_value":0,"batch_no":"B123","mfg_date":"2026-01-01","expiry_date":"2028-01-01"}] — omit this field entirely to receive all remaining at ordered cost'],
                'received_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'supplier_invoice_no' => ['type' => 'string', 'description' => 'Supplier\'s invoice/delivery note number'],
                'notes' => ['type' => 'string'],
                'payment_amount' => ['type' => 'number', 'description' => 'Immediate supplier payment amount — omit for no payment'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | bank_transfer | cheque | mobile_money — required when payment_amount is set'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'payment_reference' => ['type' => 'string'],
                'payment_account_id' => ['type' => 'integer'],
                'auto_fill_batches' => ['type' => 'boolean', 'description' => 'Default true — auto-generate missing batch numbers, manufacture and expiry dates (deterministic placeholders for expiry-tracked products). Set false to require real user-supplied batch data.'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the GRN is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.receive.create',
            'handler' => 't_receive_purchase_order',
        ],
        'list_grns' => [
            'description' => 'List Goods Received Notes (stock receipts) with filters — PO, supplier, GRN/invoice search, received-date range, branch. Returns GRN number, PO, supplier, invoice no, received date, gross/discount/net totals. Requires purchases.completed.view.',
            'parameters' => [
                'po' => ['type' => 'string', 'description' => 'PO number fragment'],
                'supplier' => ['type' => 'string', 'description' => 'Supplier name/code fragment'],
                'search' => ['type' => 'string', 'description' => 'GRN number, supplier invoice, PO or receiver fragment'],
                'date_from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'date_to' => ['type' => 'string', 'description' => 'Y-m-d'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 15'],
            ],
            'permission' => 'purchases.completed.view',
            'handler' => 't_list_grns',
        ],
        'get_grn' => [
            'description' => 'Full detail of ONE Goods Received Note by GRN number (e.g. GRN-2026-0003): PO, supplier, receiver, invoice no, every received line with qty/cost/batch/expiry, totals and linked payments. Requires purchases.completed.view.',
            'parameters' => [
                'grn' => ['type' => 'string', 'required' => true, 'description' => 'GRN number, e.g. "GRN-2026-0003" (a unique fragment works)'],
            ],
            'permission' => 'purchases.completed.view',
            'handler' => 't_get_grn',
        ],
        'delete_grn' => [
            'description' => 'Reverse a Goods Received Note — takes the received units back out of stock, restores the PO\'s outstanding quantities (status can drop back to ORDERED) and voids the receipt\'s accounting journals. REFUSED once any of its stock has been sold. Audited; the GRN row is soft-deleted. First call previews the reversal and issues a confirm_token; wait for explicit user confirmation. Requires purchases.completed.delete.',
            'parameters' => [
                'grn' => ['type' => 'string', 'required' => true, 'description' => 'GRN number, e.g. "GRN-2026-0003"'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.completed.delete',
            'handler' => 't_delete_grn',
        ],
        'list_purchase_payments' => [
            'description' => 'List supplier payments recorded on a purchase order — payment number, date, method, amount, account, who recorded it — plus paid/balance summary. Requires purchases.order.payment.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007"'],
            ],
            'permission' => 'purchases.order.payment',
            'handler' => 't_list_purchase_payments',
        ],
        'record_purchase_payment' => [
            'description' => 'Record a supplier payment against a purchase order — e.g. "pay 50,000 on PO-2026-0007 by bank transfer". Amount is capped at the RECEIVED-value balance due (a PO pays for what arrived, not what was ordered). payment_method is required: cash | bank_transfer | cheque | mobile_money — CASH goes through the caller\'s open drawer. Segregation of duties: the PO\'s creator cannot record its payment unless they hold purchases.manage / purchases.order.manage. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires purchases.order.payment.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number, e.g. "PO-2026-0007"'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Payment amount'],
                'payment_method' => ['type' => 'string', 'required' => true, 'description' => 'cash | bank_transfer | cheque | mobile_money | cash_unlinked'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d, default today'],
                'payment_account_id' => ['type' => 'integer', 'description' => 'Ledger account id — omit for the drawer/account default'],
                'reference_no' => ['type' => 'string', 'description' => 'Bank slip / cheque / M-Pesa reference'],
                'notes' => ['type' => 'string'],
                'client_request_id' => ['type' => 'string', 'description' => 'Unique id — reuse on retry so the payment is not duplicated'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.order.payment',
            'handler' => 't_record_purchase_payment',
        ],
        'update_purchase_payment' => [
            'description' => 'Correct a recorded supplier payment — amount, date, method, account, reference or notes. Only the fields you pass change. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires purchases.order.payment.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number'],
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number, e.g. "PAY-2026-0003" (or its row id)'],
                'amount' => ['type' => 'number'],
                'payment_date' => ['type' => 'string', 'description' => 'Y-m-d'],
                'payment_method' => ['type' => 'string', 'description' => 'cash | bank_transfer | cheque | mobile_money | cash_unlinked'],
                'payment_account_id' => ['type' => 'integer'],
                'reference_no' => ['type' => 'string', 'description' => 'Pass "clear" to remove'],
                'notes' => ['type' => 'string', 'description' => 'Pass "clear" to remove'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.order.payment',
            'handler' => 't_update_purchase_payment',
        ],
        'delete_purchase_payment' => [
            'description' => 'Delete a recorded supplier payment — removes it from the order\'s paid total (balance due rises again) and voids its accounting journal. Audited. First call previews and issues a confirm_token; wait for explicit user confirmation. Requires purchases.order.payment.',
            'parameters' => [
                'po' => ['type' => 'string', 'required' => true, 'description' => 'PO number'],
                'payment' => ['type' => 'string', 'required' => true, 'description' => 'Payment number, e.g. "PAY-2026-0003" (or its row id)'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'purchases.order.payment',
            'handler' => 't_delete_purchase_payment',
        ],
        'supplier_price_history' => [
            'description' => 'Last unit cost actually paid to a supplier per product — prefers GRN-billed cost, falls back to the last ordered cost. The "previous price" hint the order form shows. Use it to sanity-check unit_cost before composing a purchase order. Requires purchases.order.create.',
            'parameters' => [
                'supplier' => ['type' => 'string', 'required' => true, 'description' => 'Supplier name/code fragment'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string'], 'required' => true, 'description' => 'Product names/SKUs — e.g. ["PRD-0001","Paracetamol"]'],
            ],
            'permission' => 'purchases.order.create',
            'handler' => 't_supplier_price_history',
        ],
        'get_purchases_guide' => [
            'description' => 'Complete guide to the Purchases area: purchase order form fields and lifecycle (draft → ordered → partially/fully received), line/invoice discounts, line/order tax, shipping block, GRNs, supplier payments, and which assistant tools cover it.',
            'parameters' => [],
            'permission' => null,
            'handler' => 't_get_purchases_guide',
        ],
    ];

    // ------------------------------------------------------------------
    // Lookups
    // ------------------------------------------------------------------

    private function t_search_products(array $a): array
    {
        $needle = trim((string) ($a['search'] ?? ''));
        $q = Product::query()
            ->with('taxRate:id,name,rate,is_group,is_active')
            ->when(! ($a['include_inactive'] ?? false), fn ($w) => $w->where('is_active', true))
            ->when($needle !== '', fn ($w) => $w->where(fn ($x) => $x
                ->where('name', 'like', "%{$needle}%")
                ->orWhere('sku', 'like', "%{$needle}%")
                ->orWhere('barcode', 'like', "%{$needle}%")))
            ->orderBy('name');
        $rows = $q->limit($this->limit($a, 15))->get();
        if ($rows->isEmpty()) {
            return ['summary' => $needle === '' ? 'No products exist yet.' : "No product matching '{$needle}'."];
        }
        return [
            'summary' => "{$rows->count()} product(s)" . ($needle !== '' ? " matching '{$needle}'" : '') . '.',
            'table' => self::tbl(
                [
                    $this->col('name', 'Product'),
                    $this->col('sku', 'SKU'),
                    $this->col('cost', 'Cost', 'currency'),
                    $this->col('tax', 'Default tax'),
                    $this->col('stock', 'Tracks stock'),
                ],
                $rows->map(fn (Product $p) => [
                    'name' => $p->name . ($p->is_active ? '' : ' (inactive)'),
                    'sku' => $p->sku ?: '—',
                    'cost' => (float) ($p->cost_price ?? 0),
                    'tax' => $p->taxRate ? "{$p->taxRate->name} ({$p->taxRate->effectiveRate()}%)" : '—',
                    'stock' => $p->track_stock ? 'yes' : 'no',
                ])->all()
            ),
        ];
    }

    private function t_search_suppliers(array $a): array
    {
        $needle = trim((string) ($a['search'] ?? ''));
        $rows = Supplier::query()
            ->when($needle !== '', fn ($w) => $w->where(fn ($x) => $x
                ->where('name', 'like', "%{$needle}%")
                ->orWhere('code', 'like', "%{$needle}%")
                ->orWhere('contact_person', 'like', "%{$needle}%")
                ->orWhere('email', 'like', "%{$needle}%")
                ->orWhere('phone', 'like', "%{$needle}%")))
            ->orderBy('name')->limit($this->limit($a, 15))->get();
        if ($rows->isEmpty()) {
            return ['summary' => $needle === '' ? 'No suppliers exist yet.' : "No supplier matching '{$needle}' — check the name or add the supplier on the Suppliers page first."];
        }
        return [
            'summary' => "{$rows->count()} supplier(s)" . ($needle !== '' ? " matching '{$needle}'" : '') . '.',
            'table' => self::tbl(
                [
                    $this->col('name', 'Supplier'),
                    $this->col('code', 'Code'),
                    $this->col('contact', 'Contact'),
                    $this->col('status', 'Status'),
                ],
                $rows->map(fn (Supplier $s) => [
                    'name' => $s->name,
                    'code' => $s->code ?: '—',
                    'contact' => trim(implode('  ', array_filter([$s->contact_person, $s->phone]))) ?: '—',
                    'status' => $s->is_active ? 'active' : 'inactive',
                ])->all()
            ),
        ];
    }

    private function t_list_tax_rates(array $a): array
    {
        $rows = TaxRate::query()->where('is_active', true)->with('subTaxes:id,name,rate,is_active')->orderBy('name')->get();
        if ($rows->isEmpty()) {
            return ['summary' => 'No active tax rates configured for this company.'];
        }
        return [
            'summary' => "{$rows->count()} active tax rate(s).",
            'table' => self::tbl(
                [$this->col('name', 'Rate'), $this->col('effective', 'Effective %', 'number'), $this->col('composition', 'Composition')],
                $rows->map(fn (TaxRate $t) => [
                    'name' => $t->name,
                    'effective' => $t->effectiveRate(),
                    'composition' => $t->is_group
                        ? 'group: ' . $t->subTaxes->where('is_active', true)->map(fn ($s) => "{$s->name} {$s->rate}%")->implode(' + ')
                        : 'single rate',
                ])->all()
            ),
        ];
    }

    // ------------------------------------------------------------------
    // Purchase order reads — replayed through the page's own controller
    // ------------------------------------------------------------------

    private function t_list_purchase_orders(array $a): array
    {
        $params = array_filter([
            'status' => isset($a['status']) ? $this->posCodeList($a['status']) : null,
            'search' => $a['search'] ?? null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);

        if (! empty($a['supplier'])) {
            $supplier = $this->resolveSupplier((string) $a['supplier'], false);
            if (! $supplier) {
                return ['summary' => "No supplier matching '{$a['supplier']}'."];
            }
            $params['supplier_id'] = $supplier->id;
        }

        $res = app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)
            ->index(Request::create('/api/purchase-orders', 'GET', $params));
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => 'Could not list purchase orders: ' . ($body['message'] ?? 'unknown error')];
        }
        $rows = collect($body['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No purchase orders match those filters.'];
        }
        return [
            'summary' => ($body['total'] ?? $rows->count()) . ' purchase order(s) match' . (($body['last_page'] ?? 1) > 1 ? " — showing {$rows->count()} of page {$body['current_page']}/{$body['last_page']}" : '') . '.',
            'table' => self::tbl(
                [
                    $this->col('po', 'PO'),
                    $this->col('supplier', 'Supplier'),
                    $this->col('branch', 'Branch'),
                    $this->col('date', 'Ordered', 'date'),
                    $this->col('expected', 'Expected', 'date'),
                    $this->col('status', 'Status'),
                    $this->col('payment', 'Payment'),
                    $this->col('total', 'Total', 'currency'),
                    $this->col('due', 'Due', 'currency'),
                ],
                $rows->map(fn ($r) => [
                    'po' => $r['po_number'],
                    'supplier' => $r['supplier']['name'] ?? '—',
                    'branch' => $r['branch']['name'] ?? 'Company-level',
                    'date' => $r['order_date'],
                    'expected' => $r['expected_date'] ?? '—',
                    'status' => $this->posLabel($r['status']),
                    'payment' => $this->posLabel($r['payment_status']),
                    'total' => (float) $r['grand_total'],
                    'due' => (float) $r['balance_due'],
                ])->all()
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    private function t_get_purchase_order(array $a): array
    {
        $ref = trim((string) ($a['po'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the PO number — e.g. po="PO-2026-0007".'];
        }
        $po = $this->resolvePurchaseOrder($ref);
        if ($po instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several purchase orders match '{$ref}': " . $po->map(fn ($p) => "{$p->po_number} ({$this->posLabel($p->status)})")->implode(', ') . ' — which one?'];
        }
        if (! $po) {
            return ['summary' => "No purchase order matching '{$ref}' in your visible scope."];
        }

        $res = app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)->show($po);
        $body = $res->getData(true);
        $d = $body['data'] ?? null;
        if (! is_array($d)) {
            return ['summary' => 'Could not load that purchase order.'];
        }

        $items = collect($d['items'] ?? []);
        return [
            'summary' => "{$d['po_number']} — {$this->posLabel($d['status'])} ({$this->posLabel($d['payment_status'])}), supplier " . ($d['supplier']['name'] ?? '—')
                . ", ordered {$d['order_date']}, grand total {$d['grand_total']}, balance due {$d['balance_due']}.",
            'data' => $this->posLabelFields(\Illuminate\Support\Arr::only($d, [
                'po_number', 'status', 'payment_status', 'order_date', 'expected_date', 'due_date', 'notes',
                'gross_subtotal', 'discount_total', 'invoice_discount_type', 'invoice_discount_value', 'invoice_discount_amount',
                'net_subtotal', 'tax_total', 'order_tax_rate', 'order_tax_amount', 'shipping_charges', 'shipping_status',
                'shipping_address', 'delivered_to', 'delivery_person', 'shipping_document',
                'grand_total', 'total_paid', 'balance_due',
            ]), ['status', 'payment_status', 'shipping_status', 'invoice_discount_type']) + [
                'supplier' => $d['supplier']['name'] ?? null,
                'branch' => $d['branch']['name'] ?? 'Company-level',
                'added_by' => $d['creator']['name'] ?? null,
                'grns' => collect($d['grns'] ?? [])->map(fn ($g) => $g['grn_number'])->all(),
            ],
            'table' => self::tbl(
                [
                    $this->col('product', 'Product'),
                    $this->col('qty', 'Ordered', 'number'),
                    $this->col('received', 'Received', 'number'),
                    $this->col('cost', 'Unit cost', 'currency'),
                    $this->col('discount', 'Discount', 'currency'),
                    $this->col('tax', 'Tax %', 'number'),
                    $this->col('total', 'Line total', 'currency'),
                ],
                $items->map(fn ($i) => [
                    'product' => ($i['product']['name'] ?? '#') . (isset($i['product']['sku']) ? " [{$i['product']['sku']}]" : ''),
                    'qty' => (float) $i['ordered_qty'],
                    'received' => (float) $i['received_qty'],
                    'cost' => (float) $i['unit_cost'],
                    'discount' => (float) ($i['discount_amount'] ?? 0),
                    'tax' => (float) ($i['tax_rate'] ?? 0),
                    'total' => (float) $i['line_total'],
                ])->all()
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    // ------------------------------------------------------------------
    // Writes — preview → confirm_token → replay through the real controller
    // ------------------------------------------------------------------

    private function t_create_purchase_order(array $a, $user): array
    {
        $items = $a['items'] ?? [];
        if (is_string($items)) {
            $items = json_decode($items, true) ?? [];
        }
        if (! is_array($items) || $items === []) {
            return ['summary' => 'Tell me the items — e.g. items=[{"product":"PRD-0001","quantity":1000,"unit_cost":12.5}].'];
        }
        if (count($items) > 100) {
            return ['summary' => 'That is over 100 lines — split it into a few purchase orders so each stays reviewable.'];
        }

        // ---- Supplier --------------------------------------------------
        $supplierRef = trim((string) ($a['supplier'] ?? ''));
        if ($supplierRef === '') {
            return ['summary' => 'Which supplier? Give a name or code fragment — e.g. supplier="ABACUS PHARMA".'];
        }
        $supplier = $this->resolveSupplier($supplierRef, true);
        if (is_array($supplier)) {
            return $supplier;   // ambiguity/no-match error payload
        }

        // ---- Status: draft → PENDING, ordered → ORDERED ----------------
        $status = $this->poStatus($a['status'] ?? 'draft');
        if ($status === null) {
            return ['summary' => "Status must be 'draft' (pending — nothing ordered yet) or 'ordered' (committed order)." ];
        }

        // ---- Order-level tax -------------------------------------------
        $orderTax = null;
        $orderTaxRef = trim((string) ($a['order_tax'] ?? ''));
        if ($orderTaxRef !== '') {
            $orderTax = $this->resolveTaxRate($orderTaxRef);
            if (is_array($orderTax)) {
                return $orderTax;
            }
        }

        // ---- Branch ------------------------------------------------------
        $branchId = null;
        $branchRef = trim((string) ($a['branch'] ?? ''));
        if ($branchRef !== '') {
            if (in_array(mb_strtolower($branchRef), self::COMPANY_LEVEL_BRANCH_REFS, true)) {
                $branchId = 0;   // explicit company-level — the form's "Head Office" option
            } else {
                $branch = Branch::query()
                    ->where('is_active', true)
                    ->where(fn ($w) => $w->where('name', 'like', "%{$branchRef}%")->orWhere('code', 'like', "%{$branchRef}%"))
                    ->orderBy('name')->get();
                if ($branch->isEmpty()) {
                    return ['summary' => "No active branch matching '{$branchRef}' — leave it out to use your current working location."];
                }
                if ($branch->count() > 1) {
                    return ['summary' => "Several branches match '{$branchRef}': " . $branch->map(fn ($b) => $b->name)->implode(', ') . ' — which one?'];
                }
                $branchId = $branch->first()->id;
            }
        }

        // ---- Line items --------------------------------------------------
        [$lines, $lineError] = $this->resolvePoLines($items);
        if ($lineError) {
            return $lineError;
        }

        // ---- Header + totals preview (same math the page/controller use)
        $invoiceDiscType = strtoupper(trim((string) ($a['invoice_discount_type'] ?? 'NONE')));
        $invoiceDiscType = in_array($invoiceDiscType, ['NONE', 'FIXED', 'PERCENTAGE'], true) ? $invoiceDiscType : 'NONE';
        $invoiceDiscValue = max(0.0, (float) ($a['invoice_discount_value'] ?? 0));
        if ($invoiceDiscValue > 0 && $invoiceDiscType === 'NONE') {
            $invoiceDiscType = 'FIXED';
        }
        $shippingStatus = $this->posCode($a['shipping_status'] ?? 'PENDING');
        $shippingStatus = in_array($shippingStatus, ['PENDING', 'IN_TRANSIT', 'DELIVERED', 'CANCELLED'], true) ? $shippingStatus : 'PENDING';
        $shippingCharges = max(0.0, (float) ($a['shipping_charges'] ?? 0));

        $tot = $this->poTotals($lines, $invoiceDiscType, $invoiceDiscValue, $orderTax, $shippingCharges);
        $previewLines = $tot['preview_lines'];
        $grandTotal = $tot['grand_total'];

        // Deterministic per user+payload: a retried identical request replays
        // through Idempotent instead of duplicating. A caller-supplied id is
        // namespaced + payload-scoped so a recycled id on DIFFERENT arguments
        // cannot silently replay an unrelated record.
        $reqHash = md5($user->id . '|' . json_encode($lines) . '|' . $supplier->id . '|' . $status
            . '|' . ($a['order_date'] ?? '') . '|' . ($a['expected_date'] ?? '') . '|' . $branchId
            . '|' . $invoiceDiscType . '|' . $invoiceDiscValue . '|' . ($orderTax?->id ?? 0)
            . '|' . $shippingCharges . '|' . ($a['notes'] ?? ''));

        $payload = array_filter([
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-po-' . $reqHash,
            'branch_id' => $branchId,
            'supplier_id' => $supplier->id,
            'order_date' => $a['order_date'] ?? now()->toDateString(),
            'expected_date' => $a['expected_date'] ?? null,
            'due_date' => $a['due_date'] ?? null,
            'notes' => $a['notes'] ?? null,
            'status' => $status,
            'items' => array_map(fn ($l) => \Illuminate\Support\Arr::except($l, ['_product', '_item_tax', '_cost_defaulted']), $lines),
            'invoice_discount_type' => $invoiceDiscType,
            'invoice_discount_value' => $invoiceDiscValue,
            'order_tax_rate_id' => $orderTax?->id,
            'shipping_address' => $a['shipping_address'] ?? null,
            'shipping_charges' => $shippingCharges,
            'shipping_status' => $shippingStatus,
            'delivered_to' => $a['delivered_to'] ?? null,
            'delivery_person' => $a['delivery_person'] ?? null,
            'shipping_document' => $a['shipping_document'] ?? null,
        ], fn ($v) => $v !== null);

        // ---- Confirm gate ----------------------------------------------
        $scope = 'po:' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        $statusLabel = $status === 'ORDERED' ? 'ordered' : 'draft';
        if (! self::confirmTokenValid($a, 'create_purchase_order', $scope, $user)) {
            $defaulted = collect($lines)->filter(fn ($l) => $l['_cost_defaulted'] && $l['unit_cost'] <= 0)->count();
            return [
                'summary' => "PREVIEW ONLY — nothing has been created yet: {$statusLabel} purchase order for {$supplier->name}, " . count($lines)
                    . " line(s), grand total " . round($grandTotal, 4)
                    . " {$this->currency()}" . ($shippingCharges > 0 ? " (incl. shipping {$shippingCharges})" : '')
                    . ($defaulted ? " — {$defaulted} line(s) have NO unit cost (product cost is 0 and none was given)" : '')
                    . '. Show this and ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'supplier' => $supplier->name,
                    'status' => $this->posLabel($status),
                    'gross_subtotal' => round($tot['gross_subtotal'], 4),
                    'line_discounts' => round($tot['discount_total'], 4),
                    'line_tax' => round($tot['tax_total'], 4),
                    'invoice_discount' => round($tot['invoice_discount'], 4),
                    'order_tax' => round($tot['order_tax'], 4),
                    'shipping' => $shippingCharges,
                    'grand_total' => round($grandTotal, 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'create_purchase_order', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [
                        $this->col('product', 'Product'),
                        $this->col('qty', 'Qty', 'number'),
                        $this->col('cost', 'Unit cost', 'currency'),
                        $this->col('discount', 'Discount', 'currency'),
                        $this->col('tax', 'Tax %', 'number'),
                        $this->col('total', 'Line total', 'currency'),
                    ],
                    $previewLines
                ),
            ];
        }

        // ---- Execute: the real create flow ------------------------------
        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)
            ->store(Request::create('/api/purchase-orders', 'POST', $payload)));
        if (is_array($res)) {
            return $res;   // validation/error payload
        }
        $body = $res->getData(true);
        $po = $body['data'] ?? [];
        $poNumber = $po['po_number'] ?? ('#' . ($po['id'] ?? '?'));
        $replayed = ! empty($body['replayed']);

        return array_filter([
            'summary' => ($replayed ? "Already existed — {$poNumber} was created by an earlier identical request (no duplicate). " : "Purchase order {$poNumber} created as {$statusLabel}. ")
                . "Supplier {$supplier->name}, " . count($lines) . " line(s), grand total " . ($po['grand_total'] ?? round($grandTotal, 4)) . " {$this->currency()}."
                . ($status === 'ORDERED' ? ' It is a committed order — stock arrives when it is received (GRN).' : ' Review it on the Purchases page and mark it ordered when ready.'),
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ]);
    }

    private function t_update_purchase_order_status(array $a, $user): array
    {
        $ref = trim((string) ($a['po'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the PO number — e.g. po="PO-2026-0007".'];
        }
        $po = $this->resolvePurchaseOrder($ref);
        if ($po instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several purchase orders match '{$ref}': " . $po->map(fn ($p) => "{$p->po_number} ({$this->posLabel($p->status)})")->implode(', ') . ' — which one?'];
        }
        if (! $po) {
            return ['summary' => "No purchase order matching '{$ref}' in your visible scope."];
        }

        $status = $this->poStatus($a['status'] ?? '');
        if ($status === null) {
            return ['summary' => "Status must be 'draft' or 'ordered' — received and cancelled orders cannot change from here."];
        }
        if (! in_array($po->status, ['PENDING', 'ORDERED'], true)) {
            return ['summary' => "{$po->po_number} is {$this->posLabel($po->status)} — only pending or ordered purchase orders can change status; received/cancelled ones are locked."];
        }
        if ($po->status === $status) {
            return ['summary' => "{$po->po_number} is already {$this->posLabel($status)} — nothing to change."];
        }

        $po->loadMissing('items');
        $scope = 'po-status:' . md5(json_encode([$po->id, $po->status, $status, $po->updated_at?->toISOString()]));
        if (! self::confirmTokenValid($a, 'update_purchase_order_status', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing changed yet: move {$po->po_number} ({$po->supplier?->name}, total {$po->grand_total}) from {$this->posLabel($po->status)} to {$this->posLabel($status)}"
                    . ($status === 'ORDERED' ? ' — a committed order.' : ' — back to draft.')
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'update_purchase_order_status', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        // Rebuild the full form payload so a status flip changes nothing else —
        // the update endpoint rewrites header and lines from the request.
        $payload = array_filter([
            'client_request_id' => 'assist-postat-' . Str::uuid(),
            'branch_id' => $po->branch_id,
            'supplier_id' => $po->supplier_id,
            'order_date' => $po->order_date?->toDateString(),
            'expected_date' => $po->expected_date?->toDateString(),
            'due_date' => $po->due_date?->toDateString(),
            'notes' => $po->notes,
            'status' => $status,
            'items' => $po->items->map(fn ($i) => [
                'product_id' => $i->product_id,
                'ordered_qty' => (float) $i->ordered_qty,
                'unit_cost' => (float) $i->unit_cost,
                'discount_type' => $i->discount_type,
                'discount_value' => (float) $i->discount_value,
                'tax_rate_id' => $i->tax_rate_id,
            ])->all(),
            'invoice_discount_type' => $po->invoice_discount_type,
            'invoice_discount_value' => (float) $po->invoice_discount_value,
            'order_tax_rate_id' => $po->order_tax_rate_id,
            'shipping_address' => $po->shipping_address,
            'shipping_charges' => (float) $po->shipping_charges,
            'shipping_status' => $po->shipping_status,
            'delivered_to' => $po->delivered_to,
            'delivery_person' => $po->delivery_person,
            'shipping_document' => $po->shipping_document,
        ], fn ($v) => $v !== null);
        $payload['items'] = $payload['items'] ?? [];

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)
            ->update(Request::create("/api/purchase-orders/{$po->id}", 'PUT', $payload), $po));
        if (is_array($res)) {
            return $res;
        }
        return [
            'summary' => "{$po->po_number} is now {$this->posLabel($status)}.",
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    /**
     * Full edit of a PENDING/ORDERED purchase order: every field merges over
     * the stored state — nothing is changed unless the arg is passed (except
     * "items", which replaces the whole line set by design).
     */
    private function t_update_purchase_order(array $a, $user): array
    {
        $ref = trim((string) ($a['po'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the PO to edit — e.g. po="PO-2026-0007".'];
        }
        $po = $this->resolvePurchaseOrder($ref);
        if ($po instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several purchase orders match '{$ref}': " . $po->map(fn ($p) => "{$p->po_number} ({$this->posLabel($p->status)})")->implode(', ') . ' — which one?'];
        }
        if (! $po) {
            return ['summary' => "No purchase order matching '{$ref}' in your visible scope."];
        }
        if (! in_array($po->status, ['PENDING', 'ORDERED'], true)) {
            return ['summary' => "{$po->po_number} is {$this->posLabel($po->status)} — only pending or ordered orders can be edited; a receipt (GRN) locks the order."];
        }

        $changes = [];

        // ---- Supplier ---------------------------------------------------
        $supplier = $po->supplier;
        if (isset($a['supplier']) && trim((string) $a['supplier']) !== '') {
            $resolved = $this->resolveSupplier((string) $a['supplier'], true);
            if (is_array($resolved)) {
                return $resolved;
            }
            if ((int) $resolved->id !== (int) $po->supplier_id) {
                $changes[] = "supplier {$po->supplier?->name} → {$resolved->name}";
            }
            $supplier = $resolved;
        }

        // ---- Status -----------------------------------------------------
        $status = $po->status;
        if (isset($a['status']) && trim((string) $a['status']) !== '') {
            $status = $this->poStatus($a['status']);
            if ($status === null) {
                return ['summary' => "Status must be 'draft' or 'ordered'."];
            }
            if ($status !== $po->status) {
                $changes[] = "status {$this->posLabel($po->status)} → {$this->posLabel($status)}";
            }
        }

        // ---- Order tax ----------------------------------------------------
        $orderTax = $po->order_tax_rate_id ? TaxRate::find($po->order_tax_rate_id) : null;
        if (array_key_exists('order_tax', $a)) {
            $taxRef = trim((string) $a['order_tax']);
            if (in_array(mb_strtolower($taxRef), ['none', 'clear', 'remove', '0'], true)) {
                $orderTax = null;
                if ($po->order_tax_rate_id) {
                    $changes[] = "order tax {$po->order_tax_rate}% → none";
                }
            } elseif ($taxRef !== '') {
                $orderTax = $this->resolveTaxRate($taxRef);
                if (is_array($orderTax)) {
                    return $orderTax;
                }
                if ((int) $orderTax->id !== (int) $po->order_tax_rate_id) {
                    $changes[] = "order tax → {$orderTax->name} ({$orderTax->effectiveRate()}%)";
                }
            }
        }

        // ---- Branch -------------------------------------------------------
        $branchId = $po->branch_id;
        if (isset($a['branch']) && trim((string) $a['branch']) !== '') {
            $branchRef = trim((string) $a['branch']);
            if (in_array(mb_strtolower($branchRef), self::COMPANY_LEVEL_BRANCH_REFS, true)) {
                $branchId = 0;
                if ($po->branch_id !== null) {
                    $changes[] = 'branch → company level (Head Office)';
                }
            } else {
                $branch = Branch::query()->where('is_active', true)
                    ->where(fn ($w) => $w->where('name', 'like', "%{$branchRef}%")->orWhere('code', 'like', "%{$branchRef}%"))
                    ->orderBy('name')->get();
                if ($branch->isEmpty()) {
                    return ['summary' => "No active branch matching '{$branchRef}'."];
                }
                if ($branch->count() > 1) {
                    return ['summary' => "Several branches match '{$branchRef}': " . $branch->map(fn ($b) => $b->name)->implode(', ') . ' — which one?'];
                }
                $branchId = $branch->first()->id;
                if ((int) $branchId !== (int) $po->branch_id) {
                    $changes[] = "branch → {$branch->first()->name}";
                }
            }
        }

        // ---- Line items -----------------------------------------------------
        if (isset($a['items'])) {
            $items = $a['items'];
            if (is_string($items)) {
                $items = json_decode($items, true) ?? [];
            }
            if (! is_array($items) || $items === []) {
                return ['summary' => 'items must list the lines to keep — pass every line that should remain (it replaces the whole set).'];
            }
            if (count($items) > 100) {
                return ['summary' => 'That is over 100 lines — split the order.'];
            }
            [$lines, $lineError] = $this->resolvePoLines($items);
            if ($lineError) {
                return $lineError;
            }
            $oldSig = $po->items->map(fn ($i) => "{$i->product_id}:{$i->ordered_qty}:{$i->unit_cost}")->sort()->implode('|');
            $newSig = collect($lines)->map(fn ($l) => "{$l['product_id']}:{$l['ordered_qty']}:{$l['unit_cost']}")->sort()->implode('|');
            if ($oldSig !== $newSig) {
                $changes[] = 'line items (' . $po->items->count() . ' → ' . count($lines) . ')';
            }
        } else {
            // Keep the existing lines — same payload shape the controller writes.
            $lines = $po->items->map(fn ($i) => [
                '_product' => $i->product,
                '_item_tax' => $i->tax_rate_id ? TaxRate::find($i->tax_rate_id) : null,
                '_cost_defaulted' => false,
                'product_id' => $i->product_id,
                'ordered_qty' => (float) $i->ordered_qty,
                'unit_cost' => (float) $i->unit_cost,
                'discount_type' => $i->discount_type,
                'discount_value' => (float) $i->discount_value,
                'tax_rate_id' => $i->tax_rate_id,
            ])->all();
        }

        // ---- Nullable text/date fields — "clear" removes, absent keeps ----
        $merged = function (string $key, $current) use ($a, &$changes) {
            if (! array_key_exists($key, $a)) {
                return $current;
            }
            $v = $a[$key];
            if (is_string($v) && in_array(mb_strtolower(trim($v)), ['clear', 'remove', 'none'], true)) {
                $v = null;
            }
            if ((string) $v !== (string) $current) {
                $changes[] = $key;
            }
            return $v;
        };
        $orderDate = $merged('order_date', $po->order_date?->toDateString()) ?: $po->order_date?->toDateString();
        $expectedDate = $merged('expected_date', $po->expected_date?->toDateString());
        $dueDate = $merged('due_date', $po->due_date?->toDateString());
        $notes = $merged('notes', $po->notes);
        $shippingAddress = $merged('shipping_address', $po->shipping_address);
        $deliveredTo = $merged('delivered_to', $po->delivered_to);
        $deliveryPerson = $merged('delivery_person', $po->delivery_person);
        $shippingDocument = $merged('shipping_document', $po->shipping_document);

        // ---- Invoice discount / shipping ----------------------------------
        $invoiceDiscType = isset($a['invoice_discount_type'])
            ? (in_array(strtoupper((string) $a['invoice_discount_type']), ['NONE', 'FIXED', 'PERCENTAGE'], true)
                ? strtoupper((string) $a['invoice_discount_type']) : 'NONE')
            : $po->invoice_discount_type;
        $invoiceDiscValue = isset($a['invoice_discount_value'])
            ? max(0.0, (float) $a['invoice_discount_value'])
            : (float) $po->invoice_discount_value;
        if ($invoiceDiscValue > 0 && $invoiceDiscType === 'NONE') {
            $invoiceDiscType = 'FIXED';
        }
        if ($invoiceDiscType !== $po->invoice_discount_type || (float) $invoiceDiscValue !== (float) $po->invoice_discount_value) {
            $changes[] = 'invoice discount';
        }
        $shippingStatus = isset($a['shipping_status'])
            ? (in_array(strtoupper((string) $a['shipping_status']), ['PENDING', 'IN_TRANSIT', 'DELIVERED', 'CANCELLED'], true)
                ? $this->posCode($a['shipping_status']) : 'PENDING')
            : ($po->shipping_status ?? 'PENDING');
        $shippingCharges = isset($a['shipping_charges'])
            ? max(0.0, (float) $a['shipping_charges'])
            : (float) ($po->shipping_charges ?? 0);
        if ($shippingStatus !== $po->shipping_status || (float) $shippingCharges !== (float) $po->shipping_charges) {
            $changes[] = 'shipping';
        }

        $tot = $this->poTotals($lines, $invoiceDiscType, $invoiceDiscValue, $orderTax, $shippingCharges);

        $payload = array_filter([
            'branch_id' => $branchId,
            'supplier_id' => $supplier?->id ?? $po->supplier_id,
            'order_date' => $orderDate,
            'expected_date' => $expectedDate,
            'due_date' => $dueDate,
            'notes' => $notes,
            'status' => $status,
            'items' => array_map(fn ($l) => \Illuminate\Support\Arr::except($l, ['_product', '_item_tax', '_cost_defaulted']), $lines),
            'invoice_discount_type' => $invoiceDiscType,
            'invoice_discount_value' => $invoiceDiscValue,
            'order_tax_rate_id' => $orderTax?->id,
            'shipping_address' => $shippingAddress,
            'shipping_charges' => $shippingCharges,
            'shipping_status' => $shippingStatus,
            'delivered_to' => $deliveredTo,
            'delivery_person' => $deliveryPerson,
            'shipping_document' => $shippingDocument,
        ], fn ($v) => $v !== null);
        // order_tax_rate_id must ride explicitly — the controller keeps the
        // stored tax when the key is ABSENT, so clearing needs a null.
        $payload['order_tax_rate_id'] = $orderTax?->id;

        if (! $changes) {
            return ['summary' => "Nothing to change on {$po->po_number} — the values you gave match what is already stored."];
        }

        $scope = 'po-update:' . md5(json_encode($payload) . $po->id);
        if (! self::confirmTokenValid($a, 'update_purchase_order', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: {$po->po_number}: " . implode(', ', $changes)
                    . " — new grand total " . round($tot['grand_total'], 4) . " {$this->currency()}"
                    . " (was {$po->grand_total}). Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'po_number' => $po->po_number,
                    'changes' => $changes,
                    'grand_total' => round($tot['grand_total'], 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'update_purchase_order', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [$this->col('product', 'Product'), $this->col('qty', 'Qty', 'number'), $this->col('cost', 'Unit cost', 'currency'),
                        $this->col('discount', 'Discount', 'currency'), $this->col('tax', 'Tax %', 'number'), $this->col('total', 'Line total', 'currency')],
                    $tot['preview_lines']
                ),
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)
            ->update(Request::create("/api/purchase-orders/{$po->id}", 'PUT', $payload), $po));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $updated = $body['data'] ?? [];
        return [
            'summary' => "{$po->po_number} updated — " . implode(', ', $changes)
                . ". Grand total now " . ($updated['grand_total'] ?? round($tot['grand_total'], 4)) . " {$this->currency()}.",
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    private function t_delete_purchase_order(array $a, $user): array
    {
        $ref = trim((string) ($a['po'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the PO to delete — e.g. po="PO-2026-0007".'];
        }
        $po = $this->resolvePurchaseOrder($ref);
        if ($po instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several purchase orders match '{$ref}': " . $po->map(fn ($p) => "{$p->po_number} ({$this->posLabel($p->status)})")->implode(', ') . ' — which one?'];
        }
        if (! $po) {
            return ['summary' => "No purchase order matching '{$ref}' in your visible scope."];
        }

        $po->loadMissing(['items', 'grns']);
        $receivedLines = $po->items->where('received_qty', '>', 0)->count();
        $reversalNote = ($po->grns->isNotEmpty() || $receivedLines)
            ? " Its {$po->grns->count()} GRN(s) will be reversed (stock comes back out, journals voided) — this is REFUSED if any received stock was already sold."
            : ' No stock was received, so nothing needs reversing.';

        $scope = 'po-delete:' . md5($po->id . $po->updated_at?->toISOString());
        if (! self::confirmTokenValid($a, 'delete_purchase_order', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: delete {$po->po_number} ({$po->supplier?->name}, {$this->posLabel($po->status)}, "
                    . count($po->items) . " line(s), grand total {$po->grand_total} {$this->currency()})."
                    . $reversalNote . ' The order moves to the recycle bin and stays on record there.'
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'po_number' => $po->po_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'delete_purchase_order', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)
            ->destroy($po));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        return ['summary' => ($body['message'] ?? "{$po->po_number} moved to the recycle bin.")];
    }

    // ------------------------------------------------------------------
    // Receiving — GRN create/read/reverse replayed through the real
    // GoodsReceivedNoteController (stock + journals + PO status roll-up).
    // ------------------------------------------------------------------

    private function t_receive_purchase_order(array $a, $user): array
    {
        $ref = trim((string) ($a['po'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the PO to receive against — e.g. po="PO-2026-0007".'];
        }
        $po = $this->resolvePurchaseOrder($ref);
        if ($po instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several purchase orders match '{$ref}': " . $po->map(fn ($p) => "{$p->po_number} ({$this->posLabel($p->status)})")->implode(', ') . ' — which one?'];
        }
        if (! $po) {
            return ['summary' => "No purchase order matching '{$ref}' in your visible scope."];
        }
        if (! in_array($po->status, ['ORDERED', 'PARTIALLY_RECEIVED'], true)) {
            return ['summary' => $po->status === 'PENDING'
                ? "{$po->po_number} is still a draft — mark it ordered first (update_purchase_order_status), then receive."
                : "{$po->po_number} is {$this->posLabel($po->status)} — nothing left to receive."];
        }

        $po->loadMissing('items.product:id,name,sku,lot_batch_tracking,expiry_tracking,track_stock');

        // ---- Resolve which lines are being received -----------------------
        $items = $a['items'] ?? null;
        if (is_string($items)) {
            $items = json_decode($items, true) ?? null;
        }
        $grnItems = [];
        $unresolved = [];
        if ($items === null) {
            // Default: receive everything outstanding at the ordered terms.
            foreach ($po->items as $line) {
                $remaining = (float) $line->ordered_qty - (float) $line->received_qty;
                if ($remaining <= 0) {
                    continue;
                }
                $grnItems[] = [
                    '_line' => $line,
                    'po_item_id' => $line->id,
                    'product_id' => $line->product_id,
                    'receiving_now' => $remaining,
                    'gross_unit_cost' => (float) $line->unit_cost,
                    'discount_type' => $line->discount_type,
                    'discount_value' => (float) $line->discount_value,
                    'batch_no' => null, 'mfg_date' => null, 'expiry_date' => null,
                ];
            }
            if (! $grnItems) {
                return ['summary' => "Every line on {$po->po_number} is already fully received."];
            }
        } else {
            foreach (array_values((array) $items) as $i => $line) {
                $line = is_array($line) ? $line : [];
                $label = trim((string) ($line['product'] ?? $line['name'] ?? $line['sku'] ?? $line['po_item_id'] ?? ''));
                $poLine = null;
                if (is_numeric($label) && ($cand = $po->items->firstWhere('id', (int) $label))) {
                    $poLine = $cand;
                } else {
                    $candidates = $po->items->filter(fn ($pi) => $pi->product
                        && (mb_strtolower((string) $pi->product->sku) === mb_strtolower($label)
                            || mb_strtolower((string) ($pi->product->barcode ?? '')) === mb_strtolower($label)
                            || mb_stripos($pi->product->name, $label) !== false));
                    if ($candidates->count() === 1) {
                        $poLine = $candidates->first();
                    } elseif ($candidates->count() > 1) {
                        $unresolved[] = "'{$label}' matches several lines on this order — give the SKU or po_item_id";
                        continue;
                    }
                }
                if (! $poLine) {
                    $unresolved[] = "line " . ($i + 1) . " ('{$label}' is not a product on {$po->po_number})";
                    continue;
                }
                $receiving = (float) ($line['receiving_now'] ?? $line['quantity'] ?? $line['qty'] ?? 0);
                $remaining = (float) $poLine->ordered_qty - (float) $poLine->received_qty;
                if ($receiving <= 0) {
                    $unresolved[] = "'{$poLine->product->name}' (receiving_now must be positive)";
                    continue;
                }
                if ($receiving > $remaining + 0.0001) {
                    $unresolved[] = "'{$poLine->product->name}' — receiving {$receiving} but only {$remaining} outstanding";
                    continue;
                }
                $discType = strtoupper(trim((string) ($line['discount_type'] ?? $poLine->discount_type)));
                $discType = in_array($discType, ['NONE', 'FIXED', 'PERCENTAGE'], true) ? $discType : 'NONE';
                $grnItems[] = [
                    '_line' => $poLine,
                    'po_item_id' => $poLine->id,
                    'product_id' => $poLine->product_id,
                    'receiving_now' => $receiving,
                    'gross_unit_cost' => isset($line['gross_unit_cost']) && is_numeric($line['gross_unit_cost'])
                        ? max(0.0, (float) $line['gross_unit_cost']) : (float) $poLine->unit_cost,
                    'discount_type' => $discType,
                    'discount_value' => max(0.0, (float) ($line['discount_value'] ?? $poLine->discount_value)),
                    'batch_no' => $line['batch_no'] ?? null,
                    'mfg_date' => $line['mfg_date'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                ];
            }
        }

        $receivedDate = $a['received_date'] ?? now()->toDateString();

        // Auto-fill missing batch/mfg/expiry — the model must never invent
        // these, so the tool generates deterministic placeholders instead.
        // Deterministic per request: preview and confirm produce identical
        // values, keeping the confirm-token scope and idempotency key stable.
        $autoFill = filter_var($a['auto_fill_batches'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $generatedAny = false;
        if ($autoFill) {
            foreach ($grnItems as $i => &$gi) {
                $product = $gi['_line']->product;
                if (empty($gi['batch_no'])) {
                    $bSeed = crc32($user->id . '|' . $po->id . '|' . $gi['po_item_id'] . '|' . $gi['receiving_now'] . '|' . $receivedDate);
                    $gi['batch_no'] = 'B' . substr(preg_replace('/\D/', '', (string) $po->po_number) . '0000', -4)
                        . '-' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT)
                        . '-' . strtoupper(substr(dechex($bSeed), 0, 4));
                    $gi['_gen'][] = 'batch_no';
                    $generatedAny = true;
                }
                if ($product && $product->expiry_tracking && (empty($gi['mfg_date']) || empty($gi['expiry_date']))) {
                    $dSeed = crc32($user->id . '|' . $po->id . '|' . $gi['po_item_id'] . '|d|' . $receivedDate);
                    $mfg = empty($gi['mfg_date'])
                        ? \Carbon\Carbon::parse($receivedDate)->subMonths(3 + $dSeed % 10)->subDays($dSeed % 25)
                        : \Carbon\Carbon::parse($gi['mfg_date']);
                    if (empty($gi['mfg_date'])) {
                        $gi['mfg_date'] = $mfg->toDateString();
                        $gi['_gen'][] = 'mfg_date';
                    }
                    if (empty($gi['expiry_date'])) {
                        // 24–48 months after MFG — comfortably future, never past.
                        $gi['expiry_date'] = $mfg->copy()->addMonths(24 + $dSeed % 24)->toDateString();
                        $gi['_gen'][] = 'expiry_date';
                    }
                    $generatedAny = true;
                }
            }
            unset($gi);
        }

        // Expiry-tracked products cannot land undated stock — flag it before
        // the preview so the model asks for the date rather than eating a 422.
        foreach ($grnItems as $gi) {
            $product = $gi['_line']->product;
            if ($product && $product->expiry_tracking && empty($gi['expiry_date'])) {
                $unresolved[] = "'{$product->name}' tracks expiry — an expiry_date is required (or enable auto_fill_batches)";
            }
        }
        if ($unresolved) {
            return ['summary' => 'Cannot receive: ' . implode('; ', $unresolved) . '.'];
        }

        // ---- Optional immediate payment ------------------------------------
        $payment = null;
        $payAmount = isset($a['payment_amount']) && is_numeric($a['payment_amount']) ? (float) $a['payment_amount'] : 0.0;
        if ($payAmount > 0) {
            $method = $this->poPaymentMethod((string) ($a['payment_method'] ?? ''));
            if ($method === null) {
                return ['summary' => 'A payment needs a method — cash, bank transfer, cheque or mobile money.'];
            }
            $payment = [
                'enabled' => true,
                'method' => $method,
                'amount' => $payAmount,
                'date' => $a['payment_date'] ?? now()->toDateString(),
                'reference_no' => $a['payment_reference'] ?? null,
                'payment_account_id' => $a['payment_account_id'] ?? null,
            ];
        }

        $estNet = 0.0;
        $previewLines = [];
        foreach ($grnItems as $gi) {
            $gross = $gi['receiving_now'] * $gi['gross_unit_cost'];
            $disc = $gi['discount_type'] === 'PERCENTAGE' ? min($gross, $gross * $gi['discount_value'] / 100)
                : ($gi['discount_type'] === 'FIXED' ? min($gross, $gi['discount_value']) : 0.0);
            $estNet += $gross - $disc;
            $previewLines[] = [
                'product' => "{$gi['_line']->product->name} [{$gi['_line']->product->sku}]",
                'receiving' => $gi['receiving_now'],
                'remaining_after' => max(0.0, (float) $gi['_line']->ordered_qty - (float) $gi['_line']->received_qty - $gi['receiving_now']),
                'cost' => $gi['gross_unit_cost'],
                'discount' => $disc,
                'batch' => ($gi['batch_no'] ?: '—') . (in_array('batch_no', $gi['_gen'] ?? [], true) ? ' (auto)' : ''),
                'expiry' => ($gi['expiry_date'] ?: '—') . (in_array('expiry_date', $gi['_gen'] ?? [], true) ? ' (auto)' : ''),
            ];
        }

        // Idempotency binds to the request AS PHRASED — "receive 5" and
        // "receive the rest" normalize to the same payload but are two
        // distinct intents; a genuine retry repeats identical args. A caller-
        // supplied id is payload-scoped so recycling it can't false-replay.
        $reqHash = md5($user->id . '|' . $ref . '|' . json_encode($a['items'] ?? null)
            . '|' . $receivedDate . '|' . json_encode($payment) . '|' . ($a['notes'] ?? ''));

        $payload = array_filter([
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-grn-' . $reqHash,
            'purchase_order_id' => $po->id,
            'supplier_id' => $po->supplier_id,
            'supplier_invoice_no' => $a['supplier_invoice_no'] ?? null,
            'received_date' => $receivedDate,
            'notes' => $a['notes'] ?? null,
            'items' => array_map(fn ($g) => \Illuminate\Support\Arr::except($g, ['_line', '_gen']), $grnItems),
            'payment' => $payment,
        ], fn ($v) => $v !== null);

        $scope = 'po-receive:' . md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'receive_purchase_order', $scope, $user)) {
            $fully = $po->items->every(function ($l) use ($grnItems) {
                $receiving = (float) ((collect($grnItems)->firstWhere('po_item_id', $l->id) ?: [])['receiving_now'] ?? 0);
                return (float) $l->received_qty + $receiving >= (float) $l->ordered_qty;
            });
            return [
                'summary' => "PREVIEW ONLY — nothing has been received yet: receive " . count($grnItems) . " line(s) on {$po->po_number} ({$po->supplier?->name})"
                    . " — est. received value " . round($estNet, 4) . " {$this->currency()}, dated {$receivedDate}"
                    . ($fully ? ' — this completes the order (FULLY_RECEIVED)' : ' — the order stays PARTIALLY_RECEIVED')
                    . ($payment ? "; plus an immediate {$this->posLabel($payment['method'])} payment of {$payAmount}" : '')
                    . ($generatedAny ? '. Batch/expiry values marked below were auto-generated because none were supplied' : '')
                    . '. Stock and journals post on confirm. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'po_number' => $po->po_number,
                    'lines' => count($grnItems),
                    'est_received_value' => round($estNet, 4),
                    'completes_order' => $fully,
                    'auto_generated_batch_data' => $generatedAny,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'receive_purchase_order', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
                'table' => self::tbl(
                    [$this->col('product', 'Product'), $this->col('receiving', 'Receiving', 'number'),
                        $this->col('remaining_after', 'Left after', 'number'), $this->col('cost', 'Billed cost', 'currency'),
                        $this->col('discount', 'Discount', 'currency'), $this->col('batch', 'Batch'), $this->col('expiry', 'Expiry', 'date')],
                    $previewLines
                ),
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\GoodsReceivedNoteController::class)
            ->store(Request::create('/api/grns', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $grn = $body['data'] ?? [];
        $replayed = ! empty($body['replayed']);
        $po->refresh();
        return [
            'summary' => ($replayed ? "Already received — {$grn['grn_number']} was created by an earlier identical request (no duplicate). " : "{$grn['grn_number']} recorded against {$po->po_number}. ")
                . "Stock is in; the order is now {$this->posLabel($po->status)}."
                . (! empty($grn['payments']) ? ' The immediate payment was posted too.' : ''),
            'data' => [
                'grn_number' => $grn['grn_number'] ?? null,
                'po_number' => $po->po_number,
                'po_status' => $this->posLabel($po->status),
                'replayed' => $replayed,
            ],
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    private function t_list_grns(array $a): array
    {
        $params = array_filter([
            'search' => $a['search'] ?? null,
            'date_from' => $a['date_from'] ?? null,
            'date_to' => $a['date_to'] ?? null,
            'per_page' => $this->limit($a, 15),
        ], fn ($v) => $v !== null);
        if (! empty($a['po'])) {
            $po = $this->resolvePurchaseOrder((string) $a['po']);
            if ($po instanceof PurchaseOrder) {
                $params['purchase_order_id'] = $po->id;
            }
        }
        if (! empty($a['supplier'])) {
            $supplier = $this->resolveSupplier((string) $a['supplier'], false);
            if ($supplier) {
                $params['supplier_id'] = $supplier->id;
            }
        }
        $res = app(\App\Http\Controllers\POSbot\GoodsReceivedNoteController::class)
            ->index(Request::create('/api/grns', 'GET', $params));
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            return ['summary' => 'Could not list GRNs: ' . ($body['message'] ?? 'unknown error')];
        }
        $rows = collect($body['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No goods received notes match those filters.'];
        }
        return [
            'summary' => ($body['total'] ?? $rows->count()) . ' GRN(s) match.',
            'table' => self::tbl(
                [$this->col('grn', 'GRN'), $this->col('po', 'PO'), $this->col('supplier', 'Supplier'),
                    $this->col('invoice', 'Supplier invoice'), $this->col('received', 'Received', 'date'),
                    $this->col('gross', 'Gross', 'currency'), $this->col('net', 'Net', 'currency'),
                    $this->col('by', 'Received by')],
                $rows->map(fn ($r) => [
                    'grn' => $r['grn_number'],
                    'po' => $r['purchase_order']['po_number'] ?? '—',
                    'supplier' => $r['supplier']['name'] ?? '—',
                    'invoice' => $r['supplier_invoice_no'] ?: '—',
                    'received' => $r['received_date'],
                    'gross' => (float) $r['total_gross_amount'],
                    'net' => (float) $r['total_net_amount'],
                    'by' => $r['receiver']['name'] ?? '—',
                ])->all()
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    private function t_get_grn(array $a): array
    {
        $ref = trim((string) ($a['grn'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the GRN number — e.g. grn="GRN-2026-0003".'];
        }
        $grn = \App\Models\POSbot\GoodsReceivedNote::query()
            ->whereRaw('LOWER(grn_number) = ?', [mb_strtolower($ref)])->first()
            ?? \App\Models\POSbot\GoodsReceivedNote::where('grn_number', 'like', "%{$ref}%")->limit(3)->get();
        if ($grn instanceof \Illuminate\Support\Collection) {
            if ($grn->isEmpty()) {
                return ['summary' => "No GRN matching '{$ref}'."];
            }
            if ($grn->count() > 1) {
                return ['summary' => "Several GRNs match '{$ref}': " . $grn->map(fn ($g) => $g->grn_number)->implode(', ') . ' — which one?'];
            }
            $grn = $grn->first();
        }
        if (! $grn) {
            return ['summary' => "No GRN matching '{$ref}'."];
        }

        $res = app(\App\Http\Controllers\POSbot\GoodsReceivedNoteController::class)->show($grn);
        $d = $res->getData(true)['data'] ?? null;
        if (! is_array($d)) {
            return ['summary' => 'Could not load that GRN.'];
        }
        return [
            'summary' => "{$d['grn_number']} — received {$d['received_date']} from " . ($d['supplier']['name'] ?? '—')
                . " against " . ($d['purchase_order']['po_number'] ?? '—')
                . ", net " . ($d['total_net_amount'] ?? 0) . " {$this->currency()}.",
            'data' => \Illuminate\Support\Arr::only($d, [
                'grn_number', 'received_date', 'supplier_invoice_no', 'total_gross_amount',
                'total_discount_amount', 'total_net_amount', 'notes',
            ]) + [
                'supplier' => $d['supplier']['name'] ?? null,
                'po' => $d['purchase_order']['po_number'] ?? null,
                'received_by' => $d['receiver']['name'] ?? null,
                'payments' => collect($d['payments'] ?? [])->map(fn ($p) => $this->posLabelFields(
                    \Illuminate\Support\Arr::only($p, ['payment_no', 'payment_date', 'amount', 'payment_method']),
                    ['payment_method']
                ))->all(),
            ],
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('qty', 'Received', 'number'),
                    $this->col('cost', 'Unit cost', 'currency'), $this->col('net', 'Net cost', 'currency'),
                    $this->col('batch', 'Batch'), $this->col('expiry', 'Expiry', 'date')],
                collect($d['items'] ?? [])->map(fn ($i) => [
                    'product' => ($i['product']['name'] ?? '#') . (isset($i['product']['sku']) ? " [{$i['product']['sku']}]" : ''),
                    'qty' => (float) $i['quantity_received'],
                    'cost' => (float) ($i['gross_unit_cost'] ?? $i['unit_cost'] ?? 0),
                    'net' => (float) ($i['net_unit_cost'] ?? 0),
                    'batch' => $i['batch_no'] ?: '—',
                    'expiry' => $i['expiry_date'] ?: '—',
                ])->all()
            ),
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    private function t_delete_grn(array $a, $user): array
    {
        $ref = trim((string) ($a['grn'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Give me the GRN to reverse — e.g. grn="GRN-2026-0003".'];
        }
        $grn = \App\Models\POSbot\GoodsReceivedNote::query()
            ->whereRaw('LOWER(grn_number) = ?', [mb_strtolower($ref)])->first();
        if (! $grn) {
            return ['summary' => "No GRN matching '{$ref}'."];
        }
        $grn->loadMissing(['items', 'purchaseOrder', 'supplier']);

        $scope = 'grn-delete:' . md5($grn->id . $grn->updated_at?->toISOString());
        if (! self::confirmTokenValid($a, 'delete_grn', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing reversed yet: reverse {$grn->grn_number} (PO {$grn->purchaseOrder?->po_number}, "
                    . "{$grn->supplier?->name}, {$grn->items->count()} line(s), net {$grn->total_net_amount} {$this->currency()})"
                    . ' — its stock comes back out, the order\'s received quantities are restored and the receipt\'s journals are voided.'
                    . ' REFUSED if any of this stock was already sold. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'grn_number' => $grn->grn_number,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'delete_grn', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\GoodsReceivedNoteController::class)->destroy($grn));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $poStatus = $grn->purchaseOrder?->fresh()->status;
        return ['summary' => ($body['message'] ?? "{$grn->grn_number} reversed and removed.") . ($poStatus ? " The order is now {$this->posLabel($poStatus)}." : '')];
    }

    // ------------------------------------------------------------------
    // Supplier payments — replayed through PurchasePaymentController
    // (balance caps, SoD, drawer gating, journals, idempotency all inside).
    // ------------------------------------------------------------------

    private function t_list_purchase_payments(array $a): array
    {
        $po = $this->resolvePurchaseOrder(trim((string) ($a['po'] ?? '')));
        if (! $po instanceof PurchaseOrder) {
            return ['summary' => $po instanceof \Illuminate\Support\Collection
                ? "Several purchase orders match '{$a['po']}': " . $po->map(fn ($p) => $p->po_number)->implode(', ') . ' — which one?'
                : 'Give me the PO number — e.g. po="PO-2026-0007".'];
        }
        $res = app(\App\Http\Controllers\POSbot\PurchasePaymentController::class)->index($po);
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        $s = $body['summary'] ?? [];
        return [
            'summary' => "{$po->po_number}: " . count($rows) . " payment(s) — paid " . ($s['total_paid'] ?? $po->total_paid)
                . ", balance due " . ($s['balance_due'] ?? $po->balance_due) . " {$this->currency()}.",
            'data' => $this->posLabelFields($s, ['payment_status', 'status', 'payment_method']),
            'table' => self::tbl(
                [$this->col('no', 'Payment'), $this->col('date', 'Date', 'date'), $this->col('method', 'Method'),
                    $this->col('amount', 'Amount', 'currency'), $this->col('ref', 'Reference'), $this->col('by', 'Recorded by')],
                $rows->map(fn ($p) => [
                    'no' => $p['payment_no'],
                    'date' => $p['payment_date'],
                    'method' => $this->posLabel($p['payment_method']),
                    'amount' => (float) $p['amount'],
                    'ref' => $p['reference_no'] ?: '—',
                    'by' => $p['creator']['name'] ?? '—',
                ])->all()
            ),
        ];
    }

    private function t_record_purchase_payment(array $a, $user): array
    {
        $po = $this->resolvePurchaseOrder(trim((string) ($a['po'] ?? '')));
        if (! $po instanceof PurchaseOrder) {
            return ['summary' => $po instanceof \Illuminate\Support\Collection
                ? "Several purchase orders match '{$a['po']}': " . $po->map(fn ($p) => $p->po_number)->implode(', ') . ' — which one?'
                : 'Give me the PO number — e.g. po="PO-2026-0007".'];
        }
        $amount = isset($a['amount']) && is_numeric($a['amount']) ? (float) $a['amount'] : 0.0;
        if ($amount <= 0) {
            return ['summary' => 'Amount must be positive — e.g. amount=50000.'];
        }
        $method = $this->poPaymentMethod((string) ($a['payment_method'] ?? ''));
        if ($method === null) {
            return ['summary' => 'method must be cash, bank transfer, cheque, mobile money or cash unlinked.'];
        }

        // Mirror the controller's early guards so the preview is honest.
        $balance = max(0, round((float) PurchaseOrder::receivedValueFor($po->id) - (float) $po->total_paid, 4));
        if ($amount > $balance + 0.01) {
            return ['summary' => "That exceeds the balance due — {$po->po_number} owes {$balance} {$this->currency()}"
                . ' (payments cover received value, not the ordered total).'];
        }
        if ((int) $po->created_by === (int) $user->id
            && ! $user->hasPermission(['purchases.manage', 'purchases.order.manage'])) {
            return ['summary' => "You created {$po->po_number} — segregation of duties means someone else must record its payment (purchases.order.manage holders can override)."];
        }

        $date = $a['payment_date'] ?? now()->toDateString();
        $reqHash = md5($user->id . '|' . $po->id . '|' . $amount . '|' . $method . '|' . $date . '|' . ($a['reference_no'] ?? ''));

        $payload = array_filter([
            'client_request_id' => ($a['client_request_id'] ?? '') !== ''
                ? 'assist-' . substr(trim((string) $a['client_request_id']), 0, 40) . '-' . substr($reqHash, 0, 12)
                : 'assist-pay-' . $reqHash,
            'payment_date' => $date,
            'amount' => $amount,
            'payment_method' => $method,
            'payment_account_id' => $a['payment_account_id'] ?? null,
            'reference_no' => $a['reference_no'] ?? null,
            'notes' => $a['notes'] ?? null,
        ], fn ($v) => $v !== null);

        $scope = 'po-pay:' . md5($po->id . json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'record_purchase_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — no payment recorded yet: pay {$amount} {$this->currency()} on {$po->po_number} ({$po->supplier?->name}) "
                    . "via {$this->posLabel($method)}, dated {$date} — balance due after: " . round($balance - $amount, 4)
                    . '. Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'po_number' => $po->po_number,
                    'amount' => $amount,
                    'balance_after' => round($balance - $amount, 4),
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'record_purchase_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentController::class)
            ->store(Request::create("/api/purchase-orders/{$po->id}/payments", 'POST', $payload), $po));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $p = $body['data'] ?? [];
        $s = $body['summary'] ?? [];
        return [
            'summary' => (! empty($body['replayed']) ? "Already recorded — {$p['payment_no']} exists from an earlier identical request (no duplicate). "
                    : "Payment {$p['payment_no']} recorded on {$po->po_number}. ")
                . 'Paid ' . ($s['total_paid'] ?? '?') . " of " . ($s['grand_total'] ?? '?') . ', balance due ' . ($s['balance_due'] ?? '?') . " {$this->currency()}.",
            'action' => ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'],
        ];
    }

    private function t_update_purchase_payment(array $a, $user): array
    {
        [$po, $payment, $err] = $this->resolvePoAndPayment($a);
        if ($err) {
            return $err;
        }

        $fields = [];
        foreach (['amount', 'payment_date', 'payment_method', 'payment_account_id', 'reference_no', 'notes'] as $f) {
            if (array_key_exists($f, $a)) {
                $v = $a[$f];
                if (is_string($v) && in_array(mb_strtolower(trim($v)), ['clear', 'remove', 'none'], true)
                    && in_array($f, ['reference_no', 'notes'], true)) {
                    $v = null;
                }
                $fields[$f] = $v;
            }
        }
        if (! $fields) {
            return ['summary' => 'Pass at least one field to change — amount, payment date, method, account, reference or notes.'];
        }

        $merged = [
            'payment_date' => $fields['payment_date'] ?? $payment->payment_date?->toDateString(),
            'amount' => isset($fields['amount']) && is_numeric($fields['amount']) ? (float) $fields['amount'] : (float) $payment->amount,
            'payment_method' => isset($fields['payment_method'])
                ? $this->poPaymentMethod((string) $fields['payment_method']) : $payment->payment_method,
            'payment_account_id' => $fields['payment_account_id'] ?? $payment->payment_account_id,
            'reference_no' => array_key_exists('reference_no', $fields) ? $fields['reference_no'] : $payment->reference_no,
            'notes' => array_key_exists('notes', $fields) ? $fields['notes'] : $payment->notes,
        ];
        if ($merged['payment_method'] === null) {
            return ['summary' => 'method must be cash, bank transfer, cheque, mobile money or cash unlinked.'];
        }
        if ($merged['amount'] <= 0) {
            return ['summary' => 'Amount must be positive.'];
        }

        $scope = 'po-pay-edit:' . md5($payment->id . json_encode($merged));
        if (! self::confirmTokenValid($a, 'update_purchase_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing updated yet: update payment {$payment->payment_no} on {$po->po_number}: "
                    . implode(', ', array_keys($fields))
                    . " ({$payment->amount} → {$merged['amount']} {$this->currency()})."
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'payment_no' => $payment->payment_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'update_purchase_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentController::class)
            ->update(Request::create("/api/purchase-orders/{$po->id}/payments/{$payment->id}", 'PUT', $merged), $po, $payment));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Payment {$payment->payment_no} updated — amount {$merged['amount']} {$this->currency()}, {$this->posLabel($merged['payment_method'])}, {$merged['payment_date']}."];
    }

    private function t_delete_purchase_payment(array $a, $user): array
    {
        [$po, $payment, $err] = $this->resolvePoAndPayment($a);
        if ($err) {
            return $err;
        }

        $scope = 'po-pay-del:' . md5($payment->id . $payment->updated_at?->toISOString());
        if (! self::confirmTokenValid($a, 'delete_purchase_payment', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing deleted yet: delete payment {$payment->payment_no} ({$payment->amount} {$this->currency()} "
                    . "via {$this->posLabel($payment->payment_method)} on {$po->po_number}) — the order's balance due rises and the payment's journal is voided."
                    . ' Show this, ask the user to confirm, then call again with confirm_token.',
                'data' => [
                    'payment_no' => $payment->payment_no,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->poMutationPending($user, 'delete_purchase_payment', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }

        $res = $this->callPurchaseEndpoint(fn () => app(\App\Http\Controllers\POSbot\PurchasePaymentController::class)
            ->destroy($po, $payment));
        if (is_array($res)) {
            return $res;
        }
        $s = $res->getData(true)['summary'] ?? [];
        return ['summary' => "Payment {$payment->payment_no} deleted"
            . (isset($s['balance_due']) ? " — balance due is now {$s['balance_due']} {$this->currency()}" : '') . '.'];
    }

    private function t_supplier_price_history(array $a): array
    {
        $supplierRef = trim((string) ($a['supplier'] ?? ''));
        if ($supplierRef === '') {
            return ['summary' => 'Which supplier? e.g. supplier="ABACUS PHARMA".'];
        }
        $supplier = $this->resolveSupplier($supplierRef, true);
        if (is_array($supplier)) {
            return $supplier;
        }
        $refs = $a['products'] ?? [];
        if (is_string($refs)) {
            $refs = preg_split('/\s*,\s*/', $refs, -1, PREG_SPLIT_NO_EMPTY);
        }
        $products = [];
        $unresolved = [];
        foreach (array_values((array) $refs) as $ref) {
            $p = $this->resolveProduct((string) $ref);
            if ($p instanceof Product) {
                $products[] = $p;
            } elseif ($p instanceof \Illuminate\Support\Collection) {
                $unresolved[] = "'{$ref}' is ambiguous: " . $p->map(fn ($x) => "{$x->name} [{$x->sku}]")->implode(', ');
            } else {
                $unresolved[] = "'{$ref}' (no active product matches)";
            }
        }
        if (! $products) {
            return ['summary' => 'No resolvable products' . ($unresolved ? ': ' . implode('; ', $unresolved) : '') . '.'];
        }
        $res = app(\App\Http\Controllers\POSbot\PurchaseOrderController::class)->supplierProductPrice(
            Request::create('/api/purchase-orders/supplier-product-price', 'GET', [
                'supplier_id' => $supplier->id,
                'product_ids' => implode(',', collect($products)->pluck('id')->all()),
            ]));
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        return [
            'summary' => "Last prices paid to {$supplier->name}.",
            'table' => self::tbl(
                [$this->col('product', 'Product'), $this->col('sku', 'SKU'), $this->col('cost', 'Last cost', 'currency'), $this->col('source', 'Source'), $this->col('current', 'Catalog cost', 'currency')],
                collect($products)->map(function ($p) use ($rows) {
                    $hit = $rows->firstWhere('product_id', $p->id);
                    return [
                        'product' => $p->name,
                        'sku' => $p->sku ?: '—',
                        'cost' => isset($hit['unit_cost']) ? (float) $hit['unit_cost'] : null,
                        'source' => $hit
                            ? trim(($hit['source'] === 'grn' ? 'GRN' : 'received PO') . ' ' . ($hit['document_no'] ?? '')
                                . ($hit['document_date'] ? " ({$hit['document_date']})" : ''))
                            : 'no history',
                        'current' => (float) ($p->cost_price ?? 0),
                    ];
                })->all()
            ),
        ];
    }

    private function t_get_purchases_guide(array $a, $user): array
    {
        return array_filter([
            'summary' => 'Purchases area — purchase orders, receiving (GRNs) and supplier payments.',
            'title' => 'Purchases — complete guide',
            'steps' => [
                'A purchase order is a supplier order document — it never moves stock or posts journals by itself. Stock and accounting land when the order is received through a Goods Received Note (GRN).',
                'Lifecycle: pending (the draft — nothing is committed) → ordered (the order was placed with the supplier) → partially received / received (stock arrived via goods receipts) — or cancelled. Only pending and ordered purchase orders can be edited or moved between those two states.',
                'Form header: PO number (auto PO-YYYY-####), branch/location (defaults to your working location; "Head Office" = company-level), supplier, order date, expected delivery date, notes. The update also carries a payment due date.',
                'Line items: product (name/SKU picker), ordered quantity, unit cost (prefilled from the product cost, with a previous-price-paid hint), per-line discount (none | fixed amount | percentage) and per-line tax (defaults to the product\'s configured tax rate — purchase tax is always exclusive, added on top of cost).',
                'Header adjustments: an invoice-level discount (fixed or % of the line grand total), an order-level tax rate applied AFTER the invoice discount, and a shipping block (address, charges, status pending / in transit / delivered / cancelled, delivered_to, delivery person, shipping document).',
                'Totals: line totals = qty×cost − line discount + line tax; grand total = line totals − invoice discount + order tax + shipping charges. The server recomputes everything — displayed totals are always authoritative.',
                'After ordering: receive stock via receive_purchase_order (creates a GRN, posts inventory/AP journals — full or partial, batch/expiry supported, optional immediate payment) and pay the supplier via record_purchase_payment (balance_due and payment_status track it: unpaid → partially paid → paid).',
                'Assistant tools: search_products / search_suppliers / list_tax_rates / supplier_price_history (lookups); list_purchase_orders / get_purchase_order / list_grns / get_grn / list_purchase_payments (reads); create_purchase_order (full form — supplier, items with qty/cost/line discount/line tax, draft or ordered, dates, notes, invoice discount, order tax, shipping — preview then explicit confirmation); update_purchase_order (full edit — merges changes, items replace the whole set), update_purchase_order_status (draft ↔ ordered), delete_purchase_order (recycle bin, reverses unreceived stock), receive_purchase_order (GRN), delete_grn (reverse a receipt), record_purchase_payment / update_purchase_payment / delete_purchase_payment (supplier payments) — every write is preview-then-confirm.',
                'Assistant writes always show a computed preview first and wait for your explicit confirmation; every create is audited and idempotent — a retried request replays instead of duplicating.',
            ],
            'action' => $user->hasPermission(['purchases.order.view', 'purchases.order.create', 'purchases.order.manage', 'purchases.view', 'purchases.manage'])
                ? ['type' => 'navigate', 'key' => 'pos.purchases', 'label' => 'Open Purchases'] : null,
        ], fn ($v) => $v !== null);
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** 'draft'/'pending' → PENDING, 'ordered' → ORDERED; anything else → null. */
    private function poStatus(string $raw): ?string
    {
        return match (mb_strtolower(trim($raw))) {
            'draft', 'pending', 'd' => 'PENDING',
            'ordered', 'order', 'placed', 'o' => 'ORDERED',
            default => null,
        };
    }

    /**
     * Supplier by name/code fragment inside the caller's usable slice
     * (active; branch-restricted users reach their branches' + shared
     * suppliers — the same set the form picker and existsForBranch allow).
     * Returns the Supplier, an error array, or null when $strict is false.
     */
    private function resolveSupplier(string $ref, bool $strict = true): Supplier|array|null
    {
        $usable = fn ($w) => $w
            ->when(\App\Support\BranchScope::accessibleIds() !== null, function ($q) {
                $accessible = \App\Support\BranchScope::accessibleIds();
                $q->where(fn ($x) => $x->whereIn('branch_id', $accessible)->orWhereNull('branch_id'));
            });
        $matches = fn (bool $active) => Supplier::query()
            ->where(fn ($w) => $w->where('name', 'like', "%{$ref}%")->orWhere('code', 'like', "%{$ref}%"))
            ->where($usable)
            ->where('is_active', $active)
            ->orderBy('name')->limit(8)->get();

        $active = $matches(true);
        if ($active->count() === 1) {
            return $active->first();
        }
        if (! $strict) {
            return $active->first();
        }
        if ($active->isEmpty()) {
            $inactive = $matches(false);
            return ['summary' => $inactive->isNotEmpty()
                ? "Supplier '{$inactive->first()->name}' is deactivated — reactivate it before ordering."
                : "No supplier matching '{$ref}' — check the name (search_suppliers) or add the supplier on the Suppliers page first."];
        }
        return ['summary' => "Several suppliers match '{$ref}': " . $active->map(fn ($s) => $s->name . ($s->code ? " [{$s->code}]" : ''))->implode(', ') . ' — which one?'];
    }

    /**
     * Resolve [{product, quantity, unit_cost?, discount_*, tax?}, …] refs into
     * controller-ready PO line payloads. Returns [lines, errorPayload] —
     * exactly one of them is non-empty.
     */
    private function resolvePoLines(array $items): array
    {
        $lines = [];
        $unresolved = [];
        foreach (array_values($items) as $i => $line) {
            $line = is_array($line) ? $line : [];
            $label = trim((string) ($line['product'] ?? $line['name'] ?? $line['sku'] ?? ''));
            $qty = (float) ($line['quantity'] ?? $line['qty'] ?? $line['ordered_qty'] ?? 0);
            if ($label === '') {
                $unresolved[] = 'line ' . ($i + 1) . ' (missing the product name or SKU)';
                continue;
            }
            if ($qty <= 0) {
                $unresolved[] = "'{$label}' (needs a positive quantity)";
                continue;
            }
            $product = $this->resolveProduct($label);
            if (! $product) {
                $unresolved[] = "'{$label}' (no active product matches)";
                continue;
            }
            if ($product instanceof \Illuminate\Support\Collection) {
                $unresolved[] = "'{$label}' is ambiguous — matches: " . $product->map(fn ($p) => "{$p->name} [{$p->sku}]")->implode(', ');
                continue;
            }

            $cost = isset($line['unit_cost']) && is_numeric($line['unit_cost'])
                ? (float) $line['unit_cost']
                : (isset($line['cost']) && is_numeric($line['cost']) ? (float) $line['cost'] : (float) ($product->cost_price ?? 0));
            if ($cost < 0) {
                $unresolved[] = "'{$label}' (unit cost cannot be negative)";
                continue;
            }

            $discType = match (mb_strtolower(trim((string) ($line['discount_type'] ?? ($line['discount'] ?? 'NONE'))))) {
                'none', '' => 'NONE',
                'fixed', 'amount', 'flat' => 'FIXED',
                'percentage', 'percent', '%' => 'PERCENTAGE',
                default => null,
            };
            $discValue = max(0.0, (float) ($line['discount_value'] ?? 0));
            if ($discType === null) {
                $unresolved[] = "'{$label}' (discount_type must be none, fixed or percentage)";
                continue;
            }
            if ($discValue > 0 && $discType === 'NONE') {
                $discType = 'FIXED';   // a bare discount number means an amount off
            }
            $gross = $qty * $cost;
            if ($discType === 'PERCENTAGE' && $discValue > 100) {
                $unresolved[] = "'{$label}' (percentage discount must be 0–100)";
                continue;
            }
            if ($discType === 'FIXED' && $discValue > $gross) {
                $unresolved[] = "'{$label}' (fixed discount cannot exceed the line gross {$gross})";
                continue;
            }

            $itemTax = null;
            $itemTaxRef = trim((string) ($line['tax'] ?? $line['tax_rate'] ?? ''));
            if ($itemTaxRef !== '' && ! is_numeric($itemTaxRef)) {
                $itemTax = $this->resolveTaxRate($itemTaxRef);
                if (is_array($itemTax)) {
                    return [[], $itemTax];
                }
            }

            $lines[] = [
                '_product' => $product,
                '_item_tax' => $itemTax,
                '_cost_defaulted' => ! isset($line['unit_cost']) && ! isset($line['cost']),
                'product_id' => $product->id,
                'ordered_qty' => $qty,
                'unit_cost' => $cost,
                'discount_type' => $discType,
                'discount_value' => $discValue,
                'tax_rate_id' => $itemTax?->id,
            ];
        }
        if ($unresolved) {
            return [[], ['summary' => 'Could not resolve: ' . implode('; ', $unresolved) . '. Nothing was saved — re-check the names and try again.']];
        }
        return [$lines, null];
    }

    /** Product by exact SKU/barcode first, then name/SKU fragment. Returns Product, Collection of candidates (ambiguous), or null. */
    private function resolveProduct(string $ref): Product|\Illuminate\Support\Collection|null
    {
        $base = fn () => Product::query()->where('is_active', true);
        $exact = $base()->where(fn ($w) => $w->whereRaw('LOWER(sku) = ?', [mb_strtolower($ref)])
            ->orWhereRaw('LOWER(barcode) = ?', [mb_strtolower($ref)]))->first();
        if ($exact) {
            return $exact;
        }
        $like = $base()->where(fn ($w) => $w->where('sku', 'like', "%{$ref}%")->orWhere('name', 'like', "%{$ref}%")->orWhere('barcode', 'like', "%{$ref}%"))
            ->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    /** Active tax rate by name fragment; ambiguous → error array for the caller. */
    private function resolveTaxRate(string $ref): TaxRate|array
    {
        $matches = TaxRate::query()->where('is_active', true)
            ->where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $matches->count() === 1 => $matches->first(),
            $matches->isEmpty() => ['summary' => "No active tax rate matching '{$ref}' — list_tax_rates shows the options."],
            default => ['summary' => "Several tax rates match '{$ref}': " . $matches->map(fn ($t) => "{$t->name} ({$t->effectiveRate()}%)")->implode(', ') . ' — which one?'],
        };
    }

    /** Purchase order by exact number first, then unique fragment. Returns model, Collection (ambiguous), or null. */
    private function resolvePurchaseOrder(string $ref): PurchaseOrder|\Illuminate\Support\Collection|null
    {
        $exact = PurchaseOrder::query()->whereRaw('LOWER(po_number) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = PurchaseOrder::query()->where('po_number', 'like', "%{$ref}%")->orderByDesc('order_date')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    /**
     * The exact totals math the create form and controller apply:
     * line totals = qty×cost − line discount + line tax; grand total =
     * line totals − invoice discount + order tax + shipping.
     */
    private function poTotals(array $lines, string $invoiceDiscType, float $invoiceDiscValue, ?TaxRate $orderTax, float $shippingCharges): array
    {
        $grossSubtotal = $discountTotal = $netSubtotal = $taxTotal = $lineGrandTotal = 0.0;
        $previewLines = [];
        foreach ($lines as $l) {
            $gross = $l['ordered_qty'] * $l['unit_cost'];
            $disc = $l['discount_type'] === 'PERCENTAGE'
                ? min($gross, $gross * $l['discount_value'] / 100)
                : ($l['discount_type'] === 'FIXED' ? min($gross, $l['discount_value']) : 0.0);
            $net = $gross - $disc;
            $rate = $l['_item_tax'] ?? $l['_product']->taxRate;
            $eff = ($rate && $rate->is_active) ? $rate->effectiveRate() : 0.0;
            $tax = $net * $eff / 100;
            $lineGrandTotal += ($total = $net + $tax);
            $grossSubtotal += $gross;
            $discountTotal += $disc;
            $netSubtotal += $net;
            $taxTotal += $tax;
            $previewLines[] = [
                'product' => "{$l['_product']->name} [{$l['_product']->sku}]",
                'qty' => $l['ordered_qty'],
                'cost' => $l['unit_cost'],
                'discount' => $disc,
                'tax' => $eff,
                'total' => $total,
            ];
        }
        $invoiceDiscAmount = $invoiceDiscType === 'PERCENTAGE'
            ? min($lineGrandTotal, $lineGrandTotal * $invoiceDiscValue / 100)
            : ($invoiceDiscType === 'FIXED' ? min($lineGrandTotal, $invoiceDiscValue) : 0.0);
        $orderTaxAmount = ($lineGrandTotal - $invoiceDiscAmount) * (($orderTax?->effectiveRate() ?? 0) / 100);
        return [
            'gross_subtotal' => $grossSubtotal,
            'discount_total' => $discountTotal,
            'net_subtotal' => $netSubtotal,
            'tax_total' => $taxTotal,
            'line_grand_total' => $lineGrandTotal,
            'invoice_discount' => $invoiceDiscAmount,
            'order_tax' => $orderTaxAmount,
            'shipping' => $shippingCharges,
            'grand_total' => $lineGrandTotal - $invoiceDiscAmount + $orderTaxAmount + $shippingCharges,
            'preview_lines' => $previewLines,
        ];
    }

    /** Payment method free text → controller enum; null when unrecognized. */
    private function poPaymentMethod(string $raw): ?string
    {
        return match (mb_strtolower(trim($raw))) {
            'cash' => 'CASH',
            'bank', 'bank transfer', 'bank_transfer', 'transfer' => 'BANK_TRANSFER',
            'cheque', 'check', 'cheque_payment' => 'CHEQUE',
            'mobile', 'mobile money', 'mobile_money', 'mpesa', 'm-pesa' => 'MOBILE_MONEY',
            'cash unlinked', 'cash_unlinked', 'unlinked' => 'CASH_UNLINKED',
            default => null,
        };
    }

    /** Resolve po + payment args to [PurchaseOrder, PurchasePayment, ?errorPayload]. */
    private function resolvePoAndPayment(array $a): array
    {
        $po = $this->resolvePurchaseOrder(trim((string) ($a['po'] ?? '')));
        if (! $po instanceof PurchaseOrder) {
            return [null, null, ['summary' => $po instanceof \Illuminate\Support\Collection
                ? "Several purchase orders match '{$a['po']}': " . $po->map(fn ($p) => $p->po_number)->implode(', ') . ' — which one?'
                : 'Give me the PO number — e.g. po="PO-2026-0007".']];
        }
        $ref = trim((string) ($a['payment'] ?? ''));
        if ($ref === '') {
            return [null, null, ['summary' => 'Give me the payment — e.g. payment="PAY-2026-0003".']];
        }
        $payment = $po->payments()
            ->where(fn ($w) => $w->whereRaw('LOWER(payment_no) = ?', [mb_strtolower($ref)])
                ->when(ctype_digit($ref), fn ($x) => $x->orWhere('id', (int) $ref))
                ->orWhere('payment_no', 'like', "%{$ref}%"))
            ->limit(3)->get();
        if ($payment->count() === 1) {
            return [$po, $payment->first(), null];
        }
        return [null, null, ['summary' => $payment->isEmpty()
            ? "No payment matching '{$ref}' on {$po->po_number}."
            : "Several payments match '{$ref}': " . $payment->map(fn ($p) => "{$p->payment_no} ({$p->amount})")->implode(', ') . ' — which one?']];
    }

    /** Run a controller call and normalize every failure shape into a tool error payload. */
    private function callPurchaseEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        try {
            $res = $fn();
        } catch (ValidationException $e) {
            return ['summary' => 'Not saved: ' . collect($e->errors())->flatten()->implode(' ')];
        } catch (HttpResponseException $e) {
            $res = $e->getResponse();
        } catch (HttpException $e) {
            return ['summary' => 'Not saved: ' . ($e->getMessage() ?: "HTTP {$e->getStatusCode()}")];
        }
        $body = $res->getData(true);
        if ($res->getStatusCode() >= 400) {
            $errors = isset($body['errors']) ? ' — ' . collect($body['errors'])->flatten()->first() : '';
            return ['summary' => 'Not saved: ' . ($body['message'] ?? 'the server rejected it') . $errors];
        }
        return $res;
    }

    /** Cache a pending write so the confirmation token survives tool-budget trimming on "yes". */
    private function poMutationPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-po-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingPurchaseOrderConfirmation($user): ?array
    {
        $pending = Cache::get('assist-po-pending:' . $user->id . ':' . (int) session('current_company_id'));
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

    private function currency(): string
    {
        return \App\Models\Company::find((int) session('current_company_id'))?->default_currency_code ?? '';
    }
}
