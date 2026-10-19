# Sehacore — System Documentation

User-facing documentation for the application, organized **module by module,
page by page**. Each module has a `README.md` (overview, data model, business
rules, permissions, page index) and one file per screen.

**Combined guide:** [`complete-system-guide.md`](complete-system-guide.md) /
[`complete-system-guide.pdf`](complete-system-guide.pdf) — all modules in one
document (POS → HRM → CRM → Repairs → Notification Center → Accounting →
Administration). Rebuild with `python scripts/build-complete-guide.py` then
`python scripts/docs-to-pdf.py docs/complete-system-guide.md docs/complete-system-guide.pdf`.
Findings trackers stay out of the guide — they are internal working documents.

## Conventions

- **Status tag** at the top of each page doc: `draft` until someone has
  walked through the live page against the text, then `verified`.
- **Permission codes** are written exactly as the backend checks them
  (`sales.print`, `sales.manage`). `{ns}.manage` covers `{ns}.*` children.
- **Scope note** on every listing: all transactional data is company- and
  branch-scoped; branch-restricted users see only their assigned locations.
- Money renders in the company's default currency at the configured
  precision; dates follow the company's date format and timezone.
- Screenshots live in `docs/<module>/img/` (add as pages are verified).

## Modules

| Module | Folder | Status |
|---|---|---|
| POS / Inventory | [`pos/`](pos/README.md) | in progress |
| HRM | `hrm/` | pending |
| Employee Portal | `portal/` | pending |
| Accounting | `accounting/` | pending |
| CRM | `crm/` | pending |
| Repairs | `repair/` | pending |
| Assets | `assets/` | pending |
| Backups | `backup/` | pending |
| Notifications | `notifications/` | pending |
| System Monitor | [`system-monitor/`](system-monitor/README.md) | verified |
| Administration | [`admin/`](admin/README.md) | in progress |
| Operations | `ops/` | see DEPLOYMENT.md / AGENTS.md |

## Cross-cutting chapters (write once, link everywhere)

- Tenancy: `company_user` = membership, `branch_user` = restrictive
  locations; company switching is admin-only.
- Permissions are fail-closed; maker-checker on elevated role grants.
- Credit policy on completed sales; `sales.credit_override` bypass.
- Batch/expiry policy: expired stock never sells; FEFO pickers.
- Documents: A4 invoice vs thermal receipt (receipt_settings mode), the
  animated thermal-printer preview.
