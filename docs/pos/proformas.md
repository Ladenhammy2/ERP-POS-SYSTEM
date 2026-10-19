# Proforma Invoices

> Pre-invoices issued before goods ship — a formal commitment document with
> payment terms and expected ship date. Converted to a real sale only after
> the customer accepts.

**Status:** draft
**Navigation:** Sidebar → Proforma Invoices · also embedded as the
**Proforma Invoices** tab inside Sales, and **Save as Proforma** /
**Make Proforma** entry points on the sale screens
**Key:** `pos.proformas`
**Frontend:** `resources/js/modules/posbot/proformas/` —
`ProformasPage.jsx` (list) · `CreateProformaPage.jsx` ·
`ViewProformaPage.jsx`
**List endpoint:** `api/proformas`
**Permissions:** `proforma.manage` to view · `proforma.create` / `.edit` /
`.delete` per action
**Scope:** Company + branch scoped.

---

## Purpose & Scope

**Purpose.** Issue proforma invoices — the stricter pre-sale document used
when the customer needs a formal invoice before payment/delivery — and
convert them into real sales.

**In scope**

- The proforma lifecycle and how it differs from quotations (covered in a
  dedicated comparison)
- The list page — columns, filters, statuses
- Create / edit proforma — parties, items, terms
- The view page and its actions, including convert-to-sale
- Validation and business guards unique to proformas

**Out of scope**

- Informal quotes — [quotations.md](quotations.md)
- The resulting sale — [create-sale.md](create-sale.md)

## Lifecycle (stricter than quotations)

```
DRAFT ──send──▶ SENT ──▶ ACCEPTED ──convert──▶ COMPLETED sale (UNPAID),
 │                │                              proforma CONVERTED + linked
 └──accept──┐    └──reject──┐
            ▼               ▼
        ACCEPTED         REJECTED
Convert allowed only from SENT or ACCEPTED — a DRAFT proforma must be
sent first. past valid_until (unconverted) → EXPIRED / red date.
```

## List page

Columns: **Proforma #** (mono) · Customer (+phone, Walk-in fallback) ·
Branch · Date · Valid Until (`—` when unset, red when past) · Grand Total ·
Status badge. Grand-total footer.

Filters: Status · Branch (context) · Added By · Date range. Searchable
(proforma # or customer), exportable as `proformas`.

**Row actions:**

| Action | Permission | Status gate | Effect |
|---|---|---|---|
| View | — | always | Detail page. |
| Edit | `proforma.edit` | DRAFT, SENT | Edit form. |
| Print Proforma | — | always | `api/proformas/{id}/pdf` silent print. |
| Send to Customer | `proforma.edit` | DRAFT | `POST …/send`. |
| **Accept** | `proforma.edit` | DRAFT, SENT | `POST …/accept`. |
| **Reject** | `proforma.edit` | DRAFT, SENT, ACCEPTED | `POST …/reject`. |
| **Convert to Sale** | `proforma.create` | **SENT, ACCEPTED only** | Confirm → `POST …/convert`: stock-checks all lines, creates COMPLETED sale with **UNPAID** payment status, marks proforma CONVERTED. Batch/expiry-tracked lines FEFO-split across earliest-expiring sellable batches at the sale's location (`sale_item_batches` records the split; expired-only coverage → 422; `unit_cost` = product WAC), links them, opens the sale. On shortage → per-line table (Proforma / Available / Short by) — **no partial option**: restock first, then convert. |
| Delete | `proforma.delete` | not CONVERTED | Confirm → `DELETE api/proformas/{id}`. |

## Create / Edit Proforma

Header: **Proforma Number** (ro, `api/proformas/next-proforma-no`) ·
Branch · Customer · **Proforma Date** (required) · item count — plus
**Valid Until** (optional, must be ≥ proforma date if set), **Expected
Ship Date**, and **Payment Terms** (free text, e.g. "50% advance, balance
on delivery").

Line items via `CartTable` against `api/proformas/search-products` —
same product/qty/price/discount/tax mechanics as sales, **no stock
validation** (nothing is deducted or reserved). Then **Proforma Discount**
(Fixed/%), **Order Tax**, **Terms & Notes**, a **Proforma Information**
panel (date, validity, ship date, terms echo) and the Financial Summary
stack ending at Grand Total.

**Buttons:** Cancel · **Create/Update Draft Proforma** (DRAFT) ·
**Create/Update Proforma** (**SENT** — auto-prints the PDF).

## View Proforma

Status badge + a workflow action bar that adapts to status: Edit,
Send (DRAFT), Accept (DRAFT/SENT), Reject (DRAFT/SENT/ACCEPTED),
Convert to Sale (SENT/ACCEPTED), Print — the write buttons render only
for `proforma.edit` holders (view-only users get a read-only page, not
buttons that 403). Body is the read-only mirror of the
form incl. payment terms and expected ship date. When CONVERTED, a panel
links to the resulting sale; EXPIRED/REJECTED show contextual notes;
DRAFT shows a hint to send it. Convert modal warns that the sale is created
UNPAID.

## Quotation vs Proforma — the practical difference

| | Quotation | Proforma |
|---|---|---|
| Purpose | price quote, non-binding | pre-invoice commitment |
| Validity | required, defaults +30d | optional |
| Extra fields | — | payment terms, expected ship date |
| Convert from | DRAFT, SENT, ACCEPTED | SENT, ACCEPTED only |
| Shortage on convert | partial-sale option | blocked until restocked |
| Sale payment status | completed normally | always UNPAID |

## Rules & edge cases

- No stock deduction, no payments, no reservation — all of that happens at
  conversion.
- CONVERTED proformas are tombstones: no edit/delete, audit-linked to the
  sale.
- Rejecting is allowed even after Accept (an accepted proforma can still
  be walked back); converting is not.
- Idempotent `client_request_id` on save.

## Errors — Proforma Invoices

Every failure path across create/edit, send/accept/reject, delete and
convert-to-sale. Server errors surface as
`err.response.data.message` toasts.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Empty lines | no items | "Add at least one product to the proforma" |
| Bad qty | `quantity ≤ 0` | "Quantity must be greater than 0 for {product}" |
| Date missing | `proforma_date` blank | "Proforma date is required" |
| Date order | `valid_until < proforma_date` | "Valid until date must be on or after the proforma date" |
| Form load | initial-data/edit-load fails | "Failed to load initial data" / "Failed to load proforma for editing" |

### 422 validation errors — create/edit

| Field | Rule → error |
|---|---|
| `proforma_date` | required date |
| `valid_until` | **nullable**, `after_or_equal:proforma_date` when present — unlike quotations, an open-ended proforma is allowed |
| `status` | `DRAFT\|SENT` only |
| `customer_id` | `TenantRule::exists('customers')` — nullable (walk-in) |
| `sales_person_id` | `TenantRule::companyUser()` |
| `expected_ship_date` / `payment_terms` | nullable date / ≤255 |
| `items` | required array, min:1 |
| `items.*.product_id` | required + tenant-scoped; **inactive refused** (422 "Inactive records cannot be used: {names}") — lines already on the proforma are grandfathered |
| `items.*.quantity` / `unit_price` / `discount_value` | ≥0.01 / ≥0 / ≥0; `discount_type` ∈ NONE/FIXED/PERCENTAGE |
| `items.*.tax_rate_id` | `TenantRule` + `is_active`; `tax_rate` accepted but never trusted |

### 403 errors

| Message | Cause |
|---|---|
| "Changing a line's tax rate requires the sales.tax_override permission." (`tax_override_required` + `violations[]`) | same `resolveLineTaxes` gate as sales/quotations |
| Generic `CheckPermission` 403 | `proforma.view/create/edit/delete` (`@proforma`); `send`/`accept`/`reject`/`convert` all need `proforma.edit`; `next-proforma-no`/`search-products` need `.create`; `pdf` needs `.view` |

### 422 business-rule errors

| Message | Cause |
|---|---|
| "Select a branch before creating a proforma." (`branch_required`) | restricted user with no resolvable location |
| "Only draft or sent proformas can be edited." | `PUT` on ACCEPTED/REJECTED/CONVERTED — edit replaces all items |
| "Cannot delete a converted proforma." | delete on CONVERTED; other statuses soft-delete to Recycle Bin |
| "Only draft proformas can be sent." | send on non-DRAFT |
| "Only sent or draft proformas can be accepted." | accept on wrong status |
| "Only sent, draft, or accepted proformas can be rejected." | reject on CONVERTED/REJECTED |
| "Only accepted or sent proformas can be converted to a sale." | **stricter than quotations** — a DRAFT proforma must be sent/accepted first |
| "Some proforma items are out of stock or insufficient. Please restock before converting." + `shortages[]` | pre-convert availability sweep |
| "Insufficient stock for product {name}. Available: N, Requested: M" | atomic guarded decrement — concurrent drain between sweep and commit |
| `assertNotOnlyExpiredStock` | only expired batches cover the line |
| `credit_limit_exceeded` / `customer_required` / `customer_inactive` | convert mints a fully-unpaid COMPLETED sale (`amount_paid=0`, `balance_due=grand_total`) — `CreditPolicy` applies (inactive customers can't take new credit, even via `sales.credit_override`) |

### Non-error behaviors

- `POST` is idempotent (`replayed: true`).
- Convert deducts FEFO at the proforma's branch inside one transaction
  and flips the proforma to `CONVERTED` with the sale link.
- Verbatim tax snapshot carry-over into the sale (inclusive-priced
  lines convert correctly) — same as quotations.
- `REJECTED` is a terminal status distinct from delete — the record
  stays listed and restorable to flow via edit.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET api/proformas` | List |
| `GET api/proformas/next-proforma-no` | Number preview |
| `POST/PUT api/proformas[/{id}]` | Create / update |
| `POST api/proformas/{id}/send` / `accept` / `reject` | Workflow |
| `POST api/proformas/{id}/convert` | → UNPAID sale |
| `DELETE api/proformas/{id}` | Delete |
| `GET api/proformas/{id}` | Detail |
| `GET api/proformas/{id}/pdf` | Printable proforma |
| `api/proformas/search-products` | Line-item picker |

## Related pages

[Sales list](sales.md) (Proforma tab, Make Proforma) ·
[Create/Edit Sale](create-sale.md) (Save as Proforma) ·
[POS Terminal](pos-terminal.md) (Make Proforma) · [Quotations](quotations.md).
