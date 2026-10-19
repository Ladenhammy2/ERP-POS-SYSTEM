# View Sale

> Read-only invoice detail — header info, line items, pricing breakdown,
> shipping, payment records, and every document-print action.

**Status:** draft
**Navigation:** Sidebar → Sales → row **View** (or click any row for the
quick modal)
**Frontend:** `resources/js/modules/posbot/sales/ViewSalePage.jsx` — reused
inside `SaleViewModal.jsx` (same layout, "Close" back button, modal size
`full`)
**Data:** `GET api/sales/{id}`
**Permissions:** `sales.manage` to view · `sales.edit` + `sales.edit_completed`
to see Edit · `sales.print` for all print buttons
**Scope:** The detail endpoint is company/branch-scoped — a restricted user
cannot open a sale outside their locations.

---

## Purpose & Scope

**Purpose.** The read-only detail view of a single sale — everything about
one document (header, items, totals, payments, status) plus every action
allowed from it: print, edit, delete, record a payment, convert.

**In scope**

- Header/meta display — reference, customer, location, dates, status
- Header actions and the permission code behind each
- All display sections — line items, payments, totals — and the statuses a
  sale can show here
- Edge cases visible on this page (converted, returned, or deleted sales)

**Out of scope**

- Changing the sale — [create-sale.md](create-sale.md)
- Finding the sale in the first place — [sales.md](sales.md)

## Header

Invoice number as title; under it: **status badge** (Draft amber /
Completed green / Partially or Fully Returned indigo / Converted indigo
/ Cancelled red), **payment badge**
(Unpaid slate / Partially Paid amber / Paid green), and the line count.

Info strip: Invoice # (mono, indigo) · Customer (+phone; falls back to
"Walk-in Customer") · Sale Date (company format) · Price Type badge
(Retail indigo / Wholesale blue) · item count.

## Header actions

| Button | Shows when | Behavior |
|---|---|---|
| **Edit Sale** | `sales.edit` AND (status DRAFT, or COMPLETED + `sales.edit_completed` — exact-match, `sales.manage` does not imply it) | Opens [Create/Edit Sale](create-sale.md) populated — completed edits demand a reason. |
| **Delivery Note** | `sales.print` | Silent-iframe `window.print()` of `api/sales/{id}/delivery-note`. |
| **Packing Slip** | `sales.print` | Same pipeline → `api/sales/{id}/packing-slip`. |
| **Print Receipt** | `sales.print` + `receipt_settings.mode === 'thermal'` | Animated `ReceiptPrintModal` (paper rolls out live; Print fires `window.print()`). |
| **Print Invoice** | `sales.print` | A4 PDF `api/sales/{id}/pdf` — primary button in PDF mode, secondary alongside Print Receipt in thermal mode. |

## Sections

- **Line Items** — `#`, Product (+SKU), Batch, Qty, Unit Price, Disc Type,
  Disc Val, Disc amount (red, `—` when zero), Tax %, Tax amount, Line Total
  — all read from the stored sale_items snapshot.
- **Invoice Discount** — type, value, and the computed discount amount.
- **Order Tax** — stored rate % and amount.
- **Shipping Details** — sales person, address, charges, status, delivered
  to, delivery person, shipping document.
- **Notes** — or "No notes provided."
- **Payment Records** — each payment: method label (Cash, Bank Transfer,
  Cheque, Mobile Money, Cash Unlinked, **Store Credit**), date, `Ref:` reference,
  `By:` creator, amount; cash payments show `Tendered X · Change Y`.
  **Refunds** paid back against the invoice list as red negative rows
  (method · `refund_no` · linked `return_number` · `By:` · PENDING badge
  when unpaid). Footer: Net Collected (= `amount_paid`, net of refunds),
  `Collected X · Refunded Y` breakdown, aggregate Change Given, Balance
  Due. The shared `PaymentViewModal` (Payments action on the Sales list)
  shows the same ledger: Collected → Refunded → Net Collected footer and
  a "Net Paid" summary card when refunds exist. Empty state:
  "No payments recorded for this sale."
- **Financial Summary** — Gross Subtotal → −Line Discount → Net Subtotal →
  +Line Tax → Subtotal → −Invoice Discount → +Order Tax → +Shipping →
  **Grand Total**, then Amount Paid and Balance Due; footer note shows
  creator name and branch.

## Statuses

`DRAFT`, `COMPLETED`, `CONVERTED`, `CANCELLED` — the only page where
CONVERTED sales remain viewable (they're hidden from the Sales/Drafts
tabs but kept for audit). Unknown values fall back to Draft styling.

## Edge cases

- Print buttons are silent-print via a 1px off-screen iframe; on iframe
  print failure the document opens in a new tab.
- The modal variant (row click on the Sales list) is literally this page —
  everything above applies inside the modal.
- No mutation happens here: payment edits, returns, deletions, and status
  changes all live on the [Sales list](sales.md) row actions.

## Errors — View Sale

| Error | Status | Cause |
|---|---|---|
| "Failed to load sale" | toast | `GET api/sales/{id}` failed — deleted, trashed, or another company's sale (route binding + `BelongsToCompany` → 404); also shown on 403 without `sales.view` |
| Edit Sale on a completed sale | 403 | backend requires `sales.edit_completed` even though the button may render |
| "Only draft or completed sales can be edited." | 422 | edit attempted on another status |
| Record / update / delete payment | — | the full payments rule set — fully-paid, non-cash overpay, `register_required`, collector spoofing, `backdate_denied`, `deposit_application`, not-this-sale 404 — is itemized in [Sales → Errors](sales.md#errors--sales-list--row-actions) |
| Print PDF / delivery note / packing slip / receipt | 403 | `sales.print` missing |
| Create Return | 403/422 | `sales.return` gate + "This sale cannot be returned. Current status: X" — see [Sales Returns → Errors](sales-returns.md#errors--sales-returns) |
| Revert to Draft / Make Proforma / Convert to Quotation | 403/422 | `sales.edit_completed` / `sales.edit` + the completed-only status gates; conversion also 422s with "Cannot convert a sale that has recorded returns." — it deletes all `sale_items`, and `sales_return_items` cascade with them |

Read endpoints themselves never error beyond 403/404 — every write
this page can trigger is covered by the linked error tables.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/sales/{id}` | Full sale with items, payments, customer, branch |
| `GET api/sales/{id}/pdf` | A4 invoice |
| `GET api/sales/{id}/receipt` | Thermal receipt HTML |
| `GET api/sales/{id}/delivery-note` | Delivery note PDF |
| `GET api/sales/{id}/packing-slip` | Packing slip PDF |

## Related pages

[Sales list](sales.md) · [Create/Edit Sale](create-sale.md) ·
Sales Returns · Receipt/invoice templates (`resources/views/sales/`).
