# Delivery — Dispatch Engine, Channels, Queue & Logs

The path from "a trigger fired" to "a message arrived". Everything flows
through `DispatchService` (the `notifications.dispatcher` singleton).

## Dispatch paths

| Entry | Method | Who calls it | Channel selection |
|---|---|---|---|
| Automatic | `trigger($key, $model, $extra)` | core call sites | template `auto_send_*` flags |
| Scheduled | `triggerSystem($key, $companyId, $extra)` | module commands, `SecurityAlertMap` | template `auto_send_*` flags |
| Manual | `sendManual($key, $model, $channels, $overrides)` | `SendController`, `RepairNotifier` | caller-picked channels |
| Direct | `deliver($log)` | `SendNotificationJob`, `testEmail`, `resend` | the log's own channel |

`trigger()`/`triggerSystem()` **never throw** — a notification failure must
not break the transaction that raised it (failures log a warning and return
null/[]). Both skip when the template is missing or `is_active=false`.

`sendManual()` also accepts **unknown trigger keys** — if no template row
exists it builds a transient one (`audience` defaults `customer`). This is
how Repair's `repair_status_update` works: callers supply `bodies`,
`subject`, `email`/`phone`/`user_ids` outright; the catalog entry isn't
required. (The HTTP `send` endpoint restricts triggers to the catalog —
extension triggers are service-level only.)

## Enqueue — one log row per channel × recipient

For each chosen channel, `recipientsFor()` resolves the audience, the body is
tag-parsed (or taken from `body_overrides` — email overrides get
`MessageSanitizer` first), and a `ntf_logs` row is created `status=queued`
with `SendNotificationJob::dispatch($log->id)`. No recipients or an empty
rendered body ⇒ that channel is skipped with no row.

`branch_id` copies from the source document (`$model->branch_id`) — that's
what lets branch-restricted staff see only their own sends in the log.

## Recipient resolution (`recipientsFor`)

- **Staff-only channels** (`in_app`, `push`): always staff users, regardless
  of trigger audience. Push additionally requires the user to hold at least
  one registered `ntf_push_tokens` device — no device ⇒ no log row at all.
- **Internal audience** triggers: `context.recipient.user_ids` (manual
  override) → else `ntf_settings.internal_recipient_ids` → else fallback =
  company admins + `notifications.manage` holders.
- **Customer/supplier audience**: the contact's `email` (email channel) or
  `phone` (sms/whatsapp). No address ⇒ skip.
- **Company-directed** (`daily_sales_summary`): external channels target the
  company's own email/phone.
- **Opt-out**: `contact.notification_opt_out` suppresses email/sms/whatsapp
  for customer/supplier audiences. In-app/push are exempt (staff). Manual
  resend bypasses the flag deliberately — that's service recovery, not
  marketing.

## Queue execution — `SendNotificationJob`

- `ShouldQueue`, `tries=2`, `backoff()=60s`, **`afterCommit=true`** — the
  job runs only after the surrounding DB transaction commits, so a rolled-
  back sale never sends a phantom invoice email (and the `ntf_logs` row it
  reads exists by then).
- `handle()` re-reads the log and skips anything not `status=queued` —
  a resend-in-flight or already-delivered row is a no-op.
- `deliver()` switches on `log.channel`, calls the channel's `send()`, then
  marks `sent` or `failed` (+ scrubbed `error_message`).
- `failed(\Throwable)` (transport crash, timeout) marks a still-queued row
  `failed` with `Job failed: …`.
- Gateway error strings are scrubbed through `scrubError` — bearer/token/
  key/password/secret/authorization values are masked to `***` and the
  message truncated to 500 chars before persisting.

## The five channels

| Channel | Sender | Recipient field | Notes |
|---|---|---|---|
| `email` | `EmailChannel` | email address | `email_mode=custom` + `smtp_config.host` builds a runtime `ntf_custom` mailer; else default mailer. `email_from_address`/`_name` override the From. Attaches `DocumentPdf::forLog()` (invoice/receipt/return/quotation/proforma/statement) best-effort; embeds `payload.chart` PNG for the daily summary. |
| `sms` | `SmsChannel` | phone | Generic HTTP gateway: `url`, `get|post`, `to_param`, `message_param`, `sender_id`/`sender_param`, `headers`, `extra_params`, optional `success_field`/`success_value` response check. 15s timeout; non-2xx or failed success-field ⇒ RuntimeException. |
| `whatsapp` | `WhatsAppChannel` | phone | `url` + Bearer `token`, `instance_id`/`instance_param`, `phone_param`, `body_param`, `extra_params`. POST only. |
| `in_app` | `InAppChannel` | user id | Inserts a row into the core `notifications` table (`type=Modules\Notifications\InAppMessage`) — the bell picks it up. `payload.manual`+`sent_by` prefix the body `[Sent by X]`. |
| `push` | `PushChannel` | user id | Fans out to all of the user's devices via `FcmClient` (FCM HTTP v1). Dead tokens (`UNREGISTERED`/404/invalid-token) are deleted; `last_used_at` stamps on success; the log fails only if **zero** devices accept. Title ≤120 / body ≤900 chars, HTML stripped; `visibility=PRIVATE` keeps figures off the lock screen. |

## Delivery logs — `ntf_logs`

| Column | Notes |
|---|---|
| `company_id`, `branch_id` | company scope + branch copy from the source doc |
| `channel`, `template_for` | delivery path + trigger (or `_test` for test emails) |
| `recipient_address`, `recipient_name` | email/phone/user-id + display name |
| `subject`, `message_body` | final rendered content — purged by retention |
| `payload` | structured extras: `items`/`product_count`, `statement_from/to/period`, `chart`, `security`, `manual`/`sent_by` |
| `status`, `error_message`, `resend_count` | `queued`/`sent`/`failed` |
| `notifiable_type`/`notifiable_id` | morph to the source document |
| `created_by` | actor (null for scheduled) |

### Logs page (`notifications.logs`)

- `GET logs`: filters `channel`, `status`, `template_for`, `search`
  (recipient address/name/subject), `date_from`/`date_to`; sortable
  `created_at`, `channel`, `template_for`, `recipient` (name-or-address
  coalesce), `subject`, `status`; default `created_at desc`; paginate 15.
- **Branch-restricted users see only their own branches' logs** — bodies
  carry customer PII + financials (`BranchScope::accessibleIds`; `null`
  branch ids are invisible to restricted users on this index).
- Export columns: Date, Channel, Trigger, Recipient, Subject, Status
  (`notification-logs` filename) — `permissions` is forwarded to `DataTable`,
  so `export.view` holders see the icons and the server `maybeExport` path
  (audited `data_export`) engages.
- View modal: metadata grid + body — email bodies render inside a
  `sandbox=""` iframe (stored bodies predate the sanitizer; overrides are
  user-controlled); other channels render in a `<pre>`.

### Resend (`POST logs/{log}/resend`, `notifications.manage`)

Bounded re-queue for failed/stale deliveries:

- `sent` within **24h** → 422 (can't re-blast a delivered message)
- `resend_count >= 3` → 422
- 30 resends/hour per user → 429
- Foreign-branch log → 403 (explicit `accessibleIds` check; `{log}` binding
  is company-scoped via `BelongsToCompany`, shared rows included by design)
- Re-queue sets `status=queued`, clears `error_message`, bumps
  `resend_count`, dispatches a fresh `SendNotificationJob`, and audits
  `log_resent`.

## Manual send & preview (`notifications.send`)

`SendController` powers the shared `SendNotificationModal` (mounted on
`SalesPage`; any page can mount it — must be gated on the module being
enabled):

- `POST preview` — 60/min per user. `{trigger, document_type, document_id}`
  → resolved through `DOCUMENT_MODELS` inside company/branch scopes;
  `TRIGGER_DOCUMENTS` enforces trigger↔document compatibility. Returns
  `template`, `context_tags`, per-channel `bodies`, `recipient`.
- `POST send` — **30/hour per user** + **500/day per company** + **10/day
  per recipient** (md5 of email/phone). `channels[]` ∈
  email/sms/whatsapp/in_app/push, `user_ids` ≤50 company members
  (`TenantRule::companyUser`).
- **Override gate**: without `notifications.override` (exact-match —
  `notifications.manage` does not imply it) or admin, the request must be
  *identical* to the template preview: recipient email/phone, subject, and
  every channel body are compared field-by-field; any deviation → 403.
  This is the phishing-relay control — a plain sender can only re-send what
  the template would have produced to the document's own contact. The modal
  enforces the same boundary client-side via `canOverride` — recipient,
  subject, and body inputs render `disabled` (with an explanatory note) for
  plain senders, so they never offer a control the server would reject.
- Success → `{n} notification(s) queued` + `log_ids`; nothing-to-send → 422.
  Audited `manual_sent` with channels + `overridden` flag + log count.

## Delivery-failure escalation (security triggers)

`SECURITY_TRIGGERS` = `security_alert`, `completed_sale_edited`. When a
security-triggered log fails delivery, `auditDeliveryFailure` writes a
`security_delivery_failed` audit row (module `notifications`) — which is
itself in `SecurityAlertMap`, so the failure re-raises `security_alert`
over the other channels. Intent: a broken email channel doesn't silence the
alert — it re-signals wherever still works. **Circuit breaker (N4):** the
re-dispatch is deduplicated per company + trigger per 60 minutes
(`SecurityAlertMap::DELIVERY_FAILURE_ALERT_COOLDOWN_MINUTES`) — the audit
row is written on every failure, but the alert re-fires at most hourly, so
an all-channels-broken state can't self-sustain.
