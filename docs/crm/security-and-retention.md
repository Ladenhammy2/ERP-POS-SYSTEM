# CRM — Security & Retention

The whole-module security surface in one place: PII masking, marketing
consent, encrypted credentials, portal lockout, audit coverage, and the
nightly anonymization eraser. The C1–C5 hardening migration and the C19
retention migration built most of this — this page is the map of what they
protect.

## PII handling

| Surface | Protection |
|---------|------------|
| Contact list / detail | Full PII to anyone who can see the row (that's the job of CRM) — tiered by `crm.view_all` |
| `?export=` | Requires exact-match `crm.export`; `mobile`/`email` run through `maskPhone`/`maskEmail` unless the export grant exempts — the file never carries more PII than the grant allows |
| Portal | Read-only, scoped to own `customer_id` — a contact sees only their own invoices/ledger |
| Campaign logs | `recipient` is anonymizable — `[anonymized]` after retention while status/timestamps survive as delivery evidence |

## Marketing consent (CAN-SPAM/GDPR shape)

- `marketing_opt_in` — explicit opt-in flag, set at capture.
- `unsubscribed_at` — opt-out timestamp; `marketable()` =
  `opt_in = true AND unsubscribed_at IS NULL` — the only audience
  campaigns can materialize.
- `unsubscribe_token` — auto-generated unique bearer token per contact;
  powers the public `/crm/unsubscribe/{token}` flow (GET-confirms /
  POST-acts, prefetch-safe). Campaign mail carries the link in the body +
  `List-Unsubscribe` header.
- Per-contact daily cap (3/day) + `marketable()` re-check at dispatch —
  opt-out between materialization and send is honored at send time.

## Credentials

| Secret | Protection |
|--------|------------|
| `crm_contact_logins.password` | Hashed (`hidden` cast) — never in any API response |
| Generated passwords | `Str::password(14)` — returned **once** in `generated_password`, never stored plaintext |
| `email_gateway_config` / `sms_gateway_config` secrets | `Crypt::encryptString` at rest; stripped from `show`; `[secret]` in audits; decrypted only at delivery |
| Gateway URLs | SSRF guard — https for public IPs, metadata IPs blocked, LAN exceptions for on-prem appliances |
| Proposal attachments | Private `local` disk, prefix-locked paths, company-referenced downloads, `public` fallback only for legacy rows |

## Portal lockout & session invalidation

- IP+username request throttle (~5/min).
- ~10 cumulative failures on a known account → `locked_until` +15 min.
- Signed-in portal data endpoints: `crm-portal` 60/min per contact, plus
  `crm-portal-pdf` 10/min on invoice PDFs. Public unsubscribe: 30/min GET,
  10/min POST per IP.
- `password_changed_at` stamping — staff password resets invalidate every
  live portal session on the next request.
- `is_active` — kill-switch honored per-request by `CrmPortalAuth`.
- `session->regenerate()` on login; all auth events audited.

## Retention — `crm:anonymize-contacts` (daily 02:30)

`ContactAnonymizationService` applies `crm_settings.contact_retention_days`
(`null` = never; floor 30 days) to contacts that are:

- **inactive** for longer than the window, AND
- **non-converted** — no `customer_id`/`supplier_id` (converted contacts
  are financial records and are structurally excluded).

For each eligible contact, inside one transaction:

1. Strip PII — name/email/phone/address/custom fields scrubbed.
2. `anonymized_at` stamped; `pii_hash` = SHA-256 fingerprint of the
   original identity — future dedup can recognize "we've seen this person"
   without keeping who it was.
3. `portalLogin` deactivated — retention kills the credential.
4. Campaign-log `recipient` values rewritten to `[anonymized]` — delivery
   evidence (status, timestamps) survives.
5. `AuditLog` row inside the same transaction — the anonymization itself
   is non-repudiable.

Follow-ups, proposals, campaign memberships, and sales links all survive —
anonymization removes *who*, never *what happened*.

## Audit coverage

| Mutations audited (`AuditLog`) | Module tag |
|-------------------------------|------------|
| Contact create/update/assign/convert/delete(+reason) | `crm_contacts`, `crm_conversions` |
| Follow-up create/update/status/delete | `crm_followups` |
| Proposal create/update/status/send/delete | `crm_proposals` |
| Campaign create/update/launch/cancel/delete | `crm_campaigns` |
| Portal-login create/update/delete | `crm_portal` |
| Portal auth: login/fail/lockout | `crm_portal` |
| Settings update (secrets → `[secret]`) | `crm_settings` |
| Source/stage/category create/update/delete | `crm_settings`-family |
| Contact anonymization | `crm_contacts` |
| Export (`data_export`) | `crm_contacts`/`crm_proposals`/`crm_followups`/`crm_campaigns` |

**The one gap:** `ProposalTemplateController` — template CRUD writes no
audit rows (C6). Everything else in the module is transaction-scoped-audit
compliant (#22 convention — audit inside the write transaction, fail
closed).

## Findings & gaps

| ID | Severity | Finding |
|----|----------|---------|
| C6 | info | `ProposalTemplateController` is the module's only unaudited mutation surface (see proposals.md C6). |
| C7 | info | `withoutGlobalScopes` token lookup in `UnsubscribeController` is correct (no session company exists on a public hit) — it's bounded by the 20–64-char token shape + the unique-token column. The portal's `web`-session sharing with staff is documented in client-portal.md. |

## Source map

- `Modules/Crm/Services/ContactAnonymizationService.php`
- `Modules/Crm/Http/Controllers/SettingsController.php` (secrets/SSRF),
  `ContactLoginController.php` (lockout/stamping),
  `PortalAuthController.php` (throttle), `UnsubscribeController.php`
- `Modules/Crm/Http/Middleware/CrmPortalAuth.php`
- `Modules/Crm/Support/ProposalAttachment.php`
- `Modules/Crm/Models/CrmContact.php` (`marketable`, token boot),
  `CrmContactLogin.php` (`hidden` cast)
- Migrations: `..._crm_security_hardening_c1_c5`, `..._crm_retention_c19`
- `config/security.php` `exact_match_permissions` — `crm.export`,
  `crm.portal.manage`, `crm.contacts.delete`
