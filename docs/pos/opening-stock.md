# Opening Stock

> Per-product opening-balance entry — the initial stock + cost that
> seeds on-hand quantity, batches, and WAC valuation when you start
> using the system (or onboard a product). Draft first, then post.

**Status:** draft
**Navigation:** Products → row action **Opening Stock**
(`pos.products.opening-stock`) — reached per product, not from the
sidebar. Bulk onboarding is the [Import Opening Stock](product-imports.md)
tab (placeholder) or [Product Imports](product-imports.md).
**Frontend:** `resources/js/modules/posbot/products/OpeningStockPage.jsx`
**Permission:** `products.opening_stock`
**Scope:** Company + branch — the entry is recorded against a chosen
branch/location; leaving Branch empty posts it to the main location.

---

## Purpose & Scope

**Purpose.** Post a product's starting inventory — quantities and unit
costs — into a location when stock is first loaded into the system, as one
reviewable batch document per entry.

**In scope**

- The entry document — auto reference, product, location, entry date,
  existing-entry warnings
- The line-items grid (batches/serials where tracked) and the totals
- Saving drafts and posting the entry, including the locks that apply
  once posted
- Soft-delete to the recycle bin and restore behavior

**Out of scope**

- Bulk opening-stock import from a file — [product-imports.md](product-imports.md)
- Later stock changes — [stock-adjustments.md](stock-adjustments.md),
  [stock-transfers.md](stock-transfers.md), [stock-movement.md](stock-movement.md)

## Header meta

Four read-only/prefixed fields:

- **Reference #** — auto from `GET api/opening-stock/next-reference`;
  when an existing draft is reopened the draft's reference is reused.
- **Product** — read-only name (+ SKU/barcode line under the card).
- **Branch / Location** — `AsyncSelect` on `api/branches/search`;
  placeholder is "{Company} (Main)" — blank = main/company location.
- **Entry Date** — required `DateChooser`.

**Existing entries** — when the product already has opening-stock
headers (`GET api/opening-stock?product_id={id}`), each shows as a
chip: `{reference_no} ({status})` — green posted / amber draft. **A
product with an open draft auto-reloads that draft** (header + items
into the grid, `PUT api/opening-stock/{id}` on save) instead of
creating a duplicate.

## Line items grid

| Column | Rule |
|---|---|
| **Qty** | integer-only (`sanitizeInteger` + `blockNonIntegerKeys`), must be > 0 |
| **Unit Cost** | decimal, ≥ 0 — seeds WAC; prefilled from the product's `cost_price` |
| **Batch / Lot #** | free text + **Auto** button (`BATCH-{ts}-{n}`) — for batch-tracked products |
| **Mfg Date** | `DateChooser`, capped at the row's expiry date |
| **Exp Date** | `DateChooser`, floored at the row's mfg date; must be after mfg |
| **Subtotal** | live `qty × unit_cost`, currency-formatted |
| **Notes** | free text per line ("Rack A, Box #2…") |

Add Line Item appends a row (new rows inherit `cost_price`); a row can
be deleted unless it's the last one.

## Summary + save

- **General Notes** textarea.
- **Summary card** — Total Line Items · Total Quantity (units) ·
  Grand Total Value (`Σ qty × unit_cost`).
- Buttons: Cancel · **Create Draft Opening Stock** (`status: draft`)
  · **Create Opening Stock** (`status: posted`).

Save endpoints: `POST api/opening-stock` (or `PUT
api/opening-stock/{id}` when editing the reopened draft), payload:

```
client_request_id · product_id · branch_id · entry_date · notes
status: draft | posted
items[]: batch_number · mfg_date · expiry_date · quantity · unit_cost · notes
```

`client_request_id` makes resubmits idempotent. Draft saves stay on
the page (and reopen later); **posted** returns to the product list.

## Validation

- Product + entry date required; every row needs qty > 0 and a unit
  cost ≥ 0; expiry must be after mfg date — all toasts, per row.
- **`expiry_tracking` products must carry an expiry date** on each row
  when posting (drafts may omit it — no batches are created yet);
  the field shows "Required" and the server 422s (`expiry_required`)
  on blank.

## Rules & edge cases

- **Drafts don't move stock — posted entries do.** Posting creates the
  stock (and batch rows where batch numbers are given) at the chosen
  branch and sets the product's opening valuation.
- This is the **single-product** path — one product per entry. Bulk
  onboarding is the import tab.
- **One draft at a time per product** — reopening always resumes the
  existing draft rather than stacking new ones.
- Batch fields are optional on the form; for `lot_batch_tracking`
  products the batch number is what lets FEFO/expiry rules apply to
  the opening quantity later.
- Posted entries remain visible as chips — the audit trail stays on
  the product.
- Unit cost is the *cost basis* — it feeds WAC, not the selling price.

## Errors — Opening Stock

Every failure path for create/edit/delete. Server errors surface as
`err.response.data.message` toasts.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| No product | `product_id` blank | "No product selected" |
| No date | `entry_date` blank | "Entry date is required" |
| Bad qty | `quantity ≤ 0` | "Row {n}: Quantity must be greater than 0" |
| Missing cost | `unit_cost` blank | "Row {n}: Unit cost is required" |
| Date order | `expiry < mfg` | "Row {n}: Expiry date must be after manufacturing date" |
| Form load | `next-reference`/pickers fail | "Failed to load opening stock data" |

### 422 validation errors

| Field | Rule → error |
|---|---|
| `branch_id` | `TenantRule::exists('branches')` — foreign-tenant branch |
| `product_id` | required + `TenantRule::exists('products')` — one product per entry; items are batch splits of that product |
| `entry_date` | required date |
| `status` | required `draft\|posted` |
| `items` | required array, min:1 |
| `items.*.batch_number` | ≤255 — blank **auto-generates** `BATCH-{ref}-{uniqid}` |
| `items.*.expiry_date` | `after_or_equal:mfg_date`; **required** when the product is `expiry_tracking` and status = posted |
| `items.*.quantity` | required numeric ≥0.0001 |
| `items.*.unit_cost` | required numeric ≥0 |
| `items.*.receive_expired` | nullable boolean — set by the "Receive as expired" confirm modal |
| (posted only) `expiry_date < today` | 422 `receiving_expired` — posting already-expired stock is deliberate-or-bug; the page confirms and resubmits with `receive_expired` (the batch still lands EXPIRED/unsellable). Drafts skip the gate — no batches exist until posted. |

### 403 errors

| Message | Cause |
|---|---|
| `BranchScope::assertCanAccess` 403 | `branch_id` outside the actor's accessible set |
| Generic `CheckPermission` 403 | caller lacks `products.opening_stock` — one grant gates every method on this feature (read, next-reference, POST/PUT/DELETE); `products.manage` also satisfies it via the `{ns}.manage` expansion |

### 422 business-rule errors

| Message | Cause |
|---|---|
| "Select a branch before posting opening stock." (`branch_required`) | restricted user submitting no branch — company-level (NULL) entries are unrestricted-users only |
| "Posted opening stock cannot be edited" | `PUT` on a posted entry |
| "Posted opening stock cannot be deleted" | `DELETE` on a posted entry — correct it with a compensating stock adjustment |

### Non-error behaviors

- Posting creates a **new `ProductBatch` per line unconditionally** —
  re-posting an edit or a duplicate batch number doesn't top up, it
  writes a second batch row.
- Draft→posted on `PUT` deletes and recreates all items, then posts the
  new set — no StateLock, so two concurrent saves last-write-win.
- Posting updates `product.opening_quantity`, `MasterProductStock`, and
  logs `OPENING_STOCK` movements — all inside the transaction.
- `POST` is idempotent (`replayed: true`); `OS-{date}-###` numbering is
  company-scoped.
- Draft delete is a **soft delete** — the header (items intact) lands in
  the Recycle Bin's **Opening Stock** tab and restores whole. Posted
  headers still can't be deleted (422) — their stock is live.
- Draft→posted is guarded twice: the outer status check plus an
  in-transaction `StateLock` row re-read, so a repeated or concurrent
  post can never double-mint batches/movements.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/opening-stock?product_id=` | Existing headers for the product |
| `GET api/opening-stock/next-reference` | Reference # preview |
| `POST api/opening-stock` · `PUT api/opening-stock/{id}` | Save draft / post |
| `api/branches/search` + `api/branches/{id}` | Location picker |

## Related pages

[Products](products.md) (the row action that opens it) ·
[Product Imports](product-imports.md) (bulk path) ·
[Stock Adjustments](stock-adjustments.md) (later corrections) ·
[Purchases](purchases.md) (the other way stock arrives, with WAC).
