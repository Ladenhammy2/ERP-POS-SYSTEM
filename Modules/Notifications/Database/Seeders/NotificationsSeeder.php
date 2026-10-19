<?php

namespace Modules\Notifications\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Support\ContextFactory;

class NotificationsSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees notification permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View Notification Center', 'code' => 'notifications.center', 'description' => 'Access the Notification Center module.'],
        ['name' => 'Manage Notification Templates & Settings', 'code' => 'notifications.manage', 'description' => 'Edit templates, gateways and internal recipients.'],
        ['name' => 'Send Notifications', 'code' => 'notifications.send', 'description' => 'Manually send and preview notifications to the document\'s own contact.'],
        ['name' => 'Override Notification Recipients', 'code' => 'notifications.override', 'description' => 'Change recipients, subjects and message bodies on manual sends — grants phishing-grade power, assign sparingly.'],
        ['name' => 'View Notification Logs', 'code' => 'notifications.logs', 'description' => 'View delivery logs and resend failed notifications.'],
    ];

    public function run(): void
    {
        static::seedPermissions();

        foreach (Company::all() as $company) {
            static::seedForCompany($company->id);
        }
    }

    public static function seedPermissions(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $permission) {
            $ids[] = Permission::updateOrCreate(
                ['code' => $permission['code']],
                ['name' => $permission['name'], 'description' => $permission['description'], 'status' => 'active']
            )->id;
        }

        $adminRole = Role::where('code', 'admin')->first();
        if ($adminRole) {
            $adminRole->permissions()->syncWithoutDetaching($ids);
        }
    }

    /**
     * Idempotently seed default templates + settings for one company.
     * Callable when a new company is created.
     */
    public static function seedForCompany(int $companyId): void
    {
        NtfSetting::forCompany($companyId);

        foreach (ContextFactory::TRIGGERS as $key => $meta) {
            NtfTemplate::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'template_for' => $key],
                array_merge(self::defaultTemplate($key), [
                    'label' => $meta['label'],
                    'audience' => $meta['audience'],
                ])
            );
        }
    }

    /**
     * Starter bodies per trigger — plain placeholders the company edits.
     */
    private static function defaultTemplate(string $key): array
    {
        $defaults = [
            'new_sale' => [
                'email_subject' => 'Your invoice {invoice_no} from {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>Thank you for your purchase. Your invoice <strong>{invoice_no}</strong> dated {doc_date} totals <strong>{total_amount}</strong>. Paid: {paid_amount}. Balance: {due_amount}.</p><p>{items_table}</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Dear {contact_name}, invoice {invoice_no} total {total_amount}, paid {paid_amount}, due {due_amount}. Thank you — {business_name}',
                'whatsapp_body' => 'Dear {contact_name}, your invoice {invoice_no} of {total_amount} has been issued. Paid: {paid_amount}, Balance: {due_amount}. — {business_name}',
                'in_app_title' => 'New sale {invoice_no}',
                'in_app_body' => 'Sale {invoice_no} to {contact_name} — total {total_amount} ({payment_status}).',
            ],
            'sale_payment_received' => [
                'email_subject' => 'Payment received for invoice {invoice_no}',
                'email_body' => '<p>Dear {contact_name},</p><p>We have received your payment of <strong>{payment_amount}</strong> ({payment_method}, ref {payment_no}) against invoice {invoice_no}. Remaining balance: {due_amount}.</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Payment of {payment_amount} received for invoice {invoice_no}. Balance: {due_amount}. — {business_name}',
                'whatsapp_body' => 'Payment of {payment_amount} received for invoice {invoice_no}. Balance: {due_amount}. — {business_name}',
                'in_app_title' => 'Payment received — {invoice_no}',
                'in_app_body' => '{payment_amount} received from {contact_name} on invoice {invoice_no}.',
            ],
            'sale_return' => [
                'email_subject' => 'Return {return_number} processed — {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>A return <strong>{return_number}</strong> has been processed against invoice {original_invoice_no}. Return total: {total_amount}.</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Return {return_number} of {total_amount} processed against {original_invoice_no}. — {business_name}',
                'whatsapp_body' => 'Return {return_number} of {total_amount} processed. — {business_name}',
                'in_app_title' => 'Return {return_number}',
                'in_app_body' => 'Return {return_number} for {contact_name} — {total_amount}.',
            ],
            'completed_sale_edited' => [
                'auto_send_in_app' => true,
                'email_subject' => 'Completed sale {invoice_no} was edited — {business_name}',
                'email_body' => '<p>Completed sale <strong>{invoice_no}</strong> was edited after collection.</p><p>Total: {previous_total} → {new_total} (paid {amount_paid}, status {payment_status}).</p><p>Reason: {reason}</p><p>Edited by: {edited_by}</p><p>— {business_name}</p>',
                'sms_body' => 'Completed sale {invoice_no} edited: total {previous_total} -> {new_total} (paid {amount_paid}). Reason: {reason}. — {business_name}',
                'whatsapp_body' => 'Completed sale {invoice_no} edited after payment: {previous_total} → {new_total} (paid {amount_paid}). Reason: {reason}. — {business_name}',
                'in_app_title' => 'Completed sale edited — {invoice_no}',
                'in_app_body' => '{invoice_no} edited by {edited_by}: total {previous_total} → {new_total} (paid {amount_paid}). Reason: {reason}.',
            ],
            'proforma_sent' => [
                'email_subject' => 'Proforma invoice {proforma_number} from {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>Please find proforma invoice <strong>{proforma_number}</strong> dated {doc_date} totalling <strong>{total_amount}</strong>.</p><p>{items_table}</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Proforma {proforma_number} of {total_amount} issued by {business_name}.',
                'whatsapp_body' => 'Proforma {proforma_number} of {total_amount} issued. — {business_name}',
                'in_app_title' => 'Proforma {proforma_number} sent',
                'in_app_body' => 'Proforma {proforma_number} sent to {contact_name} — {total_amount}.',
            ],
            'quotation_sent' => [
                'email_subject' => 'Quotation {quote_number} from {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>Please find quotation <strong>{quote_number}</strong> dated {doc_date} totalling <strong>{total_amount}</strong>.</p><p>{items_table}</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Quotation {quote_number} of {total_amount} issued by {business_name}.',
                'whatsapp_body' => 'Quotation {quote_number} of {total_amount} issued. — {business_name}',
                'in_app_title' => 'Quotation {quote_number} sent',
                'in_app_body' => 'Quotation {quote_number} sent to {contact_name} — {total_amount}.',
            ],
            'statement_ledger' => [
                'email_subject' => 'Statement of Account — {statement_period} — {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>Please find attached your statement of account for <strong>{statement_period}</strong> ({statement_from} – {statement_to}).</p><p>Opening balance: <strong>{opening_balance}</strong><br>Total invoiced: {total_debit}<br>Total paid: {total_credit}<br>Closing balance: <strong>{closing_balance}</strong></p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Dear {contact_name}, your {business_name} statement for {statement_period} is ready. Closing balance: {closing_balance}.',
                'whatsapp_body' => 'Dear {contact_name}, your statement of account for {statement_period} is attached. Closing balance: {closing_balance}. — {business_name}',
                'in_app_title' => 'Statement sent — {contact_name}',
                'in_app_body' => 'Statement of account for {statement_period} sent to {contact_name}. Closing balance {closing_balance}.',
            ],
            'purchase_order' => [
                'email_subject' => 'Purchase order {po_number} from {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>Please find purchase order <strong>{po_number}</strong> dated {doc_date} totalling <strong>{total_amount}</strong>.</p><p>{items_table}</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Purchase order {po_number} of {total_amount} issued by {business_name}.',
                'whatsapp_body' => 'Purchase order {po_number} of {total_amount} issued. — {business_name}',
                'in_app_title' => 'PO {po_number} issued',
                'in_app_body' => 'Purchase order {po_number} sent to {contact_name} — {total_amount}.',
            ],
            'purchase_payment_paid' => [
                'email_subject' => 'Payment made for PO {po_number} — {business_name}',
                'email_body' => '<p>Dear {contact_name},</p><p>We have made a payment of <strong>{payment_amount}</strong> ({payment_method}, ref {payment_no}) against purchase order {po_number}. Remaining balance: {due_amount}.</p><p>Regards,<br>{business_name}</p>',
                'sms_body' => 'Payment of {payment_amount} made for PO {po_number}. Balance: {due_amount}. — {business_name}',
                'whatsapp_body' => 'Payment of {payment_amount} made for PO {po_number}. — {business_name}',
                'in_app_title' => 'Payment paid — {po_number}',
                'in_app_body' => '{payment_amount} paid to {contact_name} on PO {po_number}.',
            ],
            'low_stock_alert' => [
                'email_subject' => 'Low stock alert — {product_count} product(s) at/below reorder level',
                'email_body' => '<p>The following products are at or below their reorder level:</p><p>{products_table}</p><p>— {business_name}</p>',
                'sms_body' => "Low stock: {product_count} product(s) at/below reorder level:\n{products_list}\n— {business_name}",
                'whatsapp_body' => "Low stock alert — {product_count} product(s) need reordering:\n{products_list}\n— {business_name}",
                'in_app_title' => 'Low stock — {product_count} product(s)',
                'in_app_body' => "{product_count} product(s) at or below reorder level:\n{products_list}",
            ],
            'expiry_alert' => [
                'email_subject' => 'Expiry alert — {batch_count} batch(es) expiring within {expiry_days} days',
                'email_body' => '<p>Batches expiring within <strong>{expiry_days}</strong> days (and expired stock still held — {expired_count}):</p><p>{batches_table}</p><p>Write expired stock off via Stock Adjustment; sell near-expiry stock first (FEFO).</p><p>— {business_name}</p>',
                'sms_body' => "Expiry alert: {batch_count} batch(es) expiring within {expiry_days}d, {expired_count} already expired:\n{batches_list}\n— {business_name}",
                'whatsapp_body' => "Expiry alert — {batch_count} batch(es) expiring within {expiry_days} days:\n{batches_list}\n— {business_name}",
                'in_app_title' => 'Expiry alert — {batch_count} batch(es)',
                'in_app_body' => "{batch_count} batch(es) expiring within {expiry_days} days; {expired_count} already expired with stock:\n{batches_list}",
            ],
            'daily_sales_summary' => [
                'email_subject' => 'Daily sales summary — {summary_date}',
                'email_body' => '<p>Daily summary for <strong>{summary_date}</strong>:</p><ul><li>Sales: {sales_count} invoice(s), total {sales_total}</li><li>Payments received: {payments_total}</li><li>Top items: {top_items}</li></ul><p>— {business_name}</p>',
                'sms_body' => 'Summary {summary_date}: {sales_count} sales totalling {sales_total}, payments {payments_total}. — {business_name}',
                'whatsapp_body' => 'Daily summary {summary_date}: {sales_count} sales, {sales_total} total. — {business_name}',
                'in_app_title' => 'Daily summary — {summary_date}',
                'in_app_body' => '{sales_count} sale(s) totalling {sales_total}; payments {payments_total}. Top: {top_items}',
            ],
            'security_alert' => [
                'email_subject' => 'SECURITY ALERT — {event} — {business_name}',
                'email_body' => '<p><strong>Security event:</strong> {event}</p><p><strong>Actor:</strong> {actor}<br><strong>Subject:</strong> {subject_name}<br><strong>Detail:</strong> {detail}<br><strong>IP:</strong> {ip_address}<br><strong>Time:</strong> {occurred_at}</p><p>— {business_name} security monitor</p>',
                'sms_body' => 'SECURITY: {event} — {subject_name} by {actor} at {occurred_at}. — {business_name}',
                'whatsapp_body' => 'SECURITY ALERT: {event} — {subject_name} by {actor} at {occurred_at}. — {business_name}',
                'in_app_title' => '⚠ {event}',
                'in_app_body' => '{event} — {subject_name}. Actor: {actor}. {detail} IP: {ip_address}. {occurred_at}',
            ],
        ];

        $tpl = $defaults[$key] ?? [];

        // Only in-app is enabled by default — outbound channels stay off
        // until the company configures gateways. Exception: statement_ledger
        // emails default ON — it replaces the old always-on monthly
        // statement mailer, so disabling it by default would silently stop
        // a live feature.
        $staffAlert = in_array($key, ['low_stock_alert', 'expiry_alert', 'daily_sales_summary', 'security_alert', 'completed_sale_edited'], true);

        return $tpl + [
            'auto_send_in_app' => $staffAlert,
            'auto_send_push' => $staffAlert,
            'auto_send_email' => $key === 'statement_ledger',
            'auto_send_sms' => false,
            'auto_send_whatsapp' => false,
            'is_active' => true,
        ];
    }
}
