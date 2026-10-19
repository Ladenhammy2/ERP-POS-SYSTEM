# Allowances

> The allowance *definitions* (what an allowance is, how it calculates)
> plus the *employee assignments* (who gets it, when, and at what
> override) — everything payslip generation reads to build the earnings
> side of a payslip. Includes the built-in Analytics tab.

**Status:** draft
**Navigation:** Sidebar → Payroll & Compensation → Allowance
**Frontend:** `resources/js/modules/hrmbot/allowance/pages/AllowancePage.jsx`
(3 tabs), components `AllowanceTable/Form`, `EmployeeAllowanceTable/Form`,
`AllowanceAnalytics`
**Backend:** `app/Http/Controllers/HRMbot/AllowanceController.php`,
`EmployeeAllowanceController.php`,
`app/Services/HRMbot/PayslipSyncService.php`,
`app/Models/HRMbot/{Allowance,EmployeeAllowance}.php`
**Permissions:** sidebar `allowance.view`; API `api/allowances →
@allowance` (verb map: GET `allowance.view` · POST `allowance.create` ·
PUT `allowance.edit` · DELETE `allowance.delete`); assignment **mutations**
(`POST`/`PUT`/`DELETE`) require `allowance.assign`; assignment **GET** list
requires `allowance.view` or `allowance.assign`; `api/employee-allowances/employee/{id}`
also accepts `payslip.create` so the payslip form can autoload; `api/allowances/search`
permission-free; `api/allowances/analytics` → `allowance.view`
**Scope:** `Allowance` is `BelongsToCompany` (company + branch,
shared-rows OFF — branch-owned). `EmployeeAllowance` is a **Pivot** model
with no trait — scoping is manual: index joins employees+allowances on
`company_id` and applies `BranchScope::constrain` on both
`employees.branch_id` and `employee_allowance.branch_id`;
`company_id`/`branch_id` are session-stamped at create.

---

## Purpose & Scope

**Purpose.** Define the catalog of earnings beyond basic salary (housing,
transport, bonuses) and bind them to employees with optional per-person
amount/currency/date overrides — the inputs payslip generation consumes.

**In scope**

- **Allowance Types tab** — definition list, create/edit/delete, filters
- **Employee Assignments tab** — who-gets-what table, assign/edit/remove
- **Analytics tab** — KPIs, per-currency cards, monthly trend, pies
- How assignments feed payslips (auto-sync on every mutation)

**Out of scope**

- The payslips produced — [payslips.md](payslips.md)
- Payroll periods that bound assignment windows — [payroll-periods.md](payroll-periods.md)
- Employees — [employees.md](employees.md); Deductions — [deductions.md](deductions.md)
- Allowance Reports tab (deeper `allowance-reports/*` aggregates)

## Page layout — three tabs

Header: **"Allowance Management — Manage allowance types and assign
them to employees."** Tabs: *Allowance Types* · *Employee Assignments* ·
*Analytics*. The form modal title is driven by the active tab
("Add/Edit Allowance" vs "Assign/Edit Assignment") — **the modal you get
depends on which tab is focused**, including when the *Assign to
employees* row action jumps you to the assignments tab first.

## Tab 1 · Allowance Types

`useServerTable('api/allowances', defaultSort: 'name asc')`.

### Columns

| Column | Source | Sortable | Render |
|---|---|---|---|
| Name | `name` | ✔ | plain |
| Code | `code` | ✔ | plain |
| Type | `type` | ✔ | blue `Fixed` / purple `Percentage` pill |
| Value | `amount`/`percentage` | ✔ | `fixed` → `{amount} {currency}`; `percentage` → `{percentage}%` |
| Currency | `currency_code` | ✔ | code |
| Employees | `employee_allowances_count` | ✔ | `withCount` of assignments |
| Status | `status` | ✔ | green/red pill |
| Actions | menu | — | below |

### Search / filters / export

- **Search:** `name`, `code`, `description`.
- **Filters:** Status, Type (fixed/percentage). API additionally accepts
  `currency_code` (UI doesn't expose it).
- **Export** (`allowances`): Name, Code, Type, Amount (fixed→amount,
  percentage→percentage), Currency, Employees, Status.

### Row actions

| Action | Gate | Effect |
|---|---|---|
| Assign to employees | `allowance.assign` | jumps to Assignments tab **and opens the assignment modal pre-filled** with this allowance + its currency |
| Edit | `allowance.edit` | modal pre-filled (row data — no fetch) |
| Delete | `allowance.delete` | confirm: *"Employee assignments will also be removed; draft payslips for every affected employee are re-synced automatically"* → `DELETE` |

### Definition form (`Add/Edit Allowance`)

| Field | Required | Rules |
|---|---|---|
| Name | ✔ | `max:255` |
| Code | ✔ | `max:50`, **unique within the company** (`TenantRule::unique` + composite `(company_id, code)` index) |
| Description | — | textarea |
| Type | ✔ | `fixed` / `percentage` — swaps the value field |
| Currency | ✔ | `AsyncSelect` on permission-free `api/currencies/search`; `size:3` |
| Amount | shown when `fixed` | `numeric ≥ 0`; submit coerces `percentage→0` |
| Percentage | shown when `percentage` | `numeric 0–100`; submit coerces `amount→0` |
| Calculation Base | shown when `percentage` | `basic_salary` → `salary_1` · `gross_salary` → `salary_1` + fixed/override/percentage-on-basic allowances resolved in the same populate (percentage-on-gross items never feed the base) |
| Status | ✔ | `active`/`inactive` — inactive definitions are skipped by generation/regenerate and the assignment picker is active-only |

## Tab 2 · Employee Assignments

`useServerTable('api/employee-allowances', defaultSort:
'created_at desc')`.

### Columns

| Column | Sortable | Render |
|---|---|---|
| Employee | ✔ (by last name) | name + employee_number subline |
| Allowance | ✔ (by name) | name + code subline |
| Amount | ✔ | `assignment.amount ?? allowance.amount` + `assignment.currency ?: allowance.currency` |
| Start Date | ✔ | `—` when null |
| End Date | ✔ | `—` when null |
| Notes | — | truncated, hidden on mobile |
| Actions | — | Edit / Remove — **both `allowance.assign`** |

### Search / filters / export

- **Search:** employee number, first/last name, allowance name + code.
- **Filters:** `BRANCH_FILTER` (employee branch), `EMPLOYEE_FILTER`,
  Allowance (async `api/allowances/search`).
- **Export** (`employee-allowances`): Employee, Employee #, Allowance,
  Amount (override ?? default), Currency (override ?: default),
  Start, End.

### Assignment form (`Assign Allowance`)

| Field | Required | Rules |
|---|---|---|
| Employee | ✔ | `api/employees/search`; `TenantRule::exists('employees')` |
| Allowance | ✔ | `api/allowances/search`; `TenantRule::exists('allowances')`. Selecting autofills currency (read-only) and prefills `amount` **only when the allowance is `fixed`** |
| Currency | read-only | auto from allowance; `size:3` |
| Amount Override | — | `numeric ≥ 0`; blank → definition's amount/percentage logic |
| Start Date | — | `date` |
| End Date | — | `date ≥ start_date`; **disabled** under `fixed_period` (auto-computed = start + months); `minDate = start` |
| Recurrence Type | — | `forever` (server nulls end_date+months) / `fixed_period` |
| Duration (months) | `fixed_period` | `integer ≥ 1` — server re-derives `end_date` when blank |
| Notes | — | textarea |

### ⚠ Auto-sync — the headline behavior

Every assignment **create / update / delete** calls
`PayslipSyncService::syncForEmployee(employee_id)` → that employee's
**draft** payslips immediately rebuild their allowance items (approved/
paid are untouched). Editing an assignment live-rewrites open drafts —
no manual Regenerate needed. Assignment mutations need `allowance.assign`;
assignment GET list needs `allowance.view` or `allowance.assign`; the
payslip-form autoload of `forEmployee` also accepts `payslip.create`.

## Tab 3 · Analytics

Fetched lazily on first visit of the tab: `GET api/allowances/analytics`
(→ `allowance.view`). All-time, no date filter; company-scoped by join.

- **KPIs (9):** Total Types · Active · Assignments · Fixed · Percentage ·
  Recurring · Total Amount Summary (Σ `assignment_totals` across
  currencies — a raw cross-currency sum) · Employees with Allowances ·
  Total Allowance Records.
- **Records by Currency** cards — assignment counts per resolved
  currency (`assignment.currency ?: allowance.currency`).
- **Monthly Allowance Trend** — `LineChart`, last 12 months, one series
  per currency; **amounts are `Σ coalesce(assignment.amount,
  allowance.amount)` grouped by `coalesce(assignment.start_date,
  assignment.created_at)` month** — i.e. the assignment's effective start
  month (fallback to creation date when no start is set).
- **Pies:** Allowance Types Distribution (assignment counts per
  definition name) · Currency Distribution (record counts).

## Cross-page effects

| Where | Effect |
|---|---|
| **Payslips** | generation/regenerate reads assignments: period-overlap window + `status='active'` definition + currency-match gate + amount resolution (override → fixed → % of `salary_1`). Every assignment mutation auto-resyncs drafts via `syncForEmployee` |
| **Payslip form** | `api/employee-allowances/employee/{id}` feeds the autoloaded items (period-overlap + currency filtered client-side) |
| **Employees** | delete cascades assignments (`employee_allowance.employee_id` → `cascadeOnDelete`) |
| **Departments** | assignment rows join `employee.department` for display |
| **Self-service** | `api/self/allowances` shows the employee their own assignments |
| **Reports** | `api/allowance-reports/*` (`reports.allowance`) aggregates the same tables |
| **Dashboard** | payslip gross/allowance KPIs flow downstream of what lands on slips |
| **Audit Trail** | `allowance` module rows on definition `created/updated/deleted/viewed` and on assignment `created/updated/deleted` (`EmployeeAllowance` subject type, description names employee + allowance) |

## Findings & gaps

**None open.** Resolved during the HRM pass: inactive definitions leaked
into pickers; stored-but-inert `is_taxable`/`is_recurring`/recurrence
fields on the definition; assignment mutations unaudited; definition
delete leaving stale draft payslip items; `allowance.assign` gating GET +
`forEmployee`; `allowance.view` unseeded; no `(employee, allowance)`
overlap uniqueness; analytics trend charting `created_at`; currency label
resolve needing `currencies.manage` (now a permission-free
`api/currencies/{code}/lookup`); `forEmployee` silently returning
`{data: []}` for foreign-company employees (now 404); the `employee_allowance`
pivot carried `company_id`/`branch_id` but no `BelongsToCompany`, so
route-bound `update`/`destroy` resolved foreign-tenant rows — the trait is
now applied (`branchScopeIncludesSharedRows() = false`), making direct-id
verbs 404 cross-tenant; `GET {id}` was a registered-but-missing `apiResource`
method (now implemented).

## Validation & error handling

### Client-side guards

| Guard | Behavior |
|---|---|
| Name, Code, Status | `required` |
| `percentage` outside 0–100 | input `min`/`max` |
| Assignment Employee/Allowance unset | `AsyncSelect` required |

### 422 / 403 / 404

| Trigger | Message |
|---|---|
| `code` duplicate within the company | "The code has already been taken." |
| `type`, `calculation_base`, `status` outside enums | "The selected … is invalid." |
| `end_date` before `start_date` | "The end date field must be a date after or equal to start date." |
| Overlapping `(employee, allowance)` date range on store/update | "This employee already has an overlapping allowance assignment." |
| `employee_id`/`allowance_id` foreign company or missing | "The selected … is invalid." |
| `POST`/`PUT`/`DELETE` `api/employee-allowances*` without `allowance.assign` | generic 403 |
| `GET` `api/employee-allowances` without `allowance.view` or `allowance.assign` | generic 403 |
| `GET` `api/employee-allowances/employee/{id}` without `allowance.view`, `allowance.assign`, or `payslip.create` | generic 403 |
| Definition/assignment of another company | 404 binding → "Failed to save/delete" toast |

### Non-error behaviors

- Deleting a definition succeeds regardless of assignment count —
  the cascade removes `employee_allowance` rows, then every affected
  employee's draft payslips are re-synced so the allowance snapshot
  items disappear immediately.
- Duplicate `(employee, allowance)` assignments with overlapping date
  ranges are rejected with a 422.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/allowances` | types list + export (`search`, `status`, `type`, `currency_code`; sort: `name, code, type, amount, currency_code, employee_allowances_count, status, created_at`) |
| `GET api/allowances/search` | permission-free picker (name/code, ≤100); **active-only by default**; `?include_inactive=1` to include inactive rows |
| `GET api/allowances/analytics` | Analytics tab (`allowance.view`) |
| `GET api/allowances/{id}` | label resolve; `viewed` audit |
| `POST` / `PUT` / `DELETE api/allowances{,/{id}}` | definition CRUD |
| `GET api/employee-allowances` | assignments list + export (`search`, `employee_id`, `allowance_id`; sorts incl. employee last name, allowance name) — `allowance.view` or `allowance.assign` |
| `GET api/employee-allowances/{id}` | single assignment (`employee.department` + `allowance` loaded); tenant-scoped binding — foreign-company ids 404 |
| `GET api/employee-allowances/employee/{id}` | per-employee assignments (payslip form autoload) — `allowance.view`, `allowance.assign`, or `payslip.create`; **404** on foreign-company employees |
| `POST` / `PUT` / `DELETE api/employee-allowances{,/{id}}` | assignment CRUD + **draft-payslip auto-sync** |
| `GET api/employees/search`, `api/employees/{id}` | employee picker |
| `GET api/currencies/search`, `api/currencies/{id}/lookup` | currency picker — resolve is a permission-free unaudited lookup |

## Related documents

- [deductions.md](deductions.md) — mirrored twin (the deductions side)
- [payslips.md](payslips.md) — the consumer of assignments
- [payroll-periods.md](payroll-periods.md) — the inclusion window
- [employees.md](employees.md) — assignment target; delete cascade
- [departments.md](departments.md) — shown on assignment rows
- Audit Trail — `allowance` module entries (definitions only)
