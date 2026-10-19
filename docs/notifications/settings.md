# Settings — Gateways, Recipients & Schedules

Page: Notification Center → **Settings** tab
Endpoints: `GET notifications/api/settings` (`notifications.center`) ·
`PUT notifications/api/settings` (`notifications.manage`) ·
`POST notifications/api/settings/test-email` (`notifications.manage`)
Model: `NtfSetting` — one row per company (`company_id` unique),
auto-created by `forCompany()`.

## Fields

| Setting | Values | Effect |
|---|---|---|
| `email_mode` | `system` \| `custom` | `system` = app's default mailer; `custom` = per-company SMTP below |
| `email_from_name` / `email_from_address` | string / email | From override — applies in **both** modes whenever set |
| `smtp_config` | `{host, port, encryption, username, password, timeout}` | used only when `email_mode=custom` and `host` non-empty |
| `sms_config` | `{url, method, to_param, message_param, sender_id, sender_param, headers, extra_params, success_field, success_value}` | generic HTTP SMS gateway shape (see delivery.md) |
| `whatsapp_config` | `{url, token, instance_id, instance_param, phone_param, body_param, extra_params}` | generic WhatsApp API shape |
| `internal_recipient_ids` | user ids ≤100, `TenantRule::companyUser` | internal-alert audience; empty ⇒ admins + `notifications.manage` holders |
| `low_stock_schedule` | `hourly` \| `daily` \| `weekly` \| `off` | gates the hourly low-stock command (daily/weekly fire at the summary hour; weekly = Mondays) |
| `daily_summary_time` | `H:i` | the hour the daily summary + daily/weekly low-stock run — **only the hour is compared** (see N7) |
| `low_stock_state` | `{hash, sent_at}` | server-side dedupe state, not editable from the form |
| `expiry_alert_schedule` | `hourly` \| `daily` \| `weekly` \| `off` | gates the expiry-alert command (default **daily** at the summary hour) |
| `expiry_alert_days` | 1–365 (default **30**) | how far ahead batches alert |
| `expiry_alert_state` | `{hash, sent_at}` | server-side dedupe state, not editable |

## Secrets handling — three layers

1. **At rest** — `smtp_config`, `sms_config`, `whatsapp_config` cast through
   `EncryptedJson` (app-key `Crypt::encryptString`). The cast reads legacy
   plaintext transparently; migration `2026_12_04_000001` re-encrypted
   existing rows. A DB dump/backup no longer carries live keys.
2. **On read** — `masked()` recursively replaces any string field whose key
   matches `key|token|secret|password|auth|credential` with `••••••••` —
   including nested `headers.Authorization`.
3. **On write** — `restoreMasked()` maps echoed `••••••••` values back to the
   stored secret (recursively), so saving the form with untouched masked
   fields doesn't blank the credentials. `NtfAudit::maskSecrets` applies the
   same masking to audit old/new values — the audit trail never stores the
   credential it protects.

## Write validation & guards

- `ALLOWED_CONFIG_KEYS` whitelists structural keys per gateway — unknown keys
  (except inside the free-form `headers`/`extra_params` maps) are dropped
  before storage. `assertSafeConfig` enforces:
  - Gateway `url`s must be `https://` **unless** the host is private
    (localhost, 127.0.0.1, ::1, or RFC-private/reserved IP) — message bodies
    and tokens can't ride plaintext HTTP to a public host.
  - `169.254.169.254` and `metadata.google.internal` are hard-blocked
    (cloud-metadata SSRF).
  - `smtp_config.encryption=none` is refused for non-private hosts —
    unencrypted SMTP is a local-relay option only.
- `internal_recipient_ids.*` must be company users (`TenantRule::companyUser`
  — fail-closed with no session company).
- `GET show` also returns `internal_users` — company members (`company_user`
  or `branch_user`) as id/name/email options for the picker.

## Test email

`POST settings/test-email` `{email}` — writes a real `_test` log row and
delivers synchronously (no queue). Constraints:

- Non-admins may only send **to their own address** (arbitrary-address
  testing is a spam/spoofing vector); admins may target anywhere.
- Rate-limited **10/hour per user**.
- Response: `Test email sent successfully.` or `422` with the (scrubbed)
  delivery error. Audited `test_email_sent` with status + error.

## Auditing

Every `PUT` writes `settings_updated` with masked old/new values; gateway
config changes append `— gateway configuration changed` to the description.
`notifications.settings_updated` is a `SecurityAlertMap` high-risk event —
changing gateways raises a security alert.

## UI — Settings page

Four cards: **Email** (mailer select, From name/address, SMTP fields when
custom, test-email row), **SMS Gateway** (URL, method, sender id, param
names, Authorization header), **WhatsApp Gateway** (URL, token, instance id,
param names), **Internal Recipients & Schedules** (user checkbox list,
low-stock schedule, expiry alert schedule + window, summary time). All controls `disabled={!canManage}`;
the Save button renders only for `notifications.manage` holders.

## Findings & gaps

- **N7 (info)** — `daily_summary_time` is stored `H:i` but the commands
  compare only the hour (`substr($time, 0, 2) === now()->format('H')`).
  `21:45` fires on the first hourly tick of hour 21 — minutes are accepted
  by validation but ignored at runtime.
- Info — `email_from_address` applies even in `system` mode (the From is
  overridden on the default mailer); the UI hints only for custom mode.
- Info — masked-secret restore is pattern-based (`•`+ only); a user who
  literally typed `••••••••` would keep the old secret — indistinguishable
  by design.
