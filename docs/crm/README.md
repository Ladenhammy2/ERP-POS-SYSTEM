# CRM Module — Documentation

CRM is a **plug-and-play module** (`Modules/Crm`) covering the pre-sale and
relationship side of the business: lead capture, pipeline stages, follow-ups,
proposals/quotes, email+SMS campaigns, a session-authenticated client portal,
marketing consent/opt-out, and PII retention — all behind the module's own
`crm.*` permission namespace and `crm/api/*` route prefix.

**Module:** `Modules/Crm` · **Alias:** `crm` · **Version:** 1.0.0 ·
**Provider:** `Modules\Crm\Providers\CrmServiceProvider` ·
**Nav:** `CRM` key `crm` (`module:'Crm'`-tagged, `permission:'crm.view'`)

## Documents

Read in this order — the combined `crm-user-guide.pdf` is built in the same
sequence:

| # | Document | Covers |
|---|----------|--------|
| 1 | [module-lifecycle.md](module-lifecycle.md) | Manifest, provider, routes, middleware, seeding, scheduled commands, **plug-in / plug-out** process, package gating, build-time discovery |
| 2 | [contacts.md](contacts.md) | Leads & Customers — CRUD, pipeline stage, conversion to POS customer/supplier, assignee, visibility tiers, masked export, guarded delete, detail drawer |
| 3 | [followups.md](followups.md) | Follow-ups — CRUD, recurrence, overdue sweep, invoice-follow-up generator, statuses |
| 4 | [proposals.md](proposals.md) | Proposal templates + proposals — merge tags, private attachments, send-by-email, PDF, statuses |
| 5 | [campaigns.md](campaigns.md) | Email/SMS campaigns — audiences, launch/cancel, scheduled dispatch, delivery logs, unsubscribe/opt-out |
| 6 | [client-portal.md](client-portal.md) | Client portal — contact logins, lockout, session rules, invoices/ledger/follow-ups/profile, credential admin |
| 7 | [dashboard-reports.md](dashboard-reports.md) | CRM dashboard (Kanban + stats) and the three reports |
| 8 | [settings.md](settings.md) | CRM settings — defaults, auto-assign, gateways (encrypted), retention, sources / life stages / categories |
| 9 | [security-and-retention.md](security-and-retention.md) | Whole-module security surface — PII masking, consent, encrypted credentials, portal lockout, anonymization, audit coverage |
| 10 | [findings-tracker.md](findings-tracker.md) | Central tracker for every finding across the pages |

## Permission model

Seeded by `CrmSeeder` (`Modules/Crm/Database/Seeders/CrmSeeder.php`); role
grants live in the role editor alongside core codes.

| Code | Meaning |
|------|---------|
| `crm.view` | Module access — dashboard, all list/detail reads |
| `crm.view_all` | See **all** contacts/follow-ups/proposals; without it `crm.view` is restricted to assigned-to or created-by rows |
| `crm.leads.manage` | Create/edit/assign/convert contacts |
| `crm.followups.manage` | Create/edit/complete/cancel/delete follow-ups |
| `crm.proposals.manage` | Templates + create/edit/send/status/delete proposals |
| `crm.campaigns.manage` | Create/edit/launch/cancel/delete campaigns |
| `crm.reports.view` | The three CRM reports |
| `crm.settings.manage` | Settings + sources/stages/categories metadata |
| `crm.export` | **Exact-match** — contact/proposal/follow-up exports (PII leaves the system); unmasked only via this grant |
| `crm.portal.manage` | **Exact-match** — create/reset/disable client portal logins |
| `crm.contacts.delete` | **Exact-match** — permanent contact delete (reason + no-history guard) |
| `crm.manage` | Implies every `crm.*` **except** the three exact-match codes above (`config/security.php` `exact_match_permissions`) |
| `export.view` | Shared — shows the export icons in `DataTable`; the server then re-checks `crm.export` |

Route gates use `crm.permission:` middleware (any-of codes, admins pass).
Every write path additionally runs `BranchGuard` (branch authorization on
writes) and audits inside the same transaction.

## Plug-in / plug-out in one paragraph

Enable `Modules/Crm` in `modules_statuses.json` (or drop the folder in) and
run migrations + seed — `CrmServiceProvider` self-registers its routes,
migrations, views, middleware aliases, commands and three schedules, the
seeder inserts the `crm.*` permissions + default metadata, `module.js` mounts
the `crm` page at build time, and the `module:'Crm'`-tagged nav item appears.
Disable the flag or remove the folder and all of it — routes, tabs, nav,
schedules, the portal — disappears **without touching module data**; reinstall
resumes exactly where it left off. Full walkthrough:
[module-lifecycle.md](module-lifecycle.md).

## Cross-module dependencies

- **POS** — `customers`/`suppliers` (conversion, portal invoices/ledger),
  `sales` (invoice follow-ups, portal invoices, contact detail "Invoices"),
  `proformas` (proposal quote linkage + `{proposal_items}` merge tag)
- **Core users/branches/companies** — tenancy, assignees, `company_user` /
  `branch_user` scoping
- **Mail** (`Mail::html`, `SendProposalEmail` job) — proposal + campaign email
- **Queue** — `SendProposalEmail` (proposals); campaign delivery is
  scheduler-driven, not queued
- **AuditLog** (`HRMbot\AuditLog`) — every staff mutation + portal auth events
- **`superadmin.gating` / `SubscriptionGate`** — per-tenant package enablement

## Findings

See [findings-tracker.md](findings-tracker.md) — **0 open** ·
3 informational (C6–C8) · **5 resolved** (C1–C5, all test-covered).
