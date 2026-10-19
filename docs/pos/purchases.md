# Purchases

> The inbound side of inventory: purchase orders → goods receiving (GRN)
> → supplier payments. Receiving stock creates batches, updates weighted
> average cost, and moves the order through its lifecycle.

**Status:** draft
**Navigation:** Sidebar → Purchases
**Key:** `pos.purchases` (+ `pos.purchases.create/.edit/.view/
.completed_view/.receive`, `pos.grns`, `pos.grns.view`)
**Frontend:** `resources/js/modules/posbot/purchases/` —
`PurchasesPage.jsx` (3-tab shell) · `CreatePurchaseOrderPage.jsx` ·
`ReceivePurchaseOrderPage.jsx` · `ViewPurchaseOrderPage.jsx` ·
`ViewCompletedPurchasePage.jsx` · `GoodsReceivedNotesPage.jsx` ·
`ViewGrnPage.jsx` (row-click modals wrap the two view pages)
**List endpoint:** `api/purchase-orders` · GRNs: `api/grns`
**Permissions:** `purchases.manage` (nav) then per-area:
`purchases.order.*` · `purchases.receive.*` · `purchases.completed.*`
**Scope:** Company + branch scoped.

---

## Purpose & Scope

**Purpose.** Run procurement end to end — raise purchase orders to
suppliers, receive the goods (GRN), track the purchase through its
lifecycle, and delete records to the recycle bin.

**In scope**

- The purchase lifecycle (DRAFT → ORDERED → partially/fully RECEIVED →
  COMPLETED / CANCELLED)
- The three tabs — Purchase Orders list, the Receive Purchase (GRN) form,
  Completed Purchases list — and their permission split
- Create / edit PO and the rules once goods have been received
- The GRN form — quantities, batches, costs — and the GRN register
- The view pages, GRN deletion, and PO delete/idempotency rules

**Out of scope**

- Supplier master records — [suppliers.md](suppliers.md)
- Paying suppliers as an expense — [expenses.md](expenses.md)
- Purchase analysis — [reports-financial.md](reports-financial.md),
  [reports-products.md](reports-products.md)

## Lifecycle

```
PENDING ──"Mark Ordered"──▶ ORDERED ──GRN (partial)──▶ PARTIALLY_RECEIVED
    │                         │                            │
    └──editable──┘            └──more GRNs─────────────────┘
                                            │
                                            ▼ (all lines fully received)
                                     FULLY_RECEIVED
any state ──delete──▶ removed (reverses received stock + GRNs)
PO can also be CANCELLED.
Payment is independent: UNPAID → PARTIALLY_PAID → PAID.
```

Status badges: Pending amber · Ordered blue · Partially Received cyan ·
Fully Received green · Cancelled red. Payment: Unpaid grey · Partially
Paid amber · Paid green.

## Tabs & lists

Three permission-gated tabs on `PurchasesPage`:

| Tab | Permission | Data |
|---|---|---|
| **Purchase Orders** | `purchases.order.manage` | all POs (`api/purchase-orders?with_counts=1`) |
| **Receive Purchase** | `purchases.receive.manage` | the GRN form (not a list) |
| **Completed Purchases** | `purchases.completed.manage` | same endpoint + `completed_only=1` |

Both lists share `useServerTable` (default sort `created_at`), a
`DateRangePicker` (`date_from`/`date_to`), filters for Status · Supplier
(`SUPPLIER_FILTER`) · Payment Method · Branch · Added By, export, and a
grand-total footer. Completed adds Paid/Balance-Due footer totals.

**Orders columns:** PO # · Supplier (+code) · Branch · Order Date ·
Expected · Status · payment-method chips · Payment status · Items ·
**Remaining Qty** (Σ `max(0, ordered−received)` per line, amber/0-green) ·
Grand Total — for PARTIALLY_RECEIVED shows ordered total struck through
with `received_grand_total` below.

**Search** matches PO number, supplier name/code, **and any GRN number** on the order (`whereHas grns.grn_number`) — typing a GRN finds the purchase it landed on.

**Completed columns:** **GRN / PO** (title shows the `grn_number` of
every GRN received against the order — a PO with several receipts lists
them all — with the `po_number` as a muted sub-line so each GRN traces
back to its order; an order with no receipts shows just the PO) ·
Supplier · Branch · Grand Total (`received_*` for partials) · Cash
Paid · Balance Due (red when >0) · Payment · Items · Added On. GRN
numbers come from `GoodsReceivedNote::generateGrnNumber()` —
`GRN-{year}-{seq:4}`, a per-company, per-year `NumberSequence` counter
minted *inside* the receive transaction — a failed receive (expired
gate, batch conflict, rollback) never burns a slot, so GRN numbers
stay dense in receipt order.

**Orders row actions:** View · Edit (PENDING/ORDERED only) · **Receive**
(ORDERED/PARTIALLY_RECEIVED → jumps to the Receive tab) · Delete —
confirm warns that received stock and GRNs are **reversed**.

**Completed row actions:** View · Receive More (PARTIALLY_RECEIVED) ·
**View Payment** (`PaymentViewModal` — list, edit `PUT
…/payments/{id}`, delete) · **Payment** (`PaymentFormModal` → `POST
api/purchase-orders/{id}/payments`, idempotent `client_request_id`,
visible only while balance due > 0) · Delete.

Row click opens the read-only modal versions of the view pages.

## Create / Edit Purchase Order

Header meta: **PO Number** (ro, `api/purchase-orders/next-po-number`) ·
Branch (session default, `'0'` = Main) · **Supplier\*** · **Order
Date\*** · Expected Date.

**Line Items** (`CartTable`, product search by name/SKU/barcode):
ordered qty (integer) · **unit cost** prefilled from product cost — with
a live **"previous price" hint** fetched from
`api/purchase-orders/supplier-product-price` for this supplier
(tooltip shows the last document/date) · per-line discount (None / Fixed
/ %) · per-line tax rate. Line math: `gross − discount = net; net ×
tax% → line total`.

Validation: supplier + order date required, ≥1 line, qty > 0, unit cost
present, % discount ≤ 100, fixed discount ≤ line gross.

**Invoice Discount** (None/Fixed/%, capped at subtotal) → **Order Tax**
(`api/tax-rates/search`; stores `order_tax_rate_id`, shows a
"Stored rate" fallback option if the rate is later deactivated) →
**Shipping Details** — address, charges (adds to total), status
(PENDING/IN_TRANSIT/DELIVERED/CANCELLED), Delivered To, Delivery Person,
shipping document ref → **Notes & Payment Terms** → **Order Financial
Summary** chain: `lineGrandTotal − invoiceDiscount + orderTax +
shipping = grandTotal`.

**Buttons:** Cancel · **Save as Pending** (`status=PENDING`) ·
**Mark Ordered** (`status=ORDERED` — "sent" state, the point from which
receiving becomes available). Idempotent `client_request_id`.

## Receive Purchase (GRN form)

`POST api/grns`. Three-step wizard:

1. **Vendor & PO** — GRN # auto (`api/grns/next-grn-number`) · PO picker
   (`api/purchase-orders` filtered `ORDERED,PARTIALLY_RECEIVED`) loads
   `api/grns/po-for-receiving/{id}` + existing payments · supplier and
   branch read-only from the PO · **Delivery Note / Supplier Invoice #**
   · Received Date.
2. **Receiving Grid** — per PO line: Ordered / Already Received /
   **Remaining** / **Recv Now** (capped at remaining — client
   `max` + server validation) · **Gross Cost** (editable — receiving
   price can differ from ordered) · line discount · **Net Unit** cost ·
   **Batch # / MFG Date / Exp Date** — enabled only for lot-batch /
   expiry-tracked products (MFG ≤ received date, expiry ≥ MFG).
   **Fill All Remaining** button tops up every row.
3. **PO context (read-only)** — the PO's invoice discount, order tax and
   shipping details echoed for reference.

Then **Notes**, **Payment Collection** (optional "Collect payment now":
method CASH / BANK_TRANSFER / CHEQUE / MOBILE_MONEY / CASH_UNLINKED,
amount ≤ balance due — quick-fill *Pay Receipt Value* / *Pay Full
Balance*, ref no, date, notes), and the **Receiving & Payment Summary** —
this receipt's gross/discounts/net, the full PO breakdown, **Current
Payable Total** (`previous received value + this receipt net`, struck-through
original grand total when different), previous payments, paid today,
remaining balance, live Stock Status (PARTIALLY/FULLY) and Payment
Status.

**Process Receipt & Payment** creates the GRN: stock quantities increase,
batch records are created with their own cost basis, and the PO status
advances. *Net unit cost (after discounts) is what feeds stock valuation
and weighted-average cost.*

## View pages & GRN register

- **View PO** — full read-only order (line items, shipping, financial
  summary, **Payment History**), header actions Print (`window.print`)
  / Edit / Receive.
- **View Completed Purchase** — Received Items, **GRN History** (each
  receipt against the order), notes, received-value financial summary.
- **GRN list** (`pos.grns`, `api/grns`) — GRN # · PO ref · Supplier ·
  Supplier Invoice # · Received Date · Net Amount; actions View / Delete
  (deleting a GRN reverses its stock).
- **View GRN** — received items with batch/mfg/expiry, financial summary,
  linked payments.

## Errors — Create / Edit Purchase Order

Failure paths for `POST`/`PUT api/purchase-orders[/{id}]`. Server errors
surface as a toast of `err.response.data.message` with the generic
fallback "Failed to save purchase order".

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| No supplier | supplier blank | "Please select a supplier" |
| No order date | date blank | "Please select an order date" |
| Empty lines | no item rows | "Please add at least one line item" |
| Bad quantity | `ordered_qty ≤ 0` | "Line {n}: Quantity must be greater than 0" |
| Missing cost | `unit_cost` empty | "Line {n}: Unit cost is required" |
| % discount | `discount_value` outside 0–100 | "Line {n}: Percentage discount must be between 0 and 100" |
| Fixed discount | `discount_value > line gross` | "Line {n}: Fixed discount cannot exceed line gross amount" |

`api/purchase-orders/next-po-number` (needs `purchases.order.create`),
`api/suppliers/search`, tax rates and attribute/picker data all load at
form open — a failure shows "Failed to load initial data" or falls
back to empty lists.

### 422 validation errors

| Field | Rule → error |
|---|---|
| `supplier_id` | **required** + `TenantRule::exists('suppliers')` — foreign/nonexistent suppliers are "invalid"; **inactive refused** on store and when *changing* the supplier on update (a PO keeping its since-deactivated supplier stays editable) |
| `order_date` | required date |
| `due_date` | `after_or_equal:order_date` |
| `status` | `PENDING\|ORDERED` only — you cannot create or edit into a received/cancelled state |
| `items` | required array, **min:1** |
| `items.*.product_id` | required + tenant exists; **inactive refused** on store and for newly added lines on update — 422 "Inactive records cannot be used: {names}" |
| `items.*.ordered_qty` | required numeric ≥0.01 |
| `items.*.unit_cost` | required numeric ≥0 |
| `items.*.discount_type` / `discount_value` | required `NONE\|FIXED\|PERCENTAGE` / numeric ≥0 |
| `items.*.tax_rate` | ≤100 (legacy, never trusted — resolved from `tax_rate_id`) |
| `items.*.tax_rate_id` / `order_tax_rate_id` | tenant exists **and `is_active`** |
| `invoice_discount_*` / `order_tax_rate` / `shipping_*` | `NONE\|FIXED\|PERCENTAGE` / ≤100 / `PENDING\|IN_TRANSIT\|DELIVERED\|CANCELLED`, charges ≥0 |

Unlike sales, **purchase item tax needs no `tax_override` permission** —
any submitted `tax_rate_id` (if active) wins, else the product's
configured rate; inactive rates silently resolve to no tax.

### 403 / 422 business-rule errors

| Message | Status | Cause |
|---|---|---|
| "You do not have permission…" / "Forbidden." | 403 | `purchases.order.create` / `purchases.order.edit` missing (`@purchases.order` CRUD map); `next-po-number` and `supplier-product-price` also need `purchases.order.create` |
| "Select a branch before creating a purchase order." (`branch_required`) | 422 | branch-restricted user with no resolvable working location — a NULL-branch PO would be invisible to them |
| "Cannot edit a purchase order that has been received or cancelled." | 422 | `PUT` on a PO not in `PENDING`/`ORDERED` |
| "This purchase order was modified by another request. Reload and try again." | 422 | `StateLock` inside the transaction — a concurrent update or a GRN receive raced the save |
| "Cannot edit a purchase order that has received items." | 422 | re-checked **under the PO row lock** — any `received_qty > 0` line **or any GRN at all** (a zero-quantity receipt still pins its lines through the cascading `po_item_id` FK); a GRN landing between form load and save can't slip through |

Edit replaces items wholesale (delete + recreate under the lock), so
any `received_qty > 0` line permanently blocks editing — not just
status.

### Delete & idempotency (same page family)

| Message | Status | Cause |
|---|---|---|
| "Cannot delete received purchase, some stock are sold." | 422 | `ReceiptStockGuard` — a COMPLETED sale consumed stock from this PO's GRNs; drafts/trashed sales don't block |
| "Only pending or ordered purchase orders with no received quantity can be deleted." | 422 | delete on a non-PENDING/ORDERED PO with no GRNs |
| "Purchase order moved to recycle bin. Stock reversed." | 200 | received-but-unsold PO delete **reverses every GRN**: batch + master stock pulled back, `GRN_REVERSAL` movements logged, `received_qty` unwound, GRN + payment journals voided, everything soft-deleted for the Recycle Bin |

`POST api/purchase-orders` is idempotent — a retried submit returns the
original PO with `replayed: true`, never a second PO number.

## Errors — Receive Purchase (GRN)

Failure paths for `GET api/grns/po-for-receiving/{id}` and
`POST api/grns`. Server errors surface as a toast of
`err.response.data.message` with the generic fallback
"Failed to create GRN".

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| No PO selected | wizard submitted without an order | "Please select a purchase order" |
| No received date | date blank | "Please select a received date" |
| Nothing to receive | all `receiving_now` empty/0 | "Please enter a receiving quantity for at least one line" |
| Over-receive | `receiving_now > remaining` on a line | "Line {n}: Cannot receive more than remaining quantity ({remaining})" |
| Date order | `mfg_date ≥ expiry_date` | "Line {n}: MFG date must be before expiry date" |
| MFG in future | `mfg_date > received_date` | "Line {n}: MFG date cannot be later than received date" |
| % discount | outside 0–100 | "Line {n}: Percentage discount must be between 0 and 100" |
| Payment amount | enabled but ≤0 or blank | "Please enter a valid payment amount greater than 0" |
| Payment over due | `amount > balance due` | "Payment amount exceeds remaining balance due ({due})" |
| No payment date | payment enabled, date blank | "Please select a payment date" |

Batch number / MFG / Expiry inputs only render editable for
`lot_batch_tracking` / `expiry_tracking` products — a blank batch number
is **not** an error: the server auto-generates `GRN-{grn}-{product_id}`.
**Expiry-tracked products must carry an expiry date** — the field shows
"Required" and the server 422s (`expiry_required`) when it's blank:
an undated batch would never alert and never block at sale time, which
silently defeats the tracking flag.

### 422 validation errors

| Field | Rule → error |
|---|---|
| `purchase_order_id` | required + `TenantRule::exists('purchase_orders')` — foreign POs are "invalid" |
| `supplier_id` | required + tenant exists |
| `received_date` | required date |
| `items` | required array, **min:1** |
| `items.*.po_item_id` | required + `existsForParent('purchase_order_items','purchase_orders')` — line must belong to a company PO |
| `items.*.product_id` | required + tenant exists |
| `items.*.receiving_now` | required numeric ≥0.01 |
| `items.*.gross_unit_cost` | required numeric ≥0 |
| `items.*.discount_type` / `discount_value` | required `NONE\|FIXED\|PERCENTAGE` / numeric ≥0 |
| `items.*.batch_no` ≤255 · `mfg_date` date · `expiry_date` `after_or_equal:mfg_date` | per-rule |
| `payment.method/amount/date` | `required_if:payment.enabled,true`; method ∈ five-method enum |
| `payment.payment_account_id` | `AccountingPoster::paymentAccountRule()` |

### 422 business-rule errors (all exact messages)

| Message | Cause |
|---|---|
| "Only ordered or partially received POs can be received." | PO not `ORDERED`/`PARTIALLY_RECEIVED` — checked on `po-for-receiving` load, again at submit, **and a third time under the PO row lock** inside the transaction (a concurrent fully-received receive or edit can't slip through) |
| "The supplier does not match the purchase order." (`supplier_mismatch`) | `supplier_id` ≠ `po.supplier_id` — checked pre-transaction and under the lock; a mismatch would post stock + payable to the wrong vendor |
| "{product} is expiry-tracked — every batch needs an expiry date." (`expiry_required`) | product has `expiry_tracking` on and the line's `expiry_date` is blank |
| "MFG date cannot be later than received date for product ID {id}." | date sanity, server-side |
| "MFG date must be before expiry date for product ID {id}." | `mfg ≥ expiry` |
| "Discount cannot exceed gross cost for product ID {id}." | computed discount over line gross |
| "Each received line must match an item on this purchase order." | `po_item_id` belongs to another PO **or names a different product** — stops crediting `received_qty` to the wrong order |
| "Cannot receive {qty} for product ID {id} — only {remaining} outstanding on this order." | over-receipt cap — `received_qty` is read under the lock and bumped per line, so even **duplicated lines in one request** can't slip the ceiling |
| "Expiry date {d} for product {p} is already in the past…confirm to proceed." (`receiving_expired`) | line's `expiry_date` is before today, **or** the matched batch is already expired — dead stock must be received deliberately: the page opens a confirm modal and resubmits with `items.*.receive_expired = true` |
| "Expiry date {d} for product {p} is already in the past…confirm to proceed." (`receiving_expired`) | line's `expiry_date` is before today — dead stock must be received deliberately: the page opens a confirm modal and resubmits with `items.*.receive_expired = true` |
| "Payment amount (X) exceeds remaining balance due (Y)." | enabled payment > `receivedValueFor − total_paid` — checked **twice**: pre-transaction including this receipt's incoming value, and again under the lock after `received_qty` was bumped |
| "Open a register before moving cash…" (`register_required`) | cash-family payment with no open drawer — `assertDrawerForCash`; bypass `sales.cash_without_register` |

### Non-blocking signals & idempotency

- **Cost deviation audit (P11)** — billed cost deviating >
  `COST_DEVIATION_THRESHOLD` from ordered cost writes a
  `cost_deviation` audit row listing each line's ordered vs billed
  cost and % — **flagged, not blocked** (negotiated prices are legal).
- `POST api/grns` is idempotent — replay returns `replayed: true`.
- **Batch identity is `(product, batch_number, branch)`; dates are
  attributes, not matchers.** A matching number with *matching* dates
  tops up: `current_quantity` *and* `initial_quantity` grow (lifetime
  received — keeps "consumed %" a real fraction) and `unit_cost`
  **blends** (`(oldQty×oldCost + recvQty×newCost)/(oldQty+recvQty)`) so
  batch-level stock value tracks multi-cost receipts. NULL mfg/expiry on
  the batch are backfilled from the new receipt.
- **Same number, *different* dates → a different physical lot.** A
  derived batch is minted as `{batch_no}-{grn_number}` (e.g.
  `B1-GRN-0088`) — never rejected, never re-dating the original. Repeat
  receipts of that same lot (same number + same dates) find and top up
  the derived sibling automatically, so it accumulates rather than
  re-minting per GRN.
- `grn_items.batch_no` stores the **resolved** batch number — including
  the auto `GRN-{no}-{product}` and derived `-GRN-{no}` forms — so the
  GRN delete path reverses exactly the batch that was written.
- Everything runs in one transaction: GRN + items, batch top-up/create,
  WAC recalc, master stock, `PURCHASE_RECEIPT` movement, PO status
  (`PARTIALLY_RECEIVED`/`FULLY_RECEIVED`), payment row, and both
  accounting posts (inventory/AP + AP/cash).

**WAC semantics** — `products.weighted_average_cost` is a single
company-level value, so every recalculation weighs **total company
stock across all locations** (all branch rows + the company-level NULL
row), never the receiving location alone. `applyReceipt` /
`reverseReceipt` run inside `Product::lockForUpdate()` so concurrent
receipts on the same product serialize. Oversold/negative stock restarts
the average at the incoming cost rather than blending against phantom
quantities; a GRN delete zeroes WAC when stock fully reverses, and still
backs out the receipt's cost even if the master-stock row is missing.
`php artisan wac:recalculate` rebuilds from `product_batches` — exact
for `lot_batch_tracking` products (sales always attribute a batch), an
*estimate* for non-lot ones (batch-less sales leave phantom quantity);
the command warns per product when Σ batch qty diverges from master
stock.

### GRN delete (`DELETE api/grns/{id}`, `purchases.completed.delete`)

| Message | Cause |
|---|---|
| "Cannot delete, some stock sold." | `ReceiptStockGuard::soldFromReceipt` — a COMPLETED sale consumed this GRN's stock; drafts/trashed sales don't block |
| "Goods received note deleted. Stock reversed." | full reversal: batch + master stock decremented, WAC `reverseReceipt`, `GRN_REVERSAL` movement, `po_item.received_qty` unwound, GRN-linked payments deleted with journals voided, `goods_received` journal voided, PO status recomputed (drops back to `ORDERED`/`PARTIALLY_RECEIVED`) |

### Permission map

| Endpoint | Permission |
|---|---|
| `GET api/grns/next-grn-number` | `purchases.receive.create` |
| `GET api/grns/po-for-receiving/{id}` | `purchases.receive.view` |
| `POST api/grns` | `purchases.receive.create` |
| `GET api/grns` (list) | `purchases.completed.view` |
| `PUT/PATCH api/grns/{id}` | `purchases.completed.edit` |
| `DELETE api/grns/{id}` | `purchases.completed.delete` |

## Rules & edge cases

- Receiving is the only thing that adds stock — POs are planning docs.
- **Partial receiving is first-class**: the PO stays open, totals switch
  to `received_*`, and "Receive More" stays available until full.
- Editable cost at receiving means the GRN — not the PO — fixes the
  inventory valuation (WAC) and supplier "previous price" hints.
- Payments are against the **PO**, not individual GRNs; balance is
  `payable − total_paid` where payable follows received value.
- Edit is locked once receiving starts (only PENDING/ORDERED); delete
  always warns it reverses received stock + GRN records.
- All money writes carry `client_request_id`.
- **Every mutation is audited** — PO create/update/delete, GRN
  create/delete, and purchase-payment create/update/delete each write an
  `AuditLog` row (module `purchases`) **inside** the mutation's
  transaction: a rolled-back write leaves no audit row and a failed
  audit rolls the write back. PO/GRN delete rows snapshot the record +
  line items (plus reversed GRN numbers on the PO path).

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET/POST/PUT/DELETE api/purchase-orders[/{id}]` | PO CRUD (`with_counts`, `completed_only`) |
| `GET api/purchase-orders/next-po-number` | PO number preview |
| `GET api/purchase-orders/supplier-product-price` | Previous-price hints |
| `GET/POST/PUT/DELETE api/purchase-orders/{id}/payments[/{pid}]` | Supplier payments |
| `GET api/grns/next-grn-number` | GRN number preview |
| `GET api/grns/po-for-receiving/{poId}` | PO + remaining qty |
| `GET/POST/DELETE api/grns[/{id}]` | GRN register / create / reverse |

## Related pages

[Products](products.md) (batch/expiry flags drive the receiving columns)
· [Suppliers](suppliers.md) (ledger) · [Stock Adjustments](stock-adjustments.md)
· [Products → Opening Stock] for initial quantities.
