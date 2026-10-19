# Product Lookups

> The six lookup tabs inside Products — Categories, Brands, Variations,
> Units, Warranties, Tax Rates. Each is a self-contained CRUD list with a
> modal form; all feed pickers on the product form and the sale screens.

**Status:** draft
**Navigation:** Sidebar → Products → (tab)
**Key:** `pos.products` (tab arg)
**Frontend:** `resources/js/modules/posbot/products/` —
`ProductCategoryPage.jsx` · `ProductBrandPage.jsx` ·
`ProductVariationPage.jsx` · `ProductUnitsPage.jsx` ·
`ProductWarrantyPage.jsx` · `TaxRatesPage.jsx`
**Scope:** Company scoped. These are master data — shared across branches
like products themselves; the Branch filter on these lists scopes any
branch-tagged rows but the pickers are company-wide.

Every tab follows the same pattern: `useServerTable` list (default sort
`sort_order asc` where present), **Add** button (`{ns}.create`), row
**Edit** (`{ns}.edit`) / **Delete** (`{ns}.delete` → confirm dialog), and a
`Modal` form. Status filter (Active/Inactive) on every tab; most also
carry `BRANCH_FILTER`.

---

## Purpose & Scope

**Purpose.** Manage the supporting taxonomies every product depends on —
categories, brands, variations (attributes), units, warranty policies and
tax rates — each hosted as a tab inside the Products page.

**In scope**

- All six lookup tabs: list, create/edit modal, activate/deactivate,
  delete
- Lookup-specific rules — category parent/cycle validation, attribute
  values, tax-group component sync, warranty period/scope fields
- Usage-checked deletes (a lookup in use cannot be removed) and the
  cases where delete is deliberately unchecked (attribute values)

**Out of scope**

- Products themselves — [products.md](products.md)
- Bulk import of products or stock — [product-imports.md](product-imports.md)

## Categories — `api/product-categories`

Tab permission: `product_categories.manage`; actions use
`product_categories.create|edit|delete`.

**Columns:** Name (color dot + emoji icon) · Code · Parent · Description ·
Order · Status. Export `product-categories`.

**Form** (Add/Edit Category, 2xl modal):
- *Basic Information* — **Name\*** · Code · Sort Order · Description.
- *Hierarchy & Appearance* — **Parent Category** (`AsyncSelect`
  `api/product-categories/search`, "None (Top-level)"; `exclude_id` =
  self when editing so a category can't parent itself) · Icon (emoji or
  name — rendered verbatim in the list) · Color (swatch picker + hex
  field, default `#6366f1`).
- Active toggle.

Categories are hierarchical — `parent_id` drives the Parent column and
nested pickers elsewhere.

## Brands — `api/product-brands`

Tab permission: `product_brands.manage`; actions `product_brands.*`.

**Columns:** Brand (logo thumb or Tag icon) · Code · Country · Website
(rendered as a "Visit" external link) · Order · Status.
Export `product-brands`.

**Form:**
- *Basic Information* — **Name\*** · Code · Sort Order · Description.
- *Contact & Origin* — Country · Website (URL) · **Logo URL** (remote
  image, shown as the list thumb and in pickers).
- Active toggle.

## Variations (Attributes) — `api/product-attributes`

Tab permission: `product_variations.manage`; actions
`product_variations.*`. This is the lookup that powers the product
**variant matrix** — each attribute (e.g. "Size") carries a list of
values that `CreateProductPage` cross-multiplies into SKUs.

**Columns:** Attribute Name · **Display Type** badge (Buttons /
Swatches / Dropdown / Radio) · Values/Options · **Usage** (value count) ·
Status.

**Row actions:** Edit · **Duplicate** (`POST
api/product-attributes/{id}/duplicate` — clones attribute + all values) ·
Delete — **type-to-confirm**: the dialog requires typing the attribute
name exactly before Delete enables (strongest confirm in the module).

**Form:**
- *General Settings* — **Attribute Title\*** · Public Label (shown on
  receipts/POS) · **POS Control Style** tile picker — `buttons` (short
  lists like S/M/L) · `swatches` (adds a per-value color picker) ·
  `dropdown` (long lists) · `radio` — with a live hint under the tiles ·
  Sort Order · Active.
- *Values Management* — add/remove rows of **Value Name** · **Color**
  (swatches only) · **Code** (e.g. `S`) — the combination engine reads
  `value`/`code` and only `is_active` values.

## Units — `api/product-units`

Tab permission: `product_units.manage`; actions `product_units.*`.

**Columns:** Unit Name · Code · **Base Unit** · **Conversion** · Order ·
Status.

**Form:** **Unit Name\*** · **Short Name\*** (e.g. `kg`, `pcs`) · Code ·
Description · Base Unit (parent UOM) · **Conversion Factor** (how many
base units make one of this unit — drives quantity math wherever units
convert) · Sort Order · Active.

## Warranty Policies — `api/warranty-policies`

Tab permission: `product_warranties.manage`; actions
`product_warranties.*`. Attach via the product form's Warranty Policy
picker; `display_name`/`terms` are what print on receipts.

**Columns:** Policy Name · **Type** badge (Manufacturer blue / Store
green / Extended amber) · Duration (`N Days/Months/Years`) · Coverage
(chips: Parts / Labor / Replacement / Accidental) · **Pricing** ("Free" /
fixed amount / `+x%`) · Status.

**Form:**
- *Policy* — **Policy Name\*** · **Display Name on Receipt** · Type tiles
  (manufacturer = vendor-handled, store = serviced in-house, extended =
  paid add-on at checkout) · Sort Order · **Duration Value\*** + **Unit**
  (days/months/years) · **Coverage Scope** multi-toggle.
- *Terms & Pricing* — Terms & Conditions (printed/emailed) · **Pricing
  Type** (None/Fixed Price/Percentage of Item Price) + value field ·
  **Requires Serial** (only meaningful on serial-tracked products) ·
  Active.

## Tax Rates — `api/tax-rates`

Tab permission: `tax_rates.manage`; actions `tax_rates.*`. Feeds the
product Default Tax Rate and the sale/quote/proforma Order Tax pickers.

**Columns:** Name · Rate · **Type** (Rate / Group) · **Products**
(usage count) · Status. Filterable by Type (Rates/Groups) + Status.

**Form:** **Name\*** · **Rate (%)**\* 0–100 · **Tax Group** toggle — when
on, Rate is disabled and **derived as the sum** of the checked Component
Rates (checkbox list of active regular rates; empty state tells you to
create a regular rate first) · Active.

**Rules:** groups contain regular rates only (no nested groups); deleting
a rate in use is what the Products count warns about.

## Errors — all lookup tabs

Every tab shares the same failure model; per-lookup specifics follow.

**Shared model:**

- Errors surface as a toast of `err.response.data.message` — the
  per-field `errors` bag is **not** rendered under inputs (Tax Rates is
  the one exception: it extracts `errors`' first message, so its toasts
  are field-accurate).
- **403** → `"You do not have permission to perform this action."`
  (`CheckPermission`, `@ns` CRUD mapping below) or `"Forbidden."` on an
  unmapped route (fail-closed). The `*/search` and `*/lookup` pickers
  are mapped `null` — any authenticated user.
- **404** on edit/delete of a row that was deleted in another tab or
  belongs to another company (`BelongsToCompany` scope on route-model
  binding).
- **All deletes are hard deletes** — none of the six models use
  `SoftDeletes`. There is no undo and nothing lands in the Recycle Bin.
- **Deletes are usage-checked** — every lookup's `destroy` refuses with
  a 422 when products still reference it (`withTrashed()` — a product
  in the Recycle Bin still counts, since its FK would be stripped too).
  Categories also refuse when they have children. Only genuinely-unused
  lookups can be deleted; `is_active=false` is the retirement path for
  in-use rows. Historical `sale_items`/header `tax_rate_id` references
  deliberately do **not** block tax-rate deletion — snapshots must not
  prevent retiring a rate.
- 419 / 500 / network failure → the generic
  `"Failed to save|delete {lookup}"` toast.

### Categories

| Error | Trigger | Message |
|---|---|---|
| Client | empty name | "Name is required" |
| 403 | missing `product_categories.create\|edit\|delete` | generic permission body |
| 422 | `name` required ≤255 | "The name field is required." |
| 422 | `code`/`icon` >100/`color` >50 | max messages |
| 422 | `parent_id` — `TenantRule::exists('product_categories')` | "The selected parent id is invalid." — nonexistent **or another company's** category |
| 422 | `sort_order` non-integer / <0 | integer / min |

| 422 | `parent_id` = the category itself | "A category cannot be its own parent." — server-side (`assertNoParentCycle`) |
| 422 | `parent_id` = a descendant of the category | "A category cannot be moved under its own descendant." — the ancestor chain is walked with a visited-set |
| 422 | `parent_id` already inside a legacy cycle | "The selected parent belongs to a circular category chain." |
| **422 (delete)** | any product — including trashed — references the category | "Cannot delete a category that is in use by products" |
| **422 (delete)** | the category has children | "Cannot delete a category that has child categories" |

- **Self-parent/cycle guards are server-side** — `exclude_id` still
  hides the row from its own Parent picker, and
  `assertNoParentCycle()` now rejects `parent_id = self`, reparenting
  under a descendant, and any parent already inside a circular chain —
  matching the expense-category rule.
- `slug` is regenerated from `name` on every save — rename moves the
  slug silently.

### Brands

| Error | Trigger | Message |
|---|---|---|
| Client | empty name | "Name is required" |
| 403 | missing `product_brands.*` | generic |
| 422 | `name` required ≤255 · `code`/`country` ≤100 · `description`/`logo`/`website` ≤255 · `sort_order` int ≥0 | per-rule |
| **422 (delete)** | any product — including trashed — references the brand | "Cannot delete a brand that is in use by products" |

- `logo`/`website` are **plain `string` fields** — unlike the product
  image rule they are *not* URL-validated; any text saves (and a
  non-URL logo renders a broken thumb, not an error).

### Variations (Attributes)

| Error | Trigger | Message |
|---|---|---|
| Client | empty attribute name | "Attribute name is required" |
| Client | no value rows | "At least one value is required" |
| Client | delete confirm name mismatch | "Name does not match. Please type the exact attribute name." |
| 403 | missing `product_variations.*` (`create` also gates **Duplicate**) | generic |
| 422 | `name` required ≤255 · `display_type` **required** `buttons\|swatches\|dropdown\|radio` · `values.*.value` required ≤255 · `values.*.code` ≤100 · `values.*.color_hex` ≤20 · `category_filter.*` integer | per-rule |

- Store/update run inside `DB::transaction` — a mid-save failure rolls
  the whole attribute + values back (no partial value sets).
- On update, values absent from `values[]` are **deleted in-place** —
  removing a row in the form destroys the value row permanently, same
  transaction. This is safe **without** a usage check (unlike tax-group
  components): nothing references `product_attribute_values` — its only
  inbound FK is the parent attribute's cascade. Generated "variants"
  are standalone products whose names embed the value as plain text at
  creation time, so deleting a value can never corrupt them. To retire
  a value from *future* combinations instead, set `is_active=false` —
  the combination engine only reads active values.
- The type-to-confirm delete is client-side only — the API deletes
  unconditionally once `product_variations.delete` passes.
- **Duplicate** (`POST {id}/duplicate`, `product_variations.create`)
  appends `" (Copy)"` — duplicating twice yields "X (Copy) (Copy)",
  never an error; there is no name-uniqueness check anywhere.

### Units

| Error | Trigger | Message |
|---|---|---|
| Client | empty name / empty short name | "Name is required" / "Short name is required" |
| 403 | missing `product_units.*` | generic |
| 422 | `name` required ≤255 · `short_name` **required** ≤50 · `code`/`base_unit` ≤100/≤255 · `conversion_factor` numeric ≥0 | per-rule |
| **422 (delete)** | any product — including trashed — references the unit | "Cannot delete a unit that is in use by products" |

- `base_unit` is a free **string** (max 255), not an FK — a typo'd
  base unit name saves fine and conversion math just won't chain.

### Warranty Policies

| Error | Trigger | Message |
|---|---|---|
| Client | empty policy name | "Policy name is required" |
| 403 | caller lacks the method's `product_warranties.*` permission | generic |
| 422 | `name` required ≤255 · `type` **required** `manufacturer\|store\|extended` · `duration_value` **required** int ≥1 · `duration_unit` **required** `days\|months\|years` | per-rule |
| 422 | `coverage_scope.*` must be `parts_only\|labor_only\|full_replacement\|accidental_damage` · `pricing_type` `none\|fixed\|percentage` · `pricing_value` numeric ≥0 | per-rule |
| **422 (delete)** | any product — including trashed — references the policy | "Cannot delete a warranty policy that is in use by products" |

- **One namespace:** tab, buttons, and API all gate on
  `product_warranties.*` — the route maps `@product_warranties`. The
  legacy `warranty.*` codes were remapped by
  `2026_12_12_000000_remap_warranty_permissions_to_product_warranties`
  (role grants moved, legacy rows deleted, seeder no longer emits
  them). A user needs the `product_warranties.*` grant only.
- `type`, `duration_value`, `duration_unit` are required server-side
  but defaulted in the form (`store`, `12`, `months`) — a user can't
  realistically trip them through the UI; `parseInt||1` also forces
  duration ≥1 client-side.
- `pricing_type: 'none'` nulls `pricing_value` before submit; a
  `fixed`/`percentage` type with an empty value passes as `null`.

### Tax Rates

The richest rule set of the six — plus the only page that reads the
`errors` bag (toasts show the real field message).

| Error | Trigger | Message |
|---|---|---|
| Client | empty name | "Name is required" |
| Client | component options fetch fails | **silent** — checkbox list renders empty |
| 403 | missing `tax_rates.*` | generic |
| 422 | `name` required ≤255 · `rate` required numeric 0–100 | per-rule |
| 422 | `sub_tax_ids.*` `TenantRule::exists('tax_rates')` | invalid — foreign-company or deleted rate |
| **422 group** | `is_group` + empty `sub_tax_ids` | "A tax group needs at least one component rate." |
| **422 group** | a component is itself a group, or the group lists itself | "Components must be regular (non-group) rates and cannot include the group itself." |
| **422 group (update)** | making a group out of a rate already composed into another group | "This rate is a component of a tax group and cannot become a group itself." |
| **422 (delete)** | deleting a rate that is a group component | "This rate is a component of a tax group. Remove it from the group first." |
| **422 (delete)** | any product — including trashed — uses the rate as its default | "Cannot delete a tax rate that is in use by products. Reassign products or deactivate the rate instead." |

- A group's headline `rate` is **rewritten server-side** to
  `effectiveRate()` (sum of components) on every save — the form's
  derived sum and any crafted `rate` are overridden alike.
- Untoggling `is_group` detaches all components (`subTaxes()->detach()`).
- Deleting a rate that *products* use as their default blocks with a
  422 like the other lookups — but `sale_items`/header `tax_rate_id`
  references deliberately do **not** block: those columns are snapshot
  provenance (`nullOnDelete`), and historical documents must never
  prevent retiring a rate.

## API endpoints

| Lookup | List | Picker used by other pages |
|---|---|---|
| Categories | `api/product-categories` | `api/product-categories/search` |
| Brands | `api/product-brands` | `api/product-brands/search` |
| Attributes | `api/product-attributes` | `api/product-attributes/options` |
| Units | `api/product-units` | `api/product-units/search` |
| Warranties | `api/warranty-policies` | `api/warranty-policies/search` |
| Tax rates | `api/tax-rates` | `api/tax-rates/search` |

All support `GET/{id}` detail, `POST`, `PUT`, `DELETE`; attributes also
`POST {id}/duplicate`.

## Related pages

[Products](products.md) (the shell these tabs live in, and the form they
feed) · [Product Imports](product-imports.md).
