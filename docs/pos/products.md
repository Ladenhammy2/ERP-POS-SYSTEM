# Products

> The product catalog — everything that can be sold, purchased, stocked,
> or quoted. This page is a tabbed shell: the product list plus all the
> lookup tables (categories, brands, units, variations, warranties, tax
> rates) and the two CSV importers.

**Status:** draft
**Navigation:** Sidebar → Products
**Key:** `pos.products`
**Frontend:** `resources/js/modules/posbot/products/` —
`ProductsPage.jsx` (tab shell) · `AllProductsPage.jsx` (list) ·
`CreateProductPage.jsx` / `EditProductPage.jsx` · `ViewProductPage.jsx` ·
`OpeningStockPage.jsx` · `Import*Page.jsx` · satellite pages per tab
**List endpoint:** `api/products`
**Scope:** Company scoped. Products are master data — shared across
branches (branch-restricted users still see them); only **stock
quantities** are per-branch.

---

## Purpose & Scope

**Purpose.** Manage the product catalog — the product list, the
create/edit product form (simple, batch-tracked and variant products), the
read-only product view, and the tab shell that hosts the supporting
lookups and imports.

**In scope**

- The permission-gated tab row: All Products plus the lookup and import
  tabs hosted on this page
- The All Products list — columns, search, filters, export, delete
- Create / Edit Product — every field group, batch & expiry settings,
  variant generation, warranty link
- View Product — the read-only detail
- Delete rules — usage checks and the transactional-reference guard

**Out of scope**

- The lookup entities' own CRUD — [product-lookups.md](product-lookups.md)
- Bulk product import — [product-imports.md](product-imports.md)
- Initial stock quantities — [opening-stock.md](opening-stock.md)
- Barcode label printing — [print-labels.md](print-labels.md)

## Tab shell

`ProductsPage` renders one row of permission-gated tabs:

| Tab | Permission | Page |
|---|---|---|
| All Products | `products.manage` | product list (below) |
| Categories | `product_categories.manage` | `ProductCategoryPage` |
| Brands | `product_brands.manage` | `ProductBrandPage` |
| Variations | `product_variations.manage` | `ProductVariationPage` |
| Units | `product_units.manage` | `ProductUnitsPage` |
| Warranties | `product_warranties.manage` | `ProductWarrantyPage` |
| Tax Rates | `tax_rates.manage` | `TaxRatesPage` |
| Import Products | `products.import` | `ImportProductPage` |
| Import Opening Stock | `products.import_opening_stock` | `ImportOpeningStockPage` |

Header **Add Product** shows on the All Products tab with
`products.create`.

## All Products list

`useServerTable('api/products', defaultSort 'name' asc)` — server-side
search/sort/paginate, exportable as `all-products`.

**Columns:** Product (image thumb + name + SKU) · **Type** badge
(Physical blue / Service amber / Assembly purple / Digital teal) ·
Category · Brand · Cost · Retail Price · Wholesale (default currency) ·
**Stock** — qty from `master_product_stock`, "Not tracked" when
`track_stock` off; label reads "(Filtered)" vs "(All Locations)" ·
**Branches** — comma-list of branches holding stock / "No stock" /
"Not tracked" · Status (Active/Inactive).

**Toolbar:** location `AsyncSelect` (`api/branches/search`, "All
Locations" default) — choosing a branch sends `branch_id` so the Stock
column shows that branch's quantity.

**Filters:** Type (4 types) · Status (Active/Inactive).
**Search:** name, SKU, barcode, category, brand, supplier.

**Row actions:**

| Action | Permission | Effect |
|---|---|---|
| View | `products.view` | Product Details page |
| Opening Stock | `products.opening_stock` | Opening Stock page for this product |
| Stock Movement | `products.stock_movement` | Movement ledger for this product |
| Print Labels | `label.view` **and** Labels module enabled | queues product via `sessionStorage['labels:queue']` → `pos.labels` |
| Edit | `products.edit` | Edit form |
| Delete | `products.delete` | confirm → `DELETE api/products/{id}` |

## Create / Edit Product

Six numbered `FormSection`s (`POST api/products` /
`PUT api/products/{id}`; SKU preview `api/products/next-sku`).

**1. Basic Information** — Name* · SKU (ro, auto) · Barcode + symbology
(Code 128 auto / EAN-13 / UPC-A / Code 39; Labels module can add more via
`labels/api/meta`) · **Type** tiles (Physical / Service / Assembly /
Digital) · Category, Brand (`api/product-categories|brands/search`) ·
Description · Image URL.

**2. Pricing & Tax** — Cost Price · Tax Class (Standard / Zero-Rated /
Exempt) · Default Tax Rate (`api/tax-rates/search`) · **Tax Type**
(inclusive/exclusive — sets `tax_inclusive`) · Retail Profit % →
**Selling Price auto-calc** `cost × (1 + pct/100)` · Wholesale Profit % →
Wholesale Price auto-calc. Defaults seeded from
`settings.default_retail_profit_percent` / `default_wholesale_profit_percent`.

**3. Inventory & Stock** — Track Stock toggle gates: Reorder Level,
Reorder Quantity (integer-only), UOM (`api/product-units/search`), and
three tracking flags — **Lot/Batch**, **Expiry**, **Serial**. These flags
drive FEFO pickers, batch dropdowns, and the expired-stock block on every
sale path.

> **FEFO ordering** — "earliest expiry first" sorts dated batches ahead of
> never-expiring ones (`expiry_date IS NULL` before `expiry_date ASC`,
> because plain ASC puts NULLs first — which would FEFO undated stock
> *before* tomorrow-expiring stock). Applies to sale completion, proforma/
> quotation convert, stock-adjustment FIFO consumption, and every batch
> picker dropdown.

**4. Variants** — "This product has variants" + attribute picker
(`api/product-attributes/options`) generates the full combination matrix:
rows get `{SKU}-1, -2…`, own barcode/cost/profit %, auto-calculated
retail/wholesale prices. **Create posts one product per variant** —
`{Name} (Attr: value, …)` — each a real product row. **Edit** instead
sends `variant_data` on the single product.

**5. POS & Channel** — Sellable on POS · Sellable Online · Fast Key
(quick-grid pin) · Age/Regulatory Restriction (none / 18+ / 21+ /
prescription).

**6. Supplier & Procurement** — Primary Supplier (`SupplierSelect`) ·
Supplier Product Code · Warranty Policy (`api/warranty-policies/search`).

Footer: **Active** toggle + Cancel / Create (Update) Product.

## Errors — Create / Edit Product

Every failure path for `POST api/products` and
`PUT api/products/{id}`, from client-side guards to server rejections.
All server errors surface as a toast showing
`err.response.data.message` — Laravel's per-field `errors` bag is **not**
rendered under inputs, so only the first error's message is seen.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Empty name | `!form.name.trim()` in `handleSave` | toast "Product name is required" |
| HTML `required` | name input | browser blocks submit |
| `min="0"` | all price/qty number inputs | browser rejects negatives |
| Integer-only | Reorder Level / Reorder Qty | `blockNonIntegerKeys` + `sanitizeInteger` strip decimals |
| Read-only | SKU, Selling Price, Wholesale Price | can't be typed — auto-generated / auto-calculated |

No client check exists for the image URL, numeric upper bounds, or
field lengths — those rely on the server.

### Form load failures

| Endpoint | Failure | Surface |
|---|---|---|
| `api/products/next-sku` + `api/product-attributes/options` (create) | either fails | "Failed to load form data"; **403 on next-sku when the user lacks `products.create`** — the form can't even open cleanly |
| `api/products/{id}` + attributes (edit) | product deleted, trashed, or another company's | 404 → "Failed to load product data" (`Product` uses `SoftDeletes` + `BelongsToCompany` scope) |
| `api/tax-rates/search` | fails | **silent** — dropdown just shows "No tax" |
| `labels/api/meta` | fails / module off | **silent** — falls back to the static CODE128/EAN-13/UPC-A/Code 39 list |

### 403 Forbidden — permission errors

`CheckPermission` middleware maps `api/products` → `@products`
(CRUD by method). Failing any of these returns
`"You do not have permission to perform this action."` — the body
deliberately omits which code was required.

| Operation | Permission |
|---|---|
| `GET api/products/{id}` (edit form load) | `products.view` |
| `GET api/products/next-sku` | `products.create` |
| `POST api/products` | `products.create` |
| `PUT/PATCH api/products/{id}` | `products.edit` |
| `DELETE api/products/{id}` | `products.delete` |

An **unmapped** route denies with `"Forbidden."` (fail-closed).
`403` on the tenant-scoped FK pickers is impossible — `TenantRule`
fails them as validation errors instead.

### 422 Validation errors (server)

Only **name** is required; everything else is `nullable` but
constrained when present:

| Field | Rule | Error message |
|---|---|---|
| `name` | required, string, ≤255 | "The name field is required." / "may not be greater than 255 characters." |
| `sku` | ≤64, **unique per company** | "The sku has already been taken." *(controller pre-check backed by the `(company_id, sku)` unique index)* |
| `barcode` | ≤64, **unique per company** | "The barcode has already been taken." *(controller pre-check backed by the `(company_id, barcode_live)` unique index — `barcode_live` is a generated column: barcode while live, NULL once trashed, so a duplicate lets one product's scan ring up another is impossible and deleted products free their barcode)* |
| `barcode_type` | `CODE128\|EAN13\|UPCA\|CODE39` | "The selected barcode type is invalid." |
| `type` | `physical\|service\|assembly\|digital` | "The selected type is invalid." |
| `category_id` / `brand_id` / `unit_id` / `supplier_id` / `warranty_policy_id` | `TenantRule::exists` | "The selected … is invalid." — covers nonexistent **and other companies'** rows (fail-closed) |
| `tax_rate_id` | tenant exists **and `is_active`** | "The selected tax rate id is invalid." — inactive rates rejected too |
| `description` | ≤5000 | "may not be greater than 5000 characters." |
| `image` | valid URL, http/https only, ≤2048 | "must be a valid URL." / "must start with one of the following: https://, http://." — free text rejected (XSS-safe `<img>` src) |
| `cost_price` / `selling_price` / `wholesale_price` | numeric, 0 – 99,999,999.9999 | "must be a number." / "must be at least 0." / "may not be greater than…" |
| `retail_profit_percent` / `wholesale_profit_percent` | numeric, 0 – 99,999.9999 | same numeric/min/max messages |
| `tax_class` | `standard\|zero_rated\|exempt` | invalid |
| `tax_type` | `inclusive\|exclusive` | invalid |
| `track_stock`, `lot_batch_tracking`, `expiry_tracking`, `serial_tracking`, `has_variants`, `sellable_pos`, `sellable_online`, `fast_key`, `is_active`, `tax_inclusive` | boolean | "must be true or false." |
| `reorder_level` / `reorder_quantity` | numeric, 0 – 99,999,999.9999 | numeric/min/max |
| `wholesale_tiers` | array ≤20 rows, each ≤10 keys | "must be an array." / "may not have more than…" |
| `variant_data` | array ≤100; `*.sku`/`*.barcode` ≤64; `*.attributes` ≤20 each ≤10; `*.cost_price`/`*.retail_price`/`*.wholesale_price` numeric ≥0 | per-path messages |
| `modifiers` | array ≤50, each ≤15 keys | array/max |
| `age_restriction` | `none\|18_plus\|21_plus\|prescription` | invalid |
| `supplier_product_code` | ≤255 | max |

On **update**, the barcode/SKU uniqueness checks exclude the product
itself (`whereKeyNot`) — keeping the same values never false-fires.

### Business-rule 422s

- **Delete (same page family):** `"Cannot delete item, it has stock
  record data."` — when the product has sale items, received PO items,
  opening stock rows, adjustment items, or any current stock. Deactivate
  via the Active toggle instead.

### Variant-create partial failure (create only)

With **Has Variants** on, the form loops `POST api/products` **once per
variant row — not wrapped in a transaction**. If row 3 of 5 fails
(e.g. its auto-SKU `{SKU}-3` or a typed barcode collides), variants 1–2
**remain created**, the loop aborts, and the toast shows only that
row's error. Clean up the orphans manually (they're real products on
the list).

### Other failures

- **404** on update — product deleted or trashed between load and save.
- **Race on SKU/barcode** — two simultaneous creates/updates can both
  pass the pre-check; the loser then hits the `(company_id, sku)` or
  `(company_id, barcode_live)` unique index. `ProductController`
  catches that `QueryException`, maps the failing index back to its
  field, and returns the same friendly **422** — never a raw 500.
  Unrelated DB errors are rethrown untouched.
- **419 / network / 500** — session expiry, server error, or offline →
  generic "Failed to create/update product" toast.
- **Audit note** — every success writes an `AuditLog` row inside the
  same transaction as the product write: a rolled-back change leaves
  no audit row, and a failed audit write rolls the change back — no
  commit without an audit trail.

## View Product

Read-only `GET api/products/{id}`: header card (image, name, type +
active badges, description), then four info sections — **Identification**
(SKU, barcode+type, category, brand, unit, supplier, supplier code) ·
**Pricing** (cost, **Weighted Avg Cost**, profit %s, retail/wholesale
prices, tax class/rate/inclusive) · **Inventory** (track stock, current +
opening qty, reorder levels, the three tracking flags) · **Sales &
Warranty** (POS/online/fast-key badges, age restriction, warranty). A
Variants table (combination, SKU, barcode, prices, stock) appears when
`has_variants`. Header action: Edit Product.

## Rules & edge cases

- **Selling/wholesale prices are derived**, not typed — change cost or
  profit % and they recompute; the company's default profit %s prefill.
- Products are **shared masters**: branch-restricted users see the full
  catalog; only stock quantities respect branch scope (location selector).
- `track_stock` off → service/digital items sell with no inventory checks.
- Lot/batch + expiry flags are what activate FEFO and the expired-stock
  422 on sale paths — see `BatchExpiryPolicy`.
- Delete is a hard confirm; products on documents should be deactivated
  (Active toggle) rather than deleted.
- Variants on create = separate products; on edit = `variant_data` on the
  parent — a deliberate asymmetry in the form behavior.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/products` | List (supports `branch_id` stock filter) |
| `GET api/products/next-sku` | SKU preview |
| `POST / PUT / DELETE api/products[/{id}]` | CRUD |
| `GET api/products/{id}` | Detail |
| `api/product-categories|brands|units|attributes/search|options` | Pickers |
| `api/tax-rates/search`, `api/warranty-policies/search`, `api/suppliers/search` | Pickers |
| `labels/api/meta` | Extra barcode types when Labels enabled |

## Related pages

[Sales](sales.md) · [POS Terminal](pos-terminal.md) (catalog) ·
[Quotations](quotations.md) / [Proformas](proformas.md) (product picker).
Opening Stock, Stock Movement, Categories/Brands/Units/Variations/
Warranties, Tax Rates and the two Import tabs are separate docs.
