# Advance Salary

> The admin **review queue** for employee advance-salary requests —
> requests are submitted by employees through the self-service portal,
> and this page approves, rejects, or stalls them. Approval auto-creates
> a salary deduction for the requested month and posts a disbursement
> journal when Accounting is enabled.

**Status:** draft
**Navigation:** Sidebar → Payroll & Compensation → Advance Salary
**Frontend:**
`resources/js/modules/hrmbot/advance_salary/pages/AdvanceSalaryPage.jsx`,
`advanceSalaryStatus.jsx` (badge config)
**Backend:** `app/Http/Controllers/HRMbot/AdvanceSalaryRequestController.php`
(admin side) + `EmployeeSelfServiceController::storeAdvanceSalaryRequest`
(origin side), `app/Services/HRMbot/AdvanceSalaryService.php` (the shared
cap math + installment split used by **both** submit and approve),
`app/Models/HRMbot/AdvanceSalaryRequest.php`,
`app/Services/HRMbot/PayslipSyncService.php`
**Permissions:** sidebar `advance_salary.manage`; API
`api/advance-salary-requests → @advance_salary` (GET
`advance_salary.view`; there is still **no** admin create/edit — rows
are born in self-service and processed, never edited);
`…/approve`, `…/reject`, `…/stall`, and `DELETE …/{id}`
→ `advance_salary.approve` (no `advance_salary.delete` code exists —
queue cleanup is part of the processing grant). The page takes
`permissions` and gates all four process actions on
`advance_salary.approve` — View alone is open to any viewer.
**Scope:** `BelongsToCompany` (`company_id` + `branch_id`, shared-rows
ON — NULL-branch requests are company-level and visible to every
branch user, like payroll periods; `index` also honors
`BranchScope::applyContext`).

---

## Purpose & Scope

**Purpose.** Let payroll admins triage advance requests: see every
request with its month, amount and reason, then process each through
pending → approved / rejected / stalled.

**In scope**

- The status-tabbed list (counts, search, export)
- The View modal (read-only detail)
- The process modal — remarks + optional Pay From Account
- The **full lifecycle**: employee submission → review → approve
  side-effects (deduction, payslip sync, journal)

**Out of scope**

- The employee's submission form — self-service portal (`api/self/
  advance-salary`); documented here only as the origin of rows
- The auto-created deduction/assignment — [deductions.md](deductions.md)
- The payslip items it lands on — [payslips.md](payslips.md)
- Accounting journals — the Accounting module

## Lifecycle

```
  employee ──POST api/self/advance-salary──► PENDING ──┬── Approve ──► APPROVED
  (one open request per month,                          │    ├ creates ADVANCE_SALARY
   capped at available net salary)                      │    │   deduction + assignment
                                                      │    ├ syncs draft payslips
                          STALLED ◄── Stall ◄───────────┤    └ posts disbursement journal
                            │        (remarks optional) │
                            └── Stall again (remarks)   └── Reject ──► REJECTED
                                                                   (remarks required)
                            ├───── Approve ─────────► APPROVED
                            └───── Reject ──────────► REJECTED
```

- **pending** — awaits processing; all three actions + delete valid.
- **approved** — terminal; deductions + journal created; **not
  deletable** (the side-effects are live).
- **rejected** — terminal; remarks mandatory; deletable for queue
  cleanup.
- **stalled** — a hold *with a note*; approve/reject still work on it
  (the server accepts `pending` and `stalled`), and re-stalling updates
  the note. Nothing forces the reviewer to unstall first.

## List page

Header: "Advance Salary Requests — Review and manage employee advance
salary requests." No Add button — rows are born in self-service.

`useServerTable('api/advance-salary-requests', defaultSort:
'created_at desc')` with `baseParams.status = activeTab` (`all` sends
none — the API also accepts comma-separated statuses → `whereIn`).

### Tabs & counts

All · Pending · Approved · Rejected · Stalled — badges from
`status_counts` in the index response (computed on the filtered query
**before** the status param applies, so counts reflect the current
search/employee filter).

### Columns

| Column | Render |
|---|---|
| Employee | avatar initial + name + employee_number |
| Amount | `formatCurrency(amount, currency_code)` |
| Month | `requested_month` (`Y-m`) → "March 2025" |
| Reason | truncated (mobile-hidden) |
| Status | badge: amber Pending · green Approved · red Rejected · blue Stalled |
| Requested | `formatDateTime(created_at)` (mobile-hidden) |
| Actions | menu below |

### Search / export

- **Search:** employee number, first/last/**full** name (CONCAT),
  `reason`, `requested_month` (`"2025-03"` matches).
- **API filters:** `employee_id`, `status` (single or CSV).
- **Export** (`advance-salary-requests`): Employee, Employee #, Amount
  `{amt cur}`, Month, Reason, Status, Requested At.

### Row actions

| Action | Rows | Server gate |
|---|---|---|
| View | all | opens the modal with row data, then **fetches `GET /{id}`** — writes the `viewed` audit and refreshes to the latest state |
| Approve | `pending` **and `stalled`**, `advance_salary.approve` | accepts both statuses |
| Reject | same | same |
| Stall | same | re-stall updates remarks |
| Delete | any non-`approved` row, `advance_salary.approve` | `approved` → 422 (live deductions); audited `deleted` inside the transaction |

View-only users (`advance_salary.view` alone) see just the View menu —
the process + delete actions never render without
`advance_salary.approve`.

## The process modal

One modal drives all three actions (title: "Process" on either
reviewable status). Shows employee, amount, month, reason recap.

- **Pay From Account** — shown on both reviewable statuses when the
  Accounting module is enabled *and* payment accounts exist
  (`accounting/api/payment-accounts`); default option "Default cash
  account" (= null). Footer note: *"The disbursement posts Dr Employee
  Advances / Cr this account."*
- **Admin Remarks** — free text; **required for Reject** (client checks
  `.trim()` + server `required`); optional for Approve; **pre-filled
  with existing remarks** for Stall (update-the-note semantics).
- Buttons: Approve (green) · Stall (blue) · Reject (red) · Cancel — all
  visible regardless of which action opened the modal.

## Where requests come from (self-service origin)

`POST api/self/advance-salary` — the linked employee submits
`{amount, currency_code, reason ≤500, requested_month 'Y-m',
installments 1–12}`:

- **One open request per month** — an existing `pending` *or* `stalled`
  request for the same `requested_month` → 422 *"You already have a
  pending advance salary request for this month."* (approved/rejected
  don't block a new try).
- **Repayment installments** — `installments` spreads the deduction
  over that many consecutive months (default 1 = deduct in full).
  Approving creates one `EmployeeDeduction` per installment, each
  bound to its month's covering payroll period.
- **Cap = available net salary** for the requested month+currency —
  applied to the **per-installment amount** (that's the monthly burden
  the cap exists to bound):
  - If a payslip exists in a period overlapping the month whose
    `currency_code`/`currency_code_2` matches → cap = that payslip's
    `net_pay{_2}` − Σ advance deductions already landing in the month.
  - Otherwise → estimated net = matching `salary_{1|2}` + active
    allowances − active deductions (date-overlapping the month, matching
    currency) − Σ advance deductions landing in the month.
  - Over-cap → 422 naming both amounts.
- Creates the row `status: pending`, company-stamped; `branch_id` from
  the session if present, else NULL — company-level rows are shared:
  every branch-restricted reviewer in the company can still see and
  process them (shared-rows ON).

## Approve — what actually happens

**Before** the transaction two gates run:

1. `resolvePeriodForMonth` maps each installment month (starting at
   `requested_month`, consecutive months) to the **active payroll
   period covering that month's last day** in the employee's branch
   scope (company-level NULL-branch periods included). Any miss →
   **422** *"No active payroll period covers {month} (installment i of
   n). Create one before approving this advance."* — so a request can
   be *submitted* for a period-less future month but can't be
   *approved* until every installment's period exists and is active.
2. **The cap re-check runs again here** — the same available-net-salary
   computation as submission, against *current* salary/assignment data:
   the per-installment amount must fit the requested month's available
   net → **422** *"The monthly installment ({x} {cur}) exceeds the
   employee's available net salary for {month} ({y} {cur})…"*. Salary
   or assignment changes between submit and approve can no longer let
   an unaffordable advance through.

Inside one `DB::transaction`:

1. `status → approved`, remarks, optional `payment_account_id`
   (validated — with no Accounting module, **only null passes**),
   `processed_by` + `processed_at` stamped.
2. **`createDeductionForAdvance`:**
   - `Deduction::firstOrCreate({company_id, code: 'ADVANCE_SALARY'})` —
     creates a fixed, `amount: 0`, `basic_salary`-base, active
     deduction named "Advance Salary" in the request's currency.
     `deductions.code` is unique **per company** (`{company_id, code}`
     composite), so each tenant gets its own `ADVANCE_SALARY` row.
   - **`EmployeeDeduction::create` once per installment** — `amount` =
     the split share (equal parts; the last absorbs rounding),
     `currency` = request currency, `start_date`/`end_date` =
     **its installment month's resolved period dates**, `notes` =
     `"Advance salary request #ID - {reason}"` (+ `"(installment i/n)"`
     when n > 1). Each period window means an installment lands on
     exactly that period's payslips — never on two slips at once.
3. `PayslipSyncService::syncForEmployee` — the new assignments rebuild
   the employee's **draft** payslips in each resolved period (it does
   nothing to approved/paid slips, and silently drops if the currency
   matches neither payslip currency).
4. `AccountingPoster::postAdvanceSalaryDisbursement` — Dr Employee
   Advances / Cr payment account (no-op without the module).
5. Audit `approved` — **inside** the transaction.

The self-service submit (`api/self/advance-salary`) audits too — the
request row + `advance_salary` `created` audit commit in one transaction,
so every pending request in the approval queue carries the trail of who
pushed it.

**Reject** (no transaction — update + audit): `status → rejected`,
remarks required, `processed_by` + `processed_at` stamped. **Stall**:
`status → stalled`, remarks kept-or-replaced, `processed_by` stamped
(no `processed_at`), audited as `updated` with description *"Stalled
advance salary request"*. Both columns are generically named — they
record the last actor to *process* the request (approve, reject, or
stall), which is exactly what the View modal's "Processed By" label
shows via the `processor` relation.

## Cross-page effects

| Where | Effect |
|---|---|
| **Deductions page** | the `ADVANCE_SALARY` definition appears on first approval; every approval adds one EmployeeDeduction row **per installment** to the Assignments tab |
| **Payslips** | approved advances become deduction items on overlapping **draft** payslips via auto-sync; paid/approved slips unchanged |
| **Employee self-service** | `api/self/advance-salary` (list own + submit) — the request's entire origin |
| **Accounting** | disbursement journal on approve; Pay From Account picker only with the module |
| **Employees** | `employee_id` cascade — deleting an employee deletes their request history |
| **Audit Trail** | `advance_salary` module: `viewed` (fires — the View modal fetches `show()`), `approved`, `rejected`, `updated` (stall), `deleted` |
| **Reports/Dashboard** | payslip deduction totals shift once the sync lands |

## Findings & gaps

None open.

## Validation & error handling

### Client-side guards

| Guard | Behavior |
|---|---|
| Reject with empty remarks | `toast.error('A reason is required to reject the request')` — no request sent |

### 422

| Trigger | Message |
|---|---|
| Approve a `approved`/`rejected` request | "Only pending or stalled requests can be approved." |
| Approve when no active period covers `requested_month` | "No active payroll period covers {month}. Create one before approving this advance." |
| Approve when no active period covers a later installment month | "No active payroll period covers {month} (installment i of n). Create one before approving this advance." |
| Approve when the installment exceeds current available net | "The monthly installment (x CUR) exceeds the employee's available net salary for {month} (y CUR)…" |
| `installments` outside 1–12 / non-integer | "The installments field must be between 1 and 12." |
| (self-service) installment over the net-salary cap | "The monthly installment (x CUR) exceeds your available net salary for this month (y CUR)…" |
| Reject a `approved`/`rejected` request | "Only pending or stalled requests can be rejected." |
| Stall an `approved`/`rejected` request | "Only pending or stalled requests can be stalled." |
| Delete an `approved` request | "Approved requests cannot be deleted — their deductions are live on payslips." |
| Reject without `admin_remarks` | "The admin remarks field is required." |
| `payment_account_id` non-null w/o Accounting, or inactive/foreign account | "The selected payment account id is invalid." |
| (self-service) duplicate month open request | "You already have a pending advance salary request for this month." |
| (self-service) bad `Y-m` / missing fields | validation messages |

### 403 / 404 / 500

| Trigger | Message |
|---|---|
| Actions without `advance_salary.approve` | generic 403 (buttons still render) |
| Foreign-company request | 404 binding |

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/advance-salary-requests` | list + `status_counts` + export (`search`, `employee_id`, `status` CSV; sort: `employee`, `amount`, `requested_month`, `status`, `created_at`) |
| `GET api/advance-salary-requests/{id}` | detail — fetched by the View modal; writes the `viewed` audit |
| `POST api/advance-salary-requests/{id}/approve` | approve + deduction + sync + journal (`advance_salary.approve`) |
| `POST api/advance-salary-requests/{id}/reject` | reject w/ remarks |
| `POST api/advance-salary-requests/{id}/stall` | stall/re-stall w/ optional remarks |
| `DELETE api/advance-salary-requests/{id}` | delete non-approved requests (`advance_salary.approve`) |
| `GET accounting/api/payment-accounts` | Pay From Account picker (Accounting only) |
| `GET` / `POST api/self/advance-salary` | employee's own list + submission — the row factory |

## Related documents

- [deductions.md](deductions.md) — where the auto-created
  `ADVANCE_SALARY` definition + assignments live
- [payslips.md](payslips.md) — where the deduction items land (drafts)
- [employees.md](employees.md) — requester records; self-service link
- [payroll-periods.md](payroll-periods.md) — the month window resolves
  against period dates at sync time
- Audit Trail — `advance_salary` module entries
