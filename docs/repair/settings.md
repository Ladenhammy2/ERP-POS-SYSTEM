# Repair Settings

> The module's per-company configuration — the status workflow
> (incl. which statuses close a job, release the device, or notify the
> customer), intake checklists, customer-notification templates,
> numbering/print/billing defaults, and the company **IMEI/serial
> blocklist**. All stored on the `rep_settings` per-company singleton +
> `rep_statuses` / `rep_checklists` / `rep_imei_flags` tables.

**Status:** draft
**Navigation:** Sidebar → Repairs (`repair.center`) → **Settings** tab —
`repair.settings.manage` (or `job_sheets.manage` via `visibleTabs`
manage-implication).

**Frontend:** `Modules/Repair/Resources/assets/js/pages/
RepairSettingsPage.jsx` — five sub-tabs: **Statuses**, **Checklists**,
**Notifications**, **Documents &amp; Billing**, **IMEI Blocklist**.

**Backend:** `Http/Controllers/RepairSettingController.php` ·
`Http/Controllers/ImeiFlagController.php` · `Models/RepSetting.php` ·
`RepStatus` · `RepChecklist` · `RepImeiFlag` ·
`Console/Commands/AnonymizeClosedJobs.php`

**Endpoints** (`repair/api/*`):
`GET|PUT settings` (`repair.settings.manage`) ·
`GET statuses`/`GET checklists` (also readable by
`job_sheets.view`/`manage` — they feed intake pickers) ·
`POST|PUT|DELETE statuses/{s}` · `POST|PUT|DELETE checklists/{c}`
(`settings.manage`) · `GET imei-flags` (`settings.manage` **or**
`job_sheets.manage` — masked for non-managers) · `POST|DELETE
imei-flags/{f}` (`settings.manage`).

**Scope:** tenant-owned; `RepSetting::forCompany()` `firstOrCreate`s the
singleton row with defaults on first access (any company touch creates
it lazily — seeding isn't required for the row to exist).

---

## Data Model

`rep_settings` (one row per company, `unique(company_id)`):

| Field | Default | Meaning |
|---|---|---|
| `job_sheet_prefix`, `job_sheet_next_no` | `REP`, 1 | `{prefix}-{YYYY}-{seq:04}` — allocated under row lock |
| `terms_and_conditions` | null | printed on the intake receipt PDF |
| `barcode_type` | `qr` | `qr`\|`code128`\|`none` — intake-receipt scancode |
| `paper_size` | `A4` | `A4`\|`A5`\|`thermal` (80 mm) |
| `labor_product_id`, `diagnostic_product_id` | seeded | service products (`type=service`, `track_stock=0`, active — enforced by validation) the Billing page's labor/diagnostic lines post against |
| `post_invoice_status_id` | null | status a job auto-moves to after invoicing (skipped if it would release an unpaid device) |
| `notify_subject` / `notify_*_body` / `notify_*_enabled` | in-app on | customer status-notification templates + channel toggles |
| `deposit_suggest_percent` | 0 | pre-fills the deposit form (% of estimate) — a hint, never enforced |
| `default_warranty_days` | 0 | intake default; `0` = no warranty |
| `data_retention_days` | 0 | `0` = keep closed-job PII forever; `>0` = `repair:anonymize-jobs` erases serial + device password after N days |

`rep_statuses` (`unique(company_id,name)`): `name`, `color` (chip),
`sort_order`, `is_default` (exactly one — newest wins CAS),
`is_terminal` (closes the job), `releases_device` (hands it back —
implies terminal, normalized server-side), `notify_customer`.

`rep_checklists`: `name`, `brand_id` (nullable — per-brand templates),
`items` JSON `[{label,required?}]`, `is_active`.

`rep_imei_flags` (`unique(company_id,serial_imei)`): normalized serial +
required `reason` + `created_by` — the intake blocklist.

---

## The Page

### Statuses sub-tab

List of the seeded workflow (Pending → Diagnosing → In Progress →
Waiting for Parts → Ready for Pickup → Delivered\*/Completed/Cancelled)
with color dot + flag badges (`intake default` / `terminal` /
`hands device back · paid only` / `notifies customer`). Add/Edit modal:
name, color, `is_default`, `is_terminal`, `releases_device`,
`notify_customer`. Delete confirm.

**Server rules that matter:**
- `releases_device` forces `is_terminal` (`normalizeStatus`).
- **In-use freeze:** a status referenced by any job sheet can't have
  `is_terminal`/`releases_device` flipped (422 — retroactive
  reopen/release semantics) — name/color/default/notify still editable.
- Can't delete an in-use status or the current `is_default`.
- `is_default` is single-winner — setting it clears siblings in the
  same transaction.

### Checklists sub-tab

Name + optional brand scope + one-`{label}`-per-line items editor
(items may carry `required`). In-use checklists can't be deleted (422 —
deactivate instead). Feeds the intake form's checklist picker;
picking a template seeds `checklist_results` rows on the job.

### Notifications sub-tab

Subject + per-channel bodies (Email HTML / SMS / WhatsApp) + four
channel toggles (in-app defaults on). Merge tags: `{job_sheet_no}
{contact_name} {status_name} {device_name} {serial_imei}
{expected_delivery} {technician_name} {business_name}`.
Delivery is delegated to the **Notifications module** dispatcher —
absent → the whole feature silently no-ops (status changes still
succeed). Sanitization: email bodies HTML-escape tag values; plain
channels strip control chars; the rendered subject is single-lined
(header-split safe); `{serial_imei}` is masked to the last 4 chars in
outbound text. Fires only on statuses with `notify_customer`.

### Documents &amp; Billing sub-tab

Job-sheet prefix, receipt barcode (qr/code128/none), paper size
(A4/A5/thermal-80mm), terms &amp; conditions; plus labor + diagnostic
service-product pickers (validated to active non-stock service items),
post-invoice status, suggested deposit %, default warranty days, and
**data-retention days** (the `repair:anonymize-jobs` knob — 0 keeps PII
forever; jobs under warranty or unpaid are never anonymized).

### IMEI Blocklist sub-tab

Serial + reason (both required, serial ≥4 chars) → normalized
(uppercase, `\s-_` stripped) `firstOrCreate` (re-flagging returns 200
"already flagged" without a second audit). List shows serials **masked
to last 4** for non-`repair.manage` viewers, unmasked for managers;
creator + timestamp shown; delete removes the flag (audited
`imei_unflagged`). Intake (`assertSerialAllowed`) refuses a flagged
serial with the reason in the 422 — company-wide, every branch.

---

## Validation &amp; errors

Settings PUT: `job_sheet_prefix` `[A-Za-z0-9-]` ≤10 (receipt-safe),
barcode/paper enums, service-product rule (`TenantRule::exists` +
`type=service` + `is_active` + `track_stock=0` — a stockable product
here would silently deduct stock on billing), `post_invoice_status_id`
TenantRule, percent/days bounds. Status: name ≤100, color
`#hex|css-name` ≤20, sort_order ≤10000, four booleans. Checklist: name
≤255, items 1–200 (`label` ≤255). Flag: serial 4–50, reason 5–500.

## Side effects &amp; audit

`settings_updated`, `status_created`/`status_updated`/`status_deleted`,
`checklist_*`, `imei_flagged`/`imei_unflagged` — status CRUD and
checklist create/update wrap write+audit in `DB::transaction`.
Retention runs outside HTTP: `repair:anonymize-jobs` writes one
`retention_anonymized` audit per company per sweep.

## Cross-page effects

Statuses drive the jobs list chips, the transition guards, warranty
stamping and notification dispatch; settings drive intake defaults
(warranty, deposit suggestion), billing product mapping,
post-invoice auto-status, receipt layout and the nightly anonymizer;
flags veto intake across all branches.

## Findings &amp; gaps

| # | Severity | Finding |
|---|---|---|
| RP4 | — | (shared) **Resolved** — `PUT settings`, `DELETE checklist`, `POST`/`DELETE imei-flags` (and the `job_created` path) now write audit + mutation inside one `DB::transaction` — fail-closed per #22 |
| RP8 | info | Quirks: `GET statuses`/`checklists`/`brands` are 60 s-cached — edits lag pickers by up to a minute; `imei-flags` GET is also reachable by `job_sheets.manage` (masked) though the UI only surfaces it here; in-app "customer" notification actually targets `user_ids=[technician]` (the technician is told the status changed); status `sort_order` is append-only (+10 over max) on create — reordering needs edits; `color` accepts any `[a-zA-Z-]` CSS word, not just hex |
