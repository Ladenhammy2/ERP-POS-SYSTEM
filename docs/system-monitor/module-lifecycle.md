# System Monitor — Module Lifecycle

How the `Modules/SystemMonitor` plug-in registers, what it owns, and what
happens when it is removed.

## Plug-in registration

`module.json` declares the module (`name: SystemMonitor`); the platform's
enabled-module list (Administration → Modules / `api/modules/enabled`)
controls activation. Disabling it removes the sidebar item, the API
endpoints return 403 via the package gate, and the page renders
"module isn't installed or enabled".

`Providers/SystemMonitorServiceProvider` registers everything the module
needs — nothing lives in core files:

| Registration | Effect | Removed with module? |
|---|---|---|
| `loadRoutesFrom` | `system-monitor/api/*` endpoints | Yes — routes vanish |
| `loadMigrationsFrom` | `sm_*` migrations run with `migrate` | Tables stay (data preserved) |
| `mergeConfigFrom` | `systemmonitor.*` config | Yes |
| `aliasMiddleware('system_monitor.permission')` | route permission gate | Yes |
| `callAfterResolving(HttpKernel)` — `appendMiddlewareToGroup('web', TrackRequestMetrics)` | response-time sampling on every web request | Yes — no core edits |
| `callAfterResolving(HttpKernel)` — `prependMiddlewareToGroup('web', BlockBannedIp)` + `addToMiddlewarePriorityBefore(AuthenticatesRequests, …)` | banned-IP 403 gate ahead of auth on every web request | Yes — no core edits |
| `Event::listen(Login, DetectNewDevice)` | new-device / new-IP sign-in detection | Yes — listener unregisters with the provider |
| `commands([CollectMetricsCommand])` | `system-monitor:collect` | Yes |
| `callAfterResolving(Schedule)` | `everyMinute()->withoutOverlapping()` schedule | Yes — the schedule disappears with the folder |

Core touch-points (the only files outside `Modules/` that know about it):
`moduleRegistry.js` picks up `Resources/assets/js/module.js` automatically;
`adminNavigation.js` has one tagged item (`module: 'SystemMonitor'`);
`Dashboard.jsx` mounts the page under key `system.monitor` and emits the
presence heartbeat (both no-op when the module is disabled); and
`App\Support\SecurityAlertMap` maps the `auth` actions `login_new_device` /
`login_new_ip` and the `system_monitor` actions `ip_blocked` / `ip_unbanned`
to alert labels — dead entries if the module is removed.

Note on middleware registration: it must go through the HTTP **Kernel**
(`callAfterResolving`), not `Router::pushMiddlewareToGroup` — the kernel
re-syncs its own group table into the router on every request, so
router-level pushes are silently overwritten. `BlockBannedIp` also needs
a `middlewarePriority` slot *before* the auth contract
(`AuthenticatesRequests`, not the concrete `Authenticate` class):
SortedMiddleware otherwise pulls authentication — and its redirect/401 —
ahead of appended tail middleware, and the ban would never be consulted
on a fresh request.

## Seeding

`SystemMonitorSeeder::seedPermissions()` creates exactly two codes —
`system_monitor.view` and `system_monitor.manage` — and attaches them to the
`admin` role. `manage` implies `view` (the `*.manage` implication rule), so
a view-only role can watch the dashboard without being able to revoke
sessions or touch alerts. It runs inside the main `db:seed` chain and is
idempotent (`updateOrCreate` + `syncWithoutDetaching`).

## Schedules

| Command | Interval | Purpose |
|---|---|---|
| `system-monitor:collect` | every minute, non-overlapping | sample server + per-company metrics → `sm_system_metrics`; evaluate alert rules → `sm_system_alerts` (+ notification dispatch); prune aged rows |

If the scheduler is not running (`schedule:work`/cron absent), the page
still works — charts just have no history and alert rules never evaluate.

## Data ownership

| Table | Written by | Retention |
|---|---|---|
| `sm_user_presence` | `POST …/pulse` (per session, upsert on `session_id`) | collector drops rows whose session is gone or older than `presence_max_age_hours` (24 h) |
| `sm_system_metrics` | collector — 1 server row + 1 per company per minute | `metrics_retention_days` (7 days) |
| `sm_system_alerts` | collector rules + the Login listener (`new_device` / `new_ip`, dedupe-keyed) | resolved rows kept `resolved_alerts_retention_days` (30 days); open rows live until resolved |
| `sm_known_devices` | `DetectNewDevice` listener on every `Login` event — upsert per (user, `agent_hash`) | rows idle `device_trust.retention_days` (90 days) are pruned; next login re-baselines |
| `sm_blocked_ips` | `IpBlockService` — collector auto-bans (guest-only) + manual ban (full) from the Security tab | revoked rows and rows expired past `resolved_alerts_retention_days` (30 days) are pruned; active/permanent rows live until revoked |
| `sm_known_networks` | `DetectNewDevice` — one row per (user, network: IPv4 /16 · IPv6 /48); back-filled from `sm_known_devices` at migration | rows idle `device_trust.retention_days` (90 days) are pruned |

All six tables are fully module-owned — deleting the module folder after
dropping them leaves the system exactly as before.

## Routes

| Method | Path | Permission |
|---|---|---|
| `POST` | `system-monitor/api/pulse` | none — any authenticated user reports their own page (`throttle:20,1,pulse.` — numeric throttles share one counter per user, so every route declares a prefix to isolate its bucket) |
| `GET` | `…/overview` | `system_monitor.view` |
| `GET` | `…/presence` | `system_monitor.view` |
| `DELETE` | `…/presence/{presence}` | `system_monitor.manage` — accepts a presence id **or** a bare session id |
| `GET` | `…/terminals` | `system_monitor.view` |
| `GET` | `…/activity` | `system_monitor.view` |
| `GET` | `…/alerts` | `system_monitor.view` |
| `POST` | `…/alerts/{alert}/acknowledge` · `…/resolve` | `system_monitor.manage` |
| `GET` | `…/security` | `system_monitor.view` |
| `GET` | `…/blocked-ips` | `system_monitor.view` |
| `POST` | `…/blocked-ips` | `system_monitor.manage` — `ip_address`, `reason?`, `minutes?` (0 = permanent) |
| `DELETE` | `…/blocked-ips/{blockedIp}` | `system_monitor.manage` |
| `GET` | `…/metrics` | `system_monitor.view` |

`RequireSystemMonitorPermission` is fail-closed: unauthenticated → 401,
package-gated company → 403, missing code → 403. Routes use the
`system-monitor/api/*` prefix so the global `CheckPermission` `api/*`
fail-closed map never shadows them; each route declares its own code.
Rate limits: `pulse` keeps its own `pulse.` bucket; every other endpoint
rides the blanket `ApiRateLimit` ceilings (120/min reads, 60/min writes
per authenticated user) — the middleware covers any path whose URI
contains an `/api/` segment, not just the core prefix.
