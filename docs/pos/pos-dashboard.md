# POS Dashboard

> The landing page for the POS workspace — today-at-a-glance KPIs,
> all-time totals, a monthly sales chart, top customer/supplier pies,
> recent transactions, and stock health alerts. Purely read-only.

**Status:** draft
**Navigation:** Sidebar → POS Dashboard (key `home`) — users without
`pos_dashboard.view` land on a clock widget instead
**Frontend:** `resources/js/modules/posbot/home/PosHomePage.jsx`
**Permission:** `pos_dashboard.view`
**Scope:** Company + branch aware — every widget accepts `?company_id=
&branch_id=` validated server-side via `BranchScope`; branch-restricted
users only ever see their accessible data.

---

## Purpose & Scope

**Purpose.** The landing view for the POS module — a read-only snapshot
answering "how is the shop doing right now?": KPIs, trend charts, recent
activity, and the alerts that need action (low stock, expiring batches).

**In scope**

- The context filter strip (company / branch) and what it scopes
- Three KPI rows — overview, sales, purchases — and their formulas
- The trend charts
- Four tables — Recent Sales, Recent Purchases, Stock Reorder Alerts,
  Expiry Alerts — and which endpoints feed each

**Out of scope**

- Full, filterable analysis — the five report docs (`reports-financial`,
  `reports-products`, `reports-stock`, `reports-parties`,
  `reports-registry`)
- Any transaction — everything here is read-only; acting on a row
  navigates to that record's page

## Context filter strip

Top of page: the shared `ContextFilterStrip` (Company + Branch
controls — filter-only, no session switch) plus a **date range**
picker (`date_from`/`date_to`), persisted under `pos-dashboard`.

- **Company/Branch** — affect *every* widget on the page.
- **Date range** — affects the three sections fed by
  `fetchFilteredData`: the overview KPI cards, Recent Sales, Recent
  Purchases. Trend, top-5 pies, and alert tables follow company/branch
  but **not** the date range.

## KPI cards

### Overview row — `api/pos/dashboard/stats`

Header reads **Today's Overview** (with today's date) or **Overview:
{start} — {end}** when a range is set; card titles switch from
"Today's X" to "X" accordingly.

| Card | Field | Extra |
|---|---|---|
| Sales | `net_today_sales` (today − today's returns; tooltip shows gross + returns) | `today_sales_count` transactions |
| Paid Sales | `today_paid_sales` | — |
| Credit Sales | `today_credit_sales` | — |
| Purchases | `today_purchases` | `today_purchases_count` orders |

### Sales row (all-time / filtered scope)

Net Sales (`net_sales` = `total_sales` − `total_sale_return`; tooltip shows
gross + returns) · Credit Sales · Paid Sales ·
Total Sale Return (`total_sale_return`, red).

### Purchases row

Total Purchases (+ order count) · Credit Purchases · Paid Purchases ·
Total Purchase Return (red).

## Charts

- **This Month's Sales** — `api/pos/dashboard/monthly-sales-trend`,
  `LineChart` of `trend.series` with the month name as subtitle. Each day
  plots **net** takings: `SUM(grand_total)` less that day's
  `sales_returns.return_total` — return-heavy days can dip below zero.
- **Top 5 Customers** — `api/pos/dashboard/top-customers`, `PieChart`
  "By Revenue". **Top 5 Suppliers** — `api/pos/dashboard/top-suppliers`,
  "By Spend". Empty states render a friendly message.

## Tables (all shared `DataTable`, searchable + exportable, no
server pagination — they render the latest rows returned)

### Recent Sales — `api/pos/dashboard/recent-sales`

Badge "Last N sales". Columns: Invoice · Date · Customer · Branch ·
Total · Paid (green) · Balance (red when > 0) · Status badge
(paid green / partial amber / unpaid+credit red). Filters: Branch ·
Payment Status (paid/partial/unpaid/credit). Export `recent-sales`.

### Recent Purchases — `api/pos/dashboard/recent-purchases`

Same shape: PO Number · Date · Supplier · Branch · Total · Paid ·
Balance · Status. Export `recent-purchases`.

### Stock Reorder Alerts — `api/pos/dashboard/stock-reorder-alerts`

"N items" badge. Columns: Product (name + SKU + category) · Branch ·
**On Hand** (red when `out_of_stock`, amber `low_stock`) · **Reorder**
level · **Suggest** (suggested order qty, indigo pill). Filters:
Branch (client-side, matches when the chosen branch is in the row's
`branch_ids` — NULL → "Head Office") · Status (out_of_stock/low_stock).
Export `stock-reorder-alerts`.

### Expiry Alerts — `api/pos/dashboard/expiry-alerts`

"N batches" badge. Columns: Product (name + SKU) · Batch (mono) ·
Branch · Qty · Expires · **Days** — coloured countdown pill:
critical ≤ 7 d red · warning ≤ 14 d amber · notice ≤ 30 d blue.
Filters: Branch · Urgency (critical/warning/notice). Export
`expiry-alerts`.

## Data fan-out

| Endpoint | Feeds | Follows date range? |
|---|---|---|
| `api/pos/dashboard/stats` | all 12 KPI cards | yes |
| `api/pos/dashboard/recent-sales` | Recent Sales | yes |
| `api/pos/dashboard/recent-purchases` | Recent Purchases | yes |
| `api/pos/dashboard/monthly-sales-trend` | line chart | no |
| `api/pos/dashboard/top-customers` · `top-suppliers` | pies | no |
| `api/pos/dashboard/stock-reorder-alerts` | reorder table | no |
| `api/pos/dashboard/expiry-alerts` | expiry table | no |

## Rules & edge cases

- Read-only — no actions, modals, or writes anywhere on the page.
- Currency via company default; counts via `toLocaleString()`; all
  numbers tolerate null (`—`).
- The branch column of each alert table is a **client-side** filter on
  the rows' `branch_ids` — the server already scoped the feed to
  accessible branches.
- Expiry alerts surface the same batches the FEFO/expiry policy blocks
  from sale — the fix path is a stock adjustment write-off, or a sale
  before the date.
- Reorder alerts are the operational trigger for new purchase orders.
- The `home` key also serves as the default landing view for POS-only
  users.

## Errors — POS Dashboard

Read-only aggregation page — errors are permission and load failures,
never data mutations.

| Error | Cause |
|---|---|
| WorldClock fallback (not an error toast) | user lacks `pos_dashboard.view` — the sidebar page renders the clock widget instead of the dashboard; no API calls fire |
| Generic `CheckPermission` 403 on widgets | each `api/pos/dashboard/*` endpoint enforces `pos_dashboard.view`; a partially-provisioned user gets per-widget failures |
| Silent widget failures | most widgets catch and render empty charts/zero cards — the dashboard **never** hard-fails on one bad widget |
| `ContextFilterStrip` scope | `?company_id=`/`?branch_id=` outside accessible scope → `BranchScope::applyContext`/`assertCanAccess` 403 on the affected endpoint |
| Reorder/expiry widget empties | no matching rows — indistinguishable from a fetch failure by design |

### Non-error behaviors

- Every widget is tenant- and branch-scoped server-side; the filter
  strip is a *filter* — it never mutates the user's session context.
- FEFO/reorder badges are informational — clicking through lands on the
  owning page where the real permission checks apply.

## Related pages

[Sales](sales.md) · [Purchases](purchases.md) ·
[Products](products.md) (reorder levels) ·
[Stock Adjustments](stock-adjustments.md) (expired-stock write-offs) ·
[POS Terminal](pos-terminal.md) (where the KPIs are made).
