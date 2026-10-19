# Customers

> Customer master data — the receivables mirror of suppliers. Drives
> sales, credit limits, payments, and customer ledgers; includes an
> Excel/CSV importer.

**Status:** draft
**Navigation:** Sidebar → Customers
**Key:** `pos.customers` (+ `.create` `.edit`)
**Frontend:** `resources/js/modules/posbot/customers/` —
`CustomersPage.jsx` (list) · `CreateCustomerPage.jsx` ·
`EditCustomerPage.jsx` · `ImportCustomerPage.jsx` (tab)
**List endpoint:** `api/customers` · sort `name` asc · export `customers`
**Permissions:** `customers.manage` (nav) · `.view` `.create` `.edit`
`.delete` `.import`
**Scope:** Company-scoped **shared master** — like products and
suppliers, customers are not restricted to a branch; the list carries
a branch filter but the records are company-wide.

---

## Purpose & Scope

**Purpose.** Maintain customer master records — the parties you sell to —
including credit limits, opening balances, the walk-in customer, and bulk
import.

**In scope**

- The customers list — columns, search, filters, export
- Create / edit customer — contact details, `credit_limit`,
  `opening_balance`, `is_active`
- The Import Customers tab — file rules and results
- Delete rules — the usage check and the protected walk-in record
- The credit rules: what `credit_limit`, `is_active` and the
  `credit_override` permission actually gate at sale time

**Out of scope**

- Selling to the customer — [create-sale.md](create-sale.md),
  [pos-terminal.md](pos-terminal.md)
- Customer statements and credit analytics — [reports-parties.md](reports-parties.md)

## List page

Two tabs — **All Customers** (`customers.view`) and **Import Customers**
(`customers.import`, embeds `ImportCustomerPage`). Header **Add
Customer** (`customers.create`).

**Columns:** Customer Name (type icon + `#code`) · Type (Business blue
/ Individual grey) · Phone · Email · City · **Balance**
(`opening_balance`, default currency) · Status (Active/Inactive).

**Filters:** Branch · Type · Status. Search: name, code, phone. Export
`customers`.

**Row actions:** Edit (`customers.edit`) · Delete (`customers.delete`,
standard `DeleteConfirmation` — hard delete).

## Create / Edit Customer

`POST api/customers` / `PUT api/customers/{id}`; code preview
`GET api/customers/next-code`. Only **Customer Name\*** is required;
code is read-only and auto-generated. Three sections:

- **Customer Information** — Name\* · Code (ro) · **Type** tiles
  (Individual — the default — / Business) · Tax Number · Registration
  Number.
- **Contact Details** — Email · Phone · Address · City · State ·
  Postal Code · Country. (`alt_phone` is in the payload but has no
  form field, same as suppliers.)
- **Financial** — **Opening Balance** (seeded receivable) ·
  **Credit Limit** · Payment Terms (free text, e.g. "Net 30") · Notes ·
  **Active** checkbox.

Edit loads `GET api/customers/{id}` and posts the same shape back.

## Import Customers tab

Same two-step flow as the supplier import — `api/customers/
import-template`, `import-preview`, `import`. Create-only; name
required per row; type `individual`/`business`; booleans
`yes/no · true/false · 1/0`; blank `code` auto-generates. `.xlsx
.xls .csv` ≤ 10 MB, Skip-errors and Has-header toggles, 4-stat results
panel + created/errors tables.

## Credit rules — the part that matters

`credit_limit` is not decoration — `App\Support\CreditPolicy::
assertCanExtend` enforces it **company-wide** (`withoutGlobalScopes`,
ignoring branch restriction) on every path that creates an unpaid
COMPLETED sale: POS checkout, the sale form, draft completion, and
quotation/proforma conversion.

- Exposure = `opening_balance + Σ COMPLETED sales.balance_due` for the
  customer + the new due.
- **NULL credit limit = unlimited** (matches the customer reports).
- `customer_id` NULL + `balance_due > 0` → **422 `customer_required`** —
  anonymous receivables are not allowed; a walk-in sale must be fully
  paid or have a real customer.
- `is_active = false` + due *increasing* → **422 `customer_inactive`** —
  deactivation freezes the account. Not even `sales.credit_override`
  bypasses it (reactivating is itself a permissioned, audited act).
  Fully-paid sales and edits that keep or lower an existing due still
  pass — they extend no credit.
- Over the ceiling → **422 `credit_limit_exceeded`** (message carries
  the remaining credit); `sales.credit_override` is the deliberate
  bypass.
- Edits that keep or lower an already-over-limit due pass — a
  correction is not new credit.
- Exposure counts **live sales** (`COMPLETED`, `PARTIALLY_RETURNED`,
  `FULLY_RETURNED`) — a partially returned invoice still weighs on the
  limit for its remaining due.

## Store credit — `credit_balance`

Separate from the credit *limit* (what they may owe) is the credit
*balance* (what the shop owes them): money held for the customer.

- **Issued** by sales-return refunds taken as Store Credit (or
  exchange-downsell leftovers); ledger-side it lives in Customer
  Deposits (2500) via the `tender.store_credit` mapping.
- **Redeemed** through the `STORE_CREDIT` sale-payment method — on the
  sale form, the standalone payment endpoint, the shared payment modal,
  and the POS terminal tile (which shows the held balance once a
  customer is picked).
- **Every movement** is a `customer_credit_transactions` row
  (`ISSUE`/`REDEEM`/`ADJUST` with `balance_after`) written under a
  customer row lock — the running total re-derives from the ledger.
- `GET api/customers/{id}/balance` returns it alongside the outstanding
  totals; the customer report summary and the customer search payload
  expose it too.
- Requires a **registered customer** — walk-ins can neither receive nor
  redeem store credit.

## Rules & edge cases

- **Shared master** — full list visible to branch-scoped users; only
  transactional docs (sales, payments, returns) are branch-filtered.
- **Opening balance** seeds the customer ledger / customer-report
  running balance; it is counted in credit exposure.
- Customer codes are server-generated (`next-code`) and immutable.
- Deleting a customer is **usage-checked**: any transaction reference
  blocks it (see the Delete section below). The intended retirement
  path is `is_active = false`.
- The customer record feeds the sale/POS customer picker, delivery
  notes, and the customer reports (statement, ledger, balances).

## Errors — Customers

Every failure path across create/edit, delete and the import tab.

### Client-side guards (no request sent)

| Guard | Trigger | Result |
|---|---|---|
| Name blank | create/edit | "Customer name is required" |
| No import file | preview/import with no file picked | "Please select a file first." |
| Edit load failure | `GET api/customers/{id}` fails | "Failed to load customer" — trashed (`SoftDeletes`) or foreign-company row 404s |
| `next-code` failure | picker fails silently | code field stays empty — code is always server-generated |

### 422 validation errors — create/edit

| Field | Rule |
|---|---|
| `name` | required, ≤255 — the only required field |
| `type` | `individual\|business` |
| `email` | valid email format |
| `phone` / `alt_phone` | ≤50 |
| `tax_number`, `registration_number`, `payment_terms` | ≤100 |
| `postal_code` ≤20; `city`/`state`/`country` ≤100 | — |
| `opening_balance` | numeric, unbounded (negative allowed) |
| `credit_limit` | numeric, unbounded — **NULL = unlimited** (see Credit rules) |
| `is_active` / `notification_opt_out` | boolean |

### 403 errors

| Endpoint | Permission |
|---|---|
| `api/customers` CRUD | `customers.view/create/edit/delete` via `@customers` |
| `api/customers/next-code` | `customers.create` |
| `api/customers/{id}/balance` | `customers.view` |
| `api/customers/import*`, `import-template` | `customers.import` |
| `api/customers/search` | ANY of: `customers.view/.create/.edit/.reports`, `sales.view/.create/.edit`, `sales.return`, `quotations.view/.create/.edit`, `proforma.view/.create/.edit`, `pos_reports.sales/.product_sale/.sale_payment` — staff with none of these get 403 (party names/codes/phones are not open to every login). Employee weekly plans use the minimal `api/self/customers/*` endpoints (id/name/code only) |

### 404 errors

- Edit/show/balance of a trashed customer (`SoftDeletes` — deleted
  customers go to the Recycle Bin) or foreign-company row → generic 404
  → "Failed to load customer".

### Delete

- `DELETE api/customers/{id}` is **usage-checked** — 422 when any of
  these tables (including *trashed* rows, since a restore would
  resurrect the link) reference the customer: `sales`, `quotations`,
  `proformas`, `sales_returns`. Message: "Cannot delete a customer that
  has {usage}. Deactivate it instead…". Parked POS holds are not
  counted — they are ephemeral carts, not transactions.
- The **Walk-in** customer (the company's `name LIKE '%walk%'` row —
  the same predicate `CustomerReportController` uses to fold anonymous
  `customer_id = NULL` sales) can never be deleted: 422 "The Walk-in
  customer is required for anonymous sales and reports — it cannot be
  deleted. Deactivate it instead."
- A clean customer deletes normally — the dialog warns it cannot be
  undone; the row goes to the Recycle Bin (`customers` tab).
- Delete on an already-deleted/foreign row → 404 → "Failed to delete customer".

### Import tab

- Preview failures toast the server message ("Failed to preview file.");
  valid files with bad rows return per-row `warnings`.
- Commit with zero valid rows → warning; partial success imports the
  good rows and reports skips.
- Malformed file → 422 from `CustomerImportController` → "Failed to
  import customers."

### Non-error behaviors

- `code` is always server-generated (`CU-####` per company via
  `NumberSequence`) — a client-supplied code is ignored.
- `branch_id` is stamped from the session on create — not client input.
- `balance` computes `opening_balance + Σ COMPLETED sales.balance_due`
  branch-constrained — it never errors on a missing `sales` table
  (schema-guarded).
- `is_active=false` removes the customer from `api/customers/search`
  pickers but not from existing documents — and it **freezes credit**:
  `CreditPolicy` refuses any sale that would increase the inactive
  customer's outstanding due (422 `customer_inactive`), for
  `credit_override` holders too. Paid sales and due-lowering edits on
  their existing invoices are unaffected.
- `search` is cached ~60s and returns active customers only.

## API endpoints

| Endpoint | Purpose |
|---|---|
| `GET/POST api/customers` · `GET/PUT/DELETE api/customers/{id}` | List + CRUD |
| `GET api/customers/next-code` | Code preview |
| `GET api/customers/import-template` | Template download |
| `POST api/customers/import-preview` | Validate without saving |
| `POST api/customers/import` | Commit import |
| `GET api/customers/search` | Pickers (sale / POS / payment) |

## Related pages

[Sales](sales.md) · [Create / Edit Sale](create-sale.md) ·
[POS Terminal](pos-terminal.md) ·
[Sales Returns](sales-returns.md) (refunds to this customer) ·
[Suppliers](suppliers.md) (the payables mirror).
