# CRM — Campaigns

Bulk email and SMS to CRM audiences — audience materialization, scheduled
dispatch in batches, per-contact daily caps, consent enforcement, a public
token-based unsubscribe, and per-recipient delivery logs.
`CRM → Campaigns` (`CampaignsPage.jsx`, `CampaignController`,
`CampaignDispatchService`, `crm:dispatch-campaigns`).

## Purpose & scope

Marketing outreach: pick an audience (all marketable contacts, filtered
subsets, or a manual list), compose email or SMS, launch, and let the
scheduler deliver. Consent is structural — only `marketable()` contacts are
targetable, every message carries an unsubscribe link, and opt-outs take
effect instantly.

## Tables

**`crm_campaigns`** — `company_id` (no `branch_id` — campaigns are
company-level), `name`,
`campaign_type` (`email`/`sms`), `target_type` + `target_filter` JSON,
`subject`, `body`, `status`
(`draft`/`scheduled`/`processing`/`sent`/`cancelled`), `scheduled_at`,
`created_by`. Counts surface via `logs` relations
(`total_recipients`, `sent_count`, `failed_count`, `pending_count`).

**`crm_campaign_logs`** — one row per recipient: `campaign_id`,
`contact_id`, `recipient` (address — **anonymizable** after retention),
`delivery_status` (`pending`/`sent`/`failed`/`bounced`), `sent_at`,
`error`/`response` detail. Logs are the delivery record; they survive the
campaign.

## Statuses & transitions

`draft` → `scheduled` (launch with `scheduled_at` in the future) →
`processing` → `sent`. `scheduled` → `cancel` → back to `draft`
(**pending log rows are deleted** — the audience is released). `destroy`
accepts only `draft`. `update` only on `draft|scheduled`. `launch` only on
`draft|scheduled` → flips to `processing`; the scheduler does the rest.
A `sent` campaign is an immutable delivery record.

## Endpoints (`crm/api/campaigns*`)

| Method & path | Permission | Behavior |
|---------------|-----------|----------|
| `GET campaigns` | `crm.view` | List + recipient/sent/failed/pending counts; filters `status`, `campaign_type`; sort/paginate; `?export=` |
| `GET campaigns/{id}` | `crm.view` | Detail + delivery log rows |
| `POST campaigns` | `crm.campaigns.manage` | Create; `{launch: true}` launches immediately |
| `PUT campaigns/{id}` | `crm.campaigns.manage` | Edit (draft/scheduled only) |
| `DELETE campaigns/{id}` | `crm.campaigns.manage` | Draft only |
| `POST campaigns/{id}/launch` | `crm.campaigns.manage` | → `processing`, materialize recipients |
| `POST campaigns/{id}/cancel` | `crm.campaigns.manage` | scheduled → draft, pending logs deleted |
| `GET campaigns/{id}/analytics` | `crm.view` | Per-status delivery counts |

## Dispatch (`crm:dispatch-campaigns` — every 5 min)

`CampaignDispatchService`:

1. Picks campaigns in `scheduled` (due) or `processing`.
2. **Materializes the audience** into `crm_campaign_logs` — dedupe-guarded,
   so re-runs never double-enqueue a recipient.
3. **Audience** = `marketable()` contacts matching the target filter —
   `marketing_opt_in = true AND unsubscribed_at IS NULL`, company+branch
   scoped.
4. Sends in **batches of 50** per tick — a large campaign drains over
   several ticks, never blocks the scheduler.
5. **Per-contact daily cap: 3 campaign messages/day across all
   campaigns** — a contact in three audiences doesn't get spammed.
6. **Email** — Laravel `Mail` with the body + `List-Unsubscribe` header
   where supported.
7. **SMS** — generic HTTP gateway from `sms_gateway_config` (URL,
   headers, params); credentials are decrypted at send-time only.
8. Every message body gets an **unsubscribe link** appended —
   `route('crm.unsubscribe', $contact->unsubscribe_token)`.
9. Failures mark the log row `failed` with the error — the campaign
   completes with partials visible in analytics.

## Public unsubscribe (`/crm/unsubscribe/{token}`)

`UnsubscribeController` + `crm::unsubscribe` Blade — **no auth**, token is
the bearer credential:

- `GET` renders a confirmation page only — email scanners/prefetchers must
  never trigger the opt-out (prefetch-safe design).
- `POST` performs it: `unsubscribed_at = now()`, `marketing_opt_in = false`.
- Token lookup is `withoutGlobalScopes` (the contact isn't in any session
  company) but length-validated (20–64 chars) before query.
- Rate-limited per IP: `GET` 30/min (`unsubscribe-view.` bucket — the page
  reveals whether a token exists, so unbounded hits would be an enumeration
  oracle), `POST` 10/min (`unsubscribe.` bucket).
- Idempotent — an already-unsubscribed token just confirms again.
- Effect is immediate: `marketable()` excludes them from the very next
  materialization.

`marketing_opt_in` is set on the contact form / import — contacts opt in
upstream; campaigns only ever reach `marketable()` rows.

## UI (`CampaignsPage.jsx`)

- **Columns:** Name · Type (email/sms badge, sortable) · Audience ·
  Recipients · Sent (green) · Failed (red) · Pending (amber) · Status
  (sortable badge) · Scheduled (`formatDateTime`).
- **Filters:** Status, Type.
- **Row actions:** Analytics (per-status counts) · Delivery Log
  (per-recipient rows) · Launch (draft/scheduled) · Cancel Schedule
  (scheduled) · Edit (draft/scheduled) · Delete (draft only).
- Form: name, type, audience filter (target_type + filter fields), subject
  (email), body, scheduled_at (`DateChooser`).
- `permissions` forwarded to `DataTable`.

## Audit & compliance

- Campaign mutations audit (`crm_campaigns`) inside the mutation
  transaction.
- `unsubscribed_at` is itself the opt-out record — timestamped, on the
  contact.
- Campaign logs retain **delivery evidence** even after a contact's PII is
  anonymized — `recipient` becomes `[anonymized]` but status/timestamps
  stay (see [security-and-retention.md](security-and-retention.md)).

Create is **idempotent** — `client_request_id` on `crm_campaigns` returns
`200 {replayed: true}` on a replayed POST and never re-enqueues the
audience (the `existing` check precedes the launch/`enqueue` side
effects; fixed in C5).

## Findings & gaps

| ID | Severity | Finding |
|----|----------|---------|
| C7 | info | Dispatch needs a running **scheduler** (`schedule:run` cron or `queue:work`-equivalent worker tick). Without it, launches sit in `processing` forever — no worker = no delivery, by design. The daily-cap counts sent log rows in the last 24 h across the whole company — branch users can't exceed the shared cap for the same contact, which is the intent. |

C3 (permission literals) and C5 (non-idempotent create) are resolved — see
[findings-tracker.md](findings-tracker.md).

## Source map

- `Modules/Crm/Http/Controllers/CampaignController.php`,
  `UnsubscribeController.php`
- `Modules/Crm/Models/CrmCampaign.php`, `CrmCampaignLog.php`
- `Modules/Crm/Services/CampaignDispatchService.php`
- `Modules/Crm/Console/` (`crm:dispatch-campaigns`)
- `Modules/Crm/Resources/views/unsubscribe.blade.php`
- `Modules/Crm/Resources/assets/js/pages/CampaignsPage.jsx`
- Migrations: `..._create_crm_campaigns_table`,
  `..._create_crm_campaign_logs_table`,
  `..._crm_security_hardening_c1_c5`, `..._crm_retention_c19`
