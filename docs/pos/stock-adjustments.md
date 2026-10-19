# Stock Adjustments

> Single-branch inventory corrections — cycle counts, damage, shrinkage,
> found stock, write-offs. Draft first, then post to move stock.

**Status:** draft
**Navigation:** Sidebar → Stock Adjustments
**Key:** `pos.stock_adjustments` (+ `.create` `.edit` `.view`)
**Frontend:** `resources/js/modules/posbot/stock_adjustment/` —
`StockAdjustmentsPage.jsx` (list) · `StockAdjustmentPage.jsx`
(create/edit) · `ViewStockAdjustmentPage.jsx`
**List endpoint:** `api/stock-adjustments`
**Permissions:** `stock_adjustment.manage` (nav) · `.view` `.create`
`.edit` `.delete` `.post` `.cancel` `.print`
**Scope:** Company + branch scoped — every adjustment is pinned to one
branch/location and corrects stock there only.

---

## Purpose & Scope

**Purpose.** Correct on-hand quantities — count corrections, write-offs of
damaged/expired stock, shrinkage — as a draft-then-post document so the
change is reviewed before it hits the ledger.

**In scope**

- The lifecycle (draft → posted, cancellation) and when each is allowed
- The list page — columns, filters, statuses
- Create / edit adjustment — location, items, quantities, reasons
- The view page and the stock effects of posting
- SoD rules around posting your own draft

**Out of scope**

- Moving stock between branches — [stock-transfers.md](stock-transfers.md)
- Initial stock load — [opening-stock.md](opening-stock.md)
- The ledger view of posted adjustments — [stock-movement.md](stock-movement.md)

## Lifecycle

```
draft ──post──▶ posted   (stock quantities + movements written)
  │               │
  ├──edit/delete──┤
  └──cancel───────┴──────▶ cancelled (record kept for audit)

posted adjustments can still be edited or deleted — deleting a posted
one reverses the stock change and removes its movements.
```

Badges: Draft amber · Posted green · Cancelled red.

**Reasons** (per line): `DAMAGED` · `EXPIRED` · `FOUND` (found stock) ·
`SHRINKAGE` (theft) · `INTERNAL_USE` · `CORRECTION` (data entry).

## List page

`useServerTable('api/stock-adjustments', defaultSort 'created_at' desc)`,
`DateRangePicker` (`date_from`/`date_to`), export `stock_adjustments`.

**Columns:** Reference # (mono) · Adjustment Date · Branch/Location
(company name for company-level) · Items (line count) · **Net Qty**
(`+N` green / `−N` red — add minus subtract across the document) ·
Created By · Status badge. Footer totals for items + net qty.

**Filters:** Status · Branch (context) · Added By.

**Row actions:**

| Action | Permission | Status gate | Effect |
|---|---|---|---|
| View | `stock_adjustment.view` | always | Read-only view page |
| Edit | `stock_adjustment.edit` | not cancelled | Edit form |
| **Post Adjustment** | `stock_adjustment.post` | **draft** | Confirm → `POST …/post`: writes stock + movements |
| Print | `stock_adjustment.print` | always | `api/stock-adjustments/{id}/pdf` silent print |
| Cancel | `stock_adjustment.cancel` | **draft** | `POST …/cancel` → cancelled |
| Delete | `stock_adjustment.delete` | not cancelled | Drafts delete plainly; **posted** warns the stock change is reversed and movements removed |

An inline view modal also fetches full detail (per-line Current /
Direction Add-Sub / Adj Qty / New Qty / Reason + net footer).

## Create / Edit Adjustment (`StockAdjustmentPage`)

One form serves both — `editingHeaderId` switches create↔update
(`PUT api/stock-adjustments/{id}`). **Resume behavior:** on a fresh open
it also loads `api/stock-adjustments?status=draft` — the first existing
draft auto-loads for editing and its ref # shows in a "Draft entries"
chip row.

**Header:** Reference # (ro, `api/stock-adjustments/next-reference`) ·
**Branch / Location** (session default, `'0'` = Main — changing it
**refetches every row's stock and batch list**, dropping batch picks
that no longer exist) · Adjustment Date\*.

**Adjustment Items** (`CartTable`, product search by name/SKU/barcode;
on select it calls `api/stock-adjustments/product-stock` for that
branch — `current_stock` + batch list):

- **Product** (name + ID) · **Batch / Lot** — optional picker of that
  product's batches at this branch (`batch_no (qty)`), `— None —`
  adjusts product-level stock.
- **Current** — live stock at the selected branch.
- **Direction** — Add (green) / Sub (red) toggle buttons.
- **Adj Qty** (integer) — live-updates **New Qty** (`current ± adj`,
  red if it would go negative).
- **Reason** — the six codes above · per-line Notes.

**Audit Notes** (document-level) + **Summary**: line count · total
increase · total decrease · **Net Stock Adjustment**.

Validation: date required · ≥1 item · adj qty > 0 · **can't subtract
below zero** at this branch.

**Buttons:** Cancel · **Create/Update Draft** (`status=draft` — no
stock effect) · **Create/Update Stock Adjustment** (`status=posted` —
posts immediately: applies quantities, writes stock movements).
Idempotent `client_request_id`.

## View Adjustment

Read-only mirror: header meta (ref, date, branch, status, creator),
audit notes, and the items table with Current → Direction → Adj Qty →
New Qty → Reason plus the net footer.

## Rules & edge cases

- **Draft = zero stock effect; post = committed.** Editing or deleting a
  posted adjustment re-derives/reverses stock — this is how the system
  handles corrections to a correction, but it's an audit-visible event.
- Quantities are **integer-only**; subtract is floored at zero on both
  client and server.
- Batch column matters for valuation: adjusting a specific batch keeps
  its cost basis; leaving batch empty adjusts the product's aggregate.
- This is also the **write-off path for expired stock** — expiry policy
  blocks selling it, so EXPIRED + SUBTRACT is how it leaves the books.
- Branch change mid-form re-derives every row — stale quantities can't
  slip through.

## Errors — Stock Adjustments

Every failure path for create/edit, post, cancel and delete.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| No date | `adjustment_date` blank | "Adjustment date is required" |
| Empty lines | no item rows | "Please add at least one item" |
| No product | row missing `product_id` | "Row {n}: Missing product" |
| Bad qty | `adjusted_quantity ≤ 0` | "Row {n}: Adjustment quantity must be greater than 0" |
| Over-subtract | SUBTRACT qty > `current_quantity` | "Row {n}: Cannot subtract more than current stock ({qty})" |
| Stock fetch | `api/stock-adjustments/product-stock` fails | "Failed to fetch product stock" — save-time server checks still guard |

### 422 validation errors

| Field | Rule → error |
|---|---|
| `adjustment_date` | required date |
| `status` | required `draft\|posted` — posting **on create** needs `stock_adjustment.post` (403 below) |
| `items` | required array, min:1 |
| `items.*.product_id` | required + `TenantRule::exists('products')` |
| `items.*.batch_id` | `TenantRule::exists('product_batches')` — must also belong **to the product at the location** (see below) |
| `items.*.direction` | required `ADD\|SUBTRACT` |
| `items.*.adjusted_quantity` | required numeric, 0.0001 – 999,999,999.9999 |
| `items.*.reason` | required `DAMAGED\|EXPIRED\|FOUND\|SHRINKAGE\|INTERNAL_USE\|CORRECTION` |
| `items.*.notes` | ≤255 |

### 403 errors

| Message | Cause |
|---|---|
| "Posting an adjustment requires the stock_adjustment.post permission." | `status='posted'` on create or update without `stock_adjustment.post` |
| Generic `CheckPermission` 403 | `stock_adjustment.view/create/edit/delete` (`@stock_adjustment`), plus `.post`, `.cancel`, `.print` on the action endpoints; `next-reference`/`product-stock` need `.create` |

### 422 business-rule errors

| Message | Cause |
|---|---|
| "Select a branch before creating a stock adjustment." (`branch_required`) | restricted user with no resolvable working location |
| "Cannot subtract {qty} from product ID {id}: current stock is {qty}." | SUBTRACT would drive master stock negative — checked at create, update **and** post |
| "Insufficient stock for this subtraction — current stock is {qty}." | atomic `subtractQuantityIfAvailable` inside the transaction — a concurrent write-off raced the pre-check |
| "The selected batch does not belong to this product at the selected location." | `resolveBoundBatch` — `batch_id` is another product's or another branch's batch |
| "Batch {no} holds {qty} — cannot write off {qty}." | SUBTRACT exceeds that batch's own balance |
| "The creator of an adjustment cannot post it." | separation of duties on both the draft→post endpoint and update-to-posted; `stock_adjustment.manage` bypasses |
| "Only draft stock adjustments can be posted." | `POST {id}/post` on non-draft; `StateLock` re-checks inside the transaction |
| "Cannot post an adjustment with no items" | posting an empty draft |
| "Posted adjustments are immutable — create a new adjustment to correct them." | `PUT` on a posted adjustment |
| "Only draft stock adjustments can be deleted — correct posted adjustments with a compensating adjustment." | delete on posted/cancelled |
| "Only draft stock adjustments can be cancelled" | cancel on non-draft — checked twice (gate + compare-and-set so a concurrent `post()` isn't silently overwritten) |
| "This adjustment was modified by another request." | `StateLock` on update |

### Non-error behaviors

- SUBTRACT with **no batch** consumes FEFO (earliest expiry first)
  across batches; a batch never dips below its own balance, leftover
  writes an unbatched movement; fully-drained batches report
  `DEPLETED` (status is derived from quantity + expiry date).
- ADD with no batch **auto-creates** `ADJ-{ref}-{product}` batches.
- `post()` re-syncs each item's `current_quantity`/`new_quantity` to
  **live** stock before applying — the stored snapshot can't go stale.
- Posted adjustments write the accounting journal; store is idempotent
  (`replayed: true`).

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET/POST api/stock-adjustments` · `GET/PUT/DELETE api/stock-adjustments/{id}` | List + CRUD (supports `?status=draft`) |
| `GET api/stock-adjustments/next-reference` | Reference # preview |
| `api/stock-adjustments/product-stock` | Branch stock + batches for a product |
| `POST api/stock-adjustments/{id}/post` | Commit draft → movements |
| `POST api/stock-adjustments/{id}/cancel` | Cancel draft |
| `GET api/stock-adjustments/{id}/pdf` | Printable adjustment note |

## Related pages

[Products](products.md) (track/batch flags, opening stock) ·
[Stock Transfers](stock-transfers.md) (inter-branch movement instead) ·
[Sale Returns](sales-returns.md) (non-resalable write-offs go through
adjustments) · [Sales](sales.md) (expiry-blocked stock is written off
here).
