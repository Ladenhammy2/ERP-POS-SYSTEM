# Weekly Plan

**Module:** HRM — Planning & Tasks
**Sidebar key:** `weekly_plan` (HRM → Planning & Tasks → Weekly Plan)
**Permission gate:** `weekly_plan.manage` (sidebar); granular codes per action
**Primary API:** `api/weekly-plans`, `api/self/weekly-plans`, `api/weekly-plan-reports/*`
**Frontend:** `resources/js/modules/hrmbot/weekly_plan/`
**Backend:** `app/Http/Controllers/HRMbot/WeeklyPlanController.php`, `EmployeeWeeklyPlanController.php`

---

## Purpose & Scope

The Weekly Plan page is the **managerial review hub for employee weekly visit plans** — field staff (sales reps, delivery agents) plan which customers they will visit each day of a week; managers create plans on their behalf, then approve the plan *and* the executed results in a two-stage approval workflow, with per-day approval and a tracked-changes comparison for deviations between plan and execution.

### In scope

- The **list page** — 4 status tabs with live counts, all table columns, filters, export, and the per-status row action menu
- The **create/edit form** — week selection, the day-group entry editor, every field
- The **View page** — planned-vs-actual comparison, per-day approval buttons, day status badges
- The **Tracked Changes page** — field-level plan-vs-execution diff plus the change-log edit history
- The full **two-stage lifecycle** (plan approval → execution approval) and the **day-level** approval sub-workflow
- The **self-service origin** — employees build and execute their own plans through `api/self/weekly-plans`
- Overlap dedup, sort-order computation, HTML sanitization, and audit logging

### Out of scope

- **The employee's own plan screens** (portal `api/self/weekly-plans` UI) — described here only as the data source and lifecycle driver
- **Weekly Plan Reports** (`reports.weekly_plan`, `api/weekly-plan-reports/*`) — a separate tab inside HRM Reports covering summary/charts/by-employee/by-department/change-logs/top-completers/all-plans
- **Deliveries** — visit plans are informational; no route/delivery records are generated from them
- **Attendance or leave linkage** — plans do not read or write attendance, shifts, or leave

---

## Navigation

- **Sidebar:** HRM → Planning & Tasks → **Weekly Plan** (`key: 'weekly_plan'`), gated on `weekly_plan.manage`.
- **`weekly_plan`** → `WeeklyPlanPage` (list). Sub-keys: **`weekly_plan.add`** / **`.edit`** → `WeeklyPlanFormPage`; **`.view`** → `WeeklyPlanViewPage`; **`.changes`** → `WeeklyPlanChangesPage`. All detail pages return to the list via Back.

---

## Permissions

Fail-closed, verb-mapped (`@weekly_plan`):

| Code | Surface |
|---|---|
| `weekly_plan.manage` | sidebar link |
| `weekly_plan.view` | `GET api/weekly-plans`, `/{id}`, `/{id}/changes` |
| `weekly_plan.create` | New Weekly Plan button, `POST api/weekly-plans` |
| `weekly_plan.edit` | Edit + **Submit for Approval** row actions, `PUT`, `…/submit-review` |
| `weekly_plan.delete` | Delete row action, `DELETE` |
| `weekly_plan.approve` | Approve/Reject Plan, Approve/Reject Execution, **Approve/Reject Day** — all six endpoints |

The action menu is properly gated per row — unlike several other HRM pages, buttons only appear when the status allows the action *and* the user holds the code. **SoD:** Approve/Reject Plan additionally require `created_by ≠ current user` — the plan's creator can never decide their own queue item (hidden client-side, 403 server-side). The **Approve/Reject Day** buttons on the View page are gated on `weekly_plan.approve` too (the page receives `permissions` and only renders them for holders).

Self-service endpoints (`api/self/weekly-plans*`) are unmapped — they resolve the caller's own employee record.

---

## Company & Branch Scope

`weekly_plans`, `weekly_plan_days`, and `weekly_plan_change_logs` are all `BelongsToCompany` + branch-scoped (`branchScopeIncludesSharedRows() = false`) — restricted users see only plans whose `branch_id` matches a permitted branch, stamped from the plan's owning context on creation.

---

## List page — status tabs

`WeeklyPlanPage` — one `DataTable` driven by `api/weekly-plans` (default sort `created_at` desc), with four tabs fed by the `status_counts` aggregate returned alongside every page:

| Tab | Filter sent | What it means |
|---|---|---|
| **All Plans** | none | every status, count = sum of all `status_counts` |
| **Plan Submitted** | `status=plan_pending` | plans awaiting *plan* approval |
| **Executing** | `status=executing` | approved plans where the employee has started logging actuals |
| **Plan Executed** | `status=execution_pending` | executions submitted for *execution* approval |

Note there are **no tabs for Draft, Plan Approved, or Completed** — those plans only appear under All Plans. The `status` param also accepts a comma list (`status=a,b` → `whereIn`) though the UI only sends singles.

### Table columns

| Column | Source |
|---|---|
| **Employee** | `first_name last_name` + `employee_number` (title column; sorts via `employees` join) |
| **Title** | free-text plan title, `—` when empty |
| **Week Start / Week End** | `formatDateWithDay` (configured format + weekday name) |
| **Status** | pill — Draft (gray), Plan Pending (amber), Plan Approved (blue), Executing (cyan), Execution Pending (purple), Completed (green), Rejected (red) |
| **Execution** | progress bar — only for `executing`/`execution_pending`/`completed`; **per-visit granularity** — each entry counts complete when it has actual location + area + priority + description (one missing field only deducts that visit, not its whole day); shows `completed/total` visits with cyan→emerald bar |
| **Plan Approver** | `plan_approver.name`, else "Approved" if timestamp set, else `-` |
| **Execution Approver** | same pattern for `execution_approver` |

- **Search** (server-side): employee number, first/last name, full-name CONCAT, plan title, notes.
- **Filter:** `EMPLOYEE_FILTER` only (no date/status filter dropdowns — status is the tabs).
- **Export:** Employee, Employee #, Title, Week Start, Week End, Status, Plan Approver, Execution Approver.
- Hidden server params the UI doesn't send: `from`/`to` (week overlap filter).

### Row actions (status + permission gated)

| Action | Status | Permission | Effect |
|---|---|---|---|
| View | any | — | → `.view` page |
| View Changes | `executing`, `execution_pending` | — | → `.changes` diff page |
| Submit for Approval | `draft`, `rejected` | `weekly_plan.edit` | → `plan_pending`, clears `plan_rejection_reason` |
| Approve Plan | `plan_pending` | `weekly_plan.approve` + **not the creator** | → `plan_approved`, stamps approver |
| Reject Plan | `plan_pending` | `weekly_plan.approve` + **not the creator** | → **`rejected`** (real status), reason modal, optional reason; any prior-cycle approval stamps are cleared |
| Approve Execution | `execution_pending` | `weekly_plan.approve` | → `completed`, stamps approver |
| Reject Execution | `execution_pending` | `weekly_plan.approve` | → `executing` if any actuals logged, else `plan_approved`; reason stored |
| Edit | `draft`, `rejected` | `weekly_plan.edit` | → `.edit` page |
| Delete | any **except** `completed` | `weekly_plan.delete` | DeleteConfirmation → hard delete (days + change logs cascade) |

The shared reject modal switches copy by mode — plan rejection explains "marked as rejected — can be edited and resubmitted"; execution rejection explains "employee may re-edit and resubmit." Reason is **optional** on both (client sends empty string fine; server `nullable`).

---

## Create / Edit (`weekly_plan.add` / `.edit`)

`WeeklyPlanFormPage` → `WeeklyPlanForm`. Edit loads `GET api/weekly-plans/{id}` (which writes a `viewed` audit row); save is `POST` (create) or `PUT` (update).

### Header fields

| Field | Behavior |
|---|---|
| **Employee** | `api/employees/search` async-select — **active-only** (inactive employees are not plannable); disabled on edit (employee immutable) |
| **Week** | `DateChooser` — *any* picked date snaps to its **Monday** (`mondayOf`); end auto-computes as **Sunday** (+6 days); both disabled on edit. Helper line renders the actual range ("Week: Mon → Sun") via `formatDateWithDay` |
| **Title** | optional free text, ≤ 255 |

### Daily Plan editor

Picking a week **auto-builds 7 day groups (Mon–Sun), one empty entry each** — Sunday is a first-class plan day (`day_of_week = 6` server-side). Each day group can hold **multiple entries** ("visits"):

| Per-entry field | Notes |
|---|---|
| **Customer Name** | `CustomerSelect` bound to **`api/self/customers/search`** — the *minimal* id/name/code picker (party pickers are permission-gated; weekly-plan deliberately uses the self-service endpoints). The picker stores **`planned_customer_id`** (a real FK to `customers`) and mirrors the name into `planned_location` for display; pre-FK rows keep their free-text `planned_location` and still render (relationship name wins when the link exists) |
| **Area** | free text ≤ 255 |
| **Priority** | low/medium/high select, default medium |
| **Description** | `ExpandableTextarea` rich text — sanitized server-side via `HtmlSanitizer` |

Entries are flattened with per-date `sort_order` on submit; removing a day's last entry drops the whole date. **Notes** — optional free text.

### Server behavior on create

- `week_end_date ≥ week_start_date`; `days` required, ≥ 1.
- **Overlap dedup:** any existing plan for the same employee whose week overlaps → 422 *"already has a weekly plan that overlaps"*. The check runs **inside the create transaction after a `lockForUpdate` on the employee row**, so concurrent submits for the same employee serialize — the second one sees the first's plan and 422s rather than racing it. App-level, but race-safe.
- Days get `day_of_week` computed server-side (Monday=0 … Sunday=6); `sort_order` auto-increments per date.
- `days.*.planned_customer_id` (all planned-entry writes: admin store/update, self store/update/save-day-plan) and `days.*.actual_customer_id` (execution writes: self update-in-approved/executing + save-day-execution) are validated by `TenantRule::exists('customers')` — cross-tenant ids 422. The day model exposes `plannedCustomer`/`actualCustomer` BelongsTo relations, eager-loaded on every list/detail/changes response; `planned_location`/`actual_location` remain populated as display strings for legacy rows and diffs.
- **All created plans start at `draft`** — admin and employee creates alike. The admin submits via the existing **Submit for Approval** row action, which stamps `plan_submitted_at` and moves the plan to `plan_pending`. So "New Weekly Plan" stages a draft on the employee's behalf; entering the approval queue is an explicit second step.
- **SoD: the creator cannot decide their own plan** — `approve-plan`/`reject-plan` 403 when `created_by = current user`, and the row menu hides both actions for the creator. A second `weekly_plan.approve` holder must decide. The gate keys on `created_by` (who staged the plan), not who last submitted it; execution and day approvals are unaffected (those review the employee's work, not the creator's submission).
- **Edit is draft-only** server-side (`PUT` 403s otherwise) and only patches title/notes + full day set (payload-diff delete/update/create).

---

## View page (`weekly_plan.view`)

`WeeklyPlanViewPage` — the review surface managers actually work from:

- **Header:** employee name, week range, status label, notes, Plan Approver, Execution Approver.
- **Day cards** — grouped by `plan_date`, border-colored by `day_status` (draft gray / pending blue / approved emerald / rejected red + badge), entry count ("N visits"), rejection-reason banner for rejected days.
- **Per-visit cells** — planned vs actual side-by-side for Customer Name, Area, Priority (badges), Description (sanitized HTML), plus Execution Notes; **changed actuals render bold purple** — the visual deviation flag.
- **Day-level actions** — when a day's `day_status = pending` **and** the user holds `weekly_plan.approve`: **Approve Day** / **Reject Day** buttons post `plan_date` to `…/approve-day` / `…/reject-day` (reject's reason is optional server-side, and the UI **doesn't even collect one** — a rejected day gets no explanation).

---

## Tracked Changes page (`weekly_plan.changes`)

`WeeklyPlanChangesPage` — `GET api/weekly-plans/{id}/changes` returns `{plan, diff, logs}`:

- **Diff section** — per day, every field where `planned_* ≠ actual_*` (location, area, priority, description): struck-through planned → bold purple actual, with a "N field(s) changed" count. Empty state when the plan was executed exactly as approved.
- **Edit history** — `weekly_plan_change_logs` rows grouped by day: field chip, old → new, changer name + `changed_at`. These are written when the **employee edits a plan that's already `plan_approved` or `executing`** — the mechanism that lets staff correct mid-week plans while preserving the manager's approved snapshot.

---

## Lifecycle

```
ADMIN/EMPLOYEE CREATES ─→ draft ──submit──→ plan_pending ──approve──→ plan_approved
                    ↑            (creator          │        (creator
                    │            submits,          │         cannot approve/
              rejected ←─── reject ────────────────┘         cannot reject —
                    │            (reason kept,               another approver
                    └─ resubmit ──prior approval              must decide)
                                  stamps cleared)

plan_approved ──first actuals saved──→ executing ──submit──→ execution_pending
                       ↑                                          │
                       └──── reject (has actuals) ────────────────┤
             plan_approved ←── reject (no actuals) ───────────────┘
                                              └──── approve ────→ completed (terminal)

Day-level (independent):  day draft ──submit──→ pending ──approve──→ approved
                                           └──reject──→ rejected ──resubmit──→ pending
```

- `update()` (admin): **draft or rejected** — a rejected plan can be amended before resubmission.
- `destroy`: everything except `completed`; hard delete — days and change logs cascade.
- `submit-review`: `draft`/`rejected` → `plan_pending`, clears `plan_rejection_reason`.
- `reject-plan` writes **`status='rejected'`** — the status is live: the row shows the red pill and holds the rejection reason until resubmission clears it. Rejection also clears any `plan_approved_by/at` stamps left from an earlier approval cycle. Day rejection still uses `day_status='rejected'` on the day row (independent of the plan status).

---

## Self-service driver (`api/self/weekly-plans`)

Employees do most of the lifecycle from the portal (unmapped, resolves `employees.user_id`):

- `store` → `draft` + overlap check; `update` allowed in `draft`/`rejected`/`plan_approved`/`executing` — **edits in the latter two statuses write `WeeklyPlanChangeLog` rows** (the Tracked Changes feed).
- `save-day-plan` / `save-day-execution` — per-day saves; first actuals flip `plan_approved` → `executing`.
- `submit-review` / `withdraw-submission`, `submit-execution` / `withdraw-execution`, `submit-day` / `withdraw-day`, `destroy` (blocked on `plan_pending`-adjacent statuses per controller gate).
- Self-service store/update also sanitize descriptions and dedupe overlapping weeks.

---

## Validation & error handling

| Cause | Result |
|---|---|
| Overlapping week for the same employee | 422 "already has a weekly plan that overlaps with the selected week" (serialized per-employee via row lock) |
| Approve/reject a plan you created | 403 "You cannot approve/reject a plan you created — another approver must review it." |
| `week_end < week_start`, empty `days` | 422 validation |
| Edit a non-draft/non-rejected plan | 403 "Only draft or rejected weekly plans can be edited." |
| Submit non-draft/non-rejected | 403 |
| Approve/reject from wrong status | 403 with status-specific message |
| Reject execution with no reason | allowed — modal says optional |
| Approve/reject a non-pending day | 403 "Only pending days can be approved/rejected."; missing date → 404 "Day not found in this plan." |
| Delete a `completed` plan | 403 "Cannot delete a completed weekly plan." |
| Missing granular permission | 403 from `CheckPermission` — approve buttons hidden except **day approve/reject**, which shows unconditionally and 403s on click |
| Cross-tenant `employee_id`/day `id`/`planned_customer_id`/`actual_customer_id` | 422 via `TenantRule` |
| `GET api/weekly-plans/{id}` | writes a `viewed` audit row (module `weekly_plan`) |

---

## Cross-page effects

- **Employees** — plans hang off `employee_id` (cascade on delete); the picker uses `api/employees/search` (active-only); `GET api/employees/{id}` label resolves write `viewed` audits.
- **Customers** — Customer Name fields are real FKs (`planned_customer_id` / `actual_customer_id` → `customers`, tenant-validated); the picker reads `api/self/customers/search` (id/name/code only — no contact data). The mirrored `planned_location`/`actual_location` strings keep the Tracked Changes diff readable (it compares location, i.e. customer name, among the four fields) and preserve legacy rows whose ids are NULL — every display surface prefers the relationship name and falls back to the stored string.
- **Weekly Plan Report tab** (`reports.weekly_plan`) — consumes the same tables: summaries, charts, by-employee/by-department, change-logs, top-completers; every status flip and change-log row feeds it.
- **Audit Trail** — `weekly_plan` module rows on create/view/update/delete/submit/approve/reject + per-day actions. **Both sides audit identically**: every `api/self/weekly-plans` write (create, edit, day saves, plan/execution submits and withdraws, day submits/withdraws, delete) writes its audit row inside the same transaction — an employee pushing a plan into the approval queue is traceable, and `saveDayExecution`'s `plan_approved → executing` flip commits atomically with the day writes that triggered it.
- **Employee portal** — employees see status flips instantly; plan rejection restores their draft; execution rejection reopens actuals editing.

---

## What the page does not do

- **No Draft / Plan Approved / Completed tabs** — only the four queue-ish tabs exist; terminal states live under All Plans.
- **No bulk approval** — plans and days are approved one at a time.
- **No editing after draft (admin)** — managers cannot patch a submitted plan; they reject it back to draft instead (employees can edit further in `plan_approved`/`executing` — asymmetric by design, that's what generates change logs).
- **No calendar/Gantt rendering** — plans are list + card detail only.
- **No notifications** — status changes don't alert the employee; they see it on next portal load.
- **Day reject collects no reason in the UI** — the endpoint accepts `rejection_reason` but the View page sends none.

---

## Findings & gaps

**None open.** Resolved this pass: customer names are now real `customers` FKs (`planned_customer_id`/`actual_customer_id`, tenant-validated, with the legacy strings kept as display fallback), and the day-group UI generates the full Mon–Sun week (Sunday `week_end_date`, `day_of_week = 6`).

---

## API reference

| Endpoint | Method | Permission | Purpose |
|---|---|---|---|
| `api/weekly-plans` | GET | `weekly_plan.view` | list + `status_counts`; `search`, `employee_id`, `status` (csv ok), `from`/`to`, `export=csv` |
| `api/weekly-plans` | POST | `weekly_plan.create` | create → `draft` + days (overlap checked under employee-row lock) |
| `api/weekly-plans/{id}` | GET | `weekly_plan.view` | detail (logs `viewed`) |
| `api/weekly-plans/{id}` | PUT | `weekly_plan.edit` | draft/rejected-only update |
| `api/weekly-plans/{id}` | DELETE | `weekly_plan.delete` | non-completed delete |
| `api/weekly-plans/{id}/submit-review` | POST | `weekly_plan.edit` | draft/rejected → plan_pending |
| `api/weekly-plans/{id}/approve-plan` | POST | `weekly_plan.approve`, not creator | plan_pending → plan_approved |
| `api/weekly-plans/{id}/reject-plan` | POST | `weekly_plan.approve`, not creator | plan_pending → rejected (+optional reason, clears prior approval stamps) |
| `api/weekly-plans/{id}/approve-execution` | POST | `weekly_plan.approve` | execution_pending → completed |
| `api/weekly-plans/{id}/reject-execution` | POST | `weekly_plan.approve` | → executing or plan_approved (+reason) |
| `api/weekly-plans/{id}/changes` | GET | `weekly_plan.view` | plan + field diff + change logs |
| `api/weekly-plans/{id}/approve-day` | POST | `weekly_plan.approve` | `plan_date` day → approved |
| `api/weekly-plans/{id}/reject-day` | POST | `weekly_plan.approve` | `plan_date` day → rejected |
| `api/self/weekly-plans` | GET/POST | employee-linked | list / create (draft) |
| `api/self/weekly-plans/{id}` | GET/PUT/DELETE | employee-linked | own-plan detail / edit / delete |
| `api/self/weekly-plans/{id}/save-day-plan` | POST | employee-linked | save planned entries per day |
| `api/self/weekly-plans/{id}/save-day-execution` | POST | employee-linked | save actuals (→ executing) |
| `api/self/weekly-plans/{id}/submit-review` | POST | employee-linked | → plan_pending |
| `api/self/weekly-plans/{id}/withdraw-submission` | POST | employee-linked | → draft |
| `api/self/weekly-plans/{id}/submit-execution` | POST | employee-linked | → execution_pending |
| `api/self/weekly-plans/{id}/withdraw-execution` | POST | employee-linked | back to executing/plan_approved |
| `api/self/weekly-plans/{id}/submit-day` | POST | employee-linked | day → pending |
| `api/self/weekly-plans/{id}/withdraw-day` | POST | employee-linked | day pending → draft |
| `api/self/customers/search` | GET | employee-linked | minimal customer picker (name/code) |
| `api/weekly-plan-reports/*` | GET | `reports.weekly_plan` | summary, charts, by-employee, by-department, change-logs, top-completers, all-plans |
