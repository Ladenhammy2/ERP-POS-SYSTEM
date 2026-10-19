# Roles

> The role catalog — create and edit the named bundles of permissions
> that `users.role` points at. This page defines the *container*; the
> actual permission grants inside each container are shaped on the
> [Permissions](permissions.md) page's **Assign Permissions** tab.
> Everything a user can do is decided by which of these codes sits in
> their `users.role` column.

**Status:** draft
**Navigation:** Sidebar → Account → Roles
**Frontend:**
- `resources/js/modules/role/pages/RolePage.jsx` — state container (list ↔ modal)
- `resources/js/modules/role/components/RoleTable.jsx` — shared `DataTable` + row actions
- `resources/js/modules/role/components/RoleForm.jsx` — the create/edit modal form

**Backend:** `app/Http/Controllers/RoleController.php` · `app/Models/Role.php`
**Endpoints:** `Route::apiResource('api/roles')` +
`GET api/roles/search` + `GET api/roles/{id}/lookup`
(`routes/web.php:612-617`); grants sync via
`POST api/permissions/assign` (see [permissions.md](permissions.md))
**Permissions:**
- Sidebar item: `roles.manage` (`adminNavigation.js:145`)
- API per verb (`api/roles → @roles`): GET `roles.view` · POST `roles.create` ·
  PUT/PATCH `roles.edit` · DELETE `roles.delete`
- `api/roles/search` + `api/roles/{id}/lookup`: map `null`, but the routes
  carry explicit middleware
  `permission:roles.view,roles.manage,users.view,users.create,users.edit`
  (F10 — the role catalog is management-only)
- UI gates: Add `roles.create`, Edit `roles.edit`, Delete `roles.delete`
**Scope:** two-tier visibility (`Role::visibleTo`): platform roles
(`company_id NULL` — system + shared templates) plus roles owned by any
company in the actor's `accessibleCompanies()`. Superadmins see all.
Reads are in-scope-filtered; writes additionally require
`isWritableBy()` (tenant actors only mutate their own company's roles).

---

## Purpose & Scope

**Purpose.** Roles are the unit of permission assignment: a role is a
named code + a `permission_role` grant set, and `users.role` stores the
**code** (F11 — the legacy numeric-id fallback was removed). This page
manages the role *records* (name, code, description, status, owner);
which permissions a role holds is managed separately on the Permissions
page.

**In scope**

- The roles list — columns, client-side search/sort/pagination
- Add / Edit Role — the modal form (name, code, description, status)
- Delete role — confirmation + the "still assigned" guard
- Role ownership tiers (platform vs company-owned) and what each actor
  may see/mutate
- What `roles.*` writes do to `resolvedRole()`,
  `permissionCodes()`, logins and the maker-checker queue — see
  *Cross-page effects*

**Out of scope**

- Permission definitions and the role↔permission grant matrix —
  [Permissions](permissions.md) (`PermissionController`, `api/permissions`)
- *Assigning* a role to a user, role expiry, maker-checker approval —
  [Users](users.md)
- The seeded permission catalog contents —
  `database/seeders/PermissionSeeder.php`

## Data & ownership

`roles` columns:

| Column | Written by | Notes |
|---|---|---|
| `name` | form | Unique **per owner** — composite `unique(company_id, name)`; platform roles are unique among themselves, each tenant gets its own namespace. Enforced app-side (`Rule::unique` scoped to the resolved owner), so a platform-name and a tenant-name may coexist |
| `code` | form | **Globally unique** — `users.role`/`users.pending_role` resolve by this string. Rename is refused while assigned (see Edit) |
| `description` | form | Free text |
| `status` | form | `active`/`inactive` — an **inactive role grants nothing**: `permissionCodes()` returns `[]` (F4), so holders lose every permission at their next request and new logins hit the permissionless gate |
| *(nested `permissions`)* | — | Serialized on `index`/`show` with platform-reserved codes stripped for non-superadmins — the same veil `api/permissions` applies (F18) |
| `company_id` | system | `NULL` = platform-owned (system roles + shared templates — assignable in every tenant, writable only by the superadmin). Set = owned by that company: visible/writable/assignable only inside that tenant. `nullOnDelete` — deleting a company orphans its roles to platform-owned, *not* deleted |
| `created_at`, `updated_at` | system | — |

Grant side: `permission_role` pivot (composite PK, cascades on both
sides) — see [permissions.md](permissions.md).

**The two system roles** (`RoleController::SYSTEM_ROLES =
['admin','employee']`, seeded by `RoleSeeder`, platform-owned):

| Code | Special because |
|---|---|
| `admin` | `isAdmin()` short-circuits `hasPermission()` — the bypass tier. Seeded holding **every** permission (`PermissionSeeder` syncs the full catalog). Rename/delete/write-guards are superadmin-only; the code itself is immutable even for them (`isAdmin()` and the login gate resolve by the literal string) |
| `employee` | The intentionally permissionless self-service portal role — exempt from the `pay_finalize_login` permissionless gate. Same system-role protection |

Any other role is fair game within its ownership tier.

## List page

`RolePage` loads **all visible roles once** (`GET api/roles`, ordered by
`name`, `permissions` eager-loaded) and hands the array to `DataTable`
in **client-side mode** — search, sort, pagination, and export all run
in the browser; no server round-trips, no `useServerTable`. A mutation
re-fetches the full list.

### Columns

| Column | Sortable | Renders |
|---|---|---|
| Name | yes | `roles.name` |
| Code | yes | `roles.code` (the string `users.role` stores) |
| Owner | no | purple **System** pill for `admin`/`employee`, teal pill with the company name for tenant-owned rows, slate **Platform** pill for other `company_id NULL` roles |
| Description | no | free text |
| Status | yes | green `active` / red `inactive` pill |
| Actions | no | see below |

Not displayed: permission count, holder count. See *Findings*.

### Search / sort / pagination / export

- Client-side search matches the rendered column text (name, code,
  description, status).
- Client-side sort on the sortable columns; client pagination with the
  company default page size.
- Export (CSV/JSON/PDF/print) renders for `export.view` holders —
  `RoleTable` forwards its `permissions` prop into `DataTable`, which
  gates the button on `export.view`. Exports run client-side over the
  loaded rows (visible columns only) as `roles.{csv,json,pdf}`.

### Header action

- **Add Role** (`roles.create`) → opens the modal with a blank form.

### Row actions

| Action | Gate | Call |
|---|---|---|
| Edit | `roles.edit` **and** `row.is_writable` | opens the modal prefilled from the row |
| Delete | `roles.delete` **and** `row.is_writable` | `DeleteConfirmation` → `DELETE api/roles/{id}` |

`index` decorates every row with `is_writable` (the `isWritableBy`
check) and `is_system` (code ∈ `admin`/`employee`), plus the owning
`company {id,name}` — non-writable rows render a greyed *"System
role"* / *"Read-only"* label instead of the action menu, so a tenant
actor is never offered an Edit that can only 403. The server-side
guards are unchanged and still audit every denied attempt.

All mutations toast the server `message` (or a fallback) and re-fetch.

## Add Role (`roles.create`)

Modal form fields: **Name**, **Code**, **Description**, **Status**
(active/inactive) — plus an **Owner** select that renders **for the
superadmin only** (`user.is_superadmin`, passed down from `Dashboard`):
*"Platform (shared across tenants)"* (`company_id` NULL) or a company,
populated from `api/companies/search` (the open picker endpoint; the
superadmin's result set is every tenant). Tenant actors never see the
field and never send `company_id` — their ownership is decided
server-side.

`RoleController::store`:

1. **Resolve the owner first** (before validation, so a client-supplied
   `company_id` can't dodge the name check):
   - non-superadmin → `session('current_company_id')`; missing →
     422 *"No company context — cannot create a role."*
   - superadmin → `request('company_id')` (the Owner select, or direct
     API input) — `NULL`/absent → **platform role**
2. Validate: `name` required + unique **within that owner**,
   `code` required + globally unique, `status` in `active|inactive`,
   `company_id` `exists:companies,id` (checked before it's overwritten).
3. `company_id` is overwritten with the resolved owner — tenant actors
   can never mint platform roles; only the superadmin's own input
   survives.
4. `Role::create` + `created` audit (full attribute snapshot, module
   `role`). **Not wrapped in a transaction** — single-row write + audit.
5. Response `201` `{message, data}`.

A new role starts with **zero permissions** — grants are attached on
the Permissions page. A role with no permissions is still assignable
(including by `roles.manage`-triggered F13 queue) but its holders are
unloginable: `pay_finalize_login` denies non-admin users whose
`permissionCodes() === []` (`employee`-role exempt).

## Edit Role (`roles.edit`)

Same modal, prefilled from the row (no `show()` call — so no `viewed`
audit on this page).

`RoleController::update` — **guard order**:

1. **`assertNotSystemRole('edit')`** — `admin`/`employee` codes:
   non-superadmin → deny *"cannot edit system role … — platform owner
   only"*; superadmin **may** edit, except a code change —
   *"system role code … is immutable"* (`isAdmin()`/the login gate
   resolve by the literal code). Read from raw request input.
2. **`assertRoleWritable`** — `isWritableBy()`: superadmin → everything;
   otherwise `company_id` must be set AND inside the actor's
   `accessibleCompanies()`. Platform roles → *"platform roles can only
   be modified by the platform owner"*; foreign tenant → *"cannot
   modify a role owned by another company"*. Both 403 + audited `denied`.
3. **Resolve the target owner** — superadmin → `request('company_id')`
   (absent = keep the current owner; explicit `null` = promote to
   platform); tenant actor → the role's existing `company_id`, always.
4. Validate (`name` unique ignores self, **scoped to the target
   owner** — re-owning "Sales Lead" into a company that already has a
   "Sales Lead" role is a 422, never a duplicate; `code` unique
   ignores self; `company_id` `exists:companies,id`).
5. **`company_id` is honored only for the superadmin** — re-owning a
   role to another company, or promoting it to platform (`NULL`), is a
   superadmin power exercised via the Owner select. Tenant-submitted
   `company_id` is silently `unset`.
6. **Code-rename guard (F11 + queued grants)** — if `code` is changing
   and **any** user holds the old code in `users.role` **or**
   `users.pending_role` → `deny("cannot rename the code of a role that
   is still assigned to users")` → 403 + audit. `users.role` stores the
   code string, so renaming would silently strip every holder; a queued
   maker-checker grant resolves through the same column. Name-only
   edits, description and status flips stay allowed on assigned roles.
7. `$role->update($validated)` + `updated` audit (old↔new snapshot).

Status note: flipping a role to `inactive` while it's assigned is
**allowed** and is the revoke path — every holder's
`permissionCodes()` returns `[]` from their next request (the role row
still resolves, it just grants nothing), and new logins hit the
permissionless gate. Reactivating restores everything — the pivot is
untouched.

## Delete role (`roles.delete`)

Behind `DeleteConfirmation`. `RoleController::destroy` — guard order:

1. `assertNotSystemRole('delete')` — `admin`/`employee`:
   superadmin **only** (deleting them is allowed for the platform owner;
   there is no "last admin" check here — deleting `admin` while
   `admin@pay.com` holds it is possible and leaves them codeless).
2. `assertRoleWritable` — same tier rules as edit.
3. **In-use guard** — `User::where('role', $code)->orWhere('pending_role',
   $code)->exists()` → `deny("cannot delete a role that is still
   assigned to users")` → 403 + audit. Counts queued maker-checker
   grants too — a `pending_role` holder's approve must never fail
   *"the pending role no longer exists"*.
4. Hard `delete()` (`permission_role` rows cascade via FK) + `deleted`
   audit (old snapshot, name preserved for the description).

There is no soft delete and no restore path — an "unused" role deleted
by mistake is recreated from scratch. Users hold *code strings*, so
delete survivors are unaffected; deletion is only reachable when nobody
references the code.

## Role mechanics

### Who sees what (`visibleTo`)

| Actor | `index`/`search`/`lookup`/`show` sees |
|---|---|
| Superadmin | Every role in the system |
| Tenant actor | All platform roles (`company_id NULL`) + roles owned by companies in `accessibleCompanies()` — **branch reach counts**: a branch-only user sees the company's roles |
| Foreign tenant's role | `visibleTo` filters it — `show`/`lookup` return bare 404 *"Not found."* (no metadata) |

`index` is the only unauthenticated-shape read: `show` writes a
`viewed` audit (no frontend caller — modal prefills from the list row);
`lookup` is the audit-free label resolver for pickers.

### Who may write (`isWritableBy`)

| Role owner | Superadmin | Tenant actor |
|---|---|---|
| Platform (`NULL`) | ✔ | ✘ — *"platform roles can only be modified by the platform owner"* |
| Own company | ✔ | ✔ (actor has `company_id ∈ accessibleCompanies()`) |
| Other company | ✔ | ✘ — *"cannot modify a role owned by another company"* |

The same check guards `assign()` on the Permissions page.

### What a role does at runtime

- `users.role` stores the **code**; `resolvedRole()` re-loads the row by
  code per request, honoring `role_expires_at` and the
  company-membership check (a company-owned role resolves to nothing
  for a non-member — F2).
- `permissionCodes()` = role `active` → its `status='active'`
  permissions' codes → minus platform-reserved codes for
  non-superadmins (F18). Inactive role → `[]` (F4); inactive permission
  → that grant inert.
- `hasPermission()` order: `isSuperadmin` → `isAdmin` (skips
  platform-reserved codes) → exact grant → `{ns}.manage` expansion,
  skipping `security.exact_match_permissions`.
- `pending_role` grants resolve through the same code column — which is
  why rename/delete count them as "assigned".

## Authorization walls (all audited as `denied`)

Every refusal writes a `role`-module `denied` audit — actor, reason,
role, IP, UA — then `403 Forbidden: <reason>.`:

| Guard | Blocks |
|---|---|
| `assertNotSystemRole` | Non-superadmin mutating `admin`/`employee`; superadmin renaming a system code |
| `assertRoleWritable` | Tenant touching platform or foreign-company roles |
| Code-rename-in-use | Renaming `code` while `users.role` or `users.pending_role` references it |
| Delete-in-use | Deleting while `users.role` or `users.pending_role` references it |

Reads don't deny — `visibleTo` simply doesn't return the row (404 on
direct hits).

## Cross-page effects

| Surface | Effect |
|---|---|
| **Every request** | `permissionCodes()` ← role status + grant set; a role edit, deactivation or re-sync changes what its holders can do **at their next request** — no logout needed |
| **Login** | `pay_finalize_login` denies sessions whose codes resolve to `[]` (`employee` exempt) — deactivating or emptying a role makes holders unloginable |
| **Users page** | Role `AsyncSelect` feeds `api/roles/search` + `lookup`; `assertRoleAssignable` blocks foreign-company roles and subset violations; `pending_role` grants count as "assigned" for the rename/delete guards |
| **Permissions page** | The Assign tab writes `permission_role` for roles this page creates — same `isWritableBy`/system-role guards |
| **F13 maker-checker** | Granting a role that holds `admin`, a `*.manage`, an exact-match or platform-reserved code queues `pending_role` on the user — this page's grant topology decides what queues |
| **Audit** | Module `role`: `created`/`updated`/`deleted`/`viewed`/`denied` rows; grant syncs audit under module `permission` on the Permissions page |

## Automatic side effects

| Trigger | Effect |
|---|---|
| `GET api/roles` (`index`) | No audit. Returns role + nested permission rows — platform-reserved codes veiled for non-superadmins (same F18 filter as `api/permissions`) |
| `GET api/roles/{id}` (`show`) | `viewed` audit — no frontend caller on this page |
| `GET api/roles/search` / `lookup` | No audit by design (picker paths) |
| store / update / destroy | `created` / `updated` / `deleted` audits with attribute snapshots — **not** wrapped in `DB::transaction` (single-row write + audit) |
| Any `deny()` | `denied` audit with the refusal reason |
| Role `status → inactive` | Holders lose all permissions at next request; new logins denied by the permissionless gate |
| Role delete | `permission_role` cascade; user code strings unaffected (delete is guarded when in use) |

## Validation & error handling

### 422 validation errors (server)

| Trigger | Message behavior |
|---|---|
| `name` missing / not unique within the owner | "The name has already been taken." — scoped per `company_id` (platform roles among themselves) |
| `code` missing / not unique globally | "The code has already been taken." |
| `status` not in `active|inactive` | standard `in` message |
| `company_id` nonexistent | `exists:companies,id` — evaluated before the owner override discards it |
| store with no session company | "No company context — cannot create a role." |

### 403 / 404 errors

| Case | Result |
|---|---|
| Missing the verb's code | 403 via `CheckPermission` → toast |
| Foreign-tenant role on `show`/`lookup` | 404 *"Not found."* |
| System role edit/delete by non-superadmin | `Forbidden: cannot <verb> system role "<code>" — platform owner only.` + audit |
| Superadmin renaming a system code | `Forbidden: system role code "<code>" is immutable.` + audit |
| Platform role mutated by tenant | `Forbidden: platform roles can only be modified by the platform owner.` + audit |
| Foreign-company role mutated | `Forbidden: cannot modify a role owned by another company.` + audit |
| Code rename while assigned | `Forbidden: cannot rename the code of a role that is still assigned to users.` + audit |
| Delete while assigned | `Forbidden: cannot delete a role that is still assigned to users.` + audit |

All surface via `err.response.data.message` as toasts; the modal stays
open on failure so input isn't lost.

### Non-error behaviors

- Tenant-submitted `company_id` on update is silently ignored — not an
  error, just discarded (same on store: the resolved owner wins).
- Deleting `admin` is allowed for the superadmin and carries **no**
  "still assigned"/last-admin protection beyond the ordinary in-use
  check — `admin@pay.com` holding the code does block it (the code is
  in use), but a reassigned bootstrap admin frees it for deletion.
- The in-use checks count *users*, not `pending_role`-only references
  held by soft-deleted users? — they do: no `withTrashed()`, so a
  trashed user's `pending_role` doesn't block delete (its approve
  target is gone anyway).

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/roles` | Full visible catalog + nested `permissions` — reserved codes stripped for non-superadmins (F18 veil); `visibleTo`-scoped, ordered by `name`, no pagination; each row carries `is_writable`, `is_system` and `company {id,name}` for the Owner column / read-only rows. `roles.view` |
| `GET api/roles/{id}` | `show` — role + veiled permissions; `viewed` audit; foreign-tenant → 404. `roles.view` |
| `POST api/roles` | create — owner resolved server-side; `created` audit. `roles.create` |
| `PUT api/roles/{id}` | update — system/writable/code-rename guards; `updated` audit. `roles.edit` |
| `DELETE api/roles/{id}` | delete — system/writable/in-use guards; `permission_role` cascade; `deleted` audit. `roles.delete` |
| `GET api/roles/search` | `search`/`limit ≤100` over name+code; minimal fields; `visibleTo`. Route middleware: `roles.view,roles.manage,users.view,users.create,users.edit` |
| `GET api/roles/{id}/lookup` | `{id,name,code}` label resolve; `visibleTo` → 404 foreign; no audit. Same route middleware as `search` |
| `POST api/permissions/assign` | grant sync for the roles this page manages — [permissions.md](permissions.md). `permissions.assign` |

## Findings & gaps

**R5 — Minor behaviors worth knowing (info).**

- `show()`'s `viewed` audit has no frontend caller — the modal prefills
  from the list row; only direct API hits audit.
- `name` uniqueness is app-side (`Rule::unique` per owner); MySQL's
  NULL-distinct composite index means a race could still mint two
  same-name platform roles — validation closes it for real requests.
- Deleting `admin` is superadmin-possible once no user holds the code —
  no extra bootstrap protection like `UserController`'s `admin@pay.com`
  rule.
- No permission-count or holder-count column — you can't see a role's
  blast radius before touching it; the list also can't filter by
  status.
- `RoleForm` lets you edit `code` freely and only learns "still
  assigned" via a 403 at save — the denial is audited, which is right,
  but the field gives no hint.
- Nav gate is raw `roles.manage` (`includes`, no `.manage` expansion) —
  same quirk as Users: a `roles.view`+`roles.edit` role has working
  APIs and no sidebar entry; deep links render the page regardless and
  per-action gates degrade it to read-mostly.
- `permission_role` has no `company_id`/`branch_id` — roles are
  company-scoped by *ownership*, not by the `BelongsToCompany` traits;
  correct, but it means grant rows live outside the tenant-filter
  machinery.
