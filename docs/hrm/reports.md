# HRM Reports & Audit Trail

Six read-only analytics tabs — Payslip, Leave, Weekly Plan, Allowance, Deduction, and Salary Distribution — plus the standalone **Audit Trail** page. Every widget below lists its endpoint and the exact derivation of each number. These are pure consumers: they aggregate `payslips`, `payslip_items`, `leave_requests`, `leave_balances`, `weekly_plans`, `employee_allowance`, `employee_deduction`, `employees`, and `audit_logs`, and write nothing.

- **Sidebar:** HRM → Reports → **Reports** (`key: 'reports'`, permission `reports.view`) → `ReportsTabbedPage`; per-tab route keys `reports.payslips|leave|weekly_plan|allowance|deduction|salary_distribution` each render the shell focused on that tab. **Audit Trail** lives under the Account section (`key: 'reports.audit_trail'`).
- **Frontend:** `resources/js/modules/hrmbot/reports/pages/` — `ReportsTabbedPage.jsx` (shell), `PayslipReportPage`, `LeaveReportPage`, `WeeklyPlanReportPage`, `AllowanceReportPage`, `DeductionReportPage`, `SalaryDistributionReportPage`, `AuditTrailPage`
- **Backend:** `PayslipReportController`, `LeaveReportController`, `WeeklyPlanReportController`, `AllowanceReportController`, `DeductionReportController`, `SalaryDistributionReportController`, `AuditLogController` (all in `app/Http/Controllers/HRMbot/`)

## Purpose & scope

**In scope:** cross-cutting aggregates — payroll totals per currency, monthly trends, department cost, leave usage/balance stats, weekly-plan completion, allowance/deduction assignment vs payslip-execution views, salary distribution analytics, and the tamper-evident audit log browser.

**Out of scope:** generating or mutating anything (no actions anywhere), date-free KPIs (most headline stats are fixed to the current year — only some tables take a date range), exports of charts (CSV export exists only on DataTable widgets), and any drill-down/click-through (no row opens a detail page).

## Shared conventions

- **Per-tab permission:** the sidebar gates the whole page on `reports.view`, but **each tab's endpoints carry their own code** — `reports.payslips`, `reports.leave`, `reports.weekly_plan`, `reports.allowance`, `reports.deduction`, `reports.salary_distribution` (`CheckPermission` ROUTE_MAP, prefix-matched). `reports.manage` satisfies all of them via prefix expansion. The **tab strip is permission-filtered** — a user sees only the tabs their codes back (`reports.manage` holders see all six); the page opens on the first permitted tab, and a `reports.view`-only user gets an explicit "no report access" notice instead of dead loaders. Failed fetches surface an error banner on the page — no more silent "Loading…" forever.
- **"Current year" is hardcoded** — every `whereYear(...)` uses `date('Y')`/`now()->year` (server timezone). KPI cards and charts ignore any date pickers; the pickers only filter their own server-side tables.
- **Multi-currency handling is first-class in payroll reports:** the payslip tab splits everything into a primary currency (C1) and a secondary currency (C2) panel; the salary-distribution tab renders one series/pie per `currency_1`. Allowance/deduction aggregates are likewise **per currency**: the effective currency is `COALESCE(assignment.currency_code, type.currency_code)` — an assignment-level override wins, else the type's own currency — and every SUM groups by it.
- **Tables:** `useServerTable`-backed `DataTable`s (search/sort/paginate/export server-side) wherever a date range matters; fixed datasets (top-10s, stats tables) use plain client-side `DataTable`s — still searchable/exportable but fully loaded up front.
- **Branch scope: none.** Every query joins employees and filters `employees.company_id = session('current_company_id')` (or relies on `BelongsToCompany`); no `BranchScope::applyContext`, no `?branch_id=`. A branch-restricted manager sees company-wide aggregates.

## Tab 1 — Payslip Reports (`reports.payslips`)

**Base filter for everything:** `payslips.status IN ('paid','approved')` — drafts and voided slips never count.

### KPI cards (`GET api/payslip-reports/summary`)

| Card | Derivation |
|---|---|
| Total Net Payroll (C1/C2) | `SUM(net_pay)` / `SUM(net_pay_2)` grouped by currency, dominant currency (highest net_pay sum) picked per slot |
| Total Allowances (C1/C2) | `SUM(total_allowances)` / `SUM(total_allowances_2)` |
| Total Deductions (C1/C2) | `SUM(total_deductions)` / `SUM(total_deductions_2)` |
| Employees Processed | `COUNT(DISTINCT employee_id)` over all paid+approved slips |
| Payslips Count (C2 panel) | `COUNT(*)` of all paid+approved slips |

C1 = the `currency_code` with the largest `SUM(net_pay)`; C2 = the dominant `currency_code_2` (non-null, non-empty). If no C2 slips exist the second panel hides.

### Charts (`GET api/payslip-reports/charts`)

- **Allowances vs Deductions (bar, per currency)** — `SUM(total_allowances)` and `SUM(total_deductions)` per `MONTH(pay_date)` over the current year, months with no data = 0. Currency pick: **dominant by net pay within the year** — same rule as `summary` (scoped to the chart's own window; `department-cost` picks the all-time dominant like `summary`).
- **Monthly Payroll Trends (line, per currency)** — four series per currency: `SUM(basic_salary)`, `SUM(total_allowances)`, `SUM(total_deductions)`, `SUM(net_pay)` per month.

### Department Cost Analysis (`GET api/payslip-reports/department-cost`)

Employees joined to departments; `COALESCE(departments.name,'Unassigned')` buckets. Per department per currency: `SUM(basic_salary)`, `SUM(total_allowances)`, `SUM(total_deductions)`, `SUM(net_pay)` — one grouped bar set each for C1 and C2 over the union of department labels.

### Top Earners (`GET api/payslip-reports/top-earners`)

`GROUP BY employee × currency` over paid+approved slips, `ORDER BY SUM(net_pay) DESC LIMIT 10` — one table for C1 (net_pay) and one for C2 (net_pay_2). Rank is positional.

### All Employees Payslip Details (`GET api/payslip-reports/employee-details`, server table)

Employees `WHERE EXISTS` a paid/approved payslip (in `pay_date` range if both dates picked). Per employee: `SUM` of basic/allowances/deductions/net for each currency slot + `payslip_count` + comma-joined `payroll_periods` names. The page **splits each employee into one row per currency** (`name (2)` for the second) and renders a **Totals Banner** — the response carries a `totals` sibling (per currency: `SUM` of basic/allowances/deductions/net over the **full filtered set** — search + date range, all pages), so the banner is a real grand total, one panel per currency. Search covers name/number/job title/department; export CSV `payslip-details` (4 descriptive columns only — sums are not exported).

## Tab 2 — Leave Reports (`reports.leave`)

All scoped by joining `employees.company_id`; "current year" = `YEAR(start_date)`.

### KPI cards (`GET api/leave-reports/request-statistics`)

`Total Requests` = `COUNT(*)` over **all** statuses (pending + approved + rejected + cancelled); `Approved`/`Pending`/`Rejected`/`Cancelled` = per-status `COUNT(*)` — five KPI cards. `total_days`/`approved_days` are returned but unused by the page.

### Charts (`GET api/leave-reports/charts`)

- **Monthly Leave Requests** — four lines (Total/Approved/Pending/Rejected) of `COUNT(*)` per `MONTH(start_date)`, current year.
- **Yearly Leave Requests** — same four series per year for the last 5 years (`YEAR(start_date) >= year-4`).

### Leave Usage by Type pie (`request-statistics` → `by_leave_type`)

Per leave type: `COUNT(*)` requests and `SUM(total_days)` — **all statuses included**; the pie plots `total_days` per type.

### Leave Balance Summary table (`GET api/leave-reports/balance-summary`)

Per leave type over `leave_balances` of the **current year** only: `SUM(allocated_days)`, `SUM(used_days)`, `SUM(carried_forward_days)`, `COUNT(DISTINCT employee_id)` — and `total_remaining = allocated − used + carried` (same formula as the balance accessors in [leave-management.md](leave-management.md)).

### Top Leave Users table (`GET api/leave-reports/top-leave-users`)

`status='approved'` only: per employee `SUM(total_days)` + `COUNT(*)` requests, `ORDER BY total_days DESC LIMIT 10`.

## Tab 3 — Weekly Plan Reports (`reports.weekly_plan`)

All scoped on `YEAR(week_start_date) = current year`.

### KPI cards (`GET api/weekly-plan-reports/summary`)

Counts per status: Total / Draft / Plan Pending / Plan Approved / Execution Pending / Completed / Rejected (the page renders 6 of the 7 plus the derived **Completion Rate = `completed / total × 100`, 1 decimal**). Note `rejected` is near-always 0 — plan rejection returns to `draft` ([weekly-plan.md](weekly-plan.md)).

### Charts (`GET api/weekly-plan-reports/charts`)

- **Monthly Trends (line)** — seven series per `MONTH(week_start_date)`: Total Submitted plus one per status (Draft, Plan Pending, Plan Approved, Execution Pending, Completed, Rejected) — the same set the department bar and the pie show.
- **Plan Status Distribution by Department (grouped bar)** — `COUNT(*)` per department × each of the 6 statuses; `Unassigned` for department-less employees.
- **Plan Status Breakdown (pie)** — rebuilt client-side from the summary counts.
- **Plan vs Execution Changes by Field (bar)** — `COUNT(*)` of `weekly_plan_change_logs` grouped by `field` — measures how often each field deviated after approval.

### Tables

- **By Employee / By Department** (`by-employee`, `by-department`) — per group: `total_plans`, `completed`, `pending` = `plan_pending + execution_pending`, `rejected`, `completion_rate = completed/total`.
- **Change Log Summary** (`change-logs`) — the 50 most recent `weekly_plan_change_logs` rows: employee, plan title, field, old→new value, `changed_by` user name, timestamp.
- **Top Employees by Plan Completion** (`top-completers`) — `HAVING completed > 0`, `ORDER BY completed DESC LIMIT 10`.
- **All Weekly Plans Details** (`all-plans`, server table) — current year by default or `week_start_date BETWEEN` the picked range; columns: employee, department, week start/end, title, status pill, plan/execution approver names, `days_count` and `change_logs_count` (via `withCount`). Search: title/employee/department; status filter param supported server-side (no UI filter).

## Tab 4 — Allowance Reports (`reports.allowance`)

### KPI cards (`GET api/allowance-reports/summary`)

| Card | Derivation |
|---|---|
| Total Types | `COUNT(allowances)` |
| Active Types | `status='active'` count |
| Assignments | `COUNT(employee_allowance)` where `end_date IS NULL OR end_date >= now()` — **active by end-date only; ignores the definition's status** |
| Total (per currency) | `SUM(employee_allowance.amount)` over active assignments grouped by `COALESCE(assignment.currency_code, allowance.currency_code)` — one card per effective currency |
| Taxable / Non-Taxable | `COUNT` of definitions by `is_taxable` |

### Charts (`GET api/allowance-reports/charts`)

- **Monthly Allowance Trends (line)** — one series **per currency_code**: `SUM(payslip_items.amount)` where `type='allowance'` per `MONTH(payslips.pay_date)`, current year — this is *paid amounts*, from payslip items on **`paid`/`approved` payslips only** (same base filter as the payslip tab).
- **Amount by Type / by Department (bars)** — `SUM(employee_allowance.amount)` over *active assignments* grouped by definition name / employee department — *assigned* amounts, a different truth from the trend line. **One chart per effective currency** (`assignment.currency_code ?? allowance.currency_code`) so KES and USD bars never share an axis.
- **Taxable vs Non-Taxable pie** — `COUNT` of allowance definitions by `is_taxable` (definition counts, not amounts).

### Tables

- **Statistics by Type** (`by-type`) — every definition (LEFT JOIN active assignments): `COUNT(DISTINCT employee_id)`; `assigned_by_currency` renders **one line per effective currency** (assignments may override the type's currency, so a single sum would blend them); plus type/amount-or-percentage/currency/recurring/taxable/status.
- **Statistics by Department** (`by-department`) — per **dept × currency** row: distinct employees, assignment count, `SUM(amount)`, with a Currency column (a dept with two currencies appears twice).
- **All Employee Allowance Assignments** (`all-assignments`, server table) — filtered on `start_date BETWEEN` the range when picked (assignment start, not period overlap); Status pill derived live: `end_date NULL or future → 'Active'` else `'Expired'`. Columns include a truncated **Notes** cell (full text on hover).
- **Allowance Payslip Execution** (`payslip-execution`, server table) — `payslip_items` of `type='allowance'` joined to payslips + period name; **`paid`/`approved` payslips only**; current year by `pay_date` or a picked range.
- **Top Employees by Allowance Amount** (`top-employees`) — `SUM(amount)` over active assignments grouped by employee **× effective currency**; **top 10 per currency** with per-currency rank and a Currency column — no cross-currency ordering. (No date picker on the allowance version.)

## Tab 5 — Deduction Reports (`reports.deduction`)

A structural twin of the allowance tab with three swaps:

- **Pie + KPIs** use `is_pretax` → "Pre-tax"/"Post-tax" cards instead of taxable.
- **Payslip items** filtered `type='deduction'`; trend series palette shifted to reds.
- **Top Employees** (`top-employees`) **does** take a `DateRangePicker`: with both dates it filters `employee_deduction.start_date BETWEEN` the range; without them it falls back to active assignments. Same per-currency grouping and per-currency top-10 as the allowance tab.

Same multi-currency convention: every amount aggregate (KPI totals, by-type, by-department, top employees) is grouped per effective currency.

## Tab 6 — Salary Distribution (`reports.salary_distribution`)

Reads `employees.salary_1`/`currency_1`/`salary_2`/`currency_2` directly — **base salaries, not payslips** (except the monthly trend). Active employees (`status='active'`, `salary_1 > 0`) drive every stat except the all-employees table.

### KPI cards (`GET api/salary-distribution-reports/summary`)

`Total Employees` = all active employees; then **one Payroll + one Avg card per distinct `currency_1`** (`SUM`/`AVG(salary_1)` of `salary_1>0`), plus one `Payroll C2 (cur)` card per `currency_2` (`SUM(salary_2)`).

### Charts (`GET api/salary-distribution-reports/charts`)

- **Average Salary by Department** — per `currency_1`: `AVG(salary_1)` grouped by department (`Unassigned` bucket).
- **Salary Range Distribution** — fixed buckets `0–1K / 1K–3K / 3K–5K / 5K–10K / 10K–20K / 20K+` (`>= min, < max`), `COUNT(*)` per bucket per currency.
- **Payroll by Department pies** — one pie per `currency_1`: `SUM(salary_1)` share per department.
- **Employment Type & Gender pies** — headcounts, currency-agnostic (`Unknown` bucket for NULLs).
- **Monthly Payroll Cost Trend** — from `payslips`: `SUM(gross_pay)` and `SUM(net_pay)` per `MONTH(pay_date)` per `currency_code` — **`paid`/`approved` only**, matching the payslip tab's base filter.

### Tables

- **Salary Statistics by Department / Job Title / Employment Type** (`by-department`, `by-job-title`, `by-employment-type`) — identical aggregates per group **× currency**: `COUNT`, `MIN`, `MAX`, `AVG`, `SUM(salary_1)` over active employees with `salary_1>0`. Job-title sort is by total payroll desc; `Unspecified`/`Unknown` buckets for NULLs.
- **Top 10 Earners per Currency** (`top-earners`) — per `currency_1`: `total_compensation = salary_1 + SUM(employee_allowance.amount)` where the allowances are *active and in the same currency*; **top 10 per currency**, each with a per-currency `rank` and a Currency column — all currency groups are returned merged but never ranked against each other. Its date range is labeled **"Hired between"** — it slices `date_of_hire`, a cohort filter, not a payroll period (salary distribution is a current snapshot; there is no period dimension).
- **All Employee Salaries** (`all-employees`, server table) — **all statuses**, all salary levels; columns incl. both salary/currency slots, gender, **Hired** (`date_of_hire`), status. The date range is labeled **"Hired between"** and filters `employees.date_of_hire` — a cohort filter, not a payroll period.

## Audit Trail (`reports.audit_trail` — Account section)

`GET api/audit-logs` (server table, 25/page, default `created_at` desc) over the `audit_logs` table — the same rows every controller's `logAudit` writes throughout the system (HRM + POS + auth + modules).

- **Columns:** User (name + email + `via impersonation: X` when `impersonated_by` is set), Module pill, Action pill, Subject (`subject_name` + `subject_type`), Description.
- **Filters:** Module (26 options — employee through `auth`), Action (10 — created/updated/deleted/viewed/approved/rejected/downloaded/submitted/login/logout), plus a `DateRangePicker` on `created_at` (`from`/`to`). `user_id` is supported server-side but has no picker.
- **Search:** module, action, subject type/name, description, IP, and the user's name/email.
- **View Details modal:** user + impersonator, module, action, subject, IP, timestamp, description, and pretty-printed `old_values`/`new_values` JSON.
- **Export:** CSV `audit-trail` — user, impersonated-by, module, action, subject, description, IP, timestamp.
- **Tamper evidence (model-level):** every insert computes `prev_hash`/`row_hash` (`sha256(prev_hash ‖ canonical payload)`) in a `FOR UPDATE` transaction so concurrent writers serialize — the chain is **global across companies**. `php artisan audit:verify-chain` walks it and reports the first broken row; pre-chain rows count as `legacy`.
- **Scope:** `BelongsToCompany` with `branchScopeIncludesSharedRows=true` — branch-stamped rows stay restricted to their branch, but `branch_id NULL` rows (auth events, console/queue jobs, company-level writes) are **shared-visible** — an audit trail that silently drops whole event classes isn't one. Module *coverage* gaps (modules that write no audit rows) are tracked in each module's own doc.

## Permissions

| Endpoint prefix | Code |
|---|---|
| `api/payslip-reports/*` | `reports.payslips` |
| `api/leave-reports/*` | `reports.leave` |
| `api/weekly-plan-reports/*` | `reports.weekly_plan` |
| `api/allowance-reports/*` | `reports.allowance` |
| `api/deduction-reports/*` | `reports.deduction` |
| `api/salary-distribution-reports/*` | `reports.salary_distribution` |
| `api/audit-logs` | `reports.audit_trail` |

All are GET-only; `reports.manage` implies every one; sidebar needs only `reports.view`.

## Cross-page effects

| Page | Effect on reports |
|---|---|
| **Payslips** | every payslip-derived surface reads only `paid`/`approved` slips — drafts appear in no report; regenerate/delete reshapes KPIs, trends, and execution tables uniformly |
| **Payroll Periods** | period names surface in employee-details and payslip-execution joins; `nullOnDelete` makes those columns read `—` |
| **Allowances/Deductions** | definition edits re-derive by-type stats; assignment end-dates flip Active→Expired rows overnight; payslip-item snapshots are what the trend/execution views read (stale items stay counted) |
| **Leave Management** | approvals move requests between status series and feed top-users; balance allocations/adjustments feed the balance summary; the report's `remaining` mirrors the module's accessor formula |
| **Weekly Plans** | every status transition and change-log row lands here; `rejected` stat stays ~0 because plan rejection returns to draft |
| **Employees** | department/job-title/employment-type/gender/salary fields drive every salary-distribution cut; `status` and `date_of_hire` gate inclusion; the `Unassigned`/`Unknown`/`Unspecified` buckets come from NULLs here |
| **Every audited module** | feeds the audit trail; the doc-level chains break visibly if a row is deleted — `audit:verify-chain` catches tampering the page itself can't show |

## What this page does not do

- No date range on KPI cards or charts — "current year" is hardcoded everywhere; only the listed server tables take ranges.
- No drill-down — no row opens a payslip, employee, plan, or audit subject.
- No branch dimension — every number is company-wide regardless of the user's branch restriction or the context switcher.
- No scheduled report generation, email digests, or PDF export — CSV only, and only on tables.
- No caching — each tab fires 4–6 aggregate queries on mount; the salary-distribution charts loop per-currency per-range queries.
- No timesheets/attendance, meetings, deliveries, activities, documents, or advance-salary reports — payroll and planning data only.

## Findings & gaps

**None open.** All previously tracked items were resolved — the full list lives in [findings-tracker.md](findings-tracker.md).
