# CRM — Findings Tracker

Central register of every finding across the module docs. Source pages are
linked; `C#` ids are the module-local numbering.

**Status: 0 open · 3 info · 5 resolved.**

## Resolved

| ID | Severity | Was | Fix | Verified by |
|----|----------|-----|-----|-------------|
| C1 | medium | `RequireCrmPermission` checked only `hasPermission` — a package-excluded tenant with stale `crm.*` grants could call `crm/api/*` directly. | The middleware now resolves the `superadmin.gating` binding and calls `filterEnabled(Modules::enabledNames(), company_id)` before any permission logic — 403 *"The CRM module is not enabled for this company."* for excluded tenants, admins included (gate precedes `isAdmin`). Same shape as Repair M1. | `test_package_excluded_tenant_cannot_call_crm_api`, `test_package_included_tenant_keeps_access` |
| C2 | low | `ContactsPage` `canDelete` OR'd `crm.manage` — exact-match `crm.contacts.delete` 403s for `.manage`-only holders. | `canDelete = canExact('crm.contacts.delete')` via the new module-local `permissions.js`. | Build + code review (exact-match list mirrored in `EXACT_MATCH`) |
| C3 | medium | Literal `includes` everywhere: nav hid the module from `crm.manage`-only holders; `CrmTabbedPage` showed them zero tabs; `canManage` literals under-rendered; the Portal Login action and Kanban drag were ungated (403s for viewers). | New `Modules/Crm/.../permissions.js` — `canImplied` mirrors `User::hasPermission`'s `crm.manage` chain (minus the three exact-match codes); `canExact` for `crm.export`/`crm.portal.manage`/`crm.contacts.delete`. Applied to tab filter, nav (any-of `['crm.view','crm.manage']`), all `canManage`/`canPortal` checks, and the dashboard stage-drag (`permissions` prop now threaded, `disabled` + title when `!crm.leads.manage`). Same shape as Repair M2+RP2. | Build + code review |
| C4 | low | Dashboard totals/pipeline were raw company counts — assigned-only `crm.view` users saw company-wide aggregates. | `DashboardController` now applies the same visibility tier (`assigned_to`/`created_by` on contacts+follow-ups; `created_by`/contact-assignment on proposals) when the user lacks `crm.view_all`. | `test_dashboard_respects_assigned_only_tier` |
| C5 | low | No idempotent writes — create POSTs double-created on double-click/retry. | Migration adds `client_request_id` + `unique(company_id, client_request_id)` to `crm_leads_and_customers`, `crm_followups`, `crm_proposals`, `crm_campaigns`; all four `store`s plus `createAndSend` run `Idempotent::existing`/`Idempotent::run` with `wasRecentlyCreated`-gated audits and `replayed:true` 200s; `FollowupService` unsets the key on materialized recurrences (it's a request key, not a row key); all four forms use `useIdempotentSubmit`. `crm_contact_logins` deliberately needs none — its unique `contact_id` already makes a second login a 422. | `test_contact_create_is_idempotent`, `test_recurring_followup_create_is_idempotent` |

## Informational (documented behavior, not defects)

| ID | Finding | Where |
|----|---------|-------|
| C6 | `ProposalTemplateController` is the module's **only unaudited mutation surface** — template CRUD writes no `AuditLog` rows (proposals themselves audit; every other module controller audits). | [proposals.md](proposals.md) · [security-and-retention.md](security-and-retention.md) |
| C7 | Operational dependencies: campaign delivery requires a running **scheduler** (no queue worker needed, but no tick = campaigns sit in `processing`); portal logins share the staff `web` session namespace keyed by `crm_contact_id` (correct by design; `password_changed_at` stamp is the safety net); `UnsubscribeController` token lookup is `withoutGlobalScopes` by necessity (no session company on a public hit) — bounded by the 20–64-char token shape. | [campaigns.md](campaigns.md) · [client-portal.md](client-portal.md) |
| C8 | `crm.settings.manage` is consolidated — one code covers settings, encrypted gateways (secrets-adjacent) AND the three metadata lists; there's no narrower `crm.metadata.manage`. Plug-out is safe by construction (`existsSync` Vite guard, `module:` nav tag, provider-only routes/schedules, idempotent seeders, data-preserving removal). | [settings.md](settings.md) · [module-lifecycle.md](module-lifecycle.md) |

## Verification status

- **CRM suite: 71/71 passing** (313 assertions) — `CrmModuleTest` +
  `CrmBoundaryTest`, including the five new C1/C4/C5 regression tests.
- Frontend rebuilt via `npm run deploy:build` — `permissions.js` wired
  through all tabs, nav, row actions, and the Kanban drag.
- `php -l` clean on every touched PHP file; migration applied.
