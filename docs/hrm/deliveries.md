# Deliveries

**Module:** HRM — Planning & Tasks
**Sidebar key:** `delivery` (HRM → Planning & Tasks → Delivery)
**Permission gate:** `delivery.manage` (sidebar); granular codes per action
**Primary API:** `api/deliveries`, `api/self/deliveries`
**Frontend:** `resources/js/modules/hrmbot/delivery/`
**Backend:** `app/Http/Controllers/HRMbot/DeliveryController.php`, `EmployeeDeliveryController.php`

---

## Purpose & Scope

Delivery Management is the **administrative review and tracking hub for employee delivery requests** — errands where an employee picks up an item (documents, parcels, goods) from one location and delivers it to another. Employees file requests through self-service; admins create requests on their behalf, approve or reject them, then step each delivery through dispatch → delivered → completed while a tracking timeline records every transition.

### In scope

- The **list page** — 4 status tabs with live counts, all table columns, search, employee filter, export
- The **create/edit form** — every field including pickup/delivery details, cost, invoice, e-signature
- The **View page** — full detail, per-status action buttons, tracking timeline, signature rendering
- The complete **lifecycle**: draft → pending_approval → approved → out_for_delivery → delivered → completed, plus reject and cancel branches
- The **`delivery_trackings` audit timeline** written on every transition
- The **self-service endpoints** employees use to file and submit requests
- `DLV-YYYY-NNNN` numbering, audit logging, and scoping

### Out of scope

- **The employee's delivery screens** (portal `api/self/deliveries` UI) — described here only as the origin and the path through which drafts reach the queue
- **Stock/inventory movement** — a delivery request is informational only; it deducts no stock, reserves no batches, and creates no POS transaction
- **Fleet/route management** — the `driver`/`vehicle`/scheduling columns were deliberately dropped (`drop_driver_and_scheduling_columns` migration); there is no vehicle assignment, GPS, or route optimization
- **Invoicing** — `invoice_number`/`invoice_total` are free-text reference fields, not links to POS sales

---

## Navigation

- **Sidebar:** HRM → Planning & Tasks → **Delivery** (`key: 'delivery'`), gated on `delivery.manage`.
- **`delivery`** → `DeliveryPage` (list); **`delivery.add`/`delivery.edit`** → `DeliveryFormPage`; **`delivery.view`** → `DeliveryViewPage`.

---

## Permissions

Fail-closed. `@delivery` verb-maps the CRUD resource; the lifecycle is split into **three** codes for SoD:

| Code | Surface |
|---|---|
| `delivery.manage` | sidebar link (also implies `.view`/`.create`/`.edit`/`.delete`/`.approve`/`.fulfill` — **not** `.cancel`) |
| `delivery.view` | `GET api/deliveries`, `/{id}`, `/{id}/tracking` |
| `delivery.create` | New Delivery button, `POST` |
| `delivery.edit` | `PUT` + `…/submit-approval` — draft/rejected only |
| `delivery.delete` | `DELETE` — draft/rejected/cancelled only |
| `delivery.approve` | approve, reject — the queue **decision** |
| `delivery.fulfill` | dispatch, mark-delivered, complete — the transit **execution** chain |
| `delivery.cancel` | cancel — **exact-match** (`config('security.exact_match_permissions')`): `delivery.manage` does NOT imply it; irreversible so it demands a deliberate grant, and any role carrying it triggers the F13 maker-checker queue |

SoD effect: an approve-only role decides but cannot drive the delivery or kill it; a fulfill-only role executes transit but cannot decide or cancel; cancelling a pending request is a separate deliberate grant. Row actions **and** the View page gate per status + code — a view-only user sees no action buttons anywhere. Self-service endpoints (`api/self/deliveries*`) are unmapped — they resolve the caller's employee record (the employee's own cancel is their request withdrawal, unaffected).

---

## Company & Branch Scope

`deliveries` and `delivery_trackings` are `BelongsToCompany` + branch-scoped (`branchScopeIncludesSharedRows() = false`) — restricted users see only deliveries whose `branch_id` matches a permitted branch.

---

## List page — status tabs

`DeliveryPage` — `DataTable` on `api/deliveries` (default sort `requested_date` desc) with four tabs fed by `status_counts`:

| Tab | Filter sent | Covers statuses |
|---|---|---|
| **All Deliveries** | none | all eight |
| **Pending Approval** | `status=pending_approval` | requests awaiting the approve/reject decision |
| **In Transit** | `status=approved,out_for_delivery` | CSV status filter → `whereIn` — approved-but-not-dispatched plus on-the-road |
| **Completed** | `status=delivered,completed` | arrived + closed out |

No tabs exist for **Draft, Rejected, or Cancelled** — those live under All Deliveries.

### Table columns

| Column | Source |
|---|---|
| **Delivery #** | `delivery_number` (mono font) — auto `DLV-{year}-{seq:4}` per company, enforced by a composite `(company_id, delivery_number)` unique |
| **Employee** | name + `employee_number`; sorts via `employees` join |
| **Title** | free-text, `—` when empty |
| **Customer** | `delivery_contact_name` + phone (the *destination* contact — labeled "Customer" but it's a free-text field, **no customer FK**) |
| **Route** | pickup `MapPin` → `↓` → destination, truncated two-line layout |
| **Priority** | low/medium/high pill (slate/amber/red) |
| **Cost** | `formatCurrency(cost, cost_currency)` — free-text currency code; `—` when no cost |
| **Status** | `StatusBadge` — draft gray, pending amber, approved blue, out_for_delivery purple, delivered indigo, completed green, rejected/cancelled red |
| **Requested** | `formatDate(requested_date)` |

- **Search:** delivery number, title, both locations, contact name/phone, invoice number, employee number/name/full-name CONCAT.
- **Filter:** `EMPLOYEE_FILTER` only. Hidden params: `from`/`to` on `requested_date`, multi-status CSV.
- **Export:** Delivery #, Employee, Title, Customer, Pickup, Delivery Location, Priority, Cost (amount + code), Status, Requested Date.

### Row actions

| Action | Status | Permission | Effect |
|---|---|---|---|
| View | any | — | → `.view` (loads `GET` — writes a `viewed` audit row) |
| Submit for Approval | `draft`, `rejected` | `delivery.edit` | → `pending_approval`, clears `rejection_reason`, tracking row |
| Approve | `pending_approval` | `delivery.approve` | navigates to the View page where Approve/Reject live |
| Reject | `pending_approval` | `delivery.approve` | reason modal (optional) → `rejected` |
| Dispatch | `approved` | `delivery.fulfill` | → `out_for_delivery`, stamps `dispatched_at` |
| Mark Delivered | `out_for_delivery` | `delivery.fulfill` | → `delivered`, stamps `delivered_at` |
| Complete | `delivered` | `delivery.fulfill` | → `completed`, stamps `completed_at` |
| Cancel | anything except delivered/completed/cancelled | `delivery.cancel` *(exact-match)* | reason modal (optional) → `cancelled` — **permanent** |
| Edit | `draft`, `rejected` | `delivery.edit` | → `.edit` |
| Delete | `draft`, `rejected`, `cancelled` | `delivery.delete` | DeleteConfirmation → hard delete |

Every transition writes a `delivery_trackings` row (status, note, `changed_by`, `changed_at`) and an `audit_logs` row (`delivery` module). Notes given to dispatch/delivered/complete endpoints via `notes` are accepted but the table sends none — defaults like "Dispatched — out for delivery" are recorded instead.

---

## Create / Edit form (`delivery.add` / `.edit`)

`DeliveryFormPage` → `DeliveryForm`; save is `POST`/`PUT`. Edit is **server-gated to `draft`/`rejected`** and keeps `employee_id` disabled client-side.

### General Information
| Field | Rule |
|---|---|
| **Employee** * | `api/employees/search` (active-only by default; existing selections still resolve via `api/employees/{id}`); `TenantRule` server-side |
| Title | optional, ≤ 255 |
| Description | optional textarea |

### Pickup Details / Delivery Details (two mirrored sections)
- **Pickup Location** * and **Delivery Location** * — required free text, ≤ 255
- Contact Name / Contact Phone (≤ 50) on each side — all optional

### Schedule & Cost
| Field | Rule |
|---|---|
| Priority | low/medium/**high**, default medium |
| **Requested Date** * | `DateChooser`, defaults to today |
| Cost | numeric ≥ 0, blank → NULL |
| **Cost Currency** | `AsyncSelect` on `api/currencies/search` (code + name), `valueKey="code"` — only real currency codes; server validates `exists:currencies,code` on every write path (admin + self-service). Blank → `formatCurrency` falls back to the company default at render |

### Invoice & Requester
- **Invoice Number** (≤ 255) and **Invoice Total** (numeric ≥ 0) — free-text references, no sales FK
- **Requested By** — read-only, auto-filled with the logged-in user's name; server falls back to `Auth::user()->name` when omitted

### E-Signature
- `SignaturePad` captures the **requester's** signature as a data-URL stored in the `signature` text column — rendered back as an image on the View page. Optional.

### Notes — optional free text.

**On create:** status `draft` + the first `delivery_trackings` row ("Delivery request created") + `created` audit — all inside one transaction (every mutation in this controller wraps its writes + tracking + audit the same way). Entering the approval queue is a separate step: **Submit for Approval** (`delivery.edit`) on the row menu or View page, or the employee's own `api/self/deliveries/{id}/submit-approval`.

---

## View page (`delivery.view`)

`DeliveryViewPage` — `FormContainer` with:

- **Status action buttons** mirroring the row actions — Submit for Approval (draft/rejected → `delivery.edit`), Approve/Reject (pending → `delivery.approve`), Dispatch (approved → `delivery.fulfill`), Mark Delivered (out_for_delivery → `delivery.fulfill`), Complete (delivered → `delivery.fulfill`), Cancel (all non-terminal → `delivery.cancel`) — **permission-gated client-side** via the `permissions` prop, same as the row menu.
- Rejection/cancellation reason banner (red) when either reason is set.
- **General Information** — employee, requested date, title, description, priority badge, cost + invoice total via `formatCurrency` (falls back to the configured default currency when `cost_currency` is blank), invoice number, requested-by, notes.
- **Pickup & Delivery Details** — two mirrored contact blocks.
- **Timestamps** — dispatched/delivered/completed datetimes + approver name, configured formats.
- **Requester Signature** — the stored data-URL rendered as an image, with "Signed by" caption.
- **Tracking History** — the `delivery_trackings` timeline: status label dots (latest indigo), `changed_at` in configured format, note, and changer name.

---

## Lifecycle

```
employee/admin creates ──→ draft ──submit-for-approval──→ pending_approval
  (admin …/submit-approval     ↑                            │
   or self-service)            │                       approve│reject
                               │                            │    └──→ rejected ──edit/resubmit──→ pending_approval
                               │                            ▼
            draft/rejected     │                        approved ──dispatch──→ out_for_delivery
            editable+deletable │                                              │ mark-delivered
                               └──────────── resubmit ────────────→        delivered ──complete──→ completed (terminal)

cancel from anywhere except delivered/completed/cancelled ──────────────→ cancelled (terminal status — uneditable, but deletable via delivery.delete)
```

Key transitions:

- **Draft → pending_approval** works from **both** sides: the employee's `api/self/deliveries/{id}/submit-approval` and the admin `POST api/deliveries/{id}/submit-approval` (`delivery.edit`) — an admin-created draft can be pushed into the queue by any edit-holder via the row action or the View page button. Submission clears `rejection_reason` and writes a "Submitted for approval" tracking row.
- **Rejected** deliveries are editable and resubmittable — a real correction loop.
- **Cancelled** is terminal as a *status* (no edit, no resubmit — `update` still 403s it), but it IS **deletable** — `destroy` accepts `draft`/`rejected`/`cancelled`, so a cancelled request can be cleaned up instead of sitting in All Deliveries forever. Deleting hard-deletes the tracking history with it, same as draft/rejected deletes.
- `delivered` and `completed` cannot be cancelled — dispatch is the last cancellable moment.

---

## Validation & error handling

| Cause | Result |
|---|---|
| Edit outside draft/rejected | 403 "Only draft or rejected deliveries can be edited." |
| Delete outside draft/rejected/cancelled | 403 "Only draft, rejected, or cancelled deliveries can be deleted." |
| Unknown `cost_currency` code | 422 via `exists:currencies,code` (admin + self-service store/update) |
| Submit outside draft/rejected | 403 "Only draft or rejected deliveries can be submitted for approval." |
| Approve/reject outside `pending_approval` | 403 |
| Dispatch non-approved / deliver non-dispatched / complete non-delivered | 403, exact-status messages |
| Cancel delivered/completed/cancelled | 403 "Cannot cancel a delivered, completed, or already cancelled delivery." |
| Missing `pickup_location`/`delivery_location`/`requested_date`/`employee_id` | 422 |
| Negative cost/invoice_total, bad priority | 422 |
| Missing the action's code (`approve`/`fulfill`/`cancel`/`edit`) | 403 — and the View page + row menu both hide the button |
| Cross-tenant `employee_id` | 422 via `TenantRule` |
| `GET api/deliveries/{id}` | writes a `viewed` audit row |
| `api/self/deliveries` with no linked employee | 404 |

---

## Cross-page effects

- **Employees** — `employee_id` cascades on delete (all the employee's deliveries and their tracking histories go too); picker uses `api/employees/search` (active-only by default); label resolution writes `viewed` audits.
- **Employee portal** — employees see status flips immediately; rejection reopens edit/resubmit; admin-created drafts reach the queue via the admin submit action or the employee's own submit.
- **Weekly Plans** — conceptually related (field-visit planning) but **not linked**: no FK between a delivery and a planned visit; both use the same free-text customer fields.
- **Audit Trail** — `delivery` module rows on every mutation + `viewed` on every `show`. The self-service endpoints audit identically — each `api/self/deliveries` write commits the delivery + tracking + audit row in one transaction. `deliveries.status` and `delivery_trackings.status` are DB **enums** (`draft`/`pending_approval`/`approved`/`rejected`/`out_for_delivery`/`delivered`/`completed`/`cancelled`, migration `2026_12_19_000000`) — an invalid status fails at the database, not silently.
- **HRM Dashboard / Reports** — no delivery widget or report consumes these rows today.
- **Customers/POS** — contact names are free text; nothing validates or syncs them against the customer master.

---

## What the page does not do

- **No draft tab** — drafts, rejected, and cancelled requests only show under All Deliveries.
- **No dispatch notes in the UI** — endpoints accept `notes` on dispatch/delivered/complete; the table sends none.
- **No inventory or route integration** — informational tracking only.
- **No recipient signature/POD capture** — the signature field is the *requester's*, captured at creation.
- **No notifications** — employees see decisions on next portal load only.
- **No un-cancel or un-approve** — every transition is one-way; rejected is the only loop-back.

---

## Findings & gaps

**None open.** Resolved this pass: admin `submit-approval` endpoint, three-code SoD split (`approve`/`fulfill`/exact-match `cancel`), permission-gated View page, currency `AsyncSelect` + `exists:currencies,code` validation, composite `(company_id, delivery_number)` unique, and cancelled deliveries deletable via `delivery.delete`.

---

## API reference

| Endpoint | Method | Permission | Purpose |
|---|---|---|---|
| `api/deliveries` | GET | `delivery.view` | list + `status_counts`; `search`, `employee_id`, `status` (CSV), `from`/`to`, `export=csv` |
| `api/deliveries` | POST | `delivery.create` | create → `draft` + first tracking row |
| `api/deliveries/{id}` | GET | `delivery.view` | detail + trackings (logs `viewed`) |
| `api/deliveries/{id}` | PUT | `delivery.edit` | draft/rejected only |
| `api/deliveries/{id}` | DELETE | `delivery.delete` | draft/rejected/cancelled only |
| `api/deliveries/{id}/submit-approval` | POST | `delivery.edit` | draft/rejected → pending_approval |
| `api/deliveries/{id}/approve` | POST | `delivery.approve` | pending → approved |
| `api/deliveries/{id}/reject` | POST | `delivery.approve` | pending → rejected (+optional reason) |
| `api/deliveries/{id}/dispatch` | POST | `delivery.fulfill` | approved → out_for_delivery (+notes) |
| `api/deliveries/{id}/mark-delivered` | POST | `delivery.fulfill` | → delivered (+notes) |
| `api/deliveries/{id}/complete` | POST | `delivery.fulfill` | delivered → completed (+notes) |
| `api/deliveries/{id}/cancel` | POST | `delivery.cancel` *(exact-match)* | non-terminal → cancelled (+reason) |
| `api/deliveries/{id}/tracking` | GET | `delivery.view` | tracking timeline only |
| `api/self/deliveries` | GET/POST | employee-linked | own deliveries / create draft |
| `api/self/deliveries/{id}` | GET/PUT/DELETE | employee-linked | own-doc detail / edit (draft,rejected) / delete |
| `api/self/deliveries/{id}/submit-approval` | POST | employee-linked | draft/rejected → pending_approval |
| `api/self/deliveries/{id}/cancel` | POST | employee-linked | own cancel (non-terminal) |
