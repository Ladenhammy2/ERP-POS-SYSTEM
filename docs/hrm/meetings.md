# Meetings

**Module:** HRM — Planning & Tasks
**Sidebar key:** `meetings` (HRM → Planning & Tasks → Meetings)
**Permission gate:** `meetings.manage` (sidebar); verb-mapped granular codes
**Primary API:** `api/meetings`, `api/self/meetings`
**Frontend:** `resources/js/modules/hrmbot/meetings/`
**Backend:** `app/Http/Controllers/HRMbot/MeetingController.php`, `EmployeeSelfServiceController::meetings`, `app/Console/Commands/SendMeetingRemindersCommand.php`

---

## Purpose & Scope

The Meetings page is the **central scheduling and tracking hub for company meetings** — physical, virtual, or hybrid. It schedules meetings against staff users (not employees), manages an attendee list with invitations and automated reminders, tracks each meeting through a scheduler-driven lifecycle (scheduled → started → completed), and feeds the shared HRM Calendar page.

### In scope

- The **list page** — 4 view tabs with live counts, all columns, filters, export
- The **create/edit form** — scheduling fields, type-conditional location/link rules, the attendee picker and invitation fan-out
- The **View page** — full detail, join link, attendee list with RSVP badges
- The **notification machinery** — invite on creation, 1-hour and 30-minute reminders, started and completed notifications, per-company timezone
- The **`meetings:send-reminders` scheduler** — the hidden state machine that auto-starts and auto-completes meetings
- The **self-service feed** (`api/self/meetings`) — what attendees and organizers see
- The **Calendar integration** — meetings are the timed blocks on the Calendar page

### Out of scope

- **The Calendar page** — meetings render there as read-only blocks (`calendar.md`); this doc covers the management surface
- **Employee self-service screens** — `api/self/meetings` is documented as a feed, not a page doc
- **Minutes, recordings, agendas-as-attachments** — `agenda` and `notes` are plain text; no files, minutes workflow, or action items
- **Room/resource booking** — `location` is free text; no resource calendar or conflict detection

---

## Navigation

- **Sidebar:** HRM → Planning & Tasks → **Meetings** (`key: 'meetings'`), gated on `meetings.manage`.
- **`meetings`** → `MeetingPage` (list); **`meetings.add`/`meetings.edit`** → `MeetingFormPage`; **`meetings.view`** → `MeetingViewPage`.

---

## Permissions

Fail-closed, verb-mapped (`@meetings` → `meetings.{view,create,edit,delete}` per HTTP verb):

| Code | Surface |
|---|---|
| `meetings.manage` | sidebar link |
| `meetings.view` | `GET api/meetings`, `/{id}` |
| `meetings.create` | Add Meeting button, `POST` |
| `meetings.edit` | Edit row action, `PUT`, **and all four lifecycle transitions** (`postpone`, `resume`, `cancel`, `complete`) — row menu + View page buttons |
| `meetings.delete` | Delete row action, `DELETE` |

Self-service endpoints (`api/self/meetings`, `/{id}`, `/{id}/rsvp`) are unmapped — any authenticated user sees meetings they organize or attend, and attendees respond to their own invitations.

---

## Company & Branch Scope

`meetings` is `BelongsToCompany` + branch-scoped (`branchScopeIncludesSharedRows() = false`). Two extra company guards run beyond the global scope:

- **`organizer_user_id`** must be a member of the **current company** (`TenantRule::companyUser()` in validation **and** `validateOrganizerCompany`) — 422 otherwise. It is **nullable + `nullOnDelete`**: deleting the user leaves their meetings intact with a NULL organizer (visible to admins and remaining attendees; `organizer?.name` renders as `—`).
- **`attendee_ids.*`** is validated by `TenantRule::companyUser()` — out-of-company ids are **rejected with a visible 422**, not silently dropped; branch-only users (members via `branch_user`) are accepted.

`meeting_user` is the attendee pivot: `UNIQUE(meeting_id, user_id)`, `rsvp_status` (pending/accepted/declined), `notified_at`, and four notification-sent timestamps.

---

## List page — view tabs

`MeetingPage` — `DataTable` on `api/meetings` (default sort `meeting_date` desc, secondary `start_time` asc) with four tabs fed by the `counts` aggregate:

| Tab | Filter sent | Server-side meaning |
|---|---|---|
| **All Meetings** | none | every status |
| **Upcoming** | `view=upcoming` | `status=scheduled` AND `meeting_date ≥ today` |
| **Completed** | `view=completed` | `status=completed` |
| **Cancelled** | `view=cancelled` | `status=cancelled` |

**Postponed meetings have no tab** — and "Upcoming" excludes them (they're not `scheduled`), so a postponed meeting sits only under All until edited back to scheduled. `view=postponed` isn't even a server match arm — it falls to `default => null`.

### Table columns

| Column | Source |
|---|---|
| **Title** | title + truncated description preview (title column, sortable) |
| **Date** | `formatDateWithDay(meeting_date)` over `formatWallTime(start_time) – formatWallTime(end_time)` |
| **Type** | `TypeBadge` — physical / virtual / hybrid |
| **Organizer** | `organizer.name` (user, not employee) |
| **Location / Link** | virtual → clickable `meeting_link`; otherwise `location` text |
| **Status** | `StatusBadge` — scheduled/started/completed/cancelled/postponed |

- **Search:** title, description, location.
- **Filters:** status (4 options — **no `started`**), type (3), organizer (`USER_FILTER` → `organizer_user_id`).
- **Hidden params:** `from`/`to` on `meeting_date`, `organizer_user_id`.
- **Export:** Title, Date, Time (`start - end`), Type, Organizer, Location (link for virtual), Status.

### Row actions

View → `.view` (writes a `viewed` audit row), Edit (`meetings.edit`), Delete (`meetings.delete`, DeleteConfirmation — hard delete, attendees cascade via pivot FK). Plus the four **lifecycle actions** (`meetings.edit`), status-gated per row:

| Action | Visible for | Effect |
|---|---|---|
| **Postpone** | `scheduled` | status → `postponed` — parks the meeting out of the auto-start pipeline and the Upcoming tab |
| **Resume** | `postponed` | status → `scheduled` — rejoins the pipeline; **422 if the scheduled time has already passed** (edit the date first, then resume) |
| **Mark Completed** | `scheduled`, `started`, `postponed` | status → `completed`, stamps `completed_at` — manual end when the scheduler hasn't caught up or the meeting ended early |
| **Cancel Meeting** | `scheduled`, `started`, `postponed` | confirmation modal → status → `cancelled`, stamps `cancelled_at` — terminal |

Each transition is a `POST api/meetings/{id}/{action}` endpoint — `status` is **not** writable through `POST`/`PUT` at all (see the form section).

---

## Create / Edit form (`meetings.add` / `.edit`)

`MeetingFormPage` → `MeetingForm`; `POST`/`PUT api/meetings`.

| Field | Rule |
|---|---|
| **Title** * | required, ≤ 255 |
| Description, Agenda, Notes | optional text — `agenda` exists only as a text field |
| **Meeting Date** * | `DateChooser`; combined date+start must be **in the future** — client `alert()` and server 422. **On update the check applies only when `meeting_date`/`start_time` actually change** — a past meeting can still be corrected (title, notes, attendees) as long as its schedule is left alone or moved to a future slot |
| **Start / End Time** * | `H:i`; `end_time` must be `after:start_time` |
| **Type** | physical (default) / virtual / hybrid |
| **Status** | **read-only display** — new meetings are always created `scheduled`; the form can no longer write `status` at all (server ignores it). Transitions happen only through the dedicated lifecycle endpoints (row menu / View page buttons) so the scheduler's `scheduled`/`started` pipeline can't be bypassed |
| **Location** | **required when type=physical** (422 otherwise); shown as "(for in-person attendees)" on hybrid |
| **Meeting Link** | `url`, ≤ 1000; **required when type=virtual**; "(for remote attendees)" on hybrid |
| **Organizer** * | `api/users/search` + `/lookup` — **users**, not employees; must belong to the current company |
| **Attendees** | same user picker, chip list with remove; each must be a company user — out-of-company ids silently dropped. Helper text: "Selected attendees will receive an in-app and email notification." |
| attendee dedup | pivot `UNIQUE(meeting_id, user_id)`; ids are `sync`ed — removing a chip drops the pivot row |

### Notification fan-out

- **Create:** every selected attendee gets `MeetingScheduledNotification` (database + mail) and `notified_at` stamped on the pivot.
- **Update:** **newly added** attendees get the invite; **pre-existing** attendees get the **"Meeting Updated"** variant — but only when an attendee-visible field actually changed (`title`, `description`, `agenda`, `meeting_date`, `start_time`, `end_time`, `type`, `location`, `meeting_link`, `organizer_user_id`, `notes`; `updated_by`-only saves don't notify). Times are normalized to `H:i:s` before comparison so a re-submitted `'H:i'` doesn't read as a change.
- **Lifecycle transitions:** postpone/resume/cancel/complete notify **all attendees + the organizer** with `changeType` variants (`postponed`, `resumed`, `cancelled`, `completed` — the manual complete reuses the scheduler's completed copy). Sends happen **after** the transaction commits; the `notified_at` pivot stamp is written inside it.
- The **organizer is never auto-added** as an attendee — they're a separate role.

---

## View page (`meetings.view`)

`MeetingViewPage` — header (title + status badge), description/agenda/notes blocks, the date-time-organizer-type rows, a clickable **Join** link for virtual/hybrid meetings, and the **Attendees card**: each attendee with their `rsvp_status` badge when it's not `pending` (accepted → green, declined → red). The header also renders the **lifecycle buttons** — Postpone / Resume / Mark Completed / Cancel Meeting and Edit — gated on `meetings.edit` and the current status (same rules as the row menu).

---

## The scheduler: `meetings:send-reminders`

Registered in `routes/console.php` — `->everyFiveMinutes()`. Runs per company in each **company's configured timezone**:

| Stage | Trigger | Effect |
|---|---|---|
| **1h reminder** | `meeting_date + start_time − 1h` inside window, `status=scheduled`, `reminder_1h_sent_at` null | reminder notification (variant `1h`) to every attendee; pivot stamped |
| **30m reminder** | same at −30m, `reminder_30m_sent_at` null | reminder notification (variant `30m`) |
| **Auto-start** | start_time reached, `status=scheduled` | `status → started`; **started notification to attendees AND organizer**; `started_notification_sent_at` stamped |
| **Auto-complete** | end_time reached, `status ∈ {scheduled, started}` | `status → completed`, `completed_at` stamped; **completed notification to attendees AND organizer** |

Notes on the machinery:

- `status` is a **plain string column** — `started` is written only by this command; `POST`/`PUT` validation accepts no `status` field at all, so the only non-scheduler writes are the four lifecycle endpoints (postpone/resume/cancel/complete), all `meetings.edit`-gated.
- Only `scheduled`/`started` meetings auto-advance — postponed meetings stay parked until the explicit **Resume** action returns them to `scheduled` (and resume is refused once the scheduled time has passed — the meeting must be edited to a future slot first).
- Reminders go to attendees only; started/completed go to attendees **and** the organizer.
- If the queue worker or scheduler is down, meetings silently sit at `scheduled` past their times — the UI has no catch-up.

---

## Self-service feed (`api/self/meetings`)

- `GET api/self/meetings` — meetings where the user is **organizer OR attendee**, ordered `meeting_date desc, start_time`; optional `status`/`from`/`to` filters. Drives the portal My Meetings view (and feeds the employee calendar variant).
- `GET api/self/meetings/{id}` — same visibility rule; 404 otherwise. The response adds **`my_attendance`** — the caller's own `meeting_user` pivot (`rsvp_status`, notification timestamps), which drives the portal's RSVP card.
- **`POST api/self/meetings/{id}/rsvp`** — attendees respond to their invitation: `rsvp_status` ∈ `accepted`/`declined`; re-submitting flips an earlier response. **403** when the caller is not on the attendee list (organizers have no pivot row), **422** on `cancelled`/`completed` meetings (the portal hides the buttons for those statuses anyway). The **Your Response** card on `MyMeetingViewPage` renders Accept/Decline buttons for `scheduled`/`postponed`/`started` meetings, highlighted for the current response.

---

## Validation & error handling

| Cause | Result |
|---|---|
| Start datetime in the past (create/update) | client `alert()` + 422 with `meeting_date`/`start_time` errors |
| `end_time ≤ start_time` | 422 `after:start_time` |
| Virtual without `meeting_link` / physical without `location` | 422 type-specific messages |
| Organizer not in current company | 422 "The selected organizer is not assigned to the current company." |
| Out-of-company attendee ids | 422 per-element (`attendee_ids.N`) — `TenantRule::companyUser()` is the gate; nothing is silently dropped |
| Past meeting edited **without** changing `meeting_date`/`start_time` | allowed — the future-time rule applies only when the schedule moves |
| Invalid `meeting_link` (not a URL, > 1000 chars) | 422 |
| `status` field in a create/update payload | **ignored** — transitions use the dedicated endpoints only |
| Lifecycle endpoint on a terminal row (`completed`/`cancelled`) | 422 "cannot be cancelled / marked completed" |
| `postpone` on a non-`scheduled` row / `resume` on a non-`postponed` row | 422 state mismatch |
| `resume` after the scheduled time has passed | 422 — edit to a future slot first |
| RSVP by a non-attendee | 403 "You are not an attendee of this meeting." |
| RSVP on a `cancelled`/`completed` meeting | 422 "Cannot respond to a {status} meeting." |
| Missing granular permission | 403 per verb |
| `GET api/meetings/{id}` | writes a `viewed` audit row |
| `api/self/meetings/{id}` for a non-attendee | 404 |

---

## Cross-page effects

- **Calendar page** — meetings render as timed, status-colored blocks and populate the Upcoming Meetings side list (with Join links for virtual). Every reschedule/cancel changes the calendar on next load — **but the calendar reads only the first 25 meetings** (`calendar.md` finding).
- **Users & Employees** — organizer/attendees are `users` (not `employees`); `organizer_user_id` is **`nullOnDelete`** — deleting a user leaves their meetings standing with a NULL organizer; attendee pivots still `cascadeOnDelete` (removing an attendee user removes just their seat).
- **Notifications** — in-app (`database`) + email for invite/reminder/start/complete; the `notified_at`/`*_sent_at` pivot columns make re-sends idempotent per attendee.
- **Self-service portal** — the `api/self/meetings` feed shows attendees their schedule; auto-started/completed meetings change status there in near-real-time.
- **Audit Trail** — `meeting` module rows on create/view/update/delete, plus `api/self/meetings/{id}/rsvp` — an attendee's accepted/declined flip writes a `meeting` audit row (old/new `rsvp_status`) inside the pivot-update transaction.
- **Activities** — the meeting RSVP endpoint mirrors the activities one (`api/self/activities/{id}/rsvp`); meetings use lowercase `accepted`/`declined` on the `meeting_user` pivot rather than the activities' capacity-managed `Attending`/`Waitlisted`/`Interested`/`Declined` statuses.

---

## What the page does not do

- **No RSVP retract-to-pending** — attendees can flip accepted ↔ declined but cannot return their response to `pending` via the UI.
- **No recurring meetings** — one-shot events only.
- **No meeting-minutes or attachments** — `agenda`/`notes` are plain text.
- **No conflict detection** — overlapping meetings for the same attendees are allowed.
- **No iCal/calendar-export** — the HRM Calendar reads the DB directly.
- **No bulk or per-meeting reminder controls** — the 1h/30m schedule is fixed code.
- **No per-field change notifications** — any attendee-visible change fires the same "Meeting Updated" copy; the message doesn't say *what* changed.
- **No organizer-scoped lifecycle** — any `meetings.edit` holder can postpone/cancel/complete anyone's meeting; the endpoints don't distinguish organizer from admin.
- **Delete has no status restriction** — a live, started meeting can be deleted outright.
- **No `time_format` company setting** — `time` columns render via the shared `formatWallTime` helper at `H:i` (the system convention, same as shift times); it reads `company.time_format` automatically if the setting is ever added.

---

## Findings & gaps

**None open.** _Resolved this pass: `organizer_user_id` → nullable + `nullOnDelete` (was `cascadeOnDelete` — user deletion no longer destroys their meetings); "changed" notifications — update diffs the attendee-visible fields and notifies pre-existing attendees, and every lifecycle transition notifies attendees + organizer (`changeType` variants); past-edit unblocked — the future-time rule applies only when `meeting_date`/`start_time` move; silent attendee drop removed (`TenantRule::companyUser()` 422s visibly; branch-only users now accepted); times routed through the shared `formatWallTime` helper (+ `H:i` normalization in mail/export). All controller mutations also transaction-wrap their write+audit pairs, with notification sends deferred to post-commit._

---

## API reference

| Endpoint | Method | Permission | Purpose |
|---|---|---|---|
| `api/meetings` | GET | `meetings.view` | list + `counts`; `search`, `status`, `type`, `organizer_user_id`, `from`/`to`, `view` (upcoming/completed/cancelled), `export=csv` |
| `api/meetings` | POST | `meetings.create` | create + attendee sync + invite notifications |
| `api/meetings/{id}` | GET | `meetings.view` | detail (logs `viewed`) |
| `api/meetings/{id}` | PUT | `meetings.edit` | update + resync attendees (notifies new only); `status` field ignored |
| `api/meetings/{id}` | DELETE | `meetings.delete` | hard delete (pivots cascade) |
| `api/meetings/{id}/postpone` | POST | `meetings.edit` | `scheduled` → `postponed` |
| `api/meetings/{id}/resume` | POST | `meetings.edit` | `postponed` → `scheduled`; 422 if the scheduled time has passed |
| `api/meetings/{id}/cancel` | POST | `meetings.edit` | non-terminal → `cancelled`, stamps `cancelled_at` |
| `api/meetings/{id}/complete` | POST | `meetings.edit` | non-terminal → `completed`, stamps `completed_at` |
| `api/self/meetings` | GET | authenticated | meetings where user is organizer or attendee |
| `api/self/meetings/{id}` | GET | authenticated | own-meeting detail + `my_attendance` pivot |
| `api/self/meetings/{id}/rsvp` | POST | authenticated | attendee RSVP — `accepted`/`declined` |
| `meetings:send-reminders` | artisan (every 5 min) | — | reminders + auto start/complete + notifications |
