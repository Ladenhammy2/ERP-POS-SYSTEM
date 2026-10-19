# Stock Movement

> The inventory audit ledger — every stock change, line by line, with
> old qty → delta → new qty, the document that caused it, and who did
> it. Read-only history for sales, purchases, returns, transfers,
> adjustments, and opening stock.

**Status:** draft
**Navigation:** Products → row action **Stock Movement** (per-product
**stock card**, key `pos.stock_movement`). The same page renders an
all-products **"Stock Movement & Audit Log"** mode when opened without
a product — there is no sidebar entry for it today.
**Frontend:**
`resources/js/modules/posbot/stock_movement/StockMovementPage.jsx`
**List endpoint:** `api/stock-movements` · sort `created_at` ·
summary `api/stock-movements/summary` · detail `api/stock-movements/{id}`
**Permission:** `products.stock_movement`
**Scope:** Company + branch scoped like every transactional listing.

---

## Purpose & Scope

**Purpose.** The read-only stock ledger — a chronological record of every
quantity change per product, answering "why is the count what it is?" by
tracing each movement back to its source document.

**In scope**

- Both viewing modes — per-product history and all-product feed
- The summary cards and the movement-history table (columns, filters)
- Every movement type the ledger can show (sale, purchase receipt,
  transfer in/out, adjustment, opening stock, return…)
- The per-row detail drawer

**Out of scope**

- Creating any movement — that happens in the operational docs:
  [sales.md](sales.md), [purchases.md](purchases.md),
  [stock-transfers.md](stock-transfers.md),
  [stock-adjustments.md](stock-adjustments.md),
  [opening-stock.md](opening-stock.md)

## Two modes

- **Stock Card (per product)** — opened from the Products row action;
  `product_id` is baked into the table params, the header reads
  "Stock Card — {name}", a **product banner** (name, SKU, current
  stock, track-stock flag — `GET api/products/{id}`) sits on top, and
  the Product column drops out of the table.
- **Audit Log (all products)** — same page without a `product_id`;
  gains the Product column (name + SKU) and a broader search.

## Summary cards

Four cards from `api/stock-movements/summary`, always following the
current table filters:

| Card | Meaning |
|---|---|
| Total Inflow (+) | `total_inflow` units (green) |
| Total Outflow (−) | `total_outflow` units (red) |
| Net Quantity Change | `net_change`, signed (indigo) |
| Current Live Balance | `current_balance` units |

## Movement History table

`api/stock-movements` via `useServerTable`, default sort
`created_at` — server search/sort/paginate, export
`stock-movements`.

| Column | Notes |
|---|---|
| Date & Time | `created_at`, `formatDateTime` |
| Product | only in all-products mode — name + SKU |
| Location | branch name; **`Head Office`** (indigo) when `branch_id` is NULL |
| Type | badge from the 9-type map (below) |
| Reference # | source document number (indigo) — always the **entry's own number**: `INV-…` for sales, `GRN-…` for receipts, `SR-…` returns, `TR-…` transfers, `OS-…`/`ADJ-…` adjustments/opening stock. When the movement's doc has a parent business document (receipt ↔ PO), the parent's number shows in a muted sub-line (`related_no`, resolved server-side) |
| Party | customer/supplier/employee or `N/A` |
| Batch / Lot | `batch.batch_number` or — |
| Old Qty | `original_qty` before the move |
| **Change** | `quantity_delta` as a **+n green / −n red** pill |
| New Qty | `new_qty` after the move |
| Unit Cost | movement cost basis, currency-formatted |
| User | who made the change |

**Filters:** Movement Type dropdown + the header strip — location
`AsyncSelect` (`api/branches/search`, placeholder "All Locations") and
a `DateRangePicker` (`date_from`/`date_to`). All four feed the server
query and the summary endpoint together.

## Movement types

| Type | Dir | Produced by |
|---|---|---|
| OPENING_STOCK | + | posted opening-stock entries |
| PURCHASE_RECEIPT | + | GRN receiving |
| POS_SALE | − | completed sales |
| CUSTOMER_RETURN | + | resalable sale returns |
| SUPPLIER_RETURN | − | goods sent back |
| ADJUSTMENT_ADD / ADJUSTMENT_SUBTRACT | ± | posted stock adjustments |
| TRANSFER_IN / TRANSFER_OUT | ± | transfer receive / dispatch |

## Detail drawer

**View Details** row action → `GET api/stock-movements/{id}` → a
right-side drawer: Date & Time, type badge, Reference #, **Reference
Type** (the source model — Sale, Grn, StockAdjustment…), Product,
Batch, Party, Location, User; the Original → Change → New qty triptych
(signed, colored); Unit Cost and Notes when present.

## Rules & edge cases

- **Read-only** — movements are written by the transactional modules;
  nothing here mutates stock. To fix a wrong movement you adjust or
  reverse the source document, not the ledger row.
- **Reference = the landing document's number** — a draft→completed
  edit mints the final `INV-…` *before* stock is deducted, so movements
  never carry a stale `DRT-…` draft number.
- `Old → Change → New` is the per-row truth — every posted document
  writes these, so a stock discrepancy can be traced back to an exact
  user + document + timestamp.
- NULL `branch_id` renders **Head Office** — the company-level
  location, not a missing branch.
- Supplier returns and transfers carry cost on the movement;
  `unit_cost` is the cost basis used for WAC at that step.

## Errors — Stock Movement

Read-only ledger — no writes exist, so the error surface is scope and
load failures only.

| Error | Status | Cause |
|---|---|---|
| "You do not have access to company-level stock" | 403 | restricted user selecting **All / Head Office (0)** as the location — enforced identically on `index`, `summary`, the locations list, and `export-csv` |
| Generic `CheckPermission` 403 | 403 | `products.stock_movement` required for the whole endpoint group |
| "Failed to load movement details" | toast | `GET api/stock-movements/{id}` fails — foreign-tenant or deleted movement 404s under `BelongsToCompany` binding |
| Summary fetch failure | silent | KPI strip resets to zeros (`total_inflow/outflow/net_change`…) — no toast |
| Product-info fetch failure | silent | the detail drawer's product panel just hides |

### Non-error behaviors

- `getLocations` is cached ~60s and returns accessible branches only.
- Movement rows are **append-only** — there is no edit/delete path; a
  wrong movement is corrected by the compensating document (adjustment,
  return, reversal), never by mutating the ledger.
- `exportCsv` streams the filtered set with the same scope checks — no
  row limit.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/stock-movements` | Ledger rows (`product_id`, `branch_id`, `date_from/to` params) |
| `GET api/stock-movements/summary` | Inflow/outflow/net/balance cards |
| `GET api/stock-movements/{id}` | Drawer detail |
| `GET api/products/{id}` | Product banner (stock-card mode) |
| `api/branches/search` · `api/branches/{id}` | Location filter |

## Related pages

[Products](products.md) (the row action that opens the stock card) ·
[Opening Stock](opening-stock.md) · [Purchases](purchases.md) ·
[Sales](sales.md) · [Sales Returns](sales-returns.md) ·
[Stock Transfers](stock-transfers.md) ·
[Stock Adjustments](stock-adjustments.md) — every type it records.
