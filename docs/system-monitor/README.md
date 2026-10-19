# System Monitor — Documentation

Documentation for `Modules/SystemMonitor` — the plug-and-play operations
dashboard. It surfaces who is online, which POS registers are live, the live
activity feed, host/application resource metrics, threshold alerts, and
authentication security events — including new-device detection and an
auto/manual IP blocklist enforced before authentication.

## Document order (combined guide)

1. [module-lifecycle.md](module-lifecycle.md) — plug-in / plug-out mechanics, provider registration, seeding, schedules, routes
2. [system-monitor-page.md](system-monitor-page.md) — the dashboard itself: KPIs, server panel, charts, all five tabs, filters, refresh, alert rules, retention

## At a glance

| Layer | Surface |
|---|---|
| Module prefix | `system-monitor/api/*` (web + auth + `system_monitor.permission:`) |
| Presence heartbeat | `POST system-monitor/api/pulse` — permission-free by design |
| Frontend key | `system.monitor` (registry `modulePages`), nav item "System Monitor" |
| Tables | `sm_user_presence`, `sm_system_metrics`, `sm_system_alerts`, `sm_known_devices`, `sm_known_networks`, `sm_blocked_ips` |
| Mobile safety | auto IP bans are sign-in-only and skip shared (carrier-NAT) networks; new-location alerts are per network and off for phones by default |
| Scheduled | `system-monitor:collect` — everyMinute, `withoutOverlapping` (metrics, alert rules, auto-bans, pruning) |
| Login hook | `DetectNewDevice` on `Illuminate\Auth\Events\Login` — new-device/new-IP alerts via SecurityAlertMap |
| Web middleware | `TrackRequestMetrics` (response sampling) · `BlockBannedIp` (403s banned IPs before auth) |
| Permissions | `system_monitor.view` (read all panels) · `system_monitor.manage` (force logout, ack/resolve alerts, ban/unban IPs — implies view) |
| Reads | `sessions`, `audit_logs`, `pos_registers`, `sales`, `users`, `jobs`/`failed_jobs` — read-only |
| Tests | `SystemMonitorTest` (15) |
