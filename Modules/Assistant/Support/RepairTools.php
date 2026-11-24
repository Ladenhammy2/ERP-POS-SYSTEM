<?php

namespace Modules\Assistant\Support;

use App\Models\Branch;
use App\Models\POSbot\Customer;
use App\Models\User;
use Illuminate\Http\Request;
use Modules\Repair\Http\Controllers\JobSheetController;
use Modules\Repair\Http\Controllers\RepairSettingController;
use Modules\Repair\Models\RepBrand;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepStatus;

/**
 * Repair module tools — reads over job sheets, statuses and the job card.
 * Everything replays the page controllers, so branch scoping, permission
 * gates and privacy masking (serials masked unless repair.manage) are the
 * same ones the Repair pages apply.
 */
trait RepairTools
{
    private const REPAIR_TOOLS = [
        'list_repair_jobs' => [
            'description' => 'Repair module: list repair job sheets — job number, customer, device, masked serial, technician, status, expected date, estimate and linked invoice. Search by job number, serial, customer, technician, brand, model or invoice; filter by status, technician, brand, branch, date range or open-only; sort and page. Requires repair.job_sheets.view or manage.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Job number, serial fragment, customer, technician, brand/model or invoice'],
                'status' => ['type' => 'string', 'description' => 'Status name e.g. "in progress" — or "open" for everything not closed'],
                'technician' => ['type' => 'string', 'description' => 'Technician name'],
                'brand' => ['type' => 'string', 'description' => 'Device brand name'],
                'branch' => ['type' => 'string', 'description' => 'Branch name or "head office"'],
                'open_only' => ['type' => 'boolean', 'description' => 'true = hide closed/delivered/cancelled jobs'],
                'from' => ['type' => 'string', 'description' => 'Taken in on/after, YYYY-MM-DD'],
                'to' => ['type' => 'string', 'description' => 'Taken in on/before, YYYY-MM-DD'],
                'sort' => ['type' => 'string', 'enum' => ['newest', 'expected', 'customer', 'device', 'technician', 'status', 'job number', 'invoice'], 'description' => 'Default newest first'],
                'limit' => ['type' => 'integer', 'description' => 'Rows per page, default 15'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => ['repair.job_sheets.view', 'repair.job_sheets.manage'],
            'module' => 'Repair',
            'handler' => 't_list_repair_jobs',
        ],
        'get_repair_job' => [
            'description' => 'Repair module: the full job-sheet card — customer, device (brand, model, masked serial), current status and the complete move history, checklist results, issue and technician notes, parts with their state, deposits held, the linked invoice and its balance, warranty. The stored device passcode is never shown — only whether one exists. Requires repair.job_sheets.view or manage.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number, e.g. JS-0007 — or part of it'],
            ],
            'permission' => ['repair.job_sheets.view', 'repair.job_sheets.manage'],
            'module' => 'Repair',
            'handler' => 't_get_repair_job',
        ],
        'repair_statuses' => [
            'description' => 'Repair module: the repair pipeline — every configured status in order, which one is the starting status, which close the job, which hand the device back to the customer, and which message the customer. Requires repair.job_sheets.view, manage or repair.settings.manage.',
            'parameters' => [],
            'permission' => ['repair.job_sheets.view', 'repair.job_sheets.manage', 'repair.settings.manage'],
            'module' => 'Repair',
            'handler' => 't_repair_statuses',
        ],
        'create_repair_job' => [
            'description' => 'Repair module: take in a device — create a repair job sheet with the whole intake form: customer (existing, or pass customer_name to quick-register one), brand/model, serial or IMEI, device passcode, condition notes, intake checklist + results, issue, technician, expected delivery, estimate, warranty days and parts (estimated or reserved). Previews first, then needs confirm_token. Requires repair.job_sheets.manage.',
            'parameters' => [
                'customer' => ['type' => 'string', 'description' => 'Existing customer name/code/phone'],
                'customer_name' => ['type' => 'string', 'description' => 'Register a NEW customer with this name when customer is not given'],
                'customer_phone' => ['type' => 'string'], 'customer_email' => ['type' => 'string'],
                'brand' => ['type' => 'string'], 'model' => ['type' => 'string'],
                'serial' => ['type' => 'string', 'description' => 'Serial number or IMEI — flagged serials are refused'],
                'device_passcode' => ['type' => 'string', 'description' => 'Device PIN/pattern — stored encrypted, never shown again'],
                'condition' => ['type' => 'string', 'description' => 'Physical condition at intake'],
                'checklist' => ['type' => 'string', 'description' => 'Intake checklist name'],
                'checklist_results' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => '[{label, checked, note?}]'],
                'issue' => ['type' => 'string', 'description' => 'Reported fault'],
                'technician' => ['type' => 'string', 'description' => 'Technician name'],
                'expected' => ['type' => 'string', 'description' => 'Expected delivery date YYYY-MM-DD'],
                'estimate' => ['type' => 'number', 'description' => 'Estimated charge'],
                'warranty_days' => ['type' => 'integer', 'description' => 'Warranty on this job; 0 = none, omit = company default'],
                'status' => ['type' => 'string', 'description' => 'Starting status name — default pipeline start'],
                'branch' => ['type' => 'string', 'description' => 'Branch name — default session branch'],
                'parts' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => '[{product, quantity, price, reserved}] — reserved:true reserves stock now, else estimate-only'],
            ],
            'permission' => 'repair.job_sheets.manage',
            'module' => 'Repair',
            'handler' => 't_create_repair_job',
        ],
        'update_repair_job' => [
            'description' => 'Repair module: edit an open job sheet — merge only the fields given (technician, expected date, estimate, warranty, issue, condition, notes, brand/model/serial, checklist, parts replacement, device passcode). Once a job is invoiced or closed only technician notes can change. Previews first, then needs confirm_token. Requires repair.job_sheets.manage.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number'],
                'customer' => ['type' => 'string'], 'brand' => ['type' => 'string'], 'model' => ['type' => 'string'],
                'serial' => ['type' => 'string'],
                'device_passcode' => ['type' => 'string', 'description' => 'Replace the stored passcode — blank keeps it'],
                'condition' => ['type' => 'string'], 'issue' => ['type' => 'string'],
                'technician_notes' => ['type' => 'string', 'description' => 'The one field still editable after invoicing'],
                'technician' => ['type' => 'string'], 'expected' => ['type' => 'string'],
                'estimate' => ['type' => 'number'], 'warranty_days' => ['type' => 'integer'],
                'checklist' => ['type' => 'string'],
                'checklist_results' => ['type' => 'array', 'items' => ['type' => 'object']],
                'status' => ['type' => 'string', 'description' => 'Move to this status — goes through the guarded transition'],
                'parts' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Full replacement set [{product, quantity, price, reserved}] — replaces every non-consumed line'],
            ],
            'permission' => 'repair.job_sheets.manage',
            'module' => 'Repair',
            'handler' => 't_update_repair_job',
        ],
        'change_repair_job_status' => [
            'description' => 'Repair module: move a job to another status by name. Technicians move between working steps; closing/cancelling needs the job-sheets manage grant; a status that hands the device back needs a fully paid invoice (or the release-unpaid grant plus a written reason); a held deposit blocks closing. Previews first, then needs confirm_token. Requires repair.job_sheets.status or manage.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number'],
                'status' => ['type' => 'string', 'required' => true, 'description' => 'Target status name, e.g. "ready for pickup"'],
                'note' => ['type' => 'string', 'description' => 'Optional note on the move — REQUIRED when releasing an unpaid repair'],
            ],
            'permission' => ['repair.job_sheets.status', 'repair.job_sheets.manage', 'repair.manage'],
            'module' => 'Repair',
            'handler' => 't_change_repair_job_status',
        ],
        'archive_repair_job' => [
            'description' => 'Repair module: archive an open, never-invoiced job sheet — the audited way an off-book repair disappears. Reason required. Invoiced jobs, closed jobs, jobs holding deposits and jobs with consumed parts cannot be archived. Previews first, then needs confirm_token. Requires repair.archive_jobs.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why this job is being archived — written to the audit trail, min 5 chars'],
            ],
            'permission' => 'repair.archive_jobs',
            'module' => 'Repair',
            'handler' => 't_archive_repair_job',
        ],
        'list_repair_deposits' => [
            'description' => 'Repair module: deposits held on a job — each deposit with remaining balance, who received it and any refunds, plus the held total and the suggested amount from settings.',
            'parameters' => ['job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number']],
            'permission' => ['repair.invoices.view', 'repair.invoices.manage'],
            'module' => 'Repair',
            'handler' => 't_list_repair_deposits',
        ],
        'take_repair_deposit' => [
            'description' => 'Repair module: take a deposit on an open job — real money: posts to the cash drawer or accounting and lands in the audit trail. Previews first, then needs confirm_token. Requires repair.invoices.manage.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number'],
                'amount' => ['type' => 'number', 'required' => true, 'description' => 'Deposit amount'],
                'method' => ['type' => 'string', 'required' => true, 'description' => 'cash, bank transfer, cheque, mobile money, or unlinked cash'],
                'account' => ['type' => 'string', 'description' => 'Payment account name — required for non-cash methods'],
                'reference' => ['type' => 'string'], 'notes' => ['type' => 'string'],
            ],
            'permission' => 'repair.invoices.manage',
            'module' => 'Repair',
            'handler' => 't_take_repair_deposit',
        ],
        'refund_repair_deposit' => [
            'description' => 'Repair module: refund all or part of a deposit back to the customer — real money out, audited. You cannot refund a deposit you received yourself (a repair manager can). Reason required. Previews first, then needs confirm_token. Requires repair.refund_deposits.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number'],
                'deposit' => ['type' => 'string', 'description' => 'Deposit number or position (first/last) — needed when the job holds several'],
                'amount' => ['type' => 'number', 'description' => 'Refund amount — default the whole remaining balance'],
                'method' => ['type' => 'string', 'required' => true, 'description' => 'cash, bank transfer, cheque, mobile money, or unlinked cash'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why the money goes back — audited, min 5 chars'],
                'account' => ['type' => 'string'], 'reference' => ['type' => 'string'],
            ],
            'permission' => 'repair.refund_deposits',
            'module' => 'Repair',
            'handler' => 't_refund_repair_deposit',
        ],
        'list_repair_invoices' => [
            'description' => 'Repair module: the repair-invoice ledger — invoice, job sheet, customer, date, total, paid, balance and payment state. Search by invoice/job/customer, filter by payment state, branch and dates, sort and page.',
            'parameters' => [
                'search' => ['type' => 'string'],
                'payment_status' => ['type' => 'string', 'description' => 'paid, unpaid, or partial'],
                'branch' => ['type' => 'string', 'description' => 'Branch name'],
                'from' => ['type' => 'string'], 'to' => ['type' => 'string'],
                'sort' => ['type' => 'string', 'description' => 'invoice_no, job_sheet_no, customer, sale_date, grand_total, balance_due, payment_status, due_date'],
                'dir' => ['type' => 'string'], 'limit' => ['type' => 'integer'], 'page' => ['type' => 'integer'],
            ],
            'permission' => ['repair.invoices.view', 'repair.invoices.manage'],
            'module' => 'Repair',
            'handler' => 't_list_repair_invoices',
        ],
        'create_repair_invoice' => [
            'description' => 'Repair module: bill a job — turns the job sheet into a real invoice: labor/diagnostic charges, parts consumption (reserved stock leaves inventory), any held deposit auto-applies, payments post to the drawer/accounting, and the job locks to notes-only. Previews the full bill first, then needs confirm_token. Requires repair.invoices.manage.',
            'parameters' => [
                'job' => ['type' => 'string', 'required' => true, 'description' => 'Job-sheet number'],
                'charges' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => '[{kind: labor|diagnostic, amount, tax_rate?}]'],
                'items' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Extra product lines [{product, quantity, price, tax_rate?, notes?}]'],
                'exclude_parts' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Job parts NOT to bill — part position or product name'],
                'parts_tax_rate' => ['type' => 'number'], 'order_tax_rate' => ['type' => 'number'],
                'discount' => ['type' => 'string', 'description' => 'Invoice discount, e.g. "10%" or "500" (fixed)'],
                'due_date' => ['type' => 'string'], 'notes' => ['type' => 'string'],
                'payments' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => '[{method, amount, date?, account?, reference?, notes?}]'],
            ],
            'permission' => 'repair.invoices.manage',
            'module' => 'Repair',
            'handler' => 't_create_repair_invoice',
        ],
        'collect_repair_payment' => [
            'description' => 'Repair module: collect payment on a repair invoice — same write path as the sale-payment page (drawer gate, backdate policy, accounting). Previews first, then needs confirm_token. Requires repair.invoices.manage.',
            'parameters' => [
                'job' => ['type' => 'string', 'description' => 'Job-sheet number — or pass invoice'],
                'invoice' => ['type' => 'string', 'description' => 'Invoice number'],
                'amount' => ['type' => 'number', 'required' => true],
                'method' => ['type' => 'string', 'required' => true, 'description' => 'cash, bank transfer, cheque, mobile money, or unlinked cash'],
                'date' => ['type' => 'string', 'description' => 'Payment date — default today'],
                'account' => ['type' => 'string'], 'reference' => ['type' => 'string'], 'notes' => ['type' => 'string'],
            ],
            'permission' => 'repair.invoices.manage',
            'module' => 'Repair',
            'handler' => 't_collect_repair_payment',
        ],
        'void_repair_invoice' => [
            'description' => 'Repair module: void a repair invoice — restores consumed parts to stock, voids its accounting, releases held deposits back, and un-links the job so it can be re-billed. Reason required; you cannot void an invoice you created yourself (a repair manager can); any collected payments must be reversed first. Previews first, then needs confirm_token. Requires repair.void_invoices.',
            'parameters' => [
                'job' => ['type' => 'string', 'description' => 'Job-sheet number — or pass invoice'],
                'invoice' => ['type' => 'string'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why the invoice is voided — audited, min 5 chars'],
            ],
            'permission' => 'repair.void_invoices',
            'module' => 'Repair',
            'handler' => 't_void_repair_invoice',
        ],
        'send_repair_invoice_notification' => [
            'description' => 'Repair module: send the repair invoice to the customer by email, SMS, or WhatsApp — a real external message. Previews first, then needs confirm_token. Requires repair.invoices.manage and the Notifications module.',
            'parameters' => [
                'job' => ['type' => 'string', 'description' => 'Job-sheet number — or pass invoice'],
                'invoice' => ['type' => 'string'],
                'channels' => ['type' => 'array', 'items' => ['type' => 'string'], 'required' => true, 'description' => 'email, sms, whatsapp — one or more'],
            ],
            'permission' => 'repair.invoices.manage',
            'module' => 'Repair',
            'handler' => 't_send_repair_invoice_notification',
        ],
        'list_repair_brands' => [
            'description' => 'Repair module: the device-brand catalog — brand names, categories, model counts, and whether each is active.',
            'parameters' => [
                'search' => ['type' => 'string'], 'limit' => ['type' => 'integer'], 'page' => ['type' => 'integer'],
            ],
            'permission' => ['repair.brands.manage', 'repair.job_sheets.view', 'repair.job_sheets.manage'],
            'module' => 'Repair',
            'handler' => 't_list_repair_brands',
        ],
        'list_repair_models' => [
            'description' => 'Repair module: device models — all of them, or under one brand.',
            'parameters' => [
                'brand' => ['type' => 'string', 'description' => 'Brand name — omit for all models'],
                'search' => ['type' => 'string'], 'limit' => ['type' => 'integer'], 'page' => ['type' => 'integer'],
            ],
            'permission' => ['repair.brands.manage', 'repair.job_sheets.view', 'repair.job_sheets.manage'],
            'module' => 'Repair',
            'handler' => 't_list_repair_models',
        ],
        'create_repair_brand' => [
            'description' => 'Repair module: add a device brand to the shared catalog (e.g. Tecno, Samsung). Audited. Previews first, then needs confirm_token. Requires repair.brands.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'category' => ['type' => 'string', 'description' => 'Device category, e.g. Phone, Laptop'],
            ],
            'permission' => 'repair.brands.manage',
            'module' => 'Repair',
            'handler' => 't_create_repair_brand',
        ],
        'update_repair_brand' => [
            'description' => 'Repair module: rename a brand, change its category, or deactivate it. A brand used by job sheets cannot be deactivated. Previews first, then needs confirm_token. Requires repair.brands.manage.',
            'parameters' => [
                'brand' => ['type' => 'string', 'required' => true, 'description' => 'Current brand name'],
                'name' => ['type' => 'string'], 'category' => ['type' => 'string'],
                'active' => ['type' => 'boolean', 'description' => 'false hides it from pickers — blocked while in use'],
            ],
            'permission' => 'repair.brands.manage',
            'module' => 'Repair',
            'handler' => 't_update_repair_brand',
        ],
        'delete_repair_brand' => [
            'description' => 'Repair module: remove a brand from pickers (deactivates it — audited). Refuses while any job sheet uses it. Previews first, then needs confirm_token. Requires repair.brands.manage.',
            'parameters' => ['brand' => ['type' => 'string', 'required' => true]],
            'permission' => 'repair.brands.manage',
            'module' => 'Repair',
            'handler' => 't_delete_repair_brand',
        ],
        'create_repair_model' => [
            'description' => 'Repair module: add a device model under a brand (e.g. Camon 30 under Tecno). Audited. Previews first, then needs confirm_token. Requires repair.brands.manage.',
            'parameters' => [
                'brand' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'repair.brands.manage',
            'module' => 'Repair',
            'handler' => 't_create_repair_model',
        ],
        'update_repair_model' => [
            'description' => 'Repair module: rename a device model or deactivate it. A model used by job sheets cannot be deactivated. Previews first, then needs confirm_token. Requires repair.brands.manage.',
            'parameters' => [
                'model' => ['type' => 'string', 'required' => true, 'description' => 'Current model name'],
                'name' => ['type' => 'string'],
                'active' => ['type' => 'boolean'],
            ],
            'permission' => 'repair.brands.manage',
            'module' => 'Repair',
            'handler' => 't_update_repair_model',
        ],
        'delete_repair_model' => [
            'description' => 'Repair module: remove a device model from pickers (deactivates it — audited). Refuses while any job sheet uses it. Previews first, then needs confirm_token. Requires repair.brands.manage.',
            'parameters' => ['model' => ['type' => 'string', 'required' => true]],
            'permission' => 'repair.brands.manage',
            'module' => 'Repair',
            'handler' => 't_delete_repair_model',
        ],
        'create_repair_status' => [
            'description' => 'Repair module: add a pipeline status (e.g. "Awaiting Parts") — optional color, whether new jobs start there, whether it closes the job, hands the device back (always closing too), or messages the customer. Audited. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'color' => ['type' => 'string', 'description' => 'Colour name or hex, e.g. amber or #f59e0b'],
                'is_default' => ['type' => 'boolean', 'description' => 'New jobs start here — replaces the current default'],
                'closes_job' => ['type' => 'boolean', 'description' => 'Moving to this status closes the job'],
                'hands_device_back' => ['type' => 'boolean', 'description' => 'The device leaves the counter — implies closes_job and needs a paid invoice'],
                'notifies_customer' => ['type' => 'boolean'],
            ],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_create_repair_status',
        ],
        'update_repair_status' => [
            'description' => 'Repair module: rename/recolor a pipeline status or change its behaviour. On a status jobs already use, the close/release behaviour is locked — create a new status instead. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => [
                'status' => ['type' => 'string', 'required' => true, 'description' => 'Current status name'],
                'name' => ['type' => 'string'], 'color' => ['type' => 'string'],
                'is_default' => ['type' => 'boolean'], 'closes_job' => ['type' => 'boolean'],
                'hands_device_back' => ['type' => 'boolean'], 'notifies_customer' => ['type' => 'boolean'],
            ],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_update_repair_status',
        ],
        'delete_repair_status' => [
            'description' => 'Repair module: delete a pipeline status. Refuses while jobs use it and never deletes the default — set another status as default first. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => ['status' => ['type' => 'string', 'required' => true]],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_delete_repair_status',
        ],
        'list_repair_checklists' => [
            'description' => 'Repair module: intake checklists — name, linked brand, how many items, and the item labels.',
            'parameters' => [],
            'permission' => ['repair.settings.manage', 'repair.job_sheets.view', 'repair.job_sheets.manage'],
            'module' => 'Repair',
            'handler' => 't_list_repair_checklists',
        ],
        'create_repair_checklist' => [
            'description' => 'Repair module: create an intake checklist — a name, optional brand link, and the item labels technicians tick off. Audited. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'brand' => ['type' => 'string', 'description' => 'Limit this checklist to one brand'],
                'items' => ['type' => 'array', 'items' => ['type' => 'string'], 'required' => true, 'description' => 'Item labels, e.g. ["Screen intact", "Charges on"]'],
            ],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_create_repair_checklist',
        ],
        'update_repair_checklist' => [
            'description' => 'Repair module: rename a checklist, re-link its brand, replace the item list, or deactivate it. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => [
                'checklist' => ['type' => 'string', 'required' => true],
                'name' => ['type' => 'string'], 'brand' => ['type' => 'string'],
                'items' => ['type' => 'array', 'items' => ['type' => 'string']],
                'active' => ['type' => 'boolean'],
            ],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_update_repair_checklist',
        ],
        'delete_repair_checklist' => [
            'description' => 'Repair module: delete an intake checklist. If jobs already use it the page deactivates instead — I do the same. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => ['checklist' => ['type' => 'string', 'required' => true]],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_delete_repair_checklist',
        ],
        'repair_settings' => [
            'description' => 'Repair module: the repair settings card — job-sheet prefix, receipt terms/paper/barcode, labor and diagnostic billing products, the status jobs land on after invoicing, suggested deposit %, default warranty, data-retention days, and which customer-notification channels are on.',
            'parameters' => [],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_repair_settings',
        ],
        'update_repair_settings' => [
            'description' => 'Repair module: change repair settings — prefix, receipt terms/paper/barcode, labor or diagnostic billing product, post-invoice status, suggested deposit %, default warranty days, retention days, notification texts and channel toggles. Only the fields given change. Audited. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => [
                'job_prefix' => ['type' => 'string', 'description' => 'Job-sheet number prefix — letters, digits, dash only'],
                'terms' => ['type' => 'string', 'description' => 'Receipt terms and conditions'],
                'barcode' => ['type' => 'string', 'description' => 'qr, code128, or none'],
                'paper' => ['type' => 'string', 'description' => 'A4, A5, or thermal'],
                'labor_product' => ['type' => 'string', 'description' => 'Product labor charges bill through'],
                'diagnostic_product' => ['type' => 'string'],
                'post_invoice_status' => ['type' => 'string', 'description' => 'Status name jobs move to once invoiced'],
                'deposit_percent' => ['type' => 'number', 'description' => 'Suggested deposit % of the estimate — 0 turns the hint off'],
                'warranty_days' => ['type' => 'integer', 'description' => 'Default warranty on new jobs — 0 for none'],
                'retention_days' => ['type' => 'integer', 'description' => 'Anonymize closed-job personal data after N days — 0 keeps it'],
                'notify_subject' => ['type' => 'string'],
                'email_body' => ['type' => 'string'], 'sms_body' => ['type' => 'string'], 'whatsapp_body' => ['type' => 'string'],
                'email_enabled' => ['type' => 'boolean'], 'sms_enabled' => ['type' => 'boolean'],
                'whatsapp_enabled' => ['type' => 'boolean'], 'in_app_enabled' => ['type' => 'boolean'],
            ],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_update_repair_settings',
        ],
        'list_imei_flags' => [
            'description' => 'Repair module: the serial/IMEI blocklist — flagged devices are refused at intake at every branch. Serials are masked unless you hold repair.manage.',
            'parameters' => [],
            'permission' => ['repair.settings.manage', 'repair.job_sheets.manage'],
            'module' => 'Repair',
            'handler' => 't_list_imei_flags',
        ],
        'flag_repair_serial' => [
            'description' => 'Repair module: block a serial/IMEI at intake — stolen or fraudulent devices get refused at every branch. Reason required, audited. Matching is normalized so case and dashes do not matter. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => [
                'serial' => ['type' => 'string', 'required' => true, 'description' => 'Serial or IMEI to block, min 4 chars'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why it is blocked — audited, min 5 chars'],
            ],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_flag_repair_serial',
        ],
        'unflag_repair_serial' => [
            'description' => 'Repair module: remove a serial/IMEI from the blocklist so it can be taken in again. Audited. Previews first, then needs confirm_token. Requires repair.settings.manage.',
            'parameters' => ['serial' => ['type' => 'string', 'required' => true, 'description' => 'Flagged serial or IMEI']],
            'permission' => 'repair.settings.manage',
            'module' => 'Repair',
            'handler' => 't_unflag_repair_serial',
        ],
    ];

    // =====================================================================
    // Reads
    // =====================================================================

    private function t_list_repair_jobs(array $a, $user): array
    {
        $params = [];
        if ($search = trim((string) ($a['search'] ?? ''))) {
            $params['search'] = $search;
        }
        if ($status = trim((string) ($a['status'] ?? ''))) {
            if (mb_strtolower($status) === 'open') {
                $params['active_only'] = 1;
            } else {
                $st = RepStatus::where('name', 'like', "%{$status}%")->orderBy('sort_order')->first();
                if (! $st) {
                    return ['summary' => "No repair status matching '{$status}' — run repair_statuses for the list."];
                }
                $params['status_id'] = $st->id;
            }
        }
        if (! empty($a['open_only'])) {
            $params['active_only'] = 1;
        }
        if ($tech = trim((string) ($a['technician'] ?? ''))) {
            $u = User::where('name', 'like', "%{$tech}%")->orderBy('name')->first();
            if (! $u) {
                return ['summary' => "No technician matching '{$tech}'."];
            }
            $params['technician_id'] = $u->id;
        }
        if ($brand = trim((string) ($a['brand'] ?? ''))) {
            $b = RepBrand::where('name', 'like', "%{$brand}%")->orderBy('name')->first();
            if (! $b) {
                return ['summary' => "No device brand matching '{$brand}'."];
            }
            $params['brand_id'] = $b->id;
        }
        if ($branch = trim((string) ($a['branch'] ?? ''))) {
            if (in_array(mb_strtolower($branch), ['head office', 'company', 'all branches'], true)) {
                $params['branch_id'] = 0;
            } else {
                $br = Branch::where('name', 'like', "%{$branch}%")->orderBy('name')->first();
                if (! $br) {
                    return ['summary' => "No branch matching '{$branch}'."];
                }
                $params['branch_id'] = $br->id;
            }
        }
        foreach (['from', 'to'] as $k) {
            if ($v = trim((string) ($a[$k] ?? ''))) {
                $params[$k] = $v;
            }
        }
        $sortMap = [
            'newest' => null, 'expected' => ['expected_delivery_at', 'asc'],
            'customer' => ['customer', 'asc'], 'device' => ['device', 'asc'],
            'technician' => ['technician', 'asc'], 'status' => ['status', 'asc'],
            'job number' => ['job_sheet_no', 'asc'], 'invoice' => ['sale', 'asc'],
        ];
        if ($s = $sortMap[mb_strtolower((string) ($a['sort'] ?? 'newest'))] ?? null) {
            [$params['sort'], $params['dir']] = $s;
        }
        $params['per_page'] = min(100, max(1, (int) ($a['limit'] ?? 15)));
        $params['page'] = max(1, (int) ($a['page'] ?? 1));

        $res = $this->callSalesEndpoint(fn () => app(JobSheetController::class)
            ->index(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $paged = $res->getData(true);
        $rows = collect($paged['data'] ?? []);
        $total = (int) ($paged['total'] ?? $rows->count());
        if ($rows->isEmpty()) {
            return ['summary' => 'No repair jobs match that filter.'];
        }

        $unmasked = $user->hasPermission('repair.manage');
        return [
            'summary' => "{$total} repair job(s)."
                . (! $unmasked ? ' Serials are masked — a repair manager sees them in full.' : ''),
            'table' => self::tbl(
                [$this->col('job', 'Job sheet'), $this->col('customer', 'Customer'),
                    $this->col('device', 'Device'), $this->col('serial', 'Serial'),
                    $this->col('technician', 'Technician'), $this->col('status', 'Status'),
                    $this->col('expected', 'Expected', 'date'), $this->col('invoice', 'Invoice'),
                    $this->col('charge', 'Est. charge', 'currency')],
                $rows->map(fn ($r) => [
                    'job' => $r['job_sheet_no'],
                    'customer' => $r['customer']['name'] ?? '—',
                    'device' => trim(($r['brand']['name'] ?? '') . ' ' . ($r['device_model']['name'] ?? '')) ?: '—',
                    'serial' => $unmasked ? ($r['serial_imei'] ?? '—') : (JobSheetController::maskIdentifier($r['serial_imei'] ?? null) ?: '—'),
                    'technician' => $r['technician']['name'] ?? 'unassigned',
                    'status' => $r['status']['name'] ?? '—',
                    'expected' => $r['expected_delivery_at'] ?? null,
                    'invoice' => $r['sale']['invoice_no'] ?? '—',
                    'charge' => $r['estimated_charge'] !== null ? (float) $r['estimated_charge'] : null,
                ])->all()
            ),
        ];
    }

    private function t_get_repair_job(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            if ($job instanceof \Illuminate\Support\Collection) {
                return ['summary' => "Several job sheets match '{$a['job']}' — which one? " . $job->map(fn ($j) =>
                    $j->job_sheet_no . ' (' . ($j->customer?->name ?? 'no customer') . ')'
                )->implode(', ')];
            }
            return ['summary' => "No job sheet matching '{$a['job']}' — try the job-sheet number, e.g. JS-0007."];
        }

        $res = $this->callSalesEndpoint(fn () => app(JobSheetController::class)->show($job));
        if (is_array($res)) {
            return $res;
        }
        $p = $res->getData(true)['data'] ?? [];
        $unmasked = $user->hasPermission('repair.manage');
        $device = trim(($p['brand']['name'] ?? '') . ' ' . ($p['device_model']['name'] ?? '')) ?: '—';
        $serial = $unmasked ? ($p['serial_imei'] ?? '—')
            : (JobSheetController::maskIdentifier($p['serial_imei'] ?? null) ?: '—');
        $sale = $p['sale'] ?? null;
        $held = collect($p['deposits'] ?? [])
            ->sum(fn ($d) => (float) ($d['balance'] ?? 0));

        $data = array_filter([
            'customer' => $p['customer']['name'] ?? null,
            'device' => $device,
            'serial' => $serial !== '—' ? $serial : null,
            'passcode stored' => ! empty($p['has_password']) ? 'yes (contents are never shown)' : 'no',
            'status' => $p['status']['name'] ?? null,
            'technician' => $p['technician']['name'] ?? 'unassigned',
            'issue' => $p['issue_description'] ?? null,
            'condition at intake' => $p['condition_notes'] ?? null,
            'technician notes' => $p['technician_notes'] ?? null,
            'expected delivery' => $p['expected_delivery_at'] ? substr($p['expected_delivery_at'], 0, 10) : null,
            'estimated charge' => $p['estimated_charge'] !== null ? (float) $p['estimated_charge'] : null,
            'warranty' => ! empty($p['warranty_until']) ? 'until ' . substr($p['warranty_until'], 0, 10)
                : ((int) ($p['warranty_days'] ?? 0) > 0 ? (int) $p['warranty_days'] . ' days from collection' : null),
            'invoice' => $sale ? "{$sale['invoice_no']} — total {$sale['grand_total']}, "
                . $this->posLabel($sale['payment_status'] ?? '')
                . ((float) ($sale['balance_due'] ?? 0) > 0 ? ", {$sale['balance_due']} still owed" : '') : null,
            'deposit held' => $held > 0 ? round($held, 2) : null,
        ], fn ($v) => $v !== null);

        // Status timeline — the job's whole move history.
        $logs = collect($p['status_logs'] ?? []);
        $timeline = $logs->isEmpty() ? null : self::tbl(
            [$this->col('when', 'When', 'date'), $this->col('move', 'Move'),
                $this->col('by', 'By'), $this->col('note', 'Note')],
            $logs->map(fn ($l) => [
                'when' => $l['created_at'] ?? null,
                'move' => ($l['from_status']['name'] ?? 'intake') . ' → ' . ($l['to_status']['name'] ?? '—'),
                'by' => $l['changed_by']['name'] ?? '—',
                'note' => $l['note'] ?? '',
            ])->all()
        );

        $parts = collect($p['parts'] ?? []);
        $partsTbl = $parts->isEmpty() ? null : self::tbl(
            [$this->col('part', 'Part'), $this->col('qty', 'Qty', 'number'),
                $this->col('price', 'Price', 'currency'), $this->col('state', 'State')],
            $parts->map(fn ($pt) => [
                'part' => $pt['product']['name'] ?? '—',
                'qty' => (float) ($pt['quantity'] ?? 0),
                'price' => (float) ($pt['unit_price'] ?? 0),
                'state' => $this->posLabel($pt['status'] ?? ''),
            ])->all()
        );

        $out = [
            'summary' => "Job {$p['job_sheet_no']} — {$device} for " . ($p['customer']['name'] ?? 'walk-in')
                . ", {$p['status']['name']}" . ($sale ? ", invoiced as {$sale['invoice_no']}" : ', not yet billed') . '.',
            'data' => $data + ['job' => $p['job_sheet_no']],
        ];
        if ($partsTbl) {
            $out['parts'] = $partsTbl;
        }
        if ($timeline) {
            $out['history'] = $timeline;
        }
        // Checklist results when an intake checklist was recorded.
        $checklist = collect($p['checklist_results'] ?? [])->map(fn ($r) =>
            ($r['checked'] ?? false ? 'yes' : 'no') . ' — ' . ($r['label'] ?? '')
            . (! empty($r['note']) ? ' (' . $r['note'] . ')' : ''))->all();
        if ($checklist) {
            $out['data']['intake checklist'] = implode('; ', $checklist);
        }
        return $out;
    }

    private function t_repair_statuses(array $a): array
    {
        $res = $this->callSalesEndpoint(fn () => app(RepairSettingController::class)->statuses());
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No repair statuses configured yet — seed them under Repair → Settings.'];
        }
        return [
            'summary' => $rows->count() . ' repair status(es), in pipeline order.',
            'table' => self::tbl(
                [$this->col('status', 'Status'), $this->col('meaning', 'What it means')],
                $rows->map(fn ($s) => [
                    'status' => $s['name'],
                    'meaning' => implode(' · ', array_filter([
                        ! empty($s['is_default']) ? 'new jobs start here' : null,
                        ! empty($s['is_terminal']) ? 'closes the job' : null,
                        ! empty($s['releases_device']) ? 'hands the device back — needs a paid invoice' : null,
                        ! empty($s['notify_customer']) ? 'messages the customer' : null,
                    ])) ?: 'a working step',
                ])->all()
            ),
        ];
    }

    /** Resolve a job sheet by its number — exact, then partial. */
    private function repairJobResolve($ref): RepJobSheet|\Illuminate\Support\Collection|null
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        $exact = RepJobSheet::query()->with('customer:id,name')
            ->whereRaw('LOWER(job_sheet_no) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = RepJobSheet::query()->with('customer:id,name')
            ->where('job_sheet_no', 'like', "%{$ref}%")->orderByDesc('id')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    // =====================================================================
    // Writes — preview → confirm_token → real controller
    // =====================================================================

    private function t_create_repair_job(array $a, $user): array
    {
        // Customer: resolve an existing one, or mark a quick-register for confirm-time.
        $newCustomer = null;
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomer((string) $a['customer']);
            if (! $c instanceof Customer) {
                return $this->docResolutionMiss($c, 'customer', $a['customer']);
            }
            $customerId = $c->id;
            $customerLabel = $c->name;
        } elseif (trim((string) ($a['customer_name'] ?? '')) !== '') {
            $newCustomer = [
                'name' => trim((string) $a['customer_name']),
                'phone' => trim((string) ($a['customer_phone'] ?? '')) ?: null,
                'email' => trim((string) ($a['customer_email'] ?? '')) ?: null,
            ];
            $customerId = null;
            $customerLabel = "{$newCustomer['name']} (new — registered on confirm)";
        } else {
            return ['summary' => 'Which customer is this device for? Give an existing customer name — or customer_name to register a new one.'];
        }

        $built = $this->repairJobPayload($a);
        if (isset($built['error'])) {
            return $built['error'];
        }
        $payload = ['customer_id' => $customerId] + $built['payload'];
        $label = $built['label'];

        $what = "create a repair job for {$customerLabel}"
            . ($label !== '' ? " — {$label}" : '')
            . (! empty($payload['device_password']) ? ' — a passcode is stored encrypted, never shown again' : '')
            . ($newCustomer ? " — a NEW customer '{$newCustomer['name']}' is registered at the same time" : '');
        $scope = 'jobcreate:' . md5(json_encode($payload) . json_encode($newCustomer));
        if (! self::confirmTokenValid($a, 'create_repair_job', $scope, $user)) {
            return $this->repairPreview($a, $user, 'create_repair_job', $scope, $what);
        }

        // New customer registers first — same lookup endpoint the intake form uses.
        if ($newCustomer) {
            $cr = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\LookupController::class)
                ->storeCustomer(Request::create('', 'POST', $newCustomer)));
            if (is_array($cr)) {
                return $cr;
            }
            $payload['customer_id'] = $cr->getData(true)['data']['id'];
            $customerLabel = $newCustomer['name'] . ' (newly registered)';
        }

        $res = $this->callSalesEndpoint(fn () => app(JobSheetController::class)
            ->store(Request::create('', 'POST', $payload + ['client_request_id' => (string) \Illuminate\Support\Str::uuid()])));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $jobNo = $body['data']['job_sheet_no'] ?? 'the job';
        $warn = $body['imei_warning'] ?? null;
        return ['summary' => "Job sheet {$jobNo} created for {$customerLabel}."
            . ($warn ? " Heads-up: {$warn}." : '')];
    }

    private function t_update_repair_job(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }

        $locked = $job->sale_id || $job->status?->is_terminal;
        $given = collect($a)->except(['job', 'status', 'confirm_token'])->filter(fn ($v) => $v !== null && $v !== '')->keys();
        if ($locked && $given->diff(['technician_notes'])->isNotEmpty()) {
            return ['summary' => "Job {$job->job_sheet_no} is " . ($job->sale_id ? 'invoiced' : 'closed')
                . ' — only technician notes can be changed now. Fields that would be ignored: '
                . $given->diff(['technician_notes'])->implode(', ') . '.'];
        }

        $built = $this->repairJobPayload($a, true);
        if (isset($built['error'])) {
            return $built['error'];
        }
        $payload = $built['payload'];
        if ($payload === [] && empty($a['status'])) {
            return ['summary' => 'Nothing to change — give at least one field to update.'];
        }

        // A status move rides the same guarded transition as changeStatus.
        if (! empty($a['status'])) {
            $to = $this->repairStatusResolve($a['status']);
            if (! $to instanceof RepStatus) {
                return ['summary' => "No repair status matching '{$a['status']}' — run repair_statuses for the list."];
            }
            if ($deny = $this->repairStatusGuard($job, $to, $user, $a['note'] ?? null)) {
                return $deny;
            }
            $payload['status_id'] = $to->id;
        }

        $what = "update job {$job->job_sheet_no}"
            . ($built['label'] !== '' ? " — {$built['label']}" : '')
            . (! empty($a['status']) ? " — move it to '{$to->name}'" : '');
        $scope = 'jobedit:' . $job->id . ':' . $job->updated_at . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_repair_job', $scope, $user)) {
            return $this->repairPreview($a, $user, 'update_repair_job', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(JobSheetController::class)
            ->update(Request::create('', 'PUT', $payload), $job));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Job {$job->job_sheet_no} updated."];
    }

    private function t_change_repair_job_status(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }
        $to = $this->repairStatusResolve($a['status'] ?? '');
        if (! $to instanceof RepStatus) {
            return ['summary' => "No repair status matching '{$a['status']}' — run repair_statuses for the list."];
        }
        if ((int) $job->status_id === (int) $to->id) {
            return ['summary' => "Job {$job->job_sheet_no} is already {$to->name} — nothing to do."];
        }
        if ($deny = $this->repairStatusGuard($job, $to, $user, $a['note'] ?? null)) {
            return $deny;
        }

        $effects = implode('; ', array_filter([
            $to->is_terminal ? 'closes the job — any stored passcode is purged and held parts are released' : null,
            $to->releases_device ? 'hands the device back — the warranty clock starts' : null,
            $to->notify_customer ? 'the customer is notified' : null,
        ]));
        $what = "move job {$job->job_sheet_no} from " . ($job->status?->name ?? '—') . " to {$to->name}"
            . ($effects ? " — {$effects}" : '')
            . (! empty($a['note']) ? ' — your note is recorded' : '');
        $scope = 'jobstatus:' . $job->id . ':' . $to->id . ':' . $job->updated_at;
        if (! self::confirmTokenValid($a, 'change_repair_job_status', $scope, $user)) {
            return $this->repairPreview($a, $user, 'change_repair_job_status', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(JobSheetController::class)
            ->changeStatus(Request::create('', 'POST', [
                'status_id' => $to->id,
                'note' => isset($a['note']) ? trim((string) $a['note']) : null,
            ]), $job));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Job {$job->job_sheet_no} moved to {$to->name}."
            . ($to->notify_customer ? ' The customer was notified.' : '')];
    }

    private function t_archive_repair_job(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            return ['summary' => 'Give a reason for archiving (min 5 characters) — it is written to the audit trail.'];
        }

        // Mirror the page's own guards so no doomed token is minted.
        if ($job->sale_id) {
            return ['summary' => "Job {$job->job_sheet_no} has an invoice — billed jobs stay on record. If the bill was wrong, void the invoice first."];
        }
        if ($job->status?->is_terminal) {
            return ['summary' => "Job {$job->job_sheet_no} is closed — closed jobs can't be archived."];
        }
        if (\Modules\Repair\Models\RepDeposit::where('job_sheet_id', $job->id)->exists()) {
            return ['summary' => "Job {$job->job_sheet_no} has deposit records — refund any balance and keep the job on record."];
        }
        if ($job->parts()->where('status', 'used')->exists()) {
            return ['summary' => "Job {$job->job_sheet_no} has consumed parts — it cannot be archived."];
        }

        $what = "archive job {$job->job_sheet_no} (" . ($job->customer?->name ?? 'walk-in')
            . ') — it disappears from the open list, any held part reservations are freed, and your reason lands in the audit trail';
        $scope = 'jobarchive:' . $job->id . ':' . $job->updated_at;
        if (! self::confirmTokenValid($a, 'archive_repair_job', $scope, $user)) {
            return $this->repairPreview($a, $user, 'archive_repair_job', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(JobSheetController::class)
            ->destroy(Request::create('', 'DELETE', ['reason' => $reason]), $job));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Job {$job->job_sheet_no} archived."];
    }

    // =====================================================================
    // Shared write helpers
    // =====================================================================

    /** Build the controller payload + an English label from friendly args. */
    private function repairJobPayload(array $a, bool $updating = false): array
    {
        $payload = [];
        $labelBits = [];

        if (! empty($a['customer']) && $updating) {
            $c = $this->resolveCustomer((string) $a['customer']);
            if (! $c instanceof Customer) {
                return ['error' => $this->docResolutionMiss($c, 'customer', $a['customer'])];
            }
            $payload['customer_id'] = $c->id;
        }
        if (! empty($a['brand'])) {
            $b = RepBrand::where('name', 'like', '%' . trim((string) $a['brand']) . '%')->orderBy('name')->first();
            if (! $b) {
                return ['error' => ['summary' => "No device brand matching '{$a['brand']}' — create it under Repairs → Brands first."]];
            }
            $payload['brand_id'] = $b->id;
            $labelBits[] = $b->name;
        }
        if (! empty($a['model'])) {
            $m = \Modules\Repair\Models\RepDeviceModel::where('name', 'like', '%' . trim((string) $a['model']) . '%')->orderBy('name')->first();
            if (! $m) {
                return ['error' => ['summary' => "No device model matching '{$a['model']}' — create it under Repairs → Brands first."]];
            }
            $payload['model_id'] = $m->id;
            $labelBits[] = $m->name;
        }
        if (array_key_exists('serial', $a) && trim((string) $a['serial']) !== '') {
            $payload['serial_imei'] = trim((string) $a['serial']);
        }
        if (! empty($a['device_passcode'])) {
            $payload['device_password'] = trim((string) $a['device_passcode']);
        }
        foreach ([
            'condition' => 'condition_notes', 'issue' => 'issue_description',
            'technician_notes' => 'technician_notes',
        ] as $arg => $col) {
            if (array_key_exists($arg, $a)) {
                $v = trim((string) $a[$arg]);
                if ($v !== '') {
                    $payload[$col] = $v;
                }
            }
        }
        if (! empty($a['issue'])) {
            $labelBits[] = 'issue "' . mb_strimwidth(trim((string) $a['issue']), 0, 40, '…') . '"';
        }
        if (! empty($a['checklist'])) {
            $cl = \Modules\Repair\Models\RepChecklist::where('name', 'like', '%' . trim((string) $a['checklist']) . '%')->first();
            if (! $cl) {
                return ['error' => ['summary' => "No intake checklist matching '{$a['checklist']}'."]];
            }
            $payload['checklist_id'] = $cl->id;
        }
        if (isset($a['checklist_results']) && is_array($a['checklist_results'])) {
            $payload['checklist_results'] = array_map(fn ($r) => [
                'label' => (string) ($r['label'] ?? ''),
                'checked' => (bool) ($r['checked'] ?? false),
                'note' => isset($r['note']) ? (string) $r['note'] : null,
            ], $a['checklist_results']);
        }
        if (! empty($a['technician'])) {
            $u = User::where('name', 'like', '%' . trim((string) $a['technician']) . '%')->orderBy('name')->first();
            if (! $u) {
                return ['error' => ['summary' => "No technician matching '{$a['technician']}'."]];
            }
            $payload['technician_id'] = $u->id;
            $labelBits[] = 'tech ' . $u->name;
        }
        if (! empty($a['status']) && ! $updating) {
            $st = $this->repairStatusResolve($a['status']);
            if (! $st instanceof RepStatus) {
                return ['error' => ['summary' => "No repair status matching '{$a['status']}' — run repair_statuses for the list."]];
            }
            if ($st->is_terminal) {
                return ['error' => ['summary' => "A new job can't start in '{$st->name}' — that status closes jobs."]];
            }
            $payload['status_id'] = $st->id;
        }
        if (! empty($a['expected'])) {
            $payload['expected_delivery_at'] = trim((string) $a['expected']);
        }
        if (isset($a['estimate'])) {
            $payload['estimated_charge'] = (float) $a['estimate'];
            $labelBits[] = 'est ' . (float) $a['estimate'];
        }
        if (array_key_exists('warranty_days', $a) && $a['warranty_days'] !== null) {
            $payload['warranty_days'] = (int) $a['warranty_days'];
        }
        if (! empty($a['branch']) && ! $updating) {
            if (in_array(mb_strtolower(trim((string) $a['branch'])), ['head office', 'company'], true)) {
                $payload['branch_id'] = 0;
            } else {
                $br = Branch::where('name', 'like', '%' . trim((string) $a['branch']) . '%')->orderBy('name')->first();
                if (! $br) {
                    return ['error' => ['summary' => "No branch matching '{$a['branch']}'."]];
                }
                $payload['branch_id'] = $br->id;
            }
        }
        if (isset($a['parts']) && is_array($a['parts'])) {
            $lines = [];
            foreach ($a['parts'] as $i => $part) {
                $ref = trim((string) ($part['product'] ?? ''));
                $p = $this->resolveProduct($ref);
                if (! $p instanceof \App\Models\POSbot\Product) {
                    return ['error' => ['summary' => "Part " . ($i + 1) . ": no product matching '{$ref}'."]];
                }
                $reserved = ! empty($part['reserved']);
                $lines[] = [
                    'product_id' => $p->id,
                    'quantity' => (float) ($part['quantity'] ?? 1),
                    'unit_price' => (float) ($part['price'] ?? $p->selling_price ?? 0),
                    'status' => $reserved ? 'allocated' : 'estimated',
                ];
                $labelBits[] = "{$p->name} ×" . (float) ($part['quantity'] ?? 1) . ($reserved ? ' (reserved)' : '');
            }
            $payload['parts'] = $lines;
        }

        return ['payload' => $payload, 'label' => implode(', ', $labelBits)];
    }

    /**
     * Mirror of JobSheetService::changeStatus's guards — refuse in English
     * BEFORE a token is minted. The service re-checks everything at confirm.
     */
    private function repairStatusGuard(RepJobSheet $job, RepStatus $to, $user, ?string $note): ?array
    {
        $current = $job->status;
        if ($current?->is_terminal && ! $user->hasPermission('repair.manage')) {
            return ['summary' => "Job {$job->job_sheet_no} is closed ({$current->name}) — only a repair manager can reopen it."];
        }
        if ($to->is_terminal && ! $user->hasPermission('repair.job_sheets.manage')) {
            return ['summary' => "Moving to '{$to->name}' closes the job — that needs the job-sheets manage grant. A technician can only move between working steps."];
        }
        if ($to->is_terminal) {
            $held = \Modules\Repair\Services\RepairDepositService::heldBalance($job);
            if ($held > 0.0001) {
                return ['summary' => "Job {$job->job_sheet_no} still holds a deposit of " . number_format($held, 2) . ' — apply it to the invoice or refund it before closing.'];
            }
        }
        if ($to->releases_device) {
            $sale = $job->sale_id ? \App\Models\POSbot\Sale::whereKey($job->sale_id)->first() : null;
            $owed = $sale ? (float) $sale->balance_due : null;
            if ($sale === null || $owed > 0.0001) {
                if (! $user->hasPermission('repair.release_unpaid')) {
                    return ['summary' => $sale === null
                        ? "Job {$job->job_sheet_no} has no invoice — bill it before the device can leave the counter."
                        : "Invoice {$sale->invoice_no} still owes " . number_format($owed, 2) . ' — collect payment before releasing the device.'];
                }
                if (mb_strlen(trim((string) $note)) < 5) {
                    return ['summary' => 'This releases the device with money still owed — give a note explaining why (min 5 characters).'];
                }
            }
        }
        return null;
    }


    private function t_list_repair_deposits(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }
        $res = app(\Modules\Repair\Http\Controllers\RepairDepositController::class)->index($job);
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($d) => [
            'deposit' => $d['deposit_no'],
            'date' => ! empty($d['created_at']) ? \Carbon\Carbon::parse($d['created_at'])->toDateString() : null,
            'amount' => (float) $d['amount'],
            'remaining' => (float) ($d['balance'] ?? 0),
            'method' => $this->repairMethodLabel($d['payment_method'] ?? ''),
            'received by' => $d['receiver']['name'] ?? '—',
            'refunds' => collect($d['refunds'] ?? [])->map(fn ($r) =>
                number_format((float) $r['amount'], 2).' — '.($r['reason'] ?? '').' ('.($r['refunder']['name'] ?? '—').')'
            )->implode('; ') ?: '—',
        ])->all();
        $held = (float) ($body['held_balance'] ?? 0);
        $suggested = $body['suggested_amount'] ?? null;
        return [
            'summary' => $rows === []
                ? "No deposits on {$job->job_sheet_no}.".($suggested ? ' The settings suggest taking '.number_format((float) $suggested, 2).'.' : '')
                : count($rows)." deposit(s) on {$job->job_sheet_no} — ".number_format($held, 2).' still held'
                    .($suggested && $held <= 0 ? ' (settings suggest '.number_format((float) $suggested, 2).')' : '').'.',
            'headers' => $rows ? ['deposit', 'date', 'amount', 'remaining', 'method', 'received by', 'refunds'] : null,
            'rows' => $rows,
        ];
    }

    private function t_take_repair_deposit(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }
        if ($job->sale_id || $job->status?->is_terminal) {
            return ['summary' => "Job {$job->job_sheet_no} is ".($job->sale_id ? 'already billed' : 'closed').' — deposits only apply to open jobs.'];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return ['summary' => 'How much is the deposit? Give an amount greater than zero.'];
        }
        $method = $this->repairMethodCode($a['method'] ?? '');
        if (! $method) {
            return ['summary' => 'Which payment method — cash, bank transfer, cheque, mobile money, or unlinked cash?'];
        }
        $payload = [
            'amount' => $amount, 'payment_method' => $method,
            'reference_no' => isset($a['reference']) ? trim((string) $a['reference']) : null,
            'notes' => isset($a['notes']) ? trim((string) $a['notes']) : null,
            'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ];
        if ($err = $this->repairAccountInto($payload, 'payment_account_id', $a['account'] ?? null)) {
            return $err;
        }

        $what = 'take a '.number_format($amount, 2).' deposit on job '.$job->job_sheet_no
            .' ('.($job->customer?->name ?? 'walk-in').') by '.$this->repairMethodLabel($method)
            .' — real money: it lands in the drawer/ledger and the audit trail';
        $scope = 'dep:'.$job->id.':'.$amount.':'.$method;
        if (! self::confirmTokenValid($a, 'take_repair_deposit', $scope, $user)) {
            return $this->repairPreview($a, $user, 'take_repair_deposit', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairDepositController::class)
            ->store(Request::create('', 'POST', $payload), $job));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'];
        return ['summary' => "Deposit {$d['deposit_no']} recorded — ".number_format($amount, 2).' held on '.$job->job_sheet_no.'.'];
    }

    private function t_refund_repair_deposit(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }
        $deposits = \Modules\Repair\Models\RepDeposit::where('job_sheet_id', $job->id)->orderBy('id')->get();
        $dep = $this->repairDepositPick($deposits, $a['deposit'] ?? null);
        if (! $dep instanceof \Modules\Repair\Models\RepDeposit) {
            return $dep instanceof \Illuminate\Support\Collection
                ? ['summary' => "Several deposits on {$job->job_sheet_no} — which one? ".$dep->map(fn ($d) => $d->deposit_no.' ('.number_format((float) $d->balance, 2).' left)')->implode(', ')]
                : ['summary' => "No deposits on {$job->job_sheet_no}."];
        }
        $balance = (float) $dep->balance;
        if ($balance <= 0.0001) {
            return ['summary' => "Deposit {$dep->deposit_no} is fully used or refunded — nothing left to return."];
        }
        $amount = isset($a['amount']) ? (float) $a['amount'] : $balance;
        if ($amount <= 0 || $amount > $balance + 0.0001) {
            return ['summary' => "Deposit {$dep->deposit_no} has ".number_format($balance, 2).' left — refund must be between 0.01 and that.'];
        }
        if ((int) $dep->received_by === (int) $user->id && ! $user->hasPermission('repair.manage')) {
            return ['summary' => 'You cannot refund a deposit you received — ask a manager to run it.'];
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            return ['summary' => 'Give a reason for the refund (min 5 characters) — it lands in the audit trail.'];
        }
        $method = $this->repairMethodCode($a['method'] ?? '');
        if (! $method) {
            return ['summary' => 'How is the money going back — cash, bank transfer, cheque, mobile money, or unlinked cash?'];
        }
        $payload = [
            'amount' => $amount, 'payment_method' => $method, 'reason' => $reason,
            'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ];
        if ($err = $this->repairAccountInto($payload, 'payment_account_id', $a['account'] ?? null)) {
            return $err;
        }

        $what = 'refund '.number_format($amount, 2).' of deposit '.$dep->deposit_no
            .' (job '.$job->job_sheet_no.') by '.$this->repairMethodLabel($method).' — reason "'.$reason.'"';
        $scope = 'depref:'.$dep->id.':'.$amount.':'.$method.':'.$dep->updated_at;
        if (! self::confirmTokenValid($a, 'refund_repair_deposit', $scope, $user)) {
            return $this->repairPreview($a, $user, 'refund_repair_deposit', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairDepositController::class)
            ->refund(Request::create('', 'POST', $payload), $dep));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Refunded '.number_format($amount, 2).' on deposit '.$dep->deposit_no.' — '.number_format(max(0, $balance - $amount), 2).' left.'];
    }

    private function t_list_repair_invoices(array $a, $user): array
    {
        $params = [];
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        if (! empty($a['payment_status'])) {
            $ps = mb_strtoupper(trim((string) $a['payment_status']));
            if (! in_array($ps, ['PAID', 'UNPAID', 'PARTIAL'], true)) {
                return ['summary' => 'Payment state must be paid, unpaid, or partial.'];
            }
            $params['payment_status'] = $ps;
        }
        if (! empty($a['branch'])) {
            $br = Branch::where('name', 'like', '%'.trim((string) $a['branch']).'%')->orderBy('name')->first();
            if (! $br) {
                return ['summary' => "No branch matching '{$a['branch']}'."];
            }
            $params['branch_id'] = $br->id;
        }
        foreach (['from', 'to'] as $d) {
            if (! empty($a[$d])) {
                $params[$d] = trim((string) $a[$d]);
            }
        }
        if (! empty($a['sort'])) {
            $params['sort'] = trim((string) $a['sort']);
        }
        if (! empty($a['dir'])) {
            $params['dir'] = trim((string) $a['dir']);
        }
        $params['per_page'] = $this->limit($a);
        $params['page'] = max(1, (int) ($a['page'] ?? 1));

        $res = app(\Modules\Repair\Http\Controllers\RepairInvoiceController::class)
            ->index(Request::create('', 'GET', $params));
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($s) => [
            'invoice' => $s['invoice_no'], 'job' => $s['job_sheet_no'],
            'customer' => $s['customer']['name'] ?? 'walk-in',
            'date' => $s['sale_date'], 'total' => (float) $s['grand_total'],
            'paid' => (float) ($s['amount_paid'] ?? 0), 'balance' => (float) $s['balance_due'],
            'state' => mb_strtolower($s['payment_status']),
            'due' => $s['due_date'] ?? '—',
        ])->all();
        $total = $body['total'] ?? count($rows);
        return [
            'summary' => $total === 0 ? 'No repair invoices match.'
                : "{$total} repair invoice(s) — page {$body['current_page']} of {$body['last_page']}.",
            'headers' => $rows ? ['invoice', 'job', 'customer', 'date', 'total', 'paid', 'balance', 'state', 'due'] : null,
            'rows' => $rows,
        ];
    }

    private function t_create_repair_invoice(array $a, $user): array
    {
        $job = $this->repairJobResolve($a['job'] ?? '');
        if (! $job instanceof RepJobSheet) {
            return $this->repairJobMiss($job, $a['job'] ?? '');
        }
        if ($job->sale_id) {
            return ['summary' => "Job {$job->job_sheet_no} is already billed — invoice {$job->sale?->invoice_no}. Void it first if it was raised wrong."];
        }
        if ($job->status?->is_terminal) {
            return ['summary' => "Job {$job->job_sheet_no} is closed — a manager must reopen it before billing."];
        }

        $payload = ['client_request_id' => (string) \Illuminate\Support\Str::uuid()];
        $labelBits = [];

        $parts = $job->parts()->with('product:id,name')->whereIn('status', ['estimated', 'allocated'])->orderBy('id')->get();
        $excludeIds = [];
        foreach ((array) ($a['exclude_parts'] ?? []) as $ref) {
            $ref = trim((string) $ref);
            $hit = is_numeric($ref)
                ? $parts->get((int) $ref - 1)
                : $parts->first(fn ($p) => mb_stripos($p->product?->name ?? '', $ref) !== false);
            if (! $hit) {
                return ['summary' => "No part on {$job->job_sheet_no} matching '{$ref}' — the job's parts are: "
                    .($parts->isEmpty() ? 'none' : $parts->map(fn ($p, $i) => ($i + 1).'. '.($p->product?->name ?? 'part'))->implode(', '))];
            }
            $excludeIds[] = $hit->id;
        }
        if ($excludeIds) {
            $payload['exclude_part_ids'] = $excludeIds;
        }
        $billedParts = $parts->reject(fn ($p) => in_array($p->id, $excludeIds, true));
        foreach ($billedParts as $p) {
            $labelBits[] = ($p->product?->name ?? 'part').' x'.(float) $p->quantity;
        }
        if ($parts->isNotEmpty()) {
            $payload['parts_tax_rate'] = (float) ($a['parts_tax_rate'] ?? 0);
        }

        $charges = [];
        foreach ((array) ($a['charges'] ?? []) as $c) {
            $kind = mb_strtolower(trim((string) ($c['kind'] ?? '')));
            if (! in_array($kind, ['labor', 'diagnostic'], true)) {
                return ['summary' => 'Charge kind must be labor or diagnostic.'];
            }
            $amt = (float) ($c['amount'] ?? 0);
            if ($amt < 0) {
                return ['summary' => 'Charge amounts must be zero or more.'];
            }
            $charges[] = ['kind' => $kind, 'amount' => $amt, 'tax_rate' => (float) ($c['tax_rate'] ?? 0)];
            $labelBits[] = $kind.' '.number_format($amt, 2);
        }
        if ($charges) {
            $payload['charges'] = $charges;
        }

        $items = [];
        foreach ((array) ($a['items'] ?? []) as $i => $line) {
            $ref = trim((string) ($line['product'] ?? ''));
            $p = $this->resolveProduct($ref);
            if (! $p instanceof \App\Models\POSbot\Product) {
                return ['summary' => 'Line '.($i + 1).": no product matching '{$ref}'."];
            }
            $items[] = [
                'product_id' => $p->id,
                'quantity' => (float) ($line['quantity'] ?? 1),
                'unit_price' => (float) ($line['price'] ?? $p->selling_price ?? 0),
                'tax_rate' => (float) ($line['tax_rate'] ?? 0),
                'notes' => isset($line['notes']) ? (string) $line['notes'] : null,
            ];
            $labelBits[] = $p->name.' x'.(float) ($line['quantity'] ?? 1);
        }
        if ($items) {
            $payload['items'] = $items;
        }

        if (! $charges && ! $items && $billedParts->isEmpty()) {
            return ['summary' => "Nothing to bill on {$job->job_sheet_no} — add labor/diagnostic charges, product lines, or parts to the job."];
        }

        if (! empty($a['discount'])) {
            $d = trim((string) $a['discount']);
            if (str_ends_with($d, '%')) {
                $payload['invoice_discount_type'] = 'PERCENTAGE';
                $payload['invoice_discount_value'] = (float) rtrim($d, '% ');
            } else {
                $payload['invoice_discount_type'] = 'FIXED';
                $payload['invoice_discount_value'] = (float) $d;
            }
            $labelBits[] = 'discount '.$d;
        }
        if (isset($a['order_tax_rate'])) {
            $payload['order_tax_rate'] = (float) $a['order_tax_rate'];
        }
        if (! empty($a['due_date'])) {
            $payload['due_date'] = trim((string) $a['due_date']);
        }
        if (! empty($a['notes'])) {
            $payload['notes'] = trim((string) $a['notes']);
        }

        $payments = [];
        foreach ((array) ($a['payments'] ?? []) as $i => $pay) {
            $m = $this->repairMethodCode($pay['method'] ?? '');
            if (! $m) {
                return ['summary' => 'Payment '.($i + 1).': method must be cash, bank transfer, cheque, mobile money, or unlinked cash.'];
            }
            $line = [
                'method' => $m, 'amount' => (float) ($pay['amount'] ?? 0),
                'date' => $pay['date'] ?? null,
                'reference_no' => $pay['reference'] ?? null,
                'notes' => $pay['notes'] ?? null,
            ];
            if (! empty($pay['account'])) {
                $acc = $this->accPaymentAccountResolve((string) $pay['account']);
                if (is_array($acc)) {
                    return $acc;
                }
                $line['payment_account_id'] = $acc->id;
            }
            $payments[] = $line;
            $labelBits[] = 'paid '.number_format((float) ($pay['amount'] ?? 0), 2).' '.$this->repairMethodLabel($m);
        }
        if ($payments) {
            $payload['payments'] = $payments;
        }

        $held = \Modules\Repair\Services\RepairDepositService::heldBalance($job);
        $what = "bill job {$job->job_sheet_no} (".($job->customer?->name ?? 'walk-in').') — '.implode(', ', $labelBits)
            .($held > 0 ? '; the '.number_format($held, 2).' held deposit auto-applies' : '')
            .' — reserved stock leaves inventory and the job locks to notes-only';
        $scope = 'invoice:'.$job->id.':'.$job->updated_at.':'.md5(json_encode(\Illuminate\Support\Arr::except($payload, 'client_request_id')));
        if (! self::confirmTokenValid($a, 'create_repair_invoice', $scope, $user)) {
            return $this->repairPreview($a, $user, 'create_repair_invoice', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairInvoiceController::class)
            ->store(Request::create('', 'POST', $payload), $job));
        if (is_array($res)) {
            return $res;
        }
        $sale = $res->getData(true)['data'];
        $balance = (float) ($sale['balance_due'] ?? 0);
        return ['summary' => "Invoice {$sale['invoice_no']} raised for {$job->job_sheet_no} — total ".number_format((float) $sale['grand_total'], 2)
            .($balance > 0.0001 ? ', '.number_format($balance, 2).' still owed.' : ', fully paid.')];
    }

    private function t_collect_repair_payment(array $a, $user): array
    {
        [$sale, $miss] = $this->repairSaleResolve($a);
        if (! $sale) {
            return $miss;
        }
        $balance = (float) $sale->balance_due;
        if ($balance <= 0.0001) {
            return ['summary' => "Invoice {$sale->invoice_no} is fully paid — nothing left to collect."];
        }
        $amount = (float) ($a['amount'] ?? 0);
        if ($amount <= 0) {
            return ['summary' => "Invoice {$sale->invoice_no} owes ".number_format($balance, 2).' — how much is being collected?'];
        }
        $method = $this->repairMethodCode($a['method'] ?? '');
        if (! $method) {
            return ['summary' => 'Payment method — cash, bank transfer, cheque, mobile money, or unlinked cash?'];
        }
        if ($amount > $balance + 0.0001 && $method !== 'CASH') {
            return ['summary' => 'That is more than the '.number_format($balance, 2).' owed — overpayment is cash-only. Collect '.number_format($balance, 2).' instead, or use cash.'];
        }
        $payload = [
            'payment_date' => ! empty($a['date']) ? trim((string) $a['date']) : now()->toDateString(),
            'amount' => $amount, 'payment_method' => $method,
            'reference_no' => isset($a['reference']) ? trim((string) $a['reference']) : null,
            'notes' => isset($a['notes']) ? trim((string) $a['notes']) : null,
            'client_request_id' => (string) \Illuminate\Support\Str::uuid(),
        ];
        if ($err = $this->repairAccountInto($payload, 'payment_account_id', $a['account'] ?? null)) {
            return $err;
        }

        $what = 'collect '.number_format($amount, 2).' on invoice '.$sale->invoice_no.' ('.number_format($balance, 2).' owed) by '.$this->repairMethodLabel($method);
        $scope = 'repay:'.$sale->id.':'.$amount.':'.$method.':'.$sale->updated_at;
        if (! self::confirmTokenValid($a, 'collect_repair_payment', $scope, $user)) {
            return $this->repairPreview($a, $user, 'collect_repair_payment', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairInvoiceController::class)
            ->collectPayment(Request::create('', 'POST', $payload), $sale));
        if (is_array($res)) {
            return $res;
        }
        $left = (float) $sale->fresh()->balance_due;
        return ['summary' => "Payment recorded on {$sale->invoice_no} — ".($left > 0.0001 ? number_format($left, 2).' still owed.' : 'fully paid.')];
    }

    private function t_void_repair_invoice(array $a, $user): array
    {
        [$sale, $miss] = $this->repairSaleResolve($a);
        if (! $sale) {
            return $miss;
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            return ['summary' => 'Give a reason for voiding (min 5 characters) — it lands in the audit trail.'];
        }
        if ((int) $sale->created_by === (int) $user->id && ! $user->hasPermission('repair.manage')) {
            return ['summary' => 'You cannot void an invoice you created — ask a manager to run it.'];
        }
        $paid = \App\Models\POSbot\SalePayment::where('sale_id', $sale->id)
            ->where('payment_method', '!=', 'DEPOSIT')->sum('amount');
        if ((float) $paid > 0.0001) {
            return ['summary' => "Invoice {$sale->invoice_no} has collected ".number_format((float) $paid, 2)
                .' — each payment must be reversed first (sale payment history → delete with a reason), then void.'];
        }
        $job = \Modules\Repair\Models\RepJobSheet::where('sale_id', $sale->id)->first();
        $what = "void invoice {$sale->invoice_no} — the consumed parts return to stock, its accounting is reversed"
            .($job ? ', deposits un-apply back to '.$job->job_sheet_no : '')
            .', and the job can be billed again. Reason "'.$reason.'" is audited';
        $scope = 'voidinv:'.$sale->id.':'.$sale->updated_at;
        if (! self::confirmTokenValid($a, 'void_repair_invoice', $scope, $user)) {
            return $this->repairPreview($a, $user, 'void_repair_invoice', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairInvoiceController::class)
            ->void(Request::create('', 'POST', ['reason' => $reason]), $sale));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Invoice {$sale->invoice_no} voided — stock restored and the job is billable again."];
    }

    private function t_send_repair_invoice_notification(array $a, $user): array
    {
        [$sale, $miss] = $this->repairSaleResolve($a);
        if (! $sale) {
            return $miss;
        }
        $channels = collect((array) ($a['channels'] ?? []))->map(fn ($c) => mb_strtolower(trim((string) $c)))->filter()->all();
        $valid = array_values(array_intersect($channels, ['email', 'sms', 'whatsapp']));
        if (! $valid) {
            return ['summary' => 'Which channel — email, sms, or whatsapp?'];
        }
        $customer = $sale->customer;
        $what = 'send invoice '.$sale->invoice_no.' to '.($customer?->name ?? 'the customer')
            .' by '.implode(' and ', $valid).' — a real message goes out to '.($customer?->email ?? $customer?->phone ?? 'their contact on file');
        $scope = 'invnotif:'.$sale->id.':'.implode(',', $valid);
        if (! self::confirmTokenValid($a, 'send_repair_invoice_notification', $scope, $user)) {
            return $this->repairPreview($a, $user, 'send_repair_invoice_notification', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairInvoiceController::class)
            ->sendNotification(Request::create('', 'POST', ['channels' => $valid]), $sale));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Invoice {$sale->invoice_no} is on its way to ".($customer?->name ?? 'the customer').'.'];
    }

    // -- money helpers -------------------------------------------------------

    /** friendly method word -> payment code; null when unrecognized. */
    private function repairMethodCode($ref): ?string
    {
        $w = mb_strtolower(trim((string) $ref));
        return match (true) {
            $w === 'cash' => 'CASH',
            in_array($w, ['bank', 'bank transfer', 'transfer'], true) => 'BANK_TRANSFER',
            in_array($w, ['cheque', 'check'], true) => 'CHEQUE',
            in_array($w, ['mobile', 'mobile money', 'mpesa', 'm-pesa'], true) => 'MOBILE_MONEY',
            in_array($w, ['unlinked cash', 'cash unlinked'], true) => 'CASH_UNLINKED',
            default => null,
        };
    }

    private function repairMethodLabel(string $code): string
    {
        return match ($code) {
            'CASH' => 'cash', 'BANK_TRANSFER' => 'bank transfer', 'CHEQUE' => 'cheque',
            'MOBILE_MONEY' => 'mobile money', 'CASH_UNLINKED' => 'unlinked cash',
            'DEPOSIT' => 'held deposit', default => mb_strtolower($code),
        };
    }

    /** Resolve `account` into a payload key; returns an error array or null. */
    private function repairAccountInto(array &$payload, string $key, $ref): ?array
    {
        if (empty($ref)) {
            return null;
        }
        $acc = $this->accPaymentAccountResolve((string) $ref);
        if (is_array($acc)) {
            return $acc;
        }
        $payload[$key] = $acc->id;
        return null;
    }

    /** Pick a deposit by number or ordinal; collection = ambiguity, null = none. */
    private function repairDepositPick($deposits, $ref)
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return match ($deposits->count()) {
                0 => null, 1 => $deposits->first(),
                default => $deposits,
            };
        }
        $exact = $deposits->first(fn ($d) => mb_strtolower($d->deposit_no) === mb_strtolower($ref));
        if ($exact) {
            return $exact;
        }
        return match (mb_strtolower($ref)) {
            'first', 'oldest' => $deposits->first(),
            'last', 'latest', 'newest' => $deposits->last(),
            default => is_numeric($ref) ? $deposits->get((int) $ref - 1) : $deposits,
        };
    }

    /** Resolve a repair-linked sale by job number or invoice number. */
    private function repairSaleResolve(array $a): array
    {
        if (! empty($a['job'])) {
            $job = $this->repairJobResolve($a['job']);
            if (! $job instanceof RepJobSheet) {
                return [null, $this->repairJobMiss($job, $a['job'])];
            }
            $sale = $job->sale_id ? \App\Models\POSbot\Sale::whereKey($job->sale_id)->first() : null;
            if (! $sale) {
                return [null, ['summary' => "Job {$job->job_sheet_no} has no invoice yet — bill it first."]];
            }
        } elseif (trim((string) ($a['invoice'] ?? '')) !== '') {
            $ref = trim((string) $a['invoice']);
            $sale = \App\Models\POSbot\Sale::where('invoice_no', 'like', '%'.$ref.'%')
                ->whereIn('id', \Modules\Repair\Models\RepJobSheet::select('sale_id')->whereNotNull('sale_id'))
                ->first();
            if (! $sale) {
                return [null, ['summary' => "No repair invoice matching '{$ref}' — try the invoice or job-sheet number."]];
            }
        } else {
            return [null, ['summary' => 'Which invoice — give the job-sheet number or the invoice number.']];
        }
        if ($sale->trashed()) {
            return [null, ['summary' => "Invoice {$sale->invoice_no} was already voided."]];
        }
        return [$sale, null];
    }


    private function t_list_repair_brands(array $a, $user): array
    {
        $params = ['per_page' => $this->limit($a), 'page' => max(1, (int) ($a['page'] ?? 1))];
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        $res = app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->index(Request::create('', 'GET', $params));
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($b) => [
            'brand' => $b['name'], 'category' => $b['category'] ?? '—',
            'models' => $b['models_count'] ?? null,
            'state' => ! empty($b['is_active']) ? 'active' : 'hidden from pickers',
        ])->all();
        $total = $body['total'] ?? count($rows);
        return [
            'summary' => $total === 0 ? 'No device brands yet.'
                : "{$total} device brand(s) — page {$body['current_page']} of {$body['last_page']}.",
            'headers' => $rows ? ['brand', 'category', 'models', 'state'] : null,
            'rows' => $rows,
        ];
    }

    private function t_list_repair_models(array $a, $user): array
    {
        $brand = null;
        if (! empty($a['brand'])) {
            $brand = $this->repairBrandPick($a['brand']);
            if (! $brand instanceof RepBrand) {
                return $brand instanceof \Illuminate\Support\Collection
                    ? ['summary' => "Several brands match '{$a['brand']}' — which one? ".$brand->pluck('name')->implode(', ')]
                    : ['summary' => "No brand matching '{$a['brand']}'."];
            }
            $res = app(\Modules\Repair\Http\Controllers\BrandController::class)->models($brand);
            $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($m) => [
                'model' => $m['name'], 'brand' => $brand->name,
                'state' => ! empty($m['is_active']) ? 'active' : 'hidden from pickers',
            ])->all();
            return [
                'summary' => $rows === [] ? "No models under {$brand->name} yet." : count($rows)." model(s) under {$brand->name}.",
                'headers' => $rows ? ['model', 'brand', 'state'] : null,
                'rows' => $rows,
            ];
        }
        $params = ['per_page' => $this->limit($a), 'page' => max(1, (int) ($a['page'] ?? 1))];
        if (! empty($a['search'])) {
            $params['search'] = trim((string) $a['search']);
        }
        $res = app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->allModels(Request::create('', 'GET', $params));
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? [])->map(fn ($m) => [
            'model' => $m['name'], 'brand' => $m['brand']['name'] ?? '—',
            'state' => ! empty($m['is_active']) ? 'active' : 'hidden from pickers',
        ])->all();
        $total = $body['total'] ?? count($rows);
        return [
            'summary' => $total === 0 ? 'No device models yet.' : "{$total} device model(s).",
            'headers' => $rows ? ['model', 'brand', 'state'] : null,
            'rows' => $rows,
        ];
    }

    private function t_create_repair_brand(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Brand name? e.g. Tecno, Samsung.'];
        }
        if (RepBrand::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            return ['summary' => "Brand '{$name}' already exists — use update_repair_brand to rename or reactivate it."];
        }
        $what = 'add the device brand "'.$name.'"'
            .(! empty($a['category']) ? ' (category '.trim((string) $a['category']).')' : '');
        $scope = 'brandnew:' . mb_strtolower($name);
        if (! self::confirmTokenValid($a, 'create_repair_brand', $scope, $user)) {
            return $this->repairPreview($a, $user, 'create_repair_brand', $scope, $what);
        }
        $payload = ['name' => $name];
        if (! empty($a['category'])) {
            $payload['category'] = trim((string) $a['category']);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->store(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Brand '{$name}' added — technicians can now pick it at intake."];
    }

    private function t_update_repair_brand(array $a, $user): array
    {
        $brand = $this->repairBrandPick($a['brand'] ?? '');
        if (! $brand instanceof RepBrand) {
            return $this->repairPickMiss($brand, $a['brand'] ?? '', 'brand');
        }
        $payload = ['name' => trim((string) ($a['name'] ?? $brand->name))];
        if (array_key_exists('category', $a)) {
            $payload['category'] = trim((string) $a['category']) ?: null;
        }
        if (array_key_exists('active', $a)) {
            $payload['is_active'] = (bool) $a['active'];
            if (! $payload['is_active'] && $brand->is_active
                && RepJobSheet::withoutGlobalScopes()->where('company_id', $brand->company_id)->where('brand_id', $brand->id)->exists()) {
                return ['summary' => "Brand '{$brand->name}' is used by job sheets — it cannot be hidden while jobs reference it."];
            }
        }
        $what = "update brand '{$brand->name}'"
            .($payload['name'] !== $brand->name ? " — renamed '{$payload['name']}'" : '')
            .(isset($payload['is_active']) ? ($payload['is_active'] ? ' — back in pickers' : ' — hidden from pickers') : '');
        $scope = 'brandedit:'.$brand->id.':'.$brand->updated_at.':'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_repair_brand', $scope, $user)) {
            return $this->repairPreview($a, $user, 'update_repair_brand', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->update(Request::create('', 'PUT', $payload), $brand));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Brand '{$payload['name']}' updated."];
    }

    private function t_delete_repair_brand(array $a, $user): array
    {
        $brand = $this->repairBrandPick($a['brand'] ?? '');
        if (! $brand instanceof RepBrand) {
            return $this->repairPickMiss($brand, $a['brand'] ?? '', 'brand');
        }
        if (RepJobSheet::withoutGlobalScopes()->where('company_id', $brand->company_id)->where('brand_id', $brand->id)->exists()) {
            return ['summary' => "Brand '{$brand->name}' is used by job sheets — it cannot be removed while jobs reference it."];
        }
        $what = "remove brand '{$brand->name}' from pickers (its model list goes with it — this is a hide, not a wipe; the audit trail keeps the change)";
        $scope = 'branddel:'.$brand->id.':'.$brand->updated_at;
        if (! self::confirmTokenValid($a, 'delete_repair_brand', $scope, $user)) {
            return $this->repairPreview($a, $user, 'delete_repair_brand', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->destroy($brand));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Brand '{$brand->name}' removed from pickers."];
    }

    private function t_create_repair_model(array $a, $user): array
    {
        $brand = $this->repairBrandPick($a['brand'] ?? '');
        if (! $brand instanceof RepBrand) {
            return $this->repairPickMiss($brand, $a['brand'] ?? '', 'brand');
        }
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Model name? e.g. Camon 30.'];
        }
        $what = "add the model '{$name}' under {$brand->name}";
        $scope = 'modelnew:'.$brand->id.':'.mb_strtolower($name);
        if (! self::confirmTokenValid($a, 'create_repair_model', $scope, $user)) {
            return $this->repairPreview($a, $user, 'create_repair_model', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->storeModel(Request::create('', 'POST', ['name' => $name]), $brand));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Model '{$name}' added under {$brand->name}."];
    }

    private function t_update_repair_model(array $a, $user): array
    {
        $model = $this->repairModelPick($a['model'] ?? '');
        if (! $model instanceof \Modules\Repair\Models\RepDeviceModel) {
            return $this->repairPickMiss($model, $a['model'] ?? '', 'model');
        }
        $payload = ['name' => trim((string) ($a['name'] ?? $model->name))];
        if (array_key_exists('active', $a)) {
            $payload['is_active'] = (bool) $a['active'];
            if (! $payload['is_active'] && $model->is_active
                && RepJobSheet::withoutGlobalScopes()->where('company_id', $model->company_id)->where('model_id', $model->id)->exists()) {
                return ['summary' => "Model '{$model->name}' is used by job sheets — it cannot be hidden while jobs reference it."];
            }
        }
        $what = "update model '{$model->name}'"
            .($payload['name'] !== $model->name ? " — renamed '{$payload['name']}'" : '')
            .(isset($payload['is_active']) ? ($payload['is_active'] ? ' — back in pickers' : ' — hidden from pickers') : '');
        $scope = 'modeledit:'.$model->id.':'.$model->updated_at.':'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_repair_model', $scope, $user)) {
            return $this->repairPreview($a, $user, 'update_repair_model', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->updateModel(Request::create('', 'PUT', $payload), $model));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Model '{$payload['name']}' updated."];
    }

    private function t_delete_repair_model(array $a, $user): array
    {
        $model = $this->repairModelPick($a['model'] ?? '');
        if (! $model instanceof \Modules\Repair\Models\RepDeviceModel) {
            return $this->repairPickMiss($model, $a['model'] ?? '', 'model');
        }
        if (RepJobSheet::withoutGlobalScopes()->where('company_id', $model->company_id)->where('model_id', $model->id)->exists()) {
            return ['summary' => "Model '{$model->name}' is used by job sheets — it cannot be removed while jobs reference it."];
        }
        $what = "remove model '{$model->name}' from pickers (a hide, not a wipe — audited)";
        $scope = 'modeldel:'.$model->id.':'.$model->updated_at;
        if (! self::confirmTokenValid($a, 'delete_repair_model', $scope, $user)) {
            return $this->repairPreview($a, $user, 'delete_repair_model', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\BrandController::class)
            ->destroyModel($model));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Model '{$model->name}' removed from pickers."];
    }

    private function t_create_repair_status(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Status name? e.g. "Awaiting Parts".'];
        }
        if (RepStatus::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            return ['summary' => "A status called '{$name}' already exists — use update_repair_status to change it."];
        }
        $payload = $this->repairStatusPayload($a, ['name' => $name]);
        $behaviour = $this->repairStatusBehaviour($payload);
        $what = 'add the pipeline status "'.$name.'"'.($behaviour ? ' — '.$behaviour : ' — a working step jobs move through');
        $scope = 'statusnew:'.mb_strtolower($name).':'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_repair_status', $scope, $user)) {
            return $this->repairPreview($a, $user, 'create_repair_status', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->storeStatus(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Status '{$name}' added to the pipeline.".($behaviour ? ' '.$behaviour.'.' : '')];
    }

    private function t_update_repair_status(array $a, $user): array
    {
        $status = $this->repairStatusResolve($a['status'] ?? '');
        if (! $status) {
            return ['summary' => "No repair status matching '{$a['status']}' — run repair_statuses for the list."];
        }
        $payload = $this->repairStatusPayload($a, [
            'name' => trim((string) ($a['name'] ?? $status->name)),
            'is_default' => (bool) $status->is_default,
            'is_terminal' => (bool) $status->is_terminal,
            'releases_device' => (bool) $status->releases_device,
            'notify_customer' => (bool) $status->notify_customer,
            'color' => $status->color,
        ]);

        $inUse = RepJobSheet::withoutGlobalScopes()->where('company_id', $status->company_id)
            ->where('status_id', $status->id)->exists();
        if ($inUse && (($payload['is_terminal'] ?? false) !== (bool) $status->is_terminal
                || ($payload['releases_device'] ?? false) !== (bool) $status->releases_device)) {
            return ['summary' => "Status '{$status->name}' is used by job sheets — its close/release behaviour is locked. Create a new status instead."];
        }
        $what = "update status '{$status->name}'"
            .($payload['name'] !== $status->name ? " — renamed '{$payload['name']}'" : '')
            .(! empty($payload['is_default']) && ! $status->is_default ? ' — becomes the new-job start' : '')
            .($this->repairStatusBehaviour($payload) !== $this->repairStatusBehaviour(['is_terminal' => $status->is_terminal, 'releases_device' => $status->releases_device, 'notify_customer' => $status->notify_customer])
                ? ' — behaviour changes: '.$this->repairStatusBehaviour($payload) : '');
        $scope = 'statusedit:'.$status->id.':'.$status->updated_at.':'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_repair_status', $scope, $user)) {
            return $this->repairPreview($a, $user, 'update_repair_status', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->updateStatus(Request::create('', 'PUT', $payload), $status));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Status '{$payload['name']}' updated."];
    }

    private function t_delete_repair_status(array $a, $user): array
    {
        $status = $this->repairStatusResolve($a['status'] ?? '');
        if (! $status) {
            return ['summary' => "No repair status matching '{$a['status']}' — run repair_statuses for the list."];
        }
        if ($status->is_default) {
            return ['summary' => "'{$status->name}' is where new jobs start — set another status as default first, then delete this one."];
        }
        if (RepJobSheet::withoutGlobalScopes()->where('company_id', $status->company_id)->where('status_id', $status->id)->exists()) {
            return ['summary' => "Status '{$status->name}' is used by job sheets — move those jobs to another status first."];
        }
        $what = "delete the status '{$status->name}' from the pipeline";
        $scope = 'statusdel:'.$status->id.':'.$status->updated_at;
        if (! self::confirmTokenValid($a, 'delete_repair_status', $scope, $user)) {
            return $this->repairPreview($a, $user, 'delete_repair_status', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->destroyStatus($status));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Status '{$status->name}' deleted."];
    }

    private function t_list_repair_checklists(array $a, $user): array
    {
        $res = app(\Modules\Repair\Http\Controllers\RepairSettingController::class)->checklists();
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($c) => [
            'checklist' => $c['name'],
            'brand' => $c['brand']['name'] ?? 'any',
            'items' => count($c['items'] ?? []),
            'labels' => collect($c['items'] ?? [])->pluck('label')->implode(', '),
            'state' => ! empty($c['is_active']) ? 'active' : 'inactive',
        ])->all();
        return [
            'summary' => $rows === [] ? 'No intake checklists yet.' : count($rows).' intake checklist(s).',
            'headers' => $rows ? ['checklist', 'brand', 'items', 'labels', 'state'] : null,
            'rows' => $rows,
        ];
    }

    private function t_create_repair_checklist(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Checklist name? e.g. "Phone intake checks".'];
        }
        $built = $this->repairChecklistPayload($a, ['name' => $name]);
        if (isset($built['error'])) {
            return $built['error'];
        }
        $payload = $built['payload'];
        if (empty($payload['items'])) {
            return ['summary' => 'Give the item labels technicians tick off, e.g. ["Screen intact", "Charges on"].'];
        }
        $what = 'create the intake checklist "'.$name.'" with '.count($payload['items']).' item(s)'
            .(! empty($payload['brand_id']) ? ' (brand-locked)' : '');
        $scope = 'clnew:'.mb_strtolower($name).':'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_repair_checklist', $scope, $user)) {
            return $this->repairPreview($a, $user, 'create_repair_checklist', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->storeChecklist(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Checklist '{$name}' created — it can be attached at intake now."];
    }

    private function t_update_repair_checklist(array $a, $user): array
    {
        $checklist = $this->repairChecklistPick($a['checklist'] ?? '');
        if (! $checklist instanceof \Modules\Repair\Models\RepChecklist) {
            return $this->repairPickMiss($checklist, $a['checklist'] ?? '', 'checklist');
        }
        $seed = ['name' => $checklist->name, 'brand_id' => $checklist->brand_id, 'items' => $checklist->items, 'is_active' => $checklist->is_active];
        $built = $this->repairChecklistPayload($a, $seed, true);
        if (isset($built['error'])) {
            return $built['error'];
        }
        $payload = $built['payload'];
        $what = "update checklist '{$checklist->name}'"
            .($payload['name'] !== $checklist->name ? " — renamed '{$payload['name']}'" : '')
            .(isset($a['items']) ? ' — item list replaced ('.count($payload['items']).' items)' : '')
            .(array_key_exists('active', $a) ? ($a['active'] ? ' — reactivated' : ' — deactivated') : '');
        $scope = 'cledit:'.$checklist->id.':'.$checklist->updated_at.':'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_repair_checklist', $scope, $user)) {
            return $this->repairPreview($a, $user, 'update_repair_checklist', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->updateChecklist(Request::create('', 'PUT', $payload), $checklist));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Checklist '{$payload['name']}' updated."];
    }

    private function t_delete_repair_checklist(array $a, $user): array
    {
        $checklist = $this->repairChecklistPick($a['checklist'] ?? '');
        if (! $checklist instanceof \Modules\Repair\Models\RepChecklist) {
            return $this->repairPickMiss($checklist, $a['checklist'] ?? '', 'checklist');
        }
        $inUse = RepJobSheet::withoutGlobalScopes()->where('company_id', $checklist->company_id)
            ->where('checklist_id', $checklist->id)->exists();
        if ($inUse) {
            return ['summary' => "Checklist '{$checklist->name}' is used by job sheets — it will be deactivated instead of deleted. Say deactivate to proceed, or update it with active:false."];
        }
        $what = "delete the intake checklist '{$checklist->name}'";
        $scope = 'cldel:'.$checklist->id.':'.$checklist->updated_at;
        if (! self::confirmTokenValid($a, 'delete_repair_checklist', $scope, $user)) {
            return $this->repairPreview($a, $user, 'delete_repair_checklist', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->destroyChecklist($checklist));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Checklist '{$checklist->name}' deleted."];
    }

    private function t_repair_settings(array $a, $user): array
    {
        $res = app(\Modules\Repair\Http\Controllers\RepairSettingController::class)->show();
        $s = $res->getData(true)['data'];
        $post = ! empty($s['post_invoice_status_id']) ? RepStatus::whereKey($s['post_invoice_status_id'])->value('name') : null;
        $labor = ! empty($s['labor_product_id']) ? \App\Models\POSbot\Product::whereKey($s['labor_product_id'])->value('name') : null;
        $diag = ! empty($s['diagnostic_product_id']) ? \App\Models\POSbot\Product::whereKey($s['diagnostic_product_id'])->value('name') : null;
        $channels = collect(['email', 'sms', 'whatsapp', 'in_app'])
            ->filter(fn ($c) => ! empty($s["notify_{$c}_enabled"]))->all();
        $lines = [
            ['job-sheet prefix', $s['job_sheet_prefix'] ?: 'default'],
            ['receipt', ($s['paper_size'] ?? 'A4').' paper, '.($s['barcode_type'] ?? 'none').' barcode'
                .(! empty($s['terms_and_conditions']) ? ', terms text set' : ', no terms text')],
            ['labor bills through', $labor ?: 'not configured'],
            ['diagnostic bills through', $diag ?: 'not configured'],
            ['after invoicing jobs move to', $post ?: 'stays put'],
            ['suggested deposit', ((float) ($s['deposit_suggest_percent'] ?? 0) > 0 ? $s['deposit_suggest_percent'].'% of the estimate' : 'off')],
            ['default warranty', ((int) ($s['default_warranty_days'] ?? 0) > 0 ? $s['default_warranty_days'].' days' : 'none')],
            ['closed-job data retention', ((int) ($s['data_retention_days'] ?? 0) > 0 ? $s['data_retention_days'].' days then anonymized' : 'kept forever')],
            ['customer notifications', $channels ? implode(', ', $channels) : 'all off'],
        ];
        return [
            'summary' => 'Repair settings.',
            'headers' => ['setting', 'value'],
            'rows' => array_map(fn ($l) => ['setting' => $l[0], 'value' => $l[1]], $lines),
        ];
    }

    private function t_update_repair_settings(array $a, $user): array
    {
        $payload = [];
        $labels = [];
        foreach ([
            'job_prefix' => 'job_sheet_prefix', 'terms' => 'terms_and_conditions',
            'notify_subject' => 'notify_subject',
            'email_body' => 'notify_email_body', 'sms_body' => 'notify_sms_body', 'whatsapp_body' => 'notify_whatsapp_body',
        ] as $arg => $col) {
            if (array_key_exists($arg, $a) && $a[$arg] !== null) {
                $payload[$col] = trim((string) $a[$arg]);
                $labels[] = str_replace('_', ' ', $col);
            }
        }
        foreach (['barcode' => 'barcode_type', 'paper' => 'paper_size'] as $arg => $col) {
            if (! empty($a[$arg])) {
                $v = mb_strtolower(trim((string) $a[$arg]));
                $allowed = $arg === 'barcode' ? ['qr', 'code128', 'none'] : ['a4', 'a5', 'thermal'];
                if (! in_array($v, $allowed, true)) {
                    return ['summary' => ($arg === 'barcode' ? 'Barcode must be qr, code128, or none.' : 'Paper must be A4, A5, or thermal.')];
                }
                $payload[$col] = $v;
                $labels[] = $col === 'barcode_type' ? 'barcode' : 'paper size';
            }
        }
        foreach ([
            'deposit_percent' => 'deposit_suggest_percent', 'warranty_days' => 'default_warranty_days',
            'retention_days' => 'data_retention_days',
        ] as $arg => $col) {
            if (isset($a[$arg])) {
                $payload[$col] = $arg === 'deposit_percent' ? (float) $a[$arg] : (int) $a[$arg];
                $labels[] = str_replace('_', ' ', $arg);
            }
        }
        foreach (['labor_product' => 'labor_product_id', 'diagnostic_product' => 'diagnostic_product_id'] as $arg => $col) {
            if (! empty($a[$arg])) {
                $p = $this->resolveProduct((string) $a[$arg]);
                if (! $p instanceof \App\Models\POSbot\Product) {
                    return ['summary' => "No product matching '{$a[$arg]}' for {$arg}."];
                }
                $payload[$col] = $p->id;
                $labels[] = $arg === 'labor_product' ? 'labor product' : 'diagnostic product';
            }
        }
        if (! empty($a['post_invoice_status'])) {
            $st = $this->repairStatusResolve($a['post_invoice_status']);
            if (! $st) {
                return ['summary' => "No repair status matching '{$a['post_invoice_status']}'."];
            }
            $payload['post_invoice_status_id'] = $st->id;
            $labels[] = 'post-invoice status';
        }
        foreach (['email_enabled' => 'notify_email_enabled', 'sms_enabled' => 'notify_sms_enabled',
                  'whatsapp_enabled' => 'notify_whatsapp_enabled', 'in_app_enabled' => 'notify_in_app_enabled'] as $arg => $col) {
            if (array_key_exists($arg, $a)) {
                $payload[$col] = (bool) $a[$arg];
                $labels[] = str_replace('_enabled', ' notifications', $arg);
            }
        }
        if (! $payload) {
            return ['summary' => 'Nothing to change — give at least one setting, e.g. deposit_percent: 30 or warranty_days: 90.'];
        }
        $what = 'update repair settings — '.implode(', ', array_unique($labels));
        $scope = 'rsettings:'.md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_repair_settings', $scope, $user)) {
            return $this->repairPreview($a, $user, 'update_repair_settings', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\RepairSettingController::class)
            ->update(Request::create('', 'PUT', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Repair settings saved — '.implode(', ', array_unique($labels)).'.'];
    }

    private function t_list_imei_flags(array $a, $user): array
    {
        $res = app(\Modules\Repair\Http\Controllers\ImeiFlagController::class)->index();
        $rows = collect($res->getData(true)['data'] ?? [])->map(fn ($f) => [
            'serial' => $f['serial_imei'], 'reason' => $f['reason'],
            'flagged by' => $f['created_by'] ?? '—',
            'when' => ! empty($f['created_at']) ? \Carbon\Carbon::parse($f['created_at'])->toDateString() : null,
        ])->all();
        return [
            'summary' => $rows === []
                ? 'The serial/IMEI blocklist is empty — nothing is refused at intake.'
                : count($rows).' serial(s) on the blocklist — intake refuses them at every branch.',
            'headers' => $rows ? ['serial', 'reason', 'flagged by', 'when'] : null,
            'rows' => $rows,
        ];
    }

    private function t_flag_repair_serial(array $a, $user): array
    {
        $serial = trim((string) ($a['serial'] ?? ''));
        if (mb_strlen($serial) < 4) {
            return ['summary' => 'Give the serial or IMEI to block (min 4 characters).'];
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            return ['summary' => 'Give a reason for blocking it (min 5 characters) — it is audited.'];
        }
        if (\Modules\Repair\Models\RepImeiFlag::where('serial_imei', 'like', '%'.mb_substr($serial, -8).'%')->exists()) {
            return ['summary' => "That serial is already on the blocklist — nothing to do."];
        }
        $what = 'block serial '.$this->repairMask($serial).' — intake refuses it at every branch. Reason "'.$reason.'" is audited';
        $scope = 'imeiflag:'.mb_strtolower($serial);
        if (! self::confirmTokenValid($a, 'flag_repair_serial', $scope, $user)) {
            return $this->repairPreview($a, $user, 'flag_repair_serial', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\ImeiFlagController::class)
            ->store(Request::create('', 'POST', ['serial_imei' => $serial, 'reason' => $reason])));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Serial blocked — any intake of it is refused at every branch until it is unflagged."];
    }

    private function t_unflag_repair_serial(array $a, $user): array
    {
        $serial = trim((string) ($a['serial'] ?? ''));
        if ($serial === '') {
            return ['summary' => 'Which flagged serial?'];
        }
        $flags = \Modules\Repair\Models\RepImeiFlag::where('serial_imei', 'like', '%'.mb_substr($serial, -8).'%')
            ->orWhere('serial_imei', 'like', '%'.$serial.'%')->get();
        $flag = match (true) {
            $flags->isEmpty() => null,
            $flags->count() === 1 => $flags->first(),
            default => $flags->first(fn ($f) => mb_strtolower($f->serial_imei) === mb_strtolower($serial)) ?? $flags,
        };
        if (! $flag instanceof \Modules\Repair\Models\RepImeiFlag) {
            return $flag instanceof \Illuminate\Support\Collection
                ? ['summary' => "Several flagged serials match '{$serial}' — which one? ".$flags->map(fn ($f) => $this->repairMask($f->serial_imei))->implode(', ')]
                : ['summary' => "Serial '{$serial}' is not on the blocklist."];
        }
        $what = 'remove '.$this->repairMask($flag->serial_imei).' from the blocklist — it can be taken in again (the removal is audited)';
        $scope = 'imeiunflag:'.$flag->id;
        if (! self::confirmTokenValid($a, 'unflag_repair_serial', $scope, $user)) {
            return $this->repairPreview($a, $user, 'unflag_repair_serial', $scope, $what);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\Repair\Http\Controllers\ImeiFlagController::class)
            ->destroy($flag));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Serial removed from the blocklist — intake accepts it again.'];
    }

    // -- admin helpers -------------------------------------------------------

    private function repairBrandPick($ref)
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        $exact = RepBrand::whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = RepBrand::where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function repairModelPick($ref)
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        $exact = \Modules\Repair\Models\RepDeviceModel::whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = \Modules\Repair\Models\RepDeviceModel::where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function repairChecklistPick($ref)
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        $exact = \Modules\Repair\Models\RepChecklist::whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = \Modules\Repair\Models\RepChecklist::where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function repairPickMiss($hit, $ref, string $what): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several {$what}s match '{$ref}' — which one? ".$hit->pluck('name')->implode(', ')];
        }
        return ['summary' => "No {$what} matching '{$ref}'."];
    }

    private function repairMask(string $serial): string
    {
        $serial = trim($serial);
        return mb_strlen($serial) > 4 ? '****'.mb_substr($serial, -4) : $serial;
    }

    /** Friendly status args -> controller payload (merged onto $seed). */
    private function repairStatusPayload(array $a, array $seed): array
    {
        $payload = $seed;
        if (isset($a['color'])) {
            $payload['color'] = trim((string) $a['color']) ?: null;
        }
        if (array_key_exists('is_default', $a)) {
            $payload['is_default'] = (bool) $a['is_default'];
        }
        if (array_key_exists('closes_job', $a)) {
            $payload['is_terminal'] = (bool) $a['closes_job'];
        }
        if (array_key_exists('hands_device_back', $a)) {
            $payload['releases_device'] = (bool) $a['hands_device_back'];
        }
        if (array_key_exists('notifies_customer', $a)) {
            $payload['notify_customer'] = (bool) $a['notifies_customer'];
        }
        return $payload;
    }

    private function repairStatusBehaviour(array $p): string
    {
        return implode('; ', array_filter([
            ! empty($p['releases_device']) ? 'hands the device back (closes the job, needs a paid invoice)' : null,
            ! empty($p['is_terminal']) && empty($p['releases_device']) ? 'closes the job' : null,
            ! empty($p['is_default']) ? 'new jobs start here' : null,
            ! empty($p['notify_customer']) ? 'messages the customer' : null,
        ]));
    }

    /** Friendly checklist args -> controller payload (items strings -> rows). */
    private function repairChecklistPayload(array $a, array $seed, bool $updating = false): array
    {
        $payload = $seed;
        if (! empty($a['name'])) {
            $payload['name'] = trim((string) $a['name']);
        }
        if (array_key_exists('brand', $a)) {
            $ref = trim((string) $a['brand']);
            if ($ref === '' || in_array(mb_strtolower($ref), ['none', 'any'], true)) {
                $payload['brand_id'] = null;
            } else {
                $b = $this->repairBrandPick($ref);
                if (! $b instanceof RepBrand) {
                    return ['error' => $this->repairPickMiss($b, $ref, 'brand')];
                }
                $payload['brand_id'] = $b->id;
            }
        }
        if (isset($a['items']) && is_array($a['items'])) {
            $payload['items'] = collect($a['items'])->map(fn ($it) => is_array($it)
                ? ['label' => (string) ($it['label'] ?? ''), 'required' => (bool) ($it['required'] ?? false)]
                : ['label' => (string) $it, 'required' => false]
            )->filter(fn ($it) => $it['label'] !== '')->values()->all();
        }
        if (array_key_exists('active', $a)) {
            $payload['is_active'] = (bool) $a['active'];
        }
        return ['payload' => $payload];
    }

    private function repairJobMiss($hit, $ref): array
    {
        if ($hit instanceof \Illuminate\Support\Collection) {
            return ['summary' => "Several job sheets match '{$ref}' — which one? " . $hit->map(fn ($j) =>
                $j->job_sheet_no . ' (' . ($j->customer?->name ?? 'no customer') . ')'
            )->implode(', ')];
        }
        return ['summary' => "No job sheet matching '{$ref}' — try the job-sheet number, e.g. JS-0007."];
    }

    private function repairStatusResolve($ref): ?RepStatus
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        return RepStatus::whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first()
            ?? RepStatus::where('name', 'like', "%{$ref}%")->orderBy('sort_order')->first();
    }

    private function repairPreview(array $a, $user, string $tool, string $scope, string $what): array
    {
        return [
            'summary' => "PREVIEW ONLY — nothing changed yet: {$what}. Show this, ask the user to confirm, then call again with confirm_token.",
            'data' => [
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->repairPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
        ];
    }

    private function repairPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        \Illuminate\Support\Facades\Cache::put('assist-repair-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingRepairConfirmation($user): ?array
    {
        $pending = \Illuminate\Support\Facades\Cache::get('assist-repair-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = \Illuminate\Support\Facades\Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
