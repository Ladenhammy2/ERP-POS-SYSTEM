# CRM — Client Portal

A self-service surface where **CRM contacts** (not system users) sign in to
see their invoices, ledger, follow-ups and profile — its own auth guard,
its own React app, its own session rules, and a staff-side credential
manager under `crm.portal.manage`.
`/crm/portal` (`portal.jsx` + `crm::portal`, `PortalAuthController`,
`PortalController`, `CrmPortalAuth`, `ContactLoginController`).

## Why a separate guard

Portal users are rows in `crm_leads_and_customers`, not `users` — the normal
`auth` middleware can't authenticate them. `crm.portal` is a dedicated
session guard; `crm_contact_logins` holds the credential.

## Table — `crm_contact_logins`

| Column | Purpose |
|--------|---------|
| `contact_id` | 1:1 → `crm_leads_and_customers` (unique) — **no `company_id`**; scopes through the contact |
| `username` | Unique across the table |
| `password` | Hashed (`hidden` cast — never serialized) |
| `is_active` | Kill-switch without deleting the credential |
| `last_login_at` | Audit surface |
| `failed_attempts`, `locked_until` | Cumulative lockout |
| `password_changed_at` | Session-invalidation stamp |

## Staff-side credential admin (`crm/api/contact-logins*`)

Gated on **`crm.portal.manage`** — exact-match (`crm.manage` can't imply;
it's a credential-minting primitive).

| Method & path | Behavior |
|---------------|----------|
| `GET contact-logins` | List + contact summary; visibility tier applies (no `crm.view_all` → only logins for assigned/created contacts) |
| `POST contact-logins` | `{contact_id, username, password?, is_active?}` — `contact_id` unique + must be inside the actor's **branch scope** (`CrmContact::whereKey` — company-scoped `exists` alone would let a branch user mint logins for contacts they can't see). Blank password → `Str::password(14)` returned once as `generated_password` |
| `PUT contact-logins/{id}` | username / password / `generate_password` / `is_active`. Any password change stamps `password_changed_at`, **clears `failed_attempts` + `locked_until`**, and kills live sessions |
| `DELETE contact-logins/{id}` | Remove the credential |

`authorizeCompany` = company match **and** scoped-contact existence → 404
otherwise (IDOR-closed). All mutations audit (`crm_portal` module tag)
inside the transaction. UI is the **Portal Access** section of the contact
detail drawer on the Contacts page.

## Portal auth (`crm/api/portal/*`, `web` middleware)

| Method & path | Guard | Behavior |
|---------------|-------|----------|
| `POST portal/login` | — | `{username, password}` — rate-limited (below) |
| `POST portal/logout` | `crm.portal` | Ends the portal session |
| `GET portal/me` | `crm.portal` | `{contact, login}` for the session |
| `GET portal/profile` | `crm.portal` | Contact profile fields |
| `GET portal/invoices` | `crm.portal` | **Completed** sales for the contact's `customer_id` |
| `GET portal/invoices/{id}` | `crm.portal` | One invoice — own-customer only |
| `GET portal/invoices/{id}/pdf` | `crm.portal` | The `sales.pdf` invoice render |
| `GET portal/ledger` | `crm.portal` | Ledger for the linked customer |
| `GET portal/followups` | `crm.portal` | Scheduled/overdue follow-ups for the contact |

`PortalAuthController::login` throttles on **IP + normalized username**:

- Request-limiter trips after ~5 attempts/minute.
- **Cumulative lockout:** ~10 consecutive failures on a *known* account →
  `locked_until = now + 15 min` — the per-minute throttle alone allows
  thousands of tries/day; the cumulative counter closes that.
- Success resets `failed_attempts`, stamps `last_login_at`, audits the
  login; failures and lockouts audit too.
- On success: `session->regenerate()` (fixation-safe) +
  `crm_contact_id` + the credential's `password_changed_at` in session.

### Data-endpoint rate limits

Portal contacts aren't `Auth` users, so the core per-user API ceiling
(`ApiRateLimit`) never sees them. The `crm.portal` group therefore carries
its own named limiters, registered by `CrmServiceProvider`:

| Limiter | Applies to | Limit | Keyed by |
|---|---|---|---|
| `crm-portal` | every `crm.portal` route (logout, me, profile, invoices, invoice, PDF, ledger, followups) | 60/min | session `crm_contact_id` (IP fallback) |
| `crm-portal-pdf` | `invoices/{id}/pdf` only, on top of the above | 10/min | same |

Keying on the contact, not the IP, means one customer office behind a
single NAT address doesn't share a budget. The PDF limiter exists because
DomPDF rendering is the most expensive request class in the app. Over
budget → JSON `429` with `retry_after`.

## `CrmPortalAuth` middleware — the session rules

Every `crm.portal` route checks, per request:

1. `session('crm_contact_id')` present — else 401.
2. The `CrmContactLogin` is `is_active` — disabling a credential kills its
   session on the next hit.
3. `password_changed_at` hasn't moved since login — a staff password reset
   **instantly invalidates** every live portal session for that contact.
4. Data access always re-derives the contact → `customer_id` → company
   chain; nothing is trusted from the session beyond identity.

## Portal surface (`portal.jsx`)

Standalone React app served by `crm::portal` (own `@vite` entry —
`Modules/Crm/Resources/assets/js/portal.jsx`, built only when the folder
exists via `existsSync`):

- **Login** — username/password → `portal/login`; CSRF from the blade
  meta tag.
- **Invoices** — paginated completed-sales list; row → detail; **PDF**
  link hits `portal/invoices/{id}/pdf` in a new tab.
- **Ledger** — the customer's running account view.
- **Follow-ups** — scheduled/overdue items (e.g. agreed callbacks).
- **Profile** — contact fields; read-only.
- **Logout** — `portal/logout`.

Currency/date formatting uses the company's configured values (the
portal reads the same company settings — `useCompanySettings`-equivalent
formatting on the invoice/ledger amounts).

## Scope guarantees

- Invoices/ledger are scoped to the contact's **`customer_id` — only
  completed sales** (drafts never leak), only that customer, only that
  company. A contact with no linked `customer_id` sees an empty ledger.
- No write surface at all — the portal is strictly read + logout.
- Session is a plain `web` session — the same cookie jar as staff, keyed
  by `crm_contact_id`. A staff session without `crm_contact_id` fails
  `crm.portal` (401) — the surfaces can't cross-authenticate.
- `unsubscribed_at`/anonymization don't block login — the portal is a
  billing surface, not marketing. Anonymization **deactivates** the login
  row itself (retention kills the credential, not the session).

## Findings & gaps

| ID | Severity | Finding |
|----|----------|---------|
| C7 | info | Portal logins share the staff session store/cookie — correct by design (`crm.portal` keys on `crm_contact_id`), but it means a staff member using the same browser is one session namespace away from a portal session; the password-stamp check is the safety net. |

C3 is resolved — the Portal Login row action now renders only for
`canExact('crm.portal.manage')` holders. See
[findings-tracker.md](findings-tracker.md).

## Source map

- `Modules/Crm/Http/Controllers/PortalAuthController.php`,
  `PortalController.php`, `ContactLoginController.php`
- `Modules/Crm/Http/Middleware/CrmPortalAuth.php`
- `Modules/Crm/Models/CrmContactLogin.php`
- `Modules/Crm/Resources/views/portal.blade.php`,
  `Resources/assets/js/portal.jsx`
- Migration: `..._create_crm_contact_logins_table`,
  `..._crm_security_hardening_c1_c5`
