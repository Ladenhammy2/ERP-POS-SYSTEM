# Party Reports — Customers & Suppliers

> **POS Reports Implementation — party analytics.** Two mirrored
> reports under the `pos.reports` tab shell — Customer Analytics and
> Supplier Analytics — each with a per-party **detail page** and an
> embedded **ledger (statement) view** drilled into from the details
> table's View action.
>
> Conventions (same as the other report docs): all queries are
> company-scoped via `BelongsToCompany`; `branch_id` filters go
> through `BranchScope::assertCanAccess` (403 on foreign branches) and
> `branch_id=0` means "unassigned / company-level masters" behind
> `assertCanViewCompanyLevel`; breakdown endpoints fetch lazily (only
> the active tab hits the server); the details tables run server-side
> at 25/page through `useServerTable` and export via the shared
> `ExportsTable` CSV path; money uses the company default
> currency/precision, dates the default format.
>
> Customers and suppliers are **shared masters** — a NULL `branch_id`
> row ("Unassigned") is visible to branch-restricted users. The branch
> filter narrows the *master set* by `customers.branch_id` /
> `suppliers.branch_id`, not the transactions' branch.

| Report | Tab | Permission | Endpoints | Detail + ledger |
|---|---|---|---|---|
| Customer Analytics | Customer | `customers.reports` | `api/customer-reports/*` | `…/{customer}/transactions`, `…/{customer}/ledger` + `/ledger/pdf` |
| Supplier Analytics | Supplier | `suppliers.reports` | `api/supplier-reports/*` | `…/{supplier}/transactions`, `…/{supplier}/ledger` + `/ledger/pdf` |

**The Walk-in customer fold.** Sales with `customer_id = NULL` (true
walk-in POS sales) are attributed to the customer record whose name
matches `'%walk%'` in the current company
(`CustomerReportController::effectiveCustomerIdSql()` →
`COALESCE(sales.customer_id, {walk-in id})`). If no Walk-in customer
record exists the fallback is `0`, which matches nothing — anonymous
sales simply fall out of every customer aggregate. This applies to the
summary aggregates, charts, top-customers/branch/type rollups, credit
analysis, the details table, the detail page's sales/payments/returns,
and the ledger service.

**Date semantics.** The date range filters the *transactions* only
(sales by `sale_date`, POs by `order_date`, payments by `payment_date`)
— never the party set itself. Customer/supplier counts, credit limits,
opening balances, type/status splits, and "New This Month" ignore the
range. On the ledger views the same `date_from`/`date_to` filter each
entry by its own date column.

---

## Purpose & Scope

**Purpose.** The party-facing POS reports — customer and supplier
analytics plus the per-party detail page that behaves as a statement of
account.

**In scope**

- Customer Analytics — aggregates, credit analysis, and the details
  breakdown
- Customer Detail — KPI cards and the Sales Orders / Payments / Returns /
  Ledger (statement) tabs
- Supplier Analytics — aggregates, payment analysis, details breakdown
- Supplier Detail — the equivalent per-supplier tabs
- Per section: filters → params, endpoints, KPI formulas, charts, every
  DataTable column and statement-line meaning

**Out of scope**

- Company-level money totals — [reports-financial.md](reports-financial.md)
- Editing a customer or supplier — [customers.md](customers.md),
  [suppliers.md](suppliers.md)

## Customer Analytics — `customers.reports`

> Customer purchase history, outstanding balances, top customers, and
> credit analysis.

**Frontend:** `reports/pages/CustomerReportPage.jsx` ("Customer Analytics")
**Backend:** `POSbot/CustomerReportController.php`

### Filters → request params

`DateRangePicker` (`date_from`/`date_to` — sale aggregates only) ·
**Group By** selector (daily/weekly/monthly/yearly, default `monthly`
— trend bucketing only) · page-header free-text **Search customers…**
(`search` — `name` or `code` LIKE in `applyFilters`, *and* the client
search on the details endpoint's mapped rows) · `FilterDropdown`
persisted under `report-filters:customer`: **Branch**
(`BRANCH_FILTER`), **Type** (individual / business), **Status**
(Active=`true` / Inactive=`false`).

### Endpoints

| Endpoint | Serves |
|---|---|
| `GET api/customer-reports/summary` | the 9 KPI cards |
| `GET api/customer-reports/charts` | all 5 charts |
| `GET api/customer-reports/top-customers` | Top Customers tab (lazy) |
| `GET api/customer-reports/by-branch` · `by-type` | lazy breakdown tabs |
| `GET api/customer-reports/credit-analysis` | Credit Analysis table |
| `GET api/customer-reports/details` | Customer Details table (paginated, sorted, searched, `?export=` CSV `customer-details`) |
| `GET api/customer-reports/{customer}/transactions` | detail page |
| `GET api/customer-reports/{customer}/ledger` · `…/ledger/pdf` | ledger JSON + A4 PDF |

### KPI cards — formulas

Card row 1 (5 cards) + row 2 (4 cards). Customer-set metrics run on the
filtered `customers` query; sales metrics run on
`salesForCustomers(filtered ids)` = `status = COMPLETED`, effective
customer ∈ set, `sale_date` in range:

```
Total Customers       = COUNT(*)                                  customers
Active Customers      = COUNT(*) WHERE is_active = 1              customers
Total Revenue         = Σ sales.grand_total                       COMPLETED, range
Total Outstanding     = Σ sales.balance_due                       COMPLETED, range
Avg Order Value       = AVG(sales.grand_total)                    COMPLETED, range
Total Orders          = COUNT(*) sales                            COMPLETED, range
New This Month        = COUNT(*) WHERE YEAR/MONTH(created_at) = now
Total Credit Limit    = Σ credit_limit  (NULL counted as 0)       customers
Credit Utilization    = total_outstanding ÷ total_credit_limit × 100   (0 when limit = 0)
```

`Credit Utilization` renders `x.x%`; the card flips **red** when
`> 80`, else green. The payload also returns `total_collected`
(Σ `amount_paid`), `business_customers`, `individual_customers`, and
`customers_over_credit_limit` (customers whose filtered-period
outstanding exceeds their non-NULL `credit_limit`) — none rendered as
cards.

### Charts (`/charts`)

| Chart | Type | Series / data |
|---|---|---|
| Revenue Trend (`CCY`) | `LineChart` 350px | one series `Revenue` (`#6366f1`): `Σ grand_total` of COMPLETED sales for the filtered customers, bucketed by `group_by`, **zero-filled** across every period between `date_from`/`date_to` — which default to the **current calendar year** when unset. Labels `M d` / `o-\WW` / `M Y` / `Y`. |
| Customer Types | `PieChart` 350px | `COUNT(*)` per `customers.type`, label `ucfirst(type)` |
| Top 5 by Revenue | `BarChart` 300px | top 5 effective customers by `Σ grand_total`, indigo bar, currency-formatted |
| Top 5 by Outstanding | `BarChart` 300px | top 5 by `Σ balance_due` over sales with `balance_due > 0`, red (`#ef4444`) |
| Active vs Inactive | `PieChart` 300px | customer counts per `is_active`; zero slices dropped |

### Breakdown tabs (lazy — `useLazyBreakdowns`)

**Top Customers by Revenue** — `api/customer-reports/top-customers`,
CSV `top-customers`. Customers LEFT JOIN their in-range COMPLETED
sales via the effective-customer SQL (customers with zero sales still
appear at the bottom), ordered `total_revenue` desc.

| Column | Source / formula | Notes |
|---|---|---|
| Customer | `name` + `customer_code` sub-line (`—` when NULL) | sortable |
| Type | `customers.type` | badge: individual=blue, business=purple |
| Orders | `COUNT(sales.id)` | sortable, centered |
| Revenue | `Σ sales.grand_total` (0-filled) | sortable, right, medium |
| Paid | `Σ sales.amount_paid` | sortable, right, green |
| Outstanding | `Σ sales.balance_due` | sortable, right; red bold when > 0 else slate |
| Credit Limit | `customers.credit_limit` | sortable, right; `—` when ≤ 0 |
| Credit Used | `outstanding ÷ credit_limit × 100` | sortable; progress bar green <50 / amber ≥50 / red >100, capped at 100% width + `x%` text |
| Last Order | `MAX(sale_date)` | sortable; `—` when never ordered |

Totals row: Orders, Revenue, Paid, Outstanding.

**Customers by Branch** — `api/customer-reports/by-branch`, CSV
`customers-by-branch`. Regroups the same join by `customers.branch_id`
(NULL → "Unassigned" / code `—`).

| Column | Source | Notes |
|---|---|---|
| Branch | `branch.name` or `Unassigned` | sortable |
| Code | `branch.code` or `—` | sortable, mono |
| Customers | `COUNT(DISTINCT customers.id)` | sortable, centered |
| Revenue | `Σ grand_total` | sortable, right |
| Outstanding | `Σ balance_due` | red when > 0 |

Totals row: Customers, Revenue, Outstanding. Ordered revenue desc.

**Customers by Type** — `api/customer-reports/by-type`, CSV
`customers-by-type`. Same join regrouped by `customers.type`.

| Column | Source | Notes |
|---|---|---|
| Type | `type_label` (`ucfirst(type)`) | type-colored badge |
| Customers | `COUNT(DISTINCT id)` | centered |
| Revenue | `Σ grand_total` | right |
| Outstanding | `Σ balance_due` | red when > 0 |
| Avg Order | `AVG(grand_total)` | right |

Totals row: Customers, Revenue, Outstanding.

### Credit Analysis — `api/customer-reports/credit-analysis`

CSV `customer-credit-analysis`. Filtered customers LEFT JOIN in-range
COMPLETED sales, `HAVING Σ balance_due > 0` — **only customers with
current outstanding appear**, ordered outstanding desc.

| Column | Source / formula | Notes |
|---|---|---|
| Customer | `name` | sortable |
| Code | `code` or `—` | sortable, mono |
| Credit Limit | `credit_limit` (NULL shown) | sortable; `—` when NULL |
| Opening Bal | `customers.opening_balance` | sortable, right |
| Outstanding | `Σ sales.balance_due` | sortable, red bold |
| Utilization | `outstanding ÷ credit_limit × 100` (0 for NULL/zero limit) | sortable; same 3-color bar + `x%` |
| Status | **classifier:** NULL limit → `No Limit`; `util > 100` → `Over Limit`; `≥ 50` → `Near Limit`; else `OK` | sortable; No Limit=slate, OK=green, Near=amber, Over=red |

Totals row: Opening Bal, Outstanding.

### Customer Details — `api/customer-reports/details`

Server-paginated (`useServerTable`, default `name` asc, 25/page), CSV
`customer-details`, export filename `customer-details.csv`. The page
search box applies **server-side in PHP** after row-mapping over a
concatenated string of `name code type phone city branch.name
active|inactive` (so "active" and branch names are searchable — unlike
the SQL `applyFilters` which searches only name/code). The **View**
row action calls `onViewCustomer(id)` → Customer Detail page.

| Column | Source / formula | Notes |
|---|---|---|
| Customer | `name` + `code` sub-line | sortable |
| Type | `type` | sortable, badge |
| Phone | `phone` or `—` | sortable |
| City | `city` or `—` | sortable |
| Branch | `branch.name` or `—` | sortable |
| Status | `is_active` | sortable; Active green / Inactive slate |
| Orders | `COUNT(*)` COMPLETED sales in range | sortable, centered |
| Revenue | `Σ grand_total` | sortable, right |
| Outstanding | `Σ balance_due` | sortable; red when > 0 |
| Last Order | `MAX(sale_date)` | sortable; `—` never |

Totals row: Orders, Revenue, Outstanding. Server-side sort whitelist =
the 10 rendered keys + `is_active`; unknown sorts fall back to `name`.
CSV export columns add `Code` and drop nothing — 11 columns incl.
Status text and formatted money/date.

### Formulas

```
effective_customer_id = COALESCE(sales.customer_id, walk_in_customer_id)
sales set             = status COMPLETED ∧ effective_customer ∈ filtered ∧ sale_date ∈ range
credit_utilization    = outstanding ÷ credit_limit × 100     (0 / NULL limit → 0 or 'No Limit')
credit status         = No Limit | Over (>100) | Near (≥50) | OK
```

**Edge cases.** Walk-in fold (above); customers with no sales surface
in Top Customers / details with zeroed money and `—` last-order; the
details search text also matches `branch.name` and the literal
"active"/"inactive"; inactive customers' historical sales still count
(filter only narrows the master set).

---

## Customer Detail — `api/customer-reports/{customer}/transactions`

**Frontend:** `reports/pages/CustomerDetailPage.jsx` — reached via the
details table's View action; header is a **Back to Reports** button +
party block (name, `Code:`, phone, type). One endpoint returns
`summary.customer` (id, name, code, phone, email, type, credit_limit,
opening_balance), `summary.totals`, and three capped lists
(**200 rows each**, desc by date).

**Sales scope:** `status = COMPLETED` sales for the customer — plus
NULL-`customer_id` sales when this *is* the Walk-in customer. Payments
are joined `whereHas(sale)` under the same scope; returns read
`sales_returns` directly (COMPLETED only; skipped entirely when the
table is absent), branch-constrained via `BranchScope::constrain`.

### KPI cards (8)

```
Total Orders        = COUNT(sales)                    (≤200 cap applies)
Total Revenue       = Σ grand_total
Total Paid          = Σ amount_paid
Outstanding         = Σ balance_due                   (red card when > 0)
Payments Count      = COUNT(payments)
Payments Amount     = Σ payments.amount
Returns Count       = COUNT(returns)
Returns Amount      = Σ returns.grand_total
```

### Tab: Sales Orders — columns

Client-side `DataTable` (searchable, exportable, CSV
`customer-{code}-sales`, count badge in the tab label).

| Column | Source | Notes |
|---|---|---|
| Invoice # | `invoice_no` | sortable, indigo mono |
| Sale Date | `sale_date` | sortable, default format |
| Branch | `branch.name` or `—` | sortable |
| Sales Person | `salesPerson.name` or `—` | sortable |
| Items | `items.count` | sortable, centered |
| Grand Total | shared `grandTotalColumn()` | right |
| Paid | shared `cashPaidColumn()` → `amount_paid` | right |
| Balance | shared `balanceDueColumn()` → `balance_due` | right |
| Payment | `payment_status` | badge: PAID green / PARTIALLY_PAID amber / UNPAID red (label de-underscored) |
| Status | `status` | badge: COMPLETED green (DRAFT amber / CANCELLED red fallback) |

Totals: Items, Grand Total, Paid, Balance.

### Tab: Sales Payments — columns

CSV `customer-{code}-payments`. `sale_payments` for this customer's
sales, `payment_date` desc.

| Column | Source | Notes |
|---|---|---|
| Payment # | `payment_no` | indigo mono |
| Invoice # | `sale.invoice_no` or `—` | mono |
| Date | `payment_date` | default format |
| Method | `payment_method` | label map: CASH / BANK TRANSFER / CHEQUE / MOBILE MONEY / CASH UNLINKED |
| Reference | `reference_no` or `—` | |
| Branch | `branch.name` or `—` | |
| Received By | `creator.name` (created_by) or `—` | |
| Collected By | `collector.name` or `—` | |
| Amount | `amount` | right, green |

Totals: Amount.

### Tab: Sales Returns — columns

CSV `customer-{code}-returns`. `sales_returns` rows joined to
`branches` for `branch_name`, with column aliases (`return_number →
return_no`, `return_total → grand_total`) matching the table contract —
COMPLETED only.

| Column | Source | Notes |
|---|---|---|
| Return # | `return_no` → `invoice_no` → `—` | mono |
| Return Date | `return_date` → `sale_date` | |
| Reason | `reason` or `—` | |
| Branch | `branch.name` → `branch_name` → `—` | |
| Return Amount | `grand_total` → `total` → 0 | right, red |
| Status | `status` or `COMPLETED` | shared badge map |

Totals: Return Amount. Empty state notes returns appear once the
returns module is configured.

### Tab: Ledger — Customer Statement

Embeds `CustomerLedgerView` (`api/customer-reports/{customer}/ledger`).

**Toolbar:** client-side free-text **Search ledger…** (filters the
rendered entries client-side — the DataTable's own search is off) ·
`DateRangePicker` (`date_from`/`date_to` — per-entry date columns:
`sale_date`, `payment_date`, `return_date`) · `FilterDropdown`
`report-filters:customer-ledger` with the single **Business Location**
filter (branch; `0` = company-level, `assertCanViewCompanyLevel`,
otherwise `assertCanAccess` then `BranchScope::constrain` on sales and
payments; returns constrained separately). Changing any filter
refetches the endpoint. Entries are returned **unpaginated**.

**Export menu** (four options): **Export PDF** → streams
`…/ledger/pdf?…` (`reports.customer-ledger` Dompdf view, A4 portrait,
`customer-ledger-{code}.pdf`) in a new tab · **Export CSV** · **Export
JSON** · **Print** — the last three via `tableRef` on the DataTable
(`customer-{code}-ledger` filename).

**Statement header (screen + PDF shape):** company profile block
(logo/name/email/phone/address) beside the "Customer Statement" title;
then **Customer Details** (name, phone, address line) beside an
**Account Summary** card:

```
Balance Due       = max(0, closing_balance)         (indigo, large)
Opening Balance   = customers.opening_balance
Total Invoice     = Σ grand_total of the filtered COMPLETED sales
Total Paid        = Σ payments.amount in range
Advance Balance   = |closing_balance| when negative else 0
(+ "Amount Enclosed" write-in box and "Make all checks payable to {company}")
```

**Ledger construction** (`CustomerLedgerService::reportLedger`):

| Entry type | Rows | Date | Reference | Debit | Credit | `for_account` / description |
|---|---|---|---|---|---|---|
| Sell | COMPLETED sales for the customer (+ NULL ids for Walk-in) | `sale_date` | `invoice_no` | `grand_total` | — | `customer.name` / `SALES` |
| Payment | `sale_payments` on those sales | `payment_date` | `payment_no` | — | `amount` | payment method (uppercase) / `PAYMENT FOR ACCOUNT` |
| Sales Return | `sales_returns` COMPLETED rows for the customer | `return_date` | `return_number` or `RET-{id}` | — | `return_total` | `customer.name` / `SALES RETURN` |

Entries sort by `date` + type suffix (sales → payments → returns
within a day). Payload extras per entry: `type`, `location`
(branch name; `—`-able), `payment_status` on sale rows
(`Paid`/`Partial`/`Due`), `payment_method`, `others` (sales-person
name on sales, payment reference on payments).

```
opening_balance  = customers.opening_balance
running balance  = previous balance + debit − credit      (starts at opening)
closing_balance  = final running balance
balance_due      = max(0, closing)      advance_balance = |closing| when < 0
```

**Ledger table columns** (all sortable; no pagination; totals row):

| Column | Source | Notes |
|---|---|---|
| Date | `date` | default format |
| Reference | `reference` | indigo mono (invoice / payment / return #) |
| For A/C (Split) | `for_account` or `—` | customer name or payment method |
| Description | `description` | `SALES` / `PAYMENT FOR ACCOUNT` / `SALES RETURN` |
| Debit | `debit` | right; blank when 0 |
| Credit | `credit` | right; blank when 0 |
| Balance | `balance` | right, indigo — running balance after the row |

Totals row: Debit = `total_debit`, Credit = `total_credit`, Balance =
`closing_balance`.

---

## Supplier Analytics — `suppliers.reports`

> Supplier purchase history, outstanding balances, top suppliers, and
> procurement analysis.

**Frontend:** `reports/pages/SupplierReportPage.jsx` ("Supplier Analytics")
**Backend:** `POSbot/SupplierReportController.php`

**The received-basis rule** (shared with the Purchases Report): every
PO aggregate is gated on `whereHas(items, received_qty > 0)` — a PO
with nothing received contributes **no** count, spend, or outstanding.
Spend = `Σ line_total × received_ratio` where

```
received_ratio = 1                                  received_qty ≥ ordered_qty
               = received_qty ÷ ordered_qty         otherwise
```

`total_paid` / `total_outstanding` per PO come from
`PurchaseOrder::receivedMetricsForIds` (`received_grand_total`,
`received_balance_due = max(0, received_value − total_paid)`) — so
outstanding is measured against **what arrived**, not what was
ordered.

### Filters → request params

Identical strip to the customer report: search box (`name`/`code`),
Group By, `DateRangePicker` (`order_date` range on the PO aggregates),
`FilterDropdown` `report-filters:supplier` — Branch, Type
(individual/business), Status (Active/Inactive).

### Endpoints

| Endpoint | Serves |
|---|---|
| `GET api/supplier-reports/summary` | the 9 KPI cards |
| `GET api/supplier-reports/charts` | all 5 charts |
| `GET api/supplier-reports/top-suppliers` | Top Suppliers tab (lazy) |
| `GET api/supplier-reports/by-branch` · `by-type` | lazy breakdown tabs |
| `GET api/supplier-reports/payment-analysis` | Payment Analysis table |
| `GET api/supplier-reports/details` | Supplier Details table (paginated, CSV `supplier-details`) |
| `GET api/supplier-reports/{supplier}/transactions` | detail page |
| `GET api/supplier-reports/{supplier}/ledger` · `…/ledger/pdf` | ledger JSON + A4 PDF |

### KPI cards — formulas

```
Total Suppliers       = COUNT(*)                                  suppliers
Active Suppliers      = COUNT(*) WHERE is_active = 1              suppliers
Total Spend           = Σ received-basis spend                    received POs, range
Total Outstanding     = Σ received_balance_due                    received POs, range
Avg PO Value          = total_spend ÷ total_pos                   (0 when no POs)
Total POs             = COUNT(*) POs with any received item       range
New This Month        = COUNT(*) WHERE YEAR/MONTH(created_at) = now
Avg Lead Time         = AVG(lead_time_days) rounded 1dp           suppliers (renders "x.xd")
Opening Balances      = Σ suppliers.opening_balance               suppliers
```

Payload also returns `business_suppliers`, `individual_suppliers`,
`total_paid` — not rendered.

### Charts (`/charts`)

| Chart | Type | Series / data |
|---|---|---|
| Spend Trend (`CCY`) | `LineChart` 350px | one series `Spend` (`#6366f1`): `Σ line_total × received_ratio` bucketed on `order_date` by `group_by`, zero-filled, default range = current year |
| Supplier Types | `PieChart` 350px | `COUNT(*)` per `type` |
| Top 5 by Spend | `BarChart` 300px | top 5 by received-basis `total_spend` (>0 only), indigo |
| Top 5 by Outstanding | `BarChart` 300px | top 5 by `total_outstanding` (>0 only), red |
| Active vs Inactive | `PieChart` 300px | counts per `is_active`; zero slices dropped |

### Breakdown tabs (lazy)

**Top Suppliers by Spend** — `api/supplier-reports/top-suppliers`,
CSV `top-suppliers`. All filtered suppliers mapped over the PO
aggregates, `total_spend` desc.

| Column | Source / formula | Notes |
|---|---|---|
| Supplier | `name` + `supplier_code` sub-line (`—`) | sortable |
| Type | `type` | badge |
| POs | `total_pos` | sortable, centered |
| Spend | `total_spend` (received basis) | sortable, right, medium |
| Paid | `total_paid` | sortable, green |
| Outstanding | `total_outstanding` | sortable; red bold > 0 |
| Lead Time | `lead_time_days` | sortable; `xd` or `—` when 0 |
| Last PO | `last_po_date` | sortable; `—` |

Totals: POs, Spend, Paid, Outstanding.

**Suppliers by Branch** — `api/supplier-reports/by-branch`, CSV
`suppliers-by-branch`. Grouped by `suppliers.branch_id` (NULL →
"Unassigned"), spend desc: Branch · Code · Suppliers (count) · Spend ·
Outstanding; totals on the last three.

**Suppliers by Type** — `api/supplier-reports/by-type`, CSV
`suppliers-by-type`. Grouped by `type`: Type badge · Suppliers · Spend
· Outstanding · **Avg PO = Σ spend ÷ Σ POs**; totals on Suppliers,
Spend, Outstanding.

### Payment Analysis — `api/supplier-reports/payment-analysis`

CSV `supplier-payment-analysis`. Only suppliers with
`total_outstanding > 0`, ordered outstanding desc — the payable-aging
companion to the customer's credit table.

| Column | Source / formula | Notes |
|---|---|---|
| Supplier | `name` + `supplier_code` sub-line | sortable |
| Opening Bal | `opening_balance` | sortable, right |
| Outstanding | `Σ received_balance_due` | sortable, red bold |
| Total Paid | `Σ total_paid` | sortable, green |
| Payment Terms | `payment_terms` or `—` | sortable |
| Last Payment | `MAX(payment_date)` over the supplier's POs | sortable; `—` |
| Avg Pay Days | `AVG(DATEDIFF(payment_date, order_date))` joined PO→payments, rounded 1dp | sortable; `xd` — **green ≤30, amber ≤45, red >45**, `—` when 0 |

Totals: Opening Bal, Outstanding, Total Paid. The pay-stats query
filters payments by the *PO's* `order_date` range, not the payment
date — an out-of-range payment on an in-range PO still counts.

### Supplier Details — `api/supplier-reports/details`

Server-paginated (default `name` asc, 25/page), CSV `supplier-details`
with a **View** row action → Supplier Detail page. PHP-side search over
`name code type contact_person phone branch.name active|inactive`.

| Column | Source / formula | Notes |
|---|---|---|
| Supplier | `name` + `code` sub-line | sortable |
| Type | `type` | sortable, badge |
| Contact | `contact_person` or `—` | sortable |
| Phone | `phone` or `—` | sortable |
| Branch | `branch.name` or `—` | sortable |
| Status | `is_active` | sortable; Active green / Inactive slate |
| Lead Time | `lead_time_days` | sortable; `xd` or `—` |
| POs | `total_pos` | sortable, centered |
| Spend | `total_spend` | sortable, right |
| Outstanding | `total_outstanding` | sortable; red when > 0 |
| Last PO | `last_po_date` | sortable; `—` |

Totals: POs, Spend, Outstanding. Export columns: the 11 rendered plus
`Code` (12 total), money/date formatted.

---

## Supplier Detail — `api/supplier-reports/{supplier}/transactions`

**Frontend:** `reports/pages/SupplierDetailPage.jsx` — same layout as
the customer detail (Back button + supplier block), 8 KPI cards, four
tabs, lists capped at 200 each.

**PO scope:** `whereHas(items, received_qty > 0)` — only POs with
received stock; `grand_total` shown is `received_grand_total`,
`balance_due` is `received_balance_due`, and `payment_status` is
derived via `PurchaseOrder::paymentStatusFor(receivedGrand, totalPaid)`
(not the stored column). Payments join `whereHas(purchaseOrder)`
supplier; returns read `purchase_returns` when the table exists.

### KPI cards (8)

```
Total POs        = COUNT(received POs)        Total Spend = Σ received_grand_total
Total Paid       = Σ total_paid               Outstanding = Σ received_balance_due   (red > 0)
Payments Count / Amount    = COUNT / Σ purchase_payments
Returns Count / Amount     = COUNT / Σ purchase_returns.grand_total
```

### Tab: Purchase Orders — columns

CSV `supplier-{code}-purchase-orders`, `order_date` desc.

| Column | Source | Notes |
|---|---|---|
| PO # | `po_number` | indigo mono |
| Order Date | `order_date` | default format |
| Branch | `branch.name` or `—` | |
| Items | `items.count` | centered |
| Grand Total | shared `grandTotalColumn()` → **received value** | right — not the ordered total |
| Paid | shared `cashPaidColumn(key=total_paid)` | right |
| Balance | shared `balanceDueColumn()` → `received_balance_due` | right |
| Payment | derived `payment_status` | PAID green / PARTIALLY PAID amber / UNPAID red |
| Status | `status` | PENDING/ORDERED amber-blue, PARTIALLY RECEIVED amber, FULLY RECEIVED green, CANCELLED red |

Totals: Items, Grand Total, Paid, Balance.

### Tab: Purchase Payments — columns

CSV `supplier-{code}-payments`, `payment_date` desc: Payment # ·
PO # (`purchaseOrder.po_number` or `—`) · Date · Method (same label
map) · Reference · Branch (the **PO's** branch) · **Paid By**
(`creator.name`) · Amount (green). Totals: Amount.

### Tab: Purchase Returns — columns

CSV `supplier-{code}-returns` — same resilient raw-row shape as the
customer returns tab: Return # (`return_no` → `po_number` → `—`) ·
Return Date (`return_date` → `order_date`) · Reason · Branch · Return
Amount (`grand_total` → `total` → 0, red) · Status. Totals: Return
Amount.

### Tab: Ledger — Supplier Statement

Embeds `SupplierLedgerView` (`api/supplier-reports/{supplier}/ledger`),
built by `SupplierReportController::buildLedgerData` (same shape as
the customer ledger — search box, date range, Business Location
filter, unpaginated entries, PDF/CSV/JSON/Print export menu).

| Entry type | Rows | Date | Reference | Debit | Credit |
|---|---|---|---|---|---|
| Purchase | received-basis POs (`received_qty > 0`) | `order_date` | `po_number` | `received_grand_total` | — |
| Payment | `purchase_payments` on the supplier's POs | `payment_date` | `payment_no` | — | `amount` |
| Purchase Return | `purchase_returns` | `return_date` | `return_no` or `RET-{id}` | — | `grand_total` |

Same sort keying, same running-balance math
(`opening_balance` → `+ debit − credit`), same
`balance_due = max(0, closing)` (here = amount owed **to** the
supplier) and `advance_balance` on negative closings. Per-entry
extras: `payment_status` derived from received metrics on PO rows,
`location` = PO branch, `payment_method` + `others` (payment
reference) on payment rows.

**Statement header:** "Supplier Statement" title + company block;
**Supplier Details** panel (name, phone, email, address — note email
is shown here but not on the customer panel); **Account Summary**:
Balance Due · Opening Balance · **Total Purchases** (`total_po_amount`
= Σ `received_grand_total`) · Total Paid · Advance Balance · "Make all
checks payable to {supplier}".

**Ledger table columns** — identical 7-column shape to the customer
ledger: Date · Reference (PO/payment/return #) · For A/C (Split)
(supplier name or payment method) · Description (`PURCHASES` /
`PAYMENT FOR ACCOUNT` / `PURCHASE RETURN`) · Debit (blank when 0) ·
Credit (blank when 0) · Balance (running). Totals row: `total_debit`,
`total_credit`, `closing_balance`.

---

## Errors — Party Reports

Read-only — permission and load failures only.

| Error | Cause |
|---|---|
| Generic `CheckPermission` 403 | `customers.reports` / `suppliers.reports` on every endpoint + CSV/PDF |
| 404 on detail/ledger | `{customer}`/`{supplier}` route binding — trashed or foreign-company party |
| Ledger export failure | the A4 PDF stream 404s/403s like the page — check permission + party binding |
| Silent empty breakdowns | lazy tabs (Transactions/Returns/Payments/Ledger) render empty on failure |

### Non-error behaviors

- Customer ledger folds `customer_id = NULL` sales under the Walk-in
  name-match — deleting the Walk-in customer splits those rows into an
  unattributed bucket, not an error.
- Supplier aggregates count **received** value only — a PO with no
  receipts contributes zero to every KPI.
- Ledger rows are unpaginated from `opening_balance` — long histories
  render fully.

## Party reports — edge cases & caveats

- **Two different "outstanding" bases.** Customer outstanding = raw
  `Σ sales.balance_due`; supplier outstanding = `received_balance_due`
  (prorated to received stock). A fully-ordered-but-unreceived PO
  contributes nothing anywhere in the supplier report.
- **The date range moves different date columns** per family:
  `sale_date` (customer), `order_date` (supplier — including the
  payment-analysis pay-stats join), `payment_date` (ledger payments),
  `return_date` (ledger returns). The master set itself is never
  date-filtered.
- **Credit vs payment analysis populations differ.** Customer credit
  analysis classifies on `utilization` (NULL limit → "No Limit");
  supplier payment analysis has no utilization concept — it's the
  payable-aging table with `avg_payment_days` colored ≤30 / ≤45 / >45.
- **Walk-in fold is customer-only** — there is no anonymous-supplier
  equivalent.
- **Detail-page lists cap at 200** — heavy accounts are truncated, not
  paginated; the KPI totals sum the fetched 200, not the account.
- **Ledgers are unpaginated** and include the party's
  `opening_balance` as the starting running balance — so a filtered
  period's *opening* still reflects the master record's opening
  balance, not a period-opening reconstruction.
- **Returns are schema-guarded** — if `sales_returns` /
  `purchase_returns` are absent the tabs and ledger entries render
  empty rather than erroring. (`purchase_returns` has no feature yet —
  the guard is forward-compat.)
- **Inactive parties keep their history** — the Status filter narrows
  the master list only.
