# HRM Findings & Gaps — Tracker

Every `Findings & gaps` section from the module documentation, collected for fix tracking. 
When a finding is fixed it is removed here (and in the source doc); the corrected behavior stays documented in the module doc itself.
**0 open findings** across 18 modules — every tracked gap is resolved.

## HRM Dashboard (0 findings) — [source](hrm-dashboard.md)

_None open — all previously tracked items were resolved (uniform branch
context, shared-department counts, NULL-branch orphan records, NULL
`pay_date` bucketing, cross-year chart merging, currency label source,
paid-vs-committed totals)._

## Employees (0 findings) — [source](employees.md)

_None open — all previously tracked items were resolved (tenant-scoped
uniqueness on `employee_number`/`email`, editable `user_id` link,
active-only picker semantics, required `currency_1` client-side guard,
`salary_2`↔`currency_2` pairing, `client_request_id` idempotent create,
sort-allowlist fallback, and the sidebar/verb permission convention —
the last two verified as intentional design)._

## Departments (0 findings) — [source](departments.md)

**None open.** Resolved during documentation: delete usage-check (was
silent mass unassignment), head-of-department repointed from `users` to
`employees` (heads no longer need logins), idempotent create, inactive
departments confirmed as pickers-off/name-resolves semantics, and the
label resolvers moved off the audited `show()` onto `/lookup`.

## Payslips (0 findings) — [source](payslips.md)

_None open._ Resolved during this pass: status dropdown could forge
approved/paid (forms are now draft-pinned, transitions only via the
governed endpoints); `gross_salary` percentage base was dead config
(two-pass resolution); currency-mismatched assignments dropped silently
(now reported via `dropped_items` + warnings); regenerate destroyed
manual items (`is_manual` rows survive); paid was terminal and
`cancelled` had no producer (governed `POST …/cancel` + `payslip.cancel`
+ SoD); per-period dedup gap and optional period (`payroll_period_id`
now required on create/edit, update-side dedup added); `show()` audit
noise on edit-load (unaudited `/edit` endpoint); journal posts ran
outside the transaction (now inside — atomic failure flags and real
rollback under `accounting.required`).

## Payroll Periods (0 findings) — [source](payroll-periods.md)

**None open.** Resolved during this pass: `nullOnDelete` (now blocked
for periods with payslips, then replaced by a soft-delete close
workflow that retains rows for historical payslips); no overlap guard
(now rejects overlapping windows with branch-aware semantics);
duplicate names allowed (now unique per company + branch); `show()`
audit noise on picker resolve (unaudited `/lookup` endpoint);
`payroll_period.view` was not seeded (now seeded and used for sidebar
access); company-level periods were invisible to branch users
(`branchScopeIncludesSharedRows()` set to `true`); no soft close
workflow (`deleted_at` soft delete added).

## Allowances (0 findings) — [source](allowances.md)

**None open.** Resolved during the HRM pass: inactive definitions leaked
into pickers; stored-but-inert `is_taxable`/`is_recurring`/recurrence
fields on the definition; assignment mutations unaudited; definition
delete leaving stale draft payslip items; `allowance.assign` gating GET +
`forEmployee`; `allowance.view` unseeded; no `(employee, allowance)`
overlap uniqueness; analytics trend charting `created_at`; currency label
resolve needing `currencies.manage` (now a permission-free
`api/currencies/{code}/lookup`); `forEmployee` silently returning
`{data: []}` for foreign-company employees (now 404).

_Resolved this pass: the `employee_allowance` pivot carried `company_id`/`branch_id` but no `BelongsToCompany` — route-bound `update`/`destroy` resolved foreign-tenant rows (a cross-tenant mutation hole closed by applying the trait with `branchScopeIncludesSharedRows() = false`); `GET api/employee-allowances/{id}` was a registered-but-missing `apiResource` method (now implemented, loading `employee.department` + `allowance`)._

## Deductions (0 findings) — [source](deductions.md)

**None open.** Resolved during the HRM pass: schema asymmetry (inert
`is_recurring`/`is_pretax` flags removed from the definition form);
inactive definitions leaking into pickers (search is active-only by
default); `deduction.assign` gating GET + `forEmployee`; `deduction.view`
unseeded; no `(employee, deduction)` overlap uniqueness; analytics trend
charting `created_at`; `forEmployee` silently returning `{data: []}` for
foreign-company employees (now 404).

_Resolved this pass: same `employee_deduction` pivot hole — no `BelongsToCompany` on route-bound update/destroy (trait applied, shared-rows off); `GET api/employee-deductions/{id}` implemented (`employee.department` + `deduction` loaded)._

## Advance Salary (0 findings) — [source](advance-salary.md)

_None open._ Resolved during this pass: the self-service submit now writes
an `advance_salary` audit row inside the create transaction — the last
unaudited write on the portal path (admins act on pending requests with no
trail of who pushed them). Previously resolved: submission cap re-checked
at approval and 1–12 installment splits; NULL-branch requests are
shared-visible; non-approved rows are deletable; and the View modal
fetches `show()` so the `viewed` audit actually fires.

## Leave Management (0 findings) — [source](leave-management.md)

**None open.** Resolved during the HRM pass: three-deep permission stack
(`leave.view` seeded, sidebar + GETs moved off `.manage`, frontend gates
matched); type delete cascade (blocked while any request — trashed
included — references the type); inert `is_paid`/`is_carry_forward`
(unpaid-leave payslip deductions via `PayslipSyncService`, prior-year
remaining auto-carries); inactive types requestable (active-only
pickers + 422 backstops); calendar-day counting (working-day engine on
shift assignments + holidays); cross-year requests drawing one bucket
(auto-split per year); half days (`day_part` AM/PM); deletes erasing
intent (soft deletes); `approved` terminal (`cancelled` + cancel action
with `used_days` refund and draft-payslip re-sync); self-service creates
unaudited (`created` rows in the creation transaction); zero-allocation
approve (missing balance → 422; balance delete/re-point guarded vs live
requests); branch-owned rows invisible to restricted approvers
(shared-rows ON + `branch_id` stamped from the employee's branch).

_Resolved this pass: `POST api/leave-balances/bulk-allocate` — the
last audit-blind write — now commits one `bulk_allocated` summary row
inside the allocation transaction (`{year, created, skipped}` new
values), so a company-wide run is attributable without flooding the
trail with per-balance rows._

_Resolved this pass: `GET api/leave-balances/{id}` was a registered-but-missing `apiResource` method — implemented (`employee.department` + `leaveType` loaded, tenant-scoped binding)._

## Calendar (0 findings) — [source](calendar.md)

**None open.** Resolved during the HRM pass: `calendar.view` now opens
both read feeds (method-specific ROUTE_MAP entries accept it alongside
`leave.view`/`meetings.view`), feed failures render a per-feed banner
instead of a silent empty page; windowed `datesSet` fetching +
`fetchAllPages` removed the 25-row page-1 ceiling (every navigated range
loads fully, merged by id); side lists use the configured `formatDate`
(wall-clock `H:i` for `time` columns, matching the Meetings page); and
rejected + cancelled leave render on the grid with their own colors
(excluded only from the Upcoming list, which tracks leave that will
actually happen).

## Weekly Plan (0 findings) — [source](weekly-plan.md)

**None open.** Resolved during this pass: admin creates now start at `draft` (submission is a separate step), plan approve/reject is creator-gated for SoD, the overlap check runs inside the create transaction under an employee-row lock, `rejected` is a live resubmittable status, execution progress counts visits instead of days, customer names are real `customers` FKs (`planned_customer_id`/`actual_customer_id` with legacy-string fallback), and the day-group UI generates the full Mon–Sun week.

_Resolved this pass: the View page's Approve/Reject Day buttons rendered for any `pending` day regardless of grants — the page now receives `permissions` and gates both buttons on `weekly_plan.approve` (server already enforced it)._

_Resolved this pass: every self-service plan write is now transaction-scoped and audited — the employee-side controller wrote eleven mutations with zero `AuditLog` rows (the `WeeklyPlanChangeLog` tracked field diffs but carried no actor/IP trail): store, update (both branches), saveDayPlan, saveDayExecution, submitForReview, withdrawSubmission, submitExecution, withdrawExecution, submitDayForApproval, withdrawDaySubmission, and destroy all write `weekly_plan` audit rows inside their business transactions; day-level submits record the day's prior/new `day_status` against the plan subject. A real atomicity bug landed with it: `saveDayExecution` flipped `plan_approved → executing` **outside** the day-writes transaction — the status update now commits or rolls back with them._

## Deliveries (0 findings) — [source](deliveries.md)

_Resolved this pass: admin `submit-approval` endpoint (`delivery.edit`) so admin-created drafts reach the queue; three-code SoD split (`delivery.approve` decision / `delivery.fulfill` transit / `delivery.cancel` exact-match); permission-gated View page; currency `AsyncSelect` + `exists:currencies,code` on all write paths; composite `(company_id, delivery_number)` unique (the company-scoped allocator could genuinely collide across tenants under the global UNIQUE); cancelled deliveries deletable via `delivery.delete`; all controller mutations transaction-wrap their tracking/audit writes._

_Resolved this pass: the employee-side controller had zero `AuditLog`/`DB::transaction` — `Delivery::create` + `DeliveryTracking::create` weren't even atomic together (a tracking-insert failure left an untracked delivery). All five self-service writes (store, update, submit-for-approval, cancel, destroy) now commit delivery + tracking + `delivery` audit row in one transaction. `deliveries.status` and `delivery_trackings.status` converted from free `string` to a DB enum of the eight lifecycle states (migration `2026_12_19_000000`, SQLite no-op) — a typo'd status can no longer silently corrupt the workflow._

## Meetings (0 findings) — [source](meetings.md)

_None open — all previously tracked items were resolved._

_Resolved this pass: dead `Meetings.jsx` deleted; `api/self/meetings/{id}/rsvp` attendee endpoint (`accepted`/`declined`, 403 non-attendee, 422 terminal) + `my_attendance` on the self-show + portal Your-Response card — `rsvp_status` is live; form's status select removed entirely (`status` ignored on POST/PUT, new meetings always `scheduled`) and replaced by four `meetings.edit`-gated lifecycle endpoints — postpone (scheduled only), resume (postponed only, refuses past times → rejoins the auto-start pipeline), cancel/complete (non-terminal, stamp `cancelled_at`/`completed_at`) — exposed as row-menu actions and permission-gated View-page buttons; `organizer_user_id` → nullable + `nullOnDelete`; "changed" notifications (attendee-visible field diff → "Meeting Updated" to pre-existing attendees; transitions notify attendees + organizer); past-edit unblocked when the schedule doesn't move; silent attendee drop removed (`TenantRule::companyUser()` 422s visibly; branch-only users accepted); times via shared `formatWallTime` + `H:i` normalization in mail/export; all mutations transaction-wrap write+audit with sends post-commit._

_Resolved this pass: `api/self/meetings/{id}/rsvp` (the attendee accepted/declined write) was the last unaudited meeting mutation — the pivot update now writes a `meeting` audit row inside a transaction with the old/new `rsvp_status`._

## Documents (0 findings) — [source](documents.md)

_None open — all previously tracked items were resolved._

_Resolved this pass: `document_type_id` FK → `restrictOnDelete` + server-side in-use check (delete 422s while any `employee_documents` reference the type; row menu disables it and the dialog copy points at deactivation — documents/versions/audit/files can never cascade); Missing Required KPI now counts per applicable (employee, type) pair — `applicable_employment_types` NULL = all, `[]` = none, matching the portal — minus distinct applicable employees with an approved doc (also fixes multi-doc double-counting); row actions and detail-page buttons now gated on the granular codes (`document.approve`/`document.reject`/`document.download`, types tab on `document_type.manage`), with `{ns}.manage` ORed in to match server expansion; archive writes a real `archived` status (enum extended) instead of masquerading as `withdrawn` — archived docs also deletable; `expiry_warning_days` now drives the admin expiring tab + KPI + `expiry_status` + portal counts (30d fallback); `stream` no longer writes `viewed` audit rows (deliberate `download` still logs); nav accepts `document.view` OR `document.manage` (array-permission support added to `hasAccess`); all `DocumentController`/`DocumentTypeController` writes transaction-wrap their audit._

_Resolved this pass: `DocumentTypePage` rendered New/Edit/Delete unconditionally — the page now accepts `permissions` and gates all three on `document_type.manage` (the tab itself stays hidden without it; defense-in-depth if reached directly)._

_Resolved this pass: the self-service upload wasn't atomic — both `store` paths wrote `document_versions` + `employee_documents` + `document_audit_logs` loosely after the file was already stored, so a failed insert left an orphaned file on disk and a partially-written row set. Both paths now commit the three writes inside one transaction and delete the stored file when it rolls back (matching the activity-media pattern)._

## Activities (0 findings) — [source](activities.md)

_None open — all previously tracked items were resolved._

_Resolved this pass: publish fan-out is now company-scoped — the audience query requires `company_user` membership OR a `branch_user` row inside the activity's company (`TenantRule::companyUser` semantics, branch-only users included), departments narrow inside that pool, and an empty department list means "every company member" instead of every user in every tenant. `target_audience.departments.*` is validated as departments in the session company. Publish runs status + participants + audit in one transaction with notifications sent post-commit; existing participant rows are skipped. `target_audience.locations` is surfaced as informational chips on the View page's new Target Audience card — free-text labels, deliberately not an audience filter._

_Resolved this pass: ticket delivery end-to-end — the portal view now statically imports `QRCodeSVG` (the lazy module-level import raced rendering and fell back to unscannable text), shows the QR + raw code whenever the participant holds a `ticket_hash`, and publish/reminder mails carry the recipient's ticket code; admin participants table gained a Ticket column with click-to-copy. Ticket validity now follows RSVP — cleared on Declined/Waitlisted (a stale QR can no longer scan past capacity), regenerated on Attending/Interested. 1h reminders are deduped by a new `reminder_1h_sent_at` marker — exactly one of each reminder type per attendee. Engagement points now land in an `activity_user_points` wallet (`unique(user_id, activity_id)` + atomic upsert via the shared `AwardsActivityPoints` trait across all five point-awarding controllers) — points count from the first award, no badge required; displayed totals = wallet + badge-award bonus points._

_Resolved this pass: anonymous feedback stores the real `user_id` (one feedback per user, named or anonymous; the +5 points now apply too) and `is_anonymous` controls display only — `user_id`/`user` are masked on every serialized feedback read via `ActivityFeedback::maskIfAnonymous()` so the admin API itself can't leak the author. The form's Status select is removed (read-only display on edit) and `status` dropped from `validateActivity` — creates are always `Draft`, transitions go through the Publish/Cancel endpoints; `Ongoing` is now unreachable. The dead `Activities.jsx` "under construction" stub is deleted._

_Resolved this pass: waitlist auto-backfill — any RSVP flip away from Attending (self RSVP on both endpoints + admin `updateRsvp`) calls `Activity::promoteNextWaitlisted()`, which promotes the oldest Waitlisted row to Attending with a fresh ticket, excluding the just-demoted participant so a demotion can't re-take its own seat; the promoted user gets a "You're off the waitlist" notification carrying the ticket code. Manual `promote-waitlist` now notifies too and got a "Promote next" button on the Participants tab. Self-service writes are status-gated — RSVP and media 422 unless `Published`/`Ongoing`, feedback 422 unless `Completed` (mirroring the portal UI), and `activityShow` scopes to the list's statuses so Draft/Cancelled deep-links 404._

_Resolved this pass: `Ongoing` is live — the scheduler auto-starts `Published` activities when `start_datetime` arrives (activities already past `end_datetime` complete directly without flashing Ongoing); raising `max_capacity` on update backfills the waitlist post-commit until full; participants ordering is portable ANSI `CASE` instead of MySQL `FIELD()`; deleting an activity unlinks its media files from the `public` disk post-commit (paths collected pre-delete)._

_Resolved this pass: admin `PUT api/activity-participants/{p}/rsvp` moved from `activities.view` to `activities.manage` — a write was reachable on a view grant (mutated any participant's RSVP, ticket hash, and triggered waitlist promotion). **Every mutation is now transactional + audited** — RSVP updates and promotions (incl. auto-backfill) write `activity_participant` rows with promotion notifications sent post-commit; badge CRUD and the multi-row award write `activity_badge` rows; media upload/delete/approve write `activity_media` rows (upload deletes the file on rollback, destroy removes it after commit); QR + manual check-in audit on the activity with the participant's old/new snapshot. Dead bindings fixed: `api/activity-badges` routes declare `{activity_badge}` but the controller bound `$badge` — update/destroy silently inserted-or-nooped until the signature was renamed; `GET api/activity-badges/{id}` (registered but unimplemented) now exists. UI gating: Publish/QR-scanner on `activities.edit`, Cancel/Promote/manual-check-in/media write on `activities.manage`, badge tabs + award on `activities.badges.manage` — the Badges tab and Badge Management tab hide entirely without the code._

_Resolved this pass: permission labels fixed — `POST api/activities/{x}/rsvp` and `POST …/feedback` (self-service writes to the caller's own rows) no longer derive `activities.create`; they require only `activities.view`. QR `check-in` accepts the new dedicated `activities.check_in` grant alongside `activities.edit` — door staff no longer need activity-edit rights (`activities.manage` satisfies it via {ns}.manage expansion; code seeded). `GET api/activity-badges` opens to `activities.view` + the manage code, and the Badge Management tab now renders read-only for view holders like the other read-only tabs. Self-service activity writes are audited — `api/self` RSVP (participant row + points + waitlist promotion in one transaction, notify post-commit), feedback, and media upload (file deleted on rollback); admin feedback `store` wrapped the same way. `ticket_hash` is masked (`***`) in every audit snapshot — a scannable credential no longer sits in the audit trail._

## Shifts (0 findings) — [source](shifts.md)

_Resolved this pass: instances reconcile — `resolveShiftInstance` updates an existing row's `shift_definition_id`/`scheduled_start`/`scheduled_end`/`grace_deadline` when the current assignment/definition no longer matches, so recalculation re-scores against the live schedule (and a bigger latent fix landed with it: punches are never stamped `shift_instance_id`, so the engine's event query moved to the instance's scheduled window ±120 min — shifted employees were previously scoring zero events → ABSENT every recalc). Definition delete is now a **soft delete** (`deleted_at`; assignments/instances keep their FK target, relations load `withTrashed`), and `is_active` finally gates: engine assignment resolution requires active+live, `search` defaults to active-only (`include_inactive=1` for filters), and the assignment form 422s an inactive/deleted pick server-side. Assignment create/update/delete now write `shift_assignment` audit rows inside the business transaction with old/new snapshots._

_Resolved this pass: `attendance.view` reads both tabs — `GET` on `api/shift-definitions`/`api/shift-assignments` accepts `attendance.view` alongside the manage codes (assignment managers can also resolve shift labels), while POST/PUT/DELETE stay on the manage grants; both **Add** buttons and the row actions are gated on the manage codes. NEGATIVE recording keeps presumed-`PRESENT` but punches now *measure* — `late_minutes`/`early_leave_minutes`/`overtime_minutes` fill from real events, and a no-punch day records `worked = scheduled` (the method's premise). `day_of_week` int became `days_of_week` JSON (migration backfills single values into one-element arrays; NULL still means every day) — the form offers a Mon–Sun chip multi-select, the engine uses `orWhereJsonContains`, `WorkingDayService` (leave counting + unpaid-leave proration) checks `in_array`, and a `[]` selection normalizes back to NULL. Shift start/end render via `formatWallTime` and assignment dates via `formatDate`._

_Resolved this pass: `GET api/shift-assignments/{id}` implemented (was a registered-but-missing `apiResource` method); and the **dead route binding** is fixed — `{shift_assignment}` never bound `EmployeeShiftAssignment $employeeShiftAssignment` by name, so PUT silently inserted a duplicate row and DELETE no-oped while returning success._

## Attendance (0 findings) — [source](attendance.md)

_Resolved this pass: both services are live — `AnomalyDetector::inspect` runs on every `AttendanceEvent` create (model hook: DUPLICATE_PUNCH 60 s, RAPID_LOCATION_CHANGE impossible-travel, GEO_VIOLATION via `GeofenceValidator` with company-scoped fences + matched-location backfill) and `inspectDay` runs from the engine (MISSING_CLOCK_IN/OUT, LATE_ARRIVAL, EARLY_LEAVE, LONG_BREAK vs `break_duration_minutes`, OUTSIDE_SCHEDULE ±120 min), deduped per employee/type/day so resolved rows stay resolved. Timestamps are honest — sync writes `event_time = client_timestamp` and device ingest honors `punch_time`/`timestamp`/`event_time`/`device_timestamp`, both gated by `PunchTimestampPolicy` (≤5 min future, ≤31 days old); `client_signature` is now verified (HMAC-SHA256 over `employee|type|timestamp|timezone` keyed on `APP_KEY`) with rejections logged to `attendance_offline_queue` (`signature_verified`, `rejection_reason`). `STATUS_OVERRIDE` carries `requested_status` (required on submit, 422 on approve for legacy rows) — the engine stamps the latest approved value as the daily status on every recalc. Timesheet export streams a real CSV (LOCKED→EXPORTED flip + audit row in one transaction, `X-Exported-Count`/`X-Marked-Exported` headers); generation skips LOCKED/EXPORTED rows and reports `generated`/`skipped` counts + names._

_Resolved this pass: the dead surfaces are live — `ClockWidget.jsx` deleted (it duplicated the portal's `MyClockWidget`) and replaced by `AdminPunchModal`, a "Punch for Employee" button on the Daily tab driving the admin clock endpoints (`attendance.manage`, `source=MANUAL`). A new **Sync Queue** tab reads `attendance_offline_queue` via `api/attendance/offline-queue` (`attendance.sync`, employee/status/signature filters + CSV). `MISSED_PUNCH` is written by the engine whenever a CLOCK_IN lands without a CLOCK_OUT. Daily `approval_status` has a real lifecycle — `PUT api/attendance/daily/{id}` (`attendance.manage`, APPROVED/REJECTED/PENDING + audit row, row actions on the Daily tab) and recalculation resets changed verdicts to PENDING. `device.auth` is bound to `api/devices/events` (CSRF-exempt; `X-Device-Key` header for hardware → 401 on missing/invalid/inactive, session callers still need `attendance.device.ingest`), the ingestor scopes employees to the device's company and writes `source` from the device type — RFID→`RFID` (enum widened). `HolidayController::show` exists. Admin clock endpoints moved from `attendance.self.clock` to `attendance.manage` — a self-code holder can no longer punch for arbitrary employees._

_Resolved this pass: `mySummary`'s `is_clocked_in`/`on_break` now compare the latest in/out pair within the **company-local day** (`companies.timezone`, matching the activity/meeting schedulers) — a second CLOCK_IN after a CLOCK_OUT still reads "in", and a stale open punch from a previous day can't pin the state across date boundaries. All four self-punch endpoints dispatch `CalculateAttendanceJob` for the event's own date through a shared `recordPunch` helper — portal-only workforces no longer wait for the 01:00 job. `attendance:recalculate` now computes each company's local *yesterday* from `companies.timezone` (explicit `--date` still applies one window to all companies) instead of one server-timezone yesterday for everyone._

_Resolved this pass: `attendance.view` is reachable end-to-end — the nav item accepts the OR-list of attendance read/manage codes (Sidebar learned array-permission `some()` semantics, which also repaired the previously-invisible Documents nav item); all 12 tabs carry per-tab read codes with stale-`activeTab` snap-back; `GET` on holidays/locations/devices accepts `attendance.view` alongside the manage codes. **Audit + transaction coverage completed** — location CRUD, device CRUD/regenerate-key (`api_key` masked in audit values), exception resolve/ignore (now guarded: non-OPEN rows 422, preserving resolver/timestamp), and timesheet generate/lock/unlock all write audit rows inside their business transactions (heartbeat stays unaudited telemetry). **A family of dead route bindings fixed:** explicit `{id}` params paired with typed-model signatures never bound — exceptions show/resolve/ignore, corrections show/approve/reject, timesheets lock/unlock, events show, and daily show were writing to fresh empty models or returning empty payloads; params renamed to match signatures (`{attendanceException}`, `{attendanceCorrection}`, `{attendanceTimesheet}`, `{attendanceEvent}`, `{attendanceDaily}`), plus `{location}` for the locations `apiResource` and `{attendanceDevice}` for heartbeat. `GET api/attendance/locations/{id}` implemented (missing `apiResource` method)._

_Resolved this pass: the last unaudited writes closed — all four admin punch endpoints (clock-in/out, break start/end) now commit event + `attendance_event` audit in one transaction (they audited but weren't atomic), the self `recordPunch` helper audits every portal punch the same way (`CalculateAttendanceJob` dispatched post-commit), and `api/self/attendance/corrections` writes an `attendance_correction` audit row inside its create transaction._

## Reports & Audit Trail (0 findings) — [source](reports.md)

_Resolved this pass: the Reports tab strip is now permission-filtered — each tab maps to its own `reports.X` code (`reports.manage` sees all), the page opens on the first permitted tab, a `reports.view`-only user gets an explicit no-access notice instead of dead loaders, and failed fetches surface error banners on all six report pages instead of console-swallowed 403s + skeletons forever. Mixed-currency sums are gone — allowance/deduction aggregates group by `COALESCE(assignment.currency_code, type.currency_code)` (KPI totals, by-type `assigned_by_currency`, dept × currency rows, per-currency charts, per-currency top-10 with rank), and salary-distribution top earners rank per currency with no cross-currency numeric comparison._

_Resolved this pass: every payslip-derived surface now demands `paid`/`approved` — the salary-distribution monthly cost trend, both allowance/deduction monthly trend lines, and both payslip-execution tables no longer count draft payslip items. The C1/C2 pick rule is uniform — dominant currency by net pay (charts picks within the current year, summary and department-cost all-time), so KPI headers and chart labels follow one rule instead of diverging on alphabetical order._

_Resolved this pass: the salary-distribution date pickers are honestly labeled **"Hired between"** (a cohort slice on `date_of_hire`, no longer masquerading as a period filter) and the all-employees table surfaces a sortable Hired column so the filter's effect is visible. `AuditLog.branchScopeIncludesSharedRows` flipped to `true` — branch-restricted viewers now see `branch_id NULL` company-level events (auth, console, queue) while branch-stamped rows stay restricted; audit-coverage gaps remain tracked in each module's own doc._

_Resolved this pass: the payslip-details Totals Banner now reads a `totals` sibling on the paginated response — per-currency `SUM`s over the full filtered set (search + dates, all pages) instead of summing the 25 rendered rows (which also fixed the banner labeling all rows with the first row's currency). The weekly-plan monthly line carries all six statuses + total like the dept bar and pie. Leave `Total Requests` counts every status (a Cancelled KPI card was added). `notes` now renders as a truncated hover-tooltip column on both assignment tables._
