# Sales

> Central listing for every sale — completed invoices, drafts, proformas and
> returns — with document printing, payment collection, status conversions and
> deletion to the recycle bin.

**Status:** draft
**Navigation:** Sidebar → Sales
**Frontend:** `resources/js/modules/posbot/sales/SalesPage.jsx`
**List endpoint:** `GET api/sales` (server-side table: search, sort,
pagination, `status`, `with_counts`, `date_from`/`date_to`, filters)
**Permissions:** `sales.manage` to view the page; per-action codes below
**Scope:** Company + branch scoped — branch-restricted users see only their
assigned locations; the Branch filter unions ("All Assigned Branches") by
default for restricted users.

---

## Purpose & Scope

**Purpose.** The central working list for every sale document — the
operational hub where staff find sales, print documents, collect and manage
payments, complete drafts, and send records to the recycle bin.

**In scope**

- Four embedded tabs — Sales (COMPLETED), Drafts, Proforma Invoices and
  Sales Returns — with live count badges on the active filter
- The sales list itself: columns, search, sort, status/date/location
  filters and export
- Row actions on the Sales tab (view, print, edit, record / edit / delete
  payment, delete) and on Drafts (complete, edit, delete)
- The sale status lifecycle as seen from the list (DRAFT → COMPLETED,
  return markers)

**Out of scope**

- Building or editing a sale's contents — [create-sale.md](create-sale.md)
- One sale's full detail and print output — [view-sale.md](view-sale.md)
- Proforma and return lifecycles in depth — [proformas.md](proformas.md),
  [sales-returns.md](sales-returns.md)
- Reconciling collected cash against the drawer — [reports-registry.md](reports-registry.md)

## Layout

### Tabs (all four render inside this page)

| Tab | Shows | Count badge | Gate |
|---|---|---|---|
| **Sales** | status = COMPLETED / PARTIALLY_RETURNED / FULLY_RETURNED (multi-status filter param) | count in title | `sales.manage` |
| **Drafts** | status = DRAFT | count in title | `sales.drafts.manage` |
| **Proforma Invoices** | embedded `ProformasPage` | — | `sales.proformas.manage` |
| **Sales Returns** | embedded `SalesReturnsPage` | — | `sales.returns.manage` |

Tab badges show live counts fetched with the list query
(`api/sales?...with_counts=1`). Switching tabs does not navigate away.

### Header action (per active tab)

| Tab | Button | Permission |
|---|---|---|
| Sales | **New Sale** → `pos.add_sale` | `sales.create` |
| Drafts | **Create Draft** → `pos.add_draft` | `sales.drafts.create` |
| Proforma | **Create Proforma** → `pos.add_proforma` | `sales.proformas.create` |

### Table columns

| Column | Source | Notes |
|---|---|---|
| Invoice # | `invoice_no` | monospace; red ↩ icon + tooltip when `total_returned_amount > 0` |
| Customer | `customer.name` / `customer.phone` | falls back to "Walk-in Customer" |
| Branch | `branch.name` | hidden on mobile; falls back to company name |
| Sale Date | `sale_date` | company date format |
| Price Type | `price_type` | `retail` (indigo badge) / `wholesale` (blue badge); hidden on mobile |
| Grand Total | `grand_total` | currency-formatted |
| Cash Paid | `amount_paid` | currency-formatted |
| Balance Due | `balance_due` | currency-formatted |
| Method | `payment_methods[]` | small chips per method used (`cash`, `card`, …); hidden on mobile |
| Payment | `payment_status` | `UNPAID` red / `PARTIALLY_PAID` amber / `PAID` green |
| Status | `status` | `COMPLETED` green, `PARTIALLY_RETURNED` / `FULLY_RETURNED` indigo, `DRAFT` amber, `CANCELLED` red |

**Totals footer:** sums Grand Total, Cash Paid and Balance Due across the
currently loaded rows. When any loaded row has returns, the Total cell
adds a red **Net** line (`Σ grand_total − Σ total_returned_amount`) —
invoices stay as-issued (gross), the footer shows the return-adjusted
reality.

**Row click** opens the read-only **Sale View modal** (`SaleViewModal`) with
line items, summary, Return / Make Draft / Print shortcut buttons.

### Search, filters, export

- **Search** — invoice # or customer name (`searchable`, server-side).
- **Date range picker** — sits beside search; filters `sale_date`; cleared
  by the "Clear all" button inside filters.
- **Filter dropdowns** — all multi-select:
  Status · Payment status · Payment method (matches `payment_methods`
  array) · Price Type · Customer (async search via `api/customers/search`) ·
  Branch (context picker — auto-selects the user's sole branch, or
  "All Assigned Branches" when restricted) · Added By.
- **Export** — `exportable`, downloads `sales` / `draft-sales` export of the
  filtered set.
- Pagination and sort are server-side (`useServerTable`).

---

## Row actions

Shown per row, gated by both permission and row state.

### Sales tab

| Action | Permission | Visible when | Behavior / side effects |
|---|---|---|---|
| **View** | `sales.manage` | always | Full sale detail page (`pos.view_sale`). |
| **Edit** | `sales.edit`, or `sales.edit_completed` for COMPLETED | DRAFT or COMPLETED | Edit page (`pos.edit_sale`). Editing a COMPLETED sale re-asserts credit policy. |
| **Print Receipt / Print Invoice** | `sales.print` | always | Label follows `receipt_settings.mode`: thermal → animated `ReceiptPrintModal` (live rollout preview, then `window.print()` on demand); PDF → system dialog in a modal iframe. |
| **Print Packing Slip** | `sales.print` | always | `api/sales/{id}/packing-slip/print` in modal iframe → print. |
| **Print Delivery Note** | `sales.print` | always | `api/sales/{id}/delivery-note/print` in modal iframe → print. |
| **View Payment** | `sales.payment` | `amount_paid > 0` | Modal listing recorded payments; edit/delete individual payments inline (`PUT`/`DELETE api/sales/{id}/payments/{pid}`). |
| **Payment** | `sales.payment` | live (`COMPLETED`/`PARTIALLY_RETURNED`) + `balance_due > 0` | `PaymentFormModal` → `POST api/sales/{id}/payments`; supports change-given, collected-by, per-payment `client_request_id` idempotency. |
| **Convert to Quotation** | `sales.create` | COMPLETED | Confirm modal → `POST …/convert-to-quotation`: reverses stock, deletes movements/payments/lines, creates draft quotation (30-day validity), marks sale **CONVERTED** (audit row kept, hidden from tabs). |
| **Make Draft** | `sales.edit_completed` | COMPLETED | Confirm modal → `POST …/make-draft`: restores stock, deletes movements + payments, clears batch assignments, sets UNPAID + DRAFT, keeps the original invoice # on the draft. |
| **Make Proforma** | `sales.create` | COMPLETED | Confirm modal → `POST …/make-proforma`: same reversal as quotation, creates draft proforma; sale marked CONVERTED. |
| **Send Notification** | `notifications.send` + Notifications module enabled | not CANCELLED | Opens `NotificationSendDialog` with a per-document template. |
| **Return** | `sales.return` | `COMPLETED`/`PARTIALLY_RETURNED` | `pos.add_return` with the sale preselected; returns reduce `balance_due`, move the sale through PARTIALLY_RETURNED → FULLY_RETURNED, and queue notifications. |
| **Delete** | `sales.delete` | always | Confirm dialog → `DELETE api/sales/{id}`: reverses stock, batches and payments; row moves to **Recycle Bin** (not a hard delete). **Blocked (422) when the sale has returns** — cancel them first. |

### Drafts tab

| Action | Permission | Behavior |
|---|---|---|
| View | `sales.drafts.manage` | Read-only detail. |
| Edit | `sales.drafts.edit` | Edit draft (`pos.edit_draft`). |
| **Convert to Sale** | `sales.drafts.create` | Confirm modal → `POST api/sales/{id}/complete`: checks availability per item, assigns batches **FEFO**, deducts stock + logs movements, generates the final invoice #, sets UNPAID + COMPLETED, then opens the sale view. If stock is short, a 422 returns a per-item shortage table (Draft / Available / Short by) and the Complete button locks until corrected. |
| Print Receipt / Invoice | `sales.drafts.print` | Same print pipeline as Sales tab. |
| Delete | `sales.drafts.delete` | Confirm → recycle bin. |

---

## Statuses & lifecycle

```
QUOTATION/PROFORMA (separate docs)
        │  convert / complete
        ▼
      DRAFT ──complete──▶ COMPLETED ──return──▶ PARTIALLY_RETURNED
        │                   │  │                │               └──more returns──▶ FULLY_RETURNED
        │                   │  │                └─cancel last return──▶ COMPLETED
        │                   │  └─ convert-to-quotation / make-proforma
        │                   │      → status CONVERTED (audit only, hidden)
        ▼                   ▼
   edit / delete      make-draft (reverse) / delete
   (recycle bin)        (recycle bin)
```

- **DRAFT** — no stock movement; editable; invoice # preserved if it ever
  completed once.
- **COMPLETED** — stock deducted (FEFO), invoice issued, payments allowed,
  credit-limit enforced when `balance_due > 0`.
- **PARTIALLY_RETURNED / FULLY_RETURNED** — live sale lifecycle; return
  documents changed money/stock so the invoice can't be deleted,
  reverted, or converted — cancel the returns first. Payments still post
  to partially-returned sales; the remaining due is computed against
  `grand_total − total_returned_amount`.
- **CONVERTED** — tombstone after quotation/proforma conversion; kept for
  audit, excluded from both tabs.
- **Payment status** (`UNPAID` / `PARTIALLY_PAID` / `PAID`) is derived
  from `amount_paid` vs `grand_total − total_returned_amount` and moves
  automatically as payments post.

---

## Edge cases & rules worth knowing

- **Partial returns** show a red ↩ badge on Invoice # with the returned
  total in the tooltip, and the status column reads `PARTIALLY_RETURNED`.
- **Convert/Revert are destructive to payments** — Make Draft and both
  conversions *delete* recorded payments (not refund them); the confirm
  modals say so explicitly.
- **Credit limit** — completing a draft or editing a completed sale can be
  refused (422) if the customer's balance would exceed `credit_limit`;
  the prompt offers an override only to users with `sales.credit_override`.
- **Shortage on complete** — drafts are only stock-checked at completion;
  stock may have been sold since the draft was written, so expect the
  shortage table on busy days.
- **Delete ≠ destroy** — everything goes to the Recycle Bin and can be
  restored; stock is reversed either way.
- **Branch filter default** — unrestricted users default to "All Branches"
  (option `all`); restricted users to "All Assigned Branches" (option
  `restricted_union`).
- **Idempotent payments** — each payment modal session sends a unique
  `client_request_id`, so double-clicks/retries can't double-post.
- **Returned-sale guards** — a sale with recorded returns can't be
  deleted, made-draft, or converted to a proforma/quotation (the
  controllers 422 before touching status). Its lines can still be edited
  — but a line that has returns can't be dropped or reduced below the
  already-returned quantity.
- **Store credit** — `STORE_CREDIT` is a first-class payment method: it
  draws down the customer's `credit_balance` (issued by store-credit
  refunds or exchange leftovers), needs a registered customer, and shows
  in the Method chips/filters.

---

## Errors — Sales list & row actions

The list itself is read-only (`GET api/sales`, `sales.view`) — search /
filter failures surface as an empty table. Every row action below posts
to an endpoint with its own rejections; save-time errors are in
[Create / Edit Sale → Errors](create-sale.md#errors--create--edit-sale).

### Action 422s

| Action | Message | Meaning |
|---|---|---|
| Complete draft | "Only draft sales can be completed." | `POST {id}/complete` on a non-DRAFT sale |
| Complete draft | "Some draft items are out of stock or insufficient. Please restock before completing." | pre-check across all lines fails |
| Complete draft | batch/expiry/insufficient-stock messages | the same atomic guards as checkout re-run at completion — a draft made when stock existed can still fail if it was sold since |
| Delete | "This sale has already been deleted." | `StateLock` inside the transaction — concurrent double-delete |
| Revert to Draft | "Only completed sales can be reverted to draft." | `POST {id}/make-draft` on a non-COMPLETED sale |
| Make Proforma / Convert to Quotation | "Only completed sales can be converted to a proforma/quotation." | status gate on the two converters |
| Generic catch | "Failed to delete sale" / "…complete draft sale" / "…revert sale to draft" / "…convert sale to…" | toast for any non-422 server failure |

### Record / edit / delete payment (`api/sales/{id}/payments`, `sales.payment`)

| Message | Status | Cause |
|---|---|---|
| "Please enter a valid payment amount" | client | amount ≤0 or non-numeric in the modal |
| "This sale is already fully paid." | 422 | `balance_due ≤ 0` |
| "Payment amount (X) exceeds remaining balance due (Y). Overpayment is only allowed for cash payments." | 422 | non-cash overpay; cash excess is recorded as `change_given` instead |
| "Open a register before moving cash…" (`register_required`) | 422 | cash method with no open drawer — `sales.cash_without_register` bypasses. On **payment edit**, fires only when the sale has no `register_id` (register-less sale switching to cash); a register-linked sale keeps its original drawer and never demands one of the editor |
| "Attributing a payment to another collector requires the sales.manage permission." | 403 | `collected_by` ≠ actor |
| "Backdating the payment date requires the sales.backdate permission." (`backdate_denied`) | 422 | `BackdatePolicy` on `payment_date` |
| "Payment does not belong to this sale." | 404 | update/delete of a payment row under another sale |
| "This payment applies a customer deposit and is managed by its source document…" (`deposit_application`) | 422 | edit/delete a `DEPOSIT` payment — only the owning document (e.g. repair invoice void) can reverse it |
| "Payment amount (x) exceeds remaining balance due (y)…" | 422 | non-cash payment above `grand_total − total_returned_amount − paid` — the cap follows returns, not just the invoice total |
| "Store credit requires a registered customer." | 422 | `STORE_CREDIT` on a walk-in sale |
| "Insufficient store credit…" | 422 | `STORE_CREDIT` payment above `customers.credit_balance` |
| "Payment amount (X) exceeds remaining balance due (Y)." | 422 | edit whose projected total paid would exceed `grand_total` |
| "Failed to load payment records" | — | payments list fetch failed |

Validation: `payment_date` required date · `amount` required ≥0.01 ·
method ∈ the five-method enum. Payment mutations serialize on the
sale's row lock and re-post the accounting journal each time; deletes
void the journal (`voidSource`). Store is idempotent — replay returns
the same payment.

### Permission map for this page's endpoints

| Endpoint | Permission |
|---|---|
| `api/sales` (list/detail) | `sales.view` |
| `POST {id}/complete` | `sales.edit` |
| `POST {id}/make-draft` | `sales.edit_completed` |
| `POST {id}/make-proforma` · `…/convert-to-quotation` | `sales.edit` |
| `api/sales/{id}/payments*` | `sales.payment` |
| `api/sales/{id}/pdf\|delivery-note\|packing-slip` | `sales.print` |
| `api/sales/{id}/returnable` | `sales.return` |
| `DELETE api/sales/{id}` | `sales.delete` |

All 403s return the generic body; an unmapped path 403s `"Forbidden."`

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/sales` | Server-side listing + tab counts |
| `DELETE api/sales/{id}` | Recycle-bin delete |
| `POST api/sales/{id}/complete` | Draft → sale |
| `POST api/sales/{id}/make-draft` | Sale → draft |
| `POST api/sales/{id}/convert-to-quotation` | Sale → quotation |
| `POST api/sales/{id}/make-proforma` | Sale → proforma |
| `GET/POST api/sales/{id}/payments` | Payment summary / record payment |
| `PUT/DELETE api/sales/{id}/payments/{pid}` | Edit / delete a payment |
| `GET api/sales/{id}/receipt` | Thermal receipt HTML (animated modal) |
| `GET api/sales/{id}/print-pdf` | A4 invoice |
| `GET api/sales/{id}/packing-slip/print`, `…/delivery-note/print` | Documents |
| `api/customers/search` | Customer filter options |

## Related pages

Create/Edit Sale · View Sale · [Sales Returns](sales-returns.md) ·
Quotations · [Proformas](proformas.md) · Customers · Recycle Bin ·
(receipt mode) Company Settings → Receipt Settings.
