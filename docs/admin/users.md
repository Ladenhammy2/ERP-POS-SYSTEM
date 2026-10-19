# Users

> The account administration page — create and edit login accounts, assign
> companies & branches, attach roles (with maker-checker approval on
> elevated grants), link employee records, and deactivate or delete users.
> Everything a login session can do is decided here.

**Status:** draft
**Navigation:** Sidebar → Account → Users
**Frontend:**
- `resources/js/modules/user/pages/UserPage.jsx` — list/form state container
- `resources/js/modules/user/components/UserTable.jsx` — shared `DataTable` + row actions
- `resources/js/modules/user/pages/UserFormPage.jsx` — the create/edit form (no separate pages)
**Backend:** `app/Http/Controllers/UserController.php`
**Endpoints:** `Route::apiResource('api/users')` +
`GET api/users/search` + `GET api/users/{id}/lookup` +
`POST api/users/{id}/approve-role` + `POST api/users/{id}/reject-role` +
`POST api/users/{id}/unlock`
(`routes/web.php:596-601`)
**Permissions:**
- Sidebar item: `users.manage` (`adminNavigation.js:144`)
- API per verb (`api/users → @users`): GET `users.view` · POST `users.create` ·
  PUT/PATCH `users.edit` · DELETE `users.delete`
- `approve-role` / `reject-role` / `unlock`: `users.edit`
- `api/users/search`: **open** (authenticated, tenant-scoped — strips
  `email` for callers without `users.view`/`users.manage`, 403s sessions
  whose effective permission list is empty)
- UI gates: Add `users.create`, Edit/Approve/Reject/Unlock `users.edit`, Delete `users.delete`
- Export button: `export.view` (server-enforced + audited as `data_export`)
**Scope:** the list is restricted to the session company's members — users
who hold a `company_user` row for the current company **or** a
`branch_user` row into one of its branches. Every mutation additionally
requires the target to share at least one accessible company with the
actor (`assertUserInScope`); a `whereRaw('1 = 0')` makes a missing
company context fail closed.

---

## Purpose & Scope

**Purpose.** The one place where login accounts are provisioned: identity
(name/email/password), status, role grant, tenant membership
(`company_user`), location restriction (`branch_user`), department, and
the employee self-service link. Role resolution, permission derivation,
login gates and session lifecycle all hang off what this page writes.

**In scope**

- The users list — columns, search, sort, pagination, export
- Add / Edit User — the full-page form (account details, role & status,
  company & branch access tree, employee link)
- Approve / Reject — the maker-checker actions for elevated role grants
- Unlock — clearing a brute-force login lockout
- Delete user — confirmation, session kill, soft delete
- What this page's writes do to logins, sessions, permissions and
  pickers system-wide — see *Cross-page effects*

**Out of scope**

- Role & permission *definition* — the Roles page (`RoleController`,
  `api/roles`); this page only *assigns* roles
- The user's own profile / password self-service
- The employee record on the other side of the `employee_id` link —
  [HRM Employees](../hrm/employees.md)
- Login screen, rate limiting and lockout *implementation* — `routes/web.php:204-304`;
  only the user-facing consequences are described here

## Data model

`users` columns the page reads/writes (plus the auth columns it surfaces
read-only):

| Column | Written by | Meaning |
|---|---|---|
| `name`, `email`, `phone`, `department_id` | form | Identity + org grouping |
| `password` | form (hashed cast) | `Password::default()` — 8+ chars, mixed case + a number, plus HIBP breach check outside tests; blank on edit = unchanged |
| `role` | resolved from the role select | **The role CODE, not an id** — `roleModel` joins `roles.code` (F11). The `__pending__` sentinel resolves to no role |
| `role_expires_at` | form | Time-boxed grant — once past, the role resolves to nothing (F8) |
| `role_granted_by` | system | Actor id stamped on any applied grant |
| `pending_role`, `pending_role_expires_at` | maker-checker | Queued elevated grant awaiting a second approver |
| `role_change_requested_by`, `role_change_requested_at` | maker-checker | Who/when filed the pending request (maker ≠ checker) |
| `status` | form | `active`/`inactive` — gates login + mid-session (U1) |
| `is_superadmin` | **never** the form | Platform-owner flag; not mass-assignable, not editable here |
| `failed_login_count`, `locked_until`, `lockout_count` | login flow | Lockout state — a future `locked_until` renders an amber badge under Status and surfaces the **Unlock account** row action; `lockout_count` drives the escalating window. All three are cleared by unlock, a successful login, or an admin/user password reset |
| `last_login_at`, `last_login_ip` | login flow | Shown in the Last Login column |
| `deleted_at` | delete | Soft delete — audits/`created_by` links keep their owner |
| `username` | — | Legacy column: fillable but never written or shown |

Access pivots: `company_user` (tenant membership) and `branch_user`
(permitted locations, **restrictive whenever any exist for that
company**). `employees.user_id` holds the self-service link (one-way FK
on the employee row).

## List page

`UserPage` drives the shared server-side table
(`useServerTable('api/users', { defaultSort: 'name', defaultDir: 'asc' })`) —
every change reloads the page from the server. Two views share one
screen: the table, or the `UserFormPage` form (Add/Edit) with a Back
button.

### Columns

| Column | Sortable | Renders |
|---|---|---|
| Name | yes | `users.name` |
| Email | yes | `users.email` |
| Phone | no | `users.phone` |
| Department | yes (leftJoin on `departments.name`) | `department.name` or `-` |
| Companies | no | badge per `company_user` membership, or `-` |
| Branches | no | teal badge per `branch_user` row; empty list shows *"All / Company-level"* — the access semantics: no branch rows inside a company = all its branches |
| Role | yes | role-code pill (purple for `admin`, blue otherwise); `__pending__` displays *"awaiting approval"*; an amber *"pending: \<code\>"* badge sits underneath whenever `pending_role` is set |
| Status | yes | green `active` / red `inactive` pill; an amber *"locked until \<datetime\>"* badge sits underneath while `locked_until` is in the future (company `formatDateTime`) |
| Last Login | no | `last_login_at` via the company-format `formatDateTime` + `last_login_ip` sub-line; *Never* when null |
| Actions | no | see below |

### Search & sort

- Server-side search (`?search=`) matches `name`, `email`, `phone`, the
  `role` code **and** `department.name` (LIKE, any-fragment).
- Sort whitelist: `name`, `email`, `role`, `status`, `department`.
  Anything else falls back to `name asc`.
- Pagination: `per_page` (default 25, or the company default page size;
  `'all'` returns everything; hard cap 1000).

### Header action & export

- **Add User** (`users.create`) → switches to the form view.
- **Export** (`export.view`) → `?export=csv|json|pdf|print` streams the
  *filtered, company-scoped* query — columns: Name, Email, Phone,
  Department, Role, Status. Each export writes a `data_export` audit row
  with format, path and params.

### Row actions

`DataTable.ActionMenu` per row:

| Action | Gate | Call |
|---|---|---|
| **Approve role: \<code\>** | row has `pending_role` + `users.edit` | `POST api/users/{id}/approve-role` |
| **Reject role: \<code\>** | row has `pending_role` + `users.edit` | `POST api/users/{id}/reject-role` |
| **Unlock account** | row's `locked_until` is in the future + `users.edit` | `POST api/users/{id}/unlock` |
| Edit | `users.edit` | switches to form view with the row's data |
| Delete | `users.delete` | `DeleteConfirmation` dialog → `DELETE api/users/{id}` |

The seeded bootstrap account (`admin@pay.com`) renders a greyed
*Protected* label instead of a menu — the frontend mirror of the
server's superadmin-only rule. The requester's own Approve action is
**not** hidden client-side — the server 403s it (see maker-checker).

All mutations toast the server's `message` (or a fallback) and refresh
the table.

## Add User (`users.create`)

`UserFormPage` — sections:

### Account Details

| Field | Rules |
|---|---|
| Name | required, ≤255 |
| Email | required, `type=email`, **globally unique** (`unique:users,email` — across all tenants) |
| Password | required on create, min 8, `hashed` cast (bcrypt) |
| Phone | nullable, ≤50 |

### Role & Status

| Field | Rules |
|---|---|
| Role | `AsyncSelect` on `api/roles/search` resolving via `api/roles/{id}/lookup` — both carry the F10 grant set (`roles.*`/`users.*`); **required** `exists:roles,id`, except blank on a `__pending__` target preserves the queued grant; the select is id-keyed while `users.role` stores the code |
| Role expires at | optional `datetime-local`; blank → `null`. Applies only to the *granted* role — a queued grant stores it on `pending_role_expires_at` instead |
| Status | `active`/`inactive` select, required |
| Department | `AsyncSelect` on `api/departments/search` (open, active-only) resolving via `api/departments/{id}/lookup`; `TenantRule::exists('departments')` |

### Company & Branch Access

A checkbox tree built from `GET api/companies/search` + `GET
api/branches/accessible?company_id=all` — both permission-`null` and
actor-scoped server-side, so a `users.create`/`users.edit` manager needs
no `companies.view`/`branches.view` grant and can never see (or grant)
outside their own access:

- Checking a **company** grants membership = *all its branches*
  ("All branches" badge); its branch checkboxes render pre-ticked and
  disabled ("via company").
- Checking individual **branches** (with the company box clear) creates
  `branch_user` rows = location-restricted access.
- Companies the actor can't see as a company (branch-only reach) still
  appear as a synthetic *"branch access only"* node so their branches
  remain assignable.
- Branches collapse per company; HQ and Inactive badges shown.
- **Nothing checked** → store falls back to the actor's own slice: a
  company-level creator attaches the *session company*; a
  branch-restricted creator attaches **their own assigned branches**
  (never the whole company they reach only through branches).

Backend guard (`assertIdsAssignable`): every submitted **company** id
must satisfy the actor's `hasCompanyAccess()` — branch-reach alone
cannot mint company membership — and every **branch** must sit inside
the actor's own accessible-branch set for its company. You can only hand
out slices of your own access. On **update**, ids the target already
holds are exempt from the submitted-id check (see *Edit User*).
Superadmin exempt.

### Employee Link

Rendered **only when the selected role's code is `employee`**: an
`AsyncSelect` on `api/employees/search` with
`unlinked_only=1&current_user_id={id}` (unlinked employees plus the one
already linked when editing). On save the controller writes
`employees.user_id`; on update it first unlinks any *other* employee
previously linked to this user, then links the new one (or leaves
unlinked when the field is cleared).

### What the server does (`store`)

Inside one `DB::transaction` (F14 — account, pivots, employee link and
audit commit or roll back together):

1. Validate; `assertRoleAssignable` — subset rule + admin-tier +
   own-role + company-owned checks (see *Authorization walls*).
2. Resolve the role; if `roleNeedsApproval` and the actor isn't
   superadmin → `users.role = '__pending__'`, the real code lands in
   `pending_role` (+ requested expiry + requester stamp).
3. Otherwise `role = <code>`, `role_expires_at` set, `role_granted_by =
   actor`.
4. Attach `company_ids`/`branch_ids` (or the session-company fallback).
5. Link the employee when provided.
6. Audit: `created` (full snapshot) **or** `role_change_requested`
   (pending code + expiry).

Response `201`: `{ message, data (with department/companies/branches/
roleModel), role_pending_approval }` — the pending message reads
*"User created — role assignment is pending approval by another
manager"*.

## Edit User (`users.edit`)

Same form. Prefill notes:

- `role` loads from `roleModel.id` (code → id for the select); a
  `__pending__` user resolves no `roleModel` → **the select is blank** —
  and blank is meaningful: it submits no `role`, which the server reads
  as *"leave the queued grant alone"*. Picking a role instead is the
  deliberate escape (an ordinary one applies and clears the queue; an
  elevated one replaces it).
- `role_expires_at` is trimmed to `datetime-local` precision.
- `password` starts blank — empty submits the field removed → unchanged.
- A `pending_role` banner explains the queued grant and the blank-keeps
  rule: *"…takes effect only after approval from the user list. Leave
  Role blank to keep this pending grant — choosing one replaces it."*

Server-side ordering (`update`):

1. **Bootstrap protection** — `admin@pay.com` is editable only by a
   platform superadmin.
2. `assertUserInScope` — target shares an accessible company (self is
   always in scope).
3. `assertNotAdminTarget` — platform superadmins only mutable by
   superadmins; non-admin actors can't touch `admin`-role holders.
4. Validate (same rules; `email` unique ignores self; `password`
   nullable; `role` is `required` **unless the target is `__pending__`** —
   blank there preserves the queued grant, a decided role can never be
   unset).
5. `assertRoleAssignable` — runs on **every** update that submits a
   role, even an unchanged one (skipped on a blank-role pending edit —
   there is nothing to check).
6. `assertIdsAssignable` — the submitted pivots stay inside the actor's
   access.
7. `assertNotLastAdmin` — refuse a change that would strip the target's
   last company admin / the platform's last superadmin.
8. Maker-checker: a role **change to an elevated role** by a
   non-superadmin queues `pending_role` instead of applying; demotions
   and ordinary roles apply immediately. A *decided* grant clears any
   older pending request.
9. Inside the transaction: profile update, pending/grant fields, pivot
   **merge** — `companies`/`branches` sync the submitted ids **plus**
   any existing rows outside the actor's manageable set (companies the
   actor lacks `hasCompanyAccess` on; branches outside their accessible
   set). A scoped manager's save replaces their own slice while foreign
   grants ride through untouched — never silently wiped, never required
   to be re-submitted. A company-level admin manages everything the
   target holds, so for them the merge degrades to a plain sync (full
   revocation stays possible). Employee re-link, then:
   - **password was set** → inside the transaction the lockout fields
     reset (`failed_login_count = 0`, `locked_until = null`) — a fresh
     credential never inherits a stale brute-force lock; then
     `SessionKiller::forUser(id, except=own session)` — administrative
     reset kills all of the target's sessions (U6).
   - **status flipped to inactive** → `SessionKiller::forUser(id)` —
     deactivation bites immediately, not at token expiry (U5/U1).
   - Audit: `updated` (old/new snapshot) **or**
     `role_change_requested`.

`role_expires_at` edits on an *unchanged* role apply directly — expiry
tuning isn't itself an elevated grant. Setting a role change to an
elevated role on a **pending** user replaces the queued code; picking an
ordinary role applies it and discards the queue. Submitting **no role
at all** on a pending user leaves `role`, `role_expires_at` and the
pending fields completely untouched — phone/name/status edits don't
need a decision.

## Role grants — resolution, expiry, maker-checker

### Resolution (what `users.role` means at runtime)

- `resolvedRole()` joins `roles.code`; expired grants (`role_expires_at`
  past, F8) and company-owned roles on a non-member (F2) resolve to
  **no role** → zero permissions.
- `permissionCodes()` = active role → active permission rows, minus
  platform-reserved codes for non-superadmins (F18).
- `isAdmin()` is a tier, not a permission set: `role === 'admin'` or the
  resolved role's code — the reason only admins may grant `admin` (F1).
- Inactive accounts can't authenticate, and `EnforceUserScope` kills any
  live session on the next request (U1 mid-session bite).
- The login permissionless gate (`pay_finalize_login`) denies a session
  whose role resolves to zero permissions — `employee` exempt
  (self-service portal). **This is what makes `__pending__`
  unloginable**: the account exists, the password is valid, but the
  sentinel grants nothing.

### Maker-checker on elevated grants (F13)

`roleNeedsApproval` = `admin`, **or** any permission that is
platform-reserved, exact-match-sensitive (`security.exact_match_permissions`),
**or** a `*.manage` code.

| Event | Result |
|---|---|
| Non-superadmin assigns an elevated role (create or change) | `role='__pending__'` + `pending_role`/`pending_role_expires_at`/`role_change_requested_by/at` set; `role_change_requested` audit; user keeps their current role (or none, on create) |
| `POST api/users/{id}/approve-role` (`users.edit`) | Approver must differ from requester, pass `assertUserInScope` + `assertNotAdminTarget` + **re-run** `assertRoleAssignable` (powers are re-evaluated at approval time). Row lock re-reads `pending_role` — a racing reject/consumed grant 422s. Applies role + pending expiry, stamps `role_granted_by = approver`, clears pending fields; `role_approved` audit |
| `POST api/users/{id}/reject-role` (`users.edit`) | Any in-scope editor — including the requester (a withdraw). Same row lock; clears pending fields; `role_rejected` audit carrying the rejected code |
| Superadmin assigns | Applies directly — maker-checker is a control on *tenant* actors |

Pending state on the list: role pill shows *awaiting approval* (or the
current role) + amber `pending: <code>` badge; the form shows the amber
banner; Approve/Reject actions appear for `users.edit` holders.

Queued grants are also protected at the role catalog: `RoleController`
refuses a **code rename** or **delete** while either `users.role` *or*
`users.pending_role` matches the role's code — a queued grant can never
be orphaned into *"the pending role no longer exists"* on approve.

## Login lockout & unlock (`users.edit`)

The login flow (`routes/web.php`, not this page) counts consecutive
failed passwords in `failed_login_count`; at
`security.lockout_threshold` (default 20) it writes
`locked_until = now + security.lockout_minutes × escalation` (default
30 base) and the account refuses every attempt until then — *even the
correct password*. Each repeat trip **doubles** the window — 30 → 60 →
120 min, capped at 4× base — tracked by `lockout_count`, which survives
past `locked_until` so waiting out one lock doesn't reset the price of
the next; the `account_locked` audit notes the lock number and minutes.
The refusal is **indistinguishable from a bad password**: the lock check
runs after `Auth::attempt` (keeping Laravel's auth timebox in play) and
returns the same `401 Invalid credentials`, so lockout state can never
confirm that an account exists. The denial is still audited as
`login_denied`, and attempts against an already-locked account do **not**
count toward the threshold — otherwise an attacker could keep re-tripping
the lock and hold the account indefinitely. A successful login clears
all three fields (`failed_login_count`, `locked_until`, `lockout_count`)
— and also resets the login
throttle's targeted `email|ip` bucket (the IP-wide bucket keeps counting,
so one success on a shared address can't refund an attacker's budget).

Two administrative ways out, both on this page:

| Path | When | Effect |
|---|---|---|
| **Unlock account** row action → `POST api/users/{id}/unlock` | `locked_until` in the future (the only state where the action renders) | `failed_login_count = 0`, `locked_until = null`, `lockout_count = 0` inside a transaction + `unlocked` audit (old↔new snapshot). 422 *"This account is not locked."* on an unlocked/expired-lock target — expired locks clear themselves at the next successful login anyway |
| **Password reset** via Edit (any `users.edit` save that sets `password`) | Locked or not | Same field reset inside the update transaction, plus `SessionKiller` (U6) — the credential change *is* the unlock |

The unlock endpoint enforces the same walls as edit: bootstrap-admin
protection, `assertUserInScope`, `assertNotAdminTarget` — and the map
requires `users.edit`. Unlocking does **not** touch sessions (nothing
was created by failed logins); if the goal is to evict possibly
attacker-controlled sessions, reset the password instead.

**Content-Security-Policy** (`SecurityHeaders` middleware, every
response): ships as `Content-Security-Policy-Report-Only` until
`CSP_ENFORCE=true` — violations log to `storage/logs` via the throttled,
CSRF-exempt `POST api/csp-report` sink and to the browser console
without blocking resources. Policy: `default-src/script-src
'self'` (dev-only `'unsafe-inline'` while Vite runs hot, plus `ws:` for
HMR), `style-src 'self' 'unsafe-inline'` (React inline `style` attrs),
`img/font 'self' + data:`, `worker-src blob:` (pdf.js), `object-src
'none'`, `frame-ancestors 'self'`. Flip to enforce once the report
stream is clean — it's the last XSS containment layer.

## Self-service password reset (login screen)

The login page's **Forgot Password** link drives a real email reset
flow (`POST api/forgot-password` → `POST api/reset-password`, both on
the `password-reset` throttle — 5/min per IP + 3/min per email):

1. **Request** — submits an email. The endpoint always answers 200 with
   *"If that email belongs to an account, a reset link is on its way."*
   — unknown, deactivated, and real accounts are indistinguishable
   (no account enumeration). For a real *active* account it writes a
   hashed single-use token to `password_reset_tokens` and mails
   `App\Mail\PasswordResetLink` → `{APP_URL}/?reset_token=…&email=…`.
   A token under 60s old isn't replaced — the debounce means resend
   can't spam the inbox even though the response still lies "sent".
   The request is audited `password_reset_requested`.
2. **Consume** — the reset link opens the login page in reset mode
   (`?reset_token` auto-selects it). Submitting the new password
   (`Password::default()` — 8+/mixed-case/number/breach-checked — + `confirmed`, same policy as the admin/self change forms)
   verifies the hash + a 60-minute expiry; success rewrites the
   password, clears `failed_login_count`/`locked_until` (a reset is an
   unlock), deletes the token, deletes **every `sessions` row for the
   user** (anyone inside on the old credential is out), and audits
   `password_reset`. Bad/expired/missing tokens → 422, password
   untouched.

## Delete user (`users.delete`)

Soft delete, behind `DeleteConfirmation`:

1. `admin@pay.com` → superadmin-only (403 otherwise).
2. `assertUserInScope` + `assertNotAdminTarget` + `assertNotLastAdmin`
   (deleting an admin = removing their access).
3. `SessionKiller::forUser(id)` — all live sessions die **before** the
   delete.
4. `DB::transaction`: `delete()` (sets `deleted_at`) + `deleted` audit
   (old snapshot, name preserved for the description).

The row survives for audit/`created_by` integrity; login is impossible
(deleted rows don't authenticate, sessions are already gone). There is
no restore path on the page — trashed users are invisible to the list
(`SoftDeletes` global scope) and to route-model binding (404).

## Authorization walls (all audited as `denied`)

Every refusal below writes a `user`-module `denied` audit row — actor,
reason, target, IP, UA — then returns `403 Forbidden: <reason>.`:

| Guard | Blocks |
|---|---|
| `assertUserInScope` | Acting on a user who shares no accessible company with you (cross-tenant), except self/superadmin |
| `assertNotAdminTarget` | Non-superadmin touching a superadmin; non-admin touching an `admin`-role holder — covers edit, delete, approve, reject, unlock |
| `assertRoleAssignable` | Granting `admin` without being admin; changing your **own** role; assigning a role owned by another company; assigning any role whose permission set isn't a subset of yours (`{ns}.manage` expansion honored) — a user-manager can't mint someone more powerful than themselves |
| `assertIdsAssignable` | Attaching companies/branches outside the actor's own access |
| `assertNotLastAdmin` | Removing (demote/deactivate/delete) a company's last active `admin`-role user or the platform's last superadmin |
| Self-approval | `role_change_requested_by === approver` → 403 |

## Cross-page effects

| Surface | Effect |
|---|---|
| **Login** | `status`, role resolution and lockout columns gate `POST api/login`; this page's writes decide whether a session can exist at all. Successful logins stamp `last_login_at`/`last_login_ip` (shown in the list); a login from an IP different to `last_login_ip` additionally writes a `login_new_ip` anomaly audit (old→new IP) — the session still proceeds, it's a review signal not a block. First-ever login (null previous IP) doesn't flag |
| **Sessions** | Password reset and deactivation kill the target's session rows immediately; deactivation also bites mid-session via `EnforceUserScope`. Unlock clears lockout state only — no session work |
| **Login lockout** | `failed_login_count`/`locked_until`/`lockout_count` are written by `POST api/login`, read by this page's Status badge, cleared by Unlock or an admin password reset — and by the user's own successful login after expiry |
| **Permissions** | `permissionCodes()` feeds the `api/login` + `api/user` payloads → `user.permissions` on the frontend → every nav item, UI gate and `CheckPermission` call |
| **`api/users/search`** | The shared people-picker backend — salesperson, attendee, creator and filter dropdowns across POS/HRM (sales, quotations, proformas, meetings, activities, employee form, payment modals, `FilterDropdown`). Tenant-scoped, strips `email` unless the caller has `users.view`/`users.manage`, 403s permissionless sessions (F10) |
| **`api/users/{id}` (show)** | Full detail view — writes a `viewed` audit; picker label resolves go through `api/users/{id}/lookup` instead (permission `null`, unaudited) |
| **`GET api/users` (non-table)** | No table params → returns `{data: [...]}` — the full company roster, 60-second `Cache::remember` keyed by company+actor (legacy picker payload) |
| **Employee link** | `employees.user_id` ↔ the HRM self-service portal and the login's `employee_id`/company routing (`pay_finalize_login` auto-sets the employee's company) |
| **Company/branch switcher** | `accessibleCompanies()` (companies + branch companies) feeds login company selection and `api/companies/search` |

## Automatic side effects

| Trigger | Effect |
|---|---|
| `GET api/users/{id}` (`show`) | `viewed` audit row — *not* fired by Edit on this page (the form uses the list row); every module's picker resolves call `api/users/{id}/lookup` (unaudited) |
| store / update / destroy | `created` / `updated` / `deleted` audit with old↔new attribute snapshots, actor, IP, UA — module `user` |
| Elevated grant queued | `role_change_requested` audit (pending code + expiry) instead of `created`/`updated` |
| Approve / Reject | `role_approved` / `role_rejected` audits (the reject row carries `rejected_role`) |
| Unlock | `unlocked` audit with the old↔new `failed_login_count`/`locked_until` snapshot |
| Any `deny()` | `denied` audit with the refusal reason |
| `?export=` | `data_export` / `exported` audit with format + params |
| Password set on update | `failed_login_count`/`locked_until` cleared in-transaction, then `SessionKiller` removes all target sessions (actor's own session survives if self) |
| Deactivation | `SessionKiller` + `EnforceUserScope` mid-session logout (403 `account_deactivated`) |
| All mutations | inside `DB::transaction` — business write, pivots, employee link and audit are atomic (F14); approve/reject additionally lock the user row `FOR UPDATE` |

## Findings & gaps

**F7 — Minor behaviors worth knowing (info).**
- The `username` column is fillable but never written, validated or shown.
- Sidebar gate is raw `users.manage`: a role holding
  `users.view`+`users.edit` but not `users.manage` has fully working APIs
  and no nav entry (deep links still work — the page degrades to
  read-mostly via its own per-action gates).
- Approve/Reject render for the requester too; the server correctly
  403-audits self-approval, but `role_change_requested_by` is already in
  the row payload — the UI could hide it.
- Self-deletion is allowed for non-admin `users.delete` holders — the
  request returns 200 while `SessionKiller` kills the actor's own session.
- `assertRoleAssignable` re-runs on every role-submitting update — any
  edit on a user whose *current* role the actor can no longer grant is
  refused wholesale (blank-role edits on `__pending__` targets are the
  exception: nothing to check, pending grant preserved).
- `api/roles/search` looks open in `CheckPermission::ROUTE_MAP` (`null`),
  but the route itself carries explicit middleware
  `permission:roles.view,roles.manage,users.view,users.create,users.edit`
  — the route-level declaration is authoritative. The Role AsyncSelect
  effectively requires `users.*` or `roles.*`; a plain cashier 403s
  (feature-tested).

## Validation & error handling

### Client-side guards (no request sent)

| Field | Guard |
|---|---|
| Name, Email | `required` |
| Password | `required` on create only, `minLength=8`, `autocomplete=new-password` |
| Email | `type="email"` |
| Role, Department, Employee | `AsyncSelect` — typed search; role/department/employee submits as ids |

Company/branch are click-to-toggle — nothing to validate client-side.

### 422 validation errors (server)

| Trigger | Message behavior |
|---|---|
| `name`/`email`/`password`/`phone`/`status` rules | standard Laravel messages (email unique is **global** — an email taken in another tenant also 422s) |
| `role` missing on a decided user, or not in `roles` | "The role field is required." / "…invalid." (blank is allowed only on `__pending__` targets) |
| `department_id`/`employee_id` outside tenant | `TenantRule` — "The selected … is invalid." (fail-closed with no company context) |
| `company_ids.*`/`branch_ids.*` nonexistent | `exists` messages (scope enforcement is `assertIdsAssignable`, a 403 — not validation) |
| `role_expires_at` not a date | "The role expires at is not a valid date." |
| approve/reject with nothing queued | "No pending role change on this user." |
| approve where the queued role was renamed/deleted | `deny("the pending role no longer exists")` → 403 (audited) — unreachable in practice: the role guards count `pending_role` as "still assigned", so the code can't be renamed/deleted from under a queue |
| unlock on an unlocked/expired-lock account | "This account is not locked." |

All surface via `err.response.data.message` as toasts (list mutations)
or a form-page toast.

### 403 / 404 errors

| Case | Result |
|---|---|
| Missing the verb's code | 403 → toast; list shows the failed state |
| Out-of-scope target (no shared company) | `Forbidden: out-of-scope user.` + `denied` audit |
| `admin@pay.com` touched by non-superadmin | `The bootstrap admin can only be managed by the platform owner` |
| Admin/superadmin target, insufficient tier | `Forbidden: cannot <verb> …` + audit |
| Role not assignable (subset/admin-tier/own-role/foreign-company) | `Forbidden: …` with the specific reason + audit |
| Company/branch ids outside actor's access | `Forbidden: cannot assign companies/branches outside your access.` + audit |
| Last-admin / last-superadmin removal | `Forbidden: cannot remove the …` + audit |
| Approving own request | `Forbidden: the requester cannot approve their own role change.` + audit |
| Soft-deleted or nonexistent `{user}` | 404 model-binding |

### Non-error behaviors

- The delete dialog keeps its row disabled while in-flight; a failed
  delete leaves the row.
- The `index` lookup payload (non-table `GET api/users`) is cached 60s —
  a brand-new user may take up to a minute to appear in that payload
  (the table itself is never cached).
- Role pill renders `__pending__` as *awaiting approval* — a real code
  never collides (sentinel isn't a valid `roles.code`).

## API endpoints used

| Endpoint | Purpose |
|---|---|
| `GET api/users` | Table mode (`page`,`per_page`,`search`,`sort`,`dir`,`export`) → paginated users with `department`,`companies`,`branches`,`roleModel`; no params → `{data:[…]}` company roster (60s cache). `users.view` |
| `GET api/users/{id}` | `show` — full user + relations; writes `viewed` audit. `users.view` |
| `GET api/users/{id}/lookup` | label resolution `{id,name,email}` — permission `null`, `assertUserInScope` inside, unaudited; `email` stripped without `users.view`/`users.manage` and 403 on permissionless session (same protections as `search`) |
| `GET api/users/search` | people picker — `search`,`limit ≤100`,`unlinked_only`,`current_employee_id`; open, tenant-scoped, `email` stripped without `users.view`/`users.manage`, 403 on permissionless session |
| `POST api/users` | create — user + pivots + employee link + audit atomic; `role_pending_approval` flag in response. `users.create` |
| `PUT api/users/{id}` | update — profile, role (direct or queued), scoped pivot merge, employee re-link, session kills, audit. `users.edit` |
| `DELETE api/users/{id}` | soft delete + session kill + audit. `users.delete` |
| `POST api/users/{id}/approve-role` | consume a queued elevated grant — approver ≠ requester, re-checked assignability, row lock. `users.edit` |
| `POST api/users/{id}/reject-role` | clear a queued grant (incl. requester withdraw), row lock. `users.edit` |
| `POST api/users/{id}/unlock` | clear `failed_login_count`/`locked_until` + `unlocked` audit; 422 when not locked. `users.edit` |
| `GET api/companies/search` | access tree — permission `null`, `accessibleCompanies()`-scoped |
| `GET api/branches/accessible?company_id=all` | access tree — permission `null`, actor's accessible companies/branches; `company` eager-loaded for the synthetic nodes |
| `api/roles/search` + `api/roles/{id}/lookup` | role select — both carry the F10 middleware (`roles.view,roles.manage,users.view,users.create,users.edit`); lookup returns `{id,name,code}`, no permissions topology |
| `api/departments/search` + `api/departments/{id}/lookup` | department select — both permission `null` (search active-only); company scope via model binding (foreign → 404) |
| `api/employees/search` + `api/employees/{id}/lookup` | employee link select (`role='employee'` only) — both permission `null`; `unlinked_only`+`current_user_id` on search |

## Related documents

- [HRM — Employees](../hrm/employees.md) — the employee side of the
  `employee_id` link and the shared `api/users/search` picker
- [HRM — Departments](../hrm/departments.md) — the department select's data
- Roles & Permissions administration — role CRUD and the permission
  matrix behind `assertRoleAssignable` *(doc pending)*
- Companies / Branches administration — the tenants this page grants
  into *(doc pending)*
- `AGENTS.md` — tenancy semantics, F-series security controls
  (F1/F2/F4/F8/F10/F11/F13/F14/F18) and U-series account rules
  (U1/U5/U6/U8/U9/U11/U13) this page implements
