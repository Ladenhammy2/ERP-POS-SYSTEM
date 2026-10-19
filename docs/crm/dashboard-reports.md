# CRM — Dashboard & Reports

The module's landing tab (pipeline Kanban + KPIs) and the three report
feeds behind `CRM → Reports`.
(`CrmDashboardPage.jsx`, `CrmReportsPage.jsx`, `DashboardController`,
`ReportController`).

## `GET crm/api/dashboard` — `crm.view`

```json
{
  "pipeline":  [ { "id", "name", "display_order", "leads" } ],
  "totals": {
    "leads", "customers", "converted_this_month",
    "followups_today", "followups_overdue", "proposals_open"
  }
}
```

- `pipeline` — every `crm_life_stages` row in `display_order` with its
  `type='lead'` contact count — the Kanban columns.
- `leads` / `customers` — `type='lead'` vs `type IN ('customer','both')`.
- `converted_this_month` — `contact_status='converted' AND converted_at >= month start`.
- `followups_today` — `scheduled|overdue` with `start_datetime <= today`.
- `followups_overdue` — open overdue items.
- `proposals_open` — `draft|sent|revised`.

All company+branch scoped through the model's `BelongsToCompany` scopes —
**and** the assigned-only visibility tier: without `crm.view_all` every
count is filtered to `assigned_to`/`created_by` (contacts + follow-ups)
and `created_by`/contact-assignment (proposals), matching what the list
endpoints return (fixed in C4).

### Kanban behavior (`CrmDashboardPage`)

Columns render per life stage; the per-card stage `<select>` fires
`PUT crm/api/contacts/{id} {life_stage_id}` — a real contact update
(needs `crm.leads.manage`; audited as a contact edit). The component
takes `permissions` and disables the select for viewers
(`canImplied('crm.leads.manage')`, tooltip explains why) — the affordance
isn't offered when the server would 403 (fixed in C3). Cards open the
contact detail (`onOpenContact` → Contacts tab).

## `GET crm/api/reports/*` — `crm.reports.view`

All three use `DB::table` (model scopes bypassed) and re-apply tenancy via
`BranchScope::constrain($join, '…branch_id', $request, includeSharedRows: true)`
inside the JOIN — branch-restricted users get branch-filtered aggregates,
`?branch_id=` is validated, and company-level rows stay visible.

### `reports/followup-matrix` — staff performance

`?start_date&end_date` (defaults: month-start → today). One row per staff
member — `users` left-joined to their `crm_followups` as `assigned_to`:

`total_followups`, `completed_count`, `overdue_count`, `scheduled_count`,
`cancelled_count` — ordered by total desc. Users = `role='admin'` OR
`company_user` membership (platform admins included, matching the
assignee-eligible population).

### `reports/conversion-by-source` — source ROI

`crm_sources` left-joined to `crm_leads_and_customers`: `total_contacts`,
`converted_count` (`type IN ('customer','both')`), `conversion_rate`
(percent, 2dp). Ordered by volume — shows which channels actually convert.

### `reports/pipeline` — stage velocity

`crm_life_stages` left-joined to `type='lead'` contacts: `total_deals` per
stage in `display_order` — the pipeline snapshot over time (static counts,
not a funnel-flow).

## UI (`CrmReportsPage.jsx`)

Three `DataTable`s (Follow-up Matrix with `DateRangePicker`, Conversion by
Source, Pipeline), each `exportable` with `permissions` forwarded —
exports ride `?export=` + `export.view` like the lists. All date/number
rendering uses the shared formatters.

## Findings & gaps

C3 (ungated Kanban drag) and C4 (company-wide counts leaking to the
assigned-only tier) are resolved — counts and stage moves now respect the
same tier as the list endpoints. `reports/followup-matrix` still returns
every rep's row to any `crm.reports.view` holder — deliberate for a
team-performance matrix. See
[findings-tracker.md](findings-tracker.md).

## Source map

- `Modules/Crm/Http/Controllers/DashboardController.php`,
  `ReportController.php`
- `Modules/Crm/Resources/assets/js/pages/CrmDashboardPage.jsx`,
  `CrmReportsPage.jsx`
- `App\Support\BranchScope::constrain` — shared branch filter for
  `DB::table` queries
