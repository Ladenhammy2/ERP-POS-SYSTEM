# Activities

Employee-engagement event management — company activities and events with RSVP, capacity and waitlists, QR ticket check-in, media galleries, post-event feedback, and a badges/points gamification layer. The richest module in HRM after Attendance: two top-level tabs, six status sub-tabs, and a seven-tab per-activity workspace.

- **Sidebar:** HRM → Engagement → **Activities** (`key: 'activities'`, permission `activities.manage`)
- **Route key:** `activities` → `ActivitiesTabbedPage`; `activities.add` / `activities.edit` / `activities.view` route to `ActivityFormPage` / `ActivityViewPage`
- **Frontend:** `resources/js/modules/hrmbot/activities/` — pages (`ActivitiesTabbedPage`, `ActivityPage`, `ActivityFormPage`, `ActivityViewPage`, `ActivityBadgesPage`), components (`ActivityForm`, `ActivityTable`, `ActivityCheckIn`, `activityConstants`)
- **Backend:** `ActivityController`, `ActivityParticipantController`, `ActivityMediaController`, `ActivityFeedbackController`, `ActivityBadgeController` (`app/Http/Controllers/HRMbot/`)
- **Scheduler:** `SendActivityRemindersCommand` — `activities:send-reminders`, every 5 minutes (`routes/console.php`)
- **Portal:** `resources/js/modules/portal/MyActivities.jsx` + `MyActivityViewPage.jsx`
- **Models:** `Activity`, `ActivityParticipant`, `ActivityMedia`, `ActivityFeedback`, `ActivityBadge`, `ActivityUserBadge`

## Purpose & scope

**In scope:** authoring activity/event records; publishing them to a targeted audience (which auto-creates participant rows + notifications); collecting RSVPs with automatic capacity-based waitlisting; checking attendees in by QR ticket or manually; hosting a per-activity media gallery; collecting rated feedback; awarding badges and engagement points; and module analytics.

**Out of scope:** calendar rendering (activities do **not** appear on the Calendar page), payroll/financial posting (budget/cost fields are informational only — no journals), and meeting management (a separate module).

## Page structure — two top tabs

`ActivitiesTabbedPage` renders a shell ("Activities — Track activities and manage badges") with two tabs:

1. **All Activities** → `ActivityPage` (the events workspace below)
2. **Badge Management** → `ActivityBadgesPage` (badge definitions CRUD)

## Tab 1 — All Activities (`ActivityPage`)

### Status sub-tabs

Six sub-tabs driven by the `view` query param, each with a live count badge from the response `counts` block:

| Tab | `view` param | Server filter |
|---|---|---|
| All | *(none)* | No status filter |
| Drafts | `draft` | `status = Draft` |
| Upcoming | `upcoming` | `status IN (Published, Draft)` AND `start_datetime >= now` — note drafts are counted as "upcoming" |
| Ongoing | `ongoing` | `status = Ongoing` **or** a `Published` activity whose `start <= now <= end` window is live |
| Completed | `completed` | `status = Completed` |
| Cancelled | `cancelled` | `status = Cancelled` |

`Published` has no dedicated tab — published-but-future activities live under **Upcoming** (mixed with drafts), published-and-in-window under **Ongoing**.

### Table (`ActivityTable`)

Shared `DataTable`, server-paginated 25/page, default sort `start_datetime` desc.

| Column | Sortable | Content |
|---|---|---|
| Title | yes | Title, with the description truncated underneath |
| Category | yes | Colored icon pill — TeamBuilding/Wellness/CSR/Social/Workshop/Training |
| Date & Time | yes | Formatted date on line 1, `start – end` times on line 2 (configured formats) |
| Location | yes | InPerson/Virtual/Hybrid with map-pin/monitor/globe icon |
| Participants | no | `attending count / max_capacity` (`∞` when unlimited) — counts only `rsvp_status = Attending` |
| Status | yes | Status pill (Draft/Published/Ongoing/Completed/Cancelled) |
| Actions | — | View → view page, Edit → form page, Delete → `DeleteConfirmation` dialog |

- **Search:** title, description, and `venue_address_or_link`.
- **Filters:** `BRANCH_FILTER`, Category, Location, Status, and Organizer (shared `USER_FILTER` repurposed to `organizer_user_id`).
- **Hidden params the API accepts but the UI doesn't expose:** `from`/`to` start-date range.
- **Export:** CSV `activities` — Title, Category, Start, End, Location Type, Participants (attending count), Status.
- **Delete** is unrestricted by status — deleting a Published activity with RSVPs, media, and feedback destroys all of it via FK cascades; the media **files** are removed from the `public` disk post-commit too (not just their rows).

### Create / Edit form (`ActivityFormPage` → `ActivityForm`)

Full-page form in four sections. Server validation in `ActivityController::validateActivity`.

**Basic Information**

| Field | Rules |
|---|---|
| Activity Title | required, max 255 |
| Category | required select, 6 enum values; default `TeamBuilding` |
| Status | **read-only display on edit** — not a form field; `POST`/`PUT` ignore `status` entirely (creates are always `Draft`, transitions go through Publish/Cancel endpoints) |
| Description | free text, no sanitization |

**Date, Time & Location**

| Field | Rules |
|---|---|
| Start Date & Time | required `datetime-local` — no future-date rule; past activities can be created |
| End Date & Time | required, `after:start_datetime` |
| Location Type | InPerson/Virtual/Hybrid; default InPerson — **decorative**: a Virtual activity is not required to have a link, nor an InPerson one an address |
| RSVP Deadline | optional `datetime-local` — **stored but never enforced** (RSVPs are accepted after it) |
| Venue Address / Meeting Link | single free-text field for both |

**Capacity & Budget**

| Field | Rules |
|---|---|
| Max Capacity | integer ≥ 1, empty = unlimited — drives waitlisting (below) |
| Organizer | `AsyncSelect` on `api/users/search`, company-user validated — a label only; grants no management rights |
| Budget / Budget (Secondary) | numeric ≥ 0 — primary/secondary currency pair, display only |
| Actual Cost / (Secondary) | numeric ≥ 0 — manual post-event entry |

**Target Audience**

- **Target Departments** — toggle-pill multi-select fed by `api/departments/search` (active departments only, 30/search, 250ms debounce). Stored as `target_audience.departments` JSON; each id is server-validated as an existing department **in the session company** (`TenantRule::exists('departments')` — a foreign-company id 422s). On publish it narrows the audience within the activity's company (below).
- **Target Locations** — free-text comma-separated labels stored as `target_audience.locations` — **informational metadata only**: displayed on the View page's Target Audience card but does **not** filter the publish audience (labels aren't tied to `branches`/a location table).

### Activity View page (`ActivityViewPage`) — seven tabs

Header: back button, title + status pill, category + location chips, plus two actions:

- **Publish** — shown only while `Draft`; flips to Published and runs the notification fan-out (below).
- **Cancel** — shown while Draft/Published/Ongoing; `confirm()` prompt → `status = Cancelled` (server blocks on Completed/Cancelled with 422).

**① Overview** — description card; details grid (start/end, capacity, RSVP deadline, organizer, venue); budget card (primary/secondary budget + actual cost, currency-formatted — note `actual_cost_2` is collected but not displayed); **Target Audience card** (department chips resolved server-side from `target_audience.departments` — "Everyone in the company" when empty; free-text location labels shown as informational chips); quick-stats card (Attending / Waitlisted counts, media items, feedback count).

**② Participants** — when a waitlisted row exists, a banner shows the count + a **"Promote next"** button (`promote-waitlist`) for manual backfill (e.g. after a capacity raise). Table of all participant rows ordered server-side `Attending → Interested → Waitlisted → Declined` (ANSI `CASE` ordering — portable SQL): Name, Department, RSVP pill, Attendance (Present/Absent/"Pending" for NULL), Check-in Time, Plus Ones, **Ticket** (first 12 chars of `ticket_hash`; click copies the full code for manual verification — `—` when the RSVP holds no ticket). Read-only — the admin `updateRsvp` endpoint exists but has **no UI**.

**③ Media** — gallery grid: image thumbs / playable videos / document placeholders, caption + uploader name, hover-reveal delete. Upload via file input (image/video/pdf/doc/docx accepted client-side; server allows more document types); `media_type` is auto-inferred from the file's MIME prefix. All uploads are **auto-approved** — the `is_approved` flag and approve endpoint are dead weight.

**④ Feedback** — three summary cards (average rating, total responses, 5→1 star distribution bars) over a list of rated comments showing `Anonymous` for `is_anonymous` entries. Read-only for admins; feedback is submitted from the portal. Anonymity is enforced server-side too — `user_id`/`user` are stripped from serialized rows for anonymous feedback, so the admin API itself doesn't leak the author.

**⑤ Check-in** (`ActivityCheckIn`) — three KPIs (Checked In / Total Expected / Rate, where Expected = Attending + Interested), then:

- **QR Scanner** — "Start Scanning" lazily imports `html5-qrcode`, opens the rear camera, and POSTs any decoded text as `ticket_hash`. Server: 404 invalid ticket, 422 already-checked-in, else `attendance_status = Present` + `check_in_time` + 20 engagement points. Scanner stops after each scan.
- **Manual Check-in** — Attending/Interested participants with a per-row "Check In" button → `manual-check-in` (`activities.manage`), same result.
- **Recent Check-ins** — last 10 successful scans, name + time.

**⑥ Badges** (`activities.badges.manage` — the tab is hidden without it) — badge picker (`api/activity-badges/search`, 250ms debounce). Clicking a badge calls `award-badge` which grants it to **all Present participants** (deduped by `user+badge+activity`, all inserts + the audit row in one transaction) — the "award to selected users" `user_ids` variant exists in the API but is unused by the UI.

**⑦ Analytics** — ⚠ shows **module-wide** analytics (`api/activities/analytics` with no activity id): total activities/participants/present/attendance-rate KPIs, by-category bars, participation-by-department bars. Not per-activity, despite sitting inside one activity's view.

## Tab 2 — Badge Management (`ActivityBadgesPage`)

Visible to `activities.view` holders **read-only** and to `activities.badges.manage` holders in full — `GET api/activity-badges` is open to both codes while every write stays on the manage grant.

`DataTable` over `api/activity-badges` (default sort name asc): Badge (icon + name + description), Criteria (`type ≥ threshold` or —), Awarded (`user_badges_count`, sortable). Search covers name+description; CSV export available.

Inline create/edit form (`activities.badges.manage` only — hidden otherwise): **Name** (required), **Icon Name** (free text, e.g. "Award" — a label only, the UI always renders the same Award icon), **Description**, **Criteria Type** (participation_count / feedback_count / media_count / organizer_count / perfect_attendance), **Threshold**. ⚠ **Criteria is stored but inert** — nothing auto-evaluates it; badges are only ever awarded manually via the view-page tab.

## Lifecycle

```
Draft ──Publish──► Published ──(scheduler: start arrived)──► Ongoing ──(scheduler: end passed)──► Completed
  │                   │                                          ▲
  │                   └──(end already passed)→ Completed ─────────┘  (skips Ongoing entirely)
  │
  └──Cancel──► Cancelled ◄──Cancel──   (from Draft/Published/Ongoing)
```

- **Publish** (`activities.edit`): requires `Draft` (422 otherwise). Inside one transaction: flips to Published, creates a participant row per targeted user (`rsvp_status = Interested`, a `ticket_hash`, `notified_at`), and writes the audit row; `ActivityPublishedNotification` (database + mail) sends **post-commit**. **Audience scope:** users belonging to the activity's company via `company_user` **or** a `branch_user` row in that company (same membership semantics as `TenantRule::companyUser` — branch-only users are included); `target_audience.departments` narrows that pool to `users.department_id` — an **empty** department list means every company member, not every user globally. `target_audience.locations` does not affect the fan-out (informational only). Users who already hold a participant row are skipped (the `unique(activity_id, user_id)` key backs it).
- **Start** (`activities:send-reminders`, every 5 min, per-company timezone): `Published` with `start_datetime <= now` and `end_datetime > now` → `Ongoing`. A published activity whose end has *already* passed when the scheduler runs goes straight to Completed (it never flashes Ongoing). Until the next tick, an in-window Published activity still reads "Published" — the Ongoing tab's filter already counts it as ongoing either way.
- **Complete** (`activities:send-reminders`, every 5 min, per-company timezone): `Published|Ongoing` with `end_datetime < now` → `Completed`. No notification on completion.
- **Cancel** (`activities.manage`): allowed from anything except Completed/Cancelled (422). Cancelling does not notify participants.

## RSVP, capacity & waitlist

- `POST api/activities/{id}/rsvp` (self) and `api/self/activities/{id}/rsvp` (portal): `rsvp_status` ∈ Attending/Declined/Waitlisted/Interested, plus `dietary_or_special_notes` and `plus_ones` (0–5) — the portal UI sends only the status; notes/plus-ones are API-only fields. **Both self-RSVP endpoints 422 unless the activity is `Published`/`Ongoing`** — Draft, Completed, and Cancelled activities reject RSVPs at the API, not just in the list.
- Creates the participant row if absent (`unique(activity_id, user_id)` under the hood). Attending past `max_capacity` **silently downgrades to Waitlisted** — same toast either way.
- **Ticket lifecycle:** a `ticket_hash` exists iff `rsvp_status` ∈ {Interested, Attending} — generated at publish (Interested) and on demand, preserved while the status keeps it, and **cleared on Declined or Waitlisted** so a stale QR can't scan past capacity or a declined seat; flipping back regenerates a fresh hash. Check-in validates the hash only — it does not re-check RSVP.
- **Waitlist backfill:** whenever a participant leaves `Attending` (self-RSVP on either endpoint, or an admin `updateRsvp` flip), `Activity::promoteNextWaitlisted()` promotes the oldest `Waitlisted` row to Attending with a fresh ticket — the just-demoted participant is excluded so an Attending→Waitlisted demotion can't instantly re-take its own seat. **Raising `max_capacity` on update** backfills too — `PUT api/activities/{id}` loops promotion post-commit until full or the waitlist empties (only on Published/Ongoing activities). Every promoted user gets `ActivityPublishedNotification` (`promoted` variant: "You're off the waitlist") with their ticket code.
- `PUT api/activity-participants/{p}/rsvp` (admin, `activities.manage`): sets any RSVP status with **no capacity check** — can overfill Attending; applies the same ticket lifecycle and backfill; has no UI. RSVP writes, ticket-hash mutation, waitlist promotion, and their audit rows all commit in one transaction; promotion notifications send post-commit.
- `POST api/activities/{id}/promote-waitlist` (`activities.manage`): manual promotion of the oldest waitlisted row (404 none waitlisted, 422 still full) — a recovery lever for seats that predate auto-backfill or after non-RSVP changes. A **"Promote next"** button on the Participants tab calls it (visible whenever a waitlisted row exists **and** the user holds `activities.manage`), and the promoted user is notified with their ticket post-commit; the promotion + audit row commit atomically.

## Badges & engagement points

Points accumulate: +10 RSVP-Attending, +20 check-in (QR or manual), +5 media upload, +5 feedback. Every award lands in the **`activity_user_points` wallet** — one row per `(user_id, activity_id)` (`unique` key), written by an atomic upsert (`INSERT … ON DUPLICATE KEY points = points + X`) via the shared `Concerns\AwardsActivityPoints` trait in all five point-awarding controllers — so concurrent awards can't double or lose points, and no badge row is required for points to count. A user's **total points** (`api/self/activity-badges`, `api/activity-badges/my-badges`) = wallet points + `engagement_points` stamped on badge-award rows (bonus points granted with a manual badge).

## Scheduler — `activities:send-reminders` (every 5 min)

Per active company, in the company timezone:

- **24h reminder** — to `Attending` participants of Published/Ongoing activities starting within 24h; guarded by `reminder_sent_at` (sent once).
- **1h reminder** — same targeting within 1h, guarded by `reminder_1h_sent_at` — each participant receives **exactly one** of each reminder type.
- **Auto-start** — flips `Published` activities whose `start_datetime` has arrived to `Ongoing` (skipped when `end_datetime` already passed — those complete directly).
- **Auto-complete** — flips past-end Published/Ongoing to Completed (counted as "notifications sent" in the command output — cosmetic mislabel).
- Reminders reuse `ActivityPublishedNotification` with `isReminder`/`reminderType` — database + mail channels. Publish and reminder mails include the participant's **ticket code** (`ticketHash` is passed per-recipient and added to the mail body + database payload).

## Self-service portal (`MyActivities` / `MyActivityViewPage`)

- `GET api/self/activities` — Published/Ongoing/Completed activities (all of them, not only ones the user was invited to), each with the caller's own participant row embedded.
- `GET api/self/activities/{id}` — full detail incl. all participants, approved media, feedback + `my_participant`/`my_feedback`. Scoped to the same `Published/Ongoing/Completed` statuses as the list — deep links to Draft/Cancelled activities 404.
- `api/self/activities/{id}/rsvp|feedback|media` — status-gated writes: RSVP only on `Published`/`Ongoing` (422 otherwise), feedback only on `Completed`, media only on `Published`/`Ongoing`. Feedback is **one per user** — named or anonymous: `user_id` is always stored on the row (so the duplicate check and the +5 points apply to the real submitter); `is_anonymous` controls display, and anonymous rows serialize with `user_id`/`user` stripped on every read endpoint.
- `GET api/self/activity-badges` — the caller's badges + total points (wallet + badge-award bonus) + unique badge count.
- The portal view page offers RSVP buttons, the feedback star form, and media upload. **QR ticket card:** whenever the caller's participant row holds a `ticket_hash` (i.e. RSVP ∈ Interested/Attending), the view renders a scannable `QRCodeSVG` plus the raw 64-char code for manual verification — the ticket the admin-side scanner reads. It disappears when the RSVP drops the ticket (Declined/Waitlisted).

## Permissions

| Endpoint | Method | Permission |
|---|---|---|
| `api/activities` | GET | `activities.view` (via `@activities` map) |
| `api/activities` | POST | `activities.create` |
| `api/activities/{id}` | GET / PUT / DELETE | `activities.view` / `.edit` / `.delete` |
| `api/activities/analytics` | GET | `activities.view` |
| `api/activities/{id}/publish` | POST | `activities.edit` |
| `api/activities/{id}/check-in` | POST | `activities.edit` **or** `activities.check_in` (dedicated door-staff grant; `activities.manage` satisfies it via expansion) |
| `api/activities/{id}/cancel`, `/manual-check-in`, `/promote-waitlist` | POST | `activities.manage` |
| `api/activities/{id}/participants` | GET | inherits `api/activities` → `activities.view` |
| `api/activities/{id}/rsvp` | POST | `activities.view` — self-RSVP writes the caller's own participant row, not activity content |
| `api/activities/{id}/media` | GET / POST | `activities.view` / **`activities.manage`** |
| `api/activities/{id}/feedback`, `/feedback/summary` | GET / POST | `activities.view` — feedback is the caller's own row |
| `api/activity-participants/{p}/rsvp` | PUT | `activities.manage` |
| `api/activity-media/{m}` | DELETE, `/approve` | `activities.manage` |
| `api/activity-badges*` | GET | `activities.view` or `activities.badges.manage` |
| `api/activity-badges*` (write verbs) | POST / PUT / DELETE | `activities.badges.manage` |
| `api/activities/{id}/award-badge` | POST | `activities.badges.manage` |
| `api/activity-badges/my-badges` | GET | none (authenticated) |
| `api/self/activities*`, `api/self/activity-badges` | any | none — self-service is open |

Seeded codes: `activities.manage/view/create/edit/delete` + `activities.badges.manage` + `activities.check_in` (door staff — QR scanning without edit rights). The sidebar gates on `activities.manage`, so a user with only `activities.view` can reach the API but sees no menu entry. Write controls are **permission-gated in the UI** matching the server map: Publish on `activities.edit`; the QR scanner on `activities.edit`, `activities.check_in`, or `activities.manage`; Cancel, Promote-next, manual check-in, media upload/delete on `activities.manage`; badge awarding and Badge Management writes on `activities.badges.manage` — the Badge Management tab renders **read-only** for `activities.view` holders (catalog visible, no Add/Edit/Delete), matching the other read-only tab pages.

## Company & branch scope

`Activity` (and all five child models) use `BelongsToCompany` with `branchScopeIncludesSharedRows() = false` — activities are stamped `branch_id = session branch` at creation and are **never shared**: a NULL-branch activity created by an unrestricted admin is invisible to branch-restricted users, and restricted users see only their assigned-branch activities. `BranchScope::applyContext($request)` is called on `index` only — `analytics`, `show`, and the mutations rely on the session scope. Participant/media/feedback rows inherit the parent activity's company + branch. Organizer, creator, and updater are `nullOnDelete` users; deleting an activity **cascades** participants, media rows, feedback, and badge awards, and `destroy()` unlinks the media **files** from the `public` disk post-commit (paths collected pre-delete — a rolled-back transaction can't lose files for rows that survive).

## Validation & error handling

- **422** — `end` not after `start`; enum violations; capacity `min:1`; publish non-draft; cancel Completed/Cancelled; check-in already-Present; waitlist promotion when full; duplicate feedback ("You have already submitted…"); feedback on a non-Completed activity; no eligible participants on badge award; RSVP plus_ones > 5 or on a non-Published/Ongoing activity; media mime/size (>50 MB) violations or upload on a non-Published/Ongoing activity; a `target_audience.departments` id belonging to another company (or a nonexistent department).
- **404** — invalid `ticket_hash` on check-in; participant-not-found on manual check-in; no waitlisted rows to promote; `activityShow` on missing id.
- **403** — fail-closed permission middleware on every admin endpoint.
- **Silent waits** — waitlist downgrade on full capacity returns the same 200 "RSVP updated" toast; form-page load errors surface as toasts; analytics/badge/summary fetch failures are swallowed silently.

## Cross-page effects

- **Employees** — the publish fan-out narrows the company-scoped audience by `users.department_id` (not the employee table); the participants tab displays `user.department`.
- **Departments** — the target-audience picker reads `api/departments/search` (active only); the Analytics tab aggregates participation by department name.
- **Calendar** — activities do **not** appear on the HRM Calendar page (leave + meetings only), despite being dated events.
- **Audit Trail** — `activity` rows on created/updated/deleted/viewed/published/cancelled; `activity_participant` rows on RSVP updates and waitlist promotions (incl. auto-backfill promotions); `activity_media` rows on upload/delete/approve (upload's row+points+audit commit atomically — a failure deletes the uploaded file; delete removes the file **after** the row commit so a rollback keeps its file); `activity_badge` rows on badge CRUD and awards; check-ins audit on the activity with the participant's old/new snapshot. Self-service writes audit too — portal RSVP (participant row + points + promotion in one transaction, notify post-commit), feedback, and media upload write `activity`/`ActivityFeedback`/`ActivityMedia` audit rows inside their transactions; `ticket_hash` is masked (`***`) in every audit snapshot — the audit trail never stores a scannable credential.
- **Notifications** — publish + reminders write `database` notifications and send mail to every targeted/attending user; publish, reminder, and waitlist-promotion mails carry the recipient's ticket code.
- **Portal** — publishes change `api/self/activities` immediately; the whole employee-facing lifecycle (RSVP → ticket → feedback → media → badges) lives there.
- **Scheduler footprint** — `activities:send-reminders` runs every 5 min per active company: reminders (each guarded), auto-start, and auto-complete status transitions.

## What this page does not do

- No per-activity analytics (the Analytics tab is module-wide).
- No admin UI for: editing a participant's RSVP, approving media.
- No RSVP deadline enforcement, no cancel notifications, no attendance→HR link (activity attendance is unrelated to the Attendance module).
- No certificate generation (`certificate_url` is stored, always null) and no badge auto-awarding from criteria.
- No un-cancel / re-publish flow; no per-participant remove.

## Findings & gaps

None open. Known limitations are listed under *What this page does not do* above.
