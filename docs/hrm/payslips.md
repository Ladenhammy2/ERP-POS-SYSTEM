# Payslips

> Employee payroll documents — generate them one at a time or in bulk for
> a payroll period, let salary + allowances + deductions auto-populate,
> then run the draft → approved → paid workflow with accounting journals
> posting at each step.

**Status:** draft
**Navigation:** Sidebar → Payroll & Compensation → Payslip
**Frontend:**
- `resources/js/modules/hrmbot/payslip/pages/PayslipPage.jsx` (list +
  Bulk Generate / Regenerate modals)
- `resources/js/modules/hrmbot/payslip/pages/PayslipFormPage.jsx`
  (create + edit)
- `resources/js/modules/hrmbot/payslip/pages/PayslipViewPage.jsx` (view)
- `resources/js/modules/hrmbot/payslip/components/PayslipTable.jsx` /
  `PayslipForm.jsx`
**Backend:** `app/Http/Controllers/HRMbot/PayslipController.php`,
`app/Services/HRMbot/PayslipSyncService.php`,
`app/Models/HRMbot/Payslip.php` (`recalculate()`)
**Permissions:** sidebar `payslip.manage`; API `api/payslips → @payslip`
(GET `payslip.view` · POST `payslip.create` · PUT `payslip.edit` · DELETE
`payslip.delete`) plus `api/payslips/generate` & `/regenerate` →
`payslip.create`, `…/approve` → `payslip.approve`, `…/mark-paid` →
`payslip.pay`, `…/pdf` → `payslip.print`
**Scope:** company-scoped via `BelongsToCompany` (`company_id` +
`BelongsToCompany` on `Payslip`); `index` also honours
`BranchScope::applyContext` for the shared company-context filter —
payslip rows inherit `branch_id` from their employee on create, update
and bulk generation — a payslip always lives where its employee lives.

---

## Purpose & Scope

**Purpose.** Produce and manage the payroll output per employee — the
payslip that says what someone earned, what was deducted, and what they
take home — for a single employee or the whole active workforce at once.

**In scope**

- The payslips list — columns, search, filters, export
- **Payslip generation workflow** — manual create, Bulk Generate for a
  period, Regenerate to re-sync drafts
- The create/edit form — employee + period pickers, read-only salary
  autofill, allowance/deduction items, payment details, live summary
- The view page and the printable PDF
- The status lifecycle — draft → approved → paid, and `cancelled` via a
  governed endpoint from any state — with the accounting journal each
  transition posts (and the journals cancel voids)
- Delete rules and every error the page can produce

**Out of scope**

- Payroll Periods (the buckets payslips group into) — Payroll Period page
- Allowance / Deduction *definitions* and *assignments* — their own
  pages; payslips only consume them
- Employee records — [employees.md](employees.md)
- The employee's own view of their payslips — self-service portal
  (`api/self/payslips`), a separate surface
- Payslip Reports tab — aggregate reporting over the same data

## Lifecycle

```
                 ┌────────────────────────────────────────┐
                 │         edit (draft only)              │
                 ▼                                        │
  [create] ──► DRAFT ──approve──► APPROVED ──mark-paid──► PAID
                 │                  │                    PAID: locked —
                 └──delete──► (gone)└──delete──► (gone)      edit & delete 403
                 │                  │                         │
                 └─────── cancel ───┴───────── cancel ────────┘
                                 │
                                 ▼
                            CANCELLED — deletable, not editable
```

- **Draft** — editable, deletable, regenerable. The only status where
  items/fields change.
- **Approved** — the UI offers no Edit button, but `update()` accepts
  approved payslips server-side and re-posts the accrual journal so
  amount corrections stay ledger-true; `pay_date` is stamped (existing
  or `now()`) so the row lands in the correct dashboard month; can be
  marked paid or deleted.
- **Paid** — edit and delete both 403, but **cancellable**: the
  governed `POST …/cancel` path voids the payment *and* accrual
  journals. `pay_date` is stamped (existing or now); posts the
  **payment journal** (`postPayslipPayment`).
- **Cancelled** — produced by `POST …/cancel` (`payslip.cancel`) from
  any status: drafts flip directly; approved voids the accrual journal;
  paid voids payment + accrual. Cancelling an approved/paid payslip
  carries the same **maker-checker** as approve (the generator can't
  cancel their own run without `payslip.manage`); drafts have no
  journal so any `payslip.cancel` holder may clear them. Deletable but
  not editable.

Journal posts run **inside the same transaction** as the status flip
(approve / mark-paid / cancel / delete / approved-edit journal sync).
`PostingService::safely` is best-effort by default — a posting failure
is logged, flagged in `acc_posting_failures`, audited and notified to
admins, committing atomically with the operation; a later successful
repost self-heals the flag. With `accounting.required` enabled the
failure rethrows as a 422 and the whole transaction — including the
status flip — genuinely rolls back. When the module isn't installed,
every call is a no-op.

## List page

Header: "Payslips — Generate and manage employee payslips." plus, for
`payslip.create`, two buttons: **Bulk Generate** (violet) and
**Regenerate** (amber).

`useServerTable('api/payslips', defaultSort: 'created_at desc')`.

### Columns

| Column | Source | Notes |
|---|---|---|
| Payslip # | `payslip_number` | `PAY-{year}-{seq:5}`, title cell, sortable |
| Employee | `employee.first_name last_name` | `—` if missing; sorts by name |
| Period | `payroll_period.name` | `—` on legacy unperioded rows only — the field is required on create/edit |
| Gross | `gross_pay + currency_code` | second line `gross_pay_2` when a `_2` currency exists |
| Allowances | `total_allowances` | green; `_2` second line |
| Deductions | `total_deductions` | `_2` second line |
| Net Pay | `net_pay` | bold indigo; `net_pay_2` second line |
| Status | `status` | draft grey · approved blue · paid green · cancelled red |
| Actions | menu below | per-row, per-permission |

### Search & filters

- **Search:** payslip number, employee number, employee first/last/full
  name, payroll-period name.
- **Filters:** Employee (shared `EMPLOYEE_FILTER` async picker), Status
  (4 options), Payroll Period (async `api/payroll-periods/search`),
  Currency — hardcoded `USD EUR GBP KES UGX TZS ZMW`.
- **Export** (`payslips`): #, Employee, Period, Gross, Allowances,
  Deductions, Net Pay, Status, Pay Date — all amount columns as
  `{amount} {currency}`.

### Row actions

| Action | Shows when | Effect |
|---|---|---|
| View | always | → `payslip.view` page (logs a `viewed` audit row) |
| Print | `payslip.print` | opens `api/payslips/{id}/pdf` in a new tab |
| Edit | `payslip.edit` **and** `status === 'draft'` | → `payslip.edit` |
| Approve | `payslip.approve` **and** `status === 'draft'` | `POST …/approve` |
| Mark Paid | `payslip.pay` **and** `status === 'approved'` | `POST …/mark-paid` |
| Cancel | `payslip.cancel` **and** `status !== 'cancelled'` | confirm dialog (message names the journals it voids) → `POST …/cancel` |
| Delete | `payslip.delete` **and** `status !== 'paid'` | confirm dialog → `DELETE` |

## Payslip generation workflow

Three ways payslips come into existence — all producing identical
records.

### 1 · Manual — "Add Payslip" (`payslip.add`)

Single-employee form (next section). Selecting the employee pulls their
salary/currencies into read-only fields; picking a period auto-loads
their active allowances & deductions as editable items.

### 2 · Bulk Generate (`POST api/payslips/generate`)

Header → **Bulk Generate** modal → pick a Payroll Period (required,
async select on `api/payroll-periods/search` — **active periods only**;
inactive periods can't be picked) → **Generate**.

Server side, in one transaction per run:

0. **Period gate** — an `inactive` target → **422** "Cannot generate
   payslips into an inactive payroll period."
1. Take all **active** employees (optionally narrowed by `employee_ids`
   — the UI doesn't expose that, the API does).
2. For each: if a payslip already exists for `(employee, period)` →
   **skip** (counted, never duplicated).
3. Otherwise create a **draft** payslip — number `PAY-{year}-{seq}`,
   `basic_salary`/`currency`/`salary_2`/`currency_2` copied from the
   employee record, `tax_amount = 0`, `payment_method = bank_transfer`,
   `pay_date = null`, `status = draft`, `created_by` = current user.
4. **Auto-populate items** from the employee's assignments (see *Item
   auto-population* below).
5. `recalculate()` → totals; count `created`.

Response toast: *"Generated {n} payslip(s), skipped {m} existing."* —
safe to re-run; reruns only add newcomers. The response data also
carries `dropped_items` — assignments skipped by the currency gate —
and the page raises a second **warning toast** naming them ("N
assignment(s) skipped — currency doesn't match the payslip currencies:
Housing (EUR), …").

### 3 · Regenerate (`POST api/payslips/regenerate`)

Header → **Regenerate** modal → optional period ("All periods" = every
draft; the picker is active-only) → **Regenerate**.

An explicit **inactive** period → **422** "Cannot regenerate payslips in
an inactive payroll period." With no period picked, the scope itself is
restricted to drafts in **active** periods (and legacy unperioded rows)
— drafts tied to an inactive period stay frozen.

`PayslipSyncService` takes every **draft** payslip in scope and
**rebuilds its auto-populated items** (`is_manual = false` rows are
deleted and re-created) from the employee's *current* allowance/deduction
assignments + `recalculate()`. **Manually added rows
(`is_manual = true`) are preserved** — the same merge applies when an
assignment change auto-syncs the employee's drafts. The doc in the modal
says it plainly: approved and paid payslips are untouched — their items
are a frozen snapshot. Currency-dropped assignments come back in
`dropped_items` and raise the same warning toast as generate.

Every item row carries `is_manual`: sync-populated rows are `false`,
rows added through the form's *Add Allowance / Add Deduction* links are
`true` (badge shown in the form), and API-submitted rows without the
flag default to `true` — an unmarked custom row is never silently
deleted by a later re-sync.

### Item auto-population rules (generate, form-autoload & regenerate)

Identical logic in all three paths (form duplicates it client-side for
the preview):

- **Candidate set:** the employee's `EmployeeAllowance` /
  `EmployeeDeduction` assignments whose `[start_date, end_date]`
  **overlaps the period** (`start_date ≤ period.end` AND
  `end_date ≥ period.start`; null bounds are open).
- The underlying **allowance/deduction must be `active`** — inactive
  definitions are skipped even if the assignment is in-window.
- **Currency gate:** the item's currency (assignment override `?
  currency_code` else definition's) must equal `currency_code` **or**
  `currency_code_2` of the payslip — anything else is dropped **but
  reported**: `PayslipSyncService::skipped()` collects each drop, the
  generate/regenerate responses carry it as `dropped_items` (per
  employee), the page raises a warning toast listing names, and the
  form's autofill shows the same names inline under the affected
  section (fix via the employee's `currency_2` or the assignment's
  currency override).
- **Amount resolution:** assignment `amount` if set → else `type=fixed`
  uses the definition's `amount` → else `type=percentage` uses
  `base × percentage / 100`, where the base is `salary_1` for
  `calculation_base = basic_salary`, and for `gross_salary` it is
  **salary_1 + every primary-currency allowance resolved earlier in the
  two-pass populate** (fixed, overrides, and percentage-on-basic items —
  percentage-on-gross items never feed the base, so ordering and
  circularity can't occur). Percentage math always runs on the primary
  currency's `salary_1` axis regardless of the item's own currency.
- **Unpaid leave deductions** (`is_paid=false` leave types): approved
  requests overlapping the period add one `Unpaid leave — {type}
  (N day(s))` deduction item per type **per payslip currency** —
  `salary_{1|2} × overlapping working days ÷ the period's working
  days` (same `WorkingDayService` leave counts with — see
  leave-management.md *Day counting*), capped at
  that salary; half-days prorate by `total_days`/span. Recomputed on
  every sync and triggered by leave approvals / type `is_paid` flips;
  period-less payslips skip it (no window). The sync triggers on
  allowance/deduction *assignment* mutations, advance-salary approvals,
  and leave approvals — never on leave *submission* (pending deducts
  nothing).

### Payslip numbers

`PAY-{current year}-{5-digit sequence}`, sequential per company per year
via `NumberSequence` (`hrmbot.payslip:{company}:{year}`) — no gaps are
reused after deletes.

## Add / Edit Payslip (`payslip.add` / `payslip.edit`)

`PayslipFormPage` — edit first `GET api/payslips/{id}/edit` — the
dedicated, deliberately **unaudited** form payload (same shape as
`show()`; loading a record to edit it isn't a "viewed" event — the
eventual save writes the real `updated` row) — then the same form
pre-filled with its items.

### Employee & Period

| Field | Required | Behavior |
|---|---|---|
| Employee | ✔ | `AsyncSelect` on `api/employees/search` (sublabel = employee # / email). On select: `GET api/employees/{id}` autofills salary + both currencies into the **read-only** salary fields, then auto-loads items and runs the duplicate check |
| Payroll Period | ✔ | `AsyncSelect` (required) on `api/payroll-periods/search` — **active periods only** (sublabel `start → end`). On select: re-loads items for the period + duplicate check. **One payslip per employee per period** — a duplicate shows the red warning *"A payslip already exists for this employee in the selected period. You cannot create a duplicate."* and the submit button does nothing; the server answers 409 on create **and** on edit (an edit can't move the payslip onto an occupied employee+period pair). Unperioded payslips can't be created — every payslip has a dedup key; legacy NULL-period rows are grandfathered but must pick a period on their next edit. A payslip already in an **inactive** period stays editable; moving one *into* an inactive period → 422 |

### Salary sections (primary + optional secondary)

| Field | Required | Rules |
|---|---|---|
| Basic Salary | ✔ | **read-only** — comes from `employee.salary_1`; server: numeric ≥ 0 |
| Currency | ✔ | **read-only** — `employee.currency_1` (default: company `default_currency_code`); 3 chars |
| Tax Amount | — | editable number ≥ 0 — the only salary-side field you can type |
| Basic Salary (2) | — | read-only — `employee.salary_2` |
| Currency (2) | — | read-only — `employee.currency_2` |
| Tax Amount (2) | — | editable — appears only when a secondary currency exists |

### Allowances & Deductions items

Two columns, each with an "Add" link producing rows of
`name · currency · amount`:

- **Currency is a 2-option select** — only `currency_code` and
  `currency_code_2` are offerable (items in any other currency can't be
  expressed).
- Rows are free-form: name text + amount number; the trash icon removes.
- On submit only rows with **both** name and amount are sent.
- Manually added rows show a **manual** badge; auto-loaded rows are
  unmarked. On re-autofill (employee/period change) or Regenerate, only
  the auto rows are replaced — manual rows survive.
- **Edit:** the item list is delete-and-recreate — submitting `items`
  wipes all existing rows and inserts the submitted set; omitting `items`
  leaves them untouched.

### Payment Details

| Field | Required | Options / rules |
|---|---|---|
| Pay Date | — | `DateChooser`; approve and mark-paid fill it automatically when empty, and an edit preserves the existing date when the field is left blank — `pay_date` can never be NULL on an approved/paid payslip |
| Payment Method | ✔ | `bank_transfer` (default) · `cash` · `cheque` · `mobile_money` |
| Pay From Account | — | **only renders when the Accounting module is enabled** — async-loaded `accounting/api/payment-accounts`; "Auto — from payment method" = null. Without Accounting the column is inert and must be null |
| Status | — | **not a form field** — the server pins new payslips to `draft` (`status` if sent must be `draft`) and locks edits to the current status (`in:<current>`); transitions only happen through the Approve / Mark Paid endpoints |
| Notes | — | textarea (2 rows) |

### Summary (live, per currency)

Recomputed on every keystroke, two columns when `currency_2` exists:

`Gross = basic_salary + Σ allowances(cur)` · `Net = gross − Σ
deductions(cur) − tax(cur)` — identical to the server-side
`Payslip::recalculate()`, which re-derives the same totals on save
(client totals are never trusted).

Buttons: Cancel (red outline) · Create/Update Payslip (disabled while
saving).

## View Payslip (`payslip.view`)

`GET api/payslips/{id}` → `PayslipViewPage` (logs `viewed`).

- **Header card:** Employee, Employee #, Department, Job Title · Period,
  Pay Date, Payment Method, Status badge.
- **Per-currency sections** (side-by-side when `_2` exists):
  *Earnings* — Basic Salary + allowance rows → **Gross Pay**;
  *Deductions* — deduction rows ("No deductions" when empty) + Tax row →
  **Total Deductions**; footer bar → **Net Pay**.
- **Notes** card when set; footer meta: Generated date + payslip number.
- `PayslipView.jsx` (the printable modal component) exists in the bundle
  but is **unused** — this page is the view.

## Print / PDF (`payslip.print`)

Row action **Print** opens `GET api/payslips/{id}/pdf` in a new tab — a
DomPDF render of `resources/views/payslips/pdf.blade.php` streamed as
`payslip-{number}.pdf`, with the company logo embedded when the company
record carries `logo_path` (resolved from `public/` or `storage/app/public/`).

## Status actions & accounting effects

| Action | Gate | Server behavior |
|---|---|---|
| Approve | `payslip.approve`, draft only | **SoD:** the user who *created* the payslip (`created_by`) cannot approve it unless they hold `payslip.manage`; legacy null-creator rows are approvable by anyone with the code. Flips status, stamps `pay_date` (existing or now) + posts the **accrual journal** (`payslip_accrual`) |
| Mark Paid | `payslip.pay`, approved only | `pay_date` = existing or now; `payment_account_id` may be supplied (validated as an active company payment account); posts the **payment journal** |
| Cancel | `payslip.cancel`, non-cancelled | flips `status` to `cancelled`; **voids the accrual journal** on approved, **payment + accrual** on paid (`voidSource`); SoD on approved/paid — the generator can't cancel their own run without `payslip.manage` (drafts exempt — no journal posted) |
| Delete | `payslip.delete`, non-paid | **Voids the accrual journal** (`voidSource`), then deletes the payslip + items |
| Edit | `payslip.edit`, non-paid/non-cancelled | revalidates everything, rebuilds items when sent, `recalculate()`; `status` is locked to the current value (`in:<current>` — edits can never move the lifecycle), then the journal syncs to that status: approved → accrual re-post; draft → void accrual |

`AccountingPoster` is a proxy: when the Accounting module isn't
installed/bound every post is a no-op — payroll works standalone and the
ledger appears when the module exists. Posts run inside the operation's
transaction, so failure flags (`acc_posting_failures`) commit atomically
and `accounting.required` mode can roll the operation back.

## Cross-page effects

| Where | Effect |
|---|---|
| **Employees** ([employees.md](employees.md)) | `employees.salary_1/2` + `currency_1/2` drive every autofill and generation; **deleting an employee cascade-deletes their payslips** — payroll history dies with the employee record |
| **Departments** | payslip rows join `employee.department` for the view page and export labels |
| **Allowance/Deduction pages** | payslip items are a *snapshot* of assignments at generation time — editing an assignment later does **not** touch existing payslips until Regenerate; deactivating the definition removes it from future generation |
| **Payroll Periods** | the dedup key (`employee + period`) and a **required** field — every new payslip belongs to a period; period dates bound which assignments count; an **inactive** period can't be picked, generated/created into, moved onto, or regenerated, and its drafts stop auto-syncing (existing payslips keep their lifecycle — approve/pay/cancel/delete still work); a period can be **closed** (soft-deleted) even with payslips — the row is retained so every linked payslip keeps its period label; closed periods are hidden from payslip pickers; overlapping date windows are rejected on create/edit; period **name** is unique per branch/company; the payslip pickers resolve labels via the unaudited `GET api/payroll-periods/{id}/lookup` |
| **HRM Dashboard** | Payslips Paid KPI, payroll/allowances/deductions/net totals and both charts read `payslips` with `status = 'paid'` — committed-but-unpaid (approved) rows appear only in the Recent Payroll Runs table; drafts and cancelled never count |
| **Reports → Payslip Reports** | aggregate over the same statuses |
| **Accounting module** | accrual + payment journals on approve/pay; the Pay From Account picker only exists when Accounting is on |
| **Audit Trail** | `payslip` module rows: `created`, `updated`, `deleted`, `viewed` (`show()` only — the View page; edit-load goes through the unaudited `/edit` endpoint), `approved`, `cancelled`, and mark-paid (logged as `updated` with description "Marked payslip as paid") |
| **Employee self-service** | `api/self/payslips{,/{id}}` — the linked employee sees only their own payslips |
| **NumberSequence** | consumes `hrmbot.payslip:{company}:{year}` — shared counter with manual creates |

## Findings & gaps

_None open._ Resolved during this pass: status dropdown could forge
approved/paid (forms are now draft-pinned, transitions only via the
governed endpoints); `gross_salary` percentage base was dead config
(two-pass resolution); currency-mismatched assignments dropped silently
(now reported via `dropped_items` + warnings); regenerate destroyed
manual items (`is_manual` rows survive); paid was terminal and
`cancelled` had no producer (governed `POST …/cancel` + `payslip.cancel`
+ SoD); per-period dedup gap and optional period (`payroll_period_id`
now required on create/edit, update-side dedup added); `show()` audit
noise on edit-load (unaudited `/edit` endpoint); journal posts ran
outside the transaction (now inside — atomic failure flags and real
rollback under `accounting.required`).

## Validation & error handling

### Client-side guards (no request sent)

| Guard | Behavior |
|---|---|
| Duplicate employee+period | red inline warning; submit silently no-ops (`if (duplicateWarning) return`) |
| Employee, Payroll Period, Basic Salary, Currency, Payment Method | `required` (salary fields are read-only — effectively always filled once an employee is picked) |
| Items missing name or amount | silently **dropped** from the payload (not an error) |

### 409 Conflict

| Trigger | Message |
|---|---|
| `store` or `update` landing on an existing employee+period | "A payslip already exists for this employee in the selected payroll period." |

### 422 validation errors (server)

| Trigger | Message |
|---|---|
| `employee_id` / `payroll_period_id` / `employee_ids.*` foreign or missing | "The selected … is invalid." |
| `basic_salary` non-numeric/negative, `currency_code` ≠ 3 chars | numeric / size messages |
| `payment_method` outside the 4 values; `status` ≠ `draft` on create or ≠ the current status on update | "The selected … is invalid." — a forged lifecycle value 422s, it cannot slip through |
| `items.*` missing type/name/amount/currency, or a bad `type` | per-item "The items.*…" messages |
| `payment_account_id` non-null without Accounting, or not an active company payment account with it | "The selected payment account id is invalid." |
| `generate`, `store` or `update` without a period | "The payroll period id field is required." |
| `generate` / `regenerate` targeting an **inactive** period | "Cannot generate payslips into / regenerate payslips in an inactive payroll period." (422) |
| `store` into an inactive period | "Cannot create a payslip in an inactive payroll period." (422) |
| `update` moving a payslip **into** an inactive period | "Cannot move a payslip into an inactive payroll period." (422) — unchanged-period edits of payslips already inside one are allowed |

### 403 / 404

| Trigger | Message |
|---|---|
| Edit a `paid`/`cancelled` payslip | "Cannot edit a paid or cancelled payslip" |
| Delete a `paid` payslip | "Cannot delete a paid payslip" |
| Approve a non-draft | "Only draft payslips can be approved" |
| Approve own payslip without `payslip.manage` | "You cannot approve a payslip you generated." |
| Mark-paid a non-approved | "Only approved payslips can be marked as paid" |
| Cancel an already-cancelled payslip | "Payslip is already cancelled" |
| Cancel own approved/paid payslip without `payslip.manage` | "You cannot cancel a payslip you generated." (422) |
| Missing verb permission anywhere | generic 403 |
| Payslip of another company / deleted | 404 binding → "Failed to load payslip" toast |

### Non-error behaviors

- Bulk generate **skips** existing — a re-run is a no-op diff, not an
  error.
- Regenerate with no drafts in scope → "Regenerated 0 draft payslip(s)…"
- A failed employee-autofill (`api/employees/{id}` error) silently keeps
  defaults — salary fields stay blank/readonly.
- PDF on a deleted/foreign id → 404 (new tab shows the error response,
  not a toast).

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/payslips` | list + export (`search`, `employee_id`, `payroll_period_id`, `status`, `currency_code`, sort allowlist: `payslip_number, employee, payroll_period, gross_pay, net_pay, status, created_at`) |
| `POST api/payslips` | manual create |
| `POST api/payslips/generate` | bulk draft generation `{payroll_period_id, employee_ids?}` |
| `POST api/payslips/regenerate` | re-sync draft items `{payroll_period_id?, employee_ids?}` |
| `GET api/payslips/{id}` | view page load (audited `viewed`) |
| `GET api/payslips/{id}/edit` | edit-form load — same payload, deliberately unaudited (`payslip.edit`) |
| `PUT` / `POST api/payslips/{id}` | update (both verbs registered) |
| `DELETE api/payslips/{id}` | delete non-paid + void accrual |
| `POST api/payslips/{id}/approve` | draft → approved + accrual journal |
| `POST api/payslips/{id}/mark-paid` | approved → paid + payment journal `{payment_account_id?}` |
| `POST api/payslips/{id}/cancel` | any status → cancelled; voids accrual (approved) / payment+accrual (paid); `payslip.cancel` + SoD |
| `GET api/payslips/{id}/pdf` | streamed PDF (`payslip.print`) |
| `GET api/employees/search`, `GET api/employees/{id}` | picker + autofill |
| `GET api/payroll-periods/search`, `GET api/payroll-periods/{id}` | period picker + period dates for item filtering |
| `GET api/employee-allowances/employee/{id}`, `GET api/employee-deductions/employee/{id}` | form autoload of items |
| `GET accounting/api/payment-accounts` | Pay From Account list (Accounting module only) |

## Related documents

- [employees.md](employees.md) — salaries/currencies that feed every
  payslip; delete cascade
- [departments.md](departments.md) — department shown on the slip
- [hrm-dashboard.md](hrm-dashboard.md) — every payroll KPI reads this table
- Payroll Period page — the generation bucket
- Allowance / Deduction pages — the assignments items snapshot
- Audit Trail (Account sidebar) — `payslip` module entries
