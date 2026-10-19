# Payroll Periods

> The named date buckets (e.g. *"January 2025"*) that group payslips —
> they are the dedup key for generation, the window that decides which
> allowance/deduction assignments count, and the label printed on every
> payslip.

**Status:** draft
**Navigation:** Sidebar → Payroll & Compensation → Payroll Period
**Frontend:**
- `resources/js/modules/hrmbot/payroll_period/pages/PayrollPeriodPage.jsx`
  (list + modal form — no separate create/edit pages)
- `resources/js/modules/hrmbot/payroll_period/components/PayrollPeriodTable.jsx`
  / `PayrollPeriodForm.jsx`
**Backend:** `app/Http/Controllers/HRMbot/PayrollPeriodController.php`,
`app/Models/HRMbot/PayrollPeriod.php`
**Permissions:** sidebar `payroll_period.view` (so `.manage` still opens the
page through implication, and a `.view` + `.create` pair now opens the list
with the Add button); API `api/payroll-periods → @payroll_period` (GET
`payroll_period.view` · POST `payroll_period.create` · PUT
`payroll_period.edit` · DELETE `payroll_period.delete`); `api/payroll-periods/search` is
**permission-free**
**Scope:** `BelongsToCompany` — `company_id` + `branch_id` auto-stamped
on create; `branchScopeIncludesSharedRows() = false`, so period rows are
**not** shared across branches and NULL-branch rows are invisible to
branch-restricted users.

---

## Purpose & Scope

**Purpose.** Define and maintain the payroll calendar — the named date
ranges that payslip generation buckets employees into and that payslip
item auto-population uses as its inclusion window.

**In scope**

- The periods list — columns, search, status filter, export
- The Add/Edit modal — all four fields and their rules
- Delete and what it does to linked payslips
- How periods drive payslip generation, dedup, and item windows

**Out of scope**

- The payslips produced inside a period — [payslips.md](payslips.md)
- Payslip Reports (aggregates grouped by period) — the Reports tab
- Employees, allowances, deductions — their own docs

## List page

Header: "Payroll Periods — Manage payroll periods." plus **Add Payroll
Period** (`payroll_period.create`).

`useServerTable('api/payroll-periods', defaultSort: 'start_date desc')`.

### Columns

| Column | Source | Sortable | Notes |
|---|---|---|---|
| Name | `name` | ✔ | free text — **not unique**, unique per company + branch (same name in different branches is allowed) |
| Start Date | `start_date` | ✔ | `Y-m-d` |
| End Date | `end_date` | ✔ | `Y-m-d` |
| Status | `status` | ✔ | green `active` pill / red `inactive` pill |
| Payslips | `payslips_count` | — | `withCount` of attached payslips — shown for reference; periods with payslips can still be **closed** (soft-deleted) and the row is retained for history |
| Actions | menu | — | Edit (`payroll_period.edit`), Close (`payroll_period.delete`) |

### Search, filter, export

- **Search:** `name` LIKE only.
- **Filter:** Status (Active/Inactive).
- The API also accepts `from`/`to` date params implementing **overlap
  semantics** (`end_date >= from AND start_date <= to`) — the UI does
  not expose them.
- **Export** (`payroll-periods`): Name, Start Date, End Date, Status.

### Row actions

| Action | Gate | Effect |
|---|---|---|
| Edit | `payroll_period.edit` | opens the modal pre-filled (row data — no extra fetch, so **no `viewed` audit** from the page) |
| Close | `payroll_period.delete` | `DeleteConfirmation` ("This action cannot be undone.") → `DELETE`; the row is retained so attached payslips keep their period label |

## Add / Edit Payroll Period (modal)

Same `Modal` + `PayrollPeriodForm` for both (title flips
Add/Edit Payroll Period). All four fields:

| Field | Required | Rules |
|---|---|---|
| Name | ✔ | text, `max:255`; **unique per company + branch** — a second payroll period with the same name in the same branch/company context is rejected; identical names are allowed in *different* branches |
| Start Date | ✔ | `DateChooser`, `date` |
| End Date | ✔ | `DateChooser`, `date`, `after_or_equal:start_date`; the picker hard-blocks earlier dates via `minDate={start_date}` |
| Status | ✔ (default `active`) | `active` / `inactive` only — see *Operational gate* below |

Buttons: Cancel (red outline) · Create/Update Payroll Period (disabled
while saving).

## What a period actually controls

This is the entire functional weight of the page — a period row is a
plain `{name, start_date, end_date, status}`, and these are its only
effects:

1. **Payslip dedup key** — `payslips` has a unique index on
   `(employee_id, payroll_period_id)`; generation and manual create both
   skip/refuse a second payslip per employee per period. Deleting a
   period that holds payslips is therefore **blocked** (422) — the
   `nullOnDelete` FK would otherwise strip the dedup key and let an
   employee accumulate unlimited unperioded payslips.
2. **Assignment inclusion window** — allowance/deduction assignments
   count only when `[start_date, end_date]` overlaps the period
   (`start ≤ period.end AND end ≥ period.start`, nulls open).
3. **Labeling** — the period name is the `Period` column, the payslip
   view/print header, the report grouping label, and searchable text on
   the payslip list.
4. **Generation bucket** — Bulk Generate and Regenerate target a period.
5. **Operational gate** — `status = inactive` removes the period from
   payroll operations (details below).

### What `inactive` does (and doesn't do)

Flipping a period to **inactive** is the "stop new payroll work here"
switch — it is *not* an accounting close (existing payslips keep their
lifecycle):

- **Pickers** — `api/payroll-periods/search` returns active periods only;
  inactive ones vanish from the payslip form, Bulk Generate and
  Regenerate selectors. The payslip **list filter** opts back in with
  `?include_inactive=1` so history stays reportable.
- **Generate** — `POST api/payslips/generate` → **422** "Cannot generate
  payslips into an inactive payroll period."
- **Manual create** — `POST api/payslips` → **422** "Cannot create a
  payslip in an inactive payroll period."
- **Edit** — a payslip may not be *moved into* an inactive period (422
  "Cannot move a payslip into an inactive payroll period"); a draft
  already sitting in one stays editable so it can be corrected or moved
  out.
- **Regenerate** — an explicit inactive `payroll_period_id` → **422**
  "Cannot regenerate payslips in an inactive payroll period"; unscoped
  regeneration silently skips drafts tied to inactive periods.
- **Assignment auto-sync** — `PayslipSyncService` freezes drafts in
  inactive periods: allowance/deduction changes no longer rewrite their
  auto items.
- **Still allowed** — approve, mark-paid, cancel, delete, view/print on
  payslips already in the period (their journals, too). `inactive` gates
  *new work and auto-resync*, not the lifecycle of rows already created.
  A true ledger lock isn't implemented — see Findings.

## Cross-page effects

| Where | Effect |
|---|---|
| **Payslips** ([payslips.md](payslips.md)) | everything above — picker via `api/payroll-periods/search` (active-only; the list filter passes `include_inactive=1`), the **unaudited** `GET api/payroll-periods/{id}/lookup` supplies picker labels and item-window dates; unique name per branch/company, overlap guard, unique index enforce the dedup, `status` gates generate/create/edit-move/regenerate/auto-sync |
| **Payslip Reports** | `payrollPeriod` names are collected into the report's period label (`PayslipReportController`) |
| **Audit Trail** | `payroll_period` module rows on `created` / `updated` / `closed` / `viewed` (the `show` endpoint is a deliberate view; the payslip pickers use the unaudited `/lookup` endpoint) |
| **Branch scoping** | a period created under a branch context is owned by that branch (`branch_id` auto-stamped); restricted users see their own branch's periods **plus** company-level (NULL `branch_id`) periods — a period is treated as a shared calendar construct, so company-wide windows remain visible to every branch while branch-owned periods stay branch-private |
| **Company context** | `index` honors `BranchScope::applyContext` (`?company_id=`), so the shared company-context filter narrows the list |

## Findings & gaps

**None open.** This module's previous findings are now resolved and
documented as normal behavior:

- **Branch-owned rows** — `branchScopeIncludesSharedRows()` is `true`;
  company-level periods are shared across branches, branch-owned periods
  remain branch-private.
- **Soft-delete close workflow** — `DELETE` now soft-deletes the period
  (`deleted_at`); closed periods are hidden from pickers/lists but the
  row is retained so every attached payslip keeps its period label.

## Validation & error handling

### Client-side guards (no request sent)

| Guard | Behavior |
|---|---|
| Name, Start, End empty | `required` attribute |
| End before Start | picker disabled via `minDate` — server re-checks anyway |

### 422 validation errors

| Trigger | Message |
|---|---|
| `end_date` before `start_date` | "The end date field must be a date after or equal to start date." |
| Date window **overlaps** another period | `This period overlaps "{name}" ({start} → {end}).` — see overlap rule below |
| `status` not `active`/`inactive` | "The selected status is invalid." |
| `name` > 255, missing, or **duplicate** for this branch | required/max/duplicate messages |
| `payroll_period_id` label resolve | `GET api/payroll-periods/{id}/lookup` (unaudited) — the payslip form, table filter, and generate/regenerate modals use this instead of `show()` |
| DELETE (Close) a period | `Payroll period closed successfully` — the row is soft-deleted (`deleted_at`) but retained for linked payslips |

**Overlap rule (create & update):** a new/edited window may not overlap
a period the *same employees* could land in — a company-level
(`branch_id` NULL) period covers everyone and conflicts with anything;
a branch-owned period conflicts with company-level periods and other
periods of the same branch (checked against the `branch_id` the row
carries/will be stamped with). Two *different* branches may still run
parallel calendars. Editing a period excludes itself.

### 403 / 404

| Trigger | Message |
|---|---|
| Missing verb permission | generic 403 (e.g. `payroll_period.delete` absent → Close 403s — row action is hidden, but a direct call fails) |
| Period of another company, or a `branch_id` the user can't access | 404 model binding (scoped out) → "Failed to load/save payroll period" toast |

### Non-error behaviors

- Close (DELETE) is a **soft delete** — the `deleted_at` timestamp is set;
  the period is hidden from pickers/lists but the row is retained so every
  linked payslip keeps its period label. Existing payslips can still be
  viewed, printed, approved, paid, and cancelled.
- `api/payroll-periods/search` ignores permissions — returns up to 100
  newest-first active (non-soft-deleted) periods for any authenticated user in the company scope.
  It is **active-only by default**; pass `?include_inactive=1` for
  historical lookup (the payslip list filter does).
- A save failure leaves the modal open with the toast; nothing is
  half-written (server validates before touching the row).

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/payroll-periods` | list + export (`search`, `status`, `from`, `to`, sort: `name, start_date, end_date, status, created_at`) |
| `GET api/payroll-periods/search` | permission-free picker (name LIKE, `start_date` desc, ≤100); active-only unless `?include_inactive=1` |
| `GET api/payroll-periods/{id}` | single period — audited `viewed` (a deliberate view) |
|| || `GET api/payroll-periods/{id}/lookup` | permission-free label resolver used by payslip pickers and autoload — same payload as `show()` but deliberately **unaudited** |
| `POST api/payroll-periods` | create |
| `PUT api/payroll-periods/{id}` | update |
| `DELETE api/payroll-periods/{id}` | close (soft delete) — sets `deleted_at`; the row is retained so linked payslips keep their period label |

## Related documents

- [payslips.md](payslips.md) — primary consumer: dedup, windows, labels
- [employees.md](employees.md) — employees hold the assignments periods filter
- [departments.md](departments.md) — same modal-CRUD pattern
- [hrm-dashboard.md](hrm-dashboard.md) — payroll KPIs run on `pay_date`,
  not periods — periods are a grouping construct only
- Audit Trail — `payroll_period` module entries
