# CRM Module — Lifecycle (Plug-in / Plug-out)

How `Modules/Crm` activates, what it registers, and exactly what happens when
the module is disabled or removed. The module follows the same plug-and-play
contract as Repair — **no core file needs editing for any lifecycle step**.

## Module manifest

`Modules/Crm/module.json`:

| Field | Value |
|-------|-------|
| `name` | `Crm` |
| `alias` | `crm` |
| `title` | `CRM` |
| `version` | `1.0.0` |
| `description` | `CRM — leads, pipeline, follow-ups, proposals, campaigns, client portal and reports.` |
| `providers` | `Modules\\Crm\\Providers\\CrmServiceProvider` |

## Activation model

| Layer | Mechanism | What it does |
|-------|-----------|--------------|
| Status flag | `modules_statuses.json` → `"Crm": true` | `Modules::enabled()` returns the manifest; providers register, seeders run, `api/modules/enabled` reports it |
| Provider | `ModuleServiceProvider` boots only enabled module providers | `CrmServiceProvider` attaches everything below |
| Migrations | `loadMigrationsFrom(Modules/Crm/Database/Migrations)` | 15 `crm_*` tables ride `php artisan migrate` — nothing module-owned exists before that |
| Routes | `loadRoutesFrom(Modules/Crm/Routes/web.php)` | `crm/api/*` staff API + `/crm/portal` + `/crm/unsubscribe/{token}` + `crm/api/portal/*` |
| Views | `loadViewsFrom(Resources/views, 'crm')` | `crm::portal`, `crm::proposal` (DomPDF), `crm::unsubscribe` |
| Middleware | `aliasMiddleware` | `crm.permission` → `RequireCrmPermission`, `crm.portal` → `CrmPortalAuth` |
| Commands | `commands([...])` | `crm:anonymize-contacts`, `crm:dispatch-campaigns`, `crm:generate-overdue-followups` |
| Schedules | `$schedule->command(...)` inside `runningInConsole()` | dispatch every 5 min · overdue follow-ups daily 08:00 · anonymize daily 02:30 |
| Seeding | `DatabaseSeeder` iterates `Modules::enabled()` → `<Name>Seeder::run()` | `seedPermissions()` upserts 12 `crm.*` codes + `syncWithoutDetaching` onto `admin` role; `seedForCompany()` fills defaults for each existing company |
| New tenants | `CompanyController::store` reflection-scans `Modules/*/Database/Seeders/<Name>Seeder::seedForCompany` | Every newly created company gets CRM defaults automatically — zero core edits |
| Frontend | `moduleRegistry.js` `import.meta.glob('Modules/*/Resources/assets/js/module.js')` | `module.js` exports `{ name:'Crm', pages:{ crm: () => import('./index.js') } }` |
| Mount | `Dashboard.jsx` `activeKey === 'crm'` → `<CrmTabbedPage permissions>` | Requires `enabledModules.includes('Crm')` else `<ModuleUnavailable/>` |
| Nav | `adminNavigation.js` `{ label:'CRM', key:'crm', permission:'crm.view', module:'Crm' }` | `module:` tag hides it when `api/modules/enabled` omits `Crm`; permission filters the rest |
| Portal JS | `vite.config.js` `existsSync` guard on `portal.jsx` entry | The portal bundle only builds when the folder exists — removing the module can't break the build |

## What the provider registers

`Modules/Crm/Providers/CrmServiceProvider.php` — boots only when `Crm` is
enabled. Its comment states the plug-out contract explicitly: *module-owned
schedules disappear when the module folder is removed; core
`routes/console.php` is not modified.*

```
loadMigrationsFrom / loadRoutesFrom / loadViewsFrom('crm')
aliasMiddleware: crm.permission → RequireCrmPermission
                 crm.portal     → CrmPortalAuth
commands: crm:anonymize-contacts, crm:dispatch-campaigns,
          crm:generate-overdue-followups
runningInConsole():
  schedule crm:dispatch-campaigns           → everyFiveMinutes()
  schedule crm:generate-overdue-followups   → dailyAt('08:00')
  schedule crm:anonymize-contacts           → dailyAt('02:30')
```

## Plug-in sequence

1. **Folder present** — `Modules/Crm/` exists with `module.json`.
2. **Flag on** — `"Crm": true` in `modules_statuses.json` (the flag alone
   suffices; no cache entry needs manual editing — `config:clear` refreshes).
3. **`php artisan migrate`** — creates the 15 `crm_*` tables (see schema
   inventory below).
4. **`php artisan db:seed`** — `DatabaseSeeder` reaches `CrmSeeder::run()` via
   `Modules::enabled()`:
   - `Permission::updateOrCreate` for each of the 12 `crm.*` codes
     (upsert — safe to re-run, existing grants preserved);
   - `syncWithoutDetaching` onto the `admin` role — administrators get full
     CRM without manual grants;
   - `seedForCompany($id)` per existing company: 7 sources, 6 life stages,
     4 follow-up categories (all `updateOrCreate` — idempotent, won't
     duplicate or clobber edits).
5. **`npm run deploy:build`** — compiles `module.js` into the module registry
   and `portal.jsx` as a Vite entry (`existsSync` guard).
6. **Runtime** — nav item appears for `crm.view` holders; `crm/api/*` accepts
   requests through `web`+`auth`+`crm.permission:*`; `/crm/portal` serves the
   React portal; the scheduler picks up the three commands on its next tick.

No queue worker is required for core features — campaign delivery runs
through the **scheduler**, not queued jobs. Only `SendProposalEmail` uses the
queue; on the `sync` driver proposals still send, just inside the request.

## Plug-out sequence

Two ways, same result:

| Method | Effect |
|--------|--------|
| Flip `"Crm": false` in `modules_statuses.json` + `config:clear` | Provider never registers on the next request — routes 404, `api/modules/enabled` omits `Crm`, nav item hides, Dashboard mount shows nothing, schedules drop, seeders skip |
| Delete the `Modules/Crm` folder entirely | Same, plus `module.js` leaves the registry and `portal.jsx` leaves the Vite inputs at the **next build** — the `existsSync` guard keeps the build green |

### What becomes inaccessible

- `crm/api/*` — 404 (routes never registered).
- `/crm/portal` page + `crm/api/portal/*` — 404; portal logins can't sign in.
- `/crm/unsubscribe/{token}` — 404; links in previously-sent campaign mail
  die (bounded: the module that sent them is gone).
- Sidebar `CRM` entry and the `crm` Dashboard key — unmounted/filtered.
- The three console commands + schedules — gone (core `console.php`
  untouched).
- `crm.permission`/`crm.portal` middleware aliases — gone (any stale route
  referencing them would error — none exist outside the module).

### What is **retained** (data is never deleted)

- All `crm_*` tables and rows — contacts, follow-ups, proposals, campaign
  delivery logs, portal login rows, settings. **Reinstalling resumes the
  exact prior state.**
- `crm.*` permission rows and role grants — they persist in the global
  permissions table and still appear in the role editor (bounded: the role
  editor lists all defined codes; see C1 for the residual-grant angle).
- Records the module *projected into core*: converted `customers` /
  `suppliers`, linked `sales`, proposal-linked `proformas` — these were
  always core-owned and are untouched.
- Queued `SendProposalEmail` jobs already dispatched (database queue) —
  they will fail if they run while the folder is gone (`class not found`),
  and succeed again after reinstall. Drain or reinstall before processing
  the queue.
- Files under `storage/app/crm/proposal-attachments/` — private disk, not
  web-served; they survive and resume serving through the download endpoint
  after reinstall.
- Portal sessions — the session rows remain but the `crm.portal` middleware
  and login route are gone, so they're inert; `password_changed_at` and
  lockout state are preserved for reinstall.

### Reinstall

Drop the folder back / re-enable the flag → migrate (no-op if tables exist)
→ `db:seed` (upserts, idempotent) → rebuild frontend. All data, grants,
portal logins, campaign logs and settings resume.

## Package / tier gating

`superadmin.gating` (`SubscriptionGate`) lets a package exclude `Crm`
per-tenant: `ModuleController::enabled` filters `Modules::enabled()` through
the gate, so the nav item and page mount disappear for that tenant.

**Server-side:** `RequireCrmPermission` enforces the gate directly — it
resolves the `superadmin.gating` binding and calls
`filterEnabled(Modules::enabledNames(), company_id)` on every request.
A tenant whose package excludes CRM gets 403 *"The CRM module is not
enabled for this company."* **before** any permission logic — applies even
to `admin` (the gate precedes the `isAdmin` bypass) and even when stale
`crm.*` codes remain granted. Fixed in C1.

The portal surface is unaffected by staff-side gating changes: contact
logins authenticate through `crm.portal`, independent of role grants.

## Build-time vs runtime discovery

| Concern | Timing | Consequence |
|---------|--------|-------------|
| `modules_statuses.json` flag | Runtime | Nav, `api/modules/enabled`, provider registration — all live |
| `module.js` glob | **Build time** | Adding/removing the folder needs `npm run deploy:build` |
| `portal.jsx` Vite entry | **Build time** (`existsSync`) | Folder removal can't break the build; stale entry impossible |
| Nav `module:'Crm'` tag | Runtime | Hidden unless enabled — a stale build can't leak the page |
| Routes/migrations/commands | Runtime | Present iff provider boots |
| Seed data | Seed-time | Re-running `db:seed` is idempotent |

The build-time registry is what makes plug-out safe: a missing folder yields
a missing `crm` key, not a missing import.

## Schema inventory (15 migrations)

| Migration | Tables / changes |
|-----------|------------------|
| `..._create_crm_sources_table` | `crm_sources` — lead sources |
| `..._create_crm_life_stages_table` | `crm_life_stages` — pipeline stages + `is_default` |
| `..._create_crm_followup_categories_table` | `crm_followup_categories` — name + `color_code` |
| `..._create_crm_leads_and_customers_table` | `crm_leads_and_customers` — contacts (lead/customer/supplier/both) |
| `..._create_crm_followups_table` | `crm_followups` — incl. `sale_id`, recurrence fields |
| `..._create_crm_proposal_templates_table` | `crm_proposal_templates` — subject/body/attachments |
| `..._create_crm_proposals_table` | `crm_proposals` — contact/template/proforma linkage |
| `..._create_crm_campaigns_table` | `crm_campaigns` — type/audience/schedule/status |
| `..._create_crm_campaign_logs_table` | `crm_campaign_logs` — per-recipient delivery rows |
| `..._create_crm_contact_logins_table` | `crm_contact_logins` — portal credentials (1:1 contact) |
| `..._create_crm_settings_table` | `crm_settings` — per-company defaults, gateways, retention |
| `..._add_attachments_to_crm_proposals_table` | `crm_proposals.attachments` JSON |
| `..._add_server_table_indexes_to_crm_tables` | Composite indexes for `useServerTable` query paths |
| `..._crm_security_hardening_c1_c5` | `marketing_opt_in`, `unsubscribed_at`, `unsubscribe_token` (unique), portal `failed_attempts`/`locked_until`/`password_changed_at` |
| `..._crm_retention_c19` | `anonymized_at`, `pii_hash`, campaign-log anonymizable recipients |

All tables are `company_id`-owned except `crm_contact_logins` (scopes through
its contact). FKs reference `companies`, `branches`, `users`, `customers`,
`suppliers`, `sales`, `proformas` — every relation is company-scoped.

## Console commands

| Command | Schedule | Purpose |
|---------|----------|---------|
| `crm:dispatch-campaigns` | every 5 min | Materialize + deliver campaign recipients in batches of 50 (`CampaignDispatchService`) |
| `crm:generate-overdue-followups` | daily 08:00 | Create invoice follow-ups for past-due unpaid/partial sales (`OverdueInvoiceFollowupService`) |
| `crm:anonymize-contacts` | daily 02:30 | Apply `contact_retention_days` — strip PII from inactive, non-converted contacts (`ContactAnonymizationService`) |

Manual invocation is safe — all three are idempotent per row (dedupe guards
in the services).

## Findings & gaps

| ID | Severity | Finding |
|----|----------|---------|
| C8 | info | Plug-out is safe by construction: `existsSync` Vite guard, `module:` nav tag, provider-only routes/schedules, idempotent seeders. Residue after removal is data-only (tables, permission rows, seeded metadata, attachments) — all documented above. C1 (server-side package gating) is resolved — see the Package/tier gating section. |

## Source map

- `Modules/Crm/module.json` — manifest
- `Modules/Crm/Providers/CrmServiceProvider.php` — registration + schedules
- `Modules/Crm/Routes/web.php` — staff + public + portal route map
- `Modules/Crm/Http/Middleware/RequireCrmPermission.php` — `crm.permission`
- `Modules/Crm/Http/Middleware/CrmPortalAuth.php` — `crm.portal`
- `Modules/Crm/Database/Seeders/CrmSeeder.php` — permissions + defaults
- `Modules/Crm/Resources/assets/js/module.js` — frontend manifest
- `vite.config.js` — `existsSync` portal entry
- `resources/js/moduleRegistry.js` — build-time module glob
- `resources/js/navigation/adminNavigation.js:132` — nav entry
- `resources/js/components/Dashboard.jsx:1285` — page mount
- `modules_statuses.json` — enablement flag
- `app/Http/Controllers/CompanyController.php:151-156` — new-tenant seeding
- `database/seeders/DatabaseSeeder.php:23-35` — module seeder discovery
- `app/Support/Modules.php` — `enabled()`
