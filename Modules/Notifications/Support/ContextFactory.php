<?php

namespace Modules\Notifications\Support;

use App\Models\POSbot\Customer;
use App\Models\POSbot\Proforma;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Services\POSbot\CustomerLedgerService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Builds the normalized context array used by TagParser for each trigger,
 * and resolves the notification recipient for customer/supplier triggers.
 */
class ContextFactory
{
    /**
     * Trigger catalog — keys used in ntf_templates.template_for.
     */
    public const TRIGGERS = [
        'new_sale' => ['label' => 'New Sale', 'audience' => 'customer'],
        'sale_payment_received' => ['label' => 'Sale Payment Received', 'audience' => 'customer'],
        'sale_return' => ['label' => 'Sales Return', 'audience' => 'customer'],
        'completed_sale_edited' => ['label' => 'Completed Sale Edited', 'audience' => 'internal'],
        'proforma_sent' => ['label' => 'Proforma Sent', 'audience' => 'customer'],
        'quotation_sent' => ['label' => 'Quotation Sent', 'audience' => 'customer'],
        'statement_ledger' => ['label' => 'Statement Ledger', 'audience' => 'customer'],
        'purchase_order' => ['label' => 'New Purchase Order', 'audience' => 'supplier'],
        'purchase_payment_paid' => ['label' => 'Purchase Payment Paid', 'audience' => 'supplier'],
        'low_stock_alert' => ['label' => 'Low Stock Alert', 'audience' => 'internal'],
        'expiry_alert' => ['label' => 'Batch Expiry Alert', 'audience' => 'internal'],
        'daily_sales_summary' => ['label' => 'Daily Sales Summary', 'audience' => 'internal', 'deliver_to' => 'company'],
        'security_alert' => ['label' => 'Security Alert', 'audience' => 'internal'],
    ];

    /**
     * Which document types each trigger may be manually sent against.
     * Empty array = scheduled/automatic only — no manual send path.
     */
    public const TRIGGER_DOCUMENTS = [
        'new_sale' => ['sale'],
        'sale_payment_received' => ['sale', 'sale_payment'],
        'sale_return' => ['sales_return'],
        'completed_sale_edited' => ['sale'],
        'proforma_sent' => ['proforma'],
        'quotation_sent' => ['quotation'],
        'statement_ledger' => ['customer'],
        'purchase_order' => ['purchase_order'],
        'purchase_payment_paid' => ['purchase_payment'],
        'low_stock_alert' => [],
        'expiry_alert' => [],
        'daily_sales_summary' => [],
        'security_alert' => [],
    ];

    /**
     * Document model classes for manual-send/preview resolution.
     */
    public const DOCUMENT_MODELS = [
        'sale' => Sale::class,
        'customer' => Customer::class,
        'sale_payment' => SalePayment::class,
        'sales_return' => SalesReturn::class,
        'purchase_order' => PurchaseOrder::class,
        'purchase_payment' => PurchasePayment::class,
        'proforma' => Proforma::class,
        'quotation' => Quotation::class,
    ];

    /**
     * @return array{business:array,branch:array,contact:array,doc:array,payment:array,items:array,extra:array,recipient:array}
     */
    public static function build(string $trigger, Model $model, array $extra = []): array
    {
        $context = [
            'business' => [], 'branch' => [], 'contact' => [], 'doc' => [],
            'payment' => [], 'items' => [], 'extra' => $extra,
            'recipient' => ['email' => null, 'phone' => null, 'name' => null, 'user_ids' => []],
        ];

        $context = match ($trigger) {
            'new_sale' => self::fromSale($model, $context),
            'completed_sale_edited' => self::fromEditedSale($model, $context),
            'sale_payment_received' => self::fromPayment($model, $context, 'sale'),
            'sale_return' => self::fromReturn($model, $context),
            'proforma_sent' => self::fromDoc($model, $context, 'proforma_number', 'proforma_date'),
            'quotation_sent' => self::fromDoc($model, $context, 'quote_number', 'quote_date'),
            'statement_ledger' => self::fromCustomerStatement($model, $context),
            'purchase_order' => self::fromPurchaseOrder($model, $context),
            'purchase_payment_paid' => self::fromPayment($model, $context, 'purchase'),
            'low_stock_alert', 'daily_sales_summary', 'expiry_alert' => self::fromInternal($model, $context),
            default => $context,
        };

        $context['business'] = self::businessContext($model->company_id ?? null);

        return $context;
    }

    /**
     * Context for internal/scheduled triggers that have no source document
     * (low-stock, daily summary). Extra keys become {tag} placeholders.
     */
    public static function buildSystem(string $trigger, int $companyId, array $extra = []): array
    {
        $business = self::businessContext($companyId);

        $context = [
            'business' => $business,
            'branch' => [], 'contact' => [], 'doc' => ['number' => '', 'date' => now()->toDateString()],
            'payment' => [], 'items' => $extra['items'] ?? [], 'extra' => $extra,
            'recipient' => ['email' => null, 'phone' => null, 'name' => null, 'user_ids' => []],
        ];

        // Company-directed internal triggers: external channels go to the
        // company's own email/phone; in_app still reaches staff users.
        if ((self::TRIGGERS[$trigger]['deliver_to'] ?? 'users') === 'company') {
            $context['recipient'] = [
                'email' => $business['email'] ?? null,
                'phone' => $business['phone'] ?? null,
                'name' => $business['name'] ?? null,
                'user_ids' => [],
            ];
            $context['recipient_mode'] = 'company';
        }

        return $context;
    }

    /** Tags available for a trigger — drives the editor sidebar. */
    public static function availableTags(string $trigger): array
    {
        $audience = self::TRIGGERS[$trigger]['audience'] ?? 'customer';

        $tags = ['{business_name}', '{branch_name}', '{date}'];

        if (in_array($audience, ['customer', 'supplier'], true)) {
            $tags = array_merge($tags, [
                '{contact_name}', '{contact_email}', '{contact_mobile}',
                '{doc_number}', '{doc_date}', '{total_amount}',
                '{paid_amount}', '{due_amount}', '{payment_status}',
                '{items_table}', '{items_list}',
            ]);
        }

        // Document-number aliases so templates can use natural names.
        $docNumberTag = match ($trigger) {
            'new_sale', 'sale_payment_received', 'completed_sale_edited' => '{invoice_no}',
            'purchase_order', 'purchase_payment_paid' => '{po_number}',
            'proforma_sent' => '{proforma_number}',
            'quotation_sent' => '{quote_number}',
            'sale_return' => '{return_number}',
            default => null,
        };
        if ($docNumberTag) {
            $tags[] = $docNumberTag;
        }
        if ($trigger === 'sale_return') {
            $tags[] = '{original_invoice_no}';
        }

        if (in_array($trigger, ['sale_payment_received', 'purchase_payment_paid'], true)) {
            $tags = array_merge($tags, ['{payment_no}', '{payment_amount}', '{payment_method}', '{collected_by}']);
        }

        if ($trigger === 'statement_ledger') {
            $tags = array_merge($tags, [
                '{statement_period}', '{statement_from}', '{statement_to}',
                '{opening_balance}', '{closing_balance}', '{total_debit}',
                '{total_credit}', '{balance_due}',
            ]);
        }

        if ($trigger === 'low_stock_alert') {
            $tags = array_merge($tags, ['{products_table}', '{products_list}', '{product_count}', '{items_list}']);
        }

        if ($trigger === 'expiry_alert') {
            $tags = array_merge($tags, ['{batches_table}', '{batches_list}', '{batch_count}', '{expired_count}', '{expiry_days}']);
        }

        if ($trigger === 'completed_sale_edited') {
            $tags = array_merge($tags, [
                '{reason}', '{previous_total}', '{new_total}',
                '{amount_paid}', '{edited_by}',
            ]);
        }

        if ($trigger === 'daily_sales_summary') {
            $tags = array_merge($tags, ['{summary_date}', '{sales_total}', '{sales_count}', '{payments_total}', '{top_items}']);
        }

        if ($trigger === 'security_alert') {
            $tags = array_merge($tags, ['{event}', '{actor}', '{subject_name}', '{detail}', '{ip_address}', '{occurred_at}']);
        }

        return array_values(array_unique($tags));
    }

    // ─── Builders ────────────────────────────────────────────────────

    private static function fromSale(Sale $sale, array $context): array
    {
        $sale->loadMissing(['customer', 'branch', 'items.product']);

        $context['branch'] = self::branchContext($sale->branch);
        $context['contact'] = self::contactContext($sale->customer);
        $context['doc'] = [
            'number' => $sale->invoice_no,
            'date' => optional($sale->sale_date)->toDateString() ?: (string) $sale->sale_date,
            'total' => $sale->grand_total,
            'paid' => $sale->amount_paid,
            'due' => $sale->balance_due,
            'payment_status' => $sale->payment_status,
        ];
        $context['items'] = self::itemsContext($sale->items);
        $context['recipient'] = self::contactRecipient($sale->customer);

        return $context;
    }

    /**
     * Post-payment invoice rewrite — internal alert. Same document context
     * as fromSale, but the recipient must never resolve to the customer:
     * staff get the reason + totals delta passed in $extra.
     */
    private static function fromEditedSale(Sale $sale, array $context): array
    {
        $context = self::fromSale($sale, $context);
        $context['recipient'] = ['email' => null, 'phone' => null, 'name' => null, 'user_ids' => []];

        return $context;
    }

    private static function fromPayment(Model $payment, array $context, string $kind): array
    {
        $doc = $kind === 'sale' ? $payment->sale : $payment->purchaseOrder;
        if ($doc) {
            $context = $kind === 'sale'
                ? self::fromSale($doc, $context)
                : self::fromPurchaseOrder($doc, $context);
        }

        $context['payment'] = [
            'number' => $payment->payment_no,
            'amount' => $payment->amount,
            'method' => $payment->payment_method,
            'date' => (string) ($payment->payment_date ?? ''),
            'collected_by' => $payment->collector?->name,
        ];

        return $context;
    }

    private static function fromReturn(SalesReturn $return, array $context): array
    {
        $return->loadMissing(['customer', 'branch', 'items.product', 'originalSale']);

        $context['branch'] = self::branchContext($return->branch);
        $context['contact'] = self::contactContext($return->customer);
        $context['doc'] = [
            'number' => $return->return_number,
            'date' => optional($return->return_date)->toDateString() ?: (string) $return->return_date,
            'total' => $return->return_total,
            'paid' => $return->refund_amount,
            'due' => $return->new_due,
            'payment_status' => $return->status,
        ];
        $context['items'] = self::itemsContext($return->items);
        $context['extra'] = array_merge($context['extra'], [
            'original_invoice_no' => $return->originalSale->invoice_no ?? '',
        ]);
        $context['recipient'] = self::contactRecipient($return->customer);

        return $context;
    }

    private static function fromDoc(Model $doc, array $context, string $numberField, string $dateField): array
    {
        $doc->loadMissing(['customer', 'branch', 'items.product']);

        $context['branch'] = self::branchContext($doc->branch);
        $context['contact'] = self::contactContext($doc->customer);
        $context['doc'] = [
            'number' => $doc->{$numberField},
            'date' => (string) ($doc->{$dateField} ?? ''),
            'total' => $doc->grand_total,
            'paid' => null,
            'due' => $doc->grand_total,
            'payment_status' => $doc->status ?? '',
        ];
        $context['items'] = self::itemsContext($doc->items);
        $context['recipient'] = self::contactRecipient($doc->customer);

        return $context;
    }

    /**
     * Monthly statement-of-account trigger. The command passes
     * statement_from/statement_to in $extra; the ledger service supplies
     * the balance tags and the payload period for DocumentPdf.
     */
    private static function fromCustomerStatement(Model $customer, array $context): array
    {
        $context['contact'] = self::contactContext($customer);
        $context['recipient'] = self::contactRecipient($customer);

        $from = $context['extra']['statement_from'] ?? null;
        $to = $context['extra']['statement_to'] ?? null;

        if ($from && $to) {
            try {
                $data = app(CustomerLedgerService::class)->reportLedger($customer, $from, $to);
                $context['doc'] = [
                    'number' => 'STMT-'.($customer->code ?: $customer->id),
                    'date' => (string) $to,
                    'total' => $data['total_invoice_amount'] ?? null,
                    'paid' => $data['total_paid_amount'] ?? null,
                    'due' => $data['balance_due'] ?? null,
                    'payment_status' => '',
                ];
                $context['extra'] = array_merge($context['extra'], [
                    'statement_period' => Carbon::parse($from)->format('M Y'),
                    'opening_balance' => number_format((float) ($data['opening_balance'] ?? 0), 2),
                    'closing_balance' => number_format((float) ($data['closing_balance'] ?? 0), 2),
                    'total_debit' => number_format((float) ($data['total_debit'] ?? 0), 2),
                    'total_credit' => number_format((float) ($data['total_credit'] ?? 0), 2),
                    'balance_due' => number_format((float) ($data['balance_due'] ?? 0), 2),
                ]);
            } catch (\Throwable) {
                // Ledger unavailable — send with empty balance tags rather
                // than failing the whole dispatch.
            }
        }

        return $context;
    }

    private static function fromPurchaseOrder(PurchaseOrder $po, array $context): array
    {
        $po->loadMissing(['supplier', 'branch', 'items.product']);

        $context['branch'] = self::branchContext($po->branch);
        $context['contact'] = self::contactContext($po->supplier);
        $context['doc'] = [
            'number' => $po->po_number,
            'date' => optional($po->order_date)->toDateString() ?: (string) $po->order_date,
            'total' => $po->grand_total,
            'paid' => $po->total_paid ?? null,
            'due' => $po->balance_due ?? null,
            'payment_status' => $po->payment_status ?? $po->status ?? '',
        ];
        $context['items'] = self::itemsContext($po->items);
        $context['recipient'] = self::contactRecipient($po->supplier);

        return $context;
    }

    private static function fromInternal(Model $model, array $context): array
    {
        $context['branch'] = self::branchContext($model->branch ?? null);
        $context['doc'] = ['number' => '', 'date' => now()->toDateString()];

        return $context;
    }

    // ─── Helpers ─────────────────────────────────────────────────────

    private static function businessContext(?int $companyId): array
    {
        if (! $companyId || ! class_exists(\App\Models\Company::class)) {
            return [];
        }

        $company = \App\Models\Company::withoutGlobalScopes()->find($companyId);

        return $company ? [
            'name' => $company->name,
            'email' => $company->email ?? '',
            'phone' => $company->phone ?? '',
            'precision' => (int) ($company->default_currency_precision ?? 2),
        ] : [];
    }

    private static function branchContext($branch): array
    {
        return $branch ? ['name' => $branch->name] : [];
    }

    private static function contactContext($contact): array
    {
        return $contact ? [
            'name' => $contact->name,
            'email' => $contact->email ?? '',
            'phone' => $contact->phone ?? '',
        ] : [];
    }

    private static function contactRecipient($contact): array
    {
        return [
            'email' => $contact->email ?? null,
            'phone' => $contact->phone ?? null,
            'name' => $contact->name ?? null,
            'user_ids' => [],
            // Marketing/notification opt-out — external channels are
            // suppressed for contacts who asked not to be messaged.
            'opted_out' => (bool) ($contact->notification_opt_out ?? false),
        ];
    }

    private static function itemsContext($items): array
    {
        return collect($items)->map(function ($item) {
            return [
                'name' => $item->product->name ?? $item->product_name ?? ('#'.$item->product_id),
                'qty' => $item->quantity ?? $item->qty,
                'total' => $item->line_total ?? $item->total ?? null,
            ];
        })->all();
    }
}
