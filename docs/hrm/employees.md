# Employees

> The staff master record — list, search, create, edit and delete
> employees, each carrying personal details, job assignment, dual-currency
> salary, and bank/tax information.

**Status:** draft
**Navigation:** Sidebar → People → Employee
**Frontend:**
- `resources/js/modules/hrmbot/employee/pages/EmployeePage.jsx` (list)
- `resources/js/modules/hrmbot/employee/pages/EmployeeAddPage.jsx` (create)
- `resources/js/modules/hrmbot/employee/pages/EmployeeEditPage.jsx` (edit)
- `resources/js/modules/hrmbot/employee/components/EmployeeForm.jsx` /
  `EmployeeTable.jsx`
**Backend:** `app/Http/Controllers/HRMbot/EmployeeController.php`
**Endpoints:** `Route::apiResource('api/employees')` +
`GET api/employees/search` + `GET api/employees/{id}/lookup`
(lightweight, unaudited label resolver for pickers — returns id, name,
first/last name, employee_number/code)
**Permissions:**
- Sidebar item: `employee.manage`
- API per verb (`CheckPermission` map `api/employees → @employee`):
  GET `employee.view` · POST `employee.create` · PUT/PATCH `employee.edit`
  · DELETE `employee.delete`
- UI gates: Add Employee `employee.create`, row Edit `employee.edit`, row
  Delete `employee.delete`
- **Sidebar/API asymmetry is the module-wide convention, not a gap:**
  every HRM sidebar link gates on `X.manage` (sidebar shows *management*
  surfaces), while each API verb holds its own granular code. A role
  holding only `employee.view` gets no sidebar link but can still load
  the list via direct URL — the API correctly honors the verb it holds.
  `employee.manage` satisfies every verb through the `{ns}.manage`
  prefix expansion.
**Scope:** company + branch scoped via `BelongsToCompany` — employees
carry `branch_id` (`branchScopeIncludesSharedRows() = false`, so
restricted users see only their branches' employees). Once the company
has any branch, `branch_id` is **required** on create/edit — a NULL
branch would make the record invisible to every branch-restricted user.
Restricted users may only assign their own branches
(`BranchScope::assertCanAccess`).

---

## Purpose & Scope

**Purpose.** Maintain the company's staff registry — the single record
every other HRM feature hangs off: payroll (payslips, allowances,
deductions), leave (balances, requests), attendance, weekly plans,
deliveries, documents and shift assignments all point back to the
employee row.

**In scope**

- The employees list — columns, search, three filters, export
- Create employee (`employee.add`) — the four-section form, all 26
  fields (including the optional login-account link), profile-picture upload
- Edit employee (`employee.edit`) — same form pre-filled, file replace
- Delete employee — confirmation dialog and the cascade it triggers
- Automatic side effects — leave-balance seeding, audit logging

**Out of scope**

- Departments, leave types, shifts and other pickers' own management —
  their own docs
- Employee self-service portal — a separate `api/self` surface for the
  `employee` role

## List page

`EmployeePage` wraps the shared `DataTable` over
`useServerTable('api/employees', defaultSort: 'name', dir: 'asc')`.

### Columns

| Column | Source | Notes |
|---|---|---|
| Employee # | `employee_number` | sortable |
| Name | `first_name middle_name last_name` | composed client-side; sorts on first+last name |
| Email | `email` | sortable |
| Department | `department.name` | `—` when unassigned; sorts via join |
| Job Title | `job_title` | sortable |
| Status | `status` | `active` / `inactive` |
| Salary 1 | `salary_1 + currency_1` | company decimal precision; `—` when empty |
| Salary 2 | `salary_2 + currency_2` | `—` when empty |
| Actions | Edit / Delete menu | permission-gated per code |

### Search

Server-side `LIKE` over: employee number, first name, last name, the
concatenated full name, email, phone, job title **and** department name.

### Sorting

Column clicks send `sort` + `dir`; the server sorts through a fixed
`SortsTable` allowlist — `employee_number, name, email, department,
job_title, status, salary_1, salary_2, created_at`. Any key outside the
list (only reachable via hand-crafted requests) degrades to the
first-name-ascending default — deliberately, so arbitrary-column sorting
is impossible.

### Filters

| Filter | Options | Param |
|---|---|---|
| Department | async select on `api/departments/search` (resolves via `api/departments/{id}/lookup`) | `department_id` |
| Type | Full Time · Part Time · Contract · Intern | `employment_type` |
| Status | Active · Inactive | `status` |

### Header action & export

- **Add Employee** (primary button, `employee.create`) → `employee.add`
- Export is server-side (`exportable`, filename `employees`) with these
  columns: Employee #, Name, Email, Department, Job Title, Status,
  Salary 1, Salary 2 — respecting the active search/filters/sort.

### Row actions

| Action | Permission | Behavior |
|---|---|---|
| Edit | `employee.edit` | navigates to `employee.edit` with the row's id |
| Delete | `employee.delete` | opens the confirmation dialog → `DELETE api/employees/{id}` |

Non-table mode: calling `GET api/employees` with **no** pagination/sort/
export params returns the *full* employee list ordered by first name —
this is what feeds simple employee pickers elsewhere. (The richer picker
endpoint is `api/employees/search`.)

## Add Employee (`employee.add`)

`EmployeeAddPage` renders `FormContainer` ("Add Employee — Enter the
employee's personal, job, and salary details.") around `EmployeeForm`,
submits as `multipart/form-data` POST (empty strings/nulls are stripped
from the payload — **except `user_id`**, which is sent even when empty so
clearing the picker unlinks the account). On success: toast *"Employee
created successfully"* and back to the list.

**Idempotent create:** the page mints a `client_request_id` once per form
instance (`useIdempotentSubmit`) and sends it with the POST; `employees`
carries a `UNIQUE (company_id, client_request_id)` index, so a network
retry, replayed request or double-click collapses onto the row the first
attempt created (replay returns **200 + the original row**, not 201).
A ref-based `guard()` also drops a second invocation while the first is
in flight — before React can re-render the disabled button. Absent keys
(NULL) are never deduplicated, so direct API callers without a key keep
normal behavior.

### Section 1 — Personal Details

| Field | Required | Rules / options |
|---|---|---|
| Profile Picture | — | file input (`image/*`), preview thumbnail; server: `image`, `mimes:jpg,jpeg,png,webp`, `max:2048` KB. Stored to `storage/employees/…`. **Help text says GIF — the server rejects GIF** and accepts WEBP (not mentioned) |
| Employee Number | ✔ | string, **unique within the company** (`TenantRule::unique` — same number may exist in other companies) |
| Email | ✔ | valid email, **unique within the company** |
| First Name | ✔ | string ≤ 255 |
| Middle Name | — | string ≤ 255 |
| Last Name | ✔ | string |
| Phone | — | string |
| Gender | — | select: `male` · `female` · `other` (blank = unset) |
| Date of Birth | — | `DateChooser`, valid date |
| National ID | — | string |
| Address | — | textarea (2 rows, full width) |
| Emergency Contact Name | — | string |
| Emergency Contact Phone | — | string |

### Section 2 — Job Details

| Field | Required | Rules / options |
|---|---|---|
| Department | — | `AsyncSelect` on `api/departments/search` (label = name, sublabel = code); server: `TenantRule::exists('departments')` — must exist **in this company** |
| Branch | ✔ when the company has branches | `AsyncSelect` on `api/branches/search` (restricted users see only their branches); hidden when the company has none. Defaults to the session working location, or the single accessible branch. Server: `TenantRule::exists('branches')` + `BranchScope::assertCanAccess` |
| Job Title | ✔ | string |
| Date of Hire | — | `DateChooser`, valid date |
| Employment Type | ✔ | select: `full_time` · `part_time` · `contract` · `intern`; default `full_time` |
| Status | ✔ | select: `active` · `inactive`; default `active` |
| Linked User Account | — | `AsyncSelect` on `api/users/search?unlinked_only=1&current_employee_id=…` — lists only users not already linked to another employee, plus the one currently linked. Server: `TenantRule::companyUser` (must be a member of this company) + `TenantRule::unique('employees','user_id')` — one login ↔ one employee. Clearing the field on edit unlinks the account. The same link is also manageable from the Users page's employee picker |

### Section 3 — Salary Details

| Field | Required | Rules / options |
|---|---|---|
| Primary Salary (`salary_1`) | ✔ | number ≥ 0, step 0.01 |
| Primary Currency (`currency_1`) | ✔ | `AsyncSelect` on `api/currencies/search`, value = currency **code**; default `USD`; ≤ 5 chars. `required` — a hidden required input blocks empty submit client-side |
| Secondary Salary (`salary_2`) | paired | number ≥ 0, step 0.01 — the optional second-currency salary. **Required when `currency_2` is set** (`required_with`), and the form flips it to `required` live |
| Secondary Currency (`currency_2`) | paired | same picker. **Required when `salary_2` is set** (`required_with`); the `AsyncSelect` hidden-input guard enforces it client-side too |

### Section 4 — Bank & Tax Details

| Field | Required | Rules / options |
|---|---|---|
| Bank Name | — | string |
| Bank Account | — | string |
| Tax ID | — | string |

Buttons: **Cancel** (`danger_outline`, back to list) · **Create
Employee** (primary, disabled while saving — caption becomes
"Saving...").

## Edit Employee (`employee.edit`)

`EmployeeEditPage` first `GET api/employees/{id}` — **that call itself
writes a `viewed` audit-log entry** — then renders the same form
pre-filled, with the saved photo as the preview.

Differences from create:

- Submit is `POST api/employees/{id}` with `_method=PUT` (Laravel method
  spoof, required for multipart uploads).
- The submit button reads **Update Employee**.
- Choosing a new photo replaces `profile_picture`; leaving the input
  empty keeps the old photo. The old file is **not** removed from
  storage.
- If the fetch fails (deleted record, foreign employee, no permission)
  the page toasts *"Failed to load employee"* and stays on the loading
  skeleton — navigate back manually.

## Delete employee

"Delete {first} {last}? — Are you sure you want to delete this employee?
This action cannot be undone." → confirm issues
`DELETE api/employees/{id}`.

**This is a hard delete with a full cascade — there is no recycle-bin
entry.** Every table that references `employee_id` cascades on delete:

payslips · employee allowances · employee deductions · leave balances ·
leave requests · weekly plans · deliveries · employee documents ·
attendance events, daily records, exceptions, corrections and offline
queue · shift assignments & shift instances.

Deleting an employee therefore erases their **entire** HR history —
payroll, attendance, leave, documents. To remove someone from active duty
while keeping history, set **Status = inactive** instead.

## Cross-page effects — what an employee touches

The employee record is the hub of the whole HRM module. Every effect
below is verified in code.

### The employee picker (`api/employees/search` + `GET api/employees/{id}/lookup`)

Ten screens resolve employees through the same two endpoints. Selected
labels resolve through the **non-audited `/lookup`** — `GET
api/employees/{id}` (`show`) is reserved for real record views (the
payslip form's salary autofill still uses it, and writes a `viewed`
audit row per selection).
**The search endpoint is active-only by default** — `?include_inactive=1`
opts out (the shared `FilterDropdown` employee filter passes it so
reports can still filter on leavers' history):

| Consuming page | What it does with the employee |
|---|---|
| **Payslip form** | Selecting an employee calls `GET api/employees/{id}` and **autofills the payslip** — `salary_1`→basic salary, `currency_1`, `salary_2`/`currency_2`→secondary salary — then loads the employee's allowances and runs the duplicate-payslip check. Editing an employee's salary changes what *future* payslips pre-fill (existing payslips keep their snapshot) |
| **Leave Request form** | assigns the request to the employee |
| **Leave Balance form** | allocates/adjusts balance per employee |
| **Allowance assignment form** | attaches an allowance to the employee |
| **Deduction assignment form** | attaches a deduction |
| **Shift Assignment form** | puts the employee on a shift |
| **Weekly Plan form** | plans the employee's week |
| **Delivery form** | assigns the delivery |
| **User form (Users admin)** | links a login to an employee — uses `?unlinked_only=1&current_user_id=…` so only unlinked employees (plus the already-linked one) appear; the already-linked employee stays selectable even when inactive |
| **Shared `FilterDropdown`** | registers the employee filter for every page mounting it — reports, lists |

### Effects of changing employee data

| Change | Ripples to |
|---|---|
| **Status → inactive** | **`api/employees/search` defaults to `status='active'`** (same convention as departments) — inactive employees disappear from every assignment picker (payslips, leave, allowances, deductions, shifts, plans, deliveries) and can't receive new records. Report/history filters still see them via `?include_inactive=1`, and the Users-page link picker keeps an already-linked inactive employee selectable. Rows already referencing an inactive employee still resolve via `api/employees/{id}` — existing selections render fine |
| **Salary fields edited** | Payslip form autofills for *new* payslips; dashboard payroll KPIs are unaffected (they read payslips, not employee rows) |
| **Department changed** | Employee list department column + filter, employee search hits, department headcounts in any breakdown |
| **Employee deleted** | **Total history wipe** — cascades: payslips, allowance/deduction assignments, leave balances + requests, weekly plans, deliveries, documents, all attendance records (events/daily/exceptions/corrections/offline queue), shift assignments & instances. Also nulls any `users.department_id`-style references and orphans the linked **user account** (`employees.user_id` dangling) |
| **Employee created** | `EmployeeObserver` seeds Leave Balances for every active leave type (current year, `default_days`) — immediately visible on the Leave Balances page |
| **Name / email / number edited** | Every list, report and document that renders employee name reflects it (references are by id); old/new values land in the audit trail |

### Effects of *reading* employee data

- **`GET api/employees/{id}` writes a `viewed` audit row** — and it's the
  `resolveEndpoint` for **all ten pickers**. Opening an edit form,
  resolving a selected filter chip, or the payslip form loading an
  employee each produce an audit entry. Expect the Audit Trail's
  `employee` module to be noisy with `viewed` rows (unlike departments,
  which have a dedicated unaudited `/lookup`).

### Login / self-service link

- `employees.user_id` ties an employee to a login user. At
  `api/user`/login the backend resolves the linked employee →
  `is_employee`, `employee_id`, company — powering the **employee
  self-service portal** (`api/self`) for the permissionless `employee`
  role. Unlinking/deleting the employee strands that account's portal.
- The link is editable from **both sides**: the employee form's
  *Linked User Account* picker (filtered to unlinked users +
  the current one via `api/users/search?unlinked_only=1&current_employee_id=…`)
  and the Users page's employee picker (filtered the mirror-image way via
  `api/employees/search?unlinked_only=1&current_user_id=…`). Both enforce
  one-login↔one-employee; the Users page additionally clears the other
  employee's link silently on reassignment while the employee form 422s
  on a taken user.

### Dashboard

- Total / Active Employees KPIs count this table directly; the Leave
  Summary joins `leave_requests → employees` on `company_id` to stay
  tenant-scoped.

## Automatic side effects

| Trigger | Effect |
|---|---|
| Employee created | `EmployeeObserver` seeds a `LeaveBalance` for **every active leave type** in the company for the current year, `allocated_days = leave_type.default_days`, used/carried = 0. Skipped silently if `company_id` is null. Balances are *not* seeded for next year automatically |
| `GET api/employees/{id}` (opening Edit) | `viewed` audit row |
| create / update / delete | `created` / `updated` / `deleted` audit rows with old/new attribute snapshots, actor, IP, user agent — visible on the Audit Trail page (module `employee`) |
| Employee saved | `company_id` stamped automatically by `BelongsToCompany` |

## Findings & gaps

_None open — all previously tracked items were resolved (tenant-scoped
uniqueness on `employee_number`/`email`, editable `user_id` link,
active-only picker semantics, required `currency_1` client-side guard,
`salary_2`↔`currency_2` pairing, `client_request_id` idempotent create,
sort-allowlist fallback, and the sidebar/verb permission convention —
the last two verified as intentional design)._

## Validation & error handling

### Client-side guards (no request sent)

| Field | Guard |
|---|---|
| Employee Number, Email, First Name, Last Name, Job Title, Primary Salary, Primary Currency, Employment Type, Status | `required` — browser blocks empty submit (Primary Currency via `AsyncSelect`'s hidden required input; the dropdowns for Type/Status always carry a default) |
| Email | `type="email"` format check |
| Salary fields | `type="number" min="0"` — negatives blocked; `salary_2` ↔ `currency_2` are conditionally `required` — each flips to required the moment the other has a value |
| Dates | `DateChooser` constrains to valid dates |

### 422 validation errors (server)

| Trigger | Message behavior |
|---|---|
| `employee_number` taken — **including in another company** | "The employee number has already been taken." |
| `email` taken — same cross-tenant caveat | "The email has already been taken." |
| `gender` outside `male/female/other` | "The selected gender is invalid." |
| `employment_type` / `status` outside their lists | "The selected … is invalid." |
| `department_id` missing/other company | "The selected department id is invalid." |
| `user_id` not a member of this company | "The selected user id is invalid." |
| `user_id` already linked to another employee | "The user id has already been taken." |
| `branch_id` missing (company has branches) / foreign branch | "The branch id field is required." / "…invalid." (403 for restricted users assigning a branch outside their set) |
| `salary_1` non-numeric or < 0 | "The salary 1 must be a number." / "…at least 0." |
| `profile_picture` not an image, wrong type (GIF included), > 2 MB | image/mimes/max messages |
| `currency_1` empty or > 5 chars | required / max messages — only reachable via direct API calls now (the form blocks empty client-side) |
| `salary_2` set without `currency_2` (or vice versa) | "The currency 2 field is required when salary 2 is present." / mirror message — `required_with` pairing |

All surface as a toast on the form page (`err.response.data.message`).

### 403 / 404 errors

| Case | Result |
|---|---|
| Lacking the verb's code (`employee.view/create/edit/delete`) | 403 → toast on forms; empty/erroring list on the index |
| `employee_id` of another company or nonexistent | 404 model-binding → "Failed to load employee" toast on edit; same on delete |
| Session expired | global 401 handling |

### Non-error behaviors

- Deleting while a row action is in-flight disables that row's Delete
  entry (`deleting === row.id`).
- A failed delete leaves the row in place and the dialog closes.
- Blank-name edge: `name` composes `first + middle + last` — a missing
  middle name collapses whitespace correctly.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/employees` | list (table params) or full picker list (no params) |
| `GET api/employees/{id}` | load for edit — writes `viewed` audit |
| `POST api/employees` | create (multipart; `profile_picture` file) |
| `POST api/employees/{id}` (`_method=PUT`) | update (multipart) |
| `DELETE api/employees/{id}` | hard delete — cascades all employee records |
| `GET api/employees/search` | picker autocomplete (`search`, `limit ≤100`, `unlinked_only`, `current_user_id`, `include_inactive`) — **active-only by default**; open to any authenticated user (no permission code) |
| `GET api/departments/search` + `api/departments/{id}/lookup` | Department select |
| `GET api/branches/search` + `api/branches/{id}` | Branch select |
| `GET api/currencies/search` + `api/currencies/{id}/lookup` | Currency selects (resolve is permission-free, unaudited) |
| `GET api/users/search` + `api/users/{id}` | Linked User Account select (`unlinked_only`, `current_employee_id`) — email sublabel only for users with `users.view`/`users.manage` |

## Related documents

- [HRM Dashboard](hrm-dashboard.md) — headcount KPIs read from this data
- Users administration — the other side of the employee↔login link
  (this page's form can manage it too)
- Leave / Payslips / Attendance pages — the records that cascade on
  employee delete
- Audit Trail (Account sidebar) — the `employee` module's created /
  updated / deleted / viewed entries
