# Deductions

> The deduction *definitions* (what gets withheld and how it calculates)
> plus the *employee assignments* (who pays it, when, at what override) —
> everything payslip generation reads to build the deductions side of a
> payslip. A structural mirror of [allowances.md](allowances.md) with a
> few deliberate differences.

**Status:** draft
**Navigation:** Sidebar → Payroll & Compensation → Deduction
**Frontend:** `resources/js/modules/hrmbot/deduction/pages/DeductionPage.jsx`
(3 tabs), components `DeductionTable/Form`, `EmployeeDeductionTable/Form`,
`DeductionAnalytics`
**Backend:** `app/Http/Controllers/HRMbot/DeductionController.php`,
`EmployeeDeductionController.php`,
`app/Services/HRMbot/PayslipSyncService.php`,
`app/Models/HRMbot/{Deduction,EmployeeDeduction}.php`
**Permissions:** sidebar `deduction.view`; API `api/deductions →
@deduction` (GET `deduction.view` · POST `deduction.create` · PUT
`deduction.edit` · DELETE `deduction.delete`); assignment **mutations**
(`POST`/`PUT`/`DELETE`) require `deduction.assign`; assignment **GET** list
requires `deduction.view` or `deduction.assign`; `api/employee-deductions/employee/{id}`
also accepts `payslip.create` for payslip-form autoload; `api/deductions/search`
permission-free; `api/deductions/analytics` → `deduction.view`
**Scope:** `Deduction` is `BelongsToCompany` (company + branch,
shared-rows OFF). `EmployeeDeduction` is a **Pivot** model — manual
scoping via employee/deduction `company_id` joins +
`BranchScope::constrain`; `company_id`/`branch_id` session-stamped at
create.

---

## Purpose & Scope

**Purpose.** Define the catalog of withholdings (tax, pension, loans,
advances) and bind them to employees — the inputs payslip generation
consumes for the deductions column.

**In scope** — same three tabs as Allowances: **Deduction Types**,
**Employee Assignments**, **Analytics**; plus how assignments feed
payslips via auto-sync.

**Out of scope** — payslips ([payslips.md](payslips.md)), payroll periods
([payroll-periods.md](payroll-periods.md)), employees
([employees.md](employees.md)), allowances ([allowances.md](allowances.md)),
Deduction Reports tab (`deduction-reports/*`, `reports.deduction`).

## Differences from Allowances

Everything in [allowances.md](allowances.md) applies — identical page
structure, table columns, modal flow, scoping, permission shape, and
auto-sync — except:

| Aspect | Allowances | Deductions |
|---|---|---|
| Tax/recurrence flags | none (removed) | none (removed) |
| Recurrence fields | `recurrence_type` + `recurrence_months` on the assignment only (with end-date auto-compute) | none — `end_date` is a plain optional date |
| Audit module | `allowance` | `deduction` |
| Assign permission | `allowance.assign` | `deduction.assign` |

## Tab 1 · Deduction Types

`useServerTable('api/deductions', defaultSort: 'name asc')`. Columns:
Name · Code · Type (Fixed/Percentage pills) · Value (`{amount}
{currency}` or `{percentage}%`) · Currency · Employees
(`employee_deductions_count`) · Status · Actions (Assign to employees
→ `deduction.assign`; Edit → `deduction.edit`; Delete →
`deduction.delete`, confirm warns assignments are removed).

- **Search:** name/code/description · **Filters:** Status, Type ·
  **Export** (`deductions`): Name, Code, Type, Amount, Currency,
  Employees, Status.

### Definition form — the Deduction-only field set

Same Basic Information + Calculation sections (name, **per-company unique**
code, description, type, currency via `api/currencies/search`, amount
*or* percentage + calculation base), then a single Settings field: Status.

## Tab 2 · Employee Assignments

Same table (Employee + number · Deduction + code · Amount
override ?? default · Start · End · Notes · Edit/Remove under
`deduction.assign`), same search (employee number/name + deduction
name/code), same filters (BRANCH + EMPLOYEE + deduction async-select),
same export.

### Assignment form — no recurrence

Fields: Employee (`api/employees/search`, `TenantRule`) · Deduction
(`api/deductions/search` — autofills currency read-only, prefills amount
for `fixed` types) · Currency (read-only) · Amount Override · Start Date
· End Date (`minDate=start`, `after_or_equal` server-side — plain
picker, never disabled/auto-computed) · Notes.

### ⚠ Auto-sync — same as allowances

Create / update / delete on an assignment calls
`PayslipSyncService::syncForEmployee(employee_id)` → the employee's
**draft** payslips immediately rebuild their deduction items. Approved/
paid payslips are untouched.

## Tab 3 · Analytics

`GET api/deductions/analytics` on first visit (→ `deduction.view`),
all-time, company-scoped:

- **6 KPIs:** Total Types · Active · Assignments · Fixed · Percentage ·
  Pre-tax.
- **Monthly Deduction Trend** — `LineChart`, last 12 months by
  `coalesce(assignment.start_date, assignment.created_at)`, one series
  per currency, Σ `coalesce(assignment.amount, deduction.amount)`.
- **Pies:** Deduction Types Distribution (assignment counts per
  definition) · Currency Distribution.

## Cross-page effects

Identical to allowances: payslip generation/regenerate reads
assignments through the same three gates (period overlap, `status=
'active'` definition, currency match) with the same amount resolution
(override → fixed → % of `salary_1`); the payslip form autoloads via
`api/employee-deductions/employee/{id}`; employee delete cascades;
`api/self/deductions` exposes the employee's own list; `deduction-reports`
aggregates; `deduction` audit module rows on definition CRUD/view.

## Findings & gaps

**None open.** Resolved during the HRM pass: schema asymmetry (inert
`is_recurring`/`is_pretax` flags removed from the definition form);
inactive definitions leaking into pickers (search is active-only by
default); `deduction.assign` gating GET + `forEmployee`; `deduction.view`
unseeded; no `(employee, deduction)` overlap uniqueness; analytics trend
charting `created_at`; `forEmployee` silently returning `{data: []}` for
foreign-company employees (now 404); the `employee_deduction` pivot carried
`company_id`/`branch_id` but no `BelongsToCompany`, so route-bound
`update`/`destroy` resolved foreign-tenant rows — the trait is now applied
(`branchScopeIncludesSharedRows() = false`), making direct-id verbs 404
cross-tenant; `GET {id}` was a registered-but-missing `apiResource` method
(now implemented).

## Validation & error handling

Same shape as allowances:

- **Client:** name/code/status required; percentage 0–100; employee +
  deduction pickers required.
- **422:** `code` unique per company (`TenantRule::unique` + composite
  `(company_id, code)` index — the same code can exist in other
  tenants); enum violations (`type`,
  `calculation_base`, `status`); `end_date` before `start_date`;
  overlapping `(employee, deduction)` date range on store/update;
  `TenantRule` failures on `employee_id`/`deduction_id`.
- **403:** missing `deduction.*` verb code. Assignment mutations need
  `deduction.assign`; GET `api/employee-deductions*` accepts
  `deduction.view` or `deduction.assign`; `api/employee-deductions/employee/{id}`
  also accepts `payslip.create` for payslip-form autoload.
- **404:** foreign-company rows via route binding → generic failure
  toast.
- **Non-errors:** deletion always succeeds — assignments cascade, then
  every affected employee's draft payslips are re-synced; overlapping
  `(employee, deduction)` assignments are rejected with a 422.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/deductions` | types list + export (`search`, `status`, `type`, `currency_code`) |
| `GET api/deductions/search` | permission-free picker; **active-only by default**; `?include_inactive=1` to include inactive rows |
| `GET api/deductions/analytics` | Analytics tab (`deduction.view`) |
| `GET api/deductions/{id}` | label resolve; `viewed` audit |
| `POST` / `PUT` / `DELETE api/deductions{,/{id}}` | definition CRUD |
| `GET api/employee-deductions` | assignments list + export — `deduction.view` or `deduction.assign` |
| `GET api/employee-deductions/{id}` | single assignment (`employee.department` + `deduction` loaded); tenant-scoped binding — foreign-company ids 404 |
| `GET api/employee-deductions/employee/{id}` | per-employee (payslip autoload) — `deduction.view`, `deduction.assign`, or `payslip.create`; **404** on foreign-company employees |
| `POST` / `PUT` / `DELETE api/employee-deductions{,/{id}}` | assignment CRUD + draft-payslip auto-sync |
| `GET api/employees/search`, `api/employees/{id}` | employee picker |
| `GET api/currencies/search`, `api/currencies/{id}/lookup` | currency picker — resolve is a permission-free unaudited lookup |

## Related documents

- [allowances.md](allowances.md) — the structural twin (fuller detail on
  shared mechanics lives there)
- [payslips.md](payslips.md) — consumer of assignments
- [payroll-periods.md](payroll-periods.md) — inclusion window
- [employees.md](employees.md) — assignment target; delete cascade
- Audit Trail — `deduction` module entries (definition CRUD and assignment CRUD with `EmployeeDeduction` subject type)
