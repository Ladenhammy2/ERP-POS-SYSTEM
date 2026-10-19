# The Inbox — Core Bell & Notifications Page

The **user-facing** inbox. It lives in core — the shared `notifications`
table, `/api/notifications/*` endpoints, header bell and full page exist
with or without the Notifications module. The module's `in_app` channel is
just one writer; the meetings feature (and anything calling Laravel's
`notify()`) writes here too.

Page keys: nav "Notifications" (`accountItems`, `notifications.view`,
core-seeded) → `NotificationsPage`. The header bell is always rendered —
no permission gate on the icon itself.

## API — `app/Http/Controllers/NotificationController`

All routes `web`+`auth`, scoped to `Auth::user()->notifications()` — a user
can only ever touch their own rows.

| Endpoint | Behavior |
|---|---|
| `GET /api/notifications` | Paginated (default 20). Filters: `status`=read\|unread (`read_at` null/not-null), `type`=meeting\|general (`data->meeting_date` present?), `search` on `type`/`data.title`/`data.message`. Sortable `created_at` (default desc), `read_at`/`status`, `type`. Response merges `unread_count` (separate `unreadNotifications()` count). Rows map to `{id, type, data, read_at, created_at}`. |
| `POST /api/notifications/{id}/read` | Own-row 404 check → `markAsRead`. |
| `POST /api/notifications/{id}/unread` | Own-row 404 check → `markAsUnread`. |
| `POST /api/notifications/read-all` | `unreadNotifications->markAsRead()` — bulk. |
| `DELETE /api/notifications/{id}` | Own-row 404 check, then **the security guard**: `data.security` flagged rows → `422 Security alerts cannot be deleted — they form part of the audit trail.` Otherwise deletes. |

## Security-flagged rows

`InAppChannel` copies the log payload into the notification `data` —
`security=true` lands on rows for `security_alert` and
`completed_sale_edited`. Delete refuses with 422 so a compromised account
cannot erase evidence of its own alerts. The flag travels with the payload;
any writer that sets `data.security` gets the same protection.

`manual`/`sent_by` payloads from manual sends render `[Sent by X]` inside
the stored message body (baked in at InAppChannel write time).

## Header bell (`Header.jsx`)

- Polls `GET api/notifications` every **30s** + on
  `app:notifications-refresh` / `app:notifications-open` window events
  (fired by the Capacitor push bridge on arrival/tap).
- Badge shows `unread_count` (`9+` cap); dropdown lists the first page's
  rows — unread get an indigo dot, `data.meeting_date` rows get a video icon.
- Click → marks read + opens the meetings view for `data.meeting_id` rows.
- "Mark all read" → `read-all`.
- Silent-fail on errors — the bell never toasts.

## Notifications page (`NotificationsPage.jsx`)

Full shared `DataTable` on `api/notifications` (server-side, default sort
`created_at desc`, page size 20):

- **Columns**: Notification (icon + bold-when-unread title + 3-line message
  preview; meeting rows get a date/time/organizer/location/join-link grid),
  Type (Meeting/General pill — `data.meeting_date`), Status
  (Unread/Read pill), Received (`created_at` datetime).
- **Filters**: Type, Status. **Search** hits type/title/message.
- **Row actions**: View (modal), View Meeting (only `data.meeting_id` +
  `onNavigateToMeeting` wired), Mark as Read/Unread (shown contextually),
  Delete (confirm dialog).
- **Title prefixing**: `data.is_reminder` rows render `Starting in 30 min:`/
  `Starting in 1 hour:`/`Reminder:` prefixes.
- **Toolbar**: "Mark all read" appears only when `unread_count > 0`.
- **View modal**: title + timestamp + type + status, message body, and —
  when `data.items` exists (e.g. low-stock alerts) — a scrollable items
  table (#/Product/In Stock/Reorder Level). Meeting blocks repeat the
  date/time/organizer/location/link grid. Footer offers View Meeting +
  Mark as Read.
- Delete errors surface the server's message (`error.response.data.message`
  with a generic fallback) — the 422 "part of the audit trail" explanation
  reaches the user for security-flagged rows.

## Scoping

- **User-scoped, not company-scoped** — `notifications` has no
  `company_id`; a multi-company user sees every company's alerts in one
  inbox (each row's `data` carries its own context). Deliberate: the inbox
  follows the person, not the tenant session. See **N10**.
- `EnforceUserScope`/company middleware don't apply — routes sit under
  `web`+`auth` only; ownership is enforced by the `user->notifications()`
  relation on every endpoint.

## Permissions

- Nav item requires `notifications.view` (core `PermissionSeeder` —
  "Access the notifications page").
- The endpoints themselves require only auth — the data is the user's own;
  `notifications.view` gates the page link, not the API.
- Deleting a security-flagged row is blocked for everyone including admins.

## Findings & gaps

- Resolved **N11** — the delete catch now surfaces the server 422
  ("Security alerts cannot be deleted — they form part of the audit
  trail") instead of a generic toast.
- **N10 (info)** — inbox is user-global across companies; a cross-tenant
  user sees other tenants' alert titles/figures. By design, but worth
  knowing when one person serves two companies.
- Info — `type` is binary (meeting vs general by `data->meeting_date`);
  module-written rows all land as "general" regardless of trigger.
- Info — `read-all` is a collection `markAsRead` (single UPDATE on the
  unread set) — cheap even for large inboxes.
