# Attendance

The time-tracking hub — an 11-tab page covering the daily dashboard, the raw punch log, computed daily summaries, shift configuration, holidays, an exceptions queue, correction approvals, geofenced locations, hardware devices, and payroll timesheets. This document covers all tabs **except Shift Definitions and Shift Assignments**, which are documented in [shifts.md](shifts.md).

- **Sidebar:** HRM → Attendance & Leave → **Attendance** (`key: 'attendance'`, permission `attendance.manage`)
- **Route keys:** `attendance` and per-tab `attendance.dashboard|events|daily|shifts|assignments|holidays|exceptions|corrections|locations|devices|timesheets` → `AttendancePage` with the matching `initialTab`
- **Frontend:** `resources/js/modules/hrmbot/attendance/` — `pages/` (12 tab components) + `components/` (tables, forms, `AdminPunchModal`)
- **Backend:** `AttendanceEventController`, `AttendanceDailyController`, `AttendanceExceptionController`, `AttendanceCorrectionController`, `AttendanceLocationController`, `AttendanceTimesheetController`, `DeviceEventController`, `HolidayController`, `EmployeeAttendanceController`, `EmployeeAttendanceCorrectionController`
- **Services:** `AttendanceCalculationEngine`, `TimesheetAggregator`, `DeviceEventIngestor` + `DeviceAdapter/*`, `AnomalyDetector`, `GeofenceValidator`, `PunchTimestampPolicy`
- **Jobs/Scheduler:** `CalculateAttendanceJob` (queued), `attendance:recalculate` nightly 01:00, `queue:work` every minute
- **Portal:** `resources/js/modules/portal/MyAttendance.jsx`, `MyClockWidget.jsx`, `MyCorrections.jsx`
- **Tables:** `attendance_events`, `attendance_daily`, `attendance_exceptions`, `attendance_corrections`, `attendance_locations`, `attendance_devices`, `attendance_timesheets`, `attendance_offline_queue`, `shift_instances`

## Purpose & scope

**In scope:** recording punch events (web, mobile sync, hardware ingest, manual via corrections), materializing per-day summaries from shifts + punches + leave + holidays, a review queue for anomalies, a correction approval workflow that writes real punch events, geofence location and device registration, and period timesheets with a lock/export lifecycle.

**Out of scope:** payroll posting (timesheets never touch payslips — they only mark themselves `EXPORTED`), real-time dashboards (calculation is queued/nightly, not live), shift rostering (flat assignments only), and leave management itself (read-only consumer).

## The data pipeline — read this first

```
 punches (web / self / sync / device / correction-approved)
      │
      ▼
attendance_events ──┐
                    ├──► AttendanceCalculationEngine ──► attendance_daily ──► TimesheetAggregator ──► attendance_timesheets
shift assignments ──┘      (statuses + minute totals)      (unique employee+date)      (sums by period)
       │
       └─► AnomalyDetector.inspect() on every created event ──► attendance_exceptions (punch-time anomalies)
                    AttendanceCalculationEngine ──► AnomalyDetector.inspectDay() ──► attendance_exceptions (day-level anomalies)
```

**Calculation settles per-punch, not instantly.** Every write path now dispatches `CalculateAttendanceJob`, so a day's summary lands within a queue tick of the last punch:

1. `CalculateAttendanceJob` — dispatched on **self punches**, **device ingest**, **offline sync**, and **correction approval** (drains via `queue:work` every minute)
2. `attendance:recalculate --days=1` — **nightly at 01:00**, recomputes *yesterday* for all active employees — **per-company timezone**: each active company's local yesterday is computed from `companies.timezone` (same convention as the activity/meeting schedulers); an explicit `--date` applies the same window to every company
3. `POST api/attendance/daily/recalculate` — synchronous range recalc (`attendance.recalculate`), **API-only — no UI button exists**

KPIs can still lag by up to the worker's poll interval and by whatever the queue is processing — the job is async, not synchronous.

## Tab 1 — Dashboard (`AttendanceDashboard`)

`GET api/attendance/daily/dashboard` → 5 `KpiCard`s counting today's `attendance_daily` statuses — **Present / Late / Absent / On Leave / Incomplete** (INCOMPLETE + MISSED_PUNCH merged) — plus a "Today's Punch Activity" mini-table of the last 20 `attendance_events` (employee, event-type pill, time, source). Fetch failures silently zero the cards. Because the KPIs read `attendance_daily`, they reflect **recalculated** data — not live punches.

## Tab 2 — Events Log (`AttendanceEventsTab` → `EventLogTable`)

`DataTable` over `api/attendance/events`, 25/page, default `event_time` desc.

| Column | Content |
|---|---|
| Employee | `first_name last_name` (sorts via join) |
| Event Type | Color pill — CLOCK_IN green, CLOCK_OUT red, BREAK_START amber, BREAK_END blue |
| Time | `event_time` formatted datetime |
| Source | WEB / MOBILE_APP / KIOSK / BIOMETRIC / MANUAL |
| Timezone | Stored IANA string per event |
| Verification | GPS/PIN/RFID/FINGERPRINT/FACE/MANUAL or — |

- **Search:** employee #/name/full-name, event type, source, verification.
- **Filters:** Branch, Employee, Event Type, Source. Server also accepts `from_date`/`to_date` (no UI).
- **Export:** CSV `attendance-events` (7 columns). A "Refresh" button re-fetches.
- **Read-only by design:** events have no edit/delete routes — the PUT/PATCH/DELETE permission mappings exist but hit 404. The only sanctioned way to inject a past punch is an approved correction (source `MANUAL`).

## Tab 3 — Daily Summary (`AttendanceDailyTab` → `DailySummaryTable`)

`DataTable` over `api/attendance/daily`, default `work_date` desc — the computed verdict table (one row per employee+date, unique-enforced).

| Column | Content |
|---|---|
| Employee | name (join-sorted) |
| Date | `work_date` formatted |
| Status | PRESENT / LATE / ABSENT / ON_LEAVE / HOLIDAY / INCOMPLETE / **MISSED_PUNCH** — written when a CLOCK_IN lands with no CLOCK_OUT (shifted or unshifted day) |
| First In / Last Out | formatted times |
| Worked | `worked_minutes` → `Xh Ym` |
| Late / Overtime | minute totals → `Xh Ym` or — |
| Approval | `approval_status` pill — PENDING / APPROVED / REJECTED |

- **Filters:** Branch, Employee, Status (7 options), Approval. Server also accepts `from_date`/`to_date`.
- **Row actions** (`attendance.manage`): PENDING rows offer **Approve** and **Reject**; decided rows offer **Reset to Pending** — all through `PUT api/attendance/daily/{id}` (`approval_status` enum-validated, stamps `approved_by`/`approved_at`, audits under module `attendance_daily`). Approving stamps the current verdict — if a later recalculation changes `status`, `worked_minutes`, `late_minutes`, or `overtime_minutes`, the engine resets the row to PENDING (the approval was of *those* numbers, not whatever they became).
- **Punch for Employee** button (`attendance.manage`): `AdminPunchModal` — employee search picker + four buttons calling the admin clock endpoints with `source=MANUAL`, `verification_method=MANUAL`; punches are recorded at server time and audited under the manager's account.
- **Export:** CSV `attendance-daily` (10 columns incl. `calculation_version`-agnostic minute totals).
- Statuses are produced by the engine's shift/punch/leave/holiday logic — the full rule table is in [shifts.md](shifts.md#how-shifts-feed-attendance-the-engine-contract).

## Tabs 4–5 — Shift Definitions & Shift Assignments

Documented in [shifts.md](shifts.md) — they configure the engine (grace, overnight, recording method, effective windows) but change nothing until a recalculation runs.

## Tab 6 — Holidays (`HolidayPage`)

`DataTable` over `api/holidays` (`attendance.holiday.manage`, **all verbs**), default `holiday_date` desc. Columns: Name, Date (raw), Recurring (Yes/No pill). Search: name. Filter: Recurring. Export CSV. Row actions + the Add button are gated on `attendance.holiday.manage` (this page **does** gate its Add button, unlike the shift tabs).

**Modal form:** Holiday Name (≤100), Date (`DateChooser`), Recurring checkbox — one record per holiday. **Recurring semantics:** the engine treats a recurring holiday as matching **every year's same month+day** — you create it once for e.g. 2024-12-25 and it applies every Dec 25 forever. Holiday days score `HOLIDAY` in the daily summary, outranking everything except `ON_LEAVE` — actually no: the engine checks leave *before* holiday, so an approved leave on a holiday wins `ON_LEAVE`.

Audited (`holiday` module, created/updated/deleted). `GET api/holidays/{id}` returns the single holiday (`attendance.holiday.manage`, company scope via the `BelongsToCompany` global scope — a foreign-company id 404s).

## Tab 7 — Exceptions (`AttendanceExceptionsPage`)

"Actionable queue of attendance anomalies" — `DataTable` over `api/attendance/exceptions` (`attendance.exception.view`), default `exception_date` asc. Columns: Employee, Type (10 enum values rendered as words), Date, Severity (LOW/MEDIUM/HIGH pills), Status (OPEN/RESOLVED/IGNORED pills). Filters: Status, Severity (+employee/date params server-side). Resolve and Ignore row actions (`attendance.exception.resolve`, OPEN rows only — a non-OPEN row 422s, preserving the original resolver/timestamp) flip the status + stamp resolver/timestamp + `resolution_notes`, with an `attendance_exception` audit row (`resolved`/`ignored`) committed in the same transaction.

**How rows get here — two live producers:**

- **Punch-time** (`AnomalyDetector::inspect`, wired to `AttendanceEvent`'s `created` hook — fires on *every* event write: web, portal, sync, device, correction-approved): `DUPLICATE_PUNCH` — same employee+event_type within 60 s; `RAPID_LOCATION_CHANGE` — two geo punches farther apart than minutes×83 m allows (>~5 km/h sustained, impossible travel); `GEO_VIOLATION` — coordinates present but no active `attendance_locations` fence of that company contains them (a matching fence back-fills `location_id` instead). These rows have `attendance_daily_id = NULL` — the daily row doesn't exist yet.
- **Day-level** (`AnomalyDetector::inspectDay`, called by the engine after each `attendance_daily` write): `MISSING_CLOCK_IN` — events exist but none is CLOCK_IN (HIGH); `MISSING_CLOCK_OUT` — CLOCK_IN without CLOCK_OUT (MEDIUM); `LATE_ARRIVAL` / `EARLY_LEAVE` — computed minutes > 0 (LOW); `LONG_BREAK` — `break_minutes` exceeds the shift definition's `break_duration_minutes` (LOW); `OUTSIDE_SCHEDULE` — any event outside the scheduled window padded by ±120 min (MEDIUM).

Deduping is by (employee, type, date) `firstOrCreate` — recalculations never stack duplicate rows, and a RESOLVED/IGNORED exception stays resolved (it isn't resurrected). Inspection failures are `report()`ed, never punch-blocking.

## Tab 8 — Corrections (`AttendanceCorrectionsPage`)

Review queue for time-fix requests — `DataTable` over `api/attendance/corrections` (`attendance.correction.view`), default `target_date` asc.

| Column | Content |
|---|---|
| Employee | requester |
| Type | MISSING_PUNCH / TIME_ADJUSTMENT / STATUS_OVERRIDE / MANUAL_ENTRY |
| Target Date | the day being fixed |
| Event | `requested_event_type` (nullable) |
| Requested Time | the punch time to create |
| Reason | truncated to 50 chars |
| Status | PENDING / APPROVED / REJECTED |

**Review modal** (`attendance.correction.approve`, PENDING rows only): full detail (including **Requested Status** for STATUS_OVERRIDE rows) + optional rejection-reason textarea + Reject (reason **required**, enforced client and server) / Approve.

**On approve** (atomic enough — sequential, no transaction):
1. Status → APPROVED + approver stamps, `attendance_correction` audit row. `STATUS_OVERRIDE` without a `requested_status` refuses (422) — legacy rows predate the column.
2. If type ∈ MISSING_PUNCH/TIME_ADJUSTMENT/MANUAL_ENTRY **and** an event type + time were requested → creates a real `AttendanceEvent` at `requested_time`, `source=MANUAL`, `timezone='UTC'` hardcoded.
3. **`STATUS_OVERRIDE` applies through the engine**, not by writing an event: the calculation engine reads the latest APPROVED `STATUS_OVERRIDE` correction for (employee, `target_date`) and stamps its `requested_status` as the daily `status`. Worked/late/overtime minutes are still computed normally — only the verdict is overridden — and the override survives every recalculation until a *different* approved override supersedes it (there is no un-override other than rejecting *before* approval).
4. Dispatches `CalculateAttendanceJob` for `target_date` — the day's summary recomputes within a minute.
5. Linked `exception_id` → auto-RESOLVED with note "Resolved via correction #N".

Requests originate from the **portal** (`api/self/attendance/corrections` — list + submit, employee inferred; the submit writes an `attendance_correction` audit row inside its create transaction). The portal form swaps the event-type/time pickers for a **Requested Status** select when the type is STATUS_OVERRIDE (`required_if` server-side on both submit endpoints). `POST api/attendance/corrections` (`attendance.correction.create`) also accepts admin-submitted corrections but **no admin form exists in the UI**.

## Tab 9 — Locations (`AttendanceLocationPage`)

`DataTable` over `api/attendance/locations` (GET accepts `attendance.view` **or** `attendance.location.manage`; writes need manage), default name asc. Columns: Name, Address, `lat, long`, Radius (`Xm`), Active pill. Search: name/address/lat/long (coordinate substring — odd but real). Filters: Branch (inert — no `branch_id`), Status. Export CSV. Modal form: Name, Address, Latitude, Longitude (required numerics), Geofence Radius 10–10,000 m (default 100), Active.

**Geofencing is live.** Every punch carrying coordinates is checked by `GeofenceValidator` (via the `AttendanceEvent` created hook): when the event names a `location_id` it must be an active fence of the employee's company and within its radius; otherwise every active fence of that company is tried — first match wins and back-fills `location_id` on the event. A punch inside no fence still saves, but raises an `OPEN` `GEO_VIOLATION` exception (company-scoped — other companies' fences never match). Punches without coordinates are unchecked.

## Tab 10 — Devices (`AttendanceDevicePage`)

`DataTable` over `api/attendance/devices` (GET accepts `attendance.view` **or** `attendance.device.manage`; writes need manage), default name asc. Columns: Name, Type pill (BIOMETRIC/RFID/NFC/KIOSK/PIN_PAD), Serial, linked Location, Last Seen (`last_seen_at` or "Never"), Active pill. Search across name/type/serial/location. Filters: Branch (inert), Type, Status.

**Modal form:** Name, Type, Serial Number, Location (`api/attendance/locations/search` picker — readable by `attendance.view`), Active. On create the server generates `api_key = Str::random(60)` and returns it **once** in the create response (a reveal-once modal shows it with a copy button) — the key is `$hidden` on the model and never appears in index/update/show payloads or the audit log (`old_values`/`new_values` mask it). A **Regenerate Key** row action (`POST api/attendance/devices/{device}/regenerate-key`, `attendance.device.manage`) rotates a lost/compromised key through the same reveal-once modal, instantly invalidating the old one — audited as `key_regenerated`.

**Ingest pipeline** (`POST api/devices/events`) has **two authentication modes**, both enforced by the `device.auth` middleware bound to the route:

- **Hardware** — `X-Device-Key: <device api_key>` header; the middleware looks the key up globally (a secret, not a session-scoped id), requires `is_active`, and injects `_device_id` into the request. Missing/invalid/inactive keys → **401**. The route is CSRF-exempt — devices can't present an XSRF cookie.
- **Session user** — authenticated callers pass straight through to `CheckPermission` (`attendance.device.ingest`) and may instead supply `api_key` in the JSON payload.

Payload `api_key` + `device_type` + `events[]` → `DeviceEventIngestor` resolves the device (middleware `_device_id` first, payload `api_key` second), rejects a `device_type` that doesn't match the registered device, picks the adapter (BIOMETRIC/RFID/KIOSK only — **NFC and PIN_PAD devices register fine but every event rejects "Unsupported device type"**), stamps `last_seen_at`, and for each event requires the employee to belong to the **device's own company** (session-less ingest can't trust tenant context — cross-company employee ids reject "Unknown employee for this device"). Events write `company_id` from the device, `device_id`, the device's `location_id`, and `source` derived from the device type — BIOMETRIC→`BIOMETRIC`, **RFID→`RFID`**, KIOSK→`KIOSK`. Adapters read `punch_time`/`timestamp`/`event_time`/`device_timestamp`; a device-supplied time must pass `PunchTimestampPolicy` (parseable, ≤5 min future, ≤31 days old — else the event rejects with the reason); an absent timestamp falls back to `now()`. Each accepted event dispatches `CalculateAttendanceJob` **for the event's own date**. `POST api/attendance/devices/{device}/heartbeat` just bumps `last_seen_at` (tenant-scoped binding; `attendance.device.manage`, unaudited — it's telemetry, not a business mutation). Device register/update/delete/regenerate all write `attendance_device` audit rows inside the business transaction.

## Tab 11 — Timesheets (`AttendanceTimesheetPage`)

`DataTable` over `api/attendance/timesheets` (`attendance.timesheet.view`), default `period_start` desc — the payroll-facing rollup.

| Column | Content |
|---|---|
| Employee | name |
| Period | `start → end` formatted |
| Worked | `total_worked_minutes` → `Xh Ym` |
| Overtime | `total_overtime_minutes` or — |
| Present | `days_present` (**counts PRESENT *and* LATE days**) |
| Absent | `days_absent` |
| On Leave | `days_on_leave` |
| Status | OPEN / LOCKED / EXPORTED pill |

**Generate** (`attendance.timesheet.generate`): from/to `DateChooser` modal (mutually clamped) → `TimesheetAggregator` `updateOrCreate`s one row per active employee per exact period — **sums whatever `attendance_daily` already holds; it does NOT recalculate first**. **LOCKED and EXPORTED rows are protected** — generation skips them and the response reports `generated`/`skipped` counts plus the skipped employee names ("unlock to regenerate"). `employee_id` param exists server-side but the modal can't pick one. The whole run — aggregation writes plus a `generated` audit row carrying the counts — commits in one transaction.

**Lock/Unlock** (`attendance.timesheet.lock`): OPEN→LOCKED stamps `locked_by/at`; unlock only from LOCKED, clears stamps. Each flip writes a `locked`/`unlocked` `attendance_timesheet` audit row in the same transaction. Locking blocks generation server-side but does **not** freeze the underlying daily rows — corrections and recalculation still mutate them; the locked totals stay frozen.

**Export** (`attendance.timesheet.export`): from/to modal → returns a **real CSV download** (`TableExport::csv`, same 10 columns as the grid export) covering timesheets overlapping the period, and in the same transaction flips every LOCKED row in that set to `EXPORTED` + writes an `attendance_timesheet` audit row. The frontend downloads `attendance-timesheets-{from}-to-{to}.csv`; `X-Exported-Count`/`X-Marked-Exported` response headers feed the toast. EXPORTED is terminal: unlock requires LOCKED.

## Tab 12 — Sync Queue (`AttendanceSyncQueuePage`)

Viewer for `attendance_offline_queue` — every mobile-sync event lands a row here before it can touch `attendance_events`, so this tab is the audit trail of what phones claimed vs what the server accepted. `DataTable` over `GET api/attendance/offline-queue` (`attendance.sync`), default `created_at` desc, 25/page.

| Column | Content |
|---|---|
| Employee | name (join-sorted) |
| Event | `payload.event_type` rendered as words |
| Client Time | `client_timestamp` — the claimed punch time |
| Signature | Verified / Unverified pill (`signature_verified`) |
| Status | PENDING / SYNCED / REJECTED pill |
| Rejection Reason | truncated 60 chars, hover for full |
| Received | `created_at` — server ingest time |

- **Search:** employee #/name, status, rejection reason. **Filters:** Employee, Status, Signature (verified/unverified). Server also accepts `from_date`/`to_date` (no UI).
- **Export:** CSV `attendance-offline-queue` (8 columns).
- Read-only — the queue is written only by `api/attendance/sync` (PENDING→SYNCED on acceptance, REJECTED + `rejection_reason` + `signature_verified=false` on signature/policy failures). Rows carry the employee's `branch_id`, so branch-restricted viewers see only their branch's sync traffic.

## Clocking surfaces (who can punch)

| Surface | Endpoint | Auth | Notes |
|---|---|---|---|
| Admin punch | `POST api/attendance/clock-in|clock-out|break/start|break/end` | `attendance.manage` | Writes `event_time=now()`, source required, optional lat/long/verification; audits `created`. Driven by the **Punch for Employee** modal on the Daily tab (`source=MANUAL`) |
| Self punch | `POST api/self/attendance/clock-*` + `my-summary` + `history` | authenticated employee (record linked via `user_id`) | `MyClockWidget`/`MyAttendance` portal pages; source hardcoded `WEB`; every punch dispatches `CalculateAttendanceJob` for the event's date. `is_clocked_in`/`on_break` compare the **latest in/out pair within the company-local day** — a second CLOCK_IN after a CLOCK_OUT still reads "in", and a stale open punch from a previous day can't pin the state forever |
| Mobile offline sync | `POST api/attendance/sync` | `attendance.sync` | Batches `events[]` with `client_timestamp` + `client_signature`. **Signature is verified** — HMAC-SHA256 hex over `"{employee_id}\|{event_type}\|{client_timestamp}\|{timezone}"` keyed on `APP_KEY`, constant-time compared; mismatch → queue row `REJECTED` + `signature_verified=false`, no event. The timestamp is then **the punch time** — `PunchTimestampPolicy` (parseable, ≤5 min future, ≤31 days old) gates it; rejected events land in `attendance_offline_queue` with `rejection_reason`. Accepted events write `event_time = client_timestamp` (server ingest time lives in `created_at`) and dispatch the calc job for that date |
| Hardware ingest | `POST api/devices/events` | `device.auth` middleware — `X-Device-Key` header for hardware, or session + `attendance.device.ingest` | device-reported `punch_time`/`timestamp`/`event_time`/`device_timestamp` honored under the same policy (`now()` only when absent); employees must belong to the device's company; per-event job dispatch for the event's date |
| Correction approval | approve endpoint | `attendance.correction.approve` | creates a punch at a *chosen historical time* (`requested_time`) for punch-producing types; STATUS_OVERRIDE rewrites the daily status via the engine |

All punch writes pass through `AnomalyDetector::inspect` — duplicate-punch, impossible-travel, and geofence checks run on every creation path.

## Permissions

| Endpoint | Permission |
|---|---|
| `api/attendance/daily` (+ `/dashboard`) | `attendance.view` |
| `PUT api/attendance/daily/{id}` | `attendance.manage` |
| `api/attendance/daily/recalculate` | `attendance.recalculate` |
| `api/attendance/events` | `attendance.view` (PUT/PATCH/DELETE map to `attendance.manage` but no routes exist) |
| `api/attendance/clock-*`, `api/attendance/break/*` | `attendance.manage` |
| `api/attendance/sync` | `attendance.sync` |
| `api/attendance/offline-queue` | `attendance.sync` |
| `api/attendance/exceptions*` | `attendance.exception.view` / `.resolve` |
| `api/attendance/corrections*` | `attendance.correction.view` / `.create` / `.approve` |
| `api/attendance/locations*` (incl. `/search`) | GET → `attendance.view` **or** `attendance.location.manage`; writes → manage |
| `api/attendance/devices*` (incl. `/heartbeat`, `/regenerate-key`) | GET → `attendance.view` **or** `attendance.device.manage`; writes → manage |
| `api/devices/events` | `device.auth` — `X-Device-Key` (hardware) or `attendance.device.ingest` (session) |
| `api/attendance/timesheets` | `attendance.timesheet.view` / `.generate` / `.lock` / `.export` |
| `api/holidays` | GET → `attendance.view` **or** `attendance.holiday.manage`; writes → manage |
| `api/self/attendance/*` | none — employee-portal open |

`attendance.manage` (a sidebar-granting code) satisfies all of these via prefix expansion; the granular codes let you delegate e.g. timesheet locking without full attendance control. The tab strip renders **only the tabs the user's codes can read** — Dashboard/Events/Daily/Shifts/Assignments under `attendance.view`, Holidays/Locations/Devices under `attendance.view` or the matching `.manage`, Exceptions/Corrections/Timesheets/Sync Queue under their dedicated codes — and a deep-linked or stale `activeTab` snaps to the first visible tab. Write buttons inside each tab stay gated on the granular manage codes, so a view-only user gets genuinely working read-only tabs instead of 403 walls.

## Scope & auditing

Every attendance table carries `company_id` via `BelongsToCompany`. `branch_id` exists on `attendance_devices`, `attendance_locations`, `attendance_offline_queue`, and `shift_instances` — of these only the **sync queue** is written with a branch (the employee's `branch_id`, stamped at sync time so branch-restricted users see their own branch's queue traffic); devices/locations share NULL rows with restricted viewers (master-style), and `shift_instances` are created branchless (a NULL row a restricted user can't see — a Shifts-side gap). Everything else is company-scoped only — the `BRANCH_FILTER`/`BranchScope::applyContext` calls on events/daily/exceptions/corrections are inert for row filtering (company-context switching still works). `employees`/`users` cascades and `shift_instance` `nullOnDelete`s per the migrations. Audit coverage: events (`attendance_event`), corrections (`attendance_correction`), exceptions (`attendance_exception` resolved/ignored), holidays (`holiday`), shift definitions (`shift`), shift assignments (`shift_assignment`), daily approvals (`attendance_daily`), locations (`attendance_location`), devices (`attendance_device`, `api_key` masked), and timesheets (`attendance_timesheet` generate/lock/unlock/export) all log inside their business transactions — every mutation is audited except device `heartbeat` (telemetry). Self-service writes audit identically: portal punches log `attendance_event` rows inside `recordPunch`'s transaction (`CalculateAttendanceJob` dispatched post-commit), portal correction submits log `attendance_correction`, and the four admin punch endpoints commit event + audit atomically.

## Validation & error handling

- **422** — non-pending correction approve/reject; STATUS_OVERRIDE missing `requested_status` (at submit via `required_if`, at approve for legacy rows); empty rejection reason (client guard + server `required`); `to_date < from_date` on generate/export/recalculate; invalid enums; radius outside 10–10,000; bad tenant FKs.
- **404** — portal calls when the user has no linked `Employee` row; device heartbeat on unknown id.
- **401** — `device.auth` on `api/devices/events`: missing `X-Device-Key`, invalid key, or inactive device; ingest failures report `rejected` counts + error strings per event.
- **Per-event rejection (200 with counts)** — sync events with a bad `client_signature`, unparseable/future/>31-day-old `client_timestamp`, or missing employee reject individually into `attendance_offline_queue` (`REJECTED` + `rejection_reason`); device events likewise reject with an error string.
- **Silent** — dashboard fetch failure zeroes the cards; anomaly-inspection failures are `report()`ed only (punches never block).

## Cross-page effects

| Page | Effect |
|---|---|
| **Shifts** | the engine's entire schedule input — see [shifts.md](shifts.md); assignment/instance changes reshape every recalculated day |
| **Leave Management** | approved leave covering a date scores `ON_LEAVE` and trumps all punch logic (one-directional, on recalc) |
| **Employees** | punches/summaries/timesheets are per-employee; `status='active'` gates bulk recalc and timesheet generation; employee delete cascades every attendance row |
| **Holidays→Engine** | holiday + recurring month/day matching marks `HOLIDAY` — adding a holiday retroactively only takes effect on the next recalc |
| **Weekly Plan / Deliveries** | none — field execution and punch attendance are parallel truths |
| **Payroll/Payslips** | none — `EXPORTED` timesheets are a status flag, not an integration; no worked-hours→payslip path exists |
| **Portal** | `MyAttendance`/`MyClockWidget`/`MyCorrections` consume `api/self/attendance/*`; every self punch feeds the same event table admins see |
| **Audit Trail** | `attendance_event`, `attendance_correction`, `holiday`, `shift` modules |
| **Queue worker** | `CalculateAttendanceJob` relies on the every-minute `queue:work` schedule — no daemon needed, but a stopped scheduler freezes daily summaries |

## What this page does not do

- No real-time calculation — statuses settle nightly or per-job; no "recalculate" button anywhere in the UI.
- No edit/delete of events or daily rows (approval status is the only mutable daily field).
- No payslip coupling, no per-employee generate picker.
- No NFC/PIN_PAD ingest, no API-key rotation UI.
- No notifications anywhere (approvals and exceptions notify nobody).

## Findings & gaps

None open.
