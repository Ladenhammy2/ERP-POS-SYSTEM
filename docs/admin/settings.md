# Settings

> The session company's own profile and preferences — three tabs that all
> read `api/company/current` and write back through `PUT api/companies/{id}`
> (the same endpoint the Companies page uses). What changes here lands
> system-wide: pagination, currency display, timezone/date format, receipt
> printing, invoice branding, profit-margin defaults, the POS idle lock,
> and the outbound mail/SMS gateways.

**Status:** draft
**Navigation:** Sidebar → Account → Settings (`adminNavigation.js:150`, `permission: ['settings.view','companies.view','companies.edit','companies.manage']` — any-of). Two keys render the page: `settings` (always opens the **Company Details** tab — `settingsInitialTab` is dead state, never set) and `settings.general` (opens **General Settings**; no nav item points at it — legacy/deep-link key).
**Frontend:**
- `resources/js/modules/settings/pages/SettingsTabbedPage.jsx` — tab shell (client-side tabs, no per-tab permission gate)
- `resources/js/modules/settings/pages/SettingsPage.jsx` — Company Details tab → `CompanyForm` (shared with the Companies page)
- `resources/js/modules/settings/pages/GeneralSettingsPage.jsx` — Defaults + Receipt Printing
- `resources/js/modules/settings/pages/GatewaysSettingsPage.jsx` — Email + SMS gateway config
- `resources/js/components/shared/CompanySettingsProvider.jsx` — `useCompanySettings()` context, the read-side fan-out every page consumes

**Backend:** `app/Http/Controllers/CompanyController.php` (`current`, `update`, `rules`, `hideGatewaySecrets`, `redactGatewaySecrets`, `unlinkBranding`) · `app/Models/Company.php`
**Endpoints:**
`GET api/company/current` (read — feeds all three tabs and `useCompanySettings`) ·
`PUT api/companies/{id}` (the write path for all three tabs) ·
`POST api/companies/{id}` (the multipart-update route — see **S1**)

**Permissions** (`CheckPermission` map):
- Sidebar item: any of `settings.view`/`companies.view`/`companies.edit`/`companies.manage`
- `GET api/company/current` → `null` (open — session-scoped read, secrets stripped)
- `PUT api/companies/{id}` → `companies.edit` (member must also hold the
  company in `accessibleCompanies()`)
- `POST api/companies/{id}` → `companies.create` — **platform-reserved**;
  the Company Details tab spoofs `_method=PUT` so its multipart submit
  dispatches to `companies.edit` (the `EmployeeEditPage` convention)

**View-only mode:** `SettingsTabbedPage` computes `canWrite` =
`is_superadmin` or `companies.edit`/`manage`. Holders of only the view
codes get all three tabs with every control disabled (`fieldset`) and the
submit rows hidden, plus a "view-only — saving requires `companies.edit`"
banner — no doomed affordances.

**Scope:** strictly the session company — `api/company/current` resolves
`session('current_company_id')`, falling back to the actor's first
accessible company (and writing it back into session). Cross-tenant edits
are blocked server-side (`accessibleCompanies()` membership check → 403).

---

## Purpose & Scope

**Purpose.** One place to maintain everything on the `companies` row that
isn't a module object — the tenant profile (name, legal name, contacts,
tax/registration ids, logo, letterhead), the display system (currency,
symbol position, precision, timezone, date format, pagination), the print
system (invoice header colour, receipt mode/width/copies/toggles), sales
defaults (retail/wholesale profit %), POS session policy (idle lock), and
outbound gateways (email from-overrides, SMS endpoint/key).

**Out of scope:** which companies exist (Companies page), branch-level
data (Branches page), and user-scoped preferences — there are none; every
setting here is company-wide.

---

## The Page

`SettingsTabbedPage` renders a header plus three client-side tabs. Tabs
aren't gated individually — a single `canWrite` flag (`companies.edit`/
`manage`/superadmin) decides whether each tab renders editable controls +
submit buttons or a disabled view-only surface (S2 fix). Write
authorization also lives server-side on `api/companies/{id}`.

### Tab 1 — Company Details (`SettingsPage`)

Loads `api/company/current`, renders the shared `CompanyForm` (identical
field surface to Companies → Edit):

| Section | Fields |
|---|---|
| Basic Information | `name`*, `legal_name`, `description`, `email`, `phone`, `website`, `is_active` (checkbox, disabled unless `user.is_superadmin`) |
| Address | `address`, `city`, `state`, `postal_code`, `country` |
| Tax & Registration | `tax_number`, `registration_number` |
| Preferences | `default_currency_code` (AsyncSelect → `api/currencies/search`, `valueKey='code'`), `timezone` (searchable grouped select w/ live UTC offset), `date_format` (8 PHP formats), `currency_symbol_position` (before/after), `default_retail_profit_percent`, `default_wholesale_profit_percent` (0–100, product defaults), `fiscal_year_start` (DateChooser), `logo`, `letterhead` (file inputs w/ preview — jpg/png/gif/svg ≤2MB) |

**Submit:** `CompanyForm` always builds `FormData`; `SettingsPage`
appends `_method=PUT` before the multipart `POST api/companies/{id}` so
the request dispatches to `companies.edit` (raw POST would map to
reserved `companies.create` and 403 — the CO8 fix shape). `user` is
passed through so the `is_active` checkbox enables for superadmins.
`readOnly` holders get the fieldset-disabled form with no submit row.
Cancel is `window.location.reload()`.

### Tab 2 — General Settings (`GeneralSettingsPage`)

Reads through `useCompanySettings()` (the provider's derived values, not
the raw row), submits `PUT api/companies/{id}` JSON with `name` included
(the update rule requires it). Sections:

| Section | Field | Server rule | Effect |
|---|---|---|---|
| Defaults | `default_pagination` | `integer 1–500` | `DataTable`/`useServerTable` page-size default everywhere |
| Defaults | `pos_idle_lock_minutes` | `integer 1–480` | POS terminal auto-locks after N idle minutes → cashier password |
| Defaults | `default_currency_precision` | `integer 0–6` | Decimals used by `useCurrencyFormatter`/`DataTable` currency cells |
| Defaults | `currency_symbol_position` | `in:before,after` | Where the currency code/symbol sits relative to amounts |
| Defaults | `invoice_header_color` | `regex:^#[0-9A-Fa-f]{6}$` | Invoice table header colour in printed/PDF invoices |
| Receipt Printing | `receipt_settings.mode` | `in:a4,thermal` | `a4` = standard invoice; `thermal` = roll receipt (POS terminal, sales list, sale detail — A4 stays available as secondary) |
| Receipt Printing | `receipt_settings.paper_width` | `in:58,80` | Thermal roll width, mm (disabled unless thermal) |
| Receipt Printing | `receipt_settings.copies` | `integer 1–3` | Copies per print (thermal only) |
| Receipt Printing | `receipt_settings.header_note` | `string ≤255` | Line under company details (thermal only) |
| Receipt Printing | `receipt_settings.footer_text` | `string ≤500` | Receipt footer (thermal only) |
| Receipt Printing | `auto_print` | `boolean` | Print automatically after sale — the **one receipt toggle that also applies in a4 mode** (not disabled by mode≠thermal) |
| Receipt Printing | `show_logo`/`show_customer`/`show_cashier`/`show_tax_breakdown`/`show_due_balance`/`show_barcode` | `boolean` | Thermal receipt element toggles (disabled unless thermal) |

Save → toast + `refresh()` on the provider so consumers re-resolve.

### Tab 3 — Gateways (`GatewaysSettingsPage`)

Reads the two JSON columns off the provider's `company` and PUTs them
back. **Secrets are write-mostly**: the API never returns them
(`hideGatewaySecrets`), so blank fields are dropped from the payload
client-side (`password`/`api_key`/`api_secret`/`token` keys with empty
values are deleted before submit) and the server merges preserved values
for any secret key absent from the payload. Audit snapshots redact them
(`redactGatewaySecrets`).

| Panel | Fields | Rule | Consumer |
|---|---|---|---|
| Email Gateway | `from_address` (email), `from_name`, `reply_to` (email) | `email_gateway_config.*` | From-overrides on outgoing mail — SMTP transport itself is `.env`/`config/mail.php`, not per-company |
| SMS Gateway | `endpoint` (url ≤255), `api_key` (blank=keep), `sender_id` (≤50) | `sms_gateway_config.*` | Generic HTTP dispatcher — POSTs `{to, message}` JSON to `endpoint` |

Secret keys beyond the validated set (`password`, `api_secret`, `token`)
have no rules and no UI — they can only exist as preserved values
(preserved-only by design; CO6 documents the same on the create side).

---

## Validation & errors

All settings writes run `CompanyController::rules($company)` (shared with
the Companies page update): `name` is `required` (the two JSON tabs send
`name: company.name` to satisfy it); `default_currency_code` runs
`TenantRule::currencyCode()` (exists + active; unchanged value
grandfathered); `is_active` is stripped from non-superadmin payloads
servlet-side even if posted. 422s surface as toast + field errors
(CompanyForm) or toast-only (General/Gateways). A `POST` misroute hits
`companies.create` → 403, never a validation error (S1).

## Authorization walls

| Wall | Where | Effect |
|---|---|---|
| Nav item | `adminNavigation.js:150` | any of `settings.view`/`companies.view`/`edit`/`manage`; `canWrite` (`companies.edit`/`manage`/superadmin) decides editable vs view-only inside |
| Read | `GET api/company/current` | permission `null`; session company + accessible-company fallback; `hideGatewaySecrets` strips gateway secrets |
| Write | `PUT api/companies/{id}` | `companies.edit` + `accessibleCompanies()` membership (403 otherwise); `is_active` superadmin-only; multipart `POST` twin maps to reserved `companies.create` |

## Side effects & audit

`CompanyController::update` wraps the write + `updated` audit in one
`DB::transaction` (`module: 'settings'`, `subject_type: 'Company'`, old +
new snapshots with **gateway secrets redacted** before persisting).
Replaced logo/letterhead files are unlinked after commit
(`unlinkBranding` — `public/logos|letterheads/` only).

Every save is company-wide and immediate:

| Change here | Lands where |
|---|---|
| `default_currency_code` / precision / symbol position | `useCurrencyFormatter` + `DataTable` money cells across every page (after provider `refresh`) |
| `default_pagination` | every `useServerTable`/`DataTable` page size |
| `timezone` / `date_format` / `time_format` | `useCompanySettings` formatters → all date display |
| `receipt_settings` | POS terminal print, sales-list print, sale-detail print |
| `invoice_header_color`, `logo`, `letterhead` | invoice/PDF rendering + favicon & `document.title` (`CompanySettingsProvider` side effect) |
| `pos_idle_lock_minutes` | POS terminal idle-lock timer |
| `default_retail/wholesale_profit_percent` | product-create defaults |
| `email_gateway_config` / `sms_gateway_config` | outbound mail from-overrides / SMS dispatcher |

## Findings & gaps

| # | Severity | Finding |
|---|---|---|
| S3 | info | Quirks: `settings.general` is a dead nav key (no item targets it; `settingsInitialTab` state is never set — `settings` always lands on Company Details). Cancel on all three tabs is `window.location.reload()` — a full reload, not form reset. The Company Details form and Companies → Edit are literally the same component, so companies.md's field/validation table applies verbatim. Receipt `paper_width`/`copies`/`header_note`/`footer_text`/`show_*` are thermal-only client-side but accept values server-side regardless of `mode` |

**Resolved** (details + verification in `findings-tracker.md`): **S1**
Company Details submits multipart `POST` + `_method=PUT` → dispatches to
`companies.edit` — members can save again; `user` is threaded so
`is_active` enables for superadmins. **S2** nav accepts
`settings.view`/`companies.view`/`edit`/`manage`; `canWrite` gates the
three tabs — view-only holders get disabled controls, hidden submit rows,
and a banner instead of doomed forms. Covered by the existing
`CompanyManagementTest` `_method`-dispatch test + build.
