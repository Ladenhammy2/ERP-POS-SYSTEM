# Stock Reports

> **POS Reports Implementation — Stock analytics.** Four reports
> under the `pos.reports` tab shell: Stock Report, Dead Stock,
> Batch & Expiry, and Adjustment Report.
>
> Conventions (same as the other report docs): all queries are
> company-scoped via `BelongsToCompany`; `branch_id` filters go
> through `BranchScope::assertCanAccess` (403 on foreign branches);
> breakdown endpoints fetch lazily (only the active tab hits the
> server); paginated tables run at 25/page through `useServerTable`
> and export via the shared `ExportsTable` CSV path; money uses the
> company default currency/precision, dates the default format.

| Report | Tab label | Permission | Endpoint prefix |
|---|---|---|---|
| Stock Report | Stock Report | `pos_reports.stock` | `api/stock-reports/*` |
| Dead Stock | Dead Stock | `pos_reports.dead_stock` | `api/dead-stock-reports/*` |
| Batch & Expiry | Batch & Expiry | `pos_reports.batch_expiry` | `api/batch-expiry-reports/*` |
| Adjustment Report | Adjustment Report | `pos_reports.adjustment` | `api/adjustment-reports/*` |

**Shared stock-status classifier** (used by the Stock Report's status
column, counts, pies, and the Stock Status filter):

```
OUT_OF_STOCK : on_hand <= 0
LOW_STOCK    : reorder_level > 0  and  on_hand <= reorder_level
OVERSTOCK    : reorder_level > 0  and  on_hand >  reorder_level × 2
IN_STOCK     : otherwise
```

**Shared valuation formulas** (current master prices — not WAC):

```
stock_value_cost      = on_hand × products.cost_price
stock_value_retail    = on_hand × products.selling_price
stock_value_wholesale = on_hand × products.wholesale_price
potential_profit_retail    = on_hand × (selling_price − cost_price)
potential_profit_wholesale = on_hand × (wholesale_price − cost_price)
```

---

## Purpose & Scope

**Purpose.** The inventory-state POS reports — four reports answering
"what do we hold, what isn't moving, what is expiring, and what was
adjusted?".

**In scope**

- Stock Report — on-hand quantities/valuation per product and location
- Dead Stock Report — items with no movement inside the dead-stock window
- Batch & Expiry Report — batches and their expiry exposure
- Adjustment Report — posted stock corrections
- Per report: filters → params, endpoints, KPI formulas, charts, every
  breakdown tab + DataTable column, plus the shared edge cases

**Out of scope**

- The raw movement ledger — [stock-movement.md](stock-movement.md)
- Making an adjustment — [stock-adjustments.md](stock-adjustments.md)
- Product sales/purchase analysis — [reports-products.md](reports-products.md)

## Stock Report — `pos_reports.stock`

> Comprehensive inventory report — stock levels, valuation,
> movements, transfers, and low-stock alerts across all branches.

**Frontend:** `reports/pages/StockReportPage.jsx` ("Stock Report")
**Backend:** `POSbot/StockReportController.php`

### Filters → request params

`DateRangePicker` (`date_from`/`date_to` — applies to **movements**
`created_at` and **transfers** `dispatch_date` only; stock levels are
always "as of now") · Group By (daily/weekly/monthly/yearly, default
`monthly`, for the movement trend) · `FilterDropdown` persisted under
`report-filters:stock`: Branch (`BRANCH_FILTER`) · Category · Brand ·
Product (`PRODUCT_FILTER`) · Stock Status (in_stock / low_stock /
out_of_stock / overstock — a `HAVING` on the classifier rules) ·
Movement Type (the 8 types below) · Transfer Status (DRAFT /
IN_TRANSIT / COMPLETED / PARTIALLY_RECEIVED).

### Endpoints

| Endpoint | Serves |
|---|---|
| `GET api/stock-reports/summary` | the 10 KPI cards |
| `GET api/stock-reports/charts` | all 9 charts |
| `GET api/stock-reports/stock-levels` | Stock Levels tab (paginated, export `stock-report-levels`) |
| `GET api/stock-reports/by-branch` · `by-category` · `by-brand` | lazy breakdown tabs |
| `GET api/stock-reports/movements` | Movements tab (export `stock-report-movements`) |
| `GET api/stock-reports/transfers` | Transfers tab (export `stock-report-transfers`) |
| `GET api/stock-reports/low-stock` | Low Stock Alerts table (export `stock-report-low-stock-alerts`) |
| `GET api/stock-reports/valuation-detail` | Valuation Detail table, per product per branch (export `stock-report-valuation-detail`) |

### KPI cards — formulas

All over `master_product_stocks` joined to non-deleted `products`
(+ branch/product/category/brand filters):

| Card | Formula |
|---|---|
| **Total Stock Qty** | `Σ quantity` |
| **Stock Value (Cost)** | `Σ quantity × cost_price` |
| **Stock Value (Retail)** | `Σ quantity × selling_price` |
| **Stock Value (Wholesale)** | `Σ quantity × wholesale_price` |
| **Profit (Retail)** | `stock_value_retail − stock_value_cost` |
| **Profit (Wholesale)** | `stock_value_wholesale − stock_value_cost` |
| **Low Stock Items** | count of products classified `LOW_STOCK` (per-product `Σ quantity`, `MAX reorder_level`) |
| **Out of Stock** | count classified `OUT_OF_STOCK` |
| **Total Movements** | `COUNT(*)` of filtered `stock_movements` |
| **Transfers In Transit** | `COUNT(*)` of `stock_transfers` with `status = IN_TRANSIT` |

Also returned: `total_products` (DISTINCT), `total_reserved`,
`total_available`, `overstock_count`, `total_inflow`/`total_outflow`
(`Σ quantity_delta` split by sign), `net_movement`,
`total_transfers`, `total_transfer_qty`.

### Charts (`api/stock-reports/charts`)

- **Stock Movement Trend (Inflow vs Outflow)** — 2 zero-filled series
  per `group_by` period (default range = current year):
  `Inflow = Σ quantity_delta where > 0` · `Outflow = Σ |delta| where < 0`.
- **Stock Status Distribution** pie — product counts per class.
- **Stock Value by Category — Retail** and **— Wholesale** pies —
  `Σ(qty × selling_price)` / `Σ(qty × wholesale_price)` per category
  (Uncategorized bucket).
- **Stock Value by Brand — Retail** and **— Wholesale** pies — same
  per brand (No Brand bucket).
- **Top 10 by Stock Value (Retail / Wholesale)** bars — per product.
  (`top_by_stock_value` at cost is computed too but not rendered.)
- **Top 10 by Quantity** bar — `Σ quantity` per product.
- **Movement Type Distribution** pie — `COUNT(*)` per
  `movement_type`.

### DataTable columns — 6 breakdown tabs + 2 standalone tables

**Stock Levels** (`stock-levels`, default sort `product_name` asc;
one row per product aggregated across the filtered branches; search
on product/SKU/category/brand):

| Column | Source / formula |
|---|---|
| Product | `products.name` + "category · brand" subline |
| SKU | `products.sku` |
| On Hand | `Σ quantity` |
| Reserved | `Σ reserved_quantity` |
| Available | `Σ available_quantity` |
| Reorder Level | `products.reorder_level` |
| Status | `StockStatusBadge` from the 4-class rule |
| Cost Price | `products.cost_price` |
| Retail Price | `products.selling_price` |
| Wholesale Price | `products.wholesale_price` |
| Value (Cost) | `on_hand × cost_price` |
| Value (Retail) | `on_hand × selling_price` |
| Value (Wholesale) | `on_hand × wholesale_price` |
| Profit (Retail) | `on_hand × (selling − cost)` (green) |
| Profit (Wholesale) | `on_hand × (wholesale − cost)` (teal) |
| Batches | `COUNT(product_batches)` for the product — subquery, not branch-bound |

(The row payload also carries `unit`, `reorder_quantity`,
`track_stock` — not rendered as columns.)

**By Branch** (`by-branch`, sorted by cost value desc; NULL
`branch_id` → "Head Office" / code "HO"):

| Column | Source / formula |
|---|---|
| Branch | `branches.name` → Head Office |
| Code | `branches.code` → HO |
| Products | `COUNT(DISTINCT product_id)` |
| Total Qty | `Σ quantity` |
| Value (Cost / Retail / Wholesale) | `Σ(qty × price)` |
| Low Stock | per-branch count of LOW_STOCK products (amber when > 0) |
| Out of Stock | per-branch count of OUT_OF_STOCK products (red when > 0) |

**By Category** (`by-category`, sorted by cost value desc;
Uncategorized bucket): Category · Products · Total Qty · Value
(Cost/Retail/Wholesale) · **Profit (Retail)** `retail − cost` ·
**Profit (Wholesale)** `wholesale − cost` · **Low Stock** — counts
products in LOW_STOCK **or OUT_OF_STOCK** (amber; note this column
includes out-of-stock, unlike By Branch which shows both separately).

**By Brand** (`by-brand`) — identical shape with Brand as the group
(No Brand bucket).

**Movements** (`movements`, default sort `date`; search across
reference/party/user/type/product/SKU/batch/branch):

| Column | Source / notes |
|---|---|
| Date | `stock_movements.created_at` |
| Type | `MovementTypeBadge` — POS Sale · Purchase Receipt · Customer Return · Supplier Return · Adjustment (+) · Adjustment (−) · Transfer In · Transfer Out · Opening Stock |
| Product | name + SKU subline |
| Reference | `reference_no` → `—` |
| Party | `party_name` → `—` |
| Batch | `product_batches.batch_number` → `—` |
| Qty Delta | `quantity_delta` — signed, green +/red − |
| New Qty | `new_qty` |
| Unit Cost | `unit_cost` → `—` |
| Branch | `branches.name` → `—` |
| User | `user_name` → `—` |

(Payload also includes `reference_type`, `original_qty`, `notes`.)

**Transfers** (`transfers`, default sort `dispatch_date`; search on
transfer #/status/carrier/branches/creator; a branch filter matches
**either** source or destination):

| Column | Source / notes |
|---|---|
| Transfer # | `transfer_number` |
| Dispatch Date | `dispatch_date` → `—` |
| Received Date | `received_date` → `—` |
| Status | `TransferStatusBadge` — Draft slate / In Transit amber / Completed green / Partially Received blue |
| From | source branch name → Head Office |
| To | destination branch name → Head Office |
| Items | `total_items` |
| Total Qty | `total_quantity` |
| Total Value | `total_value` — valued at batch unit cost (see Stock Transfers doc) |
| Carrier | `carrier_name` → `—` |
| Created By | `creator.name` → `—` |

**Low Stock Alerts** (`low-stock`, standalone table below the tabs —
products where `Σ quantity <= MAX(reorder_level)`):

| Column | Source / formula |
|---|---|
| Product | name + SKU subline |
| Category | `—` fallback |
| On Hand | `Σ quantity` — **red when ≤ 0** |
| Reorder Level | `products.reorder_level` |
| Status | `StockStatusBadge` |
| Shortfall | `reorder_quantity` when `on_hand ≤ 0`, else `max(0, reorder_level − on_hand)` (red) |
| Suggested Order | `max(reorder_quantity, shortfall)` (indigo) |
| Last Purchase Cost | `unit_cost` of the product's most recent `purchase_order_items` row → `—` |
| Supplier | `products.supplier.name` → `—` |
| Value (Cost / Retail / Wholesale) | `on_hand × price` |

**Stock Valuation Detail** (`valuation-detail`, per product **per
branch** — the same valuation columns as Stock Levels but un-grouped
by branch): Product (+SKU) · Category · Brand · Branch (Head Office
fallback) · On Hand · Cost/Retail/Wholesale Price · Value
(Cost/Retail/Wholesale) · Profit (Retail/Wholesale).

### Rules & edge cases

- Stock levels/valuation are **live** (`master_product_stocks`) — the
  date range only affects movements and transfers.
- All valuation uses **current master prices**, so the report answers
  "what is stock worth *now*" — not WAC.
- `reserved`/`available` come straight from the stock columns
  (`reserved_quantity`, `available_quantity`).
- `batch_count` counts **all** batches for the product, not just the
  filtered branch.

---

## Dead Stock Report — `pos_reports.dead_stock`

> Products sitting in stock with no sales for the selected period —
> capital tied up in items that are not moving.

**Frontend:** `reports/pages/DeadStockReportPage.jsx` ("Dead Stock
Report")
**Backend:** `POSbot/DeadStockReportController.php`

### The dead-stock rule

Three params drive everything (`buildParams` always sends them):

```
as_of               = date input, default today
dead_after (days)   = 30 / 60 / 90 / 180 / 365, default 90
cutoff              = as_of − dead_after days
include_never_sold  = '1'/'0' toggle, default '1' (Yes)
```

A product counts as dead when **`Σ on_hand > 0`** and either:

- **it has sold** → `days_idle = as_of − MAX(sale_date)` over
  COMPLETED sales (on `sale_date ≤ as_of`), and `days_idle ≥ dead_after`; or
- **it has never sold** → included only when `include_never_sold` is
  on, **and** the product has existed the whole window
  (`products.created_at ≤ cutoff`). `days_idle` is measured from
  `created_at` (or `= dead_after` when the timestamp is missing).

**Aging classes:** `NEVER_SOLD` · `CRITICAL` (`days_idle ≥ 180`) ·
`DEAD` (otherwise). All rows are computed in PHP per product
(`deadRows()`), then searched/sorted/paginated in memory — there is
no SQL-level status filter.

### Filters

As-of date input · `FilterDropdown` under `report-filters:dead-stock`:
Branch · Category · Brand · Product · **Dead After** (the day
threshold) · **Include Never Sold** (Yes/No).

### Endpoints

`summary` · `charts` · `items` (25/page PHP-side pagination, export
`dead-stock-items`) · `by-category` · `by-brand` · `by-branch`
(lazy breakdowns).

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Dead Items** | `COUNT(dead rows)` |
| **Qty Stuck** | `Σ on_hand` of dead rows |
| **Capital Tied Up** | `Σ stock_value_cost` = `Σ(on_hand × cost_price)` |
| **Retail Value** | `Σ(on_hand × selling_price)` |
| **% of Inventory** | `dead_value_cost ÷ total_inventory_value_cost × 100` — total = `Σ(qty × cost_price)` of **all** stocked products |
| **Never Sold** | count where `aging_class = NEVER_SOLD` |

Also returned: `total_inventory_value_cost`, `critical_count`,
`avg_days_idle` (average over sold-but-dead rows only, NULL when
none — not rendered as a card).

### Charts

- **Inventory Aging Distribution (Value at Cost)** pie — **all**
  stocked products (not just dead ones) bucketed by days since last
  sale: `0-30 / 31-60 / 61-90 / 91-180 / 180+ / Never Sold`, valued at
  `on_hand × cost_price`. Zero-value buckets hidden.
- **Dead Stock Value by Category** / **by Brand** pies — `Σ
  stock_value_cost` of dead rows per group.
- **Top 10 Dead Stock by Value (Cost)** bar — top dead rows by
  `stock_value_cost`.

### DataTable columns

**Dead Stock Items** (`items`, default sort `stock_value_cost` desc):

| Column | Source / formula |
|---|---|
| Product | name + SKU subline |
| Category | → "Uncategorized" |
| Brand | → "No Brand" |
| On Hand | `Σ quantity` |
| Value (Cost) | `on_hand × cost_price` |
| Value (Retail) | `on_hand × selling_price` |
| Last Sale | `MAX(sale_date)` over COMPLETED sales → **"Never"** |
| Days Idle | `as_of − last_sale_date` (or product age when never sold) — amber, red at ≥180d |
| Sold (12 mo) | `Σ quantity` where `sale_date ≥ as_of − 1 year` (0 when never sold) |
| Last Purchase | `MAX(order_date)` across all POs → `—` |
| Status | `AgingBadge` — NEVER_SOLD slate / CRITICAL red "(180d+)" / DEAD amber |

**By Category / By Brand** (`by-category` / `by-brand`) — dead rows
regrouped: **Name** (group label) · **Dead Items** `COUNT` · **Qty
Stuck** `Σ on_hand` · **Value (Cost)** · **Value (Retail)** ·
**Never Sold** `COUNT` (amber when > 0) · **Oldest Idle**
`MAX(days_idle)` in days (red).

**By Branch** (`by-branch`) — same rollup columns with Branch as the
group. **Important nuance:** this endpoint evaluates dead-ness **per
product per branch** (last sale grouped by `sales.branch_id`) — a
product selling at one branch can still be dead at another. NULL
`branch_id` → "Head Office".

### Rules & edge cases

- Only COMPLETED sales reset the clock; drafts/cancels don't count.
- The `items` table is computed in PHP (no SQL sort) — fine for
  typical catalogs.
- A brand-new product (`created_at > cutoff`) is **not** dead even
  though it has never sold — it hasn't existed long enough.
- Purchase side uses `MAX(order_date)` regardless of receipt status.

---

## Batch & Expiry Report — `pos_reports.batch_expiry`

> Track batch inventory, monitor expiry timelines, and identify
> at-risk stock before it expires.

**Frontend:** `reports/pages/BatchExpiryReportPage.jsx` ("Batch &
Expiry Management")
**Backend:** `POSbot/BatchExpiryReportController.php`

> All day-buckets are evaluated in the **company timezone**
> (`BatchExpiryPolicy::today()`), matching the POS expiry guard and the
> dashboard expiry widget — "today" means the company's calendar day,
> not the server's.

### Filters

`DateRangePicker` — **applied to `expiry_date`**, not transaction
dates (it answers "batches expiring within this range") ·
`FilterDropdown` under `report-filters:batch-expiry`: Branch ·
Product · **Batch Status** (ACTIVE / EXPIRED / DEPLETED) · **Expiry
Status**:

```
expired       : expiry_date <  today
expiring_soon : today ≤ expiry_date ≤ today + 30d
expiring_mid  : today + 30d < expiry_date ≤ today + 90d
safe          : expiry_date >  today + 90d
no_expiry     : expiry_date IS NULL
```

### Endpoints

`summary` · `charts` · `by-product` · `by-branch` (lazy) · `details`
(25/page, sort `expiry_date` asc default, export `batch-details`).

### KPI cards — formulas

All over `product_batches` with the shared filters:

| Card | Formula |
|---|---|
| **Total Batches** | `COUNT(*)` |
| **Active Batches** | `COUNT(*)` where `status = ACTIVE` |
| **Expired Batches** | `COUNT(*)` where `expiry_date < today` |
| **Expiring Soon (≤30d)** | `COUNT(*)` where `expiry_date ∈ [today, today+30d]` |
| **No Expiry Date** | `COUNT(*)` where `expiry_date IS NULL` |
| **Total Stock Value** | `Σ(current_quantity × unit_cost)` |
| **Expired Stock Value** | `Σ(current_quantity × unit_cost)` on expired batches |
| **Expiring Soon Value** | same on the ≤30d window |
| **Total Current Qty** | `Σ current_quantity` |

Also returned: `expired_quantity`, `expiring_soon_quantity`.

### Charts

- **Expiry Status Distribution** pie — `COUNT(*)` per the 5 expiry
  buckets above.
- **Stock Value by Expiry Status** pie — `Σ(current_quantity ×
  unit_cost)` per bucket.
- **Monthly Expiry Forecast (Qty)** bar — next **12 calendar months**
  from now (fixed window, ignores the date filter): `Σ
  current_quantity` per month (payload also carries `batch_count` and
  `stock_value` per month).
- **Top 5 Expiring Soon (Qty)** and **Top 5 Expired (Qty)** bars —
  `Σ current_quantity` per product in each window.

### DataTable columns

**Batches by Product** (`by-product`, sorted by stock value desc):

| Column | Source / formula |
|---|---|
| Product | `products.name` + category subline |
| SKU | `products.sku` |
| Batches | `COUNT(*)` |
| Current Qty | `Σ current_quantity` |
| Stock Value | `Σ(current_quantity × unit_cost)` |
| Nearest Expiry | `MIN(expiry_date)` **over batches with `current_quantity > 0` and an expiry date** → `—` |
| Expired Qty | `Σ current_quantity` where `expiry_date < today` (red when > 0) |
| Expiring Soon | `Σ current_quantity` in the ≤30d window (amber when > 0) |

**Batches by Branch** (`by-branch`): Branch (Unassigned bucket) ·
Code · Batches · Current Qty · Stock Value · Expired Qty · Expiring
Soon.

**Batch Details** (`details`, 25/page; search across batch #/product/
SKU/category/branch/status; export `batch-details`):

| Column | Source / formula |
|---|---|
| Batch No | `batch_number` |
| Product | `product.name` + SKU subline |
| Branch | `branch.name` → `—` |
| Mfg Date | `mfg_date` → `—` |
| Expiry Date | `expiry_date` → `—` |
| Days Left | `expiry_date − today` — negative renders "Nd ago" red bold; ≤30 amber; ≤90 blue; else green |
| Expiry Status | badge from the same day-buckets: Expired / Expiring Soon / Expiring Mid / Safe / No Expiry |
| Initial Qty | `initial_quantity` |
| Current Qty | `current_quantity` |
| Consumed % | `(initial − current) ÷ initial × 100` — progress bar (indigo <75%, amber ≥75%, slate at 100%) |
| Unit Cost | `unit_cost` — the batch's own receiving cost |
| Stock Value | `current_quantity × unit_cost` |
| Status | `status` badge — ACTIVE green / EXPIRED red / DEPLETED slate |

**Row tinting:** batches expired with `current_quantity > 0` get a
red row; expiring-soon with stock gets an amber row — the write-off
shortlist at a glance.

### Rules & edge cases

- Batch `status` is **derived**, not stored: `current_quantity ≤ 0` →
  DEPLETED, `expiry_date < today` → EXPIRED, otherwise ACTIVE. The expiry
  status filter buckets by days-left independently, so the two filters
  can legitimately disagree (an ACTIVE badge on an expiring-tomorrow
  batch is correct — it's still sellable today).
- `unit_cost` is the batch's own cost (what it was received at), so
  Stock Value is **batch cost-basis**, unlike the product-level
  reports which use current master prices.
- Only batches with `expiry_date` set enter the monthly forecast;
  `expiry_date NULL` rows are confined to the "No Expiry" bucket.
- Depleted batches still appear (filter them out with Batch Status).

---

## Adjustment Report — `pos_reports.adjustment`

> Track manual stock adjustments — quantity increases and decreases,
> reasons, and affected products.

**Frontend:** `reports/pages/AdjustmentReportPage.jsx` ("Stock
Adjustment Report")
**Backend:** `POSbot/AdjustmentReportController.php`

### Filters

`DateRangePicker` on `stock_adjustment_headers.adjustment_date` ·
`FilterDropdown` under `report-filters:adjustment`: Branch
(`headers.branch_id`) · Product · **Reason** (DAMAGED / EXPIRED /
FOUND / SHRINKAGE / INTERNAL_USE / CORRECTION) · **Direction** (ADD /
SUBTRACT) · **Status** (draft / posted / cancelled — on the header).
All filters join through `whereHas('header', …)` on
`stock_adjustment_items`.

### Endpoints

`summary` · `charts` · `by-reason` · `by-branch` · `by-product`
(lazy) · `details` (25/page, sort `adjustment_date` desc default,
export `adjustment-details`).

### KPI cards — formulas

Line-level (`stock_adjustment_items`) unless noted:

| Card | Formula |
|---|---|
| **Total Adjustments** | `COUNT(DISTINCT stock_adjustment_header_id)` |
| **Line Items** | `COUNT(*)` |
| **Products Affected** | `COUNT(DISTINCT product_id)` |
| **Qty Added** | `Σ adjusted_quantity where direction = ADD` |
| **Qty Removed** | `Σ adjusted_quantity where direction = SUBTRACT` |
| **Net Quantity Change** | `added − removed` (card turns red when negative) |
| **Draft / Posted** | header-level `COUNT` by status (cancelled_count also returned, not rendered) |
| **This Month** | headers where `adjustment_date` ∈ current calendar month — ignores the date filter's month but keeps other filters |

### Charts

- **Adjustments by Reason** pie — `COUNT(*)` line items per reason
  (title-cased labels).
- **Added vs Removed Quantity** pie — `Σ adjusted_quantity` per
  direction.
- **Adjustments Trend** line — `COUNT(*)` of **headers** per
  `group_by` period on `adjustment_date`, zero-filled (default range
  = current year).
- **Top 5 Adjusted Products** bar — `Σ adjusted_quantity` (both
  directions summed) per product.

### DataTable columns

**By Reason** (`by-reason`, sorted by line count desc):

| Column | Source / formula |
|---|---|
| Reason | `reason` badge — DAMAGED red / EXPIRED amber / FOUND green / SHRINKAGE orange / INTERNAL_USE blue / CORRECTION slate |
| Line Items | `COUNT(*)` |
| Added Qty | `Σ adjusted_quantity` on ADD (green) |
| Removed Qty | `Σ adjusted_quantity` on SUBTRACT (red) |
| Net Qty | `added − removed` (signed green/red/slate) |

**By Branch** (`by-branch`, sorted by adjustment count desc;
Unassigned bucket): Branch · Code · **Adjustments** `COUNT(DISTINCT
header_id)` · Added Qty · Removed Qty · Net Qty.

**By Product** (`by-product`): Product (Unknown fallback) · SKU ·
Adjustments `COUNT(*)` line items · Added Qty · Removed Qty · Net Qty.

**Adjustment Details** (`details`, 25/page; search across reference/
product/SKU/batch/branch/creator/reason/notes; export
`adjustment-details`):

| Column | Source / notes |
|---|---|
| Reference # | `header.reference_no` |
| Date | `header.adjustment_date` |
| Branch | `header.branch.name` → `—` |
| Product | `product.name` + SKU subline → `—` |
| Batch | `batch.batch_number` → `—` |
| Direction | ADD → green "Added" pill / SUBTRACT → red "Removed" pill |
| Reason | reason badge (same colours as By Reason) |
| Current Qty | `current_quantity` — stock level **before** the adjustment |
| Adjusted Qty | `adjusted_quantity` with +/− sign by direction |
| New Qty | `new_quantity` — stock level after |
| Status | `header.status` badge — draft amber / posted green / cancelled red |
| Created By | `header.creator.name` → `—` |
| Notes | `notes` → `—` (not sortable) |

### Rules & edge cases

- The report is **line-item centric** — one header with 5 products
  produces 5 detail rows and 1 "Adjustment" in the count.
- Draft/cancelled adjustments appear (their lines exist); use the
  Status filter to isolate posted-only effects on stock.
- `current_quantity`/`new_quantity` are the recorded before/after
  values at posting time — they do not re-derive against today's
  stock.
- Direction is on the **item**, status/date/branch/creator on the
  **header** — that split is why every aggregate joins `whereHas`.

---

## Edge cases shared by the stock reports

- **Two different "value" bases exist intentionally:**
  product-level reports value stock at **current master prices**
  (`cost_price`/`selling_price`/`wholesale_price`); the Batch &
  Expiry report values at **batch `unit_cost`** (received cost).
  Don't compare Stock Report's "Value (Cost)" to Batch Details'
  "Stock Value" one-to-one.
- **`branch_id = NULL` rows** render as "Head Office" (stock/transfers)
  or "Unassigned" (adjustments/batches) depending on the table.
- Dead Stock and the stock-level aggregates are **per-product sums
  across the filtered branch set** — the same product's quantity is
  pooled, except Dead Stock's by-branch endpoint which evaluates
  dead-ness per branch.
- Empty charts render "No data available"; empty tables carry their
  own emptyMessage (e.g. "No low stock items — all products are above
  reorder level.").

## Errors — Stock Reports

Read-only — permission and load failures only.

| Error | Cause |
|---|---|
| Generic `CheckPermission` 403 | `pos_reports.stock` (and siblings) on every endpoint + CSV |
| `BranchScope` 403 | foreign `?branch_id=` — including Head Office (0) for restricted users |
| Silent table/chart empties | failed fetches render empty — no toast |
| Batch & Expiry "expired" rows | shown, never blocked — this report is *how* dead stock is found before a stock-adjustment write-off |

### Non-error behaviors

- Dead Stock / Batch & Expiry use the documented lookback and
  expiry-window filters — out-of-window rows simply drop out.
- Adjustment report reads `ADJUSTMENT_*` movements — posted
  adjustments only; drafts/cancelled never appear.

## Related pages

[Stock Movement](stock-movement.md) · [Stock Adjustments](stock-adjustments.md) ·
[Stock Transfers](stock-transfers.md) · [Opening Stock](opening-stock.md) ·
[Product Reports](reports-products.md) · [Financial Reports](reports-financial.md)
