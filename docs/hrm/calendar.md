# Calendar

**Module:** HRM — Attendance & Leave
**Sidebar key:** `calendar` (HRM → Attendance & Leave → Calendar)
**Permission gate:** `calendar.view` (sidebar) — opens the page **and** both read feeds
**Primary API:** `api/leave-requests`, `api/meetings`
**Frontend:** `resources/js/components/shared/LeaveCalendar.jsx` (rendered from `Dashboard.jsx`)
**Backend:** `app/Http/Controllers/HRMbot/LeaveRequestController.php`, `MeetingController.php`

---

## Purpose & Scope

The Calendar page is a **read-only visual overview of who is on leave and what meetings are scheduled**. It renders a FullCalendar month/week/day grid colored by status, flanked by two "upcoming" sidebar lists, so HR staff can spot staffing gaps and meeting collisions at a glance.

### In scope

- The month/week/day calendar grid — leave requests as all-day bars, meetings as timed blocks
- The **Upcoming Leave** and **Upcoming Meetings** side lists (next 6 items each)
- The color legend and what each status color means
- Data loading — view-windowed fetching that follows navigation, and per-feed error surfacing
- Permission behavior — `calendar.view` opens the page and both read feeds

### Out of scope

- **Creating, editing, or deciding leave requests** — done on the Leave Management page (`leave-management.md`); the calendar only displays them
- **Scheduling or managing meetings** — done on the Meetings page; the calendar only displays them
- **Employee self-service calendar** (`MyCalendar.jsx`, `portal_calendar` key) — a separate portal page reading `api/self/*`, not documented here
- **Event details** — clicking a calendar event does nothing (`eventClick` is deliberately `preventDefault`'d); there is no popup or drill-down
- **Holidays, shifts, and attendance** — none of these render on this calendar despite living in the same nav section

---

## Navigation

- **Sidebar:** HRM → Attendance & Leave → **Calendar** (`key: 'calendar'`), visible with `calendar.view`.
- Renders `LeaveCalendar` configured as `fetchUrl='api/leave-requests'`, `meetingFetchUrl='api/meetings'`, `showEmployee=true`, titled "Leave & Meeting Calendar".

---

## Permissions

Fail-closed — and the gate now matches the data:

| Surface | Code | What it opens |
|---|---|---|
| Sidebar link | `calendar.view` | The page — and, via ROUTE_MAP, both read feeds below |
| `GET api/leave-requests` (list, show, analytics) | `leave.view` **or** `calendar.view` | Leave data on the grid + side list |
| `GET api/meetings` (list, show) | `meetings.view` **or** `calendar.view` | Meeting data on the grid + side list |

There is **no `api/calendar` endpoint** — the calendar composes the two module indexes, and the ROUTE_MAP's method-specific GET entries accept `calendar.view` as an alternate code. A user granted `calendar.view` alone sees the fully populated page; write operations on either resource still require the module codes (`leave.request`/`leave.manage`, `meetings.create`/`meetings.edit`/`meetings.delete`).

A user holding `calendar.view` **plus** one module's `.view` sees both feeds too — the OR is per endpoint. Only a failed fetch (403 beyond these codes, or network) produces an empty feed — and that now renders an amber banner naming the failing feed instead of silently looking empty.

---

## Company & Branch Scope

Both feeds pass through `BranchScope::applyContext` and their models' `BelongsToCompany` scopes:

- **Leave requests** are company + branch scoped (shared NULL rows included) — restricted users see their permitted branches' leave plus company-level rows.
- **Meetings** are company-scoped; branch restriction applies per the Meeting model's scope.
- The page sends only date-window parameters — scoping is entirely server-side.

---

## Layout

```
Leave & Meeting Calendar
┌─────────────────────────────────────────────┬──────────────────┐
│  FullCalendar grid (3/4 width)              │ Upcoming Leave   │
│  prev/next/today · Month/Week/Day           │ (next 6)         │
│  · leave = all-day bars                     ├──────────────────┤
│  · meetings = timed blocks                  │ Upcoming         │
│  ── status color legend ──                  │ Meetings (next 6)│
└─────────────────────────────────────────────┴──────────────────┘
```

### Calendar grid

- **Views:** Month (`dayGridMonth`, default), Week, Day (`timeGrid`, 00:00–24:00 slots) — toolbar: `prev,next today` | title | view switcher.
- **Week starts Sunday** (`firstDay=0`). Day cells show max **4 events** + a "+N more" link; day/date numbers are clickable (`navLinks`) and drill into the Day view.
- **Leave events** — all-day bars titled `"{Employee Name} - {Leave Type}"`. End date is `end_date + 1` because FullCalendar all-day ends are exclusive — so a Mon–Fri leave correctly fills Mon through Fri. **All statuses render** — pending, approved, rejected, and cancelled — colored per the legend.
- **Meeting events** — timed blocks titled `"📹 {title}"` spanning `start_time`–`end_time` on `meeting_date`. All five statuses render, including cancelled/postponed. Meetings missing `start_time`/`end_time` are skipped rather than rendered malformed.
- **No interaction:** `editable=false`, `selectable=false`, `eventClick` prevented — events are display-only; there is no click-through to the leave request or meeting.

### Status colors

| Leave | Color | | Meeting | Color |
|---|---|---|---|---|
| approved | purple `#8b5cf6` | | scheduled | blue `#3b82f6` |
| pending | amber `#f59e0b` | | started | cyan `#06b6d4` |
| rejected | red `#ef4444` | | completed | green `#22c55e` |
| cancelled | slate `#64748b` | | postponed | amber `#f59e0b` |
| | | | cancelled | red `#ef4444` |

The legend under the grid lists all four leave colors and — when the meetings feed is enabled — all five meeting colors.

### Side lists

**Upcoming Leave** (card, scrollable, max 6): requests that will actually happen — `end_date ≥ today`, excluding `rejected` and `cancelled` — sorted by start date ascending. Each card shows leave type, status pill, employee name, `start_date → end_date` in the **configured date format**, and `total_days` to one decimal.

**Upcoming Meetings** (card, scrollable, max 6): meetings with `status ∈ {scheduled, started, postponed}` and `meeting_date ≥ today`, sorted by date then start time. Each card shows title, status pill, organizer name, `date · start – end` — the date in the configured format, times as stored wall-clock `H:i` (meeting times are company-time `time` columns, consistent with the Meetings page) — and a **Join meeting** link for virtual meetings with a `meeting_link`.

---

## Data flow

The two feeds are fetched in **two complementary windows**, merged client-side by id:

| Window | Params | Purpose |
|---|---|---|
| On mount | `from_date=today` (leave) / `from=today` (meetings) | Fills the Upcoming lists — everything ending on/after today, independent of the grid's position |
| On every `datesSet` (initial render + navigation + view switch) | `from_date`/`to_date` (leave) / `from`/`to` (meetings) = the visible range | Fills the grid for the range the user is actually looking at |

- `fetchAllPages` walks every pagination page (`per_page=200`, bounded batches), so no 25-row ceiling exists — a busy company's full month loads completely.
- The backend filters are overlap filters (`end_date ≥ from`, `start_date ≤ to`), so a leave spanning a month boundary still renders; the FullCalendar-exclusive end is pulled back one day before querying.
- Rows merge by id — previously visited ranges stay cached client-side, so navigating back is instant and duplicate rows can't accumulate.
- No polling — data refreshes on mount and on navigation only.
- The portal `api/self/leave-requests` endpoint accepts the same optional `from_date`/`to_date` window (it returns the employee's own rows non-paginated); `api/self/meetings` already supports `from`/`to`.

---

## Validation & error handling

Failures are surfaced per feed — a problem can no longer masquerade as an empty calendar:

| Cause | Result |
|---|---|
| `api/leave-requests` 403 (no `leave.view`/`calendar.view`) | Leave feed empties + amber banner: *"Leave: You don't have permission to view this data."* |
| `api/meetings` 403 (no `meetings.view`/`calendar.view`) | Meetings feed empties + banner naming the meetings feed |
| Network/500 on either | Same banner, *"Couldn't be loaded — check your connection and refresh."* |
| Side list with a failed feed | The card shows the same inline error instead of "No upcoming …" |
| Loading | `Loading calendar…` placeholder in the grid; `Loading...` in both lists |
| Meeting missing `start_time`/`end_time` | Event is skipped — not rendered malformed |

Each feed is independent: one failing leaves the other fully functional.

---

## Cross-page effects

The page is a pure consumer — nothing written here propagates anywhere:

- **Leave Management → Calendar** — approving/rejecting/submitting/cancelling a request changes what renders on next fetch (a rejected request recolors red; a cancelled one turns slate and drops out of the Upcoming list). Employee name changes flow into event titles.
- **Meetings → Calendar** — creating/rescheduling/cancelling a meeting recolors or removes its block; virtual meetings surface a Join link in the side list.
- **Employees → Calendar** — `showEmployee` titles resolve `employee.first_name/last_name`; deleted employees' requests disappear with the cascade.
- **Portal (`MyCalendar`)** — the same shared component with different props (`api/self/leave-requests` + `api/self/meetings`, no employee names); everything described here applies there.

---

## What the page does not do

- **No actions** — cannot create, approve, reschedule, or open anything; every affordance is display-only.
- **No filtering** — no employee/department/type/status filters despite both endpoints supporting them.
- **No holidays/shifts/attendance** — despite the nav section, only leave + meetings render.
- **No export, print, or iCal feed**.

---

## Findings & gaps

None open — the page's permissions, pagination, formatting, and rejected-leave visibility all behave as documented.

---

## API reference

| Endpoint | Method | Permission | Purpose |
|---|---|---|---|
| `api/leave-requests` | GET | `leave.view` or `calendar.view` | leave list — calendar sends `from_date`/`to_date` + pagination |
| `api/meetings` | GET | `meetings.view` or `calendar.view` | meeting list — calendar sends `from`/`to` + pagination |

Both also accept `search` and `status` filters — the calendar doesn't send them.
