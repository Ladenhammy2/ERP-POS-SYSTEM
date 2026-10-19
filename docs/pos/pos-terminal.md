# POS Terminal

> The cashier-facing sales screen: product grid + live cart, barcode
> scanning, cash register management, held sales, and one-tap checkout —
> running full-screen (the sidebar is hidden while it's open).

**Status:** draft
**Navigation:** Sidebar → POS Terminal · also the "POS" button in the top
header and mobile tab bar
**Key:** `pos.terminal`
**Frontend:** `resources/js/modules/posbot/pos/PosTerminalPage.jsx`
**Permission:** `pos_terminal.view`
**Scope:** Sales post to the working location (session branch); product
stock, the active register and held sales are all branch-scoped.

---

## Purpose & Scope

**Purpose.** The cashier checkout screen — the fast sell path. Find
products, build a cart, take payment and hand over the receipt, with the
register session and terminal lock wrapped around the shift.

**In scope**

- Terminal lock / unlock and the cashier PIN
- Top bar and the register session it reflects
- The catalog panel — search, barcode scan, category browse
- The cart panel ("Current Order"), its action buttons, and the checkout
  modal (tenders, change due)
- Held sales — park and resume orders
- Register open / close and the system settings that change terminal
  behavior

**Out of scope**

- Back-office sale creation and editing — [create-sale.md](create-sale.md)
- The draft-sales list and lifecycle outside the terminal — [sales.md](sales.md)
- Register history, Z-reports and reconciliation — [reports-registry.md](reports-registry.md)

## Terminal lock

- The terminal opens **locked** — the signed-in user's password is required
  (`POST api/auth/verify-password`). This is a screen lock, not a login;
  the session stays alive underneath.
- **Idle lock**: after `pos_idle_lock_minutes` of inactivity (company
  setting, default 5) the screen locks again. Any mouse/keyboard/touch
  activity resets the timer.
- The 🔒 button in the top bar locks manually — walk-away security for a
  shared till.

## Top bar

| Control | Notes |
|---|---|
| Back | Returns to the dashboard (the sidebar is hidden on this page). |
| Invoice # | Preview of `api/sales/next-invoice-no` for the next sale. |
| Sale Date | Defaults to today (company timezone). |
| Retail / Wholesale | Price-type toggle — sets which product price applies. |
| Location picker | Working branch. Company-level users get "(Head Office)" = branch NULL. **Switching clears the cart** (confirm prompt), since stock/pricing are per-branch. Restricted users must pick a branch before selling. |
| **Held Sales** (badge) | Opens the held-sales list; badge shows the count. |
| Register chip | Green `register_no` + expected cash when open; otherwise an **Open Register** button — auto-prompted when none is active. |
| ↓ Cash In/Out | Opens the movement modal. |
| 🔒 Close Register | Opens the close modal. |
| 🕘 History | Register history modal. |
| 🔒 Lock | Lock the terminal now. |

## Left panel — product catalog

- **Search box** (autofocus) — name/SKU/barcode search against
  `api/sales/search-products`, debounced 300ms, 30s result cache. A single
  exact hit auto-adds to the cart — that's how USB wedge scanners work
  (they type the code + Enter; Enter submits immediately).
- **Camera scan** (barcode icon) — `html5-qrcode` modal: EAN-13/8, UPC-A/E,
  Code 128/39, QR. Exact SKU match or unique barcode adds to cart; multiple
  products sharing a barcode fall back to the results dropdown (never
  guesses).
- **Category chips** — All + each category (`api/product-categories/search`).
- **Product grid** — cards with image, name, price, and a stock badge:
  green `N · IN STOCK`, amber `N · REORDER` (at/below `reorder_level`, default 5),
  red `SOLD OUT` (disabled). Stock is per working location. Infinite scroll
  (60 at a time; remaining pages prefetch silently in the background).

## Right panel — cart ("Current Order")

- **Customer** picker — blank = Walk-in Customer.
- **Cart table** — Product (click name → Edit Item modal: price, discount,
  note), Qty with −/+ steppers (integer only, red border + "Max: N" over
  stock), Price, line Subtotal. A **Clear** link empties the cart.
- **Discount** — invoice-level None / Fixed / % (capped at the lines total).
- **Order Tax** — configured rates from `api/tax-rates/search`, applied to
  the post-discount base.
- Totals stack: Subtotal → −Line Discount → −Invoice Discount → +Tax →
  **Total** (= grand total; no shipping at the till).

### Action buttons

| Button | Requires | Effect |
|---|---|---|
| **Hold** | non-empty cart | Saves the whole cart to `pos_holds` (`POST api/pos-holds`) — parked for later, no sale row, no stock touch. |
| **Sales Due** | open register + no stock errors | COMPLETED sale **with no payment** — stock deducted, invoice issued, balance owed → credit-limit rules apply (walk-in + due = refused). Auto-prints per settings. |
| **Make Quotation** | non-empty cart | DRAFT quotation (`api/quotations`, valid 30 days), prints its PDF, no stock. |
| **Make Proforma** | non-empty cart | DRAFT proforma (`api/proformas`), prints PDF, no stock. |
| **Save Draft** | non-empty cart | DRAFT sale, no stock/payment — completes later from the Sales → Drafts tab. |
| **Checkout · {total}** | open register + no stock errors | Payment modal → COMPLETED sale + payment. |

### Checkout modal

Total Due banner → payment method tiles (Cash, Bank Transfer, Cheque,
Mobile Money, Cash Unlinked, **Store Credit** — registered customers
only; the tile shows the customer's held balance, fetched via
`api/customers/{id}/balance` on selection) → Deposit Into (payment
accounts, Accounting module only — hidden for Store Credit, which has no
ledger tender account of its own) → **Amount Received** with quick
buttons (Exact / 100 / 200 / 500) → Change Due (green, cash only —
non-cash overpayment is blocked; store credit over the held balance
422s server-side) → Notes → **Complete Sale**.

On success: `POST api/sales` (status COMPLETED + payment block), the
register refreshes, a toast shows any change due, the cart clears, and
**auto-print** fires unless `receipt_settings.auto_print` is off —
thermal mode opens the animated `ReceiptPrintModal`, PDF mode prints
silently via iframe.

### Held sales

Modal listing parked carts (reference, item count, customer, date, total).
**Resume** restores the full cart/customer/date/discounts and deletes the
hold (a hold owned by another cashier may only be resumed — the delete can
403 and it stays parked). **Delete** is permanent.

## Registers

| Modal | Fields | Endpoint |
|---|---|---|
| **Open** | Opening float, payment account (Accounting), notes. If the server says `branch_required`, a branch picker appears first and the session branch switches with it. | `POST api/pos-registers/open` |
| **Close** | Summary (register #, float, cash sales, pay-ins, payouts, expected cash) + counted cash → live **variance** (green over / red under). Notes optional. | `POST api/pos-registers/{id}/close` |
| **Cash In/Out** | PAYIN / PAYOUT toggle, amount, contra account (Accounting; default Owner's Equity), reason. Idempotent submit. | `POST api/pos-registers/{id}/movements` |
| **History** | Past registers: status, user, opened-at, opening/expected/variance. | `GET api/pos-registers` |

Checkout and Sales Due are **disabled until a register is open** — the
terminal auto-prompts to open one.

## Edge cases & rules

- **No register, no sale** — Checkout/Sales Due stay disabled; Hold, Draft,
  Quotation and Proforma still work.
- **Branch switch = cart wipe** — stock figures are location-specific, so a
  cart can't survive a location change.
- **Expired batches** — checkout/Sales Due pre-check batch expiries; the
  warning's Confirm only bypasses the client check — `BatchExpiryPolicy`
  still 422s truly expired picks server-side.
- **Duplicate barcodes** — an ambiguous scan shows the dropdown rather than
  guessing.
- **Idempotency** — checkout, holds, drafts, movements all carry
  `client_request_id`; double-clicks can't double-post.
- **Every register event is audited** — open writes an `opened` row
  (float, account, branch), close writes `closed` (counted vs expected,
  variance, totals) in the **same transaction as the status flip and
  variance journal**, and every PAYIN/PAYOUT writes `register_payin`/
  `register_payout`. Module `pos_register`.
- **Mobile** — bottom Products/Cart tab bar swaps the two panels.
- **Price type** is per-terminal-session (Retail/Wholesale toggle in the
  top bar), not per line.

## Errors — POS Terminal

Failure paths across the terminal's own endpoints (register, holds,
unlock, catalog). Checkout/Sales Due/Save Draft post to `api/sales` —
their server-side rejections are itemized in
[Create / Edit Sale → Errors](create-sale.md#errors--create--edit-sale)
(`register_required`, `backdate_denied`, expired batch, insufficient
stock, credit limit, `tax_override_required`, idempotent replay) and
apply verbatim here.

### Terminal lock

| Error | Trigger | Surface |
|---|---|---|
| 422 "Incorrect password." | wrong password on `api/auth/verify-password` | inline message under the password field; each failure writes a `terminal_unlock_failed` audit row |
| 422 | empty password body | "The password field is required." |
| 429 | repeated failures — route is `throttle:password-change` | Too Many Attempts — lock screen stays |

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Out of stock | `track_stock` && qty ≤0 on card tap / exact scan match | "{product} is out of stock"; the grid card is also disabled |
| Empty cart | Checkout / Sales Due / Draft / Hold / Quote / Proforma | "Cart is empty" |
| No branch | complete / due / draft / register-open with no working location | "Select a branch before …" |
| Stock errors | any cart row over its `available_qty` | "Some items have insufficient stock"; per-row "Quantity must be greater than 0 for {product}"; Checkout + Sales Due disabled |
| Resume hold | `GET api/pos-holds/{id}` fails | "Could not load held sale data" |
| Camera | `html5-qrcode` can't start | "Could not start the camera scanner" |

Ambient fetches degrade silently instead of erroring: payment accounts,
chart-of-accounts, tax rates, branch options and the product search all
fall back to empty lists; a failed search keeps the current results.

### Registers (GET: `pos_register.view` \| `pos_reports.registry` \| `pos_terminal.view`; writes: `pos_register.manage` — `api/pos-registers/*`)

| Message | Status | Cause |
|---|---|---|
| "Select a branch before opening a register." (`branch_required`) | 422 | branch-restricted user opening while on "All Branches" / Head Office |
| "You already have an open register at this location. Close it before opening a new one." | 422 | one OPEN register per user+location — the check+insert runs under `FOR UPDATE` so concurrent opens can't both pass |
| "Register is already closed." | 422 | close on a non-OPEN register — checked twice: pre-check and compare-and-set update **inside one transaction with the variance journal + audit row** (a concurrent close finds 0 rows; a journal failure rolls back the close instead of leaving a closed drawer with no posting) |
| "You can only close your own register." | 422 | `register.user_id ≠ actor` — managers can't force-close either |
| `closing_cash_count` required, numeric ≥0 | 422 | missing count on close |
| "Cannot add movements to a closed register." | 422 | movement on closed drawer |
| "You can only modify your own register." | 422 | movement on another cashier's drawer |
| `type` required `PAYIN\|PAYOUT`, `amount` required ≥0.01 | 422 | movement validation |
| "A reason is required for cash payouts." | 422 | PAYOUT with blank reason (pay-ins don't need one) |
| "Payout of X exceeds the cash currently in the drawer (Y)." | 422 | drawer can't dispense what it doesn't hold — movements serialize on a register row lock so concurrent payouts can't both pass |

`opening_float` ≥0, `payment_account_id`/`contra_account_id` validated by
`AccountingPoster` rules; movements carry `client_request_id`
(idempotent replay returns `replayed: true`, never a double entry).

### Held sales (GET: `pos_holds.view` \| `pos_terminal.view`; writes: `pos_holds.manage` \| `pos_terminal.view`; `api/pos-holds/*`)

| Error | Status | Cause |
|---|---|---|
| `sale_date` required, `cart_payload.items` array min:1 | 422 | hold validation — `grand_total`/`item_count` sent by the client are ignored and recomputed server-side |
| "Only the cashier who created this hold (or a manager) can delete it." | 403 | `created_by ≠ actor` without `sales.manage` — **resume of another cashier's hold succeeds but the cleanup delete 403s, leaving the hold parked** |
| Idempotent replay | — | double-submit returns `replayed: true` |

### Catalog / search permission splits

| Endpoint | Permission | Effect when missing |
|---|---|---|
| Page itself | `pos_terminal.view` | no terminal |
| `api/sales/search-products` | `sales.create` | search box / scanner lookups 403 — grid still browses |
| `api/products?pos=1` | `products.view` | empty catalog |
| `api/sales/next-invoice-no` | `sales.create` | invoice preview blank |
| `POST api/sales` | `sales.create` | all sale actions 403 |
| `GET api/sales/{id}/receipt|pdf` | `sales.print` | post-sale print fails |
| `GET api/pos-registers/*` (active/index/summary/show) | `pos_register.view`, `pos_reports.registry`, or `pos_terminal.view` | read-only register state |
| `POST api/pos-registers/*` (open/close/movements) | `pos_register.manage` | register modals 403 |
| `GET api/pos-holds` (list/count/show) | `pos_holds.view` or `pos_terminal.view` (`pos_holds.manage` satisfies `.view` via expansion) | hold list 403 |
| `POST/DELETE api/pos-holds` | `pos_holds.manage` or `pos_terminal.view` | hold create/delete 403 |

A cashier needs `pos_terminal.view` **plus** `sales.create` to actually
ring anything up, and `pos_register.manage` to open/close the drawer;
the UI doesn't hide buttons for missing grants — the
API's generic 403 toast is the feedback.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `POST api/auth/verify-password` | Terminal unlock |
| `GET api/sales/search-products` | Search + scan lookups |
| `GET api/products` (paged, `pos=1`, `branch_id`) | Grid catalog |
| `GET api/product-categories/search` | Category chips |
| `GET api/sales/next-invoice-no` | Invoice preview |
| `POST api/sales` | Checkout / Sales Due / Save Draft |
| `POST api/quotations` / `api/proformas` | Alt documents |
| `GET/POST/DELETE api/pos-holds[...]` | Held sales |
| `GET api/pos-registers/active` · `POST .../open` · `{id}/close` · `{id}/movements` · `GET api/pos-registers` | Register lifecycle |
| `GET api/branches/search` / `accessible` · `POST api/branch/switch/{id}` / `clear` | Working location |
| `GET api/tax-rates/search` | Order tax |
| `accounting/api/payment-accounts` · `accounts` | Accounting module integration |
| `GET api/sales/{id}/receipt` / `pdf` | Post-sale print |

## Settings that affect it

- `receipt_settings.mode` — `thermal` (animated receipt preview) vs `pdf`.
- `receipt_settings.auto_print` — auto-print after a completed sale.
- `receipt_settings.paper_width` — 58mm / 80mm roll width.
- `pos_idle_lock_minutes` — idle lock timeout (default 5).

## Related pages

[Sales list](sales.md) · [Create/Edit Sale](create-sale.md) ·
[View Sale](view-sale.md) · Products · Cash register reports ·
Company Settings (receipt + idle lock).
