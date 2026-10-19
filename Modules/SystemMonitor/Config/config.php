<?php

return [
    /*
     * Presence windows — a session whose last_activity is within
     * active_window is "online", within idle_window is "idle", beyond is
     * effectively gone even though the row may live until session expiry.
     */
    'active_window_seconds' => 300,
    'idle_window_seconds' => 900,

    /*
     * Pruning — presence rows outlive sessions (they hold login_at), so
     * the collector drops them once the session row is gone AND the row
     * is older than this; metrics/alerts age out on their own clocks.
     */
    'presence_max_age_hours' => 24,
    'metrics_retention_days' => 7,
    'resolved_alerts_retention_days' => 30,

    /*
     * Response-time sampling — TrackRequestMetrics keeps ~1 request in N.
     */
    'response_sample_rate' => 5,

    /*
     * Device trust — the Login-event listener compares every sign-in to
     * sm_known_devices and alerts on first-seen device signatures and
     * first-seen NETWORKS. First-ever login is the silent baseline.
     *
     * "Unusual location" is judged per network, not per exact IP: each
     * user's networks are remembered (IPv4 /16, IPv6 /48 by default), so
     * a phone hopping between Wi-Fi and mobile data alerts at most once
     * per network instead of on every switch. Phones (Android/iOS) change
     * networks constantly, so their new-network alerts are off by default
     * (mobile_ip_alerts) — their networks are still recorded.
     *
     * Rows older than retention days are pruned — the next login then
     * re-baselines.
     */
    'device_trust' => [
        'enabled' => true,
        'ip_alerts' => true,
        'mobile_ip_alerts' => false,
        'ipv4_prefix' => 16,
        'ipv6_prefix' => 48,
        'retention_days' => 90,
    ],

    /*
     * IP blocking — the collector auto-bans any source IP whose
     * login_failed/login_denied audit rows hit ban_threshold inside
     * window_minutes, for ban_minutes (0 = permanent).
     *
     * Mobile-safe by design:
     *  - auto bans block GUEST requests only (sign-in attempts); users
     *    already signed in on that IP keep working. Manual bans block all.
     *  - an IP that shared_ip_min_users different users signed in from in
     *    the last shared_ip_lookback_hours is treated as a shared network
     *    (carrier NAT, office, shop) — it is never auto-banned, a
     *    `shared_ip_burst` alert is raised for a human instead.
     *  - allowlist accepts single IPs or CIDR ranges ('41.90.0.0/16').
     *
     * History rows are kept until revoked+expired blocks age past
     * resolved_alerts_retention_days.
     */
    'ip_blocking' => [
        'enabled' => true,
        'auto_ban' => true,
        'window_minutes' => 10,
        'ban_threshold' => 20,
        'ban_minutes' => 30,
        'shared_ip_min_users' => 3,
        'shared_ip_lookback_hours' => 24,
        'allowlist' => [],
    ],

    /*
     * Alert rules — evaluated each minute by system-monitor:collect.
     */
    'alerts' => [
        'cpu_percent' => 85,            // 1-min load / CPU count * 100
        'cpu_sustained_samples' => 3,   // consecutive samples over threshold
        'disk_percent' => 90,
        'queue_pending' => 50,
        'failed_logins_10m' => 5,       // per company
        'register_idle_minutes' => 30,  // OPEN register, cashier session stale
        'register_max_hours' => 16,     // register open longer than this
    ],
];
