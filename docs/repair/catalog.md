# Brands &amp; Models (Catalog)

> The device taxonomy behind job-sheet intake — `rep_brands`
> (manufacturer/category) and `rep_device_models` (per-brand variants).
> Rows are **deactivated, never deleted** — a brand/model in use by any
> job sheet can't even be deactivated, so historical jobs keep their
> device names forever.

**Status:** draft
**Navigation:** Sidebar → Repairs (`repair.center`) → **Brands** /
**Models** tabs — both gated `repair.brands.manage`
(`RepairTabbedPage`); models picker data also flows to intake.

**Frontend:**
- `Modules/Repair/Resources/assets/js/pages/BrandsPage.jsx` — brand
  CRUD + per-brand Models modal
- `Modules/Repair/Resources/assets/js/pages/ModelsPage.jsx` — flat
  cross-brand model management

**Backend:** `Http/Controllers/BrandController.php` ·
`Models/RepBrand.php` · `Models/RepDeviceModel.php`

**Endpoints** (`repair/api/*`):
`GET brands` · `GET models` · `GET brands/{b}/models` — readable by
`repair.brands.manage` **or** `repair.job_sheets.view`/`manage` (pickers
feed the intake form); writes (`POST brands`, `PUT/DELETE brands/{b}`,
`POST brands/{b}/models`, `PUT/DELETE models/{m}`) — `brands.manage`.

**Scope:** tenant-owned (`company_id`), **not branch-scoped** — the
catalog is shared across the company's branches.

---

## Purpose &amp; Scope

Picklists plus light metadata — a brand's `category` is free-text
(Phone/Laptop/Appliance…), a model is just a name under a brand. The
job sheet denormalizes both onto itself (`brand_id`/`model_id` snapshot)
so catalog churn never rewrites history. The catalog also scopes
checklists (`rep_checklists.brand_id` — a checklist can be per-brand).

## Data Model

| Table | Key columns | Constraints |
|---|---|---|
| `rep_brands` | `name`, `category`, `is_active` | `unique(company_id, name)` |
| `rep_device_models` | `brand_id` (cascade), `name`, `is_active` | `unique(brand_id, name)` |

`rep_devices` (the per-customer serial registry) and `rep_checklists`
reference brands/models `nullOnDelete` — catalog rows still can't be
hard-deleted through the API (deactivate-only), so the FKs are belt-and-
suspenders.

## The Pages

### Brands tab

Server table (`useServerTable`, sortable name/category/models_count/
status): **Brand**, **Category**, **Models** (`withCount`), **Status**
pill. Search on name+category. Row actions: **Models** (anyone who can
see the tab — opens the nested models modal: inline add + per-row
deactivate for `brands.manage`), **Edit**, **Deactivate**
(`brands.manage`, `show` while active). Header: **Add Brand**.

### Models tab

Flat table across brands: **Model**, **Brand**, **Job Sheets**
(`jobSheets` count — the in-use signal), **Status**; brand filter +
name/brand search. Add/Edit modals (brand select locked on edit),
Deactivate action — same rules as brands.

## Validation &amp; errors

- Brand: `name` required ≤100 (app-checked unique per company → 422
  "A brand with this name already exists"), `category` ≤100,
  `is_active` bool.
- Model: `name` required ≤100; create is nested (`brands/{b}/models`).
- **In-use walls:** deactivating a brand/model *referenced by any job
  sheet* → 422 ("used by job sheets — it can't be deactivated");
  `DELETE` is a soft deactivate (`is_active=false`) and refuses the
  same way — catalog rows never disappear.

## Side effects &amp; audit

`brand_created`/`brand_updated`/`brand_deactivated`,
`device_model_created`/`device_model_updated`/
`device_model_deactivated` — each wrapped in its own `DB::transaction`
with the write + audit atomic. Feeds: intake form brand→model cascade,
job-sheet list device column, checklist brand scope, export columns.

## Findings &amp; gaps

| # | Severity | Finding |
|---|---|---|
| RP1 | — | (shared) **Resolved** — `permissions` forwarded to `DataTable` on the brands/models lists → `export.view` icons render; server `repair.export` path was already wired. See job-sheets.md |
| RP7 | info | Brand duplicates are app-checked (not `TenantRule::unique`) — a race between two creates hits the DB unique index as a 500, not a 422. Model create has no app-side dup check at all (same 500 surface). No `updated` audit diff granularity issues; `models` picker endpoint returns all rows unpaginated (fine at catalog sizes) |
