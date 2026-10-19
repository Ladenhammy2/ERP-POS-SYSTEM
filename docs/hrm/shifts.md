# Shifts (Shift Definitions & Shift Assignments)

Working-time schedules that drive attendance calculation — shift *definitions* (the reusable start/end/grace/break templates) and shift *assignments* (which employee works which shift, on which day, from when). They are not a standalone module: they are **tabs 4 and 5 of the 12-tab Attendance page**, and their real consumer is the `AttendanceCalculationEngine` that turns them into per-day `ShiftInstance` rows and evaluates punches against them.

- **Sidebar:** HRM → Attendance & Leave → **Attendance** (`key: 'attendance'`, permission `attendance.manage`)
- **Tabs:** `Shift Definitions` (`shifts` → `ShiftDefinitionPage`) and `Shift Assignments` (`assignments` → `ShiftAssignmentPage`) inside `AttendancePage`
- **Frontend:** `resources/js/modules/hrmbot/attendance/` — `pages/ShiftDefinitionPage.jsx`, `pages/ShiftAssignmentPage.jsx`, `components/ShiftDefinition{Form,Table}.jsx`, `components/ShiftAssignment{Form,Table}.jsx`
- **Backend:** `ShiftDefinitionController`, `EmployeeShiftAssignmentController` (`app/Http/Controllers/HRMbot/`)
- **Models:** `ShiftDefinition`, `EmployeeShiftAssignment`, `ShiftInstance` (`app/Models/HRMbot/`)
- **Engine:** `app/Services/Attendance/AttendanceCalculationEngine.php`
- **Tables:** `shift_definitions`, `employee_shift_assignments`, `shift_instances` (+ `shift_instance_id` FK on `attendance_events`/`attendance_daily`)

## Purpose & scope

**In scope:** defining named shift templates (start/end times, overnight flag, grace window, break duration, active flag) and binding them to employees with an effective date window, an optional day-of-week restriction, and a recording method (POSITIVE / NEGATIVE / OVERTIME_ONLY).

**Out of scope:** rosters/scheduling calendars, rotating-shift patterns, weekly hours targets, overtime *approval* workflows, and any payroll coupling — scheduled/worked minutes land on `attendance_daily`, not on payslips.

## How shifts feed attendance (the engine contract)

Every daily recalculation (`attendance.recalculate`) calls `AttendanceCalculationEngine::calculateForDate(employee, date)`:

1. **Assignment resolution** — `findShiftAssignment` picks the assignment with the **latest `effective_from`** among rows where `effective_from <= date`, `effective_to` is NULL or ≥ date, `days_of_week` is NULL ("Every day") or **contains** the date's weekday, **and the definition is active and not soft-deleted** (`is_active` + `deleted_at` — a deactivated/deleted shift retires its assignments; the employee falls back to unshifted scoring). Overlaps are legal; the newest start wins.
2. **Instance materialization** — `resolveShiftInstance` looks up `ShiftInstance` by `[employee_id, instance_date]` and **reconciles it**: a missing row is created; an existing row whose `shift_definition_id`, `scheduled_start`, `scheduled_end`, or `grace_deadline` no longer matches the current assignment/definition is **updated in place** — reassigned shifts and edited definitions take effect on the next recalculation instead of freezing the first-computed schedule. (`scheduled_end` gets +1 day when `crosses_midnight`; `grace_deadline = scheduled_start + grace_minutes`; `status = SCHEDULED`.)
3. **Event window** — punches are never stamped with `shift_instance_id`; the day's events are the ones inside the instance's scheduled window **padded ±120 min** (the same margin `OUTSIDE_SCHEDULE` anomalies use) — `scheduled_start −2h → scheduled_end +2h`. Overnight shifts see post-midnight punches; early arrivals/late departures within the margin count. Without an instance the window is the calendar date.
4. **Scoring** — punches pair up (`CLOCK_IN→CLOCK_OUT`, `BREAK_START→BREAK_END`); worked = Σpairs − Σbreaks. The recording method then decides the verdict:

| Recording | Semantics |
|---|---|
| **POSITIVE** (default) | Full judgment: no `CLOCK_IN` → `ABSENT`; first-in after `grace_deadline` → `LATE` (+`late_minutes` measured from `scheduled_start`); `CLOCK_IN` without `CLOCK_OUT` → `MISSED_PUNCH`; last-out before `scheduled_end` → `early_leave_minutes`; worked > scheduled → `overtime_minutes`; else `PRESENT` |
| **NEGATIVE** | Presumed present: status is always `PRESENT` (punches never flip the verdict — absence is proven by leave/holiday). But punches still *measure*: late arrival past `grace_deadline` → `late_minutes`, early last-out → `early_leave_minutes`, worked > scheduled → `overtime_minutes` — all recorded for reporting/anomalies. With **no** events the presumed day records `worked_minutes = scheduled_minutes`; with events the measured value stands |
| **OVERTIME_ONLY** | `PRESENT` if any events else `ABSENT`; counts only `overtime_minutes` beyond schedule; no late/early tracking |
| *(no assignment)* | Events-only: `PRESENT` with a last-out punch, `MISSED_PUNCH` for in-without-out, `INCOMPLETE` for break punches alone; nothing scheduled |

4. **Overrides** — an approved `LeaveRequest` covering the date → `ON_LEAVE`; a `Holiday` → `HOLIDAY`; both trump everything, checked before any shift logic.
5. **Persist** — `AttendanceDaily::updateOrCreate(employee+work_date)` storing the instance link, all minute totals, status, recording method, and a `calculation_version` counter.

So the two shift tabs are really *the configuration surface* for what "late", "absent", and "overtime" mean per employee per day.

## Tab — Shift Definitions (`ShiftDefinitionPage`)

Shared `DataTable` over `api/shift-definitions`, 25/page, default sort `name` asc.

| Column | Sortable | Content |
|---|---|---|
| Name | yes | Shift name (no uniqueness rule) |
| Start | yes | `start_time` via `formatWallTime` (wall-clock `H:i`, honors company `time_format`) |
| End | yes | `end_time` via `formatWallTime` |
| Overnight | yes | `crosses_midnight` → Yes/No |
| Grace | yes | `grace_minutes` rendered `Xm` |
| Break | yes | `break_duration_minutes` rendered `Xm` |
| Status | yes | Active/Inactive pill |

- **Search:** name only. **Filters:** Status (is_active), Overnight (crosses_midnight).
- **Export:** CSV `shift-definitions` — Name/Start/End/Overnight/Grace/Break/Status.
- **Row actions** Edit/Delete and the **"Add Shift"** header button render only with `attendance.shift.manage`; view-only roles get a read-only tab.

### Form (modal, `ShiftDefinitionForm`)

| Field | Rules |
|---|---|
| Shift Name | required, ≤100 chars |
| Start / End Time | required `H:i` time inputs; defaults 09:00–17:00. **No `end > start` rule** — a 17:00→09:00 shift without the overnight flag is accepted and yields negative scheduled minutes |
| Grace Minutes | int 0–120, default 10 — the late-tolerance window (late is measured from `scheduled_start`, not the deadline) |
| Break Duration (min) | int 0–480, default 60 — informational; **the engine computes break time from actual BREAK punches, never reads this value** |
| Crosses midnight | checkbox — adds a day to `scheduled_end` when the instance is materialized |
| Active | checkbox, default on — **enforced**: the engine's assignment resolution requires `is_active` (a deactivated shift's assignments stop matching → unshifted scoring), the `search` endpoint defaults to active-only (pickers can't offer it), and the assignment form 422s an inactive/deleted definition server-side |

## Tab — Shift Assignments (`ShiftAssignmentPage`)

Shared `DataTable` over `api/shift-assignments`, 25/page, default sort `effective_from` desc. The index `leftJoin`s employees + shift_definitions for search/sort.

| Column | Sortable | Content |
|---|---|---|
| Employee | yes | `first_name last_name` (sorts by both, via the join) |
| Shift | yes | `shiftDefinition.name` |
| From | yes | `effective_from` via `formatDate` |
| To | yes | `effective_to` via `formatDate`, or **"Ongoing"** when NULL |
| Days | yes | Comma-joined short day names (`Mon, Wed, Fri`) or **"Every day"** when NULL |
| Recording | yes | Method pill (`OVERTIME_ONLY` → "OVERTIME ONLY"), hidden on mobile |

- **Search:** employee number, first/last/full-name (CONCAT), shift name, recording method.
- **Filters:** `BRANCH_FILTER` (**inert** — the table has no `branch_id`), `EMPLOYEE_FILTER`, Shift (async `api/shift-definitions/search`), **Current** (`active=1` → `effective_to` NULL or ≥ today), Recording method.
- **Export:** CSV `shift-assignments` — Employee, Employee #, Shift, From, To, Days, Recording.
- **Row actions** and the **"Assign Shift"** button are gated on `attendance.assignment.manage`.

### Form (modal, `ShiftAssignmentForm`)

| Field | Rules |
|---|---|
| Employee | required `AsyncSelect` on `api/employees/search` — **active-only** (inactive employees excluded); `TenantRule::exists('employees')` |
| Shift | required `AsyncSelect` on `api/shift-definitions/search` — includes inactive shifts; `TenantRule::exists('shift_definitions')` |
| Effective From | required `DateChooser`, defaults today |
| Effective To | optional, `minDate = effective_from`; server `after_or_equal`; NULL = open-ended |
| Days of Week | Chip multi-select (Mon–Sun) stored as `days_of_week` JSON — one row can cover Mon/Wed/Fri; **none selected = applies every day** (NULL) |
| Recording Method | POSITIVE / NEGATIVE / OVERTIME_ONLY, default POSITIVE |

**No uniqueness and no overlap check** — duplicate or conflicting assignments are accepted; the engine silently resolves to the latest `effective_from`.

## Deletion behavior

- **Shift definition delete** — **soft delete** (`deleted_at` on the model): the row vanishes from lists/pickers but assignments and every historical `shift_instance` keep their FK target — the `shiftDefinition` relations load `withTrashed` so names still render. Deleted shifts stop matching assignment resolution (the `deleted_at`/`is_active` gate) and can't be assigned again. No restore UI exists — a deleted shift is recovered from the DB if ever needed.
- **Assignment delete** — removes the binding; existing `shift_instances` and `attendance_daily` rows are untouched (the daily row keeps its now-stale instance link and metrics until recalculated — which then *reconciles* the instance to whatever the current assignment resolves, or leaves it unshifted).
- **Employee delete** — cascades their assignments and instances.
- **`shift_instances` FK chain** — `attendance_events.shift_instance_id` and `attendance_daily.shift_instance_id` are `nullOnDelete`, so instance loss never deletes punches or summaries.

## API & permissions

| Endpoint | Methods | Permission |
|---|---|---|
| `api/shift-definitions` | GET | `attendance.view` **or** `attendance.shift.manage` **or** `attendance.assignment.manage` (the form's label-resolve needs it) |
| `api/shift-definitions` | POST / PUT / DELETE | `attendance.shift.manage` |
| `api/shift-definitions/search` | GET | none (authenticated) — pickers on the assignment form + filter |
| `api/shift-assignments` (incl. `GET {id}` — returns the assignment with `employee.department` + `shiftDefinition`) | GET | `attendance.view` **or** `attendance.assignment.manage` |
| `api/shift-assignments` | POST / PUT / DELETE | `attendance.assignment.manage` |

- `attendance.manage` (the sidebar gate) satisfies all of these via the `{ns}.manage` prefix expansion — `attendance.shift.manage` and `attendance.assignment.manage` are the finer grants for delegating one surface without the other, and `attendance.view` gives a fully working **read-only** view of both tabs.
- Seeded codes: the ones above plus the wider `attendance.*` family (`attendance.holiday.manage`, `attendance.recalculate`, …).

## Scope & auditing

- `shift_definitions` has **no `branch_id`** — definitions are company-wide masters. `employee_shift_assignments` and `shift_instances` likewise carry no branch column; the `BelongsToCompany` branch scope no-ops on tables without the column, so assignments are **company-scoped only** and the Branch filter on the assignments table has no row-level effect.
- `BranchScope::applyContext($request)` runs on both indexes (company-context switching only).
- **Audited:** definition create/update/delete/viewed write `AuditLog` rows (module `shift`), and **assignment create/update/delete write `shift_assignment` rows too** — each inside the business transaction, with old/new value snapshots and the employee name as subject.

## Validation & error handling

- **422** — bad `H:i` time formats; grace >120 / break >480; `effective_to` before `effective_from`; `days_of_week` entries outside 0–6, duplicated, or more than 7; invalid recording method; employee/shift failing tenant rules; assigning a shift that is inactive or deleted (`The selected shift is inactive or deleted.` — on create, and on update only when the definition id *changes*; keeping a since-deactivated binding stays allowed).
- **403** — missing `attendance.shift.manage`/`attendance.assignment.manage` on any endpoint.
- **404** — resolving a deleted shift id in the assignment form's `AsyncSelect`.
- **Non-errors** — duplicate names, overlapping assignments, end-before-start without overnight: all accepted silently.

## Cross-page effects

| Page | Effect |
|---|---|
| **Attendance Daily Summary / Timesheets / Exceptions** | every change here rewrites what the engine produces: status (ABSENT/LATE/PRESENT/INCOMPLETE), `scheduled/late/early/overtime_minutes`, `recording_method` on `attendance_daily` — **but only on recalculation**; historical rows keep their baked values until `attendance.recalculate` runs |
| **`shift_instances`** | each recalc materializes-or-reconciles the instance (definition/times rewritten when inputs changed); the id lands on `attendance_daily` — events join by schedule window, not FK |
| **Leave Management** | the reverse direction: approved leave marks the recalculated day `ON_LEAVE` regardless of shift |
| **Employees** | the picker feeds every assignment; employee delete cascades assignments + instances |
| **Audit Trail** | `shift` module rows for definition CRUD + `viewed` on `GET /{id}` (which the assignment form's label-resolve also triggers) |
| **Self-service** | none — employees can't see their shift assignment anywhere in the portal |

## What this page does not do

- No roster/calendar view of who works when — assignments are a flat list; a "who's on shift Friday" answer needs the API or the daily summary.
- No rotation patterns, split shifts, or multiple shifts per day.
- No bulk assignment, import, or "copy last month's roster".
- No effective-window conflict detection — overlapping rows are legal; latest `effective_from` wins silently.
- `break_duration_minutes` is stored but unused by the engine (break time comes from punches; the LONG_BREAK anomaly reads it).
- `ShiftInstance.status` (`SCHEDULED/IN_PROGRESS/COMPLETED/MISSED/CANCELLED`) is written as `SCHEDULED` and **never transitions** — dead state machine.
- No employee-facing shift visibility; no notifications on assignment changes.

## Findings & gaps

- None open — this pass added `GET api/shift-assignments/{id}` (was a registered-but-missing `apiResource` method → `BadMethodCallException`) and repaired the **dead route binding**: `{shift_assignment}` never bound `EmployeeShiftAssignment $employeeShiftAssignment` by name, so PUT silently inserted a duplicate and DELETE no-oped — signatures now use `$shiftAssignment` and bind tenant-scoped. (Earlier passes resolved view-permission access, ungated Add buttons, NEGATIVE-recording suppression, single-valued days, unformatted times, the stale-instance freeze, catastrophic definition delete, unaudited assignments, and the un-stamped `shift_instance_id` link.)
