# Recycle Bin

> Soft-delete recovery for the whole POS module — one screen that
> lists every trashed record by type, with restore and permanent
> delete behind separate permissions.

**Status:** draft
**Navigation:** Sidebar → Recycle Bin
**Key:** `pos.trash`
**Frontend:** `resources/js/modules/posbot/trash/RecycleBinPage.jsx`
**List endpoint:** `api/trash?type={type}` · sort `deleted_at` desc ·
page size 15 · counts `api/trash/counts`
**Permissions:** `recycle_bin.manage` (nav/page) ·
`recycle_bin.restore` · `recycle_bin.delete`
**Scope:** Company + branch scoped — trashed rows come through the
same `BelongsToCompany` scopes as their live listings.

---

## Purpose & Scope

**Purpose.** The safety net for deletions — every soft-deleted POS record
lands here, where it can be restored (with its stock/money side-effects
unwound) or permanently purged when nothing references it.

**In scope**

- The 13 soft-deletable record types and how each displays
- Restore — what comes back and the all-or-nothing side-effect rules per
  type
- Force delete — the irreversible purge and the reference/usage guards
  that block it (sales with returns, referenced products, received POs)
- Restore/force-delete side-effect tables — what stock, payments and
  documents are touched

**Out of scope**

- Deleting records in the first place — each page's own doc
- The audit trail of who deleted what — the Audit Trail page (Account
  sidebar)

## Layout

- **KPI strip** — `Total Deleted` plus a card for each of the first
  five record types (Sales, Products, Customers, Suppliers,
  Quotations), fed by `api/trash/counts`.
- **Type tab bar** — 13 pill tabs, each with a live count badge;
  switching tabs resets to page 1.
- **Table** — one server table driven by `?type=`; export disabled.

## The 13 record types

| Tab | Number column | Date | Extra columns |
|---|---|---|---|
| Sales | `invoice_no` | sale date | Amount, Status |
| Products | `sku` | — | Name |
| Customers | `code` | — | Name |
| Suppliers | `code` | — | Name |
| Quotations | `quote_number` | quote date | Amount, Status |
| Proformas | `proforma_number` | proforma date | Amount, Status |
| Purchases | `po_number` | order date | Amount, Status |
| Expenses | `expense_number` | expense date | Amount, Status |
| Sales Returns | `return_number` | return date | Amount, Status |
| Stock Transfers | `transfer_number` | dispatch date | Status |
| Stock Adjustments | `reference_no` | adjustment date | Status |
| GRNs | `grn_number` | received date | — |
| Opening Stock | `reference_no` | entry date | — |

Every table ends with **Deleted On** (`deleted_at`, datetime) and an
**Actions** column. Search placeholder follows the active type; the
title shows the type's total (`Sales (n)`).

## Actions

| Action | Permission | Effect |
|---|---|---|
| **Restore** | `recycle_bin.restore` | green confirm modal naming the record → `POST api/trash/{type}/{id}/restore` — record returns to its original listing; counts refresh |
| **Delete Permanently** | `recycle_bin.delete` | red warning modal ("This action cannot be undone! … all its related data will be permanently deleted") → `DELETE api/trash/{type}/{id}` |

Both modals show the record's number/name so the user confirms the
right row; both refresh the table and the count badges afterward.

## Rules & edge cases

- **Two permissions, deliberately separate** — a user can be allowed
  to restore without being allowed to destroy. `recycle_bin.manage`
  only opens the page; the buttons render per-action permission.
- Restore returns the record to its source listing exactly (stock
  movements/payments were already reversed or kept by whatever
  soft-deleted it — the bin itself just un-deletes).
- Force delete is final — **no second recycle bin**.
- Only the first five types get KPI cards; all thirteen get tab badges.
- There is **no bulk action** — records are handled one at a time.
- Deleted records still respect company/branch scoping — a restricted
  user only sees bin entries from their accessible branches.
- **Both actions are audited** — restore and force-delete each write an
  `AuditLog` row (module `trash`, actions `restored` /
  `permanently_deleted`) inside the mutation's transaction. The
  force-delete snapshot includes the record + its items — the audit row
  is the only trace that survives a hard delete.

## Errors — Recycle Bin

`TrashController` serves all twelve trash types (`sales`, `products`,
`customers`, `suppliers`, `quotations`, `proformas`, `purchases`,
`expenses`, `sales_returns`, `stock_transfers`, `stock_adjustments`,
`grns`, `opening_stock`). Frontend toasts: "Failed to restore record" / "Failed to
delete record".

### 422 / 404 errors

| Message | Status | Cause |
|---|---|---|
| "Invalid trash type." | 422 | `?type=` not in `TYPE_MAP` — on index, restore, and force-delete |
| "Record not found in trash." | 404 | id not trashed, wrong type, **or scope-hidden**: foreign-company record, missing session company, or restricted user whose accessible branches don't include the record's `branch_id` — scoping failures deliberately return 404, not 403, so no record existence leaks |
| "Cannot restore sale {no} / adjustment {no}: insufficient stock for product {name}…" | 422 | restore stock guard — see *Restore side-effects*; the record stays trashed and the toast shows the reason |
| "Cannot restore: another product already uses this barcode." | 422 | trashed product's barcode was re-taken — see *products* below |

### 403 errors

- `api/trash` → `recycle_bin.view`
- `POST api/trash/{type}/{id}/restore` → `recycle_bin.restore`
- `DELETE api/trash/{type}/{id}` → `recycle_bin.delete`

### Restore side-effects (all-or-nothing, one transaction)

A restore is not just a flag flip — it reverses what the original
delete unwound:

- **sales** — `reDeductSaleStock` re-pulls batch + master stock through
  the guarded `subtractQuantityIfAvailable` (never the zero-clamping
  `subtractQuantity` — that would silently under-deduct and overstate
  inventory). COMPLETED sales also `repostSale` (payment journals
  repost first so `postSale` skips them as external). If stock can no
  longer cover the sale, the restore returns **422** — "Cannot restore
  sale {invoice_no}: insufficient stock for product {name}. Available:
  {n}, Needed: {n}" (batch-level shortages name the batch instead) —
  and the whole transaction rolls back: the sale stays trashed, no
  partial movement is written.
- **purchases** — `reAddPurchaseStock` re-adds received stock (loading
  the trashed GRNs `withTrashed` — they are un-deleted later in the
  same transaction, so scoping them out would silently skip the
  re-add), logs each line as a `PURCHASE_RECEIPT` movement, and every
  GRN + purchase-payment journal reposts (idempotent). Re-adding can
  never fail on stock — it only increases.
- **stock_adjustments** — `reApplyAdjustmentStock` re-runs each posted
  item (`adjusted_quantity` + `direction` on the item, batch effect
  re-applied to the item's bound `batch_id`), logging
  `ADJUSTMENT_ADD`/`ADJUSTMENT_SUBTRACT` movements. A SUBTRACT the
  master or batch stock no longer covers returns **422** — "Cannot
  restore adjustment {reference_no}: insufficient stock …" — with the
  same full rollback.
- Everything else (products, customers, suppliers, quotations,
  proformas, expenses, returns, transfers, grns, opening_stock) — plain
  `restore()` (opening-stock drafts carry no stock effect — posted
  headers can never reach the bin).
- **Failure reasons reach the UI** — the frontend toasts
  `err.response?.data?.message`, so these 422s (and the product
  barcode conflict below) show their reason instead of the generic
  "Failed to restore record" fallback.
- **products** — a trashed product frees its barcode (the
  `(company_id, barcode_live)` index only covers live rows; `sku` stays
  reserved by the plain `(company_id, sku)` index, so a SKU conflict is
  impossible). If a new product took the freed barcode while it was in
  the bin, the restore hits the unique index and returns a clean
  **422** — "Cannot restore: another product already uses this
  barcode." — never a raw 500. Rename the new product's barcode first,
  or force-delete the old one.

### Force-delete side-effects

- Voids any still-live journals **before** deleting (sales →
  `voidSale`; purchases/grns → payment + goods-received sources) — a
  hard delete can never orphan a journal entry.
- Child rows (`items()`, `payments()`) hard-deleted with the parent;
  force-deleting a PO also force-deletes its trashed GRNs.
- **Two permanent-delete blocks** guard lateral cascades:
  - A **sale with recorded returns** (live or trashed) → 422 "Cannot
    permanently delete a sale that has recorded returns." —
    `sales_returns`/`sale_refunds` cascade on `original_sale_id` and
    `sales_return_items` cascade on `sale_items`, so the purge would
    erase financial history. Returns have no delete path; the sale is
    permanent history.
  - A **product with transaction history** → 422 "Cannot permanently
    delete a product that has transaction history." — every item/
    movement table cascades on `product_id`; checked against
    `sale_items`, `sales_return_items`, `purchase_order_items`,
    `goods_received_note_items`, `stock_adjustment_items`,
    `stock_transfer_items`, `opening_stock_headers/items`,
    `quotation_items`, `proforma_items`, `stock_movements`,
    `master_product_stocks`, `product_batches`.
- **Irreversible** — there is no second-stage trash.

### Non-error behaviors

- Listing with no session company returns an **empty page**, not an
  error — fail-closed.
- `counts()` feeds the per-type badges; a failed load just leaves stale
  counts.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/trash?type={type}` | Trashed rows for a type |
| `GET api/trash/counts` | Per-type badge/KPI counts |
| `POST api/trash/{type}/{id}/restore` | Restore |
| `DELETE api/trash/{type}/{id}` | Permanent delete |

## Related pages

Every POS listing documented above feeds this bin —
[Sales](sales.md) · [Products](products.md) ·
[Customers](customers.md) · [Suppliers](suppliers.md) ·
[Quotations](quotations.md) · [Proformas](proformas.md) ·
[Purchases](purchases.md) · [Expenses](expenses.md) ·
[Sales Returns](sales-returns.md) ·
[Stock Transfers](stock-transfers.md) ·
[Stock Adjustments](stock-adjustments.md) (GRNs are covered inside
Purchases).
