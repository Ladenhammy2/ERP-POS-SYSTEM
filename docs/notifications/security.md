# Security & Abuse-Surface Reference

The messaging layer is a high-value abuse target — it can send mail and SMS
under the company's identity and budget. This page collects every hardening
control and where it lives.

## Permission model

| Code | Scope | Notes |
|---|---|---|
| `notifications.view` | core bell page | core-seeded; page link only — the API is user-scoped |
| `notifications.center` | read: templates, settings | module-seeded; tabs' gate |
| `notifications.logs` | delivery log list | module-seeded |
| `notifications.manage` | write: templates, settings, test-email, resend | module-seeded; implies `center`/`logs` server-side |
| `notifications.send` | manual send/preview | module-seeded; template-identical sends only |
| `notifications.override` | recipient/subject/body edits on manual send | module-seeded; **exact-match** — `manage` can't imply it |

`notifications.override` is in `config/security.php`
`exact_match_permissions` — deliberately phishing-grade: changing who a
message goes to and what it says is the difference between "resend the
invoice" and "mail anyone anything".

`RequireNotificationPermission` = auth → **`superadmin.gating`
`filterEnabled`** (package exclusion 403s even for admins / stale grants)
→ `hasPermission(any-of)` → 401/403. Same contract Repair's and CRM's
middlewares use.

## Hardening catalogue

### Phishing / spoofing

- **Override gate** (`SendController::assertNoOverrides`) — without
  `notifications.override`, every field of a manual send must equal the
  template-rendered preview exactly. Recipient, subject, per-channel body
  are all compared; a single differing byte → 403.
- **Test email goes to the actor** — non-admins can only test to their own
  address (`403` otherwise); 10/hour per user.
- **Rate limits** — `send`: 30/hour/user + 500/day/company + 10/day/
  recipient. `preview`: 60/min/user. `resend`: 30/hour/user. Push-token
  writes: 20/min.
- **Resend bounds** — max 3 per log, 24h cooldown on delivered rows.
- **Manual attribution** — `payload.manual` + `sent_by`; in-app bodies are
  prefixed `[Sent by X]` so a staff-authored push can't impersonate a
  system alert.

### Injection / XSS

- `MessageSanitizer` (HTMLPurifier) on template `email_body` at save and on
  manual email-body overrides — allowlisted tags/CSS/URI schemes.
- `TagParser` escapes all tag values in HTML context except the two
  self-escaping RAW_HTML_TAGS (`{items_table}`, `{products_table}`).
- The log viewer renders email bodies in a `sandbox=""` iframe — even a
  pre-sanitization legacy body can't run script in the viewer's session.
- Repair's own tag renderer escapes values for HTML and strips control
  characters; subject lines are collapsed to a single header line.

### Secrets

- Gateway configs encrypted at rest (`EncryptedJson`, app key) + migration
  that re-encrypted legacy plaintext rows.
- Read API returns recursive `••••••••` masks; writes restore masked echoes
  to stored values; audits mask secrets in old/new diffs.
- FCM service-account JSON lives at `notifications.fcm.credentials`
  (default `storage/app/private/` — outside web root); JWT is self-signed,
  exchanged for a 1-hour OAuth token cached 55min; the file never leaves
  the server — clients only ever hold their own device token.
- `scrubError` masks bearer/token/key/password/secret/auth values in any
  gateway error before it lands on `ntf_logs.error_message`.

### SSRF / transport

- Gateway URLs: `https://` required for public hosts; private/loopback
  hosts may use http (LAN gateways).
- Cloud-metadata hosts (`169.254.169.254`, `metadata.google.internal`)
  hard-blocked.
- Unencrypted SMTP (`encryption=none`) allowed only to private relays.

### Tenant & branch isolation

- `NtfTemplate`/`NtfSetting`/`NtfLog` all `BelongsToCompany` — company
  scoping by global scope.
- Log **index** additionally restricts branch-only users to their own
  branches (bodies carry customer PII); shared company-level rows are
  visible (deliberate — `branchScopeIncludesSharedRows=true`), resend adds
  an explicit `accessibleIds` check.
- `internal_recipient_ids` validated as company users
  (`TenantRule::companyUser`); manual `user_ids` too.
- Manual `document_id` resolution goes through scoped `find()` — a foreign
  document 404s, never leaks context.
- Push tokens are **user-scoped not company-scoped** — the device belongs
  to a person; dispatch already restricts push recipients to staff. A token
  re-registered under a different login moves ownership (locked update);
  max 10 devices per user (oldest pruned); token hidden from serialization.

### Evidence preservation

- `payload.security=true` on security-trigger bell rows → `DELETE` 422s —
  a compromised account can't hide its own alerts.
- `auditDeliveryFailure` on security-trigger delivery failure →
  `security_delivery_failed` audit → `SecurityAlertMap` re-alerts over the
  surviving channels.
- Security-trigger templates seed `in_app`+`push` on; `is_active=false`
  disables them — which itself audits `— DEACTIVATED` and raises a
  `template_updated` security alert.

## Audit coverage (`NtfAudit` → `audit_logs`, module `notifications`)

| Action | Fired on |
|---|---|
| `template_created` / `template_updated` | every template save (with ACTIVATED/DEACTIVATED marker) |
| `settings_updated` | every settings PUT (masked diffs, gateway-change marker) |
| `test_email_sent` | test email (status + scrubbed error) |
| `manual_sent` | manual send (channels, overridden flag, log count) |
| `log_resent` | resend (channel, recipient, attempt #) |
| `security_delivery_failed` | security-trigger delivery failure |
| `data_export` | log export (via `ExportsTable`) |

Plus the scheduled statement command's `customers.sent` audit per company.

**Deviation (#22):** `NtfAudit::log` wraps `AuditLog::create` in try/catch —
"auditing must never break the operation" — so it is **not**
fail-closed/transaction-scoped like business writes. A failed audit doesn't
roll back the template edit (finding **N6**). Same for the module's writes
generally: template/settings updates aren't wrapped in `DB::transaction`
with their audit row.

## Delivery-failure escalation & the circuit breaker (N4, resolved)

`security_delivery_failed` is itself a `SecurityAlertMap` event — a failed
security alert raises another `security_alert`, re-signaling over whatever
channels still work. Without a guard, an all-channels-broken state would
loop forever (each failure audits, each audit re-alerts).

**The breaker** lives in `SecurityAlertMap::dispatch`: a
`security_delivery_failed` audit re-dispatches only when no earlier failure
audit exists for the same company + trigger within
`DELIVERY_FAILURE_ALERT_COOLDOWN_MINUTES` (60). Every failure still writes
its audit row — the forensic record is complete; only the re-alert is
rate-limited. Result: at most one escalation per company/trigger/hour while
a channel stays broken; a *different* security trigger's failure is a
separate incident and still alerts immediately.
