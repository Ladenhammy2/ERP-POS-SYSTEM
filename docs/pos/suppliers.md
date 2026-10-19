# Suppliers

> Supplier master data — the people and businesses you buy from.
> Drives purchases, expense payees, opening balances, and supplier
> ledgers; includes an Excel/CSV importer.

**Status:** draft
**Navigation:** Sidebar → Suppliers
**Key:** `pos.suppliers` (+ `.create` `.edit`)
**Frontend:** `resources/js/modules/posbot/supplier/` —
`SupplierPage.jsx` (list) · `CreateSupplierPage.jsx` ·
`EditSupplierPage.jsx` · `ImportSupplierPage.jsx` (tab)
**List endpoint:** `api/suppliers` · sort `name` asc · export `suppliers`
**Permissions:** `suppliers.manage` (nav) · `.view` `.create` `.edit`
`.delete` `.import`
**Scope:** Company-scoped **shared master** — like products, suppliers
are not restricted to a branch (`branchScopeIncludesSharedRows` keeps
company rows visible to branch users); the list carries a branch filter
for reporting but the records themselves are company-wide.

---

## Purpose & Scope

**Purpose.** Maintain supplier master records — the parties you buy from —
including their opening balances, active status, and bulk import.

**In scope**

- The suppliers list — columns, search, filters, export
- Create / edit supplier — contact details, opening balance, `is_active`
- The Import Suppliers tab — file rules and results
- Delete rules — the usage check and what happens to existing purchase
  references
- What deactivating a supplier does (blocked on new POs, still payable)

**Out of scope**

- Purchase orders and receiving — [purchases.md](purchases.md)
- Supplier payment analysis — [reports-parties.md](reports-parties.md)

## List page

Two tabs — **All Suppliers** (`suppliers.view`) and **Import Suppliers**
(`suppliers.import`, embeds `ImportSupplierPage`). Header **Add
Supplier** button (`suppliers.create`).

**Columns:**

| Column | Notes |
|---|---|
| Supplier Name | type icon (Building2 / User), `#code` beside the name, contact person under it |
| Type | `business` blue badge / `individual` grey |
| Phone · Email · City | `—` when empty |
| Lead Time | `N days` |
| Balance | `opening_balance`, default currency formatting |
| Status | Active green / Inactive grey (`is_active`) |

**Filters:** Branch · Type (individual/business) · Status. Search: name,
code, contact. Export `suppliers`.

**Row actions:** Edit (`suppliers.edit`) · Delete (`suppliers.delete`,
standard `DeleteConfirmation` — no recycle-bin staging).

## Create / Edit Supplier

`POST api/suppliers` / `PUT api/suppliers/{id}`; code preview
`GET api/suppliers/next-code` on create. Only **Supplier Name\*** is
required. Code is read-only and auto-generated. Three sections:

- **Supplier Information** — Name\* · Code (ro) · **Type** tiles
  (Individual / Business) · Contact Person · Website · Tax Number ·
  Registration Number.
- **Contact Details** — Email · Phone · Address · City · State · Postal
  Code · Country. (`alt_phone` is in the payload/state but the form
  does not render a field for it.)
- **Financial & Operations** — **Opening Balance** (seeded payable,
  feeds the supplier ledger) · Bank Name · Bank Account · **Lead Time
  (Days)** (drives purchase-order expectations) · Payment Terms (free
  text, e.g. "Net 30") · Notes · **Active** checkbox.

Edit loads `GET api/suppliers/{id}` and posts the same shape back.

## Import Suppliers tab

Bulk create-only import (updates are not applied to existing codes):

1. **Download Template** — `GET api/suppliers/import-template`.
2. Rules card — exact headers required; **name** mandatory per row;
   type `individual`/`business`; booleans `yes/no · true/false · 1/0`;
   blank `code` auto-generates.
3. File picker (`.xlsx .xls .csv`, ≤ 10 MB, click or drag-drop) +
   **Skip rows with errors** and **File has a header row** toggles.
4. **Preview** → `POST api/suppliers/import-preview` — validates and
   reports without saving ("Preview does not save suppliers").
   **Import Suppliers** → `POST api/suppliers/import`.
5. Results panel — 4 stat cards (Total Rows / Created / Skipped /
   Failed), **Created Suppliers** table (export `imported-suppliers`),
   and a per-row **Errors** table (row #, code, message; export
   `supplier-import-errors`). Failed imports can still return a summary
   in the error response — it is rendered the same way.

## Rules & edge cases

- **Suppliers are shared masters** — not branch-restricted, so a
  branch-scoped user still sees the full supplier list; only the
  transactional docs (purchases, payments, expenses) filter by branch.
- **Opening balance** is the starting payable — it seeds the supplier
  ledger and the opening entry on supplier reports.
- **Lead time + payment terms** are informational on the supplier but
  surface on purchase orders.
- Supplier codes are **server-generated** (`next-code`) and immutable
  in the UI — the import's blank-code rule relies on the same generator.
- Suppliers feed the **expense payee picker** (linked payee alongside
  free text) — deleting is **usage-checked** (see the Delete section
  below); the intended retirement path is `is_active = false`.
- `alt_phone` exists on the record/API but is not editable in the form.

## Errors — Suppliers

Every failure path across create/edit, delete and the import tab.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Name blank | create/edit | "Supplier name is required" |
| No import file | preview/import with no file picked | "Please select a file first." |
| Edit load failure | `GET api/suppliers/{id}` fails | "Failed to load supplier" — trashed (`SoftDeletes`) or foreign-company row 404s |
| `next-code` failure | picker fails silently | code field just stays empty — code is always server-generated anyway |

### 422 validation errors — create/edit

| Field | Rule |
|---|---|
| `name` | required, ≤255 — the only required field |
| `type` | `individual\|business` |
| `email` | valid email format |
| `phone` / `alt_phone` | ≤50 |
| `website`, `bank_name`, `contact_person`, `tax_number`, `registration_number` | string bounds — **website is not URL-validated** |
| `postal_code` ≤20; `city`/`state`/`country` ≤100; `payment_terms` ≤100; `bank_account` ≤100 | — |
| `opening_balance` | numeric, unbounded (negative allowed) |
| `lead_time_days` | integer ≥0 |
| `is_active` / `notification_opt_out` | boolean |

### 403 errors

| Endpoint | Permission |
|---|---|
| `api/suppliers` CRUD | `suppliers.view/create/edit/delete` via `@suppliers` |
| `api/suppliers/next-code` | `suppliers.create` |
| `api/suppliers/import`, `import-preview`, `import-template` | `suppliers.import` |
| `api/suppliers/search` | ANY of: `suppliers.view/.create/.edit/.reports`, `products.view/.create/.edit`, `purchases.order.view/.create/.edit`, `purchases.receive.view`, `purchases.completed.view`, `pos_reports.purchases/.product_purchase/.product/.purchase_payment` — staff with none of these get 403 |

### 404 errors

- Edit/show of a trashed supplier (`SoftDeletes` — deleted suppliers go
  to the Recycle Bin) or a foreign-company row (`BelongsToCompany`
  binding) → generic 404 → "Failed to load supplier".

### Delete

- `DELETE api/suppliers/{id}` is **usage-checked** — 422 when any of
  these tables (including *trashed* rows) reference the supplier:
  `purchase_orders`, `goods_received_notes`, `expenses` (payee link),
  `products` (default-supplier FK). Message: "Cannot delete a supplier
  that has {usage}. Deactivate it instead…". A clean supplier deletes
  normally and lands in the Recycle Bin (`suppliers` tab).
- Delete on an already-deleted/foreign row → 404 → "Failed to delete supplier".

### Import tab

- Preview failures toast the server message ("Failed to preview file.");
  a valid file with bad rows returns `warnings` — "Preview found
  validation issues. Review the errors below." with per-row errors.
- Commit with zero valid rows → warning toast "No suppliers were
  created."; partial success imports the good rows and reports skips.
- Malformed/non-tabular file → 422 from `SupplierImportController` →
  "Failed to import suppliers." (see product-imports.md for the shared
  parser contract).

### Non-error behaviors

- `code` is always server-generated (`SP-0001…` per company via
  `NumberSequence`) — a client-supplied code is ignored, never an error.
- `branch_id` is stamped from the session on create — not client input.
- `is_active=false` hides the supplier from `api/suppliers/search`
  (pickers) but not from documents already referencing it.
- `search` returns only active suppliers, capped at 100 rows.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET/POST api/suppliers` · `GET/PUT/DELETE api/suppliers/{id}` | List + CRUD |
| `GET api/suppliers/next-code` | Code preview |
| `GET api/suppliers/import-template` | Template download |
| `POST api/suppliers/import-preview` | Validate without saving |
| `POST api/suppliers/import` | Commit import |
| `GET api/suppliers/search` | Pickers (purchase/expense/party) |

## Related pages

[Purchases](purchases.md) (POs + payments to this supplier) ·
[Expenses](expenses.md) (linked payee) ·
[Products](products.md) (preferred supplier field) ·
[Customers](customers.md) (the receivables mirror).
