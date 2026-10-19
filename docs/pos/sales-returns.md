# Sales Returns

> Customer returns against completed sales — partial or full, with per-item
> condition tracking, automatic stock/COGS reversal, balance recalculation,
> refunds as cash/bank/store credit, pending-refund settlement, and
> one-transaction exchanges.

**Status:** draft
**Navigation:** Sidebar → Sales → **Sales Returns** tab · also via the
**Return** row action on a completed sale
**Frontend:** `resources/js/modules/posbot/sales_returns/pages/` —
`SalesReturnsPage.jsx` (list) · `CreateSalesReturnPage.jsx` (create) ·
`ViewSalesReturnPage.jsx` (view)
**Permissions:** `sales.return` (view/create/print — clerk grant) ·
`sales_returns.manage` (cancel/edit/delete **and** a superset of the
clerk grant — manage holders can view/create/print too)
**Scope:** Returns are company/branch-scoped like their parent sales.

---

## Purpose & Scope

**Purpose.** Process customer returns against a completed sale — pick what
comes back, restock it, and settle the money as a refund, store credit, or
credit-note against the customer's account — and swap goods through the
exchange flow (return + replacement sale in one transaction).

**In scope**

- The returns list and its filters/statuses
- The create-return wizard — find the sale, pick items/quantities,
  refund-method math with the live preview
- The view-return page
- Lifecycle rules — completion restocks and settles, cancellation rules
- Returnable-quantity checks and what blocks a return

**Out of scope**

- The original sale document — [view-sale.md](view-sale.md)
- Payment records on the sale itself — [sales.md](sales.md)

## List page

Server-side table (`api/sales-returns`) inside the Sales page's
**Sales Returns** tab — or standalone with its own header when not embedded.

**Header:** red **New Return** button (`sales.return`).

**Columns:** Return No. · Original Invoice · Customer (Walk-in fallback) ·
Branch · Return Date · Return Total · Refund (amber; `—` when none) ·
Refund Method chip · Status badge (Draft / Completed / Cancelled).

**Filters:** Status · Branch (context filter) · Added By · Date range
picker.

**Row actions:**

| Action | Permission | Effect |
|---|---|---|
| View (eye) | `sales.return` or `sales_returns.manage` | Return detail page. |
| Print (printer) | `sales.return` or `sales_returns.manage` | Return note PDF `api/sales-returns/{id}/pdf` — silent iframe print. |
| Cancel (ban) | `sales_returns.manage`, COMPLETED only | Confirm dialog → `POST api/sales-returns/{id}/cancel`: **reverses stock, refund, and WAC, and restores the original sale's balance.** |

## Create return (wizard)

**Step 1 — find the sale.** Invoice-number search box (Enter submits).
Exact `invoice_no` match required; only COMPLETED sales can be returned.
(Arriving via the sale's Return row action skips this step — `saleId`
preloads it.)

**Step 2 — the form.**

Header: Invoice # (ro) · Customer (ro) · Return Date · Reason
(Customer Return / Damaged / Wrong Product / Defective / Wrong Size /
Other) · item count. Below: original-sale strip (Sale Date, Original
Total, Amount Paid, Balance Due).

**Returned Items table** — every sale line with:

| Column | Notes |
|---|---|
| Sold | original qty |
| Returned | qty already returned on earlier returns |
| Returnable | `original − already returned` — the max allowed |
| Return Qty | integer input, clamped to Returnable |
| Condition | Resalable / Damaged / Defective / Expired / Other |
| Line Total | recomputed at the sale's unit price/discount/tax |

**Condition drives the stock outcome** (footer note on the form):
- `RESALABLE` → stock restored at the original branch + COGS reversed.
  Restock lands **pro-rata across the lots that supplied the line**
  (`sale_item_batches` splits — a line that drew 10×A + 10×B puts 5+5
  back on a 10-unit return, not all 10 into A); cancel reverses the
  same allocation. Legacy lines without splits restore whole to
  `batch_id`. Lot restocks use atomic increments so a concurrent
  FEFO decrement on the same lot can't lose either update. A lot that
  has expired since the sale still receives its units back — they sit
  flagged as dead stock, excluded from future FEFO picks.
- `DAMAGED` / `DEFECTIVE` / `EXPIRED` / `OTHER` → written off, no stock
  restored.

### Refund math (live preview)

Per returned line the total is recomputed at the sale's own pricing, then
**the invoice-level discount and order tax are apportioned** across the
returned lines — each line's share is weighted by its slice of the
invoice's line totals (`line.line_total / Σ invoice line_total`), with
rounding residue on the last line so full coverage sums exactly.
Shipping is never apportioned or refunded (consumed service), and
"fully returned" measures coverage of `grand_total − shipping`.

```
line_total      = returned net_base − invoice_discount_share
                  + line tax + order_tax_share
return_total    = Σ line_total
net_sale        = original grand_total − return_total
position        = net_sale − amount_paid
position > 0  → New Customer Due (customer still owes)
position = 0  → settled, nothing owed
position < 0  → Refund owed to customer
```

So a $100 invoice carrying a $10 invoice discount and $4.50 order tax
returns a 60% line as `60 − 6 + 2.70 = 56.70` — the customer is credited
exactly what they proportionally paid, not the undiscounted price.

When a refund is owed, the **Refund Method** section appears — Cash /
Bank Transfer / Cheque / Mobile Money / Cash Unlinked / **Store Credit**
— plus Pay-From account (Accounting-enabled) and reference no. It is
mandatory. Store credit requires a registered customer; walk-in sales
can't take it.

Refund status follows the method: **cash-family and store-credit refunds
are settled immediately** (`PAID`); **bank transfer, cheque and mobile
money start `PENDING`** — the liability sits in Refunds Payable until a
manager marks it paid (`POST api/sale-refunds/{id}/mark-paid`, which also
posts the settlement journal).

Two summary panels: **Return Impact on Original Sale** (original → −return
→ net sale → previously paid → new due) and **Financial Summary** (gross →
−discount → net → +tax → return total → refund/new due).

**Create Sales Return** → `POST api/sales-returns` (idempotent
`client_request_id`) → success modal: return number, invoice, returned
total, new sale total, previously paid, refund **or** new due, plus
**Print Return Receipt**.

## View return

Header: return number + status badge + **Print PDF**.

- **Return Information** — number, date, reason, processed-by, notes.
- **Original Sale** — invoice, date, customer, original total, paid.
- **Returned Items** — product, qty, unit price, discount, tax, line total,
  condition badge.
- **Financial Summary** — gross/discount/tax/return total, then Original
  Sale → Net Sale After Return → Previously Paid → New Customer Due.
- **Refund Information** — amber card with amount, refund no, method,
  reference, date, and a **status chip** (`PENDING` / `PAID`). Pending
  refunds show a **Mark Paid** button to `sales_returns.manage` holders.
  Or the green "No Refund Required" card (return just reduces the
  customer's outstanding balance).

## Lifecycle & rules

```
COMPLETED sale ──return──▶ PARTIALLY_RETURNED (↩ badge on list)
                 ──all returned──▶ FULLY_RETURNED
   cancel last return → walks back to COMPLETED / PARTIALLY_RETURNED
```

- Returns are **partial-friendly** — `already_returned` tracks prior
  returns per line; returnable qty shrinks accordingly.
- The sale's **status is a live lifecycle**: `PARTIALLY_RETURNED` once
  value is back, `FULLY_RETURNED` when `total_returned_amount` covers the
  grand total. Both count as "live" (`Sale::LIVE_STATUSES`) — partially
  returned sales still take payments, show in credit reports, and count
  toward the customer's balance.
- A return **reduces** `balance_due` first; only the over-paid remainder
  becomes a refund.
- Cancelling a return restores the sale's balance *and* its stock/WAC —
  it's a full reversal, not a delete — but is blocked once its refund was
  settled: **a `PAID` non-cash refund** (money already out the door via
  `mark-paid`) **or store credit the customer already spent** refuse the
  cancel with a 422.
- Refund method is required only when `refund > 0`.
- Sale-side notification triggers queue on return events (stock restore,
  credit release, refund issued).
- **Concurrent returns are safe** — the sale row is taken `FOR UPDATE`
  and its status/quantities re-checked inside the transaction, so two
  simultaneous returns can't both see stale returnable counts.
- **Sales with returns can't be deleted, reverted to draft, converted to
  a proforma/quotation, or have a returned line dropped/shrunk** — the
  guards return 422 pointing at the returns (unreturned lines remain
  editable).

## Store credit

When a refund is taken as **Store Credit** the money doesn't leave the
business — it posts to the customer's held balance:

- `customers.credit_balance` accrues the amount and a
  `customer_credit_transactions` row (`ISSUE` / `REDEEM` / `ADJUST`)
  records every movement with the running balance — the customer is
  locked `FOR UPDATE` per movement so concurrent issue/redeem stays
  consistent.
- Ledger-side the return journal credits **Customer Deposits (2500)** via
  the `tender.store_credit` mapping — same liability account as deposits.
- Redemption: **Store Credit appears as a payment method** on sale
  creation/edit, the standalone payment endpoint
  (`POST api/sales/{id}/payments`), the shared payment modal (with the
  held balance shown), and the POS terminal. Paying with it debits
  `credit_balance` under a row lock — insufficient balance or a walk-in
  customer is a 422.
- Deleting/denying a store-credit payment **restores** the balance in the
  same transaction (`ADJUST` row). Cancelling the issuing return
  **revokes** unspent credit the same way — spent credit blocks the
  cancel.
- `GET api/customers/{id}/balance` returns `credit_balance` alongside the
  outstanding totals; the customer search payload, customer report
  summary, and sales-returns page header expose it too.

## Exchanges

An exchange is a **return + replacement sale in one database
transaction** — `POST api/sale-exchanges` (idempotent
`client_request_id`).

Payload: `sale_id` + `return_items[]` (same shape as a return) +
`new_items[]` (products the customer takes instead) + optional
`settlement_method`/`settlement_account_id`/`settlement_reference_no`.

Mechanics (all inside one `DB::transaction`):

1. The return leg runs as a normal return — but its refund is always
   `STORE_CREDIT`-shaped: walk-in refunds become cash-credit that flows
   straight back into the new sale; registered customers get real held
   credit that's immediately redeemed.
2. A new COMPLETED sale is created for `new_items` through the normal
   `SaleController::store` path (same tax/discount/stock engine), its
   `client_request_id` suffixed `{key}-sale`.
3. Return credit is applied to the new sale as a `STORE_CREDIT`
   (registered) or `CASH` (walk-in) payment (`{key}-credit`).
4. **Upsell** — new total > return value: the difference is collected via
   `settlement_method` as a second payment (`{key}-settle`); without a
   method the sale stays `PARTIALLY_PAID`/`UNPAID`.
5. **Downsell** — return value > new total: only the new sale's total is
   applied; the leftover stays as `credit_balance` (registered customer)
   or is refunded per the chosen `refund_method`.
6. **Even** — return value covers the new sale exactly: zero net
   movement, sale lands `PAID`.

If any leg fails the whole exchange rolls back — no half-returned,
half-sold state. The response carries `return`, `new_sale`, and an
`exchange` block (`credit_applied`, `difference`, `leftover_credit`,
`outcome`: `return_only`/`even`/`upsell`/`downsell`).

Frontend: on the create-return page, toggling **Exchange** reveals a
product search + cart (the shared `CartTable`) under the returned-items
grid, a live credit-vs-new-total preview, and a settlement-method picker
that only appears when the new total exceeds the credit.

## Refund settlement

| Refund method | Initial `status` | Settles when |
|---|---|---|
| Cash / Cash Unlinked | `PAID` | immediately — money leaves the open drawer |
| Store Credit | `PAID` | immediately — settles as held customer credit |
| Bank Transfer / Cheque / Mobile Money | `PENDING` | a manager runs **Mark Paid** |

- Pending refunds sit in **Refunds Payable** (`sale.refunds_payable`
  mapping) on the return journal; `mark-paid` flips `status → PAID`,
  stamps `paid_at`, and posts the settlement journal (Dr Refunds Payable ·
  Cr tender account).
- The View page shows the refund's status chip and a **Mark Paid** button
  for `sales_returns.manage` holders while `PENDING`.
- Refunds also appear in **Payment Accounts → Unlinked** rows and accept
  the normal link/reassign flow.

## Edge cases

- Qty inputs are integer-only and clamped to the returnable count — you
  can't over-return a line.
- Draft sales can't be returned (nothing was deducted); the wizard only
  accepts COMPLETED invoices.
- `EXPIRED` as a condition is how expired goods coming back are logged —
  paired with write-off, it keeps expired units out of sellable stock.

## Errors — Sales Returns

### Create-return client guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Blank invoice search | submit with no term | "Please enter an invoice number" |
| Invoice not found | `api/sales?search=` result lacks an exact `invoice_no` match | "Invoice not found" — matched **client-side by exact invoice number**, prefix/partial hits are ignored |
| Load sale fails | `GET api/sales/{id}/returnable` fails | "Failed to load sale" / the status 422 below |
| No return qty | all quantities 0/blank | "Please enter at least one return quantity" |
| No refund method | computed refund > 0 with no method picked | "Please select a refund method" |
| Qty clamp | typing above a line's returnable max | client clamps to `min(input, returnable)` — can't type an over-return |

### Returnable-check + validation 422s

| Message | Cause |
|---|---|
| "This sale cannot be returned. Current status: {status}" | `GET {id}/returnable` — only `COMPLETED`/`PARTIALLY_RETURNED` sales are returnable |
| `sale_id` required + `TenantRule::exists('sales')` | missing or foreign-company sale → "The selected sale id is invalid." |
| `return_date` required date | — |
| `items` required array min:1 · `items.*.quantity` ≥0.01 · `items.*.condition` ∈ `RESALABLE,DAMAGED,DEFECTIVE,EXPIRED,OTHER` | per-rule |
| `items.*.sale_item_id` `existsForParent('sale_items','sales')` | item must belong to a company sale — foreign sale-item ids are "invalid" |
| `reason` required ∈ `CUSTOMER_RETURN,DAMAGED,WRONG_PRODUCT,DEFECTIVE,WRONG_SIZE,OTHER` | — |
| `refund_method` ∈ five-method enum · `payment_account_id` poster rule · `refund_reference_no` ≤255 | — |

### `processReturn` DomainException → 422

| Message | Cause |
|---|---|
| "Only COMPLETED or PARTIALLY_RETURNED sales can be returned. Current status: {status}" | re-checked inside the service — a sale that changed state between load and submit |
| "Return item does not belong to the specified sale." | `sale_item_id` exists but is on another sale (ownership checked under `FOR UPDATE`) |
| "Cannot return {qty} units of {product}. Original: O, already returned: R, returnable: T." | `qty > returnable` — `already_returned` sums only **COMPLETED** returns, so a cancelled return frees the quantity again |
| "At least one item with quantity > 0 is required." | every row validated to zero/empty after filtering |
| "Open a register before moving cash…" (`register_required`) | refund > 0 with a cash-family method and no open drawer — **refund method defaults to CASH when omitted**, so an unpaid-method-less refund still needs a drawer; `sales.cash_without_register` bypasses |
| "Store credit requires a registered customer." | `refund_method=STORE_CREDIT` on a walk-in sale |
| "Mark-paid not allowed" / already-settled errors | `POST api/sale-refunds/{id}/mark-paid` on a refund already `PAID` or one that's CASH/store-credit (settled at creation) |
| Exchange `new_items.*` rules | product must be in-company/active; `quantity ≥ 0.01`, `unit_price ≥ 0`; `settlement_method` ∈ payment-method enum |
| "Insufficient store credit…" | `STORE_CREDIT` payment above the customer's `credit_balance` (row-locked check) |

Return processing is fully transactional — header, items, stock
restore (RESALABLE only), refund row, sale re-totals, audit and the
accounting journal all commit or roll back together. Store is
idempotent (`client_request_id` → `replayed: true`).

### Cancel & list/view errors

| Error | Status | Cause |
|---|---|---|
| "Only completed returns can be cancelled." | 422 | `POST {id}/cancel` on a non-COMPLETED return — controller gate, `DomainException`, and `StateLock` inside the transaction (concurrent double-cancel) |
| "Cannot cancel this return: its refund has already been paid out." | 422 | a `PAID` non-cash refund — the settlement journal already posted |
| "Cannot cancel this return: the store credit it issued has already been redeemed." | 422 | issued store credit partially/fully spent — `credit_balance` no longer covers the refund amount |
| "Failed to cancel return" | toast | non-422 server failure on the list page's cancel |
| "Failed to load sales return" | toast | view page `GET {id}` — deleted/foreign 404 or `sales.return` 403 |
| Cancel side effects | — | reverses RESALABLE restocks only, deletes the refund row, restores `amount_paid`, voids the accounting journal — non-RESALABLE (damaged) returns had no stock to reverse. Lot reversal is **guarded**: if restocked units were already resold, the lot keeps what it still holds (never negative) and the untraceable remainder is debited from master stock only — the units did physically leave |

### Permission map

| Endpoint | Permission |
|---|---|
| `GET api/sales?search=` (invoice lookup) | `sales.view` |
| `GET api/sales/{id}/returnable` | `sales.return` or `sales_returns.manage` |
| `GET/POST api/sales-returns` | `sales.return` or `sales_returns.manage` |
| `GET api/sales-returns/{id}/pdf` | `sales.return` or `sales_returns.manage` |
| `POST api/sales-returns/{id}/cancel` | `sales_returns.manage` |
| `POST api/sale-refunds/{id}/mark-paid` | `sales_returns.manage` |
| `POST api/sale-exchanges` | `sales.return` or `sales_returns.manage` |
| `PUT/PATCH/DELETE api/sales-returns/{id}` | `sales_returns.manage` |

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/sales-returns` | Server-side list |
| `GET api/sales?search=` | Invoice lookup |
| `GET api/sales/{id}/returnable` | Returnable lines for a sale |
| `POST api/sales-returns` | Create return |
| `POST api/sales-returns/{id}/cancel` | Full reversal |
| `POST api/sale-refunds/{id}/mark-paid` | Settle a pending refund |
| `POST api/sale-exchanges` | Return + replacement sale, one transaction |
| `GET api/sales-returns/{id}` | Detail |
| `GET api/sales-returns/{id}/pdf` | Return note PDF |
| `accounting/api/payment-accounts` | Pay-from account (Accounting) |

## Related pages

[Sales list](sales.md) (Return row action, ↩ returns badge) ·
[View Sale](view-sale.md) · Stock adjustments (damaged write-offs) ·
Customers (balance/credit).
