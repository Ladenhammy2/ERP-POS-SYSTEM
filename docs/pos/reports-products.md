# Product Reports

> **POS Reports Implementation — Product analytics.** Four related
> reports under the `pos.reports` tab shell: Product Sale, Trending
> Products, Product Purchase, and the combined Product Report.
>
> Conventions (same as the financial reports): all queries are
> company-scoped by the `BelongsToCompany` global scope; `branch_id`
> filters are validated through `BranchScope::assertCanAccess`;
> `whereIn` subqueries pass filtered id sets as derived tables;
> breakdown endpoints are fetched lazily (only the active tab hits the
> server); all detail tables are server-paginated (25/page) and
> exportable via the shared `ExportsTable` CSV path. Money uses the
> company default currency/precision; dates the default date format.

| Report | Tab label | Permission | Endpoint prefix |
|---|---|---|---|
| Product Sale Report | Product Sale | `pos_reports.product_sale` | `api/product-sale-reports/*` |
| Trending Products | Trending | `pos_reports.product_trend` | `api/product-trend-reports/*` |
| Product Purchase Report | Product Purchase | `pos_reports.product_purchase` | `api/product-purchase-reports/*` |
| Product Report | Product | `pos_reports.product` | `api/product-reports/*` |

**Shared line semantics used throughout:** `net_base` is the
line's post-discount, pre-tax value; `line_total` includes tax;
`quantity × unit_cost` uses the **transaction-time** unit cost (WAC),
so historical profitability is unaffected by later price changes.
Purchase-side aggregates are **received-basis** — rows with
`received_qty = 0` never appear, and every money figure is prorated:

```
received_ratio(line) = 1                          when received_qty >= ordered_qty
                     = received_qty ÷ ordered_qty otherwise (NULLIF guards 0)
```

---

## Purpose & Scope

**Purpose.** The product-performance POS reports — four reports answering
"which products sell, which trend, which do we buy, and what is each
product's full picture?".

**In scope**

- Product Sale Report — per-product sales quantities and revenue
- Trending Products — the two-window comparison that flags rising/falling
  items
- Product Purchase Report — what the business buys per product
- Product Report — the all-in-one per-product view (sales, purchases,
  stock, movements)
- Per report: filters → params, endpoints, KPI formulas, charts, and
  every breakdown tab + DataTable column

**Out of scope**

- Money-level totals — [reports-financial.md](reports-financial.md)
- Stock positions, dead stock, batches — [reports-stock.md](reports-stock.md)

## Product Sale Report — `pos_reports.product_sale`

> Which products sell, how much they earn, and what margin they make —
> per-sale line items over COMPLETED sales.

**Frontend:** `reports/pages/ProductSaleReportPage.jsx`
**Backend:** `POSbot/ProductSaleReportController.php`

### Filters

`date_from`/`date_to` on `sale_date` · `branch_id` · `category_id`
(via product relation) · `brand_id` · `product_id` · `customer_id` ·
`sales_person_id` · `price_type` (`retail` / `wholesale`) · optional
`status` (**default `COMPLETED`**) · `group_by`. Item-level filters
join through `whereHas('sale', …)`.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Qty Sold** | `Σ sale_items.quantity` |
| **Products Sold** | `COUNT(DISTINCT product_id)` |
| **Net Revenue** | `Σ net_base` |
| **Gross Profit** | `Σ net_base − Σ(quantity × unit_cost)` |
| **Margin** | `Gross Profit ÷ Net Revenue × 100` (0 when revenue = 0) |
| **Total Discounts** | `Σ discount_amount` |
| **Total Orders** | `COUNT(DISTINCT sale_id)` |
| **Avg Selling Price** | `Σ(quantity × unit_price) ÷ Σ quantity` (gross basis) |
| **Avg Order Value** | `Net Revenue ÷ total_orders` |

Also returned: `total_line_items` (COUNT), `total_tax` (`Σ tax_amount`),
`gross_sales` (`Σ qty × unit_price`), `cogs`.

### Charts

- **Revenue & Profit Trend** — 3 zero-filled series per `group_by`
  period (default = current year): `Revenue = Σ net_base`,
  `Gross Profit = Σ net_base − Σ qty×unit_cost`, `Qty Sold = Σ qty`.
- **Revenue by Category** pie — `Σ net_base` per product category
  (Uncategorized bucket).
- **Top 10 bars** — by `net_base`, by `Σ quantity`, by gross profit.
- Brand distribution is computed (`brand_distribution`) alongside.

### Breakdowns (4 lazy tabs)

- **By Product** — per `product_id`: `total_qty`, `order_count =
  COUNT(DISTINCT sale_id)`, `avg_sell_price = Σ(qty×unit_price) ÷ qty`,
  `gross_sales`, `discounts`, `net_revenue`, `cogs`,
  `gross_profit = net − cogs`, `margin`, `last_sold_at =
  MAX(created_at)`. Sorted by revenue desc.
- **By Category / By Brand** — same per-product rows re-grouped
  (category asc → revenue desc) so each product lists under its label.
- **By Branch** — `Σ qty`, `Σ net_base`, `Σ qty×unit_cost`, gross
  profit per `sales.branch_id` (Unassigned bucket).

### DataTable columns

**By Product** (`api/product-sale-reports/by-product`):

| Column | Source / formula |
|---|---|
| Product | `products.name` + category subline (Uncategorized bucket) |
| SKU | `products.sku` |
| Qty Sold | `Σ quantity` |
| Orders | `COUNT(DISTINCT sale_id)` |
| Avg Price | `Σ(qty × unit_price) ÷ Σqty` |
| Revenue | `Σ net_base` |
| COGS | `Σ(qty × unit_cost)` |
| Profit | `net_revenue − cogs` (green/red) |
| Margin | `profit ÷ revenue × 100` (1 dp) |
| Last Sold | `MAX(created_at)` → `—` |

**By Category** (`by-category`) — one row per product, grouped under
its category label: **Category** · Product (+SKU subline) · Qty Sold ·
Orders · Avg Price · Revenue · COGS · Profit · Margin — same
formulas as By Product.

**By Brand** (`by-brand`) — identical layout with **Brand** as the
group column (No Brand bucket).

**By Branch** (`by-branch`):

| Column | Source / formula |
|---|---|
| Branch | `branches.name` (Unassigned bucket) |
| Code | `branches.code` |
| Qty Sold | `Σ quantity` |
| Revenue | `Σ net_base` |
| COGS | `Σ(qty × unit_cost)` |
| Profit | revenue − COGS (green/red) |

**Sale Details** (`api/product-sale-reports/details`, 25/page, sort
`sale_date` desc, search across invoice/product/SKU/category/branch/
customer, export `product-sale-details`):

| Column | Source / formula |
|---|---|
| Invoice # | `sales.invoice_no` |
| Date | `sale_date` |
| Product | `products.name` + SKU subline |
| Category | `product_categories.name` → `—` |
| Branch | `branches.name` → `—` |
| Customer | `customers.name` → "Walk-in Customer" |
| Qty | `sale_items.quantity` |
| Unit Price | `unit_price` |
| Discount | `discount_amount` → `—` |
| Tax | `tax_amount` (returned; rendered in Line Total) |
| Line Total | `line_total` (post-discount incl. tax) |
| Profit | `net_base − (quantity × unit_cost)` — `unit_cost` is the transaction-time WAC; `tax_amount` is returned in the payload but not a rendered column |
| Margin | `profit ÷ net_base × 100` |

---

## Trending Products — `pos_reports.product_trend`

> Momentum report: the selected period is compared against the
> **equal-length period immediately before it** — which products are
> rising, stable, falling, new, or lost.

**Frontend:** `reports/pages/ProductTrendReportPage.jsx`
**Backend:** `POSbot/ProductTrendReportController.php`

### The two comparison windows

```
current window = [date_from … date_to]      (default: last 30 days)
days           = inclusive day count
prior window   = [from − days … from − 1]   (immediately before, same length)
```

One `sale_items` aggregation joins COMPLETED sales spanning
`[prior_from … to]` and splits each product's totals by
`sale_date >= from` (current) vs `<` (prior) — so both windows come
from a single pass.

### Filters

`date_from`/`date_to` (current window) · `branch_id` · `category_id` ·
`brand_id` · `product_id` · `direction` (RISING/STABLE/FALLING/NEW/LOST)
· `group_by` (daily/weekly/monthly — for the velocity chart).

### Per-product row — formulas

```
qty_current    = Σ quantity over current window
qty_prior      = Σ quantity over prior window
qty_change     = qty_current − qty_prior
trend_pct      = (qty_current − qty_prior) ÷ qty_prior × 100   (NULL when prior = 0)
velocity       = qty_current ÷ window_days                     (units/day)
revenue_current= Σ net_base over current window
on_hand        = Σ master_product_stocks.quantity (branch-filtered)
last_sale_date = MAX(sale_date) across both windows
direction      = NEW    if current > 0 and prior <= 0
                 LOST   if current <= 0 and prior > 0
                 RISING if pct >= +25%
                 FALLING if pct <= −25%
                 STABLE otherwise
```

**Threshold constant:** `DIRECTION_THRESHOLD = 25` — moves under ±25%
are Stable.

### KPI cards

Products Tracked · Rising · Falling · New · Lost · Stable — plus a
**Top Gainer banner**: biggest positive `qty_change` with
`overall_change_pct = (Σcurrent − Σprior) ÷ Σprior × 100`.

### Charts

- **Trend Direction** pie — counts per direction (zero counts hidden).
- **Sales Velocity** line — `Σ quantity` per `group_by` period for the
  **top 5 products by current qty**, one series each.
- **Top Gainers / Top Losers** bars — ±`qty_change`, top 10 each
  (losers shown as absolute values).

### DataTable columns

**Items** (`api/product-trend-reports/items`, 25/page, default sort
`qty_change` desc, export `product-trend-items`). The five
**All / Rising / Falling / New / Lost** tabs are this same table with
a `direction` param — the tab overrides the Direction dropdown:

| Column | Source / formula |
|---|---|
| Product | `products.name` + SKU subline |
| Category | `category.name` (Uncategorized) |
| Brand | `brand.name` (No Brand) |
| Qty (Current) | `Σ quantity` in `[date_from … date_to]` |
| Qty (Prior) | `Σ quantity` in the equal-length prior window |
| Change | `qty_current − qty_prior` — signed pill (green +/red −) |
| Change % | `(current − prior) ÷ prior × 100` — `—` when prior = 0 (no baseline) |
| Units/Day | `qty_current ÷ window_days` |
| Revenue | `Σ net_base` (current window) |
| On Hand | `Σ master_product_stocks.quantity` — rendered **red** when direction = RISING and stock ≤ 0 (the restock signal) |
| Last Sale | `MAX(sale_date)` across both windows → `—` |
| Trend | `DirectionBadge` — NEW blue / RISING green / STABLE slate / FALLING red / LOST dark-red |

**By Category / By Brand** (`by-category` / `by-brand`) — rollups of
the items table:

| Column | Source / formula |
|---|---|
| Name | category / brand label (Uncategorized / No Brand bucket) |
| Products | `products_tracked` — products in the group |
| Rising | `rising_count` (green when > 0) |
| Falling | `falling_count` (red when > 0) |
| New | `new_count` (blue when > 0) |
| Qty (Current) | `Σ qty_current` |
| Qty (Prior) | `Σ qty_prior` |
| Change | `Σ current − Σ prior` — signed pill |
| Change % | `change_pct` — `—` when prior total = 0 |
| Revenue | `Σ revenue_current` |

---

## Product Purchase Report — `pos_reports.product_purchase`

> What was ordered vs received per product — quantities, prorated
> costs, discounts and tax, fulfilment tracking.

**Frontend:** `reports/pages/ProductPurchaseReportPage.jsx`
**Backend:** `POSbot/ProductPurchaseReportController.php`

### Base set & filters

`purchase_order_items` with `received_qty > 0`, filtered via
`whereHas('purchaseOrder')` on `order_date`, `branch_id`,
`supplier_id`, and `status` (dropdown: PENDING / PARTIALLY_RECEIVED /
FULLY_RECEIVED — a status filter, though only received lines ever
count); plus `product_id`, `category_id`, `brand_id`, `group_by`.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Qty Ordered** | `Σ ordered_qty` |
| **Qty Received** | `Σ received_qty` |
| **Pending Qty** | `max(0, ordered − received)` |
| **Total Cost** | `Σ line_total × ratio` (received-value basis) |
| **Received Rate** | `Σ received_qty ÷ Σ ordered_qty × 100` |
| **Total Discounts** | `Σ discount_amount × ratio` |
| **Total Tax** | `Σ tax_amount × ratio` |
| **Avg Unit Cost** | `Σ(ordered_qty × unit_cost × ratio) ÷ Σ ordered_qty` |
| **Avg PO Value** | `Total Cost ÷ COUNT(DISTINCT purchase_order_id)` |

Also returned: `total_line_items`, `total_products_purchased`,
`gross_cost`, `net_cost` (all ratio-prorated).

### Charts

- **Trend** — 3 zero-filled series on `order_date`: `Cost = Σ
  line_total × ratio`, `Ordered Qty`, `Received Qty`.
- **Cost by Category / Brand** pies — `Σ line_total × ratio`.
- **Top 10 bars** — by cost, by ordered qty, by **pending qty**
  (`max(0, ordered − received)`, > 0 only).

### Breakdowns (5 lazy tabs)

- **By Product** — ordered/received qty, `received_rate = received ÷
  ordered × 100`, `po_count`, `avg_unit_cost = gross_cost ÷ ordered`,
  `gross_cost`, `discounts`, `net_cost`, `total_cost`, `last_purchased_at`.
- **By Category / By Brand** — `product_count`, ordered/received qty,
  `total_cost` per grouping.
- **By Supplier / By Branch** — ordered/received qty + `total_cost`
  (Unknown/Unassigned buckets, left joins).

### DataTable columns

**By Product** (`api/product-purchase-reports/by-product`):

| Column | Source / formula |
|---|---|
| Product | `products.name` + category subline |
| SKU | `products.sku` |
| Ordered | `Σ ordered_qty` |
| Received | `Σ received_qty` |
| Recv. % | `received ÷ ordered × 100` — green at 100, amber below |
| POs | `COUNT(DISTINCT purchase_order_id)` |
| Avg Cost | `Σ(ordered × unit_cost × ratio) ÷ Σordered` |
| Discounts | `Σ discount_amount × ratio` → `—` when 0 |
| Total Cost | `Σ line_total × ratio` |
| Last Purchased | `MAX(order_date)` → `—` |

**By Category** (`by-category`) — per category: **Category** ·
**Products** `COUNT(DISTINCT product_id)` · Ordered `Σ ordered_qty` ·
Received `Σ received_qty` · **Total Cost** `Σ line_total × ratio`.

**By Brand** (`by-brand`) — same five columns with Brand as the
group (No Brand bucket).

**By Supplier** (`by-supplier`) — per `supplier_id` (Unknown bucket):
**Supplier** · **Code** · Ordered · Received · Total Cost.

**By Branch** (`by-branch`) — per `purchase_orders.branch_id`
(Unassigned bucket): **Branch** · **Code** · Ordered · Received ·
Total Cost.

**Purchase Details** (`api/product-purchase-reports/details`, 25/page,
sort `order_date` desc, search across PO/product/SKU/category/
supplier/branch/status, export `product-purchase-details`):

| Column | Source / formula |
|---|---|
| PO # | `po_number` |
| Date | `order_date` |
| Product | `products.name` + SKU subline |
| Category | `—` fallback |
| Supplier | `—` fallback |
| Branch | `—` fallback |
| Status | `po.status` |
| Ordered | `ordered_qty` |
| Received | `received_qty` |
| Recv. % | `received ÷ ordered × 100` |
| Unit Cost | `unit_cost` |
| Discount | `discount_amount × ratio` → `—` |
| Tax | `tax_amount × ratio` → `—` |
| Line Total | `line_total × ratio` — all three money columns are **prorated to received** |

---

## Product Report — `pos_reports.product`

> The combined product 360°: sales, purchases, and live stock in one
> view — plus per-product stock movement history.

**Frontend:** `reports/pages/ProductReportPage.jsx`
**Backend:** `POSbot/ProductReportController.php`

### Filters

`date_from`/`date_to` (applies to sales `sale_date`, purchases
`order_date`, and movements `created_at`) · `branch_id` (sales,
purchases, **and** stock) · `category_id` · `brand_id` · `product_id`
· `supplier_id` (purchase side) · `status` (**sale status** filter —
COMPLETED/PENDING/CANCELLED options, default COMPLETED) · `group_by`.
Purchases still require `received_qty > 0`.

### KPI cards — formulas

| Card | Formula |
|---|---|
| **Total Products** | count of filtered products (`active_products` also returned) |
| **Qty Sold** | `Σ sale_items.quantity` |
| **Net Revenue** | `Σ net_base` |
| **Gross Profit** | `Σ net_base − Σ(quantity × unit_cost)` |
| **Margin** | `GP ÷ Net Revenue × 100` |
| **Qty Purchased** | `Σ ordered_qty` (`qty_received` also returned) |
| **Purchase Cost** | `Σ line_total × ratio` |
| **Stock on Hand** | `Σ master_product_stocks.quantity` |
| **Stock Value (Cost)** | `Σ quantity × products.cost_price` — **current** master cost |

Also returned: `products_sold`, `products_purchased`,
`low_stock_count`/`out_of_stock_count` (classified below),
`stock_value_retail` (`Σ qty × selling_price`), `total_discounts`.

**Stock-status classification** (used by counts, badges, and the
stock-status pie):

```
OUT_OF_STOCK : on_hand <= 0
LOW_STOCK    : reorder > 0 and on_hand <= reorder
OVERSTOCK    : reorder > 0 and on_hand >  reorder × 2
IN_STOCK     : otherwise
```

### Charts

Trend (Revenue / Gross Profit / Qty Sold — same as Product Sale) ·
Category & Brand revenue pies · Top 10 by revenue/qty/profit ·
**Stock Status** distribution (4 classes).

### Breakdowns (5 tabs — 4 lazy + movements table)

- **By Product** — the master row: on_hand + `stock_status` badge,
  cost/selling price, unit, `qty_sold`, `order_count`,
  `qty_ordered`/`qty_received`, `net_revenue`, `cogs`, `gross_profit`,
  `margin`, `purchase_cost`, `reorder_level`,
  `last_sold_at`/`last_purchased_at`. Every product in the filtered
  master set appears — unsold/unpurchased rows carry zeros.
- **By Category / By Brand** — `product_count`, `qty_sold`,
  `net_revenue`, `cogs`, `gross_profit`, `qty_purchased`,
  `stock_on_hand`, `stock_value_cost = Σ(on_hand × cost_price)`.
- **By Branch** — merged union of sales/purchase/stock branch ids:
  `qty_sold`, `net_revenue`, `gross_profit`, `qty_purchased`,
  `stock_on_hand` (Unassigned bucket).
### DataTable columns

**By Product** (`api/product-reports/by-product`) — the master row
per product (every product in the filtered master set appears —
unsold/unpurchased rows carry zeros):

| Column | Source / formula |
|---|---|
| Product | `products.name` + category subline |
| SKU | `products.sku` |
| On Hand | `Σ master_product_stocks.quantity` |
| Stock Status | `StockStatusBadge` — OUT_OF_STOCK / LOW_STOCK / IN_STOCK / OVERSTOCK |
| Qty Sold | `Σ sale_items.quantity` |
| Qty Ordered | `Σ po_items.ordered_qty` (received lines only) |
| Revenue | `Σ net_base` |
| COGS | `Σ(qty × unit_cost)` — transaction-time WAC |
| Profit | `net_revenue − cogs` (green/red) |
| Margin | `profit ÷ revenue × 100` (1 dp) |
| Purchase Cost | `Σ line_total × ratio` |
| Last Sold | `MAX(sale_date)` → `—` |
| Last Purchased | `MAX(order_date)` → `—` |

(The row payload also carries `order_count`, `qty_received`,
`cost_price`, `selling_price`, `unit`, `reorder_level` — not rendered
as columns.)

**By Category** (`by-category`): **Category** · **Products**
`COUNT(DISTINCT product_id)` · **Qty Sold** `Σ qty` · **Revenue**
`Σ net_base` · **COGS** `Σ qty×unit_cost` · **Profit** · **Qty
Purchased** `Σ ordered_qty` · **On Hand** `Σ stocks.quantity` ·
**Stock Value** `Σ(on_hand × cost_price)`.

**By Brand** (`by-brand`) — identical shape with Brand as the group
(No Brand bucket).

**By Branch** (`by-branch`) — merged union of sales / purchase /
stock branch ids:

| Column | Source / formula |
|---|---|
| Branch | `branches.name` (Unassigned bucket) |
| Code | `branches.code` |
| Qty Sold | `Σ sale_items.quantity` |
| Revenue | `Σ net_base` |
| Profit | `net_revenue − cogs` |
| Qty Purchased | `Σ po_items.ordered_qty` |
| On Hand | `Σ stocks.quantity` |

**Stock Movements** (`api/product-reports/movements` — the raw
`stock_movements` ledger under the same filters + `movement_type`;
export `product-report-movements`):

| Column | Source / notes |
|---|---|
| Date | `created_at` |
| Type | `MovementTypeBadge` — Opening Stock, POS Sale, Sale Reversal, Purchase Receipt, GRN Reversal, Adjustment +/−, Transfer In/Out |
| Product | name + SKU subline |
| Reference | `reference_no` → `—` |
| Party | `party_name` — customer/supplier resolved from the source document → `—` |
| Qty Delta | `quantity_delta` — signed, green + / red − |
| New Qty | `new_qty` — stock level after the movement |
| Unit Cost | `unit_cost` → `—` |
| Branch | `branch` → `—` |
| User | `user_name` → `—` |

**Unified Details** (`api/product-reports/details` — merges
**sale + purchase line items** into one PHP-side paginated list,
25/page, export `product-report-details`):

| Column | Source / notes |
|---|---|
| Type | `SALE` indigo badge / `PURCHASE` amber badge |
| Reference | `invoice_no` / `po_number` |
| Date | `sale_date` / `order_date` |
| Product | name + SKU subline |
| Category | `—` fallback |
| Branch | `—` fallback |
| Party | customer name ("Walk-in Customer" fallback) / supplier name |
| Qty | `quantity` on sales · **`received_qty`** on purchases |
| Unit Price | `unit_price` on sales · `unit_cost` on purchases |
| Discount | `discount_amount` → `—` (prorated on purchases) |
| Tax | `tax_amount` → `—` (prorated on purchases) |
| Line Total | `line_total` (prorated on purchases) |
| Profit | `net_base − qty×unit_cost` — **SALE rows only**; `—` (NULL) on PURCHASE rows |

---

## Edge cases & data-source notes

- **Sale status** everywhere defaults to `COMPLETED` when the param is
  absent (Product Report exposes the filter; Product Sale's dropdown
  carries it).
- **Purchases are received-basis everywhere** — a placed-but-unreceived
  PO contributes nothing, matching the Purchases Report.
- **`trend_pct`/`change_pct` are NULL** (rendered `—`) when the prior
  window had zero sales — there is no baseline to compare against.
- **Stock values use current master prices** (`cost_price`,
  `selling_price`), while COGS/profit use transaction-time
  `unit_cost` — the two figures intentionally measure different things.
- **NULL buckets**: Uncategorized / No Brand / Unknown Product /
  Unknown Supplier / Unassigned branch / Walk-in Customer.
- **Zero denominators**: margins, averages, and rates all return 0
  (or NULL) rather than dividing by zero.
- The Trending report's prior window can reach back before the company
  had data — products with prior = 0 simply classify as NEW.

## Errors — Product Reports

Read-only — permission and load failures only.

| Error | Cause |
|---|---|
| Generic `CheckPermission` 403 | `pos_reports.products` (and siblings) on every endpoint + CSV |
| `BranchScope` 403 | foreign `?branch_id=` |
| Lazy-breakdown failure | the 5 breakdown tabs load on demand — a failure leaves the tab empty until retry |
| Silent chart/table empties | failed fetches render empty — indistinguishable from no data |

### Non-error behaviors

- Movements table is server-paginated; other breakdowns render their
  capped sets.
- Cost columns are hidden without the cost-visibility grant — a
  narrower dataset, not an error.

## Related pages

[Financial Reports](reports-financial.md) · [Products](products.md) ·
[Stock Movement](stock-movement.md) · [Purchases](purchases.md) ·
[Sales](sales.md)
