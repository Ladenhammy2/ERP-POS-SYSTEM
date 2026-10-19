# Module Lifecycle — Plug-In / Plug-Out

How `Modules/Accounting` mounts, seeds, and detaches — and what survives
removal.

## Manifest

`Modules/Accounting/module.json` — name `Accounting`, alias `accounting`,
provider `Modules\Accounting\Providers\AccountingServiceProvider`. Enabled
via `"Accounting": true` in `modules_statuses.json`; `Modules::enabled()`
/`enabledNames()` is the runtime gate.

## Registration (`AccountingServiceProvider`)

`register()`:
- `mergeConfigFrom` → `config('accounting.required')` (`ACCOUNTING_REQUIRED`
  env, default `false` — see `ledger-engine.md` for the failure mode it
  switches).
- **`$app->bind('accounting.poster', PostingService::class)`** — the whole
  plug-in contract. Core code never imports module classes; it calls
  `app(AccountingPoster::class)->postSale($sale)` and the shim forwards to
  this binding (or returns `null`).

`boot()`:
- `loadMigrationsFrom`, `loadRoutesFrom` (`accounting/api/*`).
- Middleware alias `accounting.permission` → `RequireAccountingPermission`.
- Console commands: `accounting:backfill`, `accounting:repair`,
  `accounting:verify`. No scheduled jobs — all on-demand/ops commands.

## The bridge — `App\Support\AccountingPoster`

```php
app(AccountingPoster::class)->postSale($sale);
```

- `__call` resolves `app()->bound('accounting.poster')` → module
  `PostingService`, or returns `null`. Callers treat `null` as "no ledger".
- `AccountingPoster::available()` — boolean check (e.g. payment forms
  deciding whether to offer account pickers).
- `paymentAccountRule()` — validation for `payment_account_id` on
  sale/purchase/expense payments, returns, payslips, registers, repair
  payments: bound ⇒ `exists:acc_accounts` (same company, `is_payment_account`,
  `is_active`); unbound ⇒ `Rule::in([])` (only `null` passes).
- `accountRule()` — same shape for generic account references (register
  movement contra accounts).

## Seeding

- `DatabaseSeeder` reflection-calls
  `Modules\Accounting\Database\Seeders\AccountingSeeder` for every enabled
  module (convention `Modules\{Name}\...\{Name}Seeder`); `run()` →
  `seedPermissions()` + `seedForCompany()` per company.
- `CompanyController::store` calls `seedForCompany($companyId)` for new
  tenants — a fresh company gets the full chart + mappings immediately.
- `seedForCompany` (transactional, idempotent `updateOrCreate`):
  - 28 **sub-types** across the 5 account types (`is_system`).
  - The 24-account **default tree** (6 groups + 18 leaf/system accounts —
    numbers 1000–5999). `is_payment_account` set on 1010–1060.
  - **30 company-level mappings** (`acc_account_mappings`,
    `branch_id = null`) — see `chart-of-accounts.md` for the full table.
- `seedPermissions` — upserts the 10 `accounting.*`/`journals.*`/
  `accounts.*`/`payments.*` codes and `syncWithoutDetaching` them to the
  `admin` role.

## Routes

All under `accounting/api/*`, middleware `web` + `auth` + per-route
`accounting.permission:<codes>` (any-of). The global `CheckPermission`
ROUTE_MAP only inspects `api/*` paths — the module's own middleware is the
sole gate (`RequireAccountingPermission` does **not** check
`superadmin.gating` (AC4 fixed — the middleware calls `filterEnabled`
before permission checks, so a package-excluded tenant 403s even with
stale grants or admin role); `EnforceUserScope` still applies via
the `web` group).

## Frontend registration

- `Resources/assets/js/module.js` → `pages: { accounting: () => import('./index.js') }`,
  picked up by `moduleRegistry.js`'s `import.meta.glob` at **build time**.
- `Dashboard.jsx` mounts `AccountingTabbedPage` on nav key `accounting`;
  `<ModuleUnavailable />` when disabled.
- Nav (`adminNavigation.js`): `{ label:'Accounting', icon:BookOpen,
  key:'accounting', permission:[...], module:'Accounting' }` — AC3 fixed:
  an any-of array over all 10 module codes, so `accounting.manage`-only /
  `journals.*`-only / `accounts.manage` / `payments.manage` holders all
  reach the module. Pages use the module `permissions.js`
  (`canImplied`/`canExact`, mirroring `User::hasPermission`) instead of
  literal `includes` — approve/void/mappings checks use `canExact`.
- Tabbed page shells 7 tabs: Chart of Accounts, Journal Entries, Fund
  Transfers, Payment Accounts, Reconciliation, Settings (sub-types /
  mappings / periods sub-pages), Financial Reports.

## Plug-out behavior

Removing the folder or `"Accounting": false`:

- `accounting.poster` unbinds → **every operational flow keeps working
  with zero code changes** — sales, payments, GRNs, expenses, payroll,
  registers, repair invoices simply stop producing journals.
- `accounting/api/*` 404s; nav item + `accounting` page key disappear;
  commands unregister.
- `paymentAccountRule()`/`accountRule()` degrade to `Rule::in([])` —
  payment forms still accept the fields (must be null), no validation
  crashes.
- **Nothing is deleted**: all `acc_*` tables, the `payment_account_id` /
  `contra_account_id` columns on core tables, the `accounting.*` etc.
  permission grants, and existing journals survive.
- Orphan risk: a document deleted while the module is absent leaves its
  journals un-voided — `accounting:repair` exists precisely to void those
  orphans on reinstall.
- Queued `AccountingPostingFailedNotification` mails from before removal
  reference the module but harmlessly no-op.

## Reinstall

1. Restore folder + `"Accounting": true`.
2. `composer dump-autoload`, `php artisan migrate` (acc_* + later column
   adds — FX fields, approval columns, recon tables, posting failures).
3. `db:seed` (or new-company `seedForCompany`) — idempotent.
4. `npm run deploy:build` for the frontend registry.
5. `accounting:backfill` to journal documents created while the module was
   absent; `accounting:repair --dry-run` then `accounting:repair` to void
   orphans left by deletes during the gap; `accounting:verify --fix` to
   re-tie denormalized balances.

## Residual notes

- Permission codes persist in the role editor after removal (harmless —
  they gate nothing while routes are gone).
- `Journal` uses `BelongsToCompany` with default shared-rows scope:
  NULL-branch journals (opening balances, company-level postings) are
  visible to branch-restricted users.
- Findings: **AC3** ✅ (permission helpers + any-of nav), **AC4** ✅
  (`superadmin.gating` in the middleware) — `findings-tracker.md`.
