# Companies

> The tenant registry — every `company_id` in the system points here.
> A company is the SaaS billing entity, the boundary of the
> `BelongsToCompany` global scopes, and the carrier of the
> system-wide defaults every page renders through (currency, timezone,
> date format, pagination, receipt printing, invoice color, profit
> margins, email/SMS gateways, logo/letterhead). This page creates,
> edits and **deletes whole tenants**.

**Status:** draft
**Navigation:** Sidebar → Account → Companies (`adminNavigation.js:151`, `permission: 'companies.manage'`)
**Frontend:**
- `resources/js/modules/company/pages/CompanyPage.jsx` — list page
- `resources/js/modules/company/pages/CompanyFormPage.jsx` — full-page add/edit wrapper (`FormContainer`)
- `resources/js/modules/company/components/CompanyForm.jsx` — the form (multipart: logo + letterhead uploads)

**Backend:** `app/Http/Controllers/CompanyController.php` · `app/Models/Company.php`
**Endpoints** (hand-registered, `routes/web.php:115-116,180-185`):
`GET api/companies` · `GET api/companies/search` · `GET api/company/current` ·
`POST api/company/switch/{id}` · `POST api/companies` ·
`PUT|POST api/companies/{id}` · `DELETE api/companies/{id}`
**Permissions** (`CheckPermission` map — `@companies` expands per HTTP method):
- Sidebar item: `companies.manage` (raw `includes` — no `.manage` expansion)
- `GET api/companies` → `companies.view`
- `POST api/companies` → `companies.create` — **platform-reserved** ⇒ superadmin-only in practice
- `PUT|POST api/companies/{id}` → `companies.edit`
- `DELETE api/companies/{id}` → `companies.delete` — **platform-reserved** ⇒ superadmin-only in practice
- `api/companies/search`, `api/company/current`, `api/company/switch/{x}` → `null` (open, actor-scoped in-controller)

Seeded codes are `companies.view` + `companies.manage` only
(`PermissionSeeder`) — `create`/`edit`/`delete` exist purely as derived
requirements. `companies.manage` implies `view`+`edit` but **never**
`create`/`delete` (those are `security.platform_permissions` — the
`.manage` expansion skips reserved codes, the `isAdmin()` bypass skips
them, `permissions.assign` refuses them). Only `isSuperadmin()`
satisfies them — tenant admins *cannot* create or delete businesses
even when holding `companies.manage`.
**Scope:** **global row** — `companies` is the tenant itself; it has no
`company_id` and no `BelongsToCompany`. What varies by actor is which
*rows* they may see (`accessibleCompanies()`) and which verbs they may
call. Writes to one company's settings affect every page inside that
tenant only.

---

## Purpose & Scope

**Purpose.** Maintain the tenant list and each tenant's profile +
system defaults. Three surfaces actually write the same row:

| Surface | Fields it edits |
|---|---|
| **This page** (`CompanyForm`) | name, legal_name, description, email, phone, website, `is_active`, address block, tax/registration numbers, `default_currency_code`, timezone, `date_format`, `currency_symbol_position`, retail/wholesale default margins, `fiscal_year_start`, logo, letterhead |
| **Settings → General** (`GeneralSettingsPage`) | `default_pagination`, `pos_idle_lock_minutes`, `default_currency_precision`, `currency_symbol_position`, `invoice_header_color`, `receipt_settings` (mode/paper/copies/header/footer/flags) |
| **Settings → Gateways** (`GatewaysSettingsPage`) | `email_gateway_config` (from_address/from_name/reply_to + secrets), `sms_gateway_config` (endpoint/api_key/sender_id) |

All three PUT the same `api/companies/{id}` — the write wall for every
one of them is `companies.edit` (a `settings.view`-only role sees the
Settings tabs but its saves 403).

**The row is also the context root:** `session('current_company_id')`
points at one of these companies and drives `BelongsToCompany` global
scopes on every request — the sidebar switcher, `api/company/switch`,
and `EnforceUserScope` are the machinery around it (see *Session
context* below).

**Consumers of the row:**

| Consumer | Field | How it uses the company |
|---|---|---|
| `CompanySettingsProvider` | all settings | `GET api/company/current` → `defaultPagination`, `defaultCurrencyPrecision`, `currencySymbolPosition`, `receiptSettings`, `currencySymbol` (`company.currency.symbol` — belongsTo by `default_currency_code → code`), `dateFormat`, `timezone`, margins → `useServerTable` page sizes, `useCurrencyFormatter`, date/timezone renders on **every page**; also sets favicon + `document.title` |
| `company_user` | membership | `User::accessibleCompanies()` / `hasCompanyAccess()` / `EnforceUserScope` — the tenant boundary |
| Every `company_id` FK (~100+ tables) | cascade | `branches`, `employees`, `departments`, `payslips`, sales/purchases/stock/payments/expenses/registers, `audit_logs`, `company_user`… all `cascadeOnDelete` |
| Sidebar + `FilterDropdown` | name | `user.companies` payload (`api/user`) feeds the switcher; `api/companies/search` feeds the `CompanyContextSelect` at the head of every filter strip + the `RoleForm` owner picker + `UserFormPage` access tree |
| `Modules::enabled()` seeders | id | `create` runs `{Module}Seeder::seedForCompany($id)` for each enabled module (chart of accounts, etc.) |

**Out of scope:** branch management (own page), user/branch grants
(Users page), and subscription/billing state (Superadmin module — the
`superadmin.gating` binding).

---

## Data Model

`companies` — global table. Fillable + casts (`Company` model):

| Field | Type | Edited on | Notes |
|---|---|---|---|
| `name` | string | Company form | required; **not unique** — duplicate tenant names allowed |
| `legal_name`, `email`, `phone`, `website`, `description` | string | Company form | optional |
| `address`, `city`, `state`, `postal_code`, `country` | string | Company form | optional |
| `tax_number`, `registration_number` | string | Company form | optional |
| `default_currency_code` | string(3) | Company form (AsyncSelect `api/currencies/search`, `valueKey=code`) | **string reference to `currencies.code`** (no FK) — `company.currency` relation resolves it; validated `exists`+`is_active` via `TenantRule::currencyCode` with the row's own code grandfathered |
| `timezone` | string | Company form (searchable list box) | max:100 — free string, no `in:` validation |
| `date_format` | string | Company form (select) | consumed by `CompanySettingsProvider → dateFormat` |
| `default_pagination` | int 1-500 | Settings → General | `useServerTable` page-size default |
| `pos_idle_lock_minutes` | int 1-480 | Settings → General | POS idle lock |
| `default_currency_precision` | int 0-6 | Settings → General | `useCurrencyFormatter` decimals |
| `currency_symbol_position` | `before\|after` | both surfaces | formatter placement |
| `invoice_header_color` | `#RRGGBB` regex | Settings → General | invoice theming |
| `receipt_settings` | JSON | Settings → General | mode `a4/thermal`, paper 58/80, copies 1-3, show_* flags, header_note, footer_text |
| `default_retail_profit_percent`, `default_wholesale_profit_percent` | decimal(4), 0-100 | Company form | pricing defaults |
| `fiscal_year_start` | date | Company form (`DateChooser`) | `date:Y-m-d` cast |
| `logo_path`, `letterhead_path` | string | Company form | files land in `public/logos`/`public/letterheads`; accessor normalizes legacy/URL values to `//host/path` |
| `email_gateway_config`, `sms_gateway_config` | JSON (array cast) | Settings → Gateways | **secret-bearing** — `password`/`api_key`/`api_secret`/`token` stripped from every read (`hideGatewaySecrets`) and from audit snapshots (`redactGatewaySecrets`) |
| `is_active` | bool, default true | Company form | **functional** — `false` suspends the tenant for members (`accessibleCompanies`, `EnforceUserScope`, pickers); superadmin-only write |
| `created_at`/`updated_at` | timestamps | | |

**Model.** `App\Models\Company` — `users()` (`company_user` pivot,
cascade both ways), `currency()` `belongsTo` on the code string. No
`BelongsToCompany` (it *is* the tenant), no soft deletes — `destroy()`
is a hard delete that cascades through every `company_id` in the
schema (CO1).

---

## The Page

`CompanyPage` loads `GET api/companies` once (non-paginated — all
accessible rows at once) and renders them through a client-side
`DataTable` (`data` prop). `Dashboard` passes `user` + `onAdd`/`onEdit`
navigation callbacks (`Dashboard.jsx:1435`).

### Table

Columns: **Name** · **Email** · **Phone** · **Country** · **Status**
(green `Active` / grey `Suspended` pill) · row actions.

| Action | Gate | Behavior |
|---|---|---|
| **Add Company** | `user.is_superadmin` | `activeKey → companies.add` → `CompanyFormPage`; deep-links bounce back for non-superadmins |
| **Edit** (pencil) | `companies.edit` or `companies.manage` (or superadmin) | `activeKey → companies.edit` with the row — server re-checks membership/`companies.edit`. A `companies.view`-only holder reaches the list but sees no Edit affordance |
| **Delete** (trash) | `user.is_superadmin` | **typed-confirm dialog** — must type the company name; lists what dies (`references` counts); on the session-company row the entry renders disabled as *"Current company"* (server 422s it too) |

`canManage = user.is_superadmin` — the affordance keys on the real
rule: `companies.create`/`companies.delete` are platform-reserved, so
only the platform owner can ever succeed, module or not.

The delete dialog is bespoke (the shared `DeleteConfirmation` has no
typed-confirm): it names the six reference counts the `index` response
ships (`users`, `branches`, `employees`, `sales`, `purchase_orders`,
`payslips`) and requires an exact name match before Delete enables —
this is a whole-tenant wipe, not a row delete.

### Form

`CompanyFormPage` → `FormContainer` (full page, Back → list) →
`CompanyForm`. Submit is `POST` with `Content-Type: multipart/form-data`
(the dual `POST api/companies/{id}` route exists precisely so file
uploads don't need `PUT` spoofing). On a successful edit it calls the
`CompanySettingsProvider.refresh()` so currency/date-format changes
re-render pages immediately.

Sections: **Basic Information** (name*, legal_name, description, email,
phone, website, `is_active` checkbox — **disabled for non-superadmins**
with a "platform owner only" hint, matching the server-side strip) ·
**Address** (address, city,
state, postal_code, country) · **Tax & Registration** · **Preferences**
(default currency AsyncSelect, timezone listbox, date format, symbol
position, retail/wholesale margins, fiscal year start, logo file-input
with preview, letterhead file-input with preview).

Prefill is per-field `company.x || ''` — absent settings stay blank;
the *Settings tabs'* fields are never sent from here, so the server's
`nullable` rules leave them untouched (the `logo`/`letterhead` keys are
the file inputs; `logo_path`/`letterhead_path` strings are unset from
the validated payload).

---

## Endpoints

| Method & path | Permission | Behavior | Audit |
|---|---|---|---|
| `GET api/companies` | `companies.view` | Superadmin: **every tenant** `orderBy(name)`; else `accessibleCompanies()` — **active companies only for members**. Non-paginated `{data:[]}`; gateway secrets stripped per row; each row decorated with `references` (per-table cascade counts) + `is_current` (session company) for the delete affordance | — |
| `GET api/companies/search` | `null` | Actor's accessible companies + their `employee`'s company; `?search=` name-like; `?limit=` ≤100; also returns `current_id` (session) + `can_switch` (superadmin, or `isAdmin` with >1 accessible — mirrors the switch endpoint's admin gate). Secrets stripped. The sidebar/filter-picker feed — deliberately open (picker convention) | — |
| `GET api/company/current` | `null` | Session company `with('currency')`; **self-heals** — when the session is empty it auto-selects the first accessible company and persists it; secrets stripped; `CompanySettingsProvider` polls nothing — it fetches once + on `refresh()` | — |
| `POST api/company/switch/{id}` | `null` | 404 unknown; **403 non-admins** — `isAdmin()`/superadmin only (matches the UI's `is_admin` gates, enforced server-side since CO7); admins must also have the target in `accessibleCompanies()` (403 otherwise). Sets `session.current_company_id`, **forgets `current_branch_id`** (belonged to the old tenant), audits *"Switched to company …"* into the **target** company's log | `updated` |
| `POST api/companies` | `companies.create` (reserved) | Explicit `isSuperadmin` check (defense-in-depth on the reserved code — the old module-conditional member path was unreachable). Validates `rules()`, uploads logo/letterhead to `public/`, then **one `DB::transaction`**: creates, runs `seedForCompany` per enabled module, **auto-attaches the creator** via `company_user`, writes the `created` audit into the *new* company's stream — atomic tenant provisioning. Response `data` is gateway-secret sanitized | `created` |
| `PUT api/companies/{id}` | `companies.edit` | Non-superadmin must have the target in `accessibleCompanies()` (403) — suspended companies are excluded from that list, so members can't edit them. `rules($company)` — currency grandfathered; **`is_active` is stripped from non-superadmin payloads** (suspension is a platform lever); secrets merge: blank/absent secret keys keep stored values; update + `updated` audit (redacted snapshots) inside one `DB::transaction`; a replaced logo/letterhead's old file is unlinked after commit | `updated` |
| `POST api/companies/{id}` | `companies.create` (reserved!) | **Multipart gotcha:** a raw POST maps `POST→.create` — superadmin-only, so member file-upload edits 403'd here until CO8. The form now appends `_method=PUT` (spoof → dispatches to the PUT route → `companies.edit`) | — |
| `DELETE api/companies/{id}` | `companies.delete` (reserved) | Explicit `isSuperadmin` check → 403; **session-company guard** → 422 *"Switch to another company before deleting this one."* (the audit lands in the session company's stream — it must survive). Then `DB::transaction`: `$company->delete()` → **every `company_id` FK cascades** — except `audit_logs`/`document_audit_logs`, now `nullOnDelete` so the trail detaches (`company_id → NULL`) instead of dying; the `deleted` audit writes inside the same transaction with `company_id` = session company (or NULL) | `deleted` |

`POST api/companies/{id}` is registered alongside `PUT` for multipart
uploads, but the route map resolves it to `companies.create` (POST →
`.create`) — reserved → **member file-upload edits 403'd** (CO8). The
form appends `_method=PUT`, so real edits dispatch to the PUT route and
its `companies.edit` requirement; the raw POST route remains a
superadmin-only path.

## Session context (the machinery this row drives)

- `session('current_company_id')` / `session('current_branch_id')` are
  read by `BelongsToCompany` global scopes on every tenant-owned model
  and by `BranchScope` for `DB::table` paths.
- **`EnforceUserScope`** (every request): normalizes `?branch_id=all`;
  auto-selects `companies()->where('is_active')->first()` (or a
  branch's company) when the session has none; **rejects** a session
  company the user can't reach (`hasCompanyAccess` false *and* no
  branch there → forget + 403); **drops suspended tenants** — a
  non-superadmin whose session company has `is_active = false` gets
  both session keys forgotten and a 403 *"This business has been
  suspended."*; drops a session branch that isn't in
  `accessibleBranchIds` or doesn't belong to the session company;
  auto-narrows single-branch restricted users
  (`current_branch_id = accessible[0]`).
- **Company switch** clears the branch session; `current()` self-heals
  a deleted/invalid session company on the next call.
- The UI restricts *switching* to `is_admin` (sidebar dropdown is
  read-only for non-admins; `App.jsx` skips its storedId sync) — but
  the **endpoint itself is member-scoped, not admin-only** (CO6).

## Validation & errors

`rules(?Company $company)` — create calls it with no grandfather:

| Field | Rule |
|---|---|
| `name` | `required\|string\|max:255` — no uniqueness |
| `email`, `website` | `nullable\|email\|max:255`, `nullable\|url\|max:255` |
| `default_currency_code` | `nullable\|string\|size:3` + `TenantRule::currencyCode` (`exists:currencies,code` + `is_active`, own code grandfathered on update) |
| `invoice_header_color` | `regex:/^#[0-9A-Fa-f]{6}$/` |
| `receipt_settings.*` | mode `in:a4,thermal` · paper `in:58,80` · copies `int 1-3` · show_* `boolean` · notes `max:255/500` |
| `logo`, `letterhead` | `image\|mimes:jpeg,png,jpg,gif,webp\|max:2048` (KB) |
| `default_currency_precision`, `default_pagination`, `pos_idle_lock_minutes` | `int` ranges `0-6` / `1-500` / `1-480` |
| `email_gateway_config.*`, `sms_gateway_config.*` | `nullable\|array` + field rules (`email`, `url`, `max`) — secret keys have no rules of their own; **blank = keep stored** |
| `is_active` | `boolean` — **stripped for non-superadmins** (a member edit can never suspend or reactivate the tenant) |

422 → field-level `errors` (toasts show `message` only); 403 → the
middleware's denied message or the membership *"You do not have access
to this company."*; unknown id → 404. `destroy`'s post-delete audit can
turn a *successful* delete into a 500 — see CO1.

## Authorization walls

| Wall | Where | Effect |
|---|---|---|
| Nav item | `adminNavigation.js:151` | `['companies.manage', 'companies.view']` (ANY) — view-only holders reach the read-only list (CO4 fix) |
| List | `GET api/companies` | `companies.view` — superadmin sees all tenants; members only `accessibleCompanies()` |
| Create | middleware reserved + controller check | `companies.create` is platform-reserved → only superadmin reaches the controller; an explicit `isSuperadmin` check backs it |
| Edit | middleware + membership | `companies.edit` + `accessibleCompanies()->contains` (or superadmin) — suspended companies fail the membership check; `is_active` writes strip for non-superadmins. Members must use `PUT` (or `_method` spoof) — `POST {id}` resolves to reserved `companies.create` |
| Delete | middleware reserved + guards | `companies.delete` platform-reserved + explicit superadmin check + session-company 422 + typed-confirm UI |
| Picker/context feeds | `null` + controller gates | `search`/`current` open + actor-scoped; `switch` additionally `isAdmin()`/superadmin-gated — secrets are stripped before any payload leaves |

## Side effects & audit

`AuditLog` rows, `module: 'settings'`, `subject_type: 'Company'`,
`subject_id = company id` (null on delete), `company_id = company->id`
— **or the session company when the company arg is null**:

- `created` — new-values snapshot; lands in the **new** company's stream
- `updated` — old + new snapshots, **gateway secrets redacted** on both sides
- `deleted` — old snapshot + `subject_name` preserved; `company_id` =
  the actor's **session company** (guaranteed a different, surviving
  tenant by the session-company guard) or NULL. Written **inside the
  same `DB::transaction`** as the delete, so a failed audit rolls the
  wipe back. The deleted tenant's own history detaches —
  `audit_logs.company_id` is `nullable + nullOnDelete` (migration
  `2026_10_13_220000`), so the rows survive with `company_id → NULL`
  instead of being cascade-erased; `document_audit_logs` got the same
  treatment
- `updated` *(switch)* — `description: "Switched to company …"`, logged
  into the **target** company

`create` and `update` write + audit pairs are `DB::transaction`-scoped
(whole tenant provisioning for create; update+audit for edit). The
`switch` audit is a **lone write** — the session mutation it records
isn't a DB row, so there's nothing to roll back alongside it; it stays
standalone by design.

Other side effects: `create` auto-attaches the creator
(`company_user`) and runs module `seedForCompany` hooks; `update`
re-uploads files (old logo/letterhead files are never unlinked — same
on `destroy`); `EnforceUserScope` auto-heals the session company on
the next request after a delete.

## Cross-page effects

| Change here | Lands where |
|---|---|
| Edit `default_currency_code`/precision/symbol-position/date_format/timezone | `CompanySettingsProvider` → `useCurrencyFormatter` + date/timezone renders on **every page** of that tenant — the global "use the company's defaults" rule |
| Edit receipt/invoice/gateway settings | POS receipts, invoices, outgoing mail/SMS |
| Edit margins | Product pricing defaults (`defaultRetailProfitPercent`/`Wholesale`) |
| Create | New tenant appears in superadmin's switcher + `api/companies/search`; creator auto-joined; module seed data minted |
| **Delete** | The whole tenant's business data cascades; its **audit trail detaches** (`company_id → NULL`, preserved but invisible to every tenant scope); member sessions lose access at the next `EnforceUserScope` pass; logo/letterhead files unlinked after commit |
| `is_active` toggle | **Suspends the tenant for members** — drops out of `accessibleCompanies` (index, `api/companies/search`, `api/user` companies, switch targets, login payloads), `EnforceUserScope` forgets+403s a planted session company, edit/update 403s for members; **superadmin unaffected** (the lever is theirs — `is_active` writes strip from member payloads); the UI labels it *"Suspended"* |

## Findings & gaps

| # | Severity | Finding |
|---|---|---|
| CO6 | info | Quirks: `index` is non-paginated (fine at tenant counts — every member's list is small; superadmin's grows linearly but stays tiny). `name` isn't unique — two tenants can share a display name (switcher/pickers show them identically). Gateway secret keys beyond the UI's field set (`password`/`api_secret`/`token`) have no validation rules and can't be written via API — preserved-only by design |
