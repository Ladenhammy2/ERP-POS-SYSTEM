# Quotations

> Non-binding price quotes for customers — drafted, sent, then converted to
> a real sale when the customer confirms. Never touch stock until converted.

**Status:** draft
**Navigation:** Sidebar → Quotations · also **Save as Quotation** /
**Convert to Quotation** entry points on the sale screens
**Key:** `pos.quotations`
**Frontend:** `resources/js/modules/posbot/quotations/` —
`QuotationsPage.jsx` (list) · `CreateQuotationPage.jsx` ·
`ViewQuotationPage.jsx`
**List endpoint:** `api/quotations`
**Permissions:** `quotations.manage` to view · `quotations.create` /
`.edit` / `.delete` per action
**Scope:** Company + branch scoped.

---

## Purpose & Scope

**Purpose.** Issue price quotes to customers and convert accepted quotes
into sales — a pre-sale document that never touches stock or money on its
own.

**In scope**

- The quotation lifecycle (draft → sent → accepted/rejected, expiry)
- The list page — columns, filters, statuses
- Create / edit quotation — parties, items, terms
- The view page and its actions, including convert-to-sale
- Validation and guards unique to quotes (inactive products/customers)

**Out of scope**

- The stricter pre-invoice document — [proformas.md](proformas.md)
- The sale a quote converts into — [create-sale.md](create-sale.md)

## Lifecycle

```
DRAFT ──send──▶ SENT ──accept/reject (via list status actions)──▶
ACCEPTED / REJECTED          │
DRAFT/SENT/ACCEPTED ──convert──▶ COMPLETED sale created,
                                 quotation marked CONVERTED
(any non-converted) ──delete──▶ hard delete
past valid_until (unconverted) → shown EXPIRED / date in red
```

## List page

Columns: **Quote #** (mono) · Customer (+phone, Walk-in fallback) · Branch ·
Quote Date · **Valid Until** (red when past and not converted) · Grand
Total · Status badge (Draft amber / Sent blue / Accepted green / Rejected
red / Expired amber / Converted indigo). Grand-total footer sums.

Filters: Status · Branch (context) · Added By · Date range. Searchable
(quote # or customer), exportable as `quotations`.

**Row actions:**

| Action | Permission | Status gate | Effect |
|---|---|---|---|
| View | — | always | Detail page. |
| Edit | `quotations.edit` | DRAFT, SENT | Edit form. |
| Print Quotation | — | always | `api/quotations/{id}/pdf` silent print. |
| Send to Customer | `quotations.edit` | DRAFT | `POST …/send` → status SENT. |
| **Convert to Sale** | `quotations.create` | DRAFT, SENT, ACCEPTED | Confirm modal → `POST …/convert`: stock-checks every line, creates a COMPLETED sale with deductions, marks quote CONVERTED. Batch/expiry-tracked lines FEFO-split across earliest-expiring sellable batches at the sale's location (`sale_item_batches` records the split; expired-only coverage → 422; `unit_cost` = product WAC), links them, opens the sale. On shortage → per-line shortage table (Quoted / Available / Short by) and a **Create Partial Sale** option (`partial: true`) that converts only in-stock lines. |
| Delete | `quotations.delete` | not CONVERTED | Confirm → `DELETE api/quotations/{id}`. |

## Create / Edit Quotation

Header: **Quote Number** (ro, `api/quotations/next-quote-no`) · Branch ·
Customer · **Quote Date** (required) · **Valid Until** (required, must be
≥ quote date; defaults to +30 days) · Prepared By (sales person) · item
count.

Line items via `CartTable` against `api/quotations/search-products` —
product, qty, unit price, per-line discount (None/Fixed/%), tax, live line
total; Edit Item modal by clicking the product name. **No stock
validation** — out-of-stock items are allowed on a quote by design
("Does NOT lock or deduct inventory").

Then: **Quote Discount** (invoice-level Fixed/%), **Order Tax** (configured
rates), **Terms & Notes** (free text printed on the quote), a **Quotation
Validity** panel (quote date, valid until, days remaining) and the
Financial Summary stack (gross → −line discount → net → +line tax →
−quote discount → +order tax → grand total).

**Buttons:** Cancel · **Create/Update Draft Quotation** (status DRAFT) ·
**Create/Update Quotation** (status **SENT** — auto-prints the PDF).

## View Quotation

Status badge + header actions: Edit (DRAFT/SENT), Convert to Sale
(DRAFT/SENT/ACCEPTED), Print — the write buttons render only for
`quotations.edit` holders (a view-only user sees a read-only page, not
buttons that 403). Body mirrors the create form read-only:
header meta incl. red-flagged expired validity, line items, discount/tax/
shipping, terms & notes, financial summary. A side panel shows the
**converted sale link** when CONVERTED, or contextual hints for
EXPIRED / REJECTED states, with another Convert button where allowed.

## Rules & edge cases

- Quotes never deduct stock — the stock check happens at **conversion**
  time, which is why the shortage table + partial-sale path exists.
- `valid_until` is display/enforcement-soft: the list flags expired quotes
  red and status can be EXPIRED, but conversion rules are driven by the
  status field, not the date.
- CONVERTED quotes are tombstones — no edit/delete, kept for audit and
  linked to the sale they produced.
- Idempotent `client_request_id` on save.

## Errors — Quotations

Every failure path across create/edit, send, delete and convert-to-sale.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Empty lines | no items | "Add at least one product to the quotation" |
| Bad qty | `quantity ≤ 0` | "Quantity must be greater than 0 for {product}" |
| Dates missing | `quote_date`/`valid_until` blank | "Quote date and valid until date are required" |
| Date order | `valid_until < quote_date` | "Valid until date must be on or after the quote date" |
| Form load | initial-data/edit-load fails | "Failed to load initial data" / "Failed to load quotation for editing" |

### 422 validation errors — create/edit

| Field | Rule → error |
|---|---|
| `quote_date` | required date |
| `valid_until` | required `after_or_equal:quote_date` |
| `status` | `DRAFT\|SENT` only |
| `customer_id` | `TenantRule::exists('customers')` — nullable (walk-in) |
| `sales_person_id` | `TenantRule::companyUser()` |
| `items` | required array, min:1 |
| `items.*.product_id` | required + tenant-scoped; **inactive refused** (422 "Inactive records cannot be used: {names}") — lines already on the quotation are grandfathered |
| `items.*.quantity` | required ≥0.01; `unit_price` ≥0; `discount_value` ≥0; `discount_type` ∈ NONE/FIXED/PERCENTAGE |
| `items.*.tax_rate_id` | `TenantRule` + `is_active` — inactive rate rejected |
| `items.*.tax_rate` | accepted but **never trusted** — resolved server-side |

### 403 errors

| Message | Cause |
|---|---|
| "Changing a line's tax rate requires the sales.tax_override permission." (`tax_override_required` + `violations[]` naming each item) | any line's `tax_rate_id` differs from the product's configured rate without `sales.tax_override` — same gate as sales |
| Generic `CheckPermission` 403 | `quotations.view/create/edit/delete` (`@quotations`); `send`/`convert` need `quotations.edit`; `next-quote-no`/`search-products` need `.create`; `pdf` needs `.view` |

### 422 business-rule errors

| Message | Cause |
|---|---|
| "Select a branch before creating a quotation." (`branch_required`) | restricted user with no resolvable location |
| "Only draft or sent quotations can be edited." | `PUT` on ACCEPTED/CONVERTED — edit replaces all items |
| "Cannot delete a converted quotation." | delete on CONVERTED (audit trail); other statuses soft-delete to Recycle Bin |
| "Only draft quotations can be sent." | send on non-DRAFT |
| "Only draft, sent, or accepted quotations can be converted to a sale." | convert on CONVERTED/EXPIRED — `StateLock` re-checks in-transaction ("This quotation has already been converted.") |
| "Some quoted items are out of stock or insufficient. Please restock before converting." + `shortages[]` per product | pre-convert availability sweep at the quotation's branch |
| "Insufficient stock for product {name}. Available: N, Requested: M" | atomic guarded decrement inside the transaction — a concurrent sale drained stock between the sweep and commit |
| `assertNotOnlyExpiredStock` | only expired batches cover the line — write-off via adjustment instead |
| `credit_limit_exceeded` / `customer_required` / `customer_inactive` | convert mints a fully-**unpaid** COMPLETED sale — the whole total hits `CreditPolicy` (inactive customers can't take new credit, even via `sales.credit_override`) |

### Non-error behaviors

- `POST` is idempotent (`replayed: true`).
- Convert deducts stock **FEFO** across sellable batches at the
  quotation's branch, logs `POS_SALE` movements, and marks the quote
  `CONVERTED` with `converted_sale_id` — all one transaction.
- The item's stored `net_base`/`tax_amount`/`line_total` snapshot
  carries verbatim into the sale — inclusive-priced lines convert
  correctly.
- `EXPIRED` is a derived display status (`valid_until` passed), not a
  stored transition — an expired DRAFT/SENT quote can still be sent,
  edited or converted.
- No payment is taken on convert — the receivable is recorded and
  collected later through the sale's payment endpoint.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/quotations` | List |
| `GET api/quotations/next-quote-no` | Number preview |
| `POST/PUT api/quotations[/{id}]` | Create / update |
| `POST api/quotations/{id}/send` | Mark sent |
| `POST api/quotations/{id}/convert` | → sale (`partial` on shortage) |
| `DELETE api/quotations/{id}` | Delete |
| `GET api/quotations/{id}` | Detail |
| `GET api/quotations/{id}/pdf` | Printable quote |
| `api/quotations/search-products` | Line-item picker |

## Related pages

[Sales list](sales.md) (Convert to Quotation) ·
[Create/Edit Sale](create-sale.md) (Save as Quotation) ·
[POS Terminal](pos-terminal.md) (Make Quotation) · [Proformas](proformas.md).
