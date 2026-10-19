# CRM — Follow-ups

Scheduled activities against contacts — calls, meetings, emails, demos —
plus automatic overdue detection, recurrence, and a nightly generator that
turns past-due invoices into invoice follow-ups.
`CRM → Follow-ups` (`FollowupsPage.jsx`, `FollowupController`,
`FollowupService`).

## Purpose & scope

Every touch-point on a lead or customer is a follow-up row: who, what, when,
status. Invoice follow-ups additionally link a real `sales` row (the POS
invoice being chased). Company-owned (`BelongsToCompany`), branch-scoped,
same visibility tier as contacts.

## Table — `crm_followups`

| Group | Columns |
|-------|---------|
| Tenancy | `company_id`, `branch_id` |
| Links | `contact_id` → `crm_leads_and_customers`, `sale_id` → `sales` (invoice follow-ups), `category_id` → `crm_followup_categories` |
| Content | `title`, `description` |
| Schedule | `start_datetime`, `end_datetime` |
| State | `status` (`scheduled`/`completed`/`cancelled`/`overdue`), `type` (`lead_followup`/`customer_followup`/`invoice_followup`) |
| Recurrence | `recurrence` (`none`/`day`/`week`/`month`), `recurrence_until` |
| Ownership | `assigned_to` → `users`, `created_by` → `users` |

## Statuses

`scheduled` → `completed` | `cancelled` | auto → `overdue`. The overdue
transition is **derived**: `FollowupService::markOverdue` flips any
`scheduled` row whose `end_datetime`/`start_datetime` has elapsed — run on
reads and by the dispatch cycle, so the list never needs a manual sweep.

## Endpoints (`crm/api/followups*`)

| Method & path | Permission | Behavior |
|---------------|-----------|----------|
| `GET followups` | `crm.view` | Filters: `contact_id`, `assigned_to`, `status`, `type`, `category_id`, `branch_id`, date range; sort/paginate; `?export=` |
| `POST followups` | `crm.followups.manage` | Create + immediate recurrence materialization |
| `PUT followups/{id}` | `crm.followups.manage` | Edit |
| `PUT followups/{id}/status` | `crm.followups.manage` | `{status}` → completed/cancelled |
| `DELETE followups/{id}` | `crm.followups.manage` | Delete |

Assigned-only visibility applies without `crm.view_all` (same tier as
contacts). Related `contact_id` and `sale_id` are validated through
tenant/branch-scoped `exists` — you can't attach a follow-up to a contact
or sale outside your scope. `BranchGuard` on `branch_id` writes.

## `FollowupService::create`

- Transactional create + audit.
- `end_datetime` defaults to **start + 30 min**.
- **Recurrence materializes immediately** — `recurrence` day/week/month +
  `recurrence_until` inserts all occurrences up-front, capped at **52**
  rows (a sane ceiling; a "daily forever" series never explodes the table).
  Recurring children are ordinary rows — each can complete/cancel
  independently.
- `markOverdue` runs after writes so elapsed rows flip immediately.

## Invoice follow-ups (`crm:generate-overdue-followups`, daily 08:00)

`OverdueInvoiceFollowupService` scans the tenant's past-due unpaid or
partially-paid `sales`:

- Only when the sale's `customer_id` is linked to a CRM contact
  (`crm_leads_and_customers.customer_id`) — anonymous-cash sales never
  generate noise.
- Creates `type=invoice_followup`, `sale_id` = the invoice, assigned to
  the sale's salesperson (falls back to its `created_by`).
- **Deduplicated** — an existing open follow-up for the same sale blocks a
  new row; re-runs are safe.
- Requires a sales integration (`sales` table) — POS is a hard dependency
  for this feature, gracefully absent-only-if-POS-data-is.

## UI (`FollowupsPage.jsx`)

- **Columns:** Title · Contact · Type (sortable) · Category (color dot
  from `color_code`) · Start (sortable, `formatDateTime` — company
  timezone) · End · Invoice (`sale.invoice_no`) · Assigned · Status
  (sortable badge).
- **Filters:** Status, Type (lead/customer/invoice), Category, Assigned
  To — options from `contacts/meta`.
- **Row actions:** Mark Completed / Cancel (shown on `scheduled` +
  `overdue`) · Edit · Delete.
- Form: contact async-select, category, title, description, start/end
  (`DateChooser`), type, assignee, recurrence + until.
- `permissions` forwarded to `DataTable`; export gated by `export.view` →
  server `?export` path.

## Side effects & dependencies

- `contacts/meta` feeds the contact + assignee pickers.
- `sale_id` links surface the invoice number — sales data is POS-owned.
- Overdue marking is lazy+sweep: rows read stale until either a write
  triggers `markOverdue` or the daily command/queue context runs — in
  practice the list endpoint marks elapsed rows on the way out.
- Deleting a contact with follow-ups is blocked by the contact history
  wall — follow-ups anchor contacts in the system.
- All mutations audit (`crm_followups`) inside the mutation transaction.

Create is **idempotent** — `client_request_id` rides the first
materialized row only (the service unsets it on recurrences, since the
key belongs to the request, not each occurrence); a replayed POST returns
`200 {replayed: true}` with the original follow-up and never re-materializes
a second batch (fixed in C5).

## Findings & gaps

All open findings on this page were resolved — C3 (permission literals →
`canImplied`) and C5 (idempotent create). See
[findings-tracker.md](findings-tracker.md).

## Source map

- `Modules/Crm/Http/Controllers/FollowupController.php`
- `Modules/Crm/Models/CrmFollowup.php`
- `Modules/Crm/Services/FollowupService.php`,
  `OverdueInvoiceFollowupService.php`
- `Modules/Crm/Resources/assets/js/pages/FollowupsPage.jsx`
- `Modules/Crm/Http/Controllers/FollowupCategoryController.php`
- Migrations: `..._create_crm_followups_table`,
  `..._create_crm_followup_categories_table`
