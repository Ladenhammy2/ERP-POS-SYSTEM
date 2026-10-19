# Job Sheets

> The repair ticket — intake → diagnosis → parts allocation → status
> tracking → billing hand-off. A job sheet records the customer, device
> (with optional encrypted credentials), intake condition, checklist
> results, assigned technician, expected delivery, estimate and warranty.
> Billing is a separate act that converts it to a core `Sale`.

**Status:** draft
**Navigation:** Sidebar → Repairs (`repair.center`) → **Job Sheets** tab —
nav needs `repair.job_sheets.view` + module `Repair` enabled; the tab
itself shows for `repair.job_sheets.view` or `repair.job_sheets.manage`
(`RepairTabbedPage`).

**Frontend:**
- `Modules/Repair/Resources/assets/js/pages/JobSheetsPage.jsx` — list +
  status modal + detail modal (deposits, reveal, archive)
- `Modules/Repair/Resources/assets/js/pages/JobSheetFormPage.jsx` —
  create/edit form (a `jobView` sub-view inside the Jobs tab, not a
  route)
- `Modules/Repair/Resources/views/intake-receipt.blade.php` — DomPDF
  intake receipt

**Backend:** `Modules/Repair/Http/Controllers/JobSheetController.php` ·
`Services/JobSheetService.php` · `Services/RepairStock.php` ·
`Services/RepairAudit.php` · `Services/RepairNotifier.php` ·
`Support/RepairSerial.php` · `Models/RepJobSheet.php`

**Endpoints** (`repair/api/*`, `web`+`auth`+`repair.permission`):
`GET job-sheets` (`view`|`manage`) · `POST job-sheets` (`manage`) ·
`GET job-sheets/{j}` (`view`|`manage`) · `PUT job-sheets/{j}` (`manage`)
· `DELETE job-sheets/{j}` (`repair.archive_jobs`) ·
`POST job-sheets/{j}/status` (`repair.job_sheets.status`) ·
`POST job-sheets/{j}/reveal-credentials` (`repair.reveal_credentials`,
throttle 10/60min) · `GET job-sheets/{j}/print` (`view`|`manage`) ·
`GET|POST job-sheets/{j}/deposits` · `POST deposits/{d}/refund`
— deposits detailed below and in [invoices.md](invoices.md).

**Permissions** (14 seeded `repair.*` codes — `RepairSeeder`):
`repair.job_sheets.view` · `repair.job_sheets.manage` ·
`repair.job_sheets.status` · `repair.reveal_credentials` ·
`repair.archive_jobs` · `repair.refund_deposits` · `repair.export` ·
`repair.release_unpaid` · `repair.manage` · `repair.invoices.view` ·
`repair.invoices.manage` · `repair.void_invoices` ·
`repair.brands.manage` · `repair.settings.manage`.
Exact-match (never implied by `.manage`): `reveal_credentials`,
`refund_deposits`, `void_invoices`, `release_unpaid` —
`config/security.php:39-42`.

**Scope:** tenant-owned — `rep_job_sheets.company_id` +
`branch_scopeIncludesSharedRows() = false`: **branch-restricted users
see only their assigned branches' jobs** (no company-level NULL
sharing). `branch_id` comes from `session('current_branch_id')` at
intake.

---

## Purpose &amp; Scope

One job sheet = one device in for repair. It is the **system of record
for the workshop**: identity, condition evidence, technician,
consumable reservations, deposits, the status timeline, and the link to
billing. Everything financial (invoice, payments, stock deduction,
journals, credit check) lives in the core sale it spawns — the job
sheet never holds money itself.

**Out of scope:** invoice lifecycle details ([invoices.md](invoices.md)),
status/catalog/blocklist administration
([settings.md](settings.md), [catalog.md](catalog.md)), and module
install mechanics ([module-lifecycle.md](module-lifecycle.md)).

---

## Data Model

`rep_job_sheets` — soft-deleted, `unique(company_id, job_sheet_no)`:

| Column | Type | Notes |
|---|---|---|
| `job_sheet_no` | string(50) | `{prefix}-{YYYY}-{seq:04}` — atomic via `RepSetting::allocateJobSheetNo` (row-locked `job_sheet_next_no` increment) |
| `customer_id` | FK → customers, `cascadeOnDelete` | required |
| `device_id` | FK → rep_devices, `nullOnDelete` | reusable per-(company,customer,serial) device row — repeat repairs reuse it |
| `brand_id` / `model_id` | FKs → rep_brands / rep_device_models, `nullOnDelete` | denormalized snapshot — the job still reads right if catalog rows change |
| `serial_imei` | string(50) | cleartext; normalized (upper, strip `\s-_`) for checks |
| `serial_imei_hash` | char(64) | SHA-256 of normalized serial — keeps flag/duplicate checks working **after** retention erases the cleartext |
| `device_password` | text, `encrypted` cast, `hidden` | ciphertext at rest; API exposes `has_password` only; **purged to NULL when the job reaches a terminal status** |
| `condition_notes`, `issue_description`, `technician_notes` | text | intake evidence vs. internal notes |
| `checklist_id` + `checklist_results` | FK + JSON `[{label,checked,note}]` | intake inspection |
| `technician_id` | FK → users, `nullOnDelete` | `TenantRule::companyUser` validated |
| `status_id` | FK → rep_statuses, `nullOnDelete` | never written directly on update — transitions go through `JobSheetService::changeStatus` guards |
| `expected_delivery_at` | datetime | shown on receipt + `{expected_delivery}` notify tag |
| `estimated_charge` | decimal(16,4) | pre-fills the billing Labor line and the deposit suggestion |
| `warranty_days` / `warranty_until` | smallint / date | days default from `rep_settings.default_warranty_days`; `warranty_until` is stamped once at device release and never recomputed |
| `anonymized_at` | timestamp | retention marker — `repair:anonymize-jobs` |
| `sale_id` | FK → sales, `nullOnDelete`, **unique** | one invoice per job; void clears it so the job can re-bill |
| `created_by` | FK → users, `nullOnDelete` | intake clerk |

Relations: `rep_job_parts` (cascade) — `estimated`/`allocated`/`used`/`cancelled`;
`rep_job_status_logs` (cascade) — every transition + intake warnings +
archival reasons; `rep_devices`; `rep_deposits` (cascade — deposit rows
die with the job, but a job holding deposits can't be archived).

---

## The Page

### List (`JobSheetsPage`)

`useServerTable('repair/api/job-sheets')` + `DataTable`. Server-joined
columns (all sortable, `applySort`): **Job Sheet** (`job_sheet_no`),
**Customer**, **Device** (`brand + model` concat), **Serial / IMEI**
(cleartext — already company+branch scoped), **Technician**,
**Status** (color chip), **Expected**, **Invoice** (`sale.invoice_no`).

Search covers job no, serial, customer name, technician name, brand,
model, invoice no. Filters: `status_id`, `technician_id`, `brand_id`,
`BRANCH_FILTER` (server `BranchScope::assertCanAccess` on the param).
Server extras not surfaced by the UI: `from`/`to` date range and
`active_only` (non-terminal only).

Row actions:

| Action | Gate | Effect |
|---|---|---|
| View | always | detail modal — full job incl. parts, deposits, status log |
| Print Intake Receipt | `view`\|`manage` | `window.open(.../print)` → DomPDF download; **every print is audited** (`intake_receipt_printed`) — the receipt carries name/phone/IMEI |
| Edit | `job_sheets.manage` | form sub-view; invoiced/closed jobs are server-locked except `technician_notes` |
| Update Status | `job_sheets.status` or `manage` | status modal — terminal targets hidden from status-only holders; release-without-pay surfaces the amber warning |
| Convert to Invoice | `invoices.manage`, `!sale_id` | switches to the Billing sub-view ([invoices.md](invoices.md)) |
| Archive | `repair.archive_jobs` (exact-match), `!sale_id && !is_terminal` | reason-required soft-delete |

Header: **New Job Sheet** (`manage`). Export icons render for
`export.view` + `repair.export` holders (manage-implied for the
latter) — the export masks IMEI/serial unless `repair.manage` and
writes a `job_sheets_exported` audit row.

### Form (`JobSheetFormPage`)

Sections: **Customer &amp; Device** (customer `AsyncSelect` on
`lookup/customers` + inline New Customer modal → `lookup/customers`
POST; brand → dependent model dropdown filtered `is_active`; serial;
device password — blank-on-edit keeps the stored one; expected
delivery; physical condition) · **Intake Checklist** (template picker
seeds `checklist_results` rows; per-item checkbox + note) ·
**Issue &amp; Assignment** (issue, technician notes, technician picker —
`lookup/technicians`, status, estimated charge, warranty days —
pre-filled from `default_warranty_days` on create) · **Parts
Allocation** (`lookup/products` picker with live `available_qty`;
qty + unit price per line; no stock moves until invoicing — `allocated`
lines only *reserve*).

### Detail modal

Read-only everything plus the money/security surfaces: device password
reveal (reason ≥5 chars → audited; auto-hides after 30 s;
`Cache-Control: no-store`), warranty state (`warranty_active` green/
expired), checklist results, parts table with per-line status, full
status history (`from → to · who · when · note`), invoice link, and the
**Deposits** block — held balance, per-deposit applied/refunded
breakdown, Take Deposit (`invoices.manage`, only while open &
un-invoiced) and Refund (`refund_deposits` **exact-match**, bounded
by remaining balance) — both idempotent submits.

---

## Workflows

### Intake (`POST job-sheets`)

`JobSheetService::create` in one transaction:

1. Status = given `status_id` or the company `is_default` status —
   **a new job can't start terminal** (422).
2. `assertSerialAllowed` — normalized serial vs `rep_imei_flags` → 422
   *"flagged and cannot be accepted: {reason}"* (cross-branch blocklist).
3. Reusable `rep_devices` row `firstOrCreate`d on
   (company, customer, serial).
4. Job sheet number allocated under the settings row lock.
5. `allocated` parts call `RepairStock::reserve` — guarded atomic
   `reserved_quantity` increment on `master_product_stock` at the
   **job's branch**; insufficient free stock throws `ValidationException`
   → whole intake rolls back. `estimated` parts reserve nothing.
6. Duplicate-serial check → non-blocking `imei_warning` in the response
   (toasted) + a status-log line when another *open* job holds the same
   hash.
7. `RepJobStatusLog` "Job sheet created" + `job_created` audit
   (password recorded only as `has_password` bool) +
   `RepairNotifier::statusChanged` when the status flags
   `notify_customer`.

### Status transitions (`POST {j}/status` or `status_id` inside `PUT`)

`changeStatus` locks the job `FOR UPDATE` (concurrent transitions
serialize), then enforces in order:

- Same-status → no-op.
- Current status terminal → reopen only with `repair.manage` (403
  otherwise) — delivered/cancelled jobs stay closed.
- Target terminal → requires `repair.job_sheets.manage` (403 for
  status-only technicians) **and zero held deposit balance**
  (422 `deposit_held` — can't close with customer money still held).
- Target `releases_device` → needs a fully paid invoice
  (`balance_due ≤ 0.0001`). Otherwise 422 `payment_required` — **unless**
  the actor holds exact-match `repair.release_unpaid`, in which case a
  note ≥5 chars is mandatory and a `released_unpaid` audit row records
  invoice no + balance + note.
- Side effects on terminal: `device_password` purged to NULL
  (`device_credentials_purged` audit), all remaining `allocated`
  reservations released.
- On `releases_device`: `warranty_until = today + warranty_days`
  stamped once (`warranty_started` audit).
- `rep_job_status_logs` row (from → to, actor, note) + post-commit
  `RepairNotifier` when the new status has `notify_customer`.

### Edit (`PUT {j}`)

Row-locked diff write: when the job is invoiced or terminal, **only
`technician_notes`** may change (422 `job_locked` listing blocked
fields); parts replacement likewise 422s once locked. A `serial_imei`
change re-runs the flag check and rewrites the hash. Blank
`device_password` = keep stored. Parts edits are a replace-set of the
`estimated`/`allocated` lines — old `allocated` reservations are
released before the lines are deleted and new ones re-reserved;
`used` parts are untouchable. Every dirty field + part diff lands in a
`job_updated` audit — **password fields are redacted to `[set]`/
`[changed]`** in the audit payload.

### Archive (`DELETE {j}` — `repair.archive_jobs`)

Soft-delete with a mandatory reason (≥5 chars). Refused while:
invoiced (`sale_id` set), terminal-statused, holding any deposit rows,
or having `used` parts. On archive: all `allocated` reservations
released, status log + full-attributes `job_archived` audit
(`device_password` excluded) — one transaction.

### Credential reveal (`POST {j}/reveal-credentials`)

Dedicated exact-match permission + throttle 10/hr. Only the **assigned
technician** (or `repair.manage`) may reveal — 403 otherwise. Requires
a reason (≥5 chars). **Audit-first**: the `reveal_device_credentials`
row is written before the response — no audit, no secret. Response is
`no-store`; the UI auto-hides after 30 s. 404 when no credential stored.

### Intake receipt (`GET {j}/print`)

DomPDF over `repair::intake-receipt` — job number, customer, device,
condition/terms (`rep_settings.terms_and_conditions`), and a barcode:
`code128` → inline CODE128-B SVG; `thermal` paper → 80mm page;
`none` → no barcode. Audited on every call.

---

## Validation &amp; errors

| Field | Rule |
|---|---|
| `customer_id` | required (sometimes on update), `TenantRule::exists('customers')` |
| `brand_id`/`model_id`/`checklist_id`/`status_id` | `TenantRule::exists` on their `rep_*` tables |
| `technician_id` | `TenantRule::companyUser` (company membership, not branch) |
| `serial_imei` | string ≤50; flag check at intake/edit |
| `device_password` | string ≤100, nullable; blank-on-edit preserved |
| `expected_delivery_at` | date, 2020–2100 |
| `estimated_charge` | numeric 0–99,999,999.9999 |
| `warranty_days` | int 0–3650; absent keeps company default, `0` = none |
| `parts[]` | ≤200 lines; `product_id` TenantRule; qty 0.01–999,999.9999; status only `estimated`\|`allocated` — **`used` is set by billing alone** |
| `checklist_results[]` | ≤200; `label` ≤255, `checked` bool, `note` ≤255 |
| `reason` (archive/refund/reveal) | required, min:5 |

Business 422s: flagged serial, born-closed, invoiced/closed field lock,
terminal transition without `manage`, held-deposit close, unpaid
release, insufficient reserve stock, archive guards (invoice/deposits/
used parts/terminal).

---

## Authorization walls

`repair.permission` is ANY-of per route — `isAdmin()` bypasses,
`*.manage` implies in-namespace codes except the four exact-match ones.
The service layer adds its own: reopen = `repair.manage`; terminal =
`job_sheets.manage`; unpaid release = `release_unpaid` + note; reveal =
`reveal_credentials` + assigned technician; archive = `archive_jobs`.
Index/show/print are the only `view`-level surfaces.

## Side effects &amp; audit

Audit actions (module `repair`, all transaction-scoped by
`RepairAudit`): `job_created`, `job_updated`, `job_archived`,
`reveal_device_credentials`, `device_credentials_purged`,
`warranty_started`, `released_unpaid`, `intake_receipt_printed`,
`part_stock_reserved`/`released`, `job_sheets_exported`,
`deposit_received`/`deposit_refunded`, `retention_anonymized`, plus
`settings_updated`/catalog/`imei_*` actions from their own pages.
Notifications: `RepairNotifier::statusChanged` post-commit on
notify-flagged statuses (email/sms/whatsapp/in-app, sanitization in
[invoices.md](invoices.md#notifications) / settings doc).

## Cross-page effects

- **POS/sales**: parts reserve real `master_product_stock` — allocated
  units are unsellable at POS until released or billed; billing creates
  a normal sale ([invoices.md](invoices.md)).
- **Customers**: intake's inline New Customer creates a real company
  customer (`CUST-######` sequence) usable everywhere.
- **Audit Trail** (`module=repair`) lists every event above.
- **Retention**: `repair:anonymize-jobs` nightly wipes serial +
  password on old closed jobs — detail modal renders "Anonymized".

## Findings &amp; gaps

| # | Severity | Finding |
|---|---|---|
| RP1–RP2 | — | **Resolved.** `permissions` is forwarded into every module `DataTable` (RP1 — export icons now render for `export.view` holders; the `repair.export` + masked-IMEI + `job_sheets_exported` server path was already wired). All frontend checks run through `Resources/assets/js/permissions.js` — `canImplied` mirrors `User::hasPermission`'s `repair.manage` implication, `canExact` is used for the exact-match codes (`reveal_credentials`, `refund_deposits`, `void_invoices`, `release_unpaid`, `archive_jobs`) so `.manage` no longer over-renders controls that would 403/422; nav + tabs are any-of arrays so `repair.manage`-only holders reach the module (RP2 + M2). `isRepairManager` still gates the *masking* of IMEI/serials — a display affordance only, matching the exporter |
| RP3–RP4 | — | **Resolved.** `POST job-sheets` is now `Idempotent`-guarded like every other module write — `rep_job_sheets` carries `client_request_id` (`unique(company_id)`); the form sends one via `useIdempotentSubmit`, a replayed/double POST returns `200 {replayed:true}` with the original row, and a duplicate-key race replays the winner through `Idempotent::run`. Create + `job_created` audit now sit inside ONE `DB::transaction` (a failed audit rolls the ticket back — the RP4 `job_created` edge), gated on `wasRecentlyCreated` so replays never double-log. The `PUT` path was already transaction-scoped (`job_updated` inside the lock). `settings_updated`, `checklist_deleted`, `imei_flagged`, `imei_unflagged` are likewise wrapped — every module audit is now transaction-scoped |
| RP5 | info | Quirks: `barcode_type:'qr'` produces a CODE128 SVG in the PDF (the "client-side QR" path in the controller comment isn't the served flow); `active_only` + `from`/`to` index params have no UI; `cancelled` part status is unreachable; `rep_devices.notes` is never written; `lookup/*` + `statuses` responses are 60 s-cached so fresh customers/statuses lag pickers; `lookup/products` (a GET) creates `master_product_stock` rows via `getOrCreateForProduct`; detail-modal deposits load on open — no live refresh |
