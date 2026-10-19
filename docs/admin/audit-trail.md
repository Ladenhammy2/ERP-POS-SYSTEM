# Audit Trail

> The compliance ledger — a read-only, filterable view over `audit_logs`,
> the tamper-evident event stream every module writes into. Rows chain
> together cryptographically (each row's hash covers the previous row's
> hash), so deleting or editing history breaks the chain and `php artisan
> audit:verify-chain` reports the first broken row. Covers every module's
> mutations plus auth events (login/logout/denied/locked), exports
> (`data_export`), and superadmin impersonation tagging.

**Status:** draft
**Navigation:** Sidebar → Account → Audit Trail (`adminNavigation.js:154`, `permission: 'reports.audit_trail'`)
**Frontend:**
- `resources/js/modules/hrmbot/reports/pages/AuditTrailPage.jsx` — server-driven table + filters + View Details modal

**Backend:** `app/Http/Controllers/HRMbot/AuditLogController.php` (`index` only — no other verbs) · `app/Models/HRMbot/AuditLog.php` (the hash chain + impersonation stamping) · `pay_audit_auth_event()` (`routes/web.php:418`, auth-event writer) · `app/Console/Commands/VerifyAuditChainCommand.php` (`audit:verify-chain`)
**Related but separate:** `api/document-audit-logs` → `DocumentAuditLogController` — a **different table** (`document_audit_logs`) for the employee-document lifecycle (upload/version/approve/reject/download); permission `document.audit`; **no frontend consumer** — `DocumentViewPage` renders the embedded `doc.audit_logs` instead (AT-quirk).

**Endpoints** (`routes/web.php:779-782`):
`GET api/audit-logs` · `GET api/document-audit-logs`

**Permissions** (`CheckPermission` map):
- Sidebar item: `reports.audit_trail`
- `GET api/audit-logs` → `reports.audit_trail` (view + export share it; export also needs `export.view` client-side for the icons — server `maybeExport` writes its own `data_export` audit)
- `GET api/document-audit-logs` → `document.audit`

**Scope:** `AuditLog` uses `BelongsToCompany` — rows resolve to
`session('current_company_id')`, and branch-restricted viewers get the
narrowed branch set **but still see NULL-branch rows**
(`branchScopeIncludesSharedRows() = true` — deliberately: NULL branch =
company-level events like logins, console jobs, company writes; hiding
them would silently drop whole event classes). No delete/update path
exists for a reason: the ledger is append-only by surface and
tamper-evident by hash chain. Rows of a deleted tenant survive —
`company_id` is `nullable + nullOnDelete` (migration
`2026_10_13_220000`), so a wiped tenant's trail detaches to company-level
NULL rows instead of dying with it (visible only where the scope allows
NULLs: unrestricted viewers — and chain integrity is unaffected since
the payload hash covers `company_id` changing).

---

## Purpose & Scope

**Purpose.** Answer *"who did what, when, from where"* — for disputes,
compliance review, and incident investigation. Read-only: the page never
mutates anything; the only write it can trigger is its own `exported`
audit row.

**Out of scope:** the document-lifecycle log (`document_audit_logs` —
employee document upload/verify/version trail, behind `document.audit`,
no UI), and the audit *writers* — every module's own doc covers what it
logs; this page only reads.

---

## Data Model

`audit_logs` — tenant-scoped (`BelongsToCompany`):

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | chain order — hashes sequence by `id` |
| `prev_hash`, `row_hash` | char(64), nullable | **F15a tamper-evident chain** — `row_hash = sha256(prev_hash \|\| canonicalPayload)`; NULLs = pre-chain "legacy" rows; global chain across all companies |
| `company_id` | FK → companies, `nullOnDelete`, nullable | session company at write time; deleted tenant → NULL (trail detaches) |
| `branch_id` | FK → branches, `nullOnDelete`, nullable | actor's session branch; NULL = company-level event (still shown to restricted viewers) |
| `user_id` | FK → users | actor; NULL renders as **System** (console/queue writes) |
| `impersonated_by` | FK → users, nullable | auto-stamped on `creating` from `Session::get('impersonator_id')` — every action inside an impersonated session tags the real platform user; shown as *"via impersonation: {name}"* |
| `module` | string | free-text writer tag — `employee`, `sales`, `settings`, `auth`, `data_export`… |
| `action` | string | free-text — `created`/`updated`/`deleted`/`viewed`/`approved`/`rejected`/`downloaded`/`submitted`/`login`/`logout`/`login_denied`/`account_locked`/`exported`/`unlocked`/`switched`… |
| `subject_type`, `subject_id`, `subject_name` | string/int/string | the affected record; `subject_name` is **denormalized** so the row stays readable after the subject is deleted |
| `description` | text | human sentence — *"Updated company settings \"X\""*, *"Switched to branch …"* |
| `old_values`, `new_values` | JSON | attribute snapshots (secrets redacted at the writer — e.g. `redactGatewaySecrets`) |
| `ip_address`, `user_agent` | string | request metadata |
| `created_at`, `updated_at` | timestamps | pinned inside `creating` so the hash covers them |

**The chain.** `AuditLog::creating` → `stampChainHash()`: locks the
current tail row `FOR UPDATE`, reads its `row_hash` (genesis = 64 zeros),
computes `sha256(prev_hash + '|' + canonical payload)` over all 14
content fields (dates normalized, JSON key-sorted — MySQL reorders JSON
keys, so canonicalization makes insert-time and verify-time encodings
identical). `save()` wraps every write in `DB::transaction` so the
tail-lock survives until commit (nested callers get a savepoint, not a
nested commit — compatible with the #22 audit-inside-transaction
convention). `php artisan audit:verify-chain` walks `id`-order, skips
legacy rows, and reports `checked`/`legacy`/`ok`/`first_bad_id`.

`document_audit_logs` — the sibling table (`company_id`/`branch_id`
`nullOnDelete`-nullable too): `employee_document_id`,
`document_version_id`, `user_id`, `action`, `old_status`/`new_status`,
`reason`, `ip_address`. Written by `DocumentController`/
`EmployeeDocumentController` on upload/version/status flows. No hash
chain, no read UI.

---

## The Page

`AuditTrailPage` mounts `useServerTable('api/audit-logs', {defaultSort:
'created_at'})` — `defaultDir` defaults to `'desc'`, so **newest first**
— plus a `DateRangePicker` in the table's `actions` slot feeding
`baseParams.from`/`to`. Server-side everything: pagination, search,
filters, sort.

Columns: **User** (name + email; *"via impersonation: {name}"* amber line
when `impersonated_by` set; empty → *System*) · **Module** (coloured pill;
`moduleColors` palette maps 25 tags, unmatched → grey) · **Action**
(coloured pill; `actionColors` maps 10 verbs, unmatched → `viewed` grey) ·
**Subject** (`subject_name` + `subject_type`) · **Description** (fallback
= action) · row menu → **View Details** modal (User/Module/Action/Subject/
IP/Date-time/Description + Old Values & New Values rendered as pretty JSON).

| Control | Params | Server behaviour |
|---|---|---|
| Search | `?search=` | LIKE across `module`/`action`/`subject_type`/`subject_name`/`description`/`ip_address` + `user.name`/`user.email` |
| Module filter | `?module=` | exact match — **hardcoded 26-option enum** in the page; a writer introducing a new module tag still returns rows but can't be filtered to until the enum is updated (AT-quirk) |
| Action filter | `?action=` | exact match — hardcoded 10-option enum, same caveat |
| Date range | `?from=`/`?to=` | `whereDate(created_at >= / <=)` — `DateRangePicker` emits both or none (single endpoint isn't sent) |
| Sort | `?sort=&dir=` | `created_at` (default), `module`, `action`, `subject_name`; `user` sorts via a `leftJoin users` on name |
| **User filter** | `?user_id=` | **server-side only — no UI control exists** (AT-quirk) |
| Export | `?export=` | `export.view` holders get the icons (`permissions` forwarded to `DataTable`) → `maybeExport` → CSV/JSON/PDF/print via `exportColumns()` (8 cols incl. Impersonated By + IP); writes a `module: data_export` audit row itself |

## Authorization walls

| Wall | Where | Effect |
|---|---|---|
| Nav item | `adminNavigation.js:154` | `reports.audit_trail` — single gate, no verbs |
| Read + export | `GET api/audit-logs` | `reports.audit_trail` via middleware; row visibility additionally narrowed by the `BelongsToCompany` company + branch scopes (NULL-branch rows included for restricted viewers) |
| Document log | `GET api/document-audit-logs` | `document.audit` — query filters `employee_document_id`/`user_id`/`action`/`from`/`to`, `created_at desc` **limit 500**, `{data:[]}` envelope, no pagination/search/export |
| Write | — | **none exist** — append-only by surface; tampering breaks `row_hash` |

## Cross-page effects

| Writes here | Reads where |
|---|---|
| Every module's `logAudit`/`AuditLog::create` + `pay_audit_auth_event` (login/logout/denied/locked) + `ExportsTable`'s `exported` | this page — plus `audit:verify-chain` (console) for integrity |

The audit rows themselves are inputs *from* everywhere: deletions keep
`subject_name` so the trail survives the subject; company deletes detach
(`company_id` → NULL); branch deletes relocate rows to company-level NULL
which restricted viewers still see.

## Findings & gaps

| # | Severity | Finding |
|---|---|---|
| A2 | info | Quirks: `?user_id=` is server-supported with no UI control (an actor-column filter exists only via search). The Module/Action filter enums are hardcoded frontend lists — new writer tags return in data but can't be filtered to. `branch_id`/`impersonated_by` are stored but only impersonation renders (branch never shown). `api/document-audit-logs` (`document.audit`, seeded) has **no frontend consumer** — `DocumentViewPage` uses the embedded `doc.audit_logs` instead; the endpoint caps at 500 rows unfiltered. No company column (scope is implicit); a deleted company's rows surface with NULL scope to unrestricted viewers. `showAddedOn={false}` hides the added-on column — `created_at` carries the timestamp |

**Resolved** (details + verification in `findings-tracker.md`): **A1**
`permissions={permissions}` forwarded to `DataTable` — the `export.view`
icons render and `?export=` hits the fully-wired `maybeExport` +
`data_export` audit path.
