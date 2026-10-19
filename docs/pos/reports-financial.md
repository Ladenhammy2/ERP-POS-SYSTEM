# POS Reports Implementation

> The `pos.reports` page is one tabbed shell
> (`PosReportsTabbedPage.jsx`, 17 permission-gated tabs — the active
> tab persists in `localStorage`). Every report follows the same
> architecture: a **React page** sends one shared filter object to a
> dedicated **`POSbot/*ReportController`** which computes all
> aggregates server-side — the frontend only formats and renders.
>
> This document records, for each report, the exact inputs, the
> endpoints, every KPI/column, and **the precise formulas behind each
> populated value** — taken from the controllers, not inferred.
>
> Conventions that apply to every report unless noted:
>
> - **Scope:** `branch_id` filters are validated by
>   `BranchScope::assertCanAccess` (403 on foreign branches);
>   company/branch isolation is always enforced.
> - **Default status:** reports default to `COMPLETED` documents only
>   unless a status filter overrides it — drafts, cancelled, and
>   converted records never enter aggregates by default.
> - **Returns:** where stated, `sales_returns` rows only count when the
>   return itself is `COMPLETED` **and** its `original_sale_id` is in
>   the filtered sale set.
> - **Money:** default company currency + precision; dates in default
>   format/timezone.
> - **`net_base`** (sale_items / sales_return_items) = line revenue
>   **before** order tax and shipping — i.e.
>   `qty × unit_price − line discount (+ line tax where inclusive)`.
> - **`unit_cost`** on an item = the cost basis recorded at
>   transaction time (WAC), not today's `cost_price`.

---

## Purpose & Scope

**Purpose.** The money-facing POS reports — six reports that answer "how
much did we sell, buy, collect, pay, earn, and owe in tax?" with filters,
KPI cards, charts and drill-down tables per report.

**In scope**

- Sales Report — revenue, discounts, tax, cost and margin on completed
  sales
- Purchases Report — spend on a received-goods basis
- Sale Payment Report and Purchase Payment Report — collections and
  payouts, including their two-population date nuance
- Profit & Loss — revenue vs COGS vs expenses
- Tax Report — tax collected vs paid
- Per report: filters → request params, endpoints, KPI formulas, charts,
  every breakdown table and every DataTable column

**Out of scope**

- Product performance reports — [reports-products.md](reports-products.md)
- Stock position reports — [reports-stock.md](reports-stock.md)
- Customer/supplier analysis — [reports-parties.md](reports-parties.md)
- Cash registers — [reports-registry.md](reports-registry.md)

## Sales Report — `pos_reports.sales`

> Sales & profitability analytics: net revenue, COGS, gross profit,
> collections and outstanding — with 7 drill-down breakdowns and a
> clickable invoice detail list.

**Frontend:** `reports/pages/SalesReportPage.jsx` ("Sales &
Profitability Analytics")
**Backend:** `POSbot/SaleReportController.php`

### Filters → request params

`DateRangePicker` (`date_from`, `date_to` on `sale_date`) · Group By
(`group_by`: daily/weekly/monthly/yearly, default `monthly`) ·
`FilterDropdown` persisted under `report-filters:sales`: Branch ·
Category (`api/product-categories/search`) · Brand
(`api/product-brands/search`) · Customer · Sales Person
(`USER_FILTER`) · Status (DRAFT/COMPLETED/CANCELLED) · Payment Status
(UNPAID/PARTIALLY_PAID/PAID). An optional `payment_method` param also
exists (sales having a payment of that method).

Same params drive **every** endpoint on the page. Category/brand act
twice: on the sales set (`whereHas items.product`) and on item-level
aggregates (`whereHas product`), so the item math only counts matching
lines.

### Endpoints

| Endpoint | Serves |
|---|---|
| `GET api/sales-reports/summary` | the 9 KPI cards |
| `GET api/sales-reports/charts` | trend + pies + top-5 bars |
| `GET api/sales-reports/by-product` · `by-category` · `by-brand` · `by-customer` · `by-branch` · `by-payment-method` · `by-sales-person` | breakdown tabs (lazy — only the active tab fetches, cached until filters change) |
| `GET api/sales-reports/details` | paginated invoice list (sort `sale_date` desc, 25/page, export `sale-report-details`) |

### KPI cards — formulas

| Card | Formula (all over the filtered sale set) |
|---|---|
| **Gross Revenue** | `Σ items.quantity × items.unit_price − Σ return_items.quantity × return_items.unit_price` |
| **Total Discounts** | `Σ items.discount_amount` *(sale line discounts — returns not netted here)* |
| **Net Revenue** | `Σ items.net_base − Σ return_items.net_base` |
| **Estimated COGS** | `Σ items.quantity × items.unit_cost − Σ return_items.quantity × return_items.unit_cost` |
| **Gross Profit** | `Net Revenue − Estimated COGS`, shown with margin `Gross Profit ÷ Net Revenue × 100` (0 when net ≤ 0) |
| **Total Sales Count** | `COUNT(*)` of filtered sales |
| **Total Collected** | `Σ sales.amount_paid` |
| **Outstanding Balance** | `Σ sales.balance_due` |
| **Avg Order Value** | `AVG(sales.grand_total)` |

Note the deliberate asymmetry: **Collected/Outstanding/AOV are
sale-level (`grand_total`-family, not return-adjusted)** while
revenue/COGS/profit are item-level and **net of completed returns**.

### Charts (`api/sales-reports/charts`)

- **Sales & Profitability Trend** — 4 series over every period in the
  range (zero-filled; default range = the **current full year**):
  `Revenue = Σ grand_total` · `Collected = Σ amount_paid` ·
  `COGS = Σ(qty×unit_cost) − returns` · `Gross Profit = (net_base −
  return net_base) − COGS`, bucketed by `group_by`
  (`%Y-%m` / `%Y-%m-%d` / `%x-W%v` / `%Y`).
- **Sales by Status** + **Payment Status** — `COUNT(*)` pies grouped
  by each field.
- **Top 5 Customers** — `Σ grand_total` per customer (`NULL →
  "Walk-in Customer"`), desc.
- **Top 5 Products (by Qty)** — `Σ items.quantity` per product, desc.

### Breakdown tables

All exportable; totals rows are client-side column sums.

- **By Product** — per product (net of returns):
  `total_qty = Σqty − Σreturn_qty` ·
  `avg_sell_price = gross_sales ÷ total_qty` (4 dp) ·
  `gross_sales = Σ(qty×unit_price) − returns` ·
  `discounts = Σdiscount_amount − returns` ·
  `net_revenue = Σnet_base − returns` ·
  `cogs = Σ(qty×unit_cost) − returns` ·
  `gross_profit = net_revenue − cogs` ·
  `margin = gross_profit ÷ net_revenue × 100`.
- **By Category / By Brand** — the same product aggregates regrouped
  by `category_id` / `brand_id` (Uncategorized / No Brand buckets);
  `product_count` = distinct products in the group; margin recomputed
  from group sums.
- **By Customer** — `COUNT(*)`, `Σ grand_total`, `Σ amount_paid`,
  `Σ balance_due` grouped by `customer_id`; `total_revenue` is
  **return-adjusted** (`− Σ sales_returns.return_total` of completed
  returns); outstanding is not.
- **By Branch** — same sale-level sums per branch **plus** item-level
  `net_revenue`, `cogs`, `gross_profit`, `margin` (all net of returns,
  via `sales.branch_id`).
- **By Payment Method** — over `sale_payments` of filtered sales:
  `COUNT(*)` and `Σ amount` per `payment_method`, additionally
  constrained by `payment_date ∈ [from, to]` when a range is set.
- **By Sales Person** — sale-level counts/revenue/paid/outstanding per
  `sales_person_id` (Unassigned bucket).

### DataTable columns

Every table below is a shared `DataTable` — searchable, exportable
(server CSV where paginated), footer totals = client-side column sums
of the rows in scope.

**By Product** — per `product_id`, sorted by net revenue desc:

| Column | Source / formula |
|---|---|
| Product | `products.name` + category name subline (`Uncategorized` fallback) |
| SKU | `products.sku` |
| Qty Sold | `Σquantity − Σreturn quantity` |
| Avg Price | `gross_sales ÷ total_qty` (4 dp) |
| Gross Sales | `Σ(qty × unit_price) − returns` |
| Discounts | `Σdiscount_amount − returns` (red, `—` when 0) |
| Net Revenue | `Σnet_base − returns` |
| COGS | `Σ(qty × unit_cost) − returns` |
| Gross Profit | `net_revenue − cogs` (green/red) |
| Margin % | `gross_profit ÷ net_revenue × 100` |

**By Category / By Brand** — same aggregates regrouped, plus
`Products` = `COUNT(DISTINCT product_id)` and the group label column
first (Uncategorized / No Brand buckets).

**By Customer** — per `customer_id` (Walk-in bucket): Customer · Code
· **Sales** `COUNT(*)` · **Total Revenue** `Σ grand_total −
Σ return_total` (return-adjusted) · **Total Paid** `Σ amount_paid` ·
**Outstanding** `Σ balance_due` (not return-adjusted).

**By Branch** — per `sales.branch_id` (Unassigned bucket): Branch ·
Code · Sales `COUNT` · Total Revenue `Σ grand_total` · **Net Revenue /
COGS / Gross Profit / Margin %** — item-level, net of returns ·
Outstanding `Σ balance_due`.

**By Payment Method** — over `sale_payments` of the filtered sales
(payment_date also bounded by the range): Method label (underscores →
title case) · **Transactions** `COUNT(*)` · **Total Collected**
`Σ amount`.

**By Sales Person** — per `sales_person_id` (Unassigned bucket): Sales
Person · Sales `COUNT` · Total Revenue `Σ grand_total` · Total Paid
`Σ amount_paid` · Outstanding `Σ balance_due`.

**Details** (`api/sales-reports/details`, 25/page, sort `sale_date`
desc, export `sale-report-details`):

| Column | Source / notes |
|---|---|
| Invoice No | `sales.invoice_no` — click opens `SaleViewModal` |
| Date | `sale_date` |
| Customer | `sale.customer.name` → "Walk-in Customer" |
| Sales Person | `sale.salesPerson.name` → `—` |
| Branch | `sale.branch.name` → `—` |
| Status | `status` badge (COMPLETED green / DRAFT amber / CANCELLED red) |
| Payment | `payment_status` badge |
| Grand Total | `grand_total` (shared `grandTotalColumn`) |
| Paid | `amount_paid` |
| Balance | `balance_due` |

### Rules & edge cases

- **Only COMPLETED sales** populate anything unless you pick Draft or
  Cancelled in the Status filter — the report can show drafts/cancels
  on demand.
- Returns reduce item-level revenue/COGS only when the **original sale
  is in the filtered set** — a return whose sale predates the range
  does not reduce the range's numbers.
- COGS uses **transaction-time `unit_cost` (WAC)**, so historical
  profitability stays correct after later cost changes.
- Breakdown tabs fetch lazily and cache per filter set — switching
  tabs does not re-run the summary.

---

## Purchases Report — `pos_reports.purchases`

> Procurement spend & cost analytics — **received-value based**: every
> money figure counts only what has actually been received, prorated
> for partial receipts.

**Frontend:** `reports/pages/PurchasesReportPage.jsx` ("Purchase
Analytics" — spend, cost, fulfilment)
**Backend:** `POSbot/PurchaseReportController.php` +
`PurchaseOrder::receivedMetrics*`

### The core rule — received basis

The base filter is **`whereHas items where received_qty > 0`** — a PO
with nothing received contributes nothing anywhere. Within it, every
line-level money aggregate is multiplied by a **received ratio**:

```
ratio(line) = 1                        if received_qty >= ordered_qty
            = received_qty/ordered_qty otherwise

received_grand_total(PO) = Σ line.line_total × ratio(line)
received_balance_due(PO) = max(0, received_grand_total − PO.total_paid)
```

`paymentStatusFor(payable, paid)` → `UNPAID` when paid ≤ 0 · `PAID`
when payable ≤ 0 **or** paid ≥ payable · else `PARTIALLY_PAID`. This
derived status (not the raw column) is what the Payment Status filter
and all payment-status aggregates use.

### Filters → params

`date_from`/`date_to` on `order_date` · `status`
(PENDING/ORDERED/PARTIALLY_RECEIVED/FULLY_RECEIVED/CANCELLED — **no
default**, all statuses included unless filtered) · `payment_status`
(resolved through the derived metric) · `supplier_id` · `buyer_id`
(`created_by`) · `branch_id` · optional `payment_method` (POs having
such a payment) · `group_by`.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Total Spent** | `Σ received_grand_total` over filtered POs |
| **Total Discounts** | `Σ (discount_total + invoice_discount_amount)` — PO-level, not prorated |
| **Net Cost** | `Σ items.net_cost × ratio` |
| **Tax + Shipping** | `Σ (tax_total + order_tax_amount) + Σ shipping_charges` |
| **Outstanding Payables** | `Σ received_balance_due` |
| **Total POs** | count of filtered POs (received items only) |
| **Total Paid** | `Σ purchase_orders.total_paid` |
| **Avg PO Value** | `Total Spent ÷ Total POs` |
| **Fulfilment Rate** | `Σ items.received_qty ÷ Σ items.ordered_qty × 100` |

Item aggregates (`gross_cost = Σ ordered_qty×unit_cost×ratio`,
`line_discounts`, `total_line_total`) are also returned, all prorated.

### Charts

- **Trend** (4 series, zero-filled periods, default = current year):
  `Spend = Σ line_total×ratio` · `Paid = Σ total_paid` ·
  `Net Cost = Σ net_cost×ratio` · `Outstanding = Σ received_balance_due`
  — bucketed by `order_date`/`group_by`.
- **POs by Status** + **Payment Status** pies (derived status).
- **Top 5 Suppliers** — `Σ line_total×ratio` per supplier.
- **Top 5 Products** — `Σ ordered_qty` on received lines.

### Breakdowns (5 tabs, lazy)

- **By Product** — `total_ordered_qty`, `total_received_qty`,
  `received_rate = received ÷ ordered × 100`,
  `avg_unit_cost = gross_cost ÷ total_ordered_qty`, `gross_cost =
  Σ(ordered_qty×unit_cost×ratio)`, `discounts`, `net_cost`,
  `line_total` — all on `received_qty > 0` lines, prorated.
- **By Supplier / Branch / Buyer** — `po_count = COUNT(DISTINCT po)`,
  `total_spent = Σ line_total×ratio`, plus `total_paid` and
  `outstanding` summed from the per-PO metrics (Unassigned buckets).
- **By Payment Method** — `COUNT(*)` + `Σ amount` on
  `purchase_payments` of filtered POs, additionally limited by
  `payment_date ∈ range`.

### DataTable columns

**By Product** — per `product_id` (received lines only):

| Column | Source / formula |
|---|---|
| Product | `products.name` + category subline |
| SKU | `products.sku` |
| Ordered | `Σ ordered_qty` |
| Received | `Σ received_qty` |
| Recv. % | `received ÷ ordered × 100` |
| POs | `COUNT(DISTINCT purchase_order_id)` |
| Avg Cost | `gross_cost ÷ Σordered_qty` (4 dp) |
| Discounts | `Σ discount_amount × ratio` (red, `—` when 0) |
| Total Cost | `Σ line_total × ratio` |

**By Supplier** — per `supplier_id` (Unassigned bucket): Supplier ·
Code · **POs** `COUNT(DISTINCT po)` · **Total Spent** `Σ line_total×
ratio` · **Total Paid** `Σ PO.total_paid` · **Outstanding**
`Σ received_balance_due`.

**By Branch** — same shape per `purchase_orders.branch_id`
(Unassigned bucket): Branch · Code · POs · Total Spent · Total Paid ·
Outstanding.

**By Buyer** — same shape per `purchase_orders.created_by`: Buyer ·
POs · Total Spent · Total Paid · Outstanding.

**By Payment Method** — per `purchase_payments.payment_method`:
Method · Transactions `COUNT(*)` · Total Paid `Σ amount`.

**Details** (`api/purchase-reports/details`, 25/page, sort
`order_date` desc, export `purchase-report-details`):

| Column | Source / notes |
|---|---|
| PO Number | `purchase_orders.po_number` — click opens `PurchaseOrderViewModal` |
| Order Date | `order_date` |
| Supplier | `po.supplier.name` → `—` |
| Branch | `po.branch.name` → Unassigned |
| Buyer | `po.creator.name` (`created_by`) |
| Status | `status` badge (PENDING amber / ORDERED blue / partial indigo / received green / cancelled red) |
| Payment | derived `paymentStatusFor` badge |
| Total | **`received_grand_total` — the prorated received value, not the ordered `grand_total`** |
| Paid | `total_paid` |
| Balance | `received_balance_due` |

---

## Sale Payment Report — `pos_reports.sale_payment`

> Cash-in analytics: what was collected (payment-level) vs what is
> still owed (invoice-level), with receivables aging.

**Frontend:** `reports/pages/SalePaymentReportPage.jsx` ("Sale Payment
Analytics")
**Backend:** `POSbot/SalePaymentReportController.php`

### Two populations — and the date-range nuance

The report mixes **two bases**, and the date range applies
**differently** to each:

- **Payment-level** (collection KPIs, trend, method, breakdowns,
  details): filtered by `payment_date`, `payment_method`,
  `collected_by`, `sale_payments.branch_id`; `customer_id` /
  `sales_person_id` join through `sales`.
- **Invoice-level** (outstanding/aging/invoice counts): **COMPLETED
  sales only, `balance_due > 0`** — and the **date range does NOT
  apply**; only branch/customer/sales-person narrow it. Aging always
  reflects today.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Total Collected** | `Σ sale_payments.amount` (filtered payments) |
| **Total Outstanding** | `Σ sales.balance_due` over COMPLETED sales (branch/customer/sales-person filters) |
| **Total Invoiced** | `Σ sales.grand_total` over the same set |
| **Avg Payment** | `AVG(sale_payments.amount)` |
| **This Month** | `Σ amount` where `payment_date` ∈ current calendar month (still under the other filters) |
| **Total Payments** | `COUNT(*)` of filtered payments |
| **Fully / Partially / Unpaid** | `COUNT` of those sales by `payment_status` |

### Charts

- **Payment Collection Trend** — `Σ amount` per `group_by` period on
  `payment_date` (zero-filled; default = current year).
- **Payment Methods** pie — `Σ amount` per method.
- **Receivables Aging** — `Σ balance_due` bucketed by
  `days = today − sale_date`: `0-30 / 31-60 / 61-90 / 90+`.
- **Top 5 Customers by Outstanding** — `Σ balance_due` per customer
  (NULL → Walk-in).

### Breakdowns (4 tabs)

- **By Customer** — `COUNT(*)` payments, `Σ amount`,
  `MAX(payment_date)` per `sales.customer_id` (Walk-in bucket).
- **By Payment Method** — `COUNT(*)`, `Σ amount`,
  `percentage = method total ÷ overall total × 100`.
- **By Sales Person** — payments grouped by `sales.sales_person_id`.
- **By Branch** — grouped by `sale_payments.branch_id`.

### DataTable columns

**By Customer** — per `sales.customer_id` (Walk-in bucket):

| Column | Source / formula |
|---|---|
| Customer | `customer.name` + code subline (NULL → "Walk-in Customer") |
| Payments | `COUNT(*)` of `sale_payments` joined to their sales |
| Total Paid | `Σ sale_payments.amount` |
| Last Payment | `MAX(payment_date)` |

**By Payment Method** — per `payment_method`: Method (underscores →
title case) · Transactions `COUNT(*)` · **Total Amount** `Σ amount` ·
**% of Total** `method total ÷ overall total × 100` with a progress
bar.

**By Sales Person** — per `sales.sales_person_id` (Unassigned bucket):
Sales Person · Payments `COUNT(*)` · Total Collected `Σ amount`.

**By Branch** — per `sale_payments.branch_id` (Unassigned bucket):
Branch · Code · Payments `COUNT(*)` · Total Collected `Σ amount`.

**Outstanding Receivables** (`api/sale-payment-reports/outstanding` —
COMPLETED sales with `balance_due > 0`, oldest `sale_date` first,
export `outstanding-receivables`):

| Column | Source / notes |
|---|---|
| Invoice No | `invoice_no` — click opens `SaleViewModal` |
| Sale Date | `sale_date` |
| Customer | `customer.name` → Walk-in |
| Branch | `branch.name` → `—` |
| Grand Total | `grand_total` |
| Paid | `amount_paid` |
| Balance | `balance_due` (red) |
| Days | `today − sale_date` — ≤30 green, ≤60 amber, ≤90 orange, >90 red bold |
| Aging | bucket badge `0-30 / 31-60 / 61-90 / 90+` |

**Payment Transactions** (`api/sale-payment-reports/details`, sort
`payment_date` desc, export `sale-payment-transactions`):

| Column | Source / notes |
|---|---|
| Payment No | `payment_no` |
| Date | `payment_date` |
| Invoice | `sale.invoice_no` |
| Customer | `sale.customer.name` → Walk-in |
| Branch | payment/sale branch name |
| Amount | `sale_payments.amount` |
| Method | `payment_method` badge |
| Reference | `reference_no` → `—` |
| Recorded By | `creator.name` (`created_by`) — who entered the row |
| Collected By | `collector.name` (`collected_by`) — who took the money; distinct from Recorded By |

---

## Purchase Payment Report — `pos_reports.purchase_payment`

> Cash-out mirror of the sale-payment report: supplier payments vs
> outstanding payables, with the **received-value** payable math.

**Frontend:** `reports/pages/PurchasePaymentReportPage.jsx`
("Purchase Payment Analytics")
**Backend:** `POSbot/PurchasePaymentReportController.php`

### Two populations

- **Payment-level** (`purchase_payments`): `payment_date`/`method`
  direct; branch/supplier/buyer join through `purchase_orders`.
- **PO-level** (payables side): `purchaseOrdersQuery` = POs
  **with received items** (`received_qty > 0`), narrowed by
  branch/supplier/buyer — payable math via `receivedMetrics`
  (see Purchases Report above). The date range does not apply to the
  payables side.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Total Paid** | `Σ purchase_payments.amount` (filtered) |
| **Total Outstanding** | `Σ received_balance_due` across filtered POs |
| **Total Ordered** | `Σ received_grand_total` (the payable basis — *received* value, not ordered) |
| **Avg Payment** | `AVG(amount)` |
| **This Month** | `Σ amount` in current calendar month |
| **Total Payments** | `COUNT(*)` |
| **Total POs / Fully / Partially / Unpaid** | counts by derived `paymentStatusFor` |

### Charts

- **Payment Trend** — `Σ amount` per period on `payment_date`.
- **Payment Methods** pie — `Σ amount` per method.
- **Payables Aging** — `Σ received_balance_due` per PO bucketed by
  `days = today − order_date` (`0-30/31-60/61-90/90+`), skipping
  paid-off POs.
- **Top 5 Suppliers by Outstanding** — `Σ received_balance_due` per
  supplier, > 0 only.

### Breakdowns (4 tabs)

- **By Supplier** — `COUNT(*)` payments, `Σ amount`,
  `MAX(payment_date)` per PO supplier.
- **By Payment Method** — `COUNT`, `Σ amount`, `% of total`.
- **By Buyer** — grouped by `purchase_orders.created_by`.
- **By Branch** — grouped by `purchase_orders.branch_id` (left join,
  Unassigned bucket).

### DataTable columns

**By Supplier** — per `purchase_orders.supplier_id` (Unassigned
bucket):

| Column | Source / formula |
|---|---|
| Supplier | `supplier.name` + code subline |
| Payments | `COUNT(*)` of `purchase_payments` joined through POs |
| Total Paid | `Σ purchase_payments.amount` |
| Last Payment | `MAX(payment_date)` |

**By Payment Method** — per `payment_method`: Method · Transactions
`COUNT(*)` · Total Amount `Σ amount` · **% of Total** `method total ÷
overall total × 100` with a progress bar.

**By Buyer** — per `purchase_orders.created_by`: Buyer · Payments
`COUNT(*)` · Total Paid `Σ amount`.

**By Branch** — per `purchase_orders.branch_id` (Unassigned bucket):
Branch · Code · Payments `COUNT(*)` · Total Paid `Σ amount`.

**Outstanding Payables** (`api/purchase-payment-reports/outstanding` —
POs with received items and `received_balance_due > 0`, oldest
`order_date` first, export `outstanding-payables`):

| Column | Source / notes |
|---|---|
| PO Number | `po_number` — click opens `PurchaseOrderViewModal` |
| Order Date | `order_date` |
| Supplier | `supplier.name` → `—` |
| Branch | `branch.name` → Unassigned |
| Total | **`receivedValueFor(PO)` — received-value basis, not the ordered grand total** |
| Paid | `total_paid` |
| Balance | `receivedBalanceDueFor(PO)` (red) |
| Days | `today − order_date` — same green→red colour ladder as receivables |
| Aging | bucket badge `0-30 / 31-60 / 61-90 / 90+` |

**Payment Transactions** (`api/purchase-payment-reports/details`, sort
`payment_date` desc, export `purchase-payment-transactions`):

| Column | Source / notes |
|---|---|
| Payment No | `payment_no` |
| Date | `payment_date` |
| PO Number | `purchaseOrder.po_number` |
| Supplier | `purchaseOrder.supplier.name` |
| GRN | `goodsReceivedNote.grn_number` → `—` — a payment can be tagged to a specific goods-received note |
| Amount | `purchase_payments.amount` |
| Method | `payment_method` badge |
| Reference | `reference_no` → `—` |
| Recorded By | `creator.name` (`created_by`) |

---

## Profit & Loss — `pos_reports.profit_loss`

> The full income statement: Revenue → COGS → Gross Profit → OpEx →
> Net Profit, plus inventory valuation and a branch comparison — all
> computed server-side per period.

**Frontend:** `reports/pages/ProfitLossReportPage.jsx`
**Backend:** `POSbot/ProfitLossReportController.php`
(`api/profit-loss-reports/{summary,charts,expense-breakdown,branch-comparison,stock-valuation}`)

### Filters & scope

`date_from`/`date_to` (inclusive, on each table's own date column:
`sale_date`, `return_date`, `order_date`, `adjustment_date`,
`expense_date`, `pay_date`) + `branch_id` via
`BranchScope::constrain` — the branch picker accepts `all` (union) and
`0` (Head Office). Every section re-runs on the same filters.

### The P&L statement — formulas

Only **`status = COMPLETED`** sales count, item-level:

```
Gross Sales        = Σ sale_items(quantity × unit_price)
Less: Sales Returns = − Σ sales_return_items.net_base      (COMPLETED returns)
Less: Sales Discounts = − Σ sales(discount_total + invoice_discount_amount)
Shipping Income    = + Σ sales.shipping_charges
Net Revenue        = Σ sale_items.net_base  (+ shipping in the subtotal)
```

**COGS** (five lines):

```
COGS (Sold Items)        = Σ sale_items(quantity × unit_cost)   ← transaction-time WAC
+ Purchase Shipping      = Σ po.shipping_charges × min(1, received_grand_total/grand_total)
                            (prorated to what was received)
− Purchase Returns       = − Σ purchase_returns.grand_total
− COGS of Sales Returns  = − Σ sales_return_items(quantity × unit_cost)
+ Inventory Write-offs   = + Σ |adjusted_quantity| × products.cost_price
                            (stock adjustments, direction = 'out')
Total COGS = the net of the five
```

**Profit chain:**

```
Gross Profit  = Net Revenue (incl. shipping) − Total COGS
GP Margin     = Gross Profit ÷ Net Revenue × 100          (0 when revenue = 0)
OpEx          = Σ expenses.amount grouped by category
              + Σ payslips.gross_pay as "Salaries & Wages"
Net Profit    = Gross Profit − OpEx     (renders "Net Loss" when < 0)
NP Margin     = Net Profit ÷ Net Revenue × 100
```

### KPI cards

Net Revenue (+ sale count) · Gross Profit (+ margin) · Operating
Expenses · Net Profit (+ margin, red when negative) — then a second
row of **four stock-valuation cards** (Opening/Closing ×
Purchase-cost/Sales-price).

### P&L Trend chart

Monthly series over the range (default: trailing 12 months in company
timezone): **Net Revenue** = `Σ net_base + shipping − return net_base`
per month · **COGS** = `Σ qty×unit_cost − return COGS` · **Gross
Profit** = revenue − COGS · **Net Profit** = GP − that month's
OpEx (expenses + payroll).

### Expense Breakdown table

`api/profit-loss-reports/expense-breakdown` — one row per
`expense_categories` bucket plus a "Salaries & Wages" payroll row,
sorted by amount desc (export `expense-breakdown`):

| Column | Source / formula |
|---|---|
| Category | `expense_categories.name` → "General Expenses" where the category column doesn't exist; `Payroll Expenses` for the payroll row |
| Type | `expense` badge vs `payroll` badge (purple) |
| Transactions | `COUNT(*)` of expenses rows (or payslips rows) |
| Amount | `Σ expenses.amount` / `Σ payslips.gross_pay` |
| % of Total | `row amount ÷ Σall rows × 100` — client-computed, progress bar |

### Branch Comparison table

`api/profit-loss-reports/branch-comparison` — one row per accessible
branch, **ignoring the branch filter** (the comparison IS the point).
Note: the comparison uses `net_base` only — no shipping, discount, or
write-off adjustments:

| Column | Source / formula |
|---|---|
| Branch | `branches.name` + code subline |
| Net Revenue | `Σ net_base − Σ return net_base` for that branch's sales |
| COGS | `Σ(qty × unit_cost) − return COGS` |
| Gross Profit | revenue − COGS (green/red) |
| Operating Expenses | `Σ expenses.amount + Σ payslips.gross_pay` for the branch |
| Net Profit | GP − OpEx (green/red) |
| Margin | `net_profit ÷ net_revenue × 100` |

### Stock Valuation Detail

`api/profit-loss-reports/stock-valuation` — paginated per-product rows
(searchable, sortable, export `stock-valuation`):

| Column | Source / formula |
|---|---|
| Product | `products.name` + SKU subline |
| Opening Qty | `current_qty − Σ quantity_delta since date_from` (no `date_from` → `opening_stock_items` baseline) |
| Closing Qty | `current_qty − Σ quantity_delta after date_to` (no `date_to` → `current_qty`) |
| Cost Price | current `products.cost_price` |
| Selling Price | current `products.selling_price` |
| Opening (Purchase) | `opening_qty × cost_price` |
| Opening (Sales) | `opening_qty × selling_price` |
| Closing (Purchase) | `closing_qty × cost_price` |
| Closing (Sales) | `closing_qty × selling_price` |

The quantity reconstruction, in one block:

```
opening_qty = current_qty − Σ quantity_delta of movements since date_from
              (no date_from → opening_stock_items baseline)
closing_qty = current_qty − Σ quantity_delta after date_to
              (no date_to → current)
opening_value_purchase = opening_qty × cost_price   ← current master price
opening_value_sales    = opening_qty × selling_price
closing_*              = same on closing_qty
```

Valuation uses **current** `cost_price`/`selling_price`, not historical
WAC — a retrospective approximation, documented as such.

---

## Tax Report — `pos_reports.tax`

> Tax liability statement: output tax collected on sales (net of
> returns) vs input tax paid on received purchases → **Net Payable**.

**Frontend:** `reports/pages/TaxReportPage.jsx`
**Backend:** `POSbot/TaxReportController.php` — single endpoint
`GET api/tax-reports`

### Filters

`date_from`/`date_to` (validated dates, `date_to ≥ date_from`) +
`branch_id` — where `branch_id = 0` means **Head Office** (NULL branch)
and requires `BranchScope::assertCanViewCompanyLevel`; otherwise
`assertCanAccess`. No other filters — it's a narrow statement.

### The three populations

```
Output side   = sales        status = COMPLETED,           on sale_date
Return offset = sales_returns status = COMPLETED,          on return_date
Input side    = purchase_orders status ∈ {PARTIALLY_RECEIVED,
                                          FULLY_RECEIVED}, on order_date
```

Only received POs generate input tax — a pending/ordered PO has no
claimable credit.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Output Tax (Sales)** | `Σ sales.tax_total + Σ sales.order_tax_amount` (+ completed-sales count) |
| **Returned Tax** | `Σ sales_returns.tax_total` on COMPLETED returns |
| **Input Tax (Purchases)** | `Σ po.tax_total + Σ po.order_tax_amount` (+ received-PO count) |
| **Net Payable** | `output_tax − input_tax`, where `output_tax = item + order − returned` (green when negative = credit position) |

### Tax by Rate table

One row per `tax_rate_id` (key 0 = NULL → "Untracked / legacy tax"):

```
output_tax(rate) = Σ sale_items.tax_amount        on filtered sales
                 + Σ sales.order_tax_amount        grouped by order_tax_rate_id
                 − Σ sales_return_items.tax_amount on filtered returns
input_tax(rate)  = Σ purchase_order_items.tax_amount
                 + Σ po.order_tax_amount           grouped by order_tax_rate_id
net(rate)        = output − input
```

Rate names resolve from `tax_rates` via `effectiveRate()` (so a
**tax group** shows its summed component rate); rows sort by
`|output| + |input|` desc. Footer totals mirror the summary. Export
`tax-by-rate`. Negative output on a rate = returns exceeded sales for
that rate in the period.

**Rendered columns:**

| Column | Source / formula |
|---|---|
| Tax Rate | `tax_rates.name` + `rate %` subline — key `0` renders "Untracked / legacy tax" |
| Output Tax (Sales) | `Σ sale_items.tax_amount + Σ order_tax_amount − Σ return_items.tax_amount` per rate |
| Input Tax (Purchases) | `Σ po_items.tax_amount + Σ po_order_tax_amount` per rate |
| Net Payable | `output_tax − input_tax` per rate (green/red) |

### Caveats worth knowing

- Amounts are the **stored** `tax_amount`/`order_tax_amount` columns —
  recorded at transaction time, not recomputed from rates.
- No payment-status consideration: an unpaid sale's output tax still
  counts (accrual basis).
- No pagination/charts — one KPI row + one table.

---

## Errors — Financial Reports

Read-only report pages — the error surface is permission and load
failures.

| Error | Cause |
|---|---|
| Generic `CheckPermission` 403 | `pos_reports.view` (and the per-report codes `pos_reports.sales` / `.purchases` / `.payments` / `.profit_loss` / `.tax`) — every endpoint fails closed |
| `BranchScope` 403 | `?branch_id=` outside the actor's accessible set |
| Silent empty charts/tables | a failed fetch renders empty series — no error toast; an empty result set looks identical |
| Export 403 | CSV endpoints carry the same report permission |

### Non-error behaviors

- All aggregates respect company + branch scope and the default
  currency/precision — a restricted user's totals silently cover only
  their branches.
- `?date_from`/`date_to` filter by the documented column per report —
  an out-of-range period returns zeroed KPIs, not an error.

## Related pages

[Sales](sales.md) (status + payment semantics) ·
[View Sale](view-sale.md) (modal opened from Details) ·
[Sales Returns](sales-returns.md) (the subtracted side) ·
[POS Dashboard](pos-dashboard.md) (its KPIs reuse this data).
