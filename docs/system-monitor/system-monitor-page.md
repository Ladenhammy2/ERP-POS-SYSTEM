# System Monitor Page

**Sidebar:** System Monitor (module section) · **Permission:** `system_monitor.view`
(read) · `system_monitor.manage` additionally unlocks *Force logout* on sessions
and *Ack / Resolve* on alerts.

One screen, five tabs, auto-refreshing — no websockets; the page polls so it
works on any host that already serves the app.

## Header controls

| Control | Behavior |
|---|---|
| Company picker | Superadmin only — narrows every panel to one tenant (all companies by default) |
| Branch picker | Scoped to the company context; "All branches" default. Restricted (branch-assigned) viewers never get the picker — their accessible branches are enforced server-side |
| Auto-refresh | Off / 5 / 10 / 15 / 30 / 60 s — applies to the KPI row **and** the open tab's table |
| Refresh | Manual reload of overview + charts |
| Updated … | Timestamp of the last successful overview fetch |

Polling pauses while the browser tab is hidden (`document.hidden`) — a hidden
monitor does not keep refreshing sessions on the server.

## Summary cards

| Card | Source | Notes |
|---|---|---|
| Online Users | `sessions.last_activity` inside `active_window_seconds` (5 min) | distinct users, scope-filtered |
| Open Registers | `pos_registers.status = OPEN` | the "active shifts" equivalent |
| Sales / min | `sales` COMPLETED, last 5 min ÷ 5 | velocity indicator |
| Revenue Today | `sales` COMPLETED, `sale_date` today | formatted in default currency + precision |
| Terminals Online | OPEN registers whose cashier has a live session | shown as `online / open` |
| Open Alerts | `sm_system_alerts.status = open` | includes server-level (company NULL) alerts |

## Server Resources panel

| Row | Source | Fallback |
|---|---|---|
| CPU load | `sys_getloadavg()` → 1m/5m/15m | `n/a` on Windows |
| Memory | `/proc/meminfo` used/total % | `n/a` on Windows |
| Disk | `disk_total/free_space(base_path())` | always available |
| DB size · connections | `information_schema.TABLES`, `SHOW GLOBAL STATUS` | account-scoped on shared hosting |
| Queue pending / failed | `jobs`, `failed_jobs` counts | — |
| Avg API response | sampled `TrackRequestMetrics` aggregate (1 in `response_sample_rate` requests) | `n/a` until first sampled request |
| Runtime | PHP / Laravel / `APP_ENV` versions | — |

## Trends chart

Reads `sm_system_metrics` (written by `system-monitor:collect` each minute):
one server series (CPU 1m, RAM %, Disk %) plus one activity series
(active sessions, online users, sales/min). With no collector running yet
the panel shows an honest empty state instead of a flat zero line.

## Tab: Online Users

One row per live session (sessions + `sm_user_presence` left-join).

| Column | Source |
|---|---|
| User | name + email |
| Role | role display name |
| Company / Branch | resolved at pulse time |
| Login | `first_seen_at` of the presence row (else `users.last_login_at`) |
| Last activity | relative ("12s ago"); tooltip = formatted timestamp |
| Current page | nav key last pulsed (`pos.sales`, `employee`, …) |
| IP / Device | IP + parsed browser/OS label |
| Status | **active** (≤5 min) · **idle** (5–15 min) — older rows drop off entirely |

**Force logout** (`manage` only): deletes the `sessions` row + presence row
inside a transaction that also writes `audit_logs action=session_revoked`.
Accepts presence id or session id, so even a never-pulsed session is
revocable. Company admins can only revoke sessions inside their own company.

## Tab: Terminals

POS registers as terminals: **online** = OPEN + cashier session live,
**idle** = OPEN + stale session, **offline** = closed. Columns: register,
status, cashier, branch/company, opened-at, cashier-last-seen, shift totals
(sales, expected cash — formatted in default currency), variance.

## Tab: Activity Feed

`audit_logs` paged server-side (`useServerTable` + `DataTable`): time, user,
module badge, action badge (amber = sensitive), subject/description,
company, IP. Filters: module, **Sensitive actions only**, free-text search
over description/subject/user. Auto-refreshes with the page interval.

## Tab: Alerts

`sm_system_alerts` paged server-side. Columns: severity (info/warning/
critical), rule key, message + company, triggered-at, status (open /
acknowledged / resolved + ack-by). `manage` unlocks inline **Ack** and
**Resolve**; both are transaction-scoped with an audit row
(`alert_acknowledged` / `alert_resolved`).

## Tab: Security

Four panels on one response:

- **Authentication events** — `audit_logs` rows where action ∈ login /
  login_failed / login_denied / login_new_device / login_new_ip /
  account_locked / logout / password_changed / password_reset / impersonate /
  session_revoked / ip_blocked / ip_unbanned (server-paged, searchable).
- **Locked / failing accounts** — users with `failed_login_count > 0` or
  `locked_until` in the future.
- **Failed logins by IP (last hour)** — `login_failed` + `login_denied`
  grouped by IP; ≥5 attempts highlights red (brute-force cluster signal).
  `manage` gets a **Ban** button on each row — it posts to
  `POST …/blocked-ips` with the offender's address.
- **Blocked IPs** — the active blocklist: address, attributed company,
  reason, source (`auto`/`manual`), who created it, expiry. `manage` lifts
  a block inline (`DELETE …/blocked-ips/{id}`).

### Device trust (new-device / unusual-location alerts)

A `Login`-event listener (`Listeners\DetectNewDevice`) compares every
successful sign-in to `sm_known_devices`:

- The device signature is **normalized** — `sha1("browser|os")`, e.g.
  `Chrome on Windows` — not the raw user agent, so a browser auto-update
  is not a "new device". Two different laptops running the same browser
  family and OS share a signature (documented limitation — real device
  fingerprinting would need a client-side probe).
- A user's **first-ever login records the baseline silently**; from then
  on an unknown signature raises `login_new_device` (warning) and a
  never-seen **network** raises `login_new_ip` (info). Both write an
  `auth` audit row (which the SecurityAlertMap bridge turns into a
  `security_alert` notification) plus a dedupe-keyed row in
  `sm_system_alerts` (`u{id}:d:{hash}` / `u{id}:net:{network}` — repeats
  refresh, not stack).
- Deactivated accounts and impersonated sessions are skipped; the whole
  listener is try/catch'd so detection can never break sign-in.

**"Unusual location" is judged per network, not per IP.** Without GeoIP,
location is approximated from the address — but carriers rotate phones
through large address pools and routers renew leases, so exact-IP
matching alerted constantly. Instead:

- Every network a user has signed in from is remembered in
  `sm_known_networks` — the IP collapsed to its IPv4 `/16` or IPv6 `/48`
  (`device_trust.ipv4_prefix` / `ipv6_prefix`). A phone alternating
  office Wi-Fi and mobile data alerts **at most once per network**, then
  never again for either.
- **Phones (Android/iOS) don't raise network alerts by default**
  (`device_trust.mobile_ip_alerts = false`) — they change networks all
  day. Their networks are still recorded, so switching it on later
  doesn't flood. New-*device* alerts still fire for phones.
- `device_trust.ip_alerts = false` turns network alerts off entirely.
- The migration that created `sm_known_networks` back-filled each user's
  already-known IP, so the deploy itself doesn't trigger alerts. A user's
  first recorded network is a silent baseline too.
- Device and network rows idle `device_trust.retention_days` (90) are
  pruned — the next login re-baselines silently.

### IP blocking (auto-ban + manual blocklist)

`sm_blocked_ips` is a persistent, box-wide blocklist enforced by the
`BlockBannedIp` middleware — the provider **prepends** it to the `web`
group and inserts it before `AuthenticatesRequests` in Laravel's
middleware-priority list, so a banned address gets a flat **403 before
authentication, session work, or any controller code runs**. The hot path
is a cached set lookup (60 s TTL, busted on every ban/revoke; a cache or
DB outage fails open rather than locking everyone out).

Two ways an address lands on the list:

- **Automatic** — every minute the collector groups `login_failed` /
  `login_denied` audit rows by source IP over `ip_blocking.window_minutes`
  (10); ≥ `ban_threshold` (20) rows bans the IP for `ban_minutes` (30;
  0 = permanent). Because a banned IP can no longer reach `/api/login`
  its burst stops growing — the ban simply expires unless the attack
  resumes after release (which re-bans at the next collector run). The
  ban carries the company id of the audit rows it punished; stuffing
  runs against unknown emails produce company-less rows whose ban is
  still enforced box-wide (the `ip_blocked` alert row reaches the
  superadmin's Alerts tab; no audit row is written without a resolvable
  tenant, so no notification fans out for those).
- **Manual** — `POST …/blocked-ips` (`system_monitor.manage`), either
  from the failed-by-IP panel's Ban button or with an arbitrary address;
  `minutes` 0/absent = permanent. `DELETE …/blocked-ips/{id}` lifts it.
  Loopback and `ip_blocking.allowlist` addresses can never be banned —
  the controller 422s and the service no-ops them — so a mistake can't
  cut off the machine the dashboard is being viewed from.

**Mobile- and shared-network safety.** Mobile carriers put many phones
behind one public IP (carrier-grade NAT); offices and shops share one
connection. A plain IP ban there would lock out every real user behind
it, so:

| Safeguard | Behavior |
|---|---|
| **Auto bans are sign-in-only** | An `auto` ban blocks **guest** requests (sign-in attempts) only. Users already signed in on that address keep working — the middleware runs after `StartSession`, so it can tell them apart. A `manual` ban blocks everyone. The Security tab badge reads *auto · sign-ins* vs *manual · full*. |
| **Shared networks are never auto-banned** | If ≥ `shared_ip_min_users` (3) **different** users signed in successfully from the IP in the last `shared_ip_lookback_hours` (24), the collector treats it as shared and raises a `shared_ip_burst` warning instead of banning — a human decides. |
| **Manual beats auto** | A manual ban upgrades an existing auto ban to full; an auto re-ban never downgrades or shortens a manual one. |
| **CIDR allowlist** | `ip_blocking.allowlist` accepts single IPs or ranges (`'41.90.0.0/16'`) — exempt a whole office or carrier range. |
| **Gentler defaults** | 20 failures in 10 minutes → 30-minute ban (was 10 → 60). |

Every ban/unban writes its `sm_blocked_ips` row, an `ip_blocked` alert
(dedupe-keyed `ip:{ip}`) **and** — when a tenant resolves — an
`ip_blocked` / `ip_unbanned` audit row inside one transaction; the
SecurityAlertMap bridge turns that audit row into a `security_alert`
notification. A re-ban of an already-blocked IP refreshes reason/expiry
instead of duplicating. Dead rows (revoked, or expired past the
retention window) are pruned by the collector after
`resolved_alerts_retention_days` (30 days).

## Scoping and safety

- **Superadmin** sees all companies; the header picker narrows. Host metrics
  (CPU/RAM/disk/queue) are box-wide and labelled as such.
- **Company admin** sees only their tenant's sessions, registers, sales,
  audit events and alerts (plus server-level alerts).
- **Branch-restricted** viewers are intersected with their accessible
  branches on every query — sessions without a presence row can't be
  branch-attributed and drop out (fail closed).
- Session `payload` contents are **never** exposed — only the columns the
  monitor needs. IPs/user agents sit behind `system_monitor.view`.
- Every mutation (revoke, ack, resolve, ban, unban) is transaction-bound
  to its audit row: both commit or both roll back.
- The IP blocklist is **box-wide by design** — an attacker's reach isn't
  limited to the tenant they probed. Any monitor viewer sees the list;
  only `manage` mutates it.

## Alert rules (collector, per minute)

| Rule | Severity | Fires when |
|---|---|---|
| `cpu_high` | critical | 1-min load / cores > `cpu_percent` (85%) for `cpu_sustained_samples` (3) consecutive samples |
| `disk_full` | critical | disk used > `disk_percent` (90%) |
| `queue_backlog` | warning | failed jobs > 0 or pending > `queue_pending` (50) |
| `failed_logins` | warning | ≥ `failed_logins_10m` (5) `login_failed`/`login_denied` audit rows per company in 10 min |
| `register_idle` | info | OPEN register whose cashier session is stale `register_idle_minutes` (30) |
| `register_unclosed` | warning | register open > `register_max_hours` (16) — likely left overnight |
| `new_device` | warning | a user signs in from an unknown device signature (raised by the Login listener, dedupe-keyed per user+device — one OPEN row each) |
| `new_ip` | info | a user signs in from a never-seen network (IPv4 /16 · IPv6 /48; dedupe-keyed per user+network; phones excluded unless `device_trust.mobile_ip_alerts`; off via `device_trust.ip_alerts`) |
| `ip_blocked` | warning | an IP hits the blocklist — auto-ban burst or manual ban (dedupe-keyed `ip:{ip}`; re-ban refreshes) |
| `shared_ip_burst` | warning | a failed-login burst from a **shared network** (≥3 different users signed in from it in 24 h) — deliberately not auto-banned; review and ban manually if it's an attack (dedupe-keyed `ip:{ip}:shared`) |

One OPEN row per (rule, company, dedupe key): a repeat breach refreshes
`triggered_at`/`context` instead of stacking; a cleared *condition* breach
auto-resolves the row, while dedupe-keyed *event* alerts (`new_device`,
`new_ip`) stay open for human triage. Condition rules also fire the
Notifications module's `security_alert` trigger directly; login events
reach it through the SecurityAlertMap audit bridge instead (no-op when
that module is off) — either way, email/in-app alerts reuse the existing
template/channel pipeline.

## Thresholds & windows

All tunables live in `Modules/SystemMonitor/Config/config.php`
(`systemmonitor.*`): active/idle windows, presence/metrics/alert retention,
response sampling rate, every alert threshold above, `device_trust.*`
(`enabled`, `ip_alerts`, `mobile_ip_alerts`, `ipv4_prefix`, `ipv6_prefix`,
`retention_days`) and `ip_blocking.*` (`enabled`, `auto_ban`,
`window_minutes`, `ban_threshold`, `ban_minutes`, `shared_ip_min_users`,
`shared_ip_lookback_hours`, `allowlist`).
