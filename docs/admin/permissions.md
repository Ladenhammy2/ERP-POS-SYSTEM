# Permissions

> The permission catalog + the role↔permission grant matrix — the
> tabbed page where the codes every `hasPermission`/`CheckPermission`
> call resolves against are listed and shaped onto roles. The **Assign
> Permissions** tab is where a role created on the
> [Roles](roles.md) page actually gains power.

**Status:** draft
**Navigation:** Sidebar → Account → Permissions (two tabs:
*Permission List* and *Assign Permissions*)
**Frontend:**
- `resources/js/modules/permission/pages/PermissionsTabbedPage.jsx` — tab shell
- `resources/js/modules/permission/pages/PermissionListPage.jsx` — list tab (used)
- `resources/js/modules/permission/pages/AssignPermissionPage.jsx` — assign tab (used)
- `resources/js/modules/permission/pages/PermissionPage.jsx` — **dead code** (superseded single-page version, never routed)

**Backend:** `app/Http/Controllers/PermissionController.php` ·
`app/Models/Permission.php` · `app/Models/Role.php`
**Endpoints:** `Route::apiResource('api/permissions')` +
`POST api/permissions/assign` (`routes/web.php:618-619`); role feeds
via `GET api/roles`
**Permissions:**
- Sidebar item: `['permissions.manage','permissions.assign',
  'permissions.list']` (`adminNavigation.js:146`) — any holder of a
  usable permissions code gets the nav path; `permissions.manage` alone
  is platform-reserved but `list`/`assign` are deliberately
  tenant-usable (F18)
- `GET|api/permissions` → `permissions.list` (exact-match —
  `*.manage` cannot imply it)
- `api/permissions` (POST/PUT/DELETE) → `permissions.manage`
  (platform-reserved → superadmin only)
- `POST api/permissions/assign` → `permissions.assign` (exact-match —
  also deliberately tenant-usable, F18)
- The intended tenant-usable pair for the Assign tab is
  `permissions.list` + `permissions.assign` + `roles.view`
- UI gates: **per-tab visibility** — the List tab renders only for
  `permissions.list` holders; the Assign tab only when the actor holds
  `permissions.assign` + `permissions.list` + `roles.view`/`roles.manage`
  together (its checkbox catalog loads via `GET api/permissions`, its
  role feed via `GET api/roles` — a partial grant gets a 403, so the
  tab hides). The List tab's Add/Delete controls render only for
  `permissions.manage` (superadmin in practice). A requested-but-hidden
  tab falls back to the first visible one; a viewer with neither sees
  a no-access note
**Scope:** the permission table is global (no `company_id`). What
varies by actor is *which codes are visible* (F18 hides
platform-reserved rows from non-superadmins) and *which roles may be
synced* (the role-side `isWritableBy`/system-role guards).

---

## Purpose & Scope

**Purpose.** Two jobs behind one nav item:

1. **Permission List** — the catalog of grantable codes
   (`namespace.action`, `is_system` = seeded infrastructure vs
   API-created customs).
2. **Assign Permissions** — syncing `permission_role` for a chosen
   role, under a five-layer guard stack including the
   segregation-of-duties conflict matrix.

**In scope**

- Both tabs of `PermissionsTabbedPage`
- Permission create/delete and the immutable-code rule (F3)
- The assign flow — guards, SoD conflicts, transactional sync + diff
  audit
- What grants do at runtime (`permissionCodes`, `hasPermission`,
  expansion and exact-match semantics)

**Out of scope**

- Role record CRUD — [Roles](roles.md)
- Role *assignment to users*, expiry, maker-checker — [Users](users.md)
- Per-route permission requirements — `CheckPermission::ROUTE_MAP`
- The seeded catalog itself — `database/seeders/PermissionSeeder.php`

## Data

`permissions` columns:

| Column | Written by | Notes |
|---|---|---|
| `name` | form | Display label — **not unique-validated** (duplicates allowed) |
| `code` | form (create only) | Globally unique; **immutable after create** — `update()` doesn't accept it at all (F3: renaming a code would silently transfer every grant to a different capability — grant hijack) |
| `description` | form | Free text |
| `status` | form | `active`/`inactive` — an **inactive permission's grants go inert**: `permissionCodes()` filters `status='active'` per permission. Still assignable (grant is dormant, not rejected) |
| `is_system` | seeder / `false` on API create | `true` = seeded infrastructure — undeletable (guarded). API-created customs get `false` explicitly; the column **defaults `true`** (fail-closed for unguarded creation paths) |

`permission_role` pivot: composite PK `(role_id, permission_id)`,
cascades on both FKs. No timestamps, no audit columns — history lives
in the `permission`-module audit rows.

**Special permission classes** (`config/security.php`):

| Class | Codes | Effect |
|---|---|---|
| Platform-reserved (F18) | `backup.*`, `companies.create`, `companies.delete`, `permissions.manage` | Never tenant-held: the `isAdmin()` bypass skips them, `permissionCodes()` filters them, `index` hides them from non-superadmins, `assign()` refuses to grant them to tenant actors |
| Exact-match (F6/F13) | `permissions.assign`, `permissions.manage`, `permissions.list`, `users.delete`, `sales.credit_override`, `sales.edit_completed`, `sales.cash_without_register`, `sales.tax_override`, `sales.backdate`, `expense.backdate`, `expense.pay`, `delivery.cancel`, `backup.download`, `backup.manage`, `notifications.override`, `crm.export`, `crm.portal.manage`, `crm.contacts.delete`, `repair.reveal_credentials`, `repair.refund_deposits`, `repair.void_invoices`, `repair.release_unpaid`, `journals.approve`, `journals.void`, `accounting.mappings`, `accounting.manage`, `recycle_bin.restore`, `recycle_bin.delete`, `export.view` | A `{ns}.manage` grant never implies these — they need the literal code. Also part of what makes a role trigger the F13 maker-checker queue on user assignment |

## Tab 1 — Permission List

`PermissionListPage` — a plain client list (not `DataTable`): scrollable
name/code rows. The **Add Permission** button/modal and the per-row
trash buttons render only for `permissions.manage` holders
(superadmin-only code) — a `permissions.list` viewer gets a read-only
catalog.

`GET api/permissions` (`permissions.list`) returns every permission
ordered by `name` with `is_system` and `roles_count` (grant holder
count) — each row shows a purple **System** pill for seeded rows and a
status pill. For non-superadmins `index` rejects platform-reserved
codes (F18) — the hidden rows can't be granted to tenant roles anyway,
so showing them would only mislead.

### Add Permission (`permissions.manage` — superadmin only)

`PermissionController::store`: validates `name` required, `code`
required + globally unique, `status` in `active|inactive` (name is NOT
uniqueness-checked), then `Permission::create([...$validated,
'is_system' => false])` + `created` audit. `201 {message, data}`.

Because `permissions.manage` is platform-reserved, this button is
superadmin-only in practice — and now hidden for anyone without the
code (`canManage` prop), not just denied on save. The catalog is
otherwise seeded.

### Delete Permission

`DeleteConfirmation` → `DELETE api/permissions/{id}`
(`permissions.manage`). `PermissionController::destroy` guards:

1. **`is_system`** → `deny("system permissions cannot be deleted —
   deactivate instead")` → 403 + audit. Seeded codes are referenced by
   `CheckPermission::ROUTE_MAP`/middleware — deleting one both revokes
   every grant and can permanently orphan the check (no row left to
   re-grant).
2. **Still granted** (`roles()->exists()`) → `deny("permission is
   still granted to roles — remove the grants first")` → 403 + audit.
3. Hard `delete()` (pivot rows cascade) + `deleted` audit.

The trash affordance only renders where a delete can succeed:
non-`permissions.manage` actors see no buttons at all, and for the
superadmin the icon is hidden on **system rows** (undeletable by
design — deactivate via Edit instead) and replaced by a grey *"in
use"* label on rows with `roles_count > 0` (the in-use denial is
still enforced server-side and audited on crafted requests).

### Edit Permission (`permissions.manage` — superadmin only)

`PUT api/permissions/{id}` accepts `name`/`description`/`status` only
(code isn't fillable — immutability is structural; the modal disables
the Code input on edit and explains why). Each row has an Edit action
(canManage) opening the same modal prefilled — this is the lever for
renaming a custom permission **and for deactivating a system one**
(`destroy` refuses `is_system` with *"deactivate instead"*; this is
that "instead"). `updated` audit with an old↔new snapshot.

## Tab 2 — Assign Permissions

The tab itself renders only when the actor holds `permissions.assign`
+ `permissions.list` + `roles.view`/`roles.manage` together — a
partial grant can't load the checkbox catalog or the role feed, so the
tab hides rather than offer a broken surface.

`AssignPermissionPage` — the grant matrix:

- **Role select** fed by `GET api/roles` (all `visibleTo` roles).
  Non-writable rows are labeled *"— read-only (system / platform /
  owned by \<company\>)"* in the dropdown; selecting one still previews
  its grants but shows an amber read-only banner, disables the
  checkboxes, and Save is blocked client-side (the server guards are
  unchanged). Auto-select prefers the first **writable** role. The
  selected role's existing `permissions` preselect the checkboxes —
  **platform-reserved grants are veiled** for non-superadmins (F18), so
  they neither render nor can be re-submitted.
- **Permission checkboxes grouped by module** — `code.split('.')[0]`,
  alphabetically sorted sections, each with a *Select All/Deselect All*
  header button; global *Select All* + count (*"N of M selected"*),
  **Reset** (clears the checkbox set) and **Save Assignments**.
- **SoD preview** — the pair list is fetched live from
  `GET api/permissions/sod-conflicts` (the same constant `assign()`
  enforces, never hardcoded client-side). Any checkbox whose pair
  partner is already selected shows an amber *"SoD conflict with
  {code}"* marker under the code — visible **before** the second box
  is ticked. With a conflict active an amber banner lists the pairs;
  for non-superadmins **Save is disabled** until one code per pair is
  removed. The superadmin sees the same markers and banner but may
  still save — the server-side override applies deliberately.
- Save → `POST api/permissions/assign` `{role_id, permission_ids[]}` →
  `permissions.assign` (exact-match code).

### Server-side guard order (`PermissionController::assign`)

1. Validate: `role_id` exists; `permission_ids` required array, each
   `exists:permissions,id`. **An empty array is legal** — `sync([])`
   wipes the role's entire grant set ("Reset → Save" is the revoke-all
   path; holders then hit the permissionless login gate).
2. **System role** — `admin`/`employee` code + non-superadmin actor →
   `deny("system roles can only be modified by the platform owner")`.
   A tenant admin must never reshape the role that gives them their own
   bypass (or strip it — DoS).
3. **`isWritableBy`** — platform role → superadmin only; foreign
   company role → deny.
4. **Platform-reserved grant (F18)** — any submitted id resolving to a
   reserved code + non-superadmin → deny listing the codes. (The UI
   can't offer them — `index` hides them — but a crafted request can.)
5. **Subset rule (U2)** — non-admin/non-superadmin actors must hold
   every code they grant (`hasPermission` — `{ns}.manage` expansion
   honored). *"cannot grant permissions you do not hold: …"*. Mirrors
   `UserController::assertRoleAssignable`: nobody mints a role stronger
   than themselves. `isAdmin()`/`isSuperadmin()` exempt.
6. **SoD conflicts (F5)** — `SOD_CONFLICTS` pairs a single role must
   never hold; superadmin may override (small-team realities). The UI
   mirrors this check from `GET api/permissions/sod-conflicts` and
   blocks the save client-side for everyone else. The
   collusion topology is blocked even across *two* users sharing the
   role — they couldn't cross-approve each other's documents:

   | Pair | Collusion blocked |
   |---|---|
   | `sales.payment` + `sales.return` | collect + refund the same sale |
   | `expense.create` + `expense.approve` | submit + approve |
   | `expense.approve` + `expense.pay` | approve + disburse |
   | `expense.create` + `expense.pay` | submit + disburse |
   | `purchases.order.create` + `purchases.order.payment` | order + pay supplier |
   | `purchases.order.create` + `purchases.receive.create` | order + "receive" phantom stock |
   | `stock_adjustment.create` + `stock_adjustment.post` | adjust + post |
   | `payslip.create` + `payslip.approve` | generate + approve payroll |
   | `payslip.approve` + `payslip.pay` | approve + disburse payroll |
   | `journals.create` + `journals.approve` | draft + post journals |
   | `users.create` + `permissions.assign` | mint users + shape powers |
   | `users.edit` + `permissions.assign` | edit users + shape powers |
   | `roles.manage` + `permissions.assign` | mint roles + grant powers |

   Denial message lists the conflicting pairs.

7. `DB::transaction`: `permissions()->sync($ids)` + audit — module
   `permission`, action `updated`, subject **the role**, with
   `old_values`/`new_values` carrying `permission_ids` +
   `permission_codes` **and the `added`/`removed` code diff**. A crash
   mid-write leaves neither an unaudited grant nor an orphan audit.

Response `{message, data: role + permissions}`; the tab re-fetches
roles so the preselect reflects the server.

## What grants do at runtime

| Event | Effect |
|---|---|
| Grant synced | Every holder of that role gets/loses codes at **their next request** — `permissionCodes()` is per-request; no logout needed |
| `role.status → inactive` | Holders resolve `[]` — next-request 403s + permissionless login gate ([roles.md](roles.md)) |
| `permission.status → inactive` | That code drops out of every holder's `permissionCodes()` — grant stays attached, dormant until reactivated |
| Role holding `admin`/exact-match/`*.manage`/platform-reserved codes | Its **assignment to a user** queues `pending_role` under F13 maker-checker ([users.md](users.md)) — grant topology decided here decides what queues |
| `permission_role` emptied | Role is assignable but its holders are unloginable (`permissionCodes() === []`, `employee` exempt) |

`hasPermission` semantics on the granted codes — `isSuperadmin` bypass →
`isAdmin` bypass (skips platform-reserved) → exact grant →
`{ns}.manage` expansion at every depth (`a.b.manage` covers
`a.b.c.anything`), skipping the exact-match list.

## Authorization walls (all audited as `denied`)

Module `permission` audit rows — actor, reason, subject (Role or
Permission), IP, UA — then `403 Forbidden: <reason>.`:

| Guard | Blocks |
|---|---|
| System role sync | Non-superadmin touching `admin`/`employee` grants |
| `isWritableBy` | Tenant syncing platform or foreign-company roles |
| Platform-reserved grant | Non-superadmin attaching `backup.*`/`companies.create`/`companies.delete`/`permissions.manage` |
| Subset rule | Granting a code the actor doesn't hold (expansion honored) |
| SoD conflicts | Any of the 13 pairs on one role — superadmin exempt |
| `is_system` delete | Deleting seeded infrastructure — deactivate instead |
| In-use delete | Deleting a permission still granted to roles |

## Cross-page effects

| Surface | Effect |
|---|---|
| **Every authenticated request** | `CheckPermission` resolves map codes against `permissionCodes()` — the sync is live within one request |
| **Login** | `pay_finalize_login` permissionless gate reads the same codes — a fully emptied role = unloginable holders |
| **Users page** | The role select's contents come from this page's grant matrix (F13 queue trigger, `assertRoleAssignable` subset rule) |
| **Roles page** | Role records synced here are created there; `api/roles` feeds both surfaces |
| **Audit** | `created`/`updated`/`deleted`/`viewed`/`denied` under module `permission`; assign audits subject the **Role** with added/removed diff — the grant-history trail |

## Automatic side effects

| Trigger | Effect |
|---|---|
| `GET api/permissions/{id}` (`show`) | `viewed` audit + role list — **no frontend caller** (the tab uses `api/roles` rows) |
| store / update / destroy | `created` / `updated` / `deleted` audits with attribute snapshots (no `DB::transaction` — single-row writes) |
| `assign` | Transaction-scoped sync + `updated` audit with `added`/`removed` code diff |
| Any `deny()` | `denied` audit with the refusal reason |
| Inactive permission | Grants go inert at next request — reversible, pivot untouched |

## Validation & error handling

### 422 validation errors (server)

| Trigger | Message behavior |
|---|---|
| `name`/`code`/`status` rules on create | Standard messages (`code` globally unique; `name` duplicate allowed) |
| `update` fields | `name`/`status` required, `description` nullable — **any submitted `code` is ignored** (not fillable) |
| `assign.role_id`/`permission_ids.*` nonexistent | `exists` messages |
| `assign.permission_ids` missing/not array | "The permission ids field is required." |

### 403 / 404 errors

| Case | Result |
|---|---|
| `GET api/permissions` without `permissions.list` | 403 via `CheckPermission` — exact-match, `permissions.manage` can't satisfy it |
| Any write without `permissions.manage` | 403 — platform-reserved code → superadmin only in practice |
| `assign` without `permissions.assign` | 403 — exact-match |
| Every `deny()` above | `Forbidden: <reason>.` + audited `denied` row |

All surface as toasts (`err.response.data.message`); the page never
loses the checkbox state on a failed save.

### Non-error behaviors

- `Reset` doesn't save — it only clears the selection; **Save** is what
  commits the wipe.
- `permission_ids` accepts **inactive** permissions — the grant is
  dormant, `permissionCodes()` filters it until reactivated.
- A tenant sync of a company role that a *superadmin* attached a
  reserved code to drops the dormant reserved grant — the actor's
  submitted set can't include it (hidden from `index`, refused by the
  grant check), and `sync` removes what's not submitted. That's
  consistent with F18's "inert anyway" stance: the row only ever
  functioned for a hypothetical superadmin holder.
- System-role `admin`/`employee` options are still selectable in the
  dropdown (labeled read-only) so their grants can be *viewed* — the
  read-only banner and disabled Save are the guard, with the audited
  server deny as backstop on crafted requests.

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/permissions` | Full catalog ordered by `name` with `roles_count`; F18-hides platform-reserved codes for non-superadmins. `permissions.list` |
| `GET api/permissions/{id}` | `show` — permission + holding roles **scoped by `visibleTo`** (foreign-tenant role names hidden); `viewed` audit; no frontend caller. `permissions.list` |
| `POST api/permissions` | create custom permission (`is_system=false`); `created` audit. `permissions.manage` |
| `PUT api/permissions/{id}` | update name/description/status — code immutable by exclusion; `updated` audit. `permissions.manage` |
| `DELETE api/permissions/{id}` | delete — `is_system` + in-use guards; `deleted` audit. `permissions.manage` |
| `GET api/permissions/sod-conflicts` | the `SOD_CONFLICTS` pair list `assign()` enforces — feeds the upfront checkbox markers. `permissions.assign` |
| `POST api/permissions/assign` | `permission_role` sync under five guards + diff audit; response role's `permissions` veiled for non-superadmins. `permissions.assign` |
| `GET api/roles` | role select + grant preselect (`role.permissions` nested, F18-veiled). `roles.view` |

## Findings & gaps

**P4 — Minor behaviors worth knowing (info).**

- `permissions.list` is exact-match — a `permissions.manage`-holder
  (superadmin-only anyway) without the literal list code couldn't read
  the catalog it manages. The tenant-usable Assign surface needs the
  **pair** `permissions.list` + `permissions.assign`.
- `PermissionPage.jsx` is an unrouted predecessor of the tabbed page —
  dead code carrying its own stale copies of every handler.
- Emptying a role (`Reset` → Save, or `permission_ids: []`) is legal
  and total — its holders become unloginable at the next attempt, not
  just permissionless mid-session.
- Inactive permissions remain selectable in the assign matrix — the
  grant attaches but resolves to nothing until reactivated (a dormant
  pre-grant, not a validation error).
- `name` isn't uniqueness-validated on create — two permissions can
  share a label; only `code` is identity.
- `show()`'s `viewed` audit has no frontend caller — same pattern as
  roles/users.
- The assign role-select auto-picks the first **writable** role
  (falling back to `roles[0]` when none are writable) with its
  existing grants preselected. A stray *Save* on load is a no-op sync
  (same ids) but still writes an `updated` audit row.
