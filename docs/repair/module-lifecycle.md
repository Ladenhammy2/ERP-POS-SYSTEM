# Module Lifecycle — plug-in / plug-out

> How `Modules/Repair` registers with — and detaches from — the core
> application. The module system is **directory + manifest driven**:
> a folder under `Modules/` with a `module.json`, an entry in
> `modules_statuses.json`, and a `module.js` frontend manifest.
> **Direction is strictly module → core** — core never imports module
> code; removing the folder cannot break the build.

**Status:** draft
**Backend plumbing:** `app/Support/Modules.php` ·
`app/Providers/ModuleServiceProvider.php` ·
`app/Http/Controllers/ModuleController.php` · `modules_statuses.json`
(repo root)
**Frontend plumbing:** `resources/js/moduleRegistry.js` ·
`resources/js/navigation/enabledModules.js` ·
`resources/js/components/Dashboard.jsx` ·
`resources/js/navigation/adminNavigation.js`
**Module manifest:** `Modules/Repair/module.json`

---

## The contract

`module.json` is the only registration artifact:

```json
{
    "name": "Repair",                 // key in modules_statuses.json + superadmin gating
    "alias": "repair",
    "title": "Repair & Service",
    "version": "1.0.0",
    "description": "Device repair workshop — … — plug-and-play module.",
    "providers": ["Modules\\Repair\\Providers\\RepairServiceProvider"]
}
```

`Modules\Repair\Providers\RepairServiceProvider::boot` does the module's
own wiring — nothing in core references it directly:

- `loadMigrationsFrom(Database/Migrations)` — the five `rep_*`/
  rep-settings migrations ride the normal `php artisan migrate` run;
- `loadRoutesFrom(Routes/web.php)` — the whole `repair/api/*` surface;
- `loadViewsFrom(Resources/views, 'repair')` — `repair::intake-receipt`;
- `aliasMiddleware('repair.permission', RequireRepairPermission::class)`
  — the route-level permission gate;
- `commands([AnonymizeClosedJobs::class])` + a `callAfterResolving`
  schedule hook — **`repair:anonymize-jobs` at `02:10` daily,
  `withoutOverlapping`. Registered only while the module boots — the
  schedule entry vanishes with the module.**

## Plug-in (install / enable)

The discovery chain, in order:

1. **Folder + manifest** — `Modules/Repair/` exists with a parseable
   `module.json`. `Modules::enabled()` globs `Modules/*/module.json`.
2. **Status flag** — `modules_statuses.json` maps `"Repair": true`
   (current file: all eight modules `true`). Absent file or missing
   key → module treated as off. `Modules::enabled()` skips
   manifest-disabled modules.
3. **Provider boot** — `ModuleServiceProvider::register()` (registered
   in `config/app.php` providers) loops enabled manifests and
   `$this->app->register()` each listed provider if
   `class_exists` — routes, migrations, views, middleware alias and the
   scheduled command all attach here.
4. **Database** — `php artisan migrate` runs the module migrations
   (all are `Schema::hasTable`-guarded, safe to re-run).
   `php artisan db:seed` — `DatabaseSeeder` loops enabled modules and
   calls `Modules\<Name>\Database\Seeders\<Name>Seeder` —
   `RepairSeeder::run()` seeds the 14 `repair.*` permission codes
   (attached to the `admin` role) **plus** per-company statuses,
   settings row, two service products (`REP-LABOR`, `REP-DIAG`) and a
   default checklist via `seedForCompany`.
5. **Per-company seeding on tenant create** — `CompanyController::store`
   independently calls `<Name>Seeder::seedForCompany($id)` for every
   enabled module inside the provisioning transaction — a company
   created after module install gets the full repair scaffold without
   a re-seed.
6. **Frontend** — `moduleRegistry.js` `import.meta.glob`'s every
   `Modules/*/Resources/assets/js/module.js` **at build time**
   (`eager: true`); Repair's manifest contributes the lazy page loader
   `repair.center → RepairTabbedPage`. A build (`npm run build` /
   `deploy:build`) is required for the page to mount — folder add/
   remove is **not** picked up at runtime.
7. **Navigation** — `adminNavigation.js:133` —
   `{ label:'Repairs', key:'repair.center', permission:['repair.job_sheets.view','repair.job_sheets.manage','repair.manage'], module:'Repair' }`
   (any-of — `repair.manage`-only holders reach the module too; M2).
   The `module:'Repair'` tag hides the item unless `api/modules/enabled`
   returns `Repair` (`isModuleItemVisible` — hidden while the list
   loads, too). `Dashboard.jsx` mounts `RepairTabbedPage` for
   `activeKey === 'repair.center'` — double-gated on both the page
   loader existing AND `enabledModules.includes('Repair')`.
8. **Superadmin bridge (SaaS)** — when `Modules/Superadmin` binds
   `superadmin.gating`, `api/modules/enabled` is intersected with the
   current company's subscription-package modules — a tenant whose
   package excludes Repair never sees the nav entry even while the
   module is globally on.

## Plug-out (disable / remove)

Two tiers, deliberately different:

| Action | Effect |
|---|---|
| `"Repair": false` in `modules_statuses.json` | Provider never registers → `repair/api/*` 404s, middleware alias absent, schedule entry gone, `api/modules/enabled` drops `Repair` → nav item + page mount hidden. **No core edits.** `repair.*` codes can't be exercised. |
| Delete `Modules/Repair/` | Same as above, plus the `module.js` glob no longer contributes `repair.center` — `modulePages` maps to nothing and Dashboard's `namedLazy` is `null` → falls back cleanly. `Modules::enabled()` skips a missing folder even if the flag stays `true`. |

**Data is never removed.** Convention (stated in the first migration):
module tables are never dropped on removal — all `rep_*` rows,
`repair.*` permission grants and the linked `sales`/`sale_payments`
records survive; reinstalling resumes with data intact. `down()` exists
only for an explicit `migrate:rollback`.

**Plug-out residue to know about:**

- Seeded `repair.*` **permission rows persist** in `permissions` —
  they stay grantable in the role editor after removal (inert — no
  route consumes them).
- Repair-created `sales`/`sale_payments`/stock movements/journals
  remain normal sales rows — they were never module-owned.
- `rep_settings` rows persist per company (incl. retained
  `job_sheet_next_no` — numbering resumes where it left off).
- `repair:anonymize-jobs` stops running — if `data_retention_days` was
  set, pending anonymization freezes until the module returns.

## Endpoint surface the module mounts

All under `repair/api/*` (`web` + `auth` groups — `EnforceUserScope`
session scoping applies), each gated by `repair.permission:` codes —
see the per-page docs for the code map:

- `job-sheets` CRUD + `status` + `reveal-credentials` (throttled
  10/60min) + `print` + `deposits` — [job-sheets.md](job-sheets.md)
- `invoices` + `invoice` + `payments` + `send-notification` + `void` —
  [invoices.md](invoices.md)
- `brands`, `brands/{b}/models`, `models` — [catalog.md](catalog.md)
- `settings`, `statuses`, `checklists`, `imei-flags` —
  [settings.md](settings.md)
- `lookup/customers|technicians|products` — module-owned pickers that
  never depend on core `customers.*`/`products.*` grants.

## Scheduled commands

`repair:anonymize-jobs` — daily 02:10, `withoutOverlapping`. For each
company with `data_retention_days > 0`: anonymizes `serial_imei` +
`device_password` on job sheets closed longer than the retention window
— **skipping** jobs still under warranty (`warranty_until` future) or
with an unpaid invoice; writes one `retention_anonymized` audit row per
company run. Registered by the provider — disappears on plug-out.
Details: [settings.md](settings.md) (retention) + [job-sheets.md](job-sheets.md) (fields).

## Dependencies &amp; touch points

| Direction | Detail |
|---|---|
| Module → core | `Sale`/`SaleItem`/`SalePayment`, `StockMovement`, `MasterProductStock`, `ProductBatch`, `PosRegister`, `Customer`, `Product`, `User`, `Company`, `AuditLog`, `CreditPolicy`, `BackdatePolicy`, `Idempotent`, `NumberSequence`, `AccountingPoster`, `BranchScope`, `TenantRule`, shared `@shared` UI kit (`DataTable`, `useServerTable`, `AsyncSelect`, `Modal`…) |
| Core → module | `ModuleServiceProvider` (provider boot), `DatabaseSeeder` + `CompanyController::store` (`seedForCompany` convention), `ModuleController` (`api/modules` + `api/modules/enabled`), `moduleRegistry` (build-time page glob), `adminNavigation`/`Dashboard` (nav key + mount) |
| Module → module | `notifications.dispatcher` container binding — used by `RepairNotifier` (status updates) and `sendNotification` (invoice resend); absent → silent no-op. `superadmin.gating` binding — per-tenant package filter, consulted by `api/modules/enabled` **and** `RequireRepairPermission` (M1 — every Repair API call re-checks the tenant's package) |
| Never | Core never calls a module controller/model; module tables never alter core schema |

## Findings &amp; gaps

| # | Severity | Finding |
|---|---|---|
| M3 | info | Frontend plug-in is **build-time** — `import.meta.glob` means adding/removing the folder needs a rebuild; status-flag toggles alone are live (nav + mount read `api/modules/enabled`) |

Resolved: **M1** — `RequireRepairPermission` now resolves the `superadmin.gating`
binding on every request and calls `filterEnabled([Repair], company_id)`; a
tenant whose package excludes Repair gets `403 "The Repair module is not
enabled for this company."` before any permission check — even for `admin`
(the gate precedes the `isAdmin` bypass) and even with granted `repair.*`
codes. **M2** — the module-local
`Resources/assets/js/permissions.js` (`canImplied`/`canExact`) mirrors
`User::hasPermission`'s `repair.manage` implication plus the backend's
`exact_match_permissions` list; every page/tab/consume site uses it, so
`repair.manage`-only holders render the module and verb-level holders
render their surface. |
