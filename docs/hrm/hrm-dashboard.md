# HRM Dashboard

> The HRM landing page — a read-only overview of headcount, payroll cost,
> leave activity and recent payroll runs for the current company, with a
> date-range filter over the payroll numbers.

**Status:** draft
**Navigation:** Sidebar → Overview → HRM Dashboard
**Frontend:** `resources/js/components/Dashboard.jsx` — the fallback
render inside `renderContent()`; `activeKey === 'dashboard'` falls through
to this block (there is no dedicated component file)
**Endpoints:**
- `GET api/dashboard/stats` — KPI cards, Recent Payroll Runs, Leave Summary
- `GET api/dashboard/payroll-overview` — both line charts
**Permissions:** `dashboard.view` (sidebar item + `api/dashboard*` prefix
map in `CheckPermission`)
**Scope:** both endpoints call `BranchScope::applyContext($request)`, so
`?company_id=`/`?branch_id=` params, the session's pinned branch, and
branch-restriction apply uniformly to every widget. `employees`,
`payslips`, and `leave_requests` opt out of shared NULL-branch rows
(restricted users see only their branches' records); the department card
bypasses the model's shared-master scope and applies
`BranchScope::constrain(..., includeSharedRows: false)` so its counts
follow the same rule. New employees/departments must carry a branch once
the company has any (payslips inherit the employee's), so NULL-branch
rows can only be legacy data — they stay invisible to restricted users
and visible to admins.

---

## Purpose & Scope

**Purpose.** Answer "what is the state of the workforce and payroll right
now?" the moment a user lands in the HRM area — headcount, payroll spend,
leave load and the latest payroll runs, in one glance.

**In scope**

- The greeting header and the `DateRangePicker` that scopes every
  payroll-derived figure
- Nine KPI cards — employees, departments, payslips paid, payroll totals,
  allowances, deductions, net payroll
- Two full-year line charts — Payroll Overview and Allowances &
  Deductions Trends
- Two tables — Recent Payroll Runs and Leave Summary
- The Quick Actions button row

**Out of scope**

- POS-side sales/stock KPIs — the POS Home dashboard
  ([pos-dashboard.md](../pos/pos-dashboard.md))
- Any form of record creation or editing — every number here is
  read-only; acting on a row means navigating to that module's page
- Detailed analysis — the Reports tabbed page (payslip, leave, weekly
  plan, allowance, deduction, salary-distribution reports)

## Layout

| Section | Content | Data source |
|---|---|---|
| Greeting | "Welcome back, {user.name}!" + subtitle | local |
| Filter bar | `DateRangePicker` (right-aligned) | local state |
| KPI grid | 9 `KpiCard`s, 2 cols mobile / 4 cols desktop | `api/dashboard/stats` |
| Payroll Overview chart | `LineChart`, height 300 | `api/dashboard/payroll-overview` → `data` |
| Allowances & Deductions Trends chart | `LineChart`, height 300 | `api/dashboard/payroll-overview` → `trends` |
| Bottom tables | Recent Payroll Runs + Leave Summary, side by side | `api/dashboard/stats` |
| Quick Actions | 3 buttons | static (see below) |

## Date range filter

- Params `start_date` / `end_date` are sent **only when both** dates are
  set; an empty or half-filled picker means "default window".
- Changing the range refetches **both** endpoints (`useEffect` depends on
  `dateRange` + `currentCompanyId`, so a company switch also reloads).

### What the range actually filters

| Widget | No range | With range |
|---|---|---|
| Total/Active Employees, Departments | all-time counts | **unchanged — never date-filtered** |
| Payslips Paid | count of all `status=paid` | `pay_date` inside range |
| Payroll/Allowances/Deductions/Net KPIs | payslips whose `pay_date` is in the **current month** | `pay_date` inside range |
| Recent Payroll Runs | latest 8 by `pay_date` | latest 8 inside range |
| Leave Summary | all-time per status | **unchanged — never date-filtered** |
| Both charts | current calendar year | months inside range (chart still draws all 12) |

Payslips counted in payroll aggregates: `status = 'paid'` — draft and
approved (committed but unpaid) payslips never contribute; the money KPIs
show cash actually paid out. The Recent Payroll Runs table still lists
`paid` + `approved` rows so pending payments stay visible.

## KPI cards

`—` renders while data is loading or a field is absent.

| Card | Formula | Icon / color |
|---|---|---|
| Total Employees | `count(employees)` | Users / indigo |
| Active Employees | `employees where status='active'` | UserCheck / green |
| Total Departments | `count(departments)` | Building2 / amber |
| Active Departments | `departments where status='active'` | Building2 / purple |
| Payslips Paid | `payslips where status='paid'` (date-filtered) | Receipt / green |
| Total Payroll (Month) | `Σ gross_pay` over the payslip set | Wallet / indigo |
| Total Allowances | `Σ total_allowances` over the set | Gift / amber |
| Total Deductions | `Σ total_deductions` over the set | MinusCircle / purple |
| Net Payroll | `Σ net_pay` over the set | DollarSign / green |

Notes:

- The **"(Month)"** label is hardcoded — with a date range applied the
  card still reads "(Month)" even though the value follows the range.
- Money cards use `renderMoneyValue`: `{amount} {code}` plus a second,
  smaller line `{amount_2} {code_2}` when a payslip in the set carries a
  non-empty `currency_code_2` and `Σ *_2 > 0`. If neither currency is
  present the card shows `—`.
- `currency_code` comes from the company's configured
  `default_currency_code` (falls back to a payslip sample only when the
  company has none configured). `currency_code_2` — the secondary payroll
  dimension — is still sampled from an arbitrary in-scope payslip row,
  since no company-level second currency exists.

## Charts

With no range both show the 12 Jan–Dec points of the current year; with
a range they show one point per month in the range (`Dec '25` style
labels — same-named months of different years stay distinct).

### Payroll Overview ({current year} or range label)

- Series 1 `Payroll {year}` — `Σ net_pay` grouped by `YEAR(pay_date),
  MONTH(pay_date)` (teal `#00b4a0`).
- Series 2 `Payroll {year} (2)` — `Σ net_pay_2` in the secondary currency
  (indigo `#6366f1`), added **only** when some payslip in scope has a
  non-empty `currency_code_2`.
- Population: `paid` payslips only; current year by `pay_date`, or
  the selected range. Cross-year ranges label the series by the range
  (`Payroll Nov '25 – Feb '26`).

### Allowances & Deductions Trends ({current year})

- `Allowances` — `Σ total_allowances` per month (green `#22c55e`).
- `Deductions` — `Σ total_deductions` per month (red `#ef4444`).

Months with no matching payslips render as `0`, not gaps.

## Tables

Both are shared `DataTable`s with `searchable={false}` /
`exportable={false}` — display-only.

### Recent Payroll Runs

Latest 8 payslips (`paid`/`approved`) ordered by `pay_date` desc.

| Column | Source |
|---|---|
| Payslip # | `payslip_number` (mono font) |
| Employee | employee `first_name last_name` — `—` if employee missing |
| Period | payroll period name — `—` if unassigned |
| Pay Date | `pay_date` — `—` if null |
| Net Pay | `net_pay` + `currency_code` (+ `net_pay_2` secondary line) |
| Status | badge — `paid` green, anything else (i.e. `approved`) amber |

Empty message: *"No recent payroll runs."*

### Leave Summary

Three fixed rows — Pending, Approved, Rejected — each showing request
**count** and **total days** (`Σ total_days`) for the company, narrowed to
the user's accessible branches.

| Row | Badge |
|---|---|
| Pending | amber |
| Approved | green |
| Rejected | red |

## Quick Actions

Three buttons — **New Transaction**, **Add User**, **View Reports** —
rendered **without click handlers**: they are decorative placeholders and
do nothing. Use the sidebar to reach the equivalent pages.

## Cross-page effects

The dashboard is **read-only** — it doesn't affect other pages, but
every number on it is fed by a specific module. This is the source map:

| Widget | Fed by | Moves when |
|---|---|---|
| Total Employees / Present Today / On Leave KPIs | `employees` (status) + attendance/leave data | an employee is added, deactivated, or goes on approved leave |
| Departments KPIs | `departments` | a department is created or toggled active/inactive |
| Payslips Paid + Gross/Net/Allowance/Deduction KPIs | `payslips` where `status = 'paid'`, filtered by `pay_date` | payslips are generated, approved, or marked paid in [payslips.md](payslips.md); a range is picked |
| Monthly Payroll + Payroll Trends charts | same payslip rows grouped by pay-date month | payslip status flips and `pay_date` edits |
| Recent Payroll Runs table | latest approved/paid payslips | each approve/mark-paid action |
| Leave Summary table | `leave_requests` (branch-scoped) | requests are submitted/approved/rejected in [leave-management.md](leave-management.md) |
| Quick Actions | — | nothing — decorative |

Indirectly, every payroll-adjacent page moves the dashboard: allowance/
deduction assignments change what generation produces
([allowances.md](allowances.md), [deductions.md](deductions.md)),
payroll periods determine what `pay_date` windows exist
([payroll-periods.md](payroll-periods.md)), and approved advance
deductions raise the deduction totals ([advance-salary.md](advance-salary.md)).

## Findings & gaps

_None open — all previously tracked items were resolved (uniform branch
context, shared-department counts, NULL-branch orphan records, NULL
`pay_date` bucketing, cross-year chart merging, currency label source,
paid-vs-committed totals)._

## Validation & error handling

The page has no user-facing error UI — this table covers every failure
mode.

| Failure | What the user sees |
|---|---|
| Either endpoint fails (403/500/network) | Error logged to console only; KPIs stay `—`, charts/tables show empty states — no toast, no retry |
| 403 — user lacks `dashboard.view` | Sidebar item hidden; direct URL still mounts the page and the endpoints 403 → everything renders `—`/empty |
| No payslips in scope | Money KPIs show `—`, charts all-zero, "No recent payroll runs." |
| Session expired mid-visit | Axios 401 handling applies (global interceptor), same silent-empty behavior |

## API endpoints used

| Endpoint | Params | Returns |
|---|---|---|
| `GET api/dashboard/stats` | `start_date`, `end_date` (both or neither) | `data`: 9 KPI fields + `currency_code(_2)`, `recent_payrolls[]`, `leave_summary.{pending,approved,rejected}.{count,days}` |
| `GET api/dashboard/payroll-overview` | same | `data`: payroll series `[{name,color,currency,data[12]}]`; `trends`: allowances + deductions series |

Both require `dashboard.view` (`CheckPermission` prefix map
`api/dashboard → dashboard.view`) and run under `web` + `auth`.

## Related documents

- [POS Dashboard](../pos/pos-dashboard.md) — the parallel sales/stock
  landing page (sidebar **Home** key, `pos_dashboard.view`)
- HRM Reports tabbed page — the six detailed report tabs (payslip, leave,
  weekly plan, allowance, deduction, salary distribution)
