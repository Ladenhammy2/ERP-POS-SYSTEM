# Leave Management

> The complete leave workflow in one page — **Leave Types** (the
> catalog), **Leave Balances** (per-employee/year entitlement with
> allocated − used − pending math), **Leave Requests** (submit → approve
> → auto-deduct), and **Analytics**. Employee submissions also arrive
> through the self-service portal.

**Status:** draft
**Navigation:** Sidebar → Attendance & Leave → Leave
**Frontend:**
`resources/js/modules/hrmbot/leave/pages/LeavePage.jsx` (4 tabs),
components `LeaveTypeTable/Form`, `LeaveBalanceTable/Form`,
`LeaveRequestTable/Form`, `LeaveAnalytics`
**Backend:** `app/Http/Controllers/HRMbot/LeaveTypeController.php`,
`LeaveBalanceController.php`, `LeaveRequestController.php`;
`app/Models/HRMbot/{LeaveType,LeaveBalance,LeaveRequest}.php`;
`EmployeeSelfServiceController::storeLeaveRequest` (employee origin);
`EmployeeObserver` (auto-seeds balances on employee create)
**Permissions:** sidebar `leave.view`; seeded codes `leave.manage`,
`leave.view`, `leave.create`, `leave.edit`, `leave.delete`,
`leave.assign`, `leave.request`, `leave.approve`. `leave.manage`
implies every `leave.*` code (it's not exact-match), so a manage grant
still covers view/submit/approve/assign.
**Scope:** all three models are `BelongsToCompany` (`company_id` +
`branch_id` — stamped from the **employee's** branch on every create,
not the session branch; shared-rows ON — a branch-less employee's
balances/requests are company-level rows visible to every branch);
`index` endpoints honor `BranchScope::applyContext`;
`BranchScope::constrain` via `BRANCH_FILTER` on employee branch.

---

## Purpose & Scope

**Purpose.** Define what kinds of leave exist, hand out yearly
entitlements per employee, and run the request→decision workflow that
deducts days automatically on approval.

**In scope**

- Leave Types tab — catalog CRUD
- Leave Balances tab — single + bulk allocation, the day math
- Leave Requests tab — submission, balance pre-checks, approve/reject
- Analytics tab — KPIs, monthly trend, distributions

**Out of scope**

- Employee self-service submission (`api/self/leave-*`) — the origin
  surface only, documented for its rules
- Leave Reports tab (`api/leave-reports/*`, `reports.leave`)
- Attendance — separate module
- Employees — [employees.md](employees.md)

## Permission map — the real gates

The middleware mixes verb-mapped and literal codes; the frontend
assumes a simpler split. What actually governs each surface:

| Surface | Middleware rule | UI assumes |
|---|---|---|
| `api/leave-types*` | `@leave` → `.view/.create/.edit/.delete` | `.create` button, `.edit`/`.delete` actions ✓ |
| `api/leave-types/search` | free | pickers everywhere |
| `GET api/leave-balances/employee/{x}` | `leave.assign` **or** `leave.request` **or** `leave.view` | the request form's balance check works for requesters too |
| `GET api/leave-balances{,/{x}}` | `leave.assign` **or** `leave.view` | Balances tab list |
| `POST/PUT/DELETE api/leave-balances*`, `/bulk-allocate` | `leave.assign` | `.assign` ✓ |
| `GET api/leave-requests{,/{x}}` incl. `/analytics` | `leave.view` | Requests tab + Analytics tab |
| `POST api/leave-requests` | `leave.request` | `.request` New Request ✓ |
| `PUT/DELETE api/leave-requests/{x}` | `leave.manage` | Edit/Delete now gated `.manage` ✓ |
| `…/approve`, `…/reject`, `…/cancel` | `leave.approve` | `.approve` ✓ |

A `leave.view`-only user opens the sidebar entry and reads all four
tabs; `leave.request` submits (the admin form's balance check accepts
it); `leave.manage` edits/deletes non-approved requests and still
implies `.view`; `leave.assign` writes balances; `leave.approve`
approves/rejects and cancels approvals (cancel is a decision action).

## Tab 1 · Leave Types

`useServerTable('api/leave-types', defaultSort: 'name asc')`.

### Columns

| Column | Sortable | Render |
|---|---|---|
| Name | ✔ | plain |
| Code | ✔ | plain — **unique within the company** (`TenantRule::unique` + composite `(company_id, code)` index) |
| Default Days | ✔ | 1-dp number |
| Paid | — | green Yes / grey No (`is_paid`) |
| Carry Forward | — | blue Yes / grey No (`is_carry_forward`) |
| Requests | ✔ | `leave_requests_count` (all statuses) |
| Status | ✔ | green/red pill |
| Actions | — | Edit (`leave.edit`) · Delete (`leave.delete`) |

- **Search:** name, code, description, **status text**.
- **Filters:** Status · Paid (Yes/No) · Carry Forward (Allowed/Not).
- **Export** (`leave-types`): Name, Code, Default Days, Paid, Carry
  Forward, Requests, Status.
- **Delete** is blocked when the type has **any requests**
  (`leave_requests_count > 0` — the action hides in the menu, and the
  server 422s: *"Cannot delete "X" — N leave request(s) exist. Set the
  type inactive instead."* — the count includes **soft-deleted**
  requests, since the `leave_type_id` FK cascade would hard-delete
  that preserved history too). With zero requests the delete proceeds and
  cascade-removes the type's balances (`leave_balances.leave_type_id`
  `cascadeOnDelete`) — a balance without requests holds no usage
  history, so the remaining cascade is safe. Requests can never be
  cascade-deleted: approved rows drive `used_days` math and the
  attendance engine's `ON_LEAVE` marking.

### Type form

Name ✔ · Code ✔ (per-company unique, `max:50`) · Description · Default Days
(`numeric ≥ 0`, 0.5-step UI) · Status (active/inactive) · Paid Leave
checkbox (default on) · Carry Forward checkbox (default off).

**What the flags do:** `default_days` feeds manual + bulk allocation
(blank → this value). **`is_paid`** — when OFF, approved requests of
this type deduct a prorated slice of basic salary on draft payslips:
daily rate = `salary ÷ the period's working days` (see *Day counting*
below — taking every scheduled day off forfeits the full period
salary), one `Unpaid leave — {type} (N day(s))` deduction item
per unpaid type **per payslip currency** (`salary_1`→`currency_1`,
`salary_2`→`currency_2`, each capped at that salary). Half-day requests
prorate by their `total_days`/span ratio. Recomputed on every draft
sync (generate, regenerate, assignment sync, leave approval); payslips
without a period have no window and skip it. **`is_carry_forward`** —
when ON, new balances (single Allocate with blank Carried Forward, and
Bulk Allocate) auto-fill `carried_forward_days` from the prior-year
balance's `remaining_days` (allocated − used + carried, clamped ≥ 0);
pending requests don't reduce what carries since they still owe the
prior year's bucket. **`status=inactive`** retires the type from *new*
work: it drops out of every creation picker (`api/leave-types/search`
defaults to `status='active'`; table filters pass
`?include_inactive=1` so history stays filterable), and the server
422s a **new** request or **new** balance on it. Existing
requests/balances stay fully functional — a pending request on an
inactive type can still be edited (the current type is grandfathered;
switching to another type requires an active one), approved, rejected,
and read.

## Tab 2 · Leave Balances

`useServerTable('api/leave-balances', defaultSort: 'year desc')`.
One row per `(employee × leave type × year)` — enforced by a real
`UNIQUE(employee_id, leave_type_id, year)` index.

### The day math (model accessors)

```
remaining_days  = allocated_days − used_days + carried_forward_days
pending_days    = Σ total_days of PENDING requests for this
                  employee + type where YEAR(start_date) = this year
available_days  = remaining_days − pending_days   ← the requestable pool
```

`pending_days` is injected by a DB subquery in the list; `available_days`
is what submission and approval validate against.

### Columns

Employee (+number) · Leave Type · Year · Allocated · Used · **Pending**
(amber when >0) · **Remaining** (green/red) · **Available** (bold
indigo/red) · Carried Forward (mobile-hidden) · Actions (Edit/Remove —
both `leave.assign`; **Remove hides** when `live_requests_count` —
pending + approved requests on the same triple — is non-zero).

- **Search:** employee number/name/full name, type name/code, `year`.
- **Filters:** BRANCH_FILTER (employee branch) · EMPLOYEE_FILTER ·
  Leave Type async.
- **Export** (`leave-balances`): Employee, Employee #, Type, Year,
  Allocated, Used, Pending, Remaining, Available, Carried Forward.

### Allocate Balance (single)

Employee (`api/employees/search`, TenantRule) · Leave Type
(`api/leave-types/search` — selecting **prefills Allocated Days** from
`default_days`) · Year (2000–2100) · Allocated Days (`numeric ≥ 0`;
blank → type default) · Carried Forward (`numeric ≥ 0`; blank →
auto-filled from the prior year's remaining when the type allows
carry-forward, else 0).

Server: `409` if the (employee, type, year) row exists — on create **or**
when an edit re-points onto an existing triple; `422` when the leave
type is inactive (edits that keep the current inactive type are
grandfathered — only switching to another type must land on an active
one); `422` when an edit re-points (employee, type, year) while pending
or approved requests rely on the triple — day edits stay free; `422`
when deleting while live requests exist (rejected/cancelled/trashed
don't count). Every create stamps `branch_id` from the employee's
branch. Audited `created`/`updated`/`deleted` under module
`leave_balance` (all three write+audit pairs transaction-wrapped).

### Bulk Allocate

Header button (`leave.assign`) → year modal →
`POST api/leave-balances/bulk-allocate`:

- All **active** employees × all **active** leave types, in one
  transaction — `allocated_days = type.default_days`, `used = 0`,
  `carried_forward_days` auto-filled from the prior year's remaining
  when the type allows carry-forward (else 0).
- Existing triples **skipped**, never overwritten → toast
  *"Bulk allocation complete: N balance(s) created, M already existed
  (skipped) for year Y."*
- 422s when no active types or no active employees; 403 without a
  company context.
- Writes **one summary audit row** inside the allocation transaction
  (`leave_balance` / `bulk_allocated`, new values carry `{year, created,
  skipped}`) — per-row audits would flood the trail for a company-wide
  run, but the action and its scale are always attributable.

## Tab 3 · Leave Requests

`useServerTable('api/leave-requests', defaultSort: 'created_at desc')`.

### Columns

Employee (+number) · Leave Type · Start · End · Days (1-dp; `(AM)` /
`(PM)` suffix on half days) · Status
(amber pending / green approved / red rejected / gray cancelled) ·
Approved By (`approver.name`, mobile-hidden) · Actions.

- **Search:** employee number/name/full name, type name/code, status
  text, reason.
- **Filters:** BRANCH · EMPLOYEE · Leave Type async · Status
  (pending/approved/rejected/cancelled).
- API extras not in the UI: `from_date`/`to_date` overlap params
  (`end >= from AND start <= to`), and `status_counts` in the payload
  (unused by this page — no status tabs here).
- **Export** (`leave-requests`): Employee, Employee #, Type, Start, End,
  Days, Status, Approved By, Reason.

### New Request / Edit form

Fields: Employee (`api/employees/search`) · Leave Type
(`api/leave-types/search`) · Start (`DateChooser` ✔) · End
(`DateChooser` ✔, `minDate=start`) · **Day Part** (shown only when
Start = End — Full / First half / Second half; auto-resets to Full
when the span widens) · Reason · Notes. A span crossing Dec 31 shows
an amber *"will be split into separate year-segment requests"* note —
the server splits it.

Live behaviors:

- Selecting an employee fetches `api/leave-balances/employee/{id}?
  year={startYear}` — accepts **`leave.assign`, `leave.request`, or
  `leave.view`**. The balance
  card shows Allocated / Carried Fwd / Used / Pending / **Available**
  for the selected type+year; edit mode adds the request's own days
  back.
- **No balance row → red banner** *"No leave balance allocated for this
  leave type in {year}. A balance must be allocated before submitting
  a request."* + disabled submit.
- **Day counter** — live-fetches `GET api/leave-requests/working-days`
  (`leave.view`/`.request`) once employee + both dates are set; shows
  *"N working days (M calendar days)"* when they differ, a red
  *"no working days"* warning + disabled submit on a zero-working-day
  range, and red + disabled when over Available.
- Server recomputes `total_days` itself (client value is sent but
  ignored) and re-runs the same checks: missing balance → 422; over
  available → 422 with the full allocation breakdown; inactive type →
  422; zero-working-day range → 422.

### Day counting (`WorkingDayService`)

`total_days` counts **working days**, not calendar days —
`app/Services/HRMbot/WorkingDayService`, shared by request submission
(admin + self-service), the unpaid-leave payslip proration, and both
forms' live counters:

- **Scheduled day** — an `EmployeeShiftAssignment` covering the date
  with `day_of_week` NULL (every day) or matching — same semantics the
  attendance engine's `findShiftAssignment` uses. An employee with
  roster rows that don't cover the weekday is off that day.
- **Unrostered fallback** — no covering assignment at all →
  Monday–Friday counts (unscheduled employees aren't locked out of
  leave).
- **Company holidays** — one-off (`holiday_date`) and recurring
  (month+day) `Holiday` rows never count, mirroring attendance's
  `HOLIDAY` marking.
- The engine runs two queries per range (assignments + holidays), so
  long ranges aren't N+1.

### Year splits and half days

- **Cross-year requests split at submission** — `WorkingDayService::
  splitByYear` cuts the span at Dec 31 into per-year segments
  (`POST api/leave-requests` and `api/self/leave-requests` alike).
  Each segment becomes its own pending request drawing from *that*
  year's balance — a Dec 28 → Jan 3 request is validated against both
  years (each year's segment must fit its year's `available_days`;
  a missing balance row in either year 422s) and lands as two rows.
  The response message says *"split into N year segments"*. An edit
  can't re-span years — `PUT` 422s on `start.year ≠ end.year` (file
  the other year as a separate request).
- **`day_part` (`full`/`first_half`/`second_half`)** — a real half-day
  request: only on a single-date span (Start = End), stores
  `total_days = working days ÷ 2` = 0.5 on a working day. The Day
  Part select appears in both forms only when the dates collapse to
  one day; the Days column suffixes `(AM)`/`(PM)`. Attendance still
  marks the whole date `ON_LEAVE` — the engine has no half-day
  granularity.

### Row actions

| Action | Rows | Gate | Server behavior |
|---|---|---|---|
| Approve | `pending` | `leave.approve` | requires the year's balance row to exist (422 — a deleted balance strands pending requests here; balance deletion is itself guarded against live requests) → re-checks `allocated + carried − used ≥ total` (**doesn't** count other pending — the second of two competing approvals can fail) → `status=approved`, stamps `approved_by`/`approved_at`, **`used_days += total`**, audited `approved`, then **re-syncs the employee's draft payslips** — an unpaid-type approval lands its prorated `Unpaid leave` deduction immediately |
| Reject | `pending` | `leave.approve` | modal with **optional** reason → `status=rejected`, same stamps + `rejection_reason`, audited `rejected` |
| Cancel | `approved` | `leave.approve` | confirm dialog → `status=cancelled`, **`used_days -= total`** on the request-year's balance (clamped ≥ 0; skipped if that balance row was deleted since), audited `cancelled`, then **re-syncs the employee's draft payslips** — an unpaid-type deduction drops out |
| Edit | `pending` | `leave.manage` | same form; balance check excludes own pending days; 422 if the edit would span two years |
| Delete | all rows | `leave.manage` | 403 on `approved` only — pending, rejected **and cancelled** **soft-delete** (`deleted_at`): the row + `rejection_reason` stay in the table for history, excluded from every query by the global scope |

Approve is one click — no confirm dialog; Cancel asks first (it reverses
a decision). Rejection carries an optional free-text reason (unlike
Advance Salary where it's mandatory).

### Lifecycle

```
                 approve ──► APPROVED  (used_days += total)
  [submit ──► PENDING ──┤                   │
   balance    │         │                   └─ cancel ──► CANCELLED
   pre-check  │         └── reject ──► REJECTED            (used_days −= total)
              └── delete (non-approved only — approved rows 403)
```

Submission (admin or `api/self/leave-requests`) requires an **active**
leave type, a range containing ≥1 working day, and a balance row for
**every year the span touches** — cross-year spans split into one
request per year, each validated against its own `available_days`.
Approval re-checks against *current* `used_days`, so two pending
requests can't both overdraw — whichever approves first wins.

**Cancellation** is the approved-state reversal: it refunds exactly the
days the approval consumed — per segment, so a cancelled Dec-segment of
a split request refunds the Dec-year balance only. Everything downstream
is status-filtered, so a cancelled row drops out automatically:
`pending_days`/`used_days` math, the attendance engine's `ON_LEAVE`
marking (next recalc), unpaid-leave payslip deductions (next draft
sync), and analytics all treat it as a non-request. A cancelled row can
still be soft-deleted; `cancelled` is terminal (no un-cancel — submit
fresh).

## Tab 4 · Analytics

`GET api/leave-requests/analytics` on mount (`leave.manage`), all-time:

- **6 KPIs:** Leave Types · Total Requests · Pending · Approved ·
  Rejected · **Total Days** (Σ `total_days` across **all** requests —
  pending and rejected included).
- **Monthly Leave Trend** — request *count* per month, last 12 months,
  by `created_at` (submission activity, not leave dates).
- **Pies:** Leave Types Distribution (top 12 types by request count,
  'Unknown' bucket for orphans) · Status Distribution.

## Cross-page effects

| Where | Effect |
|---|---|
| **Employees** | employee **create** auto-seeds balances: `EmployeeObserver` inserts one balance per **active** leave type for the current year at `default_days` (skips existing), stamped with the new hire's `branch_id` — new hires are instantly requestable. `LeaveTypeObserver` does the same fan-out when a type is created. Employee delete cascades balances + requests |
| **Self-service** | `api/self/leave-requests` GET+POST (same validation, employee inferred — audited `created` per year-segment row, attributed to the employee's linked user, inside the creation transaction), `api/self/leave-balances` |
| **HRM Dashboard** | the Leave Summary card + donut read request statuses in the same tables |
| **Leave Reports** | `api/leave-reports/*` (`reports.leave`) aggregates balances + requests |
| **Attendance** | the `AttendanceCalculationEngine` reads approved `LeaveRequest` rows: a recalculated day overlapping approved leave is marked `ON_LEAVE`, which trumps present/absent — cancelled rows stop marking on the next recalc. **Approval itself does not trigger recalculation** — the link is only visible after a daily recalc runs (see shifts.md) |
| **Departments** | rows display `employee.department` |
| **Payslips** | approved **unpaid** leave (`is_paid=false` type) generates `Unpaid leave — {type} (N day(s))` deduction items on **draft** payslips via `PayslipSyncService` — prorated `salary ÷ the period's working days` (same `WorkingDayService`), per payslip currency; approving a request mid-cycle or flipping a type's `is_paid` re-syncs affected employees; **cancelling an approval re-syncs too** — the deduction drops off drafts (already-paid payslips keep the frozen item) |
| **Audit Trail** | `leave_type`, `leave_balance`, `leave_request` modules — `created/updated/deleted/viewed/approved/rejected/cancelled` plus `bulk_allocated` (one summary row per bulk run with `{year, created, skipped}`) |

## Findings & gaps

**None open.** Resolved during the HRM pass: three-deep permission stack
(`leave.view` seeded, sidebar + GETs moved off `.manage`, frontend gates
matched); type delete cascade (blocked while any request — trashed
included — references the type); inert `is_paid`/`is_carry_forward`
(unpaid-leave payslip deductions via `PayslipSyncService`, prior-year
remaining auto-carries); inactive types requestable (active-only
pickers + 422 backstops); calendar-day counting (working-day engine on
shift assignments + holidays); cross-year requests drawing one bucket
(auto-split per year); half days (`day_part` AM/PM); deletes erasing
intent (soft deletes); `approved` terminal (`cancelled` + cancel action
with `used_days` refund and draft-payslip re-sync); self-service creates
unaudited (`created` rows in the creation transaction); zero-allocation
approve (missing balance → 422; balance delete/re-point guarded vs live
requests); branch-owned rows invisible to restricted approvers
(shared-rows ON + `branch_id` stamped from the employee's branch);
`GET api/leave-balances/{id}` was a registered-but-missing `apiResource`
method (now implemented).

## Validation & error handling

### Client-side guards

| Guard | Behavior |
|---|---|
| No balance row for employee+type+year | red banner + disabled submit (form) |
| `total_days > available` | red counter + disabled submit |
| Zero working days in range | red banner + disabled submit |
| Inactive leave type | not offered by the picker; server 422 as backstop |
| End before Start | `minDate` on picker + `after_or_equal` server |
| Type/balance/request required fields | `required` |

### 409 / 422 / 403

| Trigger | Message |
|---|---|
| Balance for (employee, type, year) exists — create **or** re-point onto it | **409** "Leave balance already exists for this employee, leave type, and year." |
| Request/allocate on an inactive type | 422 "Leave type "X" is inactive and cannot be requested/allocated." (edit keeping the existing inactive type is grandfathered) |
| Request range with no working days | 422 "The selected date range contains no working days for this employee." (self-service: "…for your schedule.") |
| Half-day request over multiple dates | 422 "A half-day request must be a single date — set Start and End to the same day." |
| Edit spanning two leave years | 422 "A leave request cannot span two leave years…" (submission auto-splits instead) |
| Segment year missing a balance | 422 "No leave balance allocated for this leave type in {year}…" |
| Request without a balance | 422 "No leave balance allocated for this leave type in {year}. Please allocate a balance first." (self-service: "…Please contact HR.") |
| Request over available | 422 "Requested X days but only Y days available (allocated A + carried forward C - used U - pending P)." |
| Edit non-pending request | 403 "Only pending leave requests can be edited." |
| Approve/reject non-pending | 403 "Only pending leave requests can be approved/rejected." |
| Cancel a non-approved request | 403 "Only approved leave requests can be cancelled." |
| Approve with no balance row | 422 "No leave balance allocated for this leave type in {year}. Allocate one before approving." |
| Approve overdrawn balance | 422 "Cannot approve: requested X days but only Y days remaining…" |
| Delete a balance with pending/approved requests | 422 "Cannot remove this balance — N pending/approved request(s) rely on it." |
| Re-point a balance's employee/type/year with live requests | 422 "Cannot change the employee, leave type, or year — pending or approved requests rely on this balance. Edit the days only." |
| Delete approved request | 403 "Cannot delete an approved leave request." |
| Delete a type that has requests | 422 "Cannot delete "X" — N leave request(s) exist on it. Set the type inactive instead." |
| Bulk-allocate with no active types/employees | 422 "No active leave types/employees found for this company." |
| `api/leave-balances*` write verbs without `leave.assign` | 403 |
| `PUT`/`DELETE api/leave-requests{,/{x}}` without `leave.manage` | 403 |
| `GET` request/balance reads without `leave.view` (or `.assign` on balances) | 403 |
| `year` outside 2000–2100, non-numeric days, bad enums | standard validation messages |

### Non-error behaviors

- Self-service submissions audit identically to admin ones —
  `created` per year-segment row, attributed to the employee's
  linked user.
- The index payload carries `status_counts` the page never renders.
- Requests/balances on inactive types process exactly like active
  ones — deactivation only closes *new* work.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/leave-types` | types list + export (`search`, `status`, `is_paid`, `is_carry_forward`) |
| `GET api/leave-types/search` | permission-free picker — `status='active'` by default; `?include_inactive=1` (filters) |
| `POST`/`PUT`/`DELETE api/leave-types{,/{id}}` | type CRUD (audited) |
| `GET api/leave-balances` | balances list + export (`search`, `employee_id`, `leave_type_id`, `year`; `pending_days` subquery) — `leave.assign` or `.view` |
| `GET api/leave-balances/{id}` | single balance (`employee.department` + `leaveType` loaded); tenant-scoped binding |
| `GET api/leave-balances/employee/{id}?year=` | per-employee balances — request form's check (`leave.assign`/`.request`/`.view`) |
| `POST api/leave-balances` | allocate (409 on dup triple) |
| `PUT`/`DELETE api/leave-balances/{id}` | edit/remove allocation — 422/409 guards around live requests and duplicate triples |
| `POST api/leave-balances/bulk-allocate` | company-wide year allocation (`leave.assign`) |
| `GET api/leave-requests` | list + `status_counts` + export (`search`, `employee_id`, `leave_type_id`, `status`, `from_date`, `to_date`) — `leave.view` |
| `GET api/leave-requests/working-days?employee_id&start_date&end_date` | form's live day counter → `{working_days, calendar_days}` (`leave.view`/`.request`) |
| `GET api/leave-requests/analytics` | Analytics tab (`leave.view`) |
| `POST api/leave-requests` | submit (`leave.request`) |
| `PUT`/`DELETE api/leave-requests/{id}` | edit pending / delete non-approved — `leave.manage` |
| `POST api/leave-requests/{id}/approve` · `/reject` | decision + balance deduct (`leave.approve`) |
| `POST api/leave-requests/{id}/cancel` | reverse an approval — `cancelled` status + `used_days` refund + draft-payslip re-sync (`leave.approve`) |
| `GET`/`POST api/self/leave-requests`, `GET api/self/leave-requests/working-days`, `GET api/self/leave-balances` | employee self-service (submit audited `created`) |
| `GET api/employees/search`, `api/employees/{id}` | pickers |

## Related documents

- [employees.md](employees.md) — observer auto-seeds balances on hire;
  delete cascade
- [departments.md](departments.md) — department shown on rows
- [hrm-dashboard.md](hrm-dashboard.md) — leave summary + donut
- Attendance — one-directional read: the calculation engine marks
  overlapping days `ON_LEAVE` on recalculation (approval doesn't trigger it)
- Audit Trail — `leave_type` / `leave_balance` / `leave_request` modules
