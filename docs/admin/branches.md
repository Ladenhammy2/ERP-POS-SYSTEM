# Branches

> The permitted-location registry for the current tenant — every
> `branch_id` in the system points here. Branches are the unit the
> `BelongsToCompany` **branch scope** narrows on: `branch_user` marks
> which locations a user may see, `session('current_branch_id')` is the
> active narrow, and NULL `branch_id` means *"company-level row"*
> (visible only to unrestricted users). This page creates, edits,
> deactivates and deletes locations inside `session.current_company_id`.

**Status:** draft
**Navigation:** Sidebar → Account → Branches (`adminNavigation.js:152`, `permission: ['branches.manage','branches.view','branches.create','branches.edit']` — any-of)
**Frontend:**
- `resources/js/modules/branches/pages/BranchesPage.jsx` — server-driven list (`useServerTable` + `DataTable`)
- `resources/js/modules/branches/pages/BranchFormPage.jsx` — full-page add/edit wrapper (`FormContainer`)
- `resources/js/modules/branches/components/BranchForm.jsx` — the form

**Backend:** `app/Http/Controllers/BranchController.php` · `app/Models/Branch.php` · `app/Support/BranchScope.php` · `EnforceUserScope` middleware
**Endpoints** (hand-registered, `routes/web.php:188-198`):
`GET api/branches` · `GET api/branches/accessible` · `GET api/branches/search` ·
`GET api/branches/{id}` · `POST api/branches` · `PUT|POST api/branches/{id}` ·
`DELETE api/branches/{id}` · `GET api/branch/current` · `POST api/branch/switch/{id}` · `POST api/branch/clear`
**Permissions** (`CheckPermission` map — `@branches` expands per HTTP method):
- Sidebar item: any of `branches.manage`/`view`/`create`/`edit`; the page then gates each control on the verb the server requires (`manage` implies all)
- `GET api/branches` → `branches.view`
- `POST api/branches` → `branches.create`
- `PUT|POST api/branches/{id}` → `branches.edit`
- `DELETE api/branches/{id}` → `branches.delete`
- `GET api/branches/{x}` → `null` (open — `show` self-scopes: session company + `assertCanAccess`)
- `api/branches/accessible`, `api/branches/search`, `api/branch/*` (current/switch/clear) → `null` (open, actor-scoped in-controller)

Seeded codes: `branches.view` / `.create` / `.edit` / `.delete` /
`.manage` — the full verb set; `branches.manage` implies all of them.
**Scope:** **tenant-owned** — `branches.company_id` FK → `companies`
(`cascadeOnDelete`). `Branch` deliberately has **no `BelongsToCompany`**
trait (it *is* the scoping unit); every endpoint keys off
`session('current_company_id')` manually instead.

---

## Purpose & Scope

**Purpose.** Maintain the company's locations. A branch row is:

- a **permitted location** in `branch_user` — any branch grant makes the
  user *restricted* inside that company (`hasCompanyAccess` returns
  false the moment one exists);
- a **data partition** — `branch_id` columns on ~35 tables split rows
  by location; NULL = company-level (shared) rows;
- the **session narrow** — `current_branch_id` filters everything the
  actor sees; restricted users' feeds/switchers only ever show assigned
  active branches;
- a **picker feed** — `api/branches/search` + `api/branches/accessible`
  power every branch dropdown, the sidebar switcher, and the user
  form's access tree.

**Out of scope:** who holds which branches (Users page — `branch_user`
is written by `UserController`), what the branch scope filters (each
module's own doc), and company switching (Companies page).

---

## Data Model

`branches` — tenant table:

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | `{id}` route binding — **id `0` is reserved**: the "company-level / Head Office" pseudo-location (not a row) |
| `company_id` | FK → companies, `cascadeOnDelete` | set from `session.current_company_id` on `store` — never client-supplied |
| `name` | string | required |
| `code` | string(50), nullable | `TenantRule::unique('branches','code')` per company (mirror of the DB `unique(company_id, code)` → duplicates are a fielded 422); `ignore()` on update; multiple NULLs allowed |
| `email`, `phone`, `address`, `city`, `state`, `postal_code`, `country` | strings | optional |
| `is_head_office` | bool, default false | CAS-style: setting it clears the flag on every sibling — inside the same `DB::transaction` as the write + audit; **presentational only** — orders lists and labels pickers/sidebar "(HQ)"; no functional defaults consume it |
| `is_active` | bool, default true | **functional**: `search`, `accessible`, and restricted `index` all force `is_active = true`; unrestricted users see everything |
| `description` | text | optional |

**Model.** `App\Models\Branch` — `company()` belongsTo, `users()`
belongsToMany via `branch_user`. Plain Eloquent — no trait, no scopes,
no soft deletes.

**`branch_user`** — `branch_id`/`user_id` both `cascadeOnDelete`, unique
pair. Deleting a branch strips the grants — now counted and disclosed in
the delete dialog (`grants`) and restricted to company-level actors.

**Referencing tables.** ~70 migrations add `branch_id` — virtually all
`nullable + nullOnDelete`: employees, departments, customers, suppliers,
sales/purchases/payments/expenses, registers, stock layers, attendance,
activities, proformas/quotations… Two exceptions **cascade**:
`stock_transfers.source/destination_branch_id` (transfer rows die with
either endpoint) and `branch_user`. Deleting a branch therefore
**relocates** most referencing rows to company-level NULL while
destroying transfers and grants — the delete flow discloses both
categories with counts before it can run.

---

## The Page

`BranchesPage` mounts `useServerTable('api/branches', {defaultSort:'name'})`
→ server-side pagination/search/sort/filters — and `DataTable` with
`rowActions` + `searchable` + `exportable` + `exportFilename="branches"`
+ an `is_active` status filter. `Dashboard` passes `user` +
`permissions` — the page derives `canCreate`/`canEdit`/`canDelete`
(superadmin or `branches.<verb>`/`branches.manage`) and forwards
`permissions` to `DataTable` so `export.view` holders get the export
icons.

### Table

Columns: **Name** (+ indigo `Head Office` pill on `is_head_office`) ·
**Code** · **Email** · **Phone** · **City** · **Status** (Active/Inactive
pill) · **Actions**.

| Action | Gate | Behavior |
|---|---|---|
| **Add Branch** | `branches.create`/`manage` or superadmin | `activeKey → branches.add` → `BranchFormPage`; a deep-linked `branches.add` without the verb falls back to the list (`Dashboard.jsx`) |
| **Edit** (pencil) | `branches.edit`/`manage` or superadmin | `activeKey → branches.edit` with the row — server re-scopes to session company + `branches.edit` |
| **Delete** (trash) | `branches.delete`/`manage` or superadmin | Typed-confirm dialog (must type the branch name) disclosing the split consequences — *"Moved to company level"* counts (employees/departments/customers/suppliers/sales/POs/payslips/stock) and *"Permanently deleted"* counts (stock transfers, user grants) → `DELETE api/branches/{id}`; disabled on the row flagged `is_current` (your own session branch) |
| **Search** | server-side | `?search=` like-matches name/code/email/phone/city |
| **Status filter** | server-side | `?is_active=1/0` — unrestricted users only see it take effect; restricted users' feed is force-active anyway |
| **Sort** | server-side | `?sort=&dir=` on name/code/email/phone/city/is_active/is_head_office |
| **Export** | `exportable` + `export.view` | `permissions` forwarded to `DataTable` → `?export=` → `maybeExport` + `data_export` audit |

What you see depends on your access inside the session company:

| Actor | Feed |
|---|---|
| superadmin / `role === 'admin'` / `hasCompanyAccess` | **all** branches incl. inactive (+ filters) |
| branch-restricted user | only their **assigned** branches, `is_active = true` forced — they can't see or filter inactive rows at all |

### Form

`BranchFormPage` → `FormContainer` → `BranchForm` — `PUT api/branches/{id}`
on edit, `POST api/branches` on create. Sections: **Branch Information**
(name*, code, email, phone) · **Address** (address, city, state,
postal_code, country) · **Settings** (`is_head_office`, `is_active`
checkboxes, description). Errors render as toasts only.

Setting **Head Office** on create or edit clears `is_head_office` on
every other branch in the company first — the CAS + write + audit all
run inside one `DB::transaction`, so the one-HQ invariant can't be left
half-applied.

---

## Endpoints

| Method & path | Permission | Behavior | Audit |
|---|---|---|---|
| `GET api/branches` | `branches.view` | Session-company branches. No table params → `{data:[]}` (head-office first, then name). `?page/per_page/sort/export` → paginated/`maybeExport`. `?company_id=all` → cross-company **access tree** (see below). Restricted users → assigned `is_active` rows only | `exported` (module `data_export`) |
| `GET api/branches/accessible` | `null` | Sidebar switcher feed — same actor split as index, **active only**, plus `has_company_access`; `?company_id=all` → the same access tree (deliberately permission-free: the data never escapes the actor's access) | — |
| `GET api/branches/search` | `null` | `?company_id=` via `BranchScope::resolvedCompanyId` (validated vs accessible companies). Active only; `?search=` name/code; `?limit=` ≤100; `?exclude_id=`. Prepends the **id-0 "Company (Head Office)" pseudo-row** for company-level users. Returns `data` + `has_company_access` + `current_id` (session branch, only if it belongs to the resolved company) | — |
| `GET api/branches/{id}` | `null` | id `0` → pseudo-location (`assertCanViewCompanyLevel` — restricted 403). Else session-company-scoped `firstOrFail` + `BranchScope::assertCanAccess` — foreign/other-company ids 403, cross-company ids 404 | — |
| `POST api/branches` | `branches.create` | 400 when no session company. `company_id = session`. Head-office CAS + create + audit in one `DB::transaction` | `created` |
| `PUT\|POST api/branches/{id}` | `branches.edit` | Session-company-scoped `firstOrFail` (cross-company → 404). Same transactional head-office CAS when newly set. `updated` audit w/ old+new inside the transaction | `updated` |
| `DELETE api/branches/{id}` | `branches.delete` | Session-company-scoped + **company-level gate**: a branch-restricted actor (any `branch_user` row → `hasCompanyAccess` false) 403s *"Only a company-level user can delete a branch"* — the mass relocation is a company-level decision. Delete + `deleted` audit in one `DB::transaction`; the FK layer then relocates `nullOnDelete` references to company-level and destroys `stock_transfers` (both endpoints cascade) + `branch_user` grants | `deleted` |
| `GET api/branch/current` | `null` | Session branch or null; forgets a stale id | — |
| `POST api/branch/switch/{id}` | `null` | 404 unknown; 403 when the branch isn't in the session company; for non-`role==='admin'` actors without company access → `accessibleBranchIds` must contain it (403). Sets `current_branch_id`; audits *"Switched to branch …"* | `updated` |
| `POST api/branch/clear` | `null` | Forgets `current_branch_id` → union view | — |

**`?company_id=all` access tree** (`branchesWithinActorAccess`) — used
by `UserFormPage`'s grant pickers: superadmin gets every branch with
`company:id,name`; a member gets **all branches incl. inactive** for
companies where they hold company-level access (so the picker can show
and remove existing grants) and only **assigned active** branches in
companies where they're restricted.

## Validation & errors

| Field | Rule | Notes |
|---|---|---|
| `name` | `required\|string\|max:255` | |
| `code` | `nullable` `string` `max:50` `TenantRule::unique('branches','code')` | per-company unique (session company; `ignore(branch.id)` on update) — duplicates → fielded 422, never SQLSTATE 500; NULL stays exempt |
| `email` | `nullable\|email\|max:255` | |
| `phone`, `city`, `state`, `postal_code`, `country` | `nullable\|string\|max:…` | |
| `address`, `description` | `nullable\|string` | |
| `is_head_office`, `is_active` | `boolean` | absent = false on create, unchanged on update |

404s are scope-based (session company) — a foreign-tenant id looks like
it doesn't exist. `switch` 403s carry *"Branch does not belong to
current company"* / *"You do not have access to this branch"*. `store`
with no session company → 400 *"No company selected"*.

## Authorization walls

| Wall | Where | Effect |
|---|---|---|
| Nav item | `adminNavigation.js:152` | any of `branches.manage`/`view`/`create`/`edit`; per-control gating inside the page (`canCreate`/`canEdit`/`canDelete`), `branches.add` deep-link falls back to the list without `create`/`manage` |
| List | `GET api/branches` | `branches.view` + session company + restricted→assigned-active split |
| Write | `@branches` verbs | `create`/`edit`/`delete` all resolve the branch inside the session company — cross-company writes need a company switch first |
| Read one | `GET api/branches/{x}` | `null` map + in-controller scoping (`firstOrFail` + `assertCanAccess` + `assertCanViewCompanyLevel` for id 0) — deliberately open for AsyncSelect resolves |
| Picker feeds | `null` | `search`/`accessible` actor-scoped; `has_company_access`/`current_id` let pickers mirror the sidebar |
| Session | `api/branch/*` | `null` map + controller checks — `switch` enforces same-company + access; `clear`/`current` are session writes/reads |

**Admin checks use `isAdmin()`** (not raw `role === 'admin'`) — an
expired-grant `role='admin'` user gets **no** admin bypass here;
`roleGrantExpired()` resolves them as roleless, so `switch`'s
accessible-branch gate applies to them like any restricted user (BR7).

## Side effects & audit

`AuditLog` rows, `module: 'settings'`, `subject_type: 'Branch'`,
`company_id = branch->company_id` (or session on delete):

- `created` — new-values snapshot — inside the same `DB::transaction` as
  the head-office CAS + create
- `updated` — old + new snapshots — inside the same `DB::transaction` as
  the CAS + update
- `deleted` — old snapshot + `subject_name` preserved — inside the same
  `DB::transaction` as the delete
- `updated` *(switch)* — `description: "Switched to branch …"` into the
  branch's company — a lone audit write by design: a session mutation
  isn't a DB row, there's nothing to roll back alongside (same
  convention as `api/company/switch`)
- `exported` — `module: data_export` via `ExportsTable` when `?export=`
  hits `maybeExport` (with params snapshot)

Other side effects: deleting the branch that is `current_branch_id`
self-heals — `EnforceUserScope` forgets it on the next request
(`Branch::find` → null). Deleting/deactivating a branch that users are
assigned to shrinks `accessibleBranchIds` immediately (grants cascade
on delete; `is_active` filters on deactivation) — sessions re-resolve
each request.

## Cross-page effects

| Change here | Lands where |
|---|---|
| Add branch | `api/branches/search`/`accessible`/`index` feeds → every branch picker + sidebar switcher; the company now "has branches" → `branch_id` becomes **required** on new employees/departments (`TenantRule::exists('branches')` + `assertCanAccess`) |
| Deactivate | Drops out of `search`/`accessible`/restricted-`index` feeds (active-only) → no new grants/picks; **existing data stays scoped to it** — rows keep their `branch_id`; assigned users lose it from `accessibleBranchIds` |
| **Delete** | Company-level actors only (restricted users 403); typed-name confirm discloses counts. `nullOnDelete` relocates referencing rows to company-level → **invisible to all restricted users**; `stock_transfers` on either endpoint and `branch_user` grants are **destroyed**; a restricted user whose only branch is deleted ends with `accessibleBranchIds = []` → sees nothing; employees/departments go NULL → "legacy NULL" rows needing manual repair |
| `is_head_office` | Reorders lists + "(HQ)"/"Head Office" labels in pickers/sidebar only — no functional defaulting consumes it |
| Switch (`switch`/`clear`) | `current_branch_id` narrows (or un-narrows) every `BelongsToCompany`-scoped query for the actor — the POS terminal binds its register flow to it (`PosTerminalPage` calls `branch/switch`+`clear`) |

## Findings & gaps

| # | Severity | Finding |
|---|---|---|
| BR6 | info | Quirks: branch-restricted `branches.create` holders mint branches they can't themselves see (index filters to assigned-active). Restricted users can never see or be re-granted inactive branches through any feed. `switch` audits as `updated` — a session-context change logged like a data edit. `is_head_office` is purely presentational (ordering/labels) — no default-location logic consumes it |

**Resolved** (details + verification in `findings-tracker.md`): **BR1**
delete attended — company-level gate (restricted 403), per-row
`references` counts (9 `nullOnDelete` tables + `transfers`/`grants`
cascades) ship on index rows and drive a typed-confirm dialog that
splits "moved to company level" from "permanently deleted"; delete +
audit in one `DB::transaction`. **BR2** `code` —
`TenantRule::unique('branches','code')` + `ignore()` on update → fielded
422. **BR3** nav accepts `manage`/`view`/`create`/`edit`, the page gates
each control on its verb, `branches.add` deep-link falls back to the
list. **BR4** `permissions` forwarded to `DataTable` → `export.view`
icons render. **BR5** head-office CAS + write + audit inside
`DB::transaction` on store/update/destroy (`switch` audit is a lone
write by design — session mutation, nothing to roll back). **BR7** raw
`role !== 'admin'` checks in `index`/`switch` → `!isAdmin()` — an
expired grant no longer bypasses the accessible-branch gate. Covered by
`tests/Feature/BranchManagementTest.php` (10 tests).
