# Invoices &amp; Billing

> Converting a job sheet to an invoice creates a **real core `Sale`** —
> the same rows, stock movements, accounting journals, drawer
> attribution, credit checks and `new_sale` notification a POS checkout
> produces. There is no parallel invoice engine; `rep_job_sheets.sale_id`
> is the one-way link, and `sales` carries no repair-specific columns.

**Status:** draft
**Navigation:** Sidebar → Repairs (`repair.center`) → **Invoices** tab
(`repair.invoices.view` or `repair.manage`-implied `job_sheets.manage`
per `visibleTabs`) — the **Billing** view is a sub-view of the Jobs tab
(`Convert to Invoice` row action).

**Frontend:**
- `Modules/Repair/Resources/assets/js/pages/RepairBillingPage.jsx` —
  invoice-creation form (service charges + parts + extras + payments)
- `Modules/Repair/Resources/assets/js/pages/RepairInvoicesPage.jsx` —
  repair-invoice list + collect-payment / notify / void modals

**Backend:** `Http/Controllers/RepairInvoiceController.php` ·
`Http/Controllers/RepairDepositController.php` ·
`Services/RepairInvoiceService.php` · `Services/RepairDepositService.php`

**Endpoints** (`repair/api/*`):
`GET invoices` (`repair.invoices.view`|`manage`) ·
`POST job-sheets/{j}/invoice` (`repair.invoices.manage`) ·
`POST invoices/{sale}/payments` (`repair.invoices.manage`) ·
`POST invoices/{sale}/send-notification` (`repair.invoices.manage`) ·
`POST invoices/{sale}/void` (**`repair.void_invoices`** — dedicated
exact-match code outside `invoices.*`) ·
`GET invoices/{sale}/print` (`repair.invoices.view`|`manage` — streams the
core `sales.pdf` view, so repair viewers never need `sales.print`) ·
`GET job-sheets/{j}/deposits` (`job_sheets.view`|`manage`|`invoices.manage`)
· `POST job-sheets/{j}/deposits` (`invoices.manage`) ·
`POST deposits/{d}/refund` (**`repair.refund_deposits`**, exact-match).

**Scope:** tenant-owned; invoices are branch-owned `sales` rows — the
sale is written at **the job sheet's branch** (never the clerk's
session branch), so branch reports/voids/returns hit the shelf the
stock actually came from.

---

## Purpose &amp; Scope

Billing answers three questions: *what does the job cost* (parts +
labor + diagnostic + extras − discount + tax), *who paid how* (held
deposits first, then fresh payments), and *what happens when it was
wrong* (payment reversal → void → re-bill). Because the invoice is a
core Sale, everything downstream — ledgers, Z-reports, customer
statement, sale PDF (`api/sales/{id}/pdf`), sale returns — works with
zero module-specific handling.

**Out of scope:** the job-sheet lifecycle itself
([job-sheets.md](job-sheets.md)), core sale internals (POS docs), and
deposit collection UX details ([job-sheets.md](job-sheets.md) — deposits
live on the job detail modal).

---

## Data Model

Module-owned money tables (all `BelongsToCompany`, all created
2026-11-03):

| Table | Columns of note |
|---|---|
| `rep_deposits` | `deposit_no` (`DEP-{YYYY}-{seq:05}`, `unique(company_id)`), `amount`, `applied_amount`, `refunded_amount` — **balance = amount − applied − refunded** (accessor); `payment_method`, `payment_account_id`, `register_id` + `register_movement_id` (cash rides the drawer), `received_by`, `client_request_id` (`unique(company_id)` — idempotency) |
| `rep_deposit_applications` | `deposit_id` cascade, `sale_id`, `sale_payment_id`, `amount`, `reversed_at` (set by `unapplyForSale` on void) |
| `rep_deposit_refunds` | `deposit_id` cascade, `amount`, method/account/register fields, `reason` (required), `refunded_by`, `client_request_id` (unique per company) |

The invoice itself is a stock `sales` row (`status=COMPLETED`,
`sales_person_id = technician`, `register_id` = the collector's drawer
when cash lands) plus standard `sale_items`/`sale_payments`/
`stock_movements` (`POS_SALE`, `reference_no = invoice_no`).

---

## The Pages

### Billing (`RepairBillingPage` — sub-view of Jobs tab)

Loads `GET job-sheets/{j}` and composes:

- **Service Charges** — Labor (pre-filled from `estimated_charge`) +
  Diagnostic amounts; each maps to `settings.labor_product_id` /
  `diagnostic_product_id` service products (`type=service`,
  `track_stock=false` — never touch stock), qty 1, line note
  "…— {job_sheet_no}".
- **Allocated Parts** — the job's `estimated`+`allocated` lines pre-seed
  invoice lines (allocated ones flagged `_reserved` — their reservation
  converts to the deduction, release-then-take inside the tx). A
  trash-icon **excludes** a part ("not used — stays allocated on the
  job"; audited `parts_excluded_from_invoice`).
- **Additional Items** — free product picker (retail/extras) with qty +
  price.
- **Discounts, Tax &amp; Payment** — invoice discount
  (NONE/FIXED/PERCENTAGE), order tax %, due date, and multi-row
  payments (CASH/BANK_TRANSFER/CHEQUE/MOBILE_MONEY — `CASH_UNLINKED`
  exists server-side too).
- **Summary** — live subtotal/discount/tax/grand total, **"Deposits
  applied"** line (held balance auto-applied first), paid-now, balance.

Submit is `useIdempotentSubmit`-guarded → `client_request_id` travels;
server `Idempotent::run(Sale)` replays return the existing invoice
(`replayed: true`, HTTP 200 vs 201).

### Invoices list (`RepairInvoicesPage`)

`useServerTable('repair/api/invoices')` — sales joined to
`rep_job_sheets` (only invoiced jobs). Columns: Invoice, Job Sheet,
Customer, Date, Total, Balance, Payment (Paid/Partial/Due chips), Due
Date — all sortable; search on invoice no + customer + job no; filter
`payment_status` + `DateRangePicker` (from/to on `sale_date`) +
`BRANCH_FILTER`-equivalent `branch_id` param (assertCanAccess).

Row actions:

| Action | Gate | Notes |
|---|---|---|
| Print Invoice | any viewer | `window.open('repair/api/invoices/{id}/print')` — module route gates on `repair.invoices.view`/`manage` and delegates to the core `SaleController::pdf`, so the document is identical to a POS invoice without needing `sales.print` (RP5 fixed); a non-repair sale 404s via `assertRepairSale` |
| Collect Payment | `invoices.manage`, `≠ PAID` | payment modal → `POST invoices/{sale}/payments` |
| Send to Customer | `invoices.manage` | email/SMS/WhatsApp checkboxes → `send-notification` |
| Void | `repair.void_invoices` (exact-match — `repair.manage` no longer suffices) | reason ≥5 chars; warns when `amount_paid > 0` |

---

## Workflows

### Create invoice (`POST job-sheets/{j}/invoice`)

`RepairInvoiceService::createFromJob` — one transaction over the whole
billing write:

1. Double-billing guard: job re-read `FOR UPDATE` — concurrent
   submissions serialize; loser sees `sale_id` and 422s. `Idempotent`
   replays return the same sale.
2. Charges map onto their service products (skipped silently when the
   company has none configured); allocated/estimated parts become lines
   unless `exclude_part_ids`.
3. Pre-check then **atomic guarded decrement** — `available_quantity`
   minus the job's own reservations counts as available *to this job*;
   batch-located stock validates the batch belongs to the product and
   the **job's** branch.
4. `Sale` row (COMPLETED), `SaleItem`s with per-line discount/tax math
   (`net_base`, `tax_amount`, `line_total`), totals incl. invoice
   discount + order tax.
5. **Deposits settle first** — `RepairDepositService::applyToSale`
   writes a `DEPOSIT`-method `SalePayment` per deposit (oldest first,
   up to due) + `rep_deposit_applications` rows — **no drawer cash**.
   Then fresh payments (`tendered`/`change_given`/`payment_account_id`
   defaulting to the register's cash account).
6. `amount_paid`/`balance_due`/`payment_status` computed;
   `CreditPolicy::assertCanExtend` — an unpaid invoice is customer
   credit, same ceiling as POS (only `sales.credit_override` bypasses).
7. `job_sheet.sale_id` linked; billed parts → `used`; `excluded` parts
   stay `allocated` + audited; `post_invoice_status_id` auto-transition
   (skipped when it would release an unpaid device).
8. `AccountingPoster::postSale` + `NotificationDispatcher` `new_sale` —
   both no-op-safe; `RepairNotifier::statusChanged` fires post-commit.

### Collect payment (`POST invoices/{sale}/payments`)

Idempotent per `(request, sale_id)`. Locked sale → voided check →
balance check (overpay allowed **only for cash** — change recorded);
`BackdatePolicy` gates past dates; `PosRegister::assertDrawerForCash`
means cash needs the collector's open drawer (422 `register_required`)
and lands on `sales.register_id` when the sale was drawer-less —
Z-report attribution. `AccountingPoster::postSalePayment` + audit +
`sale_payment_received` notification.

### Void (`POST invoices/{sale}/void` — `repair.void_invoices`)

Fraud-guarded, one transaction over a `FOR UPDATE` row:

- `created_by = voider` → 422 unless `repair.manage` (maker-checker).
- **Any non-DEPOSIT payment blocks the void** — collected money must be
  reversed through the audited sale-payment delete first (`has_payments`
  422) — cash can never disappear with the invoice.
- Restores stock at the branch each `POS_SALE` movement actually
  deducted from, with compensating `SALE_REVERSAL` movements (history
  kept), batch quantities re-added.
- `AccountingPoster::voidSale` voids the sale journal + every payment
  journal; `unapplyForSale` returns deposit money to the deposits
  (applications `reversed_at`, DEPOSIT payments deleted).
- Job sheet unlinked (`sale_id → NULL`, re-billable), `used` parts back
  to `allocated` + re-reserved (`tryReserve` — a shortfall logs but
  never blocks the void), status log, sale soft-deleted,
  `invoice_voided` audit — **fail-closed: audit inside the tx**.

### Deposits (`GET/POST {j}/deposits`, `POST deposits/{d}/refund`)

Receive: job must be open + un-invoiced (`lockOpenJob`); cash deposits
need the receiver's open drawer — register `PAYIN` movement credited to
the **Customer Deposits** contra account; non-cash posts a journal.
`suggested_amount` = `deposit_suggest_percent` × estimate. Refund:
bounded by remaining balance, **refunder ≠ receiver** unless
`repair.manage`, reason ≥5 chars, cash refunds `PAYOUT` through the
refunder's drawer. All four paths idempotent + audited + status-logged.

---

## Validation &amp; errors

Invoice store: `items[]` ≤200 (TenantRule product/batch, qty
0.01–999999.9999, price ≤99M), `charges[]` ≤10 (`labor|diagnostic`),
`payments[]` ≤20 (method enum, BackdatePolicy dates), `exclude_part_ids`
≤500 ints, discount/tax/due_date/notes. Payment collect: date+amount
required, method enum (DEPOSIT not accepted from clients). Void/refund:
`reason` min:5.

Business 422s: already invoiced / replayed, nothing to invoice,
insufficient stock (pre-check + atomic), batch/location mismatch,
fully-paid invoice, non-cash overpayment, voided invoice, own-invoice
void, payments-collected void, closed/invoiced deposit target, refund
over balance / own-deposit refund, `credit_limit_exceeded`,
`register_required`, backdate denial, Notifications module absent
(`send-notification` → 422).

## Authorization walls

`invoices.view` reads; `invoices.manage` does every money act except
the two exact-match codes — `void_invoices` and `refund_deposits`
(deliberately outside the namespace so `invoices.manage` can't imply
them) — plus `release_unpaid` on the job side.

## Side effects &amp; audit

`invoice_created`, `payment_recorded`, `invoice_voided`,
`deposit_received`, `deposit_refunded`, `parts_excluded_from_invoice`,
`repair_invoices_exported` (needs `repair.export`, audited with format +
row count + filters). Stock: `POS_SALE` out, `SALE_REVERSAL` in.
Accounting: `postSale`, `postSalePayment`, `postCustomerDeposit`,
register `PAYIN`/`PAYOUT`, `voidSale`. Notifications: `new_sale`,
`sale_payment_received`, manual `new_sale` resend.

## Cross-page effects

Invoice = real sale → Sales list, customer statement, Z/daily reports,
Accounting journals, product stock/exports all see it. Void → sale in
the recycle bin, stock restored, job re-billable. Deposits held block
job closing; the job detail modal is where they're managed.

## Findings &amp; gaps

| # | Severity | Finding |
|---|---|---|
| RP1 | — | (shared) **Resolved** — `permissions` forwarded to `DataTable` → `export.view` holders get the icons (`repair.export`-gated + `invoices_exported` audited). Resolved across all four module lists — see job-sheets.md |
| RP5 | — | **Resolved** — module print route `GET repair/api/invoices/{sale}/print` (`repair.invoices.view`\|`manage`, `assertRepairSale`-scoped) delegates to the core `SaleController::pdf`; the row action now calls it, so repair-only viewers print without `sales.print`. Non-repair sales 404 |
| RP6 | info | Quirks: deposit apply order is strictly oldest-first (no choose-which); DEPOSIT payments don't appear in the core sale-payment editor's cash math (method excluded from `payment_method` filters elsewhere); `CASH_UNLINKED` exists in the deposit/billing method enums but not the billing UI's PAYMENT_METHODS list; void restores stock at the **movement** branch, which can differ from the job branch if data was migrated |
