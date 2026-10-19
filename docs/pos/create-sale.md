# Create / Edit Sale

> The sale entry form — line items, discounts, tax, shipping, and payment
> collection. The same page serves three modes: **New Sale**, **New Draft**,
> and **Edit** (draft or completed).

**Status:** draft
**Navigation:** Sidebar → Sales → New Sale / Create Draft · row Edit action
**Frontend:** `resources/js/modules/posbot/sales/CreateSalePage.jsx`
(`draftOnly` prop switches the draft variant; `saleId` switches edit mode)
**Keys:** `pos.add_sale` · `pos.edit_sale` · `pos.add_draft` · `pos.edit_draft`
**Permissions:** `sales.create` (new sale) · `sales.drafts.create` (new
draft) · `sales.edit` (edit draft) · `sales.edit_completed` (edit
completed) · `sales.tax_override` (change a line's tax rate)
**Scope:** Sale writes into the selected branch; branch picker restricted to
accessible branches.

---

## Purpose & Scope

**Purpose.** The sale editor — every path that creates or modifies a sale
document: a new completed sale, a draft, a correction to a completed sale,
and converting a quotation or proforma into a sale.

**In scope**

- All editor modes (new sale, draft, edit draft, edit completed, convert
  from quotation/proforma)
- Header meta — customer, location, dates, status
- The `CartTable` line-item grid and the Edit Item modal
- Pricing sections — item and order discounts, taxes, shipping — and the
  grand-total calculation order
- Payment collection on non-draft saves, save paths and idempotency
- Completed-sale editing rules and the guards around them (returns,
  inactive products, credit, expiry)

**Out of scope**

- The cashier checkout flow — [pos-terminal.md](pos-terminal.md)
- Recording or editing payments after the sale exists — the Sales list row
  actions in [sales.md](sales.md)
- Printing the finished document — [view-sale.md](view-sale.md)

## Modes

| Mode | Invoice # source | Stock check | Payment section | Save buttons |
|---|---|---|---|---|
| New Sale | `api/sales/next-invoice-no` | enforced | shown | Draft · Quotation · Proforma · **Create Sale** |
| New Draft | `api/sales/next-draft-no` | skipped | hidden | **Create Draft Sale** (primary) |
| Edit draft | existing | enforced* | shown | Update Draft · Update Sale |
| Edit completed | existing | enforced | hidden (use list's Payment action) | **Update Sale** only |

\* Drafts skip stock validation so they can be written for goods not yet
in stock; the check happens when the draft is completed or when a
non-draft save runs.

## Header meta

| Field | Required | Type | Notes |
|---|---|---|---|
| Invoice Number | — | read-only | Pre-generated; draft # on the draft form. |
| Branch / Location | **Required for restricted users** | `AsyncSelect` → `api/branches/search` | Defaults to session branch; "Main"/HQ for unrestricted users (`branch_id` is `nullable` server-side — company-level users may post without one). **Disabled when editing a completed sale.** Changing it re-fetches each line's stock + batches and drops batch picks invalid at the new location. |
| Customer | Optional | `CustomerSelect` | Blank = Walk-in Customer. Shows live credit hint: red "Previous Credit: X" or green "No outstanding balance" (`api/customers/{id}/balance`). |
| Sale Date | **Required** | `DateChooser` | Defaults to today (company timezone). |
| Price Type | Optional | Retail / Wholesale toggle | Determines which product price auto-fills (`selling_price` vs `wholesale_price`). |
| Items | — | read-only | Live count of filled lines. |

(`due_date` is accepted by the API — `nullable, after_or_equal:sale_date`
— but the form does not render a field for it.)

## Line items (`CartTable`)

Products are added by the search box (`api/sales/search-products`, scoped to
the chosen branch; out-of-stock tracked products are disabled in results).
Each row:

| Column | Required | Behavior |
|---|---|---|
| Product | **Required** | name + SKU; **click the name** → Edit Item modal (price, discount, note) |
| Batch | Optional | **default `Auto (FEFO)`** — blank `batch_id` → the backend splits the line across earliest-expiring sellable batches, so Qty can exceed any single lot (160 sells 150 from batch A + 10 from batch B; `sale_item_batches` records the split). The dropdown also lists each batch at this branch — `number (qty) — exp date`, expired shown red with ⚠ EXPIRED — pick one to force the whole line through that lot. Editing a FEFO-split draft hydrates back to Auto so the split survives re-save |
| Stock | — | available qty; turns red when Qty exceeds it |
| Qty | **Required** (> 0) | integer input; over-stock lines get a red border + "Max: N" |
| Unit Price | **Required** (≥ 0) | currency display; "Prev: X" hint = price this customer last paid (`api/sales/customer-product-price`) |
| Discount | Optional | type (None/Fixed/%) + value, capped at line gross |
| Tax | Optional | rate dropdown (`api/tax-rates/search`); **locked without `sales.tax_override`** — defaults to the product's rate |
| Line Total | — | live `calcLine` result |

**Per-line math:** `gross = qty × price` → line discount → `net` → tax
(`inclusive` extracts tax from net; `exclusive` adds on top) → `lineTotal`.

### Edit Item modal

Unit price, discount type/value, per-line note; live Gross / Discount /
Tax / Line Total preview. Reached by clicking the product name.

## Pricing sections

All optional.

- **Invoice Discount** — None / Fixed / %, applied to the lines subtotal
  (capped at it).
- **Order Tax** — rate from `api/tax-rates/search`, applied to the
  post-invoice-discount base.
- **Shipping Details** — sale person (`api/users/search`), address, charges,
  status (Pending/In Transit/Delivered/Cancelled), delivered to, delivery
  person, shipping document.
- **Notes** — free text.

### Grand total order

```
Σ lineTotals → − invoice discount → + order tax → + shipping = Grand Total
```

The Financial Summary panel shows every step plus Amount Paid / Balance Due.

## Payment collection (new, non-draft sales)

- "Collect payment now" checkbox → Method\* (Cash / Bank Transfer / Cheque /
  Mobile Money / Cash Unlinked / **Store Credit** — registered customers
  only, drawn down from `customers.credit_balance`), Amount\*, Payment
  Date\* — all three `required_if:payment.enabled` — plus optional
  Reference No and notes.
- **Deposit Into** — payment-account picker, only when the **Accounting**
  module is enabled (`accounting/api/payment-accounts`).
- Cash overpayment → green **Change Due** panel. Non-cash overpayment →
  red warning and the save is blocked.
- Partial/zero payment leaves a **Balance Due** → amber panel; the balance
  then runs through `CreditPolicy` against the customer's credit limit
  (422 `credit_limit_exceeded`, or `customer_required` for a walk-in with
  a due balance).

## Saving

`POST api/sales` (new) or `PUT api/sales/{id}` (edit). Every submit carries
a per-attempt `client_request_id` (`useIdempotentSubmit` + double-click
guard) — retries cannot double-post.

- **Create/Update Sale (COMPLETED)** — deducts stock **multi-batch FEFO**
  for `lot_batch_tracking`/`expiry_tracking` products without an explicit
  batch (earliest-expiring batches consumed until the line is covered;
  the first batch stamps the item — same convention as draft→complete and
  quotation/proforma convert). Untracked products stay unbatched unless a
  batch is explicitly chosen.
- **Per-batch attribution** — every consumed portion lands a
  `sale_item_batches` row (`{batch_id, quantity}`), so a 20-unit line
  drawn 10×A + 10×B records both. `batch_id` on the item stays the first
  lot for display/back-compat; the stock movement notes the split
  ("Batch: A (split: A×10 + B×10)"); the View Sale page lists each lot
  with its qty. **Resalable returns restock pro-rata across the actual
  lots** (not wholesale into the first), and sale edit/delete/draft/
  proforma/quotation conversion reverses per-lot. Generates the
  final invoice, posts the collected payment. On success, if
  `receipt_settings.auto_print` is on it auto-opens the print flow:
  thermal → animated `ReceiptPrintModal`; PDF → silent iframe
  `window.print()`.
- **Draft save** — no stock, no payment, no printing.
- **Save as Quotation / Save as Proforma** — new sales only; posts to
  `api/quotations` / `api/proformas` as DRAFT (quotation validity = sale
  date + 30 days), no stock deducted, then auto-prints the PDF.

## Editing a completed sale

- Amber banner + mandatory **Reason** (≥3 chars) — the edit is audited and
  reported to managers (`edit_reason` in the payload).
- Branch is locked; payment collection is replaced by a note pointing to
  the Sales list's Payment action.
- Server-side `CreditPolicy` re-asserts on the new `balance_due`
  (lowering/keeping an over-limit due is allowed — it's a correction, not
  new credit).

## Expiry

- COMPLETED saves pre-check selected batches client-side; expired picks
  raise the **Expired Product Warning** modal listing batch + expiry.
  The modal's Confirm button bypasses only the *client* check — the server
  (`BatchExpiryPolicy`) still 422s expired batches, so the real remedy is
  a stock adjustment/write-off, not the confirm.

## Edge cases & rules

- **Required fields** — `sale_date` + ≥1 line (`product_id`, `quantity >
  0`, `unit_price ≥ 0` per line; `discount_type`/`discount_value` are
  always sent); `branch_id` only for restricted users; payment
  `method`/`amount`/`date` only when collection is enabled; `edit_reason`
  (≥3 chars) on completed-sale edits. Everything else is optional.
- Quantity must be an integer > 0; at least one product required.
- Over-stock qty is blocked visually (red border, disabled buttons) and
  again in `validate()` for real saves.
- Stock can change between form load and save — the server re-validates;
  treat the green numbers as advisory.
- On edit, a line's `tax_type` is reconstructed from the stored totals
  (`line_total == net_base` ⇒ inclusive) since `sale_items` stores no
  `tax_type` column — visible only if amounts look off in exotic edits.

## Errors — Create / Edit Sale

Every failure path for `POST api/sales`, `PUT api/sales/{id}` (and the
draft→complete endpoint), from client-side guards to transactional
rejections. All server errors surface as a toast of
`err.response.data.message`; structured flags
(`register_required`, `backdate_denied`, `tax_override_required`,
`branch_required`) travel in the body for clients that want them.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Empty cart | 0 rows with a product picked | "Add at least one product to the sale" |
| Quantity ≤ 0 | per filled row | "Quantity must be greater than 0 for {product}" |
| Over-stock | `qty > available_qty` on a stock-tracked row (skipped for drafts) | "Insufficient stock for {product}. Available: N" + red row border "Max: N" and save/complete buttons disabled via `stockErrors` |
| Overpayment | `payment.amount > grand total` and method ≠ cash | "Overpayment is only allowed for cash payments" |
| Missing edit reason | completed-sale edit, `editReason.trim() < 3` | "A reason is required to edit a completed sale" |

Line/batch availability is also re-fetched on branch change
(`api/sales/search-products`); a failed refresh keeps stale rows — the
server-side checks below still guard the write.

### 422 Validation errors

`POST`/`PUT` share the same rule set; `edit_reason` is required
(≥3 chars) only on completed-sale edits.

| Field | Rule → error |
|---|---|
| `sale_date` | required, date |
| `due_date` | `after_or_equal:sale_date` |
| `status` | `DRAFT\|COMPLETED` only |
| `items` | required array, **min:1** |
| `items.*.product_id` | required + `TenantRule::exists('products')` → "invalid" for foreign-company/nonexistent products; **inactive products rejected** on store and for newly added lines on update (lines already on the document are grandfathered) |
| `items.*.batch_id` | `TenantRule::exists('product_batches')` |
| `items.*.quantity` | required numeric ≥0.01 |
| `items.*.unit_price` | required numeric ≥0 |
| `items.*.discount_type` / `discount_value` | required `NONE\|FIXED\|PERCENTAGE` / numeric ≥0 |
| `items.*.tax_rate` | ≤100 (legacy field, never trusted — server re-derives from `tax_rate_id`) |
| `items.*.tax_rate_id` / `order_tax_rate_id` | tenant exists **and `is_active`** |
| `customer_id` | `TenantRule::exists('customers')` — anonymous = Walk-in |
| `sales_person_id` | `TenantRule::companyUser()` |
| `invoice_discount_type` / `order_tax_rate` / `shipping_*` | `NONE\|FIXED\|PERCENTAGE` / ≤100 / status enum `PENDING\|IN_TRANSIT\|DELIVERED\|CANCELLED`, charges ≥0 |
| `payment.method/amount/date` | `required_if:payment.enabled,true`; method ∈ `CASH,BANK_TRANSFER,CHEQUE,MOBILE_MONEY,CASH_UNLINKED,STORE_CREDIT` |
| `payment.payment_account_id` | `AccountingPoster::paymentAccountRule()` |
| `edit_reason` | required ≥3 ≤1000 chars on completed edits |

### 403 errors

| Message | Cause |
|---|---|
| "You do not have permission to perform this action." | `sales.create` / `sales.edit` missing (`@sales` mapping), or fail-closed `Forbidden.` |
| "Attributing a sale to another salesperson requires the sales.manage permission." | `sales_person_id` ≠ actor without `sales.manage` |
| "Editing a completed sale requires the sales.edit_completed permission." | PUT on a COMPLETED sale without `sales.edit_completed` |
| "Changing a line's tax rate requires the sales.tax_override permission." (+ `tax_override_required`, `violations[]`) | submitted `tax_rate_id` differs from the expected (stored/product) rate without `sales.tax_override` — exact-match (F6): `sales.manage` does **not** satisfy it |

### 422 business-rule errors

| Message | Meaning |
|---|---|
| "Select a branch before creating a sale." (`branch_required`) | branch-restricted user has no resolvable working location — a NULL-branch sale would be invisible to them |
| "Open a register before moving cash. Cash payments and refunds must go through an open drawer." (`register_required`) | COMPLETED + cash/CASH_UNLINKED payment > 0 with no open register; bypass: `sales.cash_without_register` |
| "Backdating the {sale date\|payment date} requires the {permission} permission." (`backdate_denied`) | `BackdatePolicy` — dates before today are gated |
| "Batch X does not belong to product Y." | `batch_id` points at another product's batch (checked twice: pre-check + atomic deduct) |
| "Batch X … belongs to a different branch." / "is not available at the selected branch. Re-select the batch." | batch exists but lives at a different location |
| "Batch X … expired on {date}. Expired stock cannot be sold." | `BatchExpiryPolicy` — no override exists; on edit, only *newly introduced* expired batches are blocked (existing ones restore + re-deduct net-zero) |
| "Only expired stock remains for {product} at this location. Write it off via a stock adjustment before selling." | `assertNotOnlyExpiredStock` — on every path (create/complete/edit/quotation/proforma convert) the **whole line** must be coverable by unexpired stock (`on_hand − expired < qty`); a line only partially covered by sellable batches is refused rather than quietly debiting the rest from expired stock. On edit, units already sold through batches that have since expired are grandfathered (net-zero rewrites still pass) |
| "Insufficient stock … Available: N, Requested: M" | pre-check **and** atomic guarded decrement inside the transaction — a concurrent checkout taking the last units makes the decrement return 0 rows and the whole sale rolls back to 422 |
| "Overpayment is only allowed for cash sales." | non-cash payment > grand total (excess cash becomes `change_given`, that's why cash is exempt) |
| "A customer is required for unpaid or partially paid sales." | `CreditPolicy` — `balance_due > 0` with no customer |
| "Customer {name} is inactive and cannot take on new credit." (`customer_inactive`) | `CreditPolicy` — due increase for a deactivated customer; even `sales.credit_override` cannot bypass it |
| "Credit limit exceeded for {name}. Available credit: X." | `CreditPolicy` under `FOR UPDATE` row lock; `sales.credit_override` bypasses |
| "Only draft or completed sales can be edited." | PUT on a sale in another status |
| "Inactive records cannot be used: {names}" | `TenantRule::assertActive` — a deactivated product on a new sale, or newly added to an edited one (lines already on the doc are grandfathered so corrections aren't stranded) |
| "Cannot change the branch of a completed sale." | stock already moved at the original branch |
| "Completed sales must remain completed when edited." | status downgrade COMPLETED→DRAFT |
| "Cannot remove items that have recorded returns — the return history must keep its line references." | edit deletes a `sale_items` row that `sales_return_items.original_sale_item_id` points at — the cascade would silently erase the return's lines. Keep the line (it can still be edited in place) or leave the sale untouched |

**Item-line diffing on edit.** `PUT api/sales/{id}` does not
delete-and-recreate: submitted `items.*.id` update in place, unmatched
existing lines are recycled for new rows, and only leftovers are
deleted (with the returns guard above). Sales lines stay stable so
return references survive routine edits.
| "One or more sale items do not belong to this sale." | `items.*.id` referencing another sale's row |
| "Use the payment action to record payments for completed sales." | `payment.enabled` + amount on a completed-sale edit |
| "The updated sale total cannot be less than the payments already recorded for this sale." | edit would undercut `Σ sale_payments.amount` |
| "This sale was modified by another request. Reload and try again." | `StateLock` optimistic check inside the transaction — concurrent double-complete |
| Draft→complete (`POST …/complete`) | "Only draft sales can be completed." / "Some draft items are out of stock or insufficient. Please restock before completing." + the same batch/expiry/insufficient guards re-run atomically at completion |

### Non-error edge behaviors

- **Idempotent replay** — a double-submit/retry with the same
  idempotency key returns the *first* sale with `replayed: true`
  instead of a duplicate invoice (unique-index loser gets the winner's
  row).
- Success on COMPLETED writes `AccountingPoster.postSale` +
  `new_sale` notification inside the same transaction — a posting
  failure rolls the sale back.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/sales/next-invoice-no` / `next-draft-no` | Document number |
| `GET api/branches/search` / `api/branches/{id}` | Branch picker |
| `GET api/sales/{id}?for_edit=1` | Load sale into the form |
| `POST api/sales` · `PUT api/sales/{id}` | Save / update |
| `GET api/sales/search-products` | Product picker (branch-scoped) |
| `GET api/customers/{id}/balance` | Credit hint |
| `GET api/sales/customer-product-price` | "Prev" price hint |
| `GET api/tax-rates/search` | Tax dropdowns |
| `GET api/users/search` | Sale person picker |
| `GET accounting/api/payment-accounts` | Deposit-into (Accounting module) |
| `POST api/quotations` / `api/proformas` | Alt-document save |
| `GET api/sales/{id}/receipt` / `print-pdf` | Post-save print |

## Related pages

[Sales list](sales.md) · View Sale · Quotations · Proformas ·
Customers (credit limit) · Products (stock/batches) ·
Company Settings → Receipt Settings (auto-print, mode).
