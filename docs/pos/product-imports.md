# Product Imports

> Bulk-loading tools on the Products page — Import Products (live) and
> Import Opening Stock (placeholder).

**Status:** draft
**Navigation:** Sidebar → Products → Import Products / Import Opening
Stock
**Frontend:** `resources/js/modules/posbot/products/ImportProductPage.jsx`
· `ImportOpeningStockPage.jsx`
**Permissions:** `products.import` (tab visible) ·
`products.import_opening_stock` (stock tab)
**Scope:** Imported rows are created in the **current company** — lookup
names (category, brand, unit, supplier, warranty_policy) must match
existing rows in that company.

---

## Purpose & Scope

**Purpose.** Bulk-create products — and post opening stock — from a
CSV/Excel file instead of typing records one at a time, with validation
and a results report for every run.

**In scope**

- The Import Products tab — file rules, options (`dry_run`,
  `skip_errors`, `update_existing`), the two-step upload flow and the
  results panel
- The Import Opening Stock tab
- Commit behavior — all-or-nothing by default, partial commit only when
  `skip_errors` is on — and every row-level error the importer reports

**Out of scope**

- Creating or editing one product manually — [products.md](products.md)
- The per-product opening-stock entry form — [opening-stock.md](opening-stock.md)

## Import Products

Bulk-creates product master data from Excel/CSV — **new products only**,
never updates existing rows and never sets stock or variants.

### File rules (from the on-page instructions)

- `.xlsx`, `.xls`, `.csv` — max 10 MB, click-to-browse or drag & drop.
- Use the exact column headers from the **Download Template** button
  (`GET api/products/import-template`).
- Lookup columns must match existing names in the current company.
- Booleans accept `yes/no`, `true/false`, `1/0`.
- Blank SKU → auto-generated.
- Opening stock and variants are **not** imported here.

### Options

- **Skip rows with errors** (default on) — bad rows are collected into
  the error table instead of aborting the file.
- **File has a header row** (default on).

### Two-step flow

1. **Preview** — `POST api/products/import-preview` (multipart: `file`,
   `skip_errors`, `has_header`). Returns a summary **without saving**;
   the banner reads "Preview does not save products."
2. **Import Products** — `POST api/products/import`, same payload, writes
   rows. On failure the response can still carry a partial `summary`
   which the page renders.

### Results panel

Four stat cards — **Total Rows / Created / Skipped / Failed** — then two
tables: **Created Products** (SKU, name) and **Errors** (row #, SKU,
message). Both render through the shared `DataTable` (local paging, no
search/export). Reset clears the file and results.

## Import Opening Stock

`ImportOpeningStockPage` is currently a **placeholder** — title and
description render with a "Opening stock import tool coming soon." card.
The tab already requires `products.import_opening_stock`. Until shipped,
opening stock goes in per-product through the Opening Stock row action on
the product list.

## Errors — Product Imports

Every failure path across upload, preview and commit. The import is
**create-only** — it never updates existing products.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| No file | preview/import with nothing picked | "Please select a file first." |
| Preview warnings | `summary.errors` non-empty | "Preview found validation issues. Review the errors below." + per-row table |
| Zero-created commit | `created = 0` | warning toast "No products were created." |

### Upload validation 422s (`ProductImportRequest`)

| Rule | Message |
|---|---|
| `file` required | "Please upload a file to import." |
| `mimes:xlsx,xls,csv,txt` | "Only .xlsx, .xls, and .csv files are supported." |
| `max:10240` | "The file may not be larger than 10MB." |

### File-level 422s

- "Failed to read the uploaded file: {reason}" — corrupt/non-tabular
  file, unreadable sheet; from both `import-preview` and `import`.
- "Import exceeds the 5000 row limit — split the file and retry." —
  `MAX_IMPORT_ROWS`.
- Empty file (no data rows after blank-row filtering) — all rows
  filtered out → `No products were created.`

### Per-row errors (in `summary.errors[]`, keyed by row number + SKU)

| Message | Cause |
|---|---|
| "Product name is required." / "…may not be greater than 255 characters." | blank or overlong name |
| "SKU may not be greater than 255 characters." / barcode same | bounds |
| "Type must be one of: physical, service, assembly, digital." | `type` outside `VALID_TYPES` |
| "Tax class must be one of: standard, zero_rated, exempt." | `tax_class` |
| "Age restriction must be one of: none, 18_plus, 21_plus, prescription." | `age_restriction` |
| "{Field} must be a numeric value." / "…greater than or equal to 0." | cost/profit/price/reorder fields |
| "Supplier \"{name}\" was not found for the current company." | supplier not auto-created — must exist |
| "Warranty policy \"{name}\" was not found for the current company." | warranty must exist |
| `__errors` from `mapRow` | a lookup the importer can't auto-create |
| "SKU \"…\" already exists for the current company." | DB conflict (company-scoped) |
| "SKU \"…\" is duplicated within the import file." | in-file dupe |
| "Barcode \"…\" already exists / is duplicated within the import file." | same pair |
| "Product \"{name}\" already exists / is duplicated within the import file." | name dupe (company-scoped) |
| "A product with this SKU or barcode already exists." | `Product::create` hit the `(company_id, sku)` or `(company_id, barcode_live)` unique index — the row-level dupe pre-check lost a race with a concurrent write |
| "Failed to create product." | `Product::create` threw any other error inside the transaction — real exception is logged server-side only |

### Commit behavior (`skip_errors` toggle)

- **Off (default):** the whole batch runs in **one transaction** —
  processing stops at the first failing row and *everything* rolls back:
  products already created in the run, plus any auto-created
  category/brand/unit lookups. The response is 422 with
  `summary.rolled_back = true`, `created = 0`, and the message names the
  failing row: "Import rolled back — no products were created. Row {n}:
  {reason}". Nothing partial is ever left behind.
- **On:** partial commit is the explicitly requested semantics — bad
  rows are counted in `failed`/`errors[]`, good rows continue and
  commit individually.
- Response is **422 only when `created = 0 && failed > 0`** — the
  message carries the first error reason. Partial success (skip-errors
  mode only) returns 200 with "Import completed: N product(s) created.
  M row(s) had errors."
- `import-preview` runs the same pipeline as a dry run — identical
  `errors[]` with nothing persisted.
- Blank `sku` auto-generates `PRD-####`; category/brand/unit names are
  **auto-created** if absent — supplier and warranty are not.

### 403 errors

`api/products/import*`, `import-preview`, `import-template` all map to
`products.import` — a user with `products.create` but not `.import`
sees the tab and gets 403 on every action. The template download is
gated too.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/products/import-template` | Blank template download |
| `POST api/products/import-preview` | Validate + summarize, no writes |
| `POST api/products/import` | Create products |

## Related pages

[Products](products.md) · [Product Lookups](product-lookups.md) (the
names your lookup columns must match).
