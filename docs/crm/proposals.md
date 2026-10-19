# CRM — Proposals & Templates

Reusable proposal templates and the proposals sent to contacts — merge-tag
rendering, private attachments, send-by-email with a generated PDF, an
optional link to a POS proforma (quotation), and a full status workflow.
`CRM → Proposals` (`ProposalsPage.jsx`, `ProposalController`,
`ProposalTemplateController`, `ProposalMergeService`, `SendProposalEmail`).

## Purpose & scope

Draft a quote/pitch from a template, merge in contact + company + linked
proforma details, attach files, render a branded PDF, email it, then track
acceptance. Templates are company-level stationery; proposals are
contact-linked documents.

## Tables

**`crm_proposal_templates`** — `company_id`, `subject`, `body`, `attachments`
(JSON of private-disk paths), `created_by`. Deleting is unguarded (proposals
keep a copied subject/body — they don't break when a template goes).

**`crm_proposals`** — `company_id`, `branch_id`, `contact_id` →
`crm_leads_and_customers`, `template_id` → `crm_proposal_templates`,
`proforma_id` → `proformas`, `subject`, `body`, `attachments` JSON,
`status` (`draft`/`sent`/`accepted`/`declined`/`revised`), `sent_at`,
`created_by`.

## Statuses

`draft` → `sent` → `accepted` / `declined` / `revised`. UI only offers
Send/Edit on `draft|revised`, Mark Accepted/Declined on `sent`, and delete
on anything **except** `sent` — sent proposals are delivery records and
can't be deleted server-side either.

## Endpoints (`crm/api/*`)

| Method & path | Permission | Behavior |
|---------------|-----------|----------|
| `GET proposals` | `crm.view` | List + contact/template; filters `status`, `contact_id`; sort/paginate; `?export=` |
| `GET proposals/{id}` | `crm.view` | Detail for the view modal |
| `POST proposals` | `crm.proposals.manage` | Create draft (template/proforma/attachments optional) |
| `PUT proposals/{id}` | `crm.proposals.manage` | Edit draft/revised |
| `PUT proposals/{id}/status` | `crm.proposals.manage` | `{status}` accepted/declined/revised |
| `DELETE proposals/{id}` | `crm.proposals.manage` | Refuses `sent` |
| `GET proposals/{id}/pdf` | `crm.view` | DomPDF via `crm::proposal` view |
| `POST proposals/{id}/send` | `crm.proposals.manage` | Queue email + stamp `sent` |
| `POST proposals/send` | `crm.proposals.manage` | Create-and-send in one shot |
| `GET proposal-templates` | `crm.view` | List + `proposals_count` |
| `POST/PUT/DELETE proposal-templates[/{id}]` | `crm.proposals.manage` | Template CRUD |
| `POST proposal-templates/render` | `crm.proposals.manage` | Preview a template merged against a contact |
| `POST proposal-templates/upload` | `crm.proposals.manage` | Attachment upload → private disk |
| `GET proposal-attachments/download?path=` | `crm.view` | Scoped download (below) |

Assigned-only tier applies to proposal lists without `crm.view_all`.

## Merge tags (`ProposalMergeService`)

`{contact_*}`, `{company_*}`, `{business_*}`, `{date}`, `{assignee_*}`,
`{proposal_*}`, `{quote_*}`/`{proposal_items}` — the last renders the linked
proforma's items as an HTML table. Contact/company values are **escaped**;
`proposal-templates/render` previews the same merge server-side (builds an
unsaved stub so `{proposal_*}` resolves against the template itself).

## Attachments — private by construction

`ProposalAttachment` support class + `uploadAttachment`/`downloadAttachment`:

- Upload lands on the **private `local` disk** under
  `crm/proposal-attachments/` — nothing here is web-served (a public-disk
  file executes whatever lands in it).
- Accepted extensions: pdf, office docs, txt/csv, images, zip — `max:10 MB`.
- `attachments.*` values must match the canonical path regex (one filename
  segment under the prefix — `/storage/` legacy prefix tolerated and
  normalized). Anything else fails validation: request-supplied paths can
  never reference arbitrary local files.
- Download requires the path to be referenced by a proposal or template
  **of the session company** — a valid path from another tenant is 404.
- `disk()` falls back to `public` for legacy rows written before the
  private-disk migration.

## Send flow

`POST proposals/{id}/send {recipient_email?, extra_attachments?,
recipient_confirmed?}` or `proposals/send` (create+send):

1. Recipient defaults to the contact's email; **a different recipient
   requires `recipient_confirmed: true`** — deliberate guard against
   fat-fingered PII/quote exfiltration.
2. **Rate-limited** — `RateLimiter` caps proposal sends at **10 per hour
   per user** (`crm-proposal-send:{userId}`, 3600 s decay) — bulk-send
   abuse fails closed.
3. `SendProposalEmail` queued (`ShouldQueue`): renders `crm::proposal` to
   PDF via DomPDF, attaches it as `proposal-{id}.pdf`, plus template +
   proposal + extra attachments (each resolved through
   `ProposalAttachment::disk` — prefix-only, private-first). From-address
   reads `email_gateway_config.from_address/from_name`.
4. Stamps `status = sent`, `sent_at` — inside a transaction with the
   `proposal_sent` audit row.
5. **Side effects:** can bump the contact's `life_stage_id` (e.g. "Proposal
   Sent" stage) and creates a **completed follow-up** on the contact — the
   send doubles as pipeline bookkeeping.
6. Requires a working `MAIL_*`/queue config; on the `sync` driver it sends
   inside the request.

`GET proposals/{id}/pdf` renders the same `crm::proposal` view — the
on-screen PDF matches the emailed attachment byte-for-byte modulo
render-time.

## UI (`ProposalsPage.jsx`)

Two sub-tabs: **Proposals** and **Templates**.

- Proposals columns: Subject · Contact · Template · Status (sortable
  badge) · Sent (`formatDate`) · Created (sortable).
- Actions: View · PDF (`crm/api/proposals/{id}/pdf`, new tab) · Send
  (draft/revised) · Mark Accepted / Declined (sent) · Edit (draft/revised)
  · Delete (non-sent).
- Compose modal: template pick → `proposal-templates/render` previews the
  merged subject/body into the fields; contact async-select; optional
  proforma; body editor; attachments via `proposal-templates/upload`.
- Send modal: recipient email (non-contact recipient asks for the
  confirmation checkbox → `recipient_confirmed`), extra attachments.
- Templates sub-tab: subject, body preview (stripped), attachments chips;
  edit/delete (delete is unguarded — proposals snapshot their content).
- `permissions` forwarded to both `DataTable`s; `?export=` on the list.

Create and create-and-send are **idempotent** — `client_request_id` on
`crm_proposals` makes a replayed `POST proposals` or `proposals/send`
return `200 {replayed: true}` with the original proposal. The send path
short-circuits *before* `finalizeSend`, so a retry can never dispatch a
second email (fixed in C5).

## Findings & gaps

| ID | Severity | Finding |
|----|----------|---------|
| C6 | info | `ProposalTemplateController` is the **only module controller that writes no `AuditLog` rows** — template CRUD is unaudited (proposals themselves audit). Templates are reusable stationery, so the risk is an untraceable content change to a template that later proposals silently inherit. |

C3 (permission literals) and C5 (non-idempotent creates + double-send) are
resolved — see [findings-tracker.md](findings-tracker.md).

## Source map

- `Modules/Crm/Http/Controllers/ProposalController.php`,
  `ProposalTemplateController.php`
- `Modules/Crm/Models/CrmProposal.php`, `CrmProposalTemplate.php`
- `Modules/Crm/Services/ProposalMergeService.php`
- `Modules/Crm/Jobs/SendProposalEmail.php`
- `Modules/Crm/Support/ProposalAttachment.php`
- `Modules/Crm/Resources/views/proposal.blade.php`
- `Modules/Crm/Resources/assets/js/pages/ProposalsPage.jsx`
- Migrations: `..._create_crm_proposals_table`,
  `..._create_crm_proposal_templates_table`,
  `..._add_attachments_to_crm_proposals_table`
