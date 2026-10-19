# Administration Module

System administration — user accounts, roles & permissions, companies,
branches, currencies, taxes and the security/audit configuration behind
every other module.

## Pages

| Page | Doc | Status |
|---|---|---|
| Users | [users.md](users.md) | draft |
| Roles | [roles.md](roles.md) | draft |
| Permissions | [permissions.md](permissions.md) | draft |
| Currency | [currency.md](currency.md) | draft |
| Companies | [companies.md](companies.md) | draft |
| Branches | [branches.md](branches.md) | draft |
| Settings | [settings.md](settings.md) | draft |
| Audit Trail | [audit-trail.md](audit-trail.md) | draft |

**Working document:** [findings-tracker.md](findings-tracker.md) / [findings-tracker.pdf](findings-tracker.pdf) — every module page's `Findings & gaps` section collected in one file for fix tracking. Not part of the combined user guide.

## Module rules (apply to every Admin page)

- **Tenancy is membership, not a column:** `users` has no `company_id` —
  `company_user` marks tenant membership and `branch_user` the
  permitted locations (restrictive whenever any exist for that
  company). Every admin action checks the target shares an accessible
  company with the actor.
- **Permissions are fail-closed:** `CheckPermission` resolves every
  `api/*` route to a code; `{ns}.manage` implies `{ns}.*` except
  exact-match-sensitive codes (`config('security.exact_match_permissions')`).
  `admin` is a hierarchy tier, not a permission set.
- **The platform owner sits above tenants (F18):**
  `security.platform_permissions` (`backup.*`, `companies.create/delete`,
  `permissions.manage`) are superadmin-only — the `isAdmin()` bypass
  skips them, `permissionCodes()` filters them, and `permissions.assign`
  refuses to grant them. Roles likewise tier: `company_id NULL` =
  platform-owned (system `admin`/`employee` + shared templates),
  company-owned roles stay inside their tenant (`visibleTo` /
  `isWritableBy`).
- **Maker-checker (F13):** granting an elevated role (`admin`, any
  `*.manage`-bearing role, platform-reserved or exact-match codes) by a
  non-superadmin queues `pending_role` — a *different* authorized user
  approves or rejects it.
- **Audits are transaction-scoped:** every mutation writes its
  `audit_logs` row inside the same `DB::transaction`; blocked attempts
  write a `denied` audit with the reason.
- **Session lifecycle follows the data:** password resets and
  deactivations kill the target's sessions immediately
  (`SessionKiller` + `EnforceUserScope`); soft deletes keep audit
  integrity.
- **Global catalogs are referenced by string, not FK:** `currencies.code`
  is the real key consumers store (`companies.default_currency_code`,
  `*.currency_code` on payroll rows) — rename/delete propagates nothing,
  so mutation needs in-use guards, and the `*.manage` codes over shared
  catalogs belong on the platform-reserved list.
- **Deletes differ by what the FK does:** `companies.delete` cascades
  through *every* `company_id` except the detached audit tables —
  superadmin-only, session-company 422, typed-confirm UI,
  transaction-scoped (CO1). `branches.delete` `nullOnDelete`s every
  `branch_id` except `stock_transfers`/`branch_user` (cascade) —
  attended delete with company-level gate, reference counts and
  typed-confirm (BR1). `audit_logs`/`document_audit_logs` are
  `nullOnDelete` on both axes — trails survive their tenant/location.
