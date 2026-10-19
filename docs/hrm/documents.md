# Documents

**Module:** HRM — Documents
**Sidebar key:** `documents` (HRM → Documents section)
**Permission gate:** `document.view` **or** `document.manage` (sidebar); granular codes per endpoint (`.manage` implies them)
**Primary API:** `api/documents`, `api/document-types`, `api/documents/dashboard`, `api/document-audit-logs`, `api/self/documents`
**Frontend:** `resources/js/modules/hrmbot/document/`
**Backend:** `app/Http/Controllers/HRMbot/DocumentController.php`, `DocumentTypeController.php`, `EmployeeDocumentController.php`, `DocumentAuditLogController.php`

---

## Purpose & Scope

The Documents page is the HR-side **employee document compliance and review center**. Employees upload their own documents (passports, certificates, contracts…) through the self-service portal; this page is where HR staff review, approve, reject, or send those submissions back for changes, monitor expiry dates, and manage the configurable document-type catalog that defines what may be uploaded.

### In scope

- The **Document Management** tab — KPI dashboard, seven status/expiry sub-tabs, the documents table, inline approve/reject actions, and the Review/View detail pages
- The **Document Types** tab — the full CRUD for the document-type catalog (categories, file rules, expiry rules, approval workflow, applicability)
- Document versioning — every upload creates a `document_versions` row; replacements supersede rather than overwrite
- The two-layer audit trail — `document_audit_logs` (per-document timeline) and the general `audit_logs` (`document` / `document_type` modules)
- Expiry tracking — computed `days_until_expiry`, expiring-soon/expired tabs and badges
- The compliance gap metric — **Missing Required** counts applicable (employee, required-type) pairs lacking an approved upload, honoring each type's `applicable_employment_types`
- The self-service upload/replace/withdraw workflow that feeds this queue (`api/self/documents`)
- File security — extension allowlist, MIME sniffing, dangerous-MIME blocklist, size caps, SHA-256 duplicate detection

### Out of scope

- **Employee self-service upload screens** (`portal_documents` keys in `EmployeePortal.jsx`) — employees upload there; this page only reviews. Covered here only as the origin of the queue items
- **Admin upload on behalf of employees** — `document.upload` is seeded and `CheckPermission` maps `POST api/documents`, but no such route or UI exists (dead permission)
- **General audit trail** — the `audit_logs` writes are documented at module level; the searchable `api/document-audit-logs` feed is consumed by the View page's timeline, not a standalone admin screen
- **Document content management** — no folders, tags, bulk download, or e-signature; a document is one (employee, document_type) pair with versions
- **Storage administration** — files live under `storage/app/documents/{company}/{employee}/` on the `local` disk; retention policies are stored but not enforced by any job

---

## Navigation

- **Sidebar:** HRM → Documents → **Documents** (`key: 'documents'`), visible with `document.view` **or** `document.manage`.
- **`documents`** renders `DocumentsTabbedPage` with two tabs: **Document Management** and **Document Types** (`document_types` key opens the same shell on the types tab).
- **`documents.review`** (row action → Review) renders `DocumentReviewPage`.
- **`documents.view`** (row action → View) renders `DocumentViewPage`.
- Both detail pages return to the Document Management tab via `onBack`.

---

## Permissions

Fail-closed. The sidebar link needs `document.manage`, but every endpoint has its own code:

| Code | Endpoint(s) |
|---|---|
| `document.manage` | sidebar (alternate to `document.view`), `api/documents/{x}/archive`, `PUT/PATCH api/documents/{x}` — implies all other `document.*` codes |
| `document.view` | `GET api/documents`, `GET api/documents/{x}`, `GET api/documents/dashboard` |
| `document.approve` | `POST api/documents/{x}/approve` |
| `document.reject` | `POST api/documents/{x}/reject`, `POST api/documents/{x}/request-changes` |
| `document.download` | `GET api/documents/versions/{x}/download`, `.../stream` |
| `document.delete` | `DELETE api/documents/{x}` |
| `document_type.manage` | **all verbs** on `api/document-types` (single code — list, create, edit, delete) |
| `document.audit` | `GET api/document-audit-logs` |
| `document.upload` | `POST api/documents` — **seeded but no route exists** (dead code) |

The employee self-service endpoints (`api/self/documents*`) are **not** permission-mapped — they resolve the caller's employee record via `employees.user_id`, so any logged-in employee-linked user reaches them.

**UI/permission enforcement:** row actions and detail-page buttons are gated on the same codes the endpoints enforce — **Review/Approve** need `document.approve` (Review also shows for `document.reject`-only users), **Reject/Request Changes** need `document.reject`, **Download** links need `document.download`, and the **Document Types** tab (plus its button on the management tab) needs `document_type.manage` — inside it, New/Edit/Delete are gated on the same code, so the types surface renders read-only (table only) if ever reached without it. A `document.manage`-only user can still open the page and View rows, but sees no action controls their permissions don't back.

---

## Company & Branch Scope

- `employee_documents`, `document_versions`, and `document_audit_logs` all use `BelongsToCompany` with `branchScopeIncludesSharedRows() = false` — branch-restricted users see only documents whose `branch_id` matches a permitted branch; NULL-branch rows are hidden.
- `employee_documents.branch_id` is added by the shared scope migration and stamped from the employee's branch on write.
- `document_types` are company-scoped (no branch) — the catalog is shared across all branches.
- Self-service versions stamp `branch_id` from the owning **employee**, not the uploader's session.

---

## Tab: Document Management

`DocumentPage.jsx` — KPI strip + status sub-tabs + `DataTable` (`api/documents`, default sort `submitted` desc).

### KPI cards (`GET api/documents/dashboard`, `document.view`)

| Card | Derivation |
|---|---|
| Pending Review | `status = pending_review` count |
| Approved | `status = approved` count |
| Rejected | `status = rejected` count |
| Expiring Soon | `approved` docs whose current version's `expiry_date` is within the type's **`expiry_warning_days`** window (30d when the type doesn't set one) |
| Expired | `status = expired` count only — approved docs whose expiry_date passed aren't counted (see "What the page does not do") |
| Missing Required | per active **required** type: applicable employees (by `applicable_employment_types` — NULL = all, `[]` = none, same semantics as the portal) minus distinct applicable employees holding an `approved` doc for that type |

A `expiring_60` count is computed (30–60 day window) but not displayed.

### Status sub-tabs

Seven inner tabs, each with a live count from the dashboard payload:

| Tab | Query sent |
|---|---|
| All | no params |
| Pending Review | `status=pending_review` |
| Approved | `status=approved` |
| Rejected | `status=rejected` |
| Changes Requested | `status=changes_requested` |
| Expiring Soon | `expiry=expiring` → approved + current-version expiry within the type's `expiry_warning_days` (30d fallback) |
| Expired | `expiry=expired` → `status=expired` **or** approved with past expiry date |

### Table columns (`DocumentTable`)

| Column | Source |
|---|---|
| **Employee** | employee name (bold) + department name under it; title/sort column (sorts via the `employees` join) |
| **Document Type** | `document_type.name` + category badge (11-color `DocumentTypeBadge`) |
| **Status** | `StatusBadge` — pending_review (amber), approved (green), rejected (red), changes_requested (blue), archived (violet), withdrawn/expired/superseded (gray) |
| **Expiry** | `ExpiryBadge` from `days_until_expiry` (computed server-side per page): **Expired** if < 0, **N days left** colored by proximity (≤ 7 / ≤ 30 / ≤ 90); the server-side `expiry_status` tags `expiring_soon` inside the type's warning window |
| **Version** | `v{current_version.version_number}`; `—` while a doc has no approved version |
| **Submitted** | `employee_documents.created_at` via the configured date format |

- **Search** (server-side): employee number, first/last name, full-name `CONCAT`, document type name, and the raw `status` string.
- **Filters:** `EMPLOYEE_FILTER` + `DEPARTMENT_FILTER` (department filters via `employees.department_id`).
- **Export:** `export=csv` streams Employee, Employee #, Department, Document Type, Status, Expiry, Version, Submitted.
- **Sort keys:** employee, document_type, status, expiry, version, submitted.

### Row actions

| Action | Shown when | Behavior |
|---|---|---|
| **View** | always | → `documents.view` (read-only detail) |
| **Review** | `status = pending_review` | → `documents.review` (viewer + actions) |
| **Approve** | `status = pending_review` | inline POST — **no confirmation**; refreshes table + KPIs |
| **Reject** | `status = pending_review` | opens the reject modal — **reason required** (client guard + server `required`) |
| **Download** | a current version exists | direct `GET …/versions/{id}/download` link — each download writes a `downloaded` DocumentAuditLog |

The table offers **no Archive or Delete buttons** — `archive` and `destroy` are API-only at this UI.

---

## Page: Document Review (`documents.review`)

`DocumentReviewPage.jsx` — the working review screen. Loads `GET api/documents/{id}` which returns the document with `employee.department`, `documentType`, `currentVersion`, `reviewer`, all `versions` (with `uploadedBy`/`approvedBy`), and `auditLogs.user`.

### Layout

- **Left (⅔):** `DocumentViewer` — streams the file inline via `GET api/documents/versions/{id}/stream` (`Content-Disposition: inline`, no-cache headers; PDFs/images render, other types offer download). Streams the **pending-review version** when one exists, otherwise the current version. Every stream writes a `viewed` audit row.
- **Right (⅓):** Employee Information card (name, department, employee #, job title), Document Details card (type + category, submitted timestamp, document number, issue/expiry dates, file size, notes — all from the version under review), action buttons, and a **Download Current Version** link.
- **Banners:** a red banner shows `rejection_reason`; a blue banner shows `changes_requested_reason` — both persist until the next decision clears them (approve clears both).

### Review actions — shown when `canAct`

`canAct = status ∈ {pending_review, changes_requested, rejected}`:

| Button | Endpoint | Server gate |
|---|---|---|
| **Approve** | `POST …/approve` | doc status must be `pending_review` or `changes_requested`, **and** a `pending_review` version must exist |
| **Request Changes** | `POST …/request-changes` | doc status must be `pending_review` or `rejected`; reason required |
| **Reject** | `POST …/reject` | doc status must be `pending_review` or `changes_requested`; reason required |

**UI/server mismatch:** on a **rejected** document the buttons still appear (`canAct` includes it), but only **Request Changes** can succeed — Approve and Reject return 403. Request Changes is the intended "un-reject" path.

---

## Page: Document View (`documents.view`)

`DocumentViewPage.jsx` — read-only detail, same employee/document info panels plus:

- **Reviewed By / Reviewed At** — the last actor to approve, reject, or request changes (`reviewed_by`, `reviewed_at`).
- **Version History** — every `document_versions` row, newest first: version number, status dot/badge, original filename, upload date + uploader name, per-version rejection reason, and a Download link per version.
- **Audit History** — the per-document `document_audit_logs` timeline: actor name, action label (uploaded / viewed / approved / rejected / requested_changes / downloaded / replaced / superseded / expired / withdrawn / deleted / archived), optional reason, timestamp. `user = NULL` renders as "System". `viewed` rows are **legacy only** — inline streaming no longer writes them; deliberate `download` clicks still log `downloaded`.

---

## Tab: Document Types

`DocumentTypePage.jsx` — table + full-page form (`FormContainer`, not a modal). All endpoints require `document_type.manage`.

### Table columns (`DocumentTypeTable`)

| Column | Source |
|---|---|
| Name | name + description preview |
| Category | `DocumentTypeBadge` (identity, employment, education, tax, payroll, compliance, medical, performance, disciplinary, training, other) |
| Required | red **Yes** / gray No (`is_required`) |
| Expiry | `"{expiry_warning_days}d warning"` or `—` (`requires_expiry`) |
| Allowed Files | `allowed_extensions` as chips |
| Max Size | `max_file_size_kb` rendered in MB |
| Documents | `documents_count` — number of `employee_documents` filed under the type |
| Status | Active/Inactive (`is_active`) |
| Actions | Edit, Delete — **disabled when `documents_count` > 0**; delete is for unused types only. To retire an in-use type, Edit → Active off |

Server-side search on name + description; `is_active` and `category` filter params supported. Default sort `category` asc. Export emits Name, Category, Required, Expiry, Status.

**Delete vs deactivate:** deleting a type is only possible while zero `employee_documents` reference it (`restrictOnDelete` FK + a server-side count check returning 422 — the UI disables the menu entry the same way). Once any document is filed, the safe path is **deactivate**: `is_active=false` removes the type from the portal's upload/required lists and the KPI inputs but preserves every document, version, audit row, and file.

### Document Type form fields (`DocumentTypeForm`)

| Field | Default | Server rule |
|---|---|---|
| **Name** * | — | `required`, max 255. **Not unique** — duplicate names allowed |
| **Category** * | `other` | must be one of the 11 enum values |
| Description | — | nullable text |
| **Allowed Extensions** | pdf/jpg/jpeg/png | checkbox set from pdf, jpg, jpeg, png, gif, docx, doc, xlsx; free-form array server-side |
| **Max File Size (KB)** | 5120 (5 MB) | integer ≥ 1; live MB conversion hint |
| **Retention Period (years)** | blank = indefinite | nullable integer ≥ 1 — **stored but never enforced** |
| Requires Expiration Date | off | when on, uploads without `expiry_date` 422 |
| Expiry Warning (days) | 90 | integer ≥ 1; disabled unless requires_expiry. **Drives** the admin Expiring-Soon tab + KPI, the per-doc `expiry_status`, and the portal's expiring count + required-list flag |
| Requires HR Approval | on | off ⇒ uploads auto-approve (v1 `approved` immediately, set as current version) |
| Applicable Employment Types | all unchecked = all | any of full_time/part_time/contract/intern. `NULL` = applies to every employment type; `[]` = applies to **none** — admin KPI and portal compute it identically |
| Required Document | off | feeds the Missing Required KPI and the portal compliance summary |
| Allow Replacement | on | off ⇒ self-service `replace` 403s |
| Allow Multiple Files | off | off ⇒ a second upload for the same type becomes a **new version** of the existing doc; on ⇒ a second `employee_documents` row |
| Active | on | off ⇒ hidden from the portal's required/upload lists |

---

## Document lifecycle

```
self-service upload
  requires_approval = true  →  pending_review ──┬─ approve → approved
  requires_approval = false →  approved         ├─ request changes → changes_requested
                                                └─ reject → rejected
changes_requested ─┬─ approve → approved
                   └─ reject → rejected
rejected ── request changes → changes_requested   (the un-reject path)
pending_review / rejected / changes_requested ── withdraw (employee) → withdrawn
any status ── archive (admin, API only) → archived
pending / rejected / changes_requested / withdrawn / archived ── delete (admin, API only) → row + files gone
replacement upload (allow_multiple = off) → new pending version; doc back to pending_review
approve with a prior approved version → old version → superseded
```

Two status values in the `employee_documents` enum are **effectively dead**: `expired` is never written by any code path (expiry is computed live instead), and `superseded` is only used on `document_versions`, never on the parent document.

### What Approve does (`DocumentController::approve`)

1. Doc status must be `pending_review` or `changes_requested`; a `pending_review` version must exist (404 otherwise).
2. The previously **approved** version (if any) → `superseded` + a `superseded` audit-log row.
3. Pending version → `approved` with `approved_by`/`approved_at`, `rejection_reason` cleared.
4. Document → `approved`, `current_version_id` = that version, `reviewed_by`/`reviewed_at` stamped, both reason fields cleared.
5. `approved` DocumentAuditLog + general `AuditLog` (`document` module, old/new status).

### Reject / Request Changes / Archive / Delete

- **Reject** — pending version → `rejected` with the reason copied onto both version and document; `reviewed_*` stamped.
- **Request Changes** — doc → `changes_requested` with reason on the doc only (version untouched); audit action `requested_changes`, general log `updated`.
- **Archive** — *any* status → `archived` — a real terminal status distinct from the employee's own `withdrawn`. No UI button; API only.
- **Delete** — only from pending/rejected/changes_requested/withdrawn/archived; deletes every version's file from the `local` disk, writes a `deleted` audit row, then removes the record (versions + their audit logs cascade). No UI button; API only.

---

## Self-service origin (`api/self/documents`)

This queue is fed entirely by the employee portal (`portal_documents` screens). Understanding uploads explains the queue:

- **`GET api/self/documents`** — the employee's documents + a compliance summary (counts per status, `expiring_soon` = within the type's `expiry_warning_days`, expired < 0d, `missing` = required+active types applicable to their employment type lacking an approved doc).
- **`GET api/self/documents/required`** — every *active* type applicable to the employee's employment type (required first), annotated with whether a doc exists and its days-to-expiry. **This is where `applicable_employment_types` applies.**
- **`POST api/self/documents`** — upload: `document_type_id` (tenant-checked), `file`, optional `document_number`, `issue_date`, `expiry_date`, `metadata` JSON, `notes`. Then:
  1. Extension must be in the type's `allowed_extensions` (default pdf/jpg/jpeg/png/docx).
  2. MIME sniffed — a **dangerous-MIME blocklist** (html, svg, js, php, shell, exe) and an **extension↔MIME map** both enforced; spoofed content 422s.
  3. Size must be ≤ `max_file_size_kb`.
  4. `requires_expiry` types must carry `expiry_date`.
  5. **SHA-256 duplicate detection** — the identical file already uploaded for that type → 422.
  6. If a doc for the type exists and `allow_multiple` is off → **replacement**: new `version_number = max+1` pending version, doc resets to `pending_review` (reasons and reviewer cleared), `replaced` audit — all inside one transaction; a rollback deletes the stored file so no orphans accumulate.
  7. Otherwise → new `employee_documents` + version 1; `pending_review` or auto-`approved` per `requires_approval`; `uploaded` audit — same transaction + file-rollback pattern.
- **`POST …/{id}/replace`** — same pipeline, blocked 403 when `allow_replacement` is off.
- **`POST …/{id}/withdraw`** — pending/changes_requested/rejected → `withdrawn`.
- **`GET …/versions/{id}/download`** — own documents only (403 otherwise); logs `downloaded`.

Files store at `documents/{company_id}/{employee_id}/{uuid}.{ext}` on the `local` disk — never publicly reachable; every byte goes through a permission-checked stream/download endpoint.

---

## Validation & error handling

### Document Management tab

| Cause | Result |
|---|---|
| List fails (403 `document.view`) | table empty-state; KPI strip separately toasts "Failed to load document statistics" |
| Approve on non-pending/changes doc | 403 "Only pending or changes-requested documents can be approved." |
| Approve with no pending version | 404 "No pending version to approve." |
| Reject / Request Changes, blank reason | client toast "Reason is required"; server also `required` → 422 |
| Reject on wrong status | 403 "Only pending or changes-requested documents can be rejected." |
| Request Changes on approved/changes_requested | 403 "Only pending or rejected documents can have changes requested." |
| Missing `document.approve` / `document.reject` | 403 from `CheckPermission` — buttons are visible regardless |
| Download/stream without `document.download` | 403; missing file → 404 "File not found." |

### Document Types tab

| Cause | Result |
|---|---|
| Any verb without `document_type.manage` | 403 — the whole tab fails, not just the save |
| Invalid category / employment type | 422 with `Rule::in` message |
| `max_file_size_kb` / `expiry_warning_days` / `retention_years` ≤ 0 | 422 `min:1` |
| Type delete with documents filed under it | **422** — "Cannot delete — N document(s) are filed under this type…"; the row menu's Delete is also disabled client-side. The FK is `restrictOnDelete`, so even a stray delete cannot cascade. Unused types hard-delete cleanly |
| `GET api/document-types/{id}` | writes a `viewed` audit row (module `document_type`) |

### Self-service (queue inputs)

| Cause | Result |
|---|---|
| User not linked to an employee | 404 "Employee record not found." |
| Wrong extension | 422 "File type not allowed. Accepted: …" |
| Dangerous/spoofed MIME | 422 "not allowed for security reasons" / "content does not match its extension" |
| Oversize | 422 "File too large. Maximum: N KB" |
| Missing expiry on a requires-expiry type | 422 "Expiration date is required for this document type." |
| Byte-identical re-upload | 422 "This exact file has already been uploaded for this document type." |
| Replace when `allow_replacement` off | 403 |
| Withdraw an approved doc | 403 |
| Download someone else's version | 403 "Unauthorized." |

---

## Cross-page effects

- **Employee self-service portal** — the sole source of queue items. Type edits change the portal instantly: `is_active=false` hides the type from upload lists; `is_required` + `applicable_employment_types` drive the portal's compliance summary; `allowed_extensions`/`max_file_size_kb`/`requires_expiry`/`allow_replacement`/`allow_multiple` gate every upload.
- **Employees** — employee delete cascades `employee_documents` → versions → audit logs; the Missing Required KPI counts applicable employees per required type (`employment_type` matching `applicable_employment_types`, NULL = all), so headcount *and* employment-type composition move it; department renames flow into table rows and the Employee Information card.
- **Expiring-soon / expired sub-tabs** — driven by `expiry_date` on the *current* version; approving a renewal flips a doc out of both tabs without any status write.
- **Audit Trail** — every admin review action writes `document` / `document_type` module rows; the per-document timeline lives in `document_audit_logs` (queryable via `api/document-audit-logs`, `document.audit`, rendered on the View page).
- **HRM Dashboard** — no document widget exists; documents do not appear there.

---

## What the page does not do

- **No admin upload** — HR cannot upload on an employee's behalf; `document.upload` is seeded but has no route.
- **No archive/delete UI** — both endpoints exist (`document.manage`, `document.delete`) but no button calls them.
- **No expiry scheduler** — nothing ever writes `status='expired'`; expiry is computed at read time. The Expired KPI counts the dead status *plus* dynamically-expired approved docs (the tab query ORs both) — but the **KPI counts only the stored `expired` status**, so it can read 0 while the Expired tab lists rows.
- **No notifications** — approve/reject/request-changes writes audit rows but alerts no one; employees must check the portal.
- **No bulk actions** — review is one document at a time.
- **No retention enforcement** — `retention_years` is stored and never read.
- **No un-approve** — approved docs can only be displaced by a replacement upload being approved, or shelved via the API-only archive.

---

## Findings & gaps

_Resolved during the HRM pass: type delete cascade (`restrictOnDelete` + in-use 422), Missing Required applicability, permission-gated controls, real `archived` status, `expiry_warning_days`-driven windows, stream `viewed`-audit removal, and `document.view`-or-`.manage` nav access. **None open.**_

---

## API reference

| Endpoint | Method | Permission | Purpose |
|---|---|---|---|
| `api/documents` | GET | `document.view` | paginated list; `search`, `employee_id`, `document_type_id`, `status`, `expiry`, `department_id`, `sort/dir`, `export=csv` |
| `api/documents/dashboard` | GET | `document.view` | KPI counts + `expiring_60` + `missing_required` |
| `api/documents/{id}` | GET | `document.view` | detail with versions + audit timeline |
| `api/documents/{id}/approve` | POST | `document.approve` | approve + supersede prior version |
| `api/documents/{id}/reject` | POST | `document.reject` | reject with `reason` |
| `api/documents/{id}/request-changes` | POST | `document.reject` | → changes_requested with `reason` |
| `api/documents/{id}/archive` | POST | `document.manage` | → `archived` terminal status (API only) |
| `api/documents/{id}` | PUT/PATCH | `document.manage` | mapped; **no route exists** |
| `api/documents/{id}` | DELETE | `document.delete` | delete files + record (restricted statuses) |
| `api/documents/versions/{v}/download` | GET | `document.download` | force-download; logs `downloaded` |
| `api/documents/versions/{v}/stream` | GET | `document.download` | inline render; **no audit write** |
| `api/document-types` | GET/POST | `document_type.manage` | list / create |
| `api/document-types/{id}` | GET/PUT/DELETE | `document_type.manage` | show (logs `viewed`) / update / delete — **only when no documents are filed** (422 otherwise; FK is `restrictOnDelete`) |
| `api/document-audit-logs` | GET | `document.audit` | cross-document audit feed; `employee_document_id`, `user_id`, `action`, `from`, `to`; limit 500 |
| `api/self/documents` | GET/POST | employee-linked user | portal list + upload |
| `api/self/documents/required` | GET | employee-linked user | applicable types + compliance state |
| `api/self/documents/{id}` | GET | employee-linked user | own-doc detail |
| `api/self/documents/{id}/replace` | POST | employee-linked user | new version upload |
| `api/self/documents/{id}/withdraw` | POST | employee-linked user | → withdrawn |
| `api/self/documents/versions/{v}/download` | GET | employee-linked user | own-file download |
