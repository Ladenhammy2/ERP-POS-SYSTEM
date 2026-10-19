# CRM — Leads & Customers (Contacts)

The contact register — one table (`crm_leads_and_customers`) holds leads,
customers, suppliers and "both" records through the pipeline. Lives under
`CRM → Leads & Customers` (`ContactsPage.jsx`, `ContactController`).

## Purpose & scope

Track every prospect and relationship: capture a lead, assign it, move it
through life stages, convert it to a POS `customers`/`suppliers` record,
and keep the full follow-up/proposal history attached. All rows are
company-owned (`BelongsToCompany`) and branch-scoped; visibility is tiered
per user (below).

## Table — `crm_leads_and_customers`

| Group | Columns |
|-------|---------|
| Tenancy | `company_id`, `branch_id` (nullable = company-level) |
| Identity | `type` (`lead`/`customer`/`supplier`/`both`), `contact_status` (`active`/`inactive`/`converted`), `first_name`, `last_name`, `company_name` |
| Channels | `email`, `mobile`, `phone`, `whatsapp`, `address` fields |
| Classification | `source_id` → `crm_sources`, `life_stage_id` → `crm_life_stages` |
| Ownership | `assigned_to` → `users`, `created_by` → `users` |
| Marketing | `marketing_opt_in` (bool), `unsubscribed_at`, `unsubscribe_token` (auto-generated, unique) |
| Conversion | `converted_at`, `customer_id` → `customers`, `supplier_id` → `suppliers` |
| Retention | `anonymized_at`, `pii_hash` |
| Extras | `custom_fields` JSON, `tax_number`, `notes`-style free text |

`creating` hook generates `unsubscribe_token` automatically.
Scope `marketable()` = `marketing_opt_in = true AND unsubscribed_at IS NULL`.

Relations: `source`, `lifeStage`, `assignee`, `branch`, `customer`,
`supplier`, `followups`, `proposals`, `portalLogin` (1:1
`crm_contact_logins`).

## Visibility tiers (`ContactController::applyVisibility`)

| Grant | Sees |
|-------|------|
| `crm.view_all` (or `crm.manage` via expansion, or admin) | Every contact in scope |
| `crm.view` only | Rows where `assigned_to = me OR created_by = me` |

The same tier feeds `contacts`, the contacts pickers in follow-ups/
proposals/campaigns, and `contact-logins` index. **Note:** the dashboard
counts don't apply this tier — see C4.

## Endpoints (`crm/api/*`, middleware per-route)

| Method & path | Permission | Behavior |
|---------------|-----------|----------|
| `GET contacts` | `crm.view` | Server-table list: filters `type`, `source_id`, `life_stage_id`, `assigned_to`, `contact_status`, search (name/company/email/mobile), sort, paginate, **`?export=`** (masked) |
| `GET contacts/meta` | `crm.view` | Picker metadata: `sources`, `lifeStages`, `users` (assignable staff) |
| `GET contacts/{id}` | `crm.view` | Detail + `followups`, `proposals`, `portalLogin`, and linked-customer `sales` (Invoices section of the drawer) |
| `POST contacts` | `crm.leads.manage` | Create; `BranchGuard` on `branch_id`; optional auto-assign; **idempotent** via `client_request_id` |
| `PUT contacts/{id}` | `crm.leads.manage` | Update — also used by the dashboard Kanban stage drag (`life_stage_id`) |
| `DELETE contacts/{id}` | `crm.leads.manage` route + **`crm.contacts.delete` in-controller** | Guarded permanent delete (below) |
| `POST contacts/{id}/convert` | `crm.leads.manage` | Convert/link to `customers` (and `suppliers` for supplier types) |
| `POST contacts/{id}/assign` | `crm.leads.manage` | Reassign to a company user |

`contacts/meta`'s `users` list is the assignee picker — active company
members.

## Validation (store/update)

`type` required ∈ lead/customer/supplier/both · `first_name` required ·
`email` nullable email · `source_id`/`life_stage_id`/`assigned_to`
tenant-scoped `exists` (`company_id`-where) · `branch_id` through
`BranchGuard` (restricted users cannot place a contact in a branch they
can't access; explicit `null` needs company-level access; no `branch_id`
on create for a restricted user requires a session branch) ·
`marketing_opt_in` bool · `custom_fields` array.

## Export — PII masking

`?export=` requires **`crm.export`** (exact-match — `crm.manage` alone gets
403). Columns: name, company, type, source, stage, assignee, mobile, email,
status. Without `crm.export`-class masking exemption, `mobile`/`email` are
masked (`maskPhone`/`maskEmail`) even though the export passed — the grant
enables the file, the masker decides how much PII leaves. The export is
audited (`data_export`).

## Delete — two gates, then a history wall

1. Route: `crm.leads.manage`.
2. In-controller: `crm.contacts.delete` (exact-match — NOT implied by
   `crm.manage`). UI `canDelete` mirrors this exactly via
   `canExact('crm.contacts.delete')` — `.manage` holders don't see the
   action (fixed in C2/C3).
3. `reason` required, ≥5 chars (sent as DELETE body).
4. **History wall** — refuse when any of these exist: follow-ups,
   proposals, campaign-log references, a linked `customer_id`, a linked
   `supplier_id`. The UI tells the user which ones blocked it. In practice
   deletion is for brand-new mistaken contacts; real records are
   deactivated (`contact_status = inactive`) or anonymized by retention.
5. Delete + `AuditLog` in one `DB::transaction`.

## Convert to Customer (`LeadConversionService`)

`POST contacts/{id}/convert`, body `{customer_id?}`:

- `customer_id` given → link that existing company customer (validated:
  tenant-scoped `exists` + the contact must be visible to the actor's
  branch scope).
- Omitted → create a new `customers` row from the contact's name/phone/
  email/address inside the same transaction.
- `type supplier`/`both` → also creates/links a `suppliers` row.
- Stamps `contact_status = converted`, `converted_at`, `customer_id`
  (+ `supplier_id`), keeps `assigned_to`, **preserves all
  follow-ups/proposals/history** — conversion is non-destructive.
- Transactional write + `converted` audit row.

Converted contacts are **excluded from retention anonymization** — they
represent financial records.

## Assign

`POST contacts/{id}/assign {assigned_to}` — tenant-scoped user, audited.
Auto-assign on create (when `crm_settings.auto_assign_leads`) uses
`AutoAssignService`: `round_robin` or `least_loaded` over eligible staff —
active company/branch members holding `crm.leads.manage` or `crm.manage`
(admins qualify).

## Duplicate warning on create

`POST contacts` runs `findDuplicates` (company-wide — a duplicate in
another branch still counts) and returns a `duplicates` array alongside
`201` — a **warning, not a block**; the UI surfaces it so the user can
decide.

## Staff-side unsubscribe

`PUT contacts/{id}` accepts `unsubscribed` (bool) — setting it stamps
`unsubscribed_at` and clears `marketing_opt_in`; clearing it reverses both.
`marketing_opt_in` is a direct boolean field on create/update.

## UI (`ContactsPage.jsx`)

- **Columns:** Name (first+last, company badge), Company, Type (sortable
  badge), Source, Stage, Assigned, Mobile, Email, Status.
- **Filters:** Type, Source, Life Stage, Assigned To, Status — options
  from `contacts/meta`.
- **Row actions:** View · Edit · Convert to Customer (lead + not converted
  only) · **Portal Login** (`canExact('crm.portal.manage')` — opens the
  credential modal, see [client-portal.md](client-portal.md)) · Delete
  (`canDelete`, typed reason dialog).
- **Detail drawer** (`GET contacts/{id}`): Overview, Invoices (linked
  customer's sales), Follow-ups, Proposals, Portal Access.
- **Portal-login modal:** create (`POST contact-logins`) or update
  (`PUT`) username/password/is_active; blank password auto-generates a
  14-char secret returned **once** in `generated_password`; changing the
  password stamps `password_changed_at` → live portal sessions die.
- Create POST is **idempotent** — `useIdempotentSubmit` sends
  `client_request_id`; the server's `(company_id, client_request_id)`
  unique index returns `200 {replayed: true}` with the original row on
  double-submit instead of a twin (fixed in C5).
- `permissions={permissions}` is forwarded to `DataTable` — export icons
  render for `export.view` holders (server re-checks `crm.export`).

## Audit trail

Every mutation writes `AuditLog` (module `crm_contacts`,
`crm_conversions`) **inside** the mutation transaction — create, update,
assign, convert, delete (with reason), export.

## Findings & gaps

All open findings on this page were resolved — C2 (exact-match `canDelete`),
C3 (frontend permission semantics, incl. the gated Portal Login action and
Kanban drag), C4 (dashboard assigned-only tier), C5 (idempotent creates).
See [findings-tracker.md](findings-tracker.md) for the fix details.

## Source map

- `Modules/Crm/Http/Controllers/ContactController.php`
- `Modules/Crm/Models/CrmContact.php`
- `Modules/Crm/Services/LeadConversionService.php`,
  `AutoAssignService.php`, `BranchGuard.php`
- `Modules/Crm/Http/Controllers/ContactLoginController.php` (portal creds)
- `Modules/Crm/Resources/assets/js/pages/ContactsPage.jsx`
- Migrations: `..._create_crm_leads_and_customers_table`,
  `..._crm_security_hardening_c1_c5`, `..._crm_retention_c19`
