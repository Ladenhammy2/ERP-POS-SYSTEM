# Templates — Trigger Catalog, Bodies & Tag Engine

Page: Notification Center → **Templates** tab
Endpoint: `GET notifications/api/templates` (`notifications.center`) ·
`PUT notifications/api/templates/{trigger}` (`notifications.manage`)
Model: `NtfTemplate` (`BelongsToCompany`; unique `(company_id, template_for)`)

## Purpose

One template row per company per trigger. The template decides **what the
message says** on each channel and **which channels auto-send** when the
trigger fires. Companies start with the seeder's default bodies; every field
is editable.

## Data model — `ntf_templates`

| Column | Notes |
|---|---|
| `company_id`, `template_for` | unique pair; `template_for` is the trigger key |
| `label`, `audience` | `customer`/`supplier`/`internal` — server-owned on save (from the catalog, not the request) |
| `email_subject`, `email_body` | body is HTML — sanitized on save |
| `sms_body`, `whatsapp_body` | plain text |
| `in_app_title`, `in_app_body` | shared by the in-app and push channels (push reuses these fields) |
| `auto_send_email`, `auto_send_sms`, `auto_send_whatsapp`, `auto_send_in_app`, `auto_send_push` | channel toggles — the *only* place automatic dispatch is armed |
| `is_active` | master switch — inactive ⇒ the trigger enqueues nothing |

## The 13 triggers

| Key | Audience | Auto-send defaults | Manual send |
|---|---|---|---|
| `new_sale` | customer | in_app ✗ · all external ✗ | `sale` |
| `sale_payment_received` | customer | — | `sale`, `sale_payment` |
| `sale_return` | customer | — | `sales_return` |
| `completed_sale_edited` | internal *(security)* | in_app ✓ push ✓ | `sale` |
| `proforma_sent` | customer | — | `proforma` |
| `quotation_sent` | customer | — | `quotation` |
| `statement_ledger` | customer | **email ✓** (replaces legacy mailer) | `customer` |
| `purchase_order` | supplier | — | `purchase_order` |
| `purchase_payment_paid` | supplier | — | `purchase_payment` |
| `low_stock_alert` | internal | in_app ✓ push ✓ | none (scheduled) |
| `daily_sales_summary` | internal → **company contacts** | in_app ✓ push ✓ | none (scheduled) |
| `security_alert` | internal *(security)* | in_app ✓ push ✓ | none (auto) |

"Internal → company": `daily_sales_summary` carries `deliver_to: 'company'` —
external channels go to the **company's own email/phone** (the business
report goes to the business), while in_app/push still reach staff users.

`ContextFactory::TRIGGER_DOCUMENTS` gates which document types a trigger may
be manually sent against — `[]` means scheduled/automatic only.

## The tag engine (`TagParser`)

`{tag}` placeholders are substituted from the normalized context
(`business`, `branch`, `contact`, `doc`, `payment`, `items`, `extra`).

**Always available:** `{business_name}`, `{business_email}`, `{business_phone}`,
`{branch_name}`, `{date}` (today, server date).

**Customer/supplier documents:** `{contact_name}`, `{contact_email}`,
`{contact_mobile}`, `{doc_number}`, `{doc_date}`, `{total_amount}`,
`{paid_amount}`, `{due_amount}`, `{payment_status}`, `{items_table}` (HTML
table for email), `{items_list}` (plain text lines).

**Document-number aliases:** `{invoice_no}`, `{po_number}`,
`{proforma_number}`, `{quote_number}`, `{return_number}` all resolve to
`doc.number`. `sale_return` also gets `{original_invoice_no}`.

**Payments** add `{payment_no}`, `{payment_amount}`, `{payment_method}`,
`{collected_by}`. **Statements** add `{statement_period}`, `{statement_from}`,
`{statement_to}`, `{opening_balance}`, `{closing_balance}`, `{total_debit}`,
`{total_credit}`, `{balance_due}` (computed by `CustomerLedgerService` for the
period in the payload). **Low-stock** adds `{products_table}`,
`{products_list}`, `{product_count}`. **Completed-sale-edited** adds
`{reason}`, `{previous_total}`, `{new_total}`, `{amount_paid}`, `{edited_by}`.
**Daily summary** adds `{summary_date}`, `{sales_total}`, `{sales_count}`,
`{payments_total}`, `{top_items}`. **Security alert** adds `{event}`,
`{actor}`, `{subject_name}`, `{detail}`, `{ip_address}`, `{occurred_at}`.

Scalar `extra` keys also become `{key}` tags — extension triggers (e.g.
Repair's status notification) pass arbitrary context this way.

### Escaping rules

- `forHtml=true` (email bodies): every tag value is HTML-escaped **except**
  `{items_table}`/`{products_table}` — those builders escape their own cell
  contents and are the sanctioned raw-HTML tags.
- Plain channels get raw values.
- Money formats via `number_format($amount, 2)` — **not** the company's
  currency precision (values are pre-formatted strings in some extras).

## Sanitization on save

`email_body` passes through `MessageSanitizer::clean` (HTMLPurifier) —
allowlist tags (`p,br,strong,b,em,i,u,s,ul,ol,li,blockquote,table,thead,
tbody,tfoot,tr,td,th,caption,a[href|title],span,div,h1–h6,hr,small`),
allowlist CSS properties, `http`/`https`/`mailto` URIs only. Scripts, event
handlers and exotic schemes never survive — the delivery-log viewer renders
stored bodies, so template HTML is a stored-XSS surface.

## UI — Templates page

- Rows come from `GET templates` — the **catalog merged over existing rows**,
  so an unseeded trigger still renders editable (saving creates the row via
  `updateOrCreate`).
- Grouped by audience: Customer / Supplier / Internal. Collapsible rows show
  the enabled-channel summary (`Auto: Email, SMS…`) and a `Disabled` badge.
- Five channel toggles + `Template active` master switch; email subject,
  `RichTextEditor` email body, SMS/WhatsApp textareas, in-app/push title+body.
- **Available Tags** sidebar — `ContextFactory::availableTags($key)` chips;
  clicking appends to the last-focused field (`email_subject` default…
  actually the last-focused body field, falling back to `email_body`).
- All controls `disabled={!canManage}` — `canManage` uses
  `canImplied(permissions, 'notifications.manage')` from the module's
  `permissions.js`, mirroring `User::hasPermission`.

## Auditing

Every save writes `NtfAudit` — `template_created`/`template_updated` with
old/new values; activation flips append `— ACTIVATED`/`— DEACTIVATED` to the
description. Template edits are security-sensitive: they change what every
future customer sees, and disabling `security_alert` silences the alarm.
(`notifications.template_updated`/`template_created` are themselves in
`SecurityAlertMap` — editing a template raises a security alert.)

## Validation & errors

- Unknown `{trigger}` key → `404`.
- `PUT` validation: bodies `nullable|string` (email subject/title `max:255`),
  toggles `nullable|boolean`.
- Missing `notifications.manage` → `403`.

## Findings & gaps

- Resolved **N5** — `purchase_return` was a seeded dormant trigger with no
  table/model/call site; it has been removed from the catalog and seeder
  defaults (12 triggers). Existing `purchase_return` template rows stay inert
  in the DB — re-add the catalog key if a purchase-return feature lands.
- Info — push reuses `in_app_title`/`in_app_body`; there is no separate push
  body field (by design).
- Info — template money tags render `number_format(…, 2)`, not the company
  currency precision; scheduled-report extras pre-format at company precision
  instead (see scheduled-alerts).
