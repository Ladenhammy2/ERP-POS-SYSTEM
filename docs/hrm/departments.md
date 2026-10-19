# Departments

> The organizational units employees and users are grouped under — a
> small master list (name, code, head, status) whose real power is the
> pickers, filters and dashboard counts it feeds across the whole system.

**Status:** draft
**Navigation:** Sidebar → People → Department
**Frontend:**
- `resources/js/modules/hrmbot/department/pages/DepartmentPage.jsx`
  (list + modal form — no separate create/edit pages)
- `resources/js/modules/hrmbot/department/components/DepartmentTable.jsx`
  / `DepartmentForm.jsx`
**Backend:** `app/Http/Controllers/HRMbot/DepartmentController.php`
**Endpoints:** `Route::apiResource('api/departments')` +
`GET api/departments/search` + `GET api/departments/{id}/lookup`
**Permissions:**
- Sidebar item: `departments.manage`
- API per verb (`api/departments → @departments`): GET `departments.view`
  · POST `departments.create` · PUT/PATCH `departments.edit` · DELETE
  `departments.delete`
- UI gates: Add `departments.create`, Edit `departments.edit`, Delete
  `departments.delete`
- `api/departments/search` and `api/departments/{id}/lookup` are **open**
  to every authenticated user (permission `null` — pickers need them)
**Scope:** company-scoped via `BelongsToCompany`; `index` also runs
`BranchScope::applyContext` so the shared company-context filter works.
Departments carry `branch_id` — shared masters by model default
(company-level NULL rows stay visible to branch users in pickers), but
once the company has any branch the form **requires** one, so new
departments are always branch-owned.

---

## Purpose & Scope

**Purpose.** Define the company's departments — the grouping dimension
behind employee assignment, the head-of-department reference, dashboard
headcount rollups, and department filters on lists and reports
system-wide.

**In scope**

- The departments list — columns, search, status filter, export
- Add / Edit Department — the **modal** form (name, code, description,
  head of department, status), opened from the list, not a separate page
- Delete department — confirmation dialog and the "detach, don't block"
  cascade
- How department state ripples into employees, users, activities,
  pickers, filters and the dashboard — see *Cross-page effects*

**Out of scope**

- The employees/users assigned to a department — [employees.md](employees.md)
  and the Users administration page
- Department-level reporting breakdowns — the HRM Reports pages

## List page

`DepartmentPage` renders the shared `DataTable` over
`useServerTable('api/departments', defaultSort: 'name', dir: 'asc')`,
below a "Departments — Manage company departments." header.

### Columns

| Column | Source | Notes |
|---|---|---|
| Name | `departments.name` | sortable |
| Code | `departments.code` | sortable |
| Description | `departments.description` | not sortable |
| Head | `headOfDepartment.name` | `—` when unset; sorts on `employees.first_name` |
| Status | `departments.status` | badge — `active` green / `inactive` red |
| Actions | Edit / Delete menu | permission-gated |

### Search & filters

- Search (server `LIKE`): name, code, description, **status text**, and
  head-of-department employee name (via the `employees` join on
  first/last name).
- One filter: **Status** (Active / Inactive) → `status` param.
- Export (`exportable`, filename `departments`): Name, Code,
  Description, Head, Status — respecting active search/filter/sort.
- Sort allowlist: `name`, `code`, `head_of_department`, `status` —
  anything else falls back to name ascending.

### Row actions & header button

- **Add Department** (primary, `departments.create`) opens the modal in
  create mode.
- **Edit** (`departments.edit`) opens the same modal pre-filled.
- **Delete** (`departments.delete`) opens the confirmation dialog →
  `DELETE api/departments/{id}`.

## Add / Edit Department (modal)

One `DepartmentForm` serves both modes inside a `Modal` (title "Add
Department" / "Edit Department"). Fields:

| Field | Required | Rules / options |
|---|---|---|
| Name | ✔ | string ≤ 255 |
| Code | ✔ | string ≤ 50, **unique within the company** (`TenantRule::unique` + composite `(company_id, code)` index) |
| Description | — | textarea (3 rows) ≤ 1000 |
| Head of Department | — | `AsyncSelect` on `api/employees/search` (label = employee name, sublabel = employee number; active employees only); server: `TenantRule::exists('employees')` — must be an **employee of this company** |
| Branch | ✔ when the company has branches | `AsyncSelect` on `api/branches/search` (restricted users see only their branches); hidden when the company has none. Defaults to the session working location, or the single accessible branch. Server: `TenantRule::exists('branches')` + `BranchScope::assertCanAccess` |
| Status | ✔ | select `active` / `inactive`; default `active` |

Buttons: **Cancel** (red outline, closes modal) · **Create/Update
Department** (indigo, disabled + "Saving..." while in flight). Saves are
plain JSON `POST`/`PUT` — no file upload. On success the modal closes and
the list refreshes; a 422/403 toasts the server message and the modal
stays open.

Create is **idempotent**: `DepartmentPage` mints one
`client_request_id` per create attempt (`useIdempotentSubmit`), the
unique `(company_id, client_request_id)` index collapses double-clicks
and retries — a replayed POST returns **200 + the original row**, and
`Idempotent::run` catches the true concurrent race. A second deliberate
create gets a fresh key on success.

## Delete department

"Delete {name}? — Are you sure you want to delete this department? This
action cannot be undone. Departments still assigned to employees or users
cannot be deleted — deactivate instead to hide them from pickers."

**Delete is usage-checked.** `destroy` counts `employees.department_id`
and `users.department_id` (branch scope bypassed, so a restricted admin
sees the true count). If anything still references the department the
request **422s** — "This department is assigned to N employee(s) [and
M user(s)]. Reassign them first, or set the department to inactive to
hide it from pickers." — because the underlying FKs are `NULL ON DELETE`
and a delete would silently unassign every holder. Only a fully
unreferenced department deletes; `departments.head_of_department_id` is
likewise null'd if that employee is deleted (in the other direction).

## Cross-page effects — what a department touches

This page is small but its blast radius is wide. Every effect below is
verified in code:

| Where | Effect |
|---|---|
| **Employee form** ([employees.md](employees.md)) | Department `AsyncSelect` reads `api/departments/search` → **only `status='active'` departments are offerable**. Deactivating a department stops new assignments instantly; employees already assigned keep showing its name (the reference is by id, resolved via `/lookup` which ignores status) |
| **Employee list filter** | The Department filter on the employees page uses the same active-only endpoint |
| **Employee list/search** | Department name renders on each row (`—` when null) and is part of the search index — deleting a department removes its name from search hits |
| **Employee create validation** | `department_id` must pass `TenantRule::exists('departments')` — a *deleted* department id in a stale form fails 422 |
| **Users admin (`UserFormPage`)** | `users.department_id` set through the same active-only picker + `nullOnDelete` unassign on department delete |
| **User profile (`AdminProfile`)** | reads the department relationship for display |
| **Activities (`ActivityForm` / check-in / view)** | activities load `api/departments/search` to scope/target by department — inactive departments vanish from the activity department picker |
| **Shared `FilterDropdown`** | registers a department filter (`api/departments/search`) for every page that mounts the shared filter strip — all of them inherit the active-only behavior |
| **HRM Dashboard** ([hrm-dashboard.md](hrm-dashboard.md)) | "Total Departments" = all rows; "Active Departments" = `status='active'` — toggling status moves the KPI |
| **Head of Department** | is an **employee** (`head_of_department_id` → `employees.id`, `NULL ON DELETE`); displayed on the list and in export. The relation drops only the `branch` global scope so a shared department's head label resolves even when the head sits in a branch the viewer can't access. Deleting the employee nulls the field automatically. Migration `2026_12_14_000000_repoint_department_head_to_employees` remapped legacy user ids via `employees.user_id`; heads whose user had no employee record became NULL |
| **Audit Trail** | every create/update/delete writes an `AuditLog` row (module `department`) with old/new snapshots; `GET /api/departments/{id}` (`show`) also writes `viewed` — though this UI resolves labels through the non-audited `/lookup` endpoint instead, so 'viewed' entries appear only if something calls `show` directly |

## Findings & gaps

**None open.** Resolved during documentation: delete usage-check (was
silent mass unassignment), head-of-department repointed from `users` to
`employees` (heads no longer need logins), idempotent create, inactive
departments confirmed as pickers-off/name-resolves semantics, and the
label resolvers moved off the audited `show()` onto `/lookup`.

## Validation & error handling

### Client-side guards (no request sent)

| Field | Guard |
|---|---|
| Name, Code | HTML `required` |
| Status | select — always a valid value |

### 422 validation errors (server)

| Trigger | Message |
|---|---|
| `code` taken — **including in another company** | "The code has already been taken." |
| `name` > 255, `code` > 50, `description` > 1000 | max-length messages |
| `head_of_department_id` not a company user | "The selected head of department id is invalid." |
| `status` outside `active/inactive` | "The selected status is invalid." |
| Delete while employees/users still reference the department | 422 — "This department is assigned to N employee(s) [and M user(s)]. Reassign them first, or set the department to inactive…" |

All toast via `err.response.data.message`; the modal stays open.

### 403 / 404

| Case | Result |
|---|---|
| Missing the verb's permission code | 403 → toast on save/delete; empty/erroring list on index |
| Department of another company, or deleted | 404 model-binding → "Failed to delete department" / save toast |

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/departments` | table list (`search`, `status`, `sort`, `page`, `export`) |
| `POST api/departments` | create (JSON) |
| `PUT api/departments/{id}` | update (JSON) |
| `DELETE api/departments/{id}` | delete — unassigns employees/users |
| `GET api/departments/search` | picker autocomplete — **active only**, `search`+`limit≤100`, no permission code |
| `GET api/departments/{id}/lookup` | label resolution for async selects — no permission code, **not audited** |
| `GET api/users/search` | head-of-department picker |

## Related documents

- [employees.md](employees.md) — the primary consumer (assignment,
  filter, search, validation)
- [hrm-dashboard.md](hrm-dashboard.md) — the two department KPIs
- Users administration — `users.department_id` + head-of-department
  picker source
- Activities — department scoping in activity forms
- Audit Trail (Account sidebar) — `department` module entries
