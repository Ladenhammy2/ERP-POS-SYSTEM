# Stock Transfers

> Moves physical inventory between company branches: draft → dispatch
> (stock leaves source into transit) → receive at destination. Batches,
> costs and partial receipts are all tracked.

**Status:** draft
**Navigation:** Sidebar → Stock Transfers
**Key:** `pos.stock_transfer` (+ `pos.stock_transfers.create/.edit/.view`)
**Frontend:** `resources/js/modules/posbot/stock_transfer/` —
`StockTransfersPage.jsx` (list) · `CreateStockTransferPage.jsx` ·
`ViewStockTransferPage.jsx`
**List endpoint:** `api/stock-transfers`
**Permissions:** `stock_transfer.manage` (nav) · `.view` `.create`
`.edit` `.delete` `.receive` `.cancel` `.print`
**Scope:** Company + branch scoped — but **asymmetric**: the list shows
transfers whose owning/source/destination branch is accessible;
**source must be an accessible branch** (creating/dispatching needs stock
authority over it) while **destination may be any company branch**.
Location `0` (company-level) is unrestricted-users only.

---

## Purpose & Scope

**Purpose.** Move stock between branches — request the transfer, dispatch
the goods from the source location, and receive them at the destination —
with the quantity leaving and arriving tracked as one document.

**In scope**

- The transfer lifecycle (draft → dispatched → received, cancellation)
- The list page — columns, filters, direction indicators
- Create / edit transfer — source, destination, items, unit costs and the
  deviation permission
- The Receive Stock modal and the view page
- Stock effects at each step and the segregation-of-duties rules on
  receiving your own transfer

**Out of scope**

- Correcting counts without moving stock — [stock-adjustments.md](stock-adjustments.md)
- The movement ledger these transfers write to — [stock-movement.md](stock-movement.md)

## Lifecycle

```
DRAFT ──dispatch──▶ IN_TRANSIT ──receive──▶ COMPLETED
   │                  │    └─receive(shortfall)─▶ PARTIALLY_RECEIVED
   │                  └──cancel──▶ CANCELLED (source stock restored)
   └──edit / delete──┘
DRAFT has no stock effect. Dispatch deducts at source; receive credits
at destination; cancel on IN_TRANSIT reverses the source deduction.
```

Badges: Draft amber · In Transit blue · Completed green · Partial amber ·
Cancelled red.

## List page

`useServerTable('api/stock-transfers', defaultSort 'created_at' desc)`,
`DateRangePicker` (`date_from`/`date_to`), exportable as
`stock_transfers`.

**Columns:** Transfer # (mono) · Branch (owning) · **From** (source) ·
**To** (destination) · Dispatch Date · Total Qty · Total Value (default
currency) · Status badge. Footer totals for qty + value.

**Filters:** Status · Branch (context) · Added By.

**Row actions** (status-gated):

| Action | Permission | Status | Effect |
|---|---|---|---|
| View | `stock_transfer.view` | always | View page |
| Edit | `stock_transfer.edit` | **DRAFT only** | Edit form |
| Print Waybill | `stock_transfer.print` | always | `api/stock-transfers/{id}/pdf` silent iframe print |
| **Receive Stock** | `stock_transfer.receive` | **IN_TRANSIT** | Receive modal (below) |
| **Cancel** | `stock_transfer.cancel` | DRAFT, IN_TRANSIT | Confirm modal → `POST …/cancel`; IN_TRANSIT warns it **restores source stock**; stays in records as CANCELLED |
| Delete | `stock_transfer.delete` | **DRAFT only** | `DELETE api/stock-transfers/{id}` |

## Create / Edit Transfer

Header: **Transfer Number** (ro, `api/stock-transfers/next-transfer-no`)
· Transfer Date · **Source Location** (`api/branches/search` — changing
it **clears the item grid**; disabled when editing a non-draft) ·
**Destination Branch** (same picker with `exclude_id` = source).

**Item & Batch Selection** (`CartTable`, products from
`api/stock-transfers/search-products?source_branch_id=` — source-scoped
stock only, results show `Stock: N`):

- **Batch # (Exp)** — `Auto (FEFO)` (default for tracked products) plus
  the product's **sellable** batches at source
  (`batch_number (expiry) — qty avail`, FEFO ordering; expired lots are
  hidden since they can't transfer anyway). Picking a lot pins the whole
  line to it (fills batch #, MFG/expiry, **batch unit_cost**, and that
  lot's available qty); Auto leaves the line batchless and lets the
  backend **FEFO-split** it across lots at save — the plan is recorded
  per-lot in `stock_transfer_item_batches` (the mirror of
  `sale_item_batches`), and the line's Avail cap becomes the product's
  full source total so one line can exceed a single lot. Split rows pin
  each portion's `source_batch_id`, provenance dates, and `unit_cost`;
  the item's own `batch_number`/`mfg_date`/`expiry_date` keep the first
  portion for display. Batchless without lot stock = a genuinely
  unbatched remainder — still legal. Non-tracked rows show `N/A`.
- **Avail** — stock at source (`N/A` for untracked).
- **Transfer Qty** (integer) · **Unit Cost** (editable, defaults to batch
  or product cost) · Total Value.

**Dispatch Details** — Driver/Carrier Name · Reference / Waybill No.
**Notes / Reason** free text. Two summary cards: item/qty/status and
**Total Transfer Inventory Value**.

Validation: source ≠ destination · ≥1 line · qty > 0 · **qty ≤
available at source** (per picked lot, or product total on Auto).

**Buttons:** Cancel · **Create/Update Draft** (`status=DRAFT` — saved,
no stock movement) · **Create/Update Stock Transfer** (`status=IN_TRANSIT`
— dispatches immediately: source stock is deducted into transit).

## Receive Stock modal

Opened from the row action or the view page — a per-item table
(Product+SKU · Batch · Transferred · **Received** input prefilled to the
transferred qty, capped at it) for confirming or adjusting quantities
when there was transit damage/shortfall → `POST
api/stock-transfers/{id}/receive` with per-item `quantity_received`.
All lines at full → COMPLETED; any short → PARTIALLY_RECEIVED.

## View Stock Transfer

Three info cards — **From (Source)** · **Transfer Details** (number,
date, carrier, waybill) · **To (Destination)** — then the items table
with batch detail, Transfer Summary, and a **Receipt Status** panel
(status badge for COMPLETED/PARTIAL, transit note for IN_TRANSIT, draft
note for DRAFT). Header actions: Edit (DRAFT), Print Waybill, Receive
(IN_TRANSIT) — same gating as the list.

## Rules & edge cases

- **DRAFT = zero stock effect**; IN_TRANSIT has already deducted at
  source, so cancel on an in-transit transfer is a stock restore.
- Quantities are **integer-only** throughout.
- The product search only returns stock the source branch holds — you
  can't transfer what isn't there.
- Received ≤ transferred: the system records PARTIALLY_RECEIVED rather
  than letting destination over-count; the missing units stay a
  discrepancy on the transfer record.
- Transfers preserve **batch identity and unit cost** — valuation moves
  with the goods, no re-pricing at destination.
- Idempotent `client_request_id` on save/dispatch.

## Errors — Stock Transfers

Every failure path for create/edit, dispatch, receive, cancel and
delete. Server errors surface as `err.response.data.message` toasts.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| No source | source blank | "Please select a source location" |
| No destination | destination blank | "Please select a destination location" |
| Same location | source = destination | "Source and destination cannot be the same" |
| Empty lines | no item rows | "Please add at least one item" |
| Bad qty | `quantity ≤ 0` | "Row {n}: Enter a valid quantity" |
| Over stock | `qty > available_qty` at source | "Row {n}: Quantity exceeds available stock ({qty})" |

### 422 validation errors

| Field | Rule → error |
|---|---|
| `source_branch_id` / `destination_branch_id` | required integer ≥0 — `0` = Head Office (company-level) |
| `dispatch_date` | required date |
| `status` | `DRAFT\|IN_TRANSIT` only — can't create directly as received/completed |
| `items` | required array, min:1 |
| `items.*.product_id` | required + `TenantRule::exists('products')` |
| `items.*.source_batch_id` | `TenantRule::exists('product_batches')` — must also live **at the source location** (see below) |
| `items.*.quantity` | required numeric ≥0.01 |
| `items.*.unit_cost` | required numeric ≥0 — **normalized to the real basis** (batch cost / product WAC) unless the actor holds `stock_transfer.manage` |
| `items.*.mfg_date` / `expiry_date` | dates — source-batch provenance wins: stored batch dates override client values |
| receive `items.*.id` / `quantity_received` | required integer / numeric ≥0 |

### 403 errors

| Message | Cause |
|---|---|
| "You do not have access to company-level stock" | restricted user dispatching from, or receiving into, Head Office (branch 0/NULL) — `search-products` enforces the same |
| `BranchScope::assertCanAccess` 403 | source branch outside the actor's accessible set; receive checks access **at the destination** too |
| "You do not have access to this transfer." | `resolveTransferForActor` — transfer touches no accessible location (owning/source/destination all foreign) |
| Generic `CheckPermission` 403 | `stock_transfer.view/create/edit/delete`, `.dispatch`, `.receive`, `.cancel`, `.print` per endpoint map |

### 422 business-rule errors

| Message | Cause |
|---|---|
| "Source and destination locations cannot be the same." | self-transfer |
| "Invalid source/destination branch for this company." | branch id exists in no company record — cross-tenant id |
| "Insufficient stock in batch for {product}. Available: N" | batch's `current_quantity` < qty at source |
| "Batch {no} does not belong to {product}." | `source_batch_id` points at another product's batch |
| "Batch {no} is expired and cannot be transferred." | `BatchExpiryPolicy` — **no override; expired stock can't move locations** |
| "Only expired stock remains for {product} at this location. Write it off via a stock adjustment before selling." | `BatchExpiryPolicy::assertNotOnlyExpiredStock` on Auto lines — full line demand must be coverable by non-expired stock **before** FEFO commits any portion |
| "Select a source batch for {product} — batch-tracked stock must ship from a named lot." | pre-split-plan legacy drafts only — a batchless line for a tracked product with lot stock, reaching `deductSourceStock` at dispatch without a resolved plan; editing the draft re-resolves it |
| "Batch {no} already exists at destination with different dates." | pathological: the derived `{number}-{transfer_no}` identity itself collided |
| "Insufficient stock for {product}. Available: N" | batchless line exceeding source `available_quantity` |
| "Insufficient stock … at source." (dispatch) | the same guards re-run inside `deductSourceStock` at dispatch — a draft saved when stock existed can still fail if it was sold since |
| "Only draft transfers can be edited." / "…dispatched." | status gate; `StateLock` re-checks inside the transaction |
| "Only in-transit or partially received transfers can be received." | receive on wrong status |
| "The creator of a transfer cannot confirm its receipt." | separation of duties — phantom-shipment guard; `stock_transfer.manage` bypasses |
| "Each received line must belong to this transfer." | receive `items.*.id` not on this transfer |
| "Received quantity cannot exceed remaining {qty} for {product}" | cumulative over-receive across partial receives |
| "Only draft, in-transit, or partially received transfers can be cancelled." | cancel on COMPLETED |
| "Only draft transfers can be deleted." | delete on any non-draft |

### Non-error behaviors

- Receive distributes `quantity_received` across the line's FEFO
  portions in order (split rows track `quantity_received` each; a tail
  beyond them is unbatched remainder). Each portion lands destination
  stock under its own **batch identity** `(product, batch_number,
  branch)` — same rule as GRN receipt: matching number + matching dates
  tops the lot up (`initial_quantity` accumulates, `unit_cost`
  re-blends); matching number with **different** dates mints a derived
  `{batch_number}-{transfer_number}` lot so the existing lot's dates are
  never overwritten. Master stock gets WAC `applyReceipt` + `TRANSFER_IN`
  per portion; completion is cumulative so partial receives chain until
  `COMPLETED`.
- `POST` is idempotent — replay returns `replayed: true`.
- Cancelling an in-transit (or partially received) transfer returns each
  portion's *unreceived* qty to the lot it shipped from, atomically
  (`addQuantity`), plus any unbatched remainder to master — logged per
  portion as `STOCK_TRANSFER_CANCEL`.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET/POST api/stock-transfers` · `GET/PUT/DELETE api/stock-transfers/{id}` | List + CRUD (edit/delete DRAFT) |
| `GET api/stock-transfers/next-transfer-no` | Number preview |
| `api/stock-transfers/search-products` | Source-scoped product+batch search |
| `POST api/stock-transfers/{id}/receive` | Confirm receipt (per-item qty) |
| `POST api/stock-transfers/{id}/cancel` | Cancel (+ restore if in transit) |
| `GET api/stock-transfers/{id}/pdf` | Printable waybill |

## Related pages

[Products](products.md) (batch tracking flags) ·
[Stock Adjustments](stock-adjustments.md) (single-branch corrections) ·
[Purchases](purchases.md) (inbound stock) · [Sales](sales.md) (outbound).
