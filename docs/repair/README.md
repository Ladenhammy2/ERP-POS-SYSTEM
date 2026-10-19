# Repair &amp; Service Module

A plug-and-play module (`Modules/Repair`) — device-repair workshop
management: job-sheet intake, technician assignment, status workflow
with customer notifications, brands/models catalog, inspection
checklists, optional deposits, and billing through the **core sales
engine** (no parallel invoice stack — a repair invoice IS a `Sale`).

## Pages

| Page | Doc | Status |
|---|---|---|
| Module lifecycle (plug-in / plug-out) | [module-lifecycle.md](module-lifecycle.md) | draft |
| Job Sheets | [job-sheets.md](job-sheets.md) | draft |
| Invoices &amp; Billing | [invoices.md](invoices.md) | draft |
| Brands &amp; Models | [catalog.md](catalog.md) | draft |
| Repair Settings (statuses, checklists, notifications, documents, IMEI blocklist) | [settings.md](settings.md) | draft |

**Working document:** [findings-tracker.md](findings-tracker.md) /
[findings-tracker.pdf](findings-tracker.pdf) — every page's
`Findings &amp; gaps` collected in one file for fix tracking. Not part of
the combined user guide.

## Module rules (apply to every Repair page)

- **Self-contained routing:** all endpoints live under `repair/api/*`
  (deliberately outside `api/*` — the global `CheckPermission` ROUTE_MAP
  fail-closes `api/*` paths it doesn't know, so module routes would be
  unreachable). Every route carries its own
  `repair.permission:<code>` middleware (`RequireRepairPermission` —
  ANY-of codes, `hasPermission` semantics: admins bypass, `*.manage`
  implies in-namespace codes except `exact_match_permissions`).
- **Isolation:** every `rep_*` model uses `BelongsToCompany`
  (company scope from `session('current_company_id')`). `RepJobSheet`
  opts out of shared-NULL rows — branch-owned transactional data,
  like sales. Tenant validation via `TenantRule` everywhere.
- **Billing is the core engine:** invoicing creates a real `Sale` +
  `SaleItem`s + `SalePayment`s + `POS_SALE` stock movements +
  `AccountingPoster` journals + `new_sale` notification — same write
  path as POS checkout. The one-way link is `rep_job_sheets.sale_id`;
  `sales` is never schema-touched by the module.
- **Money-side idempotency:** invoice creation, payment collection,
  deposits and refunds are all `Idempotent`-guarded
  (`client_request_id` → replay returns the same record).
- **Audit is fail-closed:** `RepairAudit::log` writes inside the
  caller's transaction — a failed audit rolls back the change; a
  rolled-back change leaves no audit. Credential reveals write the
  audit row *before* returning the secret.
- **Secrets &amp; PII:** `device_password` is `encrypted`-cast at rest,
  never serialized (`has_password` boolean only); serials carry a
  SHA-256 `serial_imei_hash` so flag/duplicate checks survive
  retention anonymization; exports mask IMEIs to the last 4 chars
  unless the exporter holds `repair.manage`.
- **Optional integrations no-op cleanly:** the Notifications module is
  called through a guarded container binding — absent module → status
  changes still succeed, notification silently skipped.
