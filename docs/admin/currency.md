# Currency

> The global currency catalog — the 166-row ISO-style list every
> company's **default currency** is chosen from, every AsyncSelect
> currency picker on payroll/HR forms queries, and the codes stored as
> plain strings across allowances, deductions, payslips and dashboard
> aggregates. The page is the management surface for that catalog.

**Status:** draft
**Navigation:** Sidebar → Account → Currency (`adminNavigation.js:147`)
**Frontend:**
- `resources/js/modules/currency/pages/CurrencyPage.jsx` — page (no props)
- `resources/js/modules/currency/components/CurrencyTable.jsx` — table wrapper
- `resources/js/modules/currency/components/CurrencyForm.jsx` — modal form (add/edit)

**Backend:** `app/Http/Controllers/CurrencyController.php` ·
`app/Models/Currency.php` · seeded from `database/data/currencies.json`
(166 rows) via `CurrencySeeder`
**Endpoints:** `Route::apiResource('api/currencies')` +
`GET api/currencies/search` + `GET api/currencies/{x}/lookup`
(`routes/web.php:628-630`)
**Permissions:**
- Sidebar item: `currencies.manage` (`adminNavigation.js:147`)
- `api/currencies` (all five resource actions) → `currencies.manage`
  — **one code covers read and write alike**
- `api/currencies/search` → `null` (open to any authenticated user)
- `api/currencies/{x}/lookup` → `null` (open)
- `currencies.manage` is **platform-reserved**
  (`security.platform_permissions`) — filtered from non-superadmin
  `permissionCodes()`, skipped by the `isAdmin()` bypass, refused by
  `permissions.assign`, and veiled from non-superadmin permission
  catalogs. In practice: **superadmin-only**; a tenant role holding
  the code keeps the row but the code is inert
**Scope:** **global** — `currencies` has no `company_id`. One shared
catalog for every tenant; there is no `BelongsToCompany`, no scoping,
and no per-tenant row. What varies by actor is only whether they may
see the page (`currencies.manage`) — the data itself is identical for
everyone.

---

## Purpose & Scope

**Purpose.** Maintain the reference catalog of currencies the rest of
the system references **by code string**: every company picks a
`default_currency_code` here (Company settings → General), and payroll
forms (allowances, deductions, employee salary, advance salary,
deliveries) let a record carry its own `currency_code`.

**Consumers of the catalog (all code-string references, no FK):**

| Consumer | Field | How it uses the row |
|---|---|---|
| `companies` | `default_currency_code` | `Company::currency()` `belongsTo` resolves `default_currency_code → code`; feeds `CompanySettingsProvider` → `currencySymbol` (falls back to the code itself), `defaultCurrencyPrecision`, `currencySymbolPosition` → `useCurrencyFormatter` on **every money column in the system** |
| `allowances` / `deductions` | `currency_code` | stored on the definition; reports group totals per code |
| `employee_allowance` etc. | `currency_code` | per-assignment override |
| `payslips` | `currency_code`, `currency_code_2` | primary + secondary payroll currency; dashboard `currency_code`/`currency_code_2` aggregates (`DashboardController`) |
| AsyncSelect pickers | — | `api/currencies/search` + `api/currencies/{x}/lookup` pairs on `CompanyForm`, `AllowanceForm`, `DeductionForm`, `DeliveryForm`, `EmployeeForm` (×2), `MyAdvanceSalary` — all with `valueKey="code"` |

**Out of scope:** exchange rates (none exist anywhere — amounts are
stored *in* a currency, never converted), decimal precision (lives on
`companies.default_currency_precision`, not here), and the company
"default currency" setting itself (edited on the Company form, not
this page).

---

## Data Model

`currencies` — global table, 166 seeded rows:

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | used only by `{x}` route-model binding — no consumer stores it |
| `code` | string(3), **unique** | the actual foreign key of the system: every consumer references this string |
| `name` | string | e.g. "United States Dollar" |
| `symbol` | string(10), nullable | shown in pickers via `itemSublabel`; `CompanySettingsProvider` reads it through `company.currency.symbol` for `useCurrencyFormatter` |
| `country` | string, nullable | free text, decorative — nothing reads it |
| `is_active` | bool, default true | **decorative — C4**: nothing filters or checks it |
| `created_at`/`updated_at` | timestamps | |

**Model.** `App\Models\Currency` — `$fillable` =
`code,name,symbol,country,is_active`; `is_active` bool cast; **no
`BelongsToCompany`, no relations, no soft deletes** — `destroy()` is a
hard delete.

---

## The Page

`CurrencyPage` mounts, `GET api/currencies` → `CurrencyTable` →
`DataTable`. Dashboard passes `permissions={user?.permissions || []}`
(`Dashboard.jsx:1425`) — the table needs it for the `currencies.manage`
control gate and the `export.view` export gate.

### Table

Columns: **Code** · **Name** · **Symbol** · **Country / Region** ·
**Status** (green `Active` / red `Inactive` pill) · **Actions**
(`DataTable.ActionMenu`). Client-side search across column keys,
pagination + date formatting per company settings, as everywhere.

**Actions** — all gated on `currencies.manage` (the single code every
API here shares — any viewer can act; the gate is defense-in-depth for
a permissions array that might not contain it):

- **Add Currency** — page-level `actions` button → create modal
- **Edit** — `ActionMenu` entry → edit modal, row prefilled
- **Delete** — `ActionMenu` entry → `DeleteConfirmation` →
  `DELETE api/currencies/{id}`; on a row with `references_count > 0`
  the entry renders disabled as *"Delete — in use (N)"* instead of a
  guaranteed-422 click (the server guard is the wall)
- **Deactivate** — via Edit → Active checkbox; the supported way to
  retire a referenced currency
- **Export** — `exportFilename="currencies"` + forwarded `permissions`
  → CSV/JSON/PDF/print renders for `export.view` holders (client-side
  over the loaded rows)

### Form

`CurrencyForm` in a `Modal` (`Add`/`Edit` titles): **Currency Code**
(`maxLength=3`, required — **disabled on edit** with the note *"Code
is fixed after creation — it is stored as the reference key on
companies and payroll records."*; the server enforces the same with
`Rule::in([current])`), **Currency Name** (required), **Symbol**
(optional), **Country / Region** (optional), **Active** checkbox
(default on). No `FormContainer`/`FormSection` — a plain two-button
`<form>` (Cancel / Create·Update Currency).

---

## Endpoints

| Method & path | Permission | Behavior | Audit |
|---|---|---|---|
| `GET api/currencies` | `currencies.manage` | All rows incl. inactive, `orderBy(name)`; each row decorated with `references_count` (references across `REFERENCE_COLUMNS`) | — |
| `GET api/currencies/search` | `null` | `{id,code,name,symbol}` rows, **`is_active = true` only** — pickers never offer deactivated currencies for new references; `?search=` like-matches code OR name; `?limit=` capped at 100 (default 30); `orderBy(code)` | — |
| `GET api/currencies/{x}` | `currencies.manage` | Full row + `references_count`. Writes a `viewed` audit | `viewed` |
| `GET api/currencies/{x}/lookup` | `null` | Full row incl. inactive (resolves existing references' labels) — **dead: no caller** (see C7) | — |
| `POST api/currencies` | `currencies.manage` | Validates (below), creates, `created` audit | `created` |
| `PUT api/currencies/{x}` | `currencies.manage` | **`code` immutable** — `sometimes` + `Rule::in([current])` (422 on a change attempt), excluded from the update; name/symbol/country/is_active apply; `updated` audit with old/new snapshots | `updated` |
| `DELETE api/currencies/{x}` | `currencies.manage` | **In-use guard** — 422 listing per-source reference counts ("…Deactivate it instead.") when any `REFERENCE_COLUMNS` table references the code; otherwise hard delete, `deleted` audit with old snapshot + name | `deleted` |

Route order matters: the literal `search` and `{x}/lookup` routes are
registered **before** the apiResource (`routes/web.php:628-630`), so
`lookup` is its own action and never falls through to `show`.

`CheckPermission` maps `api/currencies` → `currencies.manage` for the
whole resource subtree (index/store/show/update/destroy alike), while
`search`/`lookup` are explicit `null` entries — any authenticated user
can query the pickers' feed; only `currencies.manage` holders can open
the management page or hit its APIs. A deep-linked viewer without the
code gets a failed fetch → toast + empty table — the nav gate and the
API gate are the same single wall.

## Validation & errors

`store` / `update`:

| Field | Rule | Notes |
|---|---|---|
| `code` | store: `required\|string\|size:3\|unique`; update: `sometimes\|string\|size:3\|in:{current}` | **immutable after create** — change attempts 422; DB unique index + case-insensitive collation dedupe `usd`/`USD` |
| `name` | `required\|string\|max:255` | |
| `symbol` | `nullable\|string\|max:10` | |
| `country` | `nullable\|string\|max:255` | |
| `is_active` | `boolean` | absent = unchanged on update; default true on create |

422 carries field-level `errors`; toasts render `message` only — a
422's field detail is invisible (same convention as Users). 403 → the
middleware's permission-denied message. `show`/`lookup`/`destroy`
404 → "No query results for model". `destroy` on a referenced code →
422 *'Currency "X" is still in use and cannot be deleted: N company
default currencies, M allowances … . Deactivate it instead.'* — the
per-source breakdown comes from `REFERENCE_COLUMNS` (10 columns across
9 tables: `companies.default_currency_code`,
`employees.currency_1/2`, `deliveries.cost_currency`,
`payslips.currency_code/_2`, `payslip_items.currency_code`,
`allowances.currency_code`, `employee_allowance.currency_code`,
`deductions.currency_code`, `employee_deduction.currency_code`,
`advance_salary_requests.currency_code`).

**Consumer-side validation (`TenantRule::currencyCode`):** every
write-side currency field now validates `exists:currencies,code` +
`is_active` — a nonexistent code or a deactivated currency 422s. On
updates the row's *own unchanged* code is grandfathered (a record
edited after its currency was deactivated stays correctable — the
same convention as `TenantRule::assertActive`). Applied on:
`AllowanceController`/`DeductionController` (store+update
`currency_code`), `EmployeeAllowanceController`/
`EmployeeDeductionController` (nullable overrides), `EmployeeController`
(`currency_1`/`currency_2` in the shared `rules()`), `PayslipController`
(store+update `currency_code`/`_2`), `EmployeeSelfServiceController`
(portal advance requests), `CompanyController`
(`default_currency_code`), `DeliveryController` +
`EmployeeDeliveryController` (`cost_currency` — previously plain
`exists`, upgraded).

## Authorization walls

| Wall | Where | Effect |
|---|---|---|
| Nav item | `adminNavigation.js` | `currencies.manage` required to see "Currency" — platform-reserved ⇒ superadmin-only in practice |
| Page data | `GET api/currencies` | same code — the only wall that matters; all mutations share it |
| Picker feed | `search`/`lookup` | `null` — deliberately open (AsyncSelect convention) |
| Read vs write | — | **none** — one code covers both: the (superadmin) holder who can list can also delete |
| Referenced-row delete | `destroy` in-use guard | 422 + per-source breakdown — not a permission wall, an integrity wall; deactivation is the sanctioned retire path |

`currencies.manage` is **platform-reserved** (see Permissions header)
— the F18 machinery makes it effectively superadmin-only: tenant role
grants are refused at `assign`, held codes are filtered from
`permissionCodes()` and skipped by the `isAdmin()` bypass, and the
code is veiled from non-superadmin permission catalogs. It is not
exact-match and no `currencies.view`/`.create` children exist. Seed
description: *"Access the currency management page."*

## Side effects & audit

`AuditLog` rows, `module: 'currency'`, `subject_type: 'Currency'`,
`company_id = session('current_company_id')` (the actor's context —
the row itself is global):

- `created` — new-values snapshot
- `updated` — old + new snapshots
- `deleted` — old snapshot, `subject_name` preserved (row is gone)
- `viewed` — `show()` only; uncalled by the frontend (C7)

`store`/`update`/`destroy` wrap the mutation **and** its
`AuditLog::create` in one `DB::transaction` — the #22 convention: a
rolled-back write leaves no audit row, and a failed audit rolls the
mutation back with it. (`viewed` stays a standalone read-path audit —
nothing to roll back there, same as `denied` audits elsewhere.)

No session/permission/denied audits exist here — no denied-path
auditing at all.

## Cross-page effects

| Change here | Lands where |
|---|---|
| Add currency | Immediately pickable by every tenant's AsyncSelect (`search` — active only): Company default-currency, Allowance/Deduction/Delivery/Employee-salary/MyAdvanceSalary pickers |
| Deactivate | Disappears from `search` → no NEW references via pickers; existing references keep resolving (`lookup` unfiltered, `company.currency` relation unfiltered → symbol still renders); stored `currency_code` values stay valid data |
| Delete | Refused while any `REFERENCE_COLUMNS` row holds the code; an unreferenced currency deletes cleanly |
| Rename `code` | **No longer possible** — immutable on update (the loose-string reference set makes a rename inherently unsafe) |

## Findings & gaps

| # | Severity | Finding |
|---|---|---|
| C7 | info | Quirks: `show()`'s `viewed` audit is unreachable (no frontend caller — same as Users/Roles). `lookup` is doubly dead — `AsyncSelect` only calls `resolveEndpoint` when `valueKey='id'`, and every currency picker uses `valueKey='code'` (and even if called, `{currency}` binds by `id` → a code like `USD` would 404); pickers display the raw code via `selectedLabel \|\| value`, so nothing is visibly broken. `country` is free-text nobody reads. `index` has no `is_active` filter — acceptable on a management page. |
