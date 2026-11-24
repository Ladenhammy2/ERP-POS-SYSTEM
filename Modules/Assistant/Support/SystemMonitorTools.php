<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Modules\SystemMonitor\Http\Controllers\AlertsController;
use Modules\SystemMonitor\Http\Controllers\BlockedIpsController;
use Modules\SystemMonitor\Http\Controllers\MetricsController;
use Modules\SystemMonitor\Http\Controllers\OverviewController;
use Modules\SystemMonitor\Http\Controllers\PresenceController;
use Modules\SystemMonitor\Http\Controllers\SecurityController;
use Modules\SystemMonitor\Http\Controllers\TerminalsController;

/**
 * System Monitor reads — the ops dashboard's five panels plus the
 * metrics charts and the IP blocklist. Every tool replays the page's
 * own controller so the same company/branch scoping, superadmin
 * cross-tenant view and blocked-IP attribution hiding apply verbatim.
 * All responses are plain English — backend codes never surface.
 */
trait SystemMonitorTools
{
    private const MONITOR_TOOLS = [
        'system_monitor_overview' => [
            'description' => 'System Monitor: the ops dashboard headline — who is online now, how many tills are open, how fast sales are coming in, today\'s revenue, terminals online vs open, open alerts — plus the server panel (processor load, memory, disk, database, queue, average response time, PHP/Laravel versions, environment). Company/branch scoped exactly like the page; a superadmin sees every company unless narrowed with company. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'company' => ['type' => 'string', 'description' => 'Superadmin only — narrow to one company by name'],
                'branch' => ['type' => 'string', 'description' => 'Narrow to one branch by name'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_monitor_overview',
        ],
        'list_online_users' => [
            'description' => 'System Monitor: who is signed in right now — every live session with the person\'s name, role, company/branch, which page they are on, how many seconds since they were last seen (active vs idle), their network address and browser/device. Search a name or page. Company/branch scoped like the page. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Person name, email or the page they are on'],
                'status' => ['type' => 'string', 'enum' => ['active', 'idle'], 'description' => 'active = seen inside the last few minutes, idle = seen a while ago'],
                'company' => ['type' => 'string', 'description' => 'Superadmin only — narrow to one company by name'],
                'branch' => ['type' => 'string', 'description' => 'Narrow to one branch by name'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_list_online_users',
        ],
        'list_pos_terminals' => [
            'description' => 'System Monitor: every till/register and whether it is online, idle or offline — the cashier on it, branch, when it opened, opening float, expected cash, totals (sales/refunds/pay-ins/pay-outs) and the variance when it was last closed. Filter by state, branch or (superadmin) company. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'status' => ['type' => 'string', 'enum' => ['online', 'idle', 'offline', 'open', 'closed'], 'description' => 'online/idle/offline = cashier activity; open/closed = the register itself'],
                'branch' => ['type' => 'string', 'description' => 'Branch name'],
                'company' => ['type' => 'string', 'description' => 'Superadmin only — narrow to one company by name'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_list_pos_terminals',
        ],
        'list_system_alerts' => [
            'description' => 'System Monitor: the alerts list — server warnings (high load, disk nearly full, queue backlog), security events (failed-login bursts, blocked addresses, sign-ins from new devices or networks) and business alerts (register left idle or open overnight). Filter by state (needs review / being worked on / resolved) or level (critical / warning / info). Page through older ones. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'status' => ['type' => 'string', 'enum' => ['needs review', 'open', 'being worked on', 'acknowledged', 'resolved'], 'description' => 'needs review = open, being worked on = acknowledged'],
                'severity' => ['type' => 'string', 'enum' => ['critical', 'warning', 'info'], 'description' => 'How serious — critical needs immediate attention'],
                'company' => ['type' => 'string', 'description' => 'Superadmin only — narrow to one company by name'],
                'limit' => ['type' => 'integer', 'description' => 'Rows per page, default 15'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_list_system_alerts',
        ],
        'system_security_panel' => [
            'description' => 'System Monitor: the security panel — recent sign-in activity (sign-ins, failures, refusals, new devices, new networks, lockouts, password changes), accounts currently locked or with failed attempts, and the network addresses producing failed sign-ins in the last hour. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'branch' => ['type' => 'string', 'description' => 'Narrow to one branch by name'],
                'company' => ['type' => 'string', 'description' => 'Superadmin only — narrow to one company by name'],
                'limit' => ['type' => 'integer', 'description' => 'Recent sign-in events to return, default 15'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_system_security_panel',
        ],
        'list_blocked_ips' => [
            'description' => 'System Monitor: the network blocklist — every address currently refused at sign-in (or entirely), why it was blocked, whether an administrator placed it or it auto-triggered on a failed-login burst, and when it expires. Who placed each block is shown to superadmins only — same as the page. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Address fragment or reason'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_list_blocked_ips',
        ],
        'system_metrics' => [
            'description' => 'System Monitor: recent server health condensed to English — processor load, memory, disk, queue and average response over a chosen window (default the last hour, up to a day), plus your company\'s active users, open tills and sales pace over the same window. Requires system_monitor.view or system_monitor.manage.',
            'parameters' => [
                'minutes' => ['type' => 'integer', 'description' => 'Look-back window in minutes — 5 to 1440, default 60'],
                'company' => ['type' => 'string', 'description' => 'Superadmin only — narrow the business numbers to one company by name'],
            ],
            'permission' => ['system_monitor.view', 'system_monitor.manage'],
            'module' => 'SystemMonitor',
            'handler' => 't_system_metrics',
        ],
        'acknowledge_system_alert' => [
            'description' => 'System Monitor: mark an open alert as seen — the Acknowledge action. It stays on the alerts list but shows someone is handling it; a log entry records who acknowledged it. Find the alert by words in its message or what it is about ("disk", "queue", "till idle"), or "latest". Only alerts that still need review can be acknowledged; server-level alerts are superadmin-only; alerts belonging to another company refuse. Previews first, then needs confirm_token. Requires system_monitor.manage.',
            'parameters' => [
                'alert' => ['type' => 'string', 'required' => true, 'description' => 'What the alert is about or words from its message — "disk", "queue", "till idle", "failed sign-ins" — or "latest" for the most recent open one'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'system_monitor.manage',
            'module' => 'SystemMonitor',
            'handler' => 't_acknowledge_system_alert',
        ],
        'resolve_system_alert' => [
            'description' => 'System Monitor: resolve an alert — the Resolve action. It leaves the open list permanently (the rule can raise a fresh alert if the problem comes back); a log entry records who resolved it. Works on alerts that need review or are being worked on; already-resolved, server-level (for tenants) and foreign-company alerts refuse before any token. Find it like acknowledge_system_alert. Previews first, then needs confirm_token. Requires system_monitor.manage.',
            'parameters' => [
                'alert' => ['type' => 'string', 'required' => true, 'description' => 'What the alert is about or words from its message — or "latest" for the most recent unresolved one'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'system_monitor.manage',
            'module' => 'SystemMonitor',
            'handler' => 't_resolve_system_alert',
        ],
        'force_logout_session' => [
            'description' => 'System Monitor: force-logout — end a person\'s live session immediately. They are signed out on their very next click. Find the person by name or email; when they have several live sessions, say "all" to end every one, or describe which ("the idle one", "the one on Sales"). Refuses to end your own session. Company and branch-scoped exactly like the page — a restricted manager can only end sessions inside their own branches. Audited. Previews first, then needs confirm_token. Requires system_monitor.manage.',
            'parameters' => [
                'who' => ['type' => 'string', 'required' => true, 'description' => 'Who to sign out — name or email'],
                'which' => ['type' => 'string', 'description' => 'When they have several sessions — words matching the page, device or address to end just that one'],
                'all' => ['type' => 'boolean', 'description' => 'End every live session this person has'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'system_monitor.manage',
            'module' => 'SystemMonitor',
            'handler' => 't_force_logout_session',
        ],
        'block_ip_address' => [
            'description' => 'System Monitor: block a network address outright — the manual Ban button on the blocklist. A manual block refuses EVERYONE on that address including people already signed in — shared networks (carrier NATs, offices, cafés) can carry many innocent people behind one address, so preview warns about that. Optionally give a duration in minutes; leave it out for a block that stays until lifted. Refuses invalid addresses and allowlisted ones. SUPERADMIN ONLY — tenant monitor managers cannot place blocks that reach other companies. Previews first, then needs confirm_token. Requires system_monitor.manage.',
            'parameters' => [
                'ip' => ['type' => 'string', 'required' => true, 'description' => 'The network address to block, e.g. 41.90.10.5'],
                'reason' => ['type' => 'string', 'description' => 'Why — shown on the blocklist and in the audit log'],
                'minutes' => ['type' => 'integer', 'description' => 'How long in minutes — 0 or omitted = stays until lifted'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'system_monitor.manage',
            'module' => 'SystemMonitor',
            'handler' => 't_block_ip_address',
        ],
        'unblock_ip_address' => [
            'description' => 'System Monitor: lift a block — the Unblock action on the blocklist. The address can sign in (and browse) again immediately. Find the block by its address. SUPERADMIN ONLY — blocks apply globally, so lifting one is a platform decision. Previews first, then needs confirm_token. Requires system_monitor.manage.',
            'parameters' => [
                'ip' => ['type' => 'string', 'required' => true, 'description' => 'The blocked address to lift, e.g. 41.90.10.5'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'system_monitor.manage',
            'module' => 'SystemMonitor',
            'handler' => 't_unblock_ip_address',
        ],
    ];

    // ------------------------------------------------------------------
    // Handlers
    // ------------------------------------------------------------------

    private function t_monitor_overview(array $a, $user): array
    {
        [$params, $err] = $this->monitorScopeParams($a, $user);
        if ($err) {
            return $err;
        }
        $req = $this->monitorRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(OverviewController::class)->index($req, app(\Modules\SystemMonitor\Services\ProbeService::class)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $k = $body['kpis'] ?? [];
        $s = $body['server'] ?? [];

        $kpis = array_filter([
            'people online now' => $k['online_users'] ?? 0,
            'tills open' => $k['open_registers'] ?? 0,
            'tills online / open' => ($k['terminals']['online'] ?? 0) . ' of ' . ($k['terminals']['open'] ?? 0),
            'sales pace' => ($k['sales_per_min'] ?? 0) . ' per minute (last 5 minutes)',
            'revenue today' => $k['revenue_today'] ?? 0,
            'alerts needing review' => $k['open_alerts'] ?? 0,
        ], fn ($v) => $v !== null);

        $server = array_filter([
            'processor load (1/5/15 min)' => isset($s['load']) ? implode(' / ', [$s['load']['1m'] ?? '—', $s['load']['5m'] ?? '—', $s['load']['15m'] ?? '—']) : 'not available on this server',
            'memory used' => isset($s['memory']['pct']) ? "{$s['memory']['pct']}% (" . round(($s['memory']['used_mb'] ?? 0) / 1024, 1) . " of " . round(($s['memory']['total_mb'] ?? 0) / 1024, 1) . ' GB)' : 'not available on this server',
            'disk used' => isset($s['disk']['pct']) ? "{$s['disk']['pct']}% ({$s['disk']['used_gb']} of {$s['disk']['total_gb']} GB, {$s['disk']['free_gb']} GB free)" : null,
            'database' => isset($s['database']) ? (($s['database']['size_mb'] ?? '?') . ' MB, ' . ($s['database']['threads_connected'] ?? '?') . ' live connections') : 'unreachable',
            'jobs waiting / failed' => isset($s['queue']) ? ($s['queue']['pending'] ?? 0) . ' / ' . ($s['queue']['failed'] ?? 0) : null,
            'average response' => isset($s['resp_ms_avg']) ? "{$s['resp_ms_avg']} ms" : 'no traffic sampled yet',
            'platform' => 'PHP ' . ($s['php'] ?? '?') . ', Laravel ' . ($s['laravel'] ?? '?') . ' (' . ($s['env'] ?? '?') . ')',
        ]);

        return [
            'summary' => sprintf(
                'Right now: %s online, %s open, %.1f sales/min, %s revenue today, %s.',
                $this->monitorPlural($kpis['people online now'], 'person', 'people'),
                $this->monitorPlural($kpis['tills open'], 'till'),
                (float) ($k['sales_per_min'] ?? 0),
                number_format((float) ($k['revenue_today'] ?? 0), 2),
                ($k['open_alerts'] ?? 0) > 0
                    ? $this->monitorPlural($k['open_alerts'], 'alert') . ' need' . (($k['open_alerts'] ?? 0) === 1 ? 's' : '') . ' review'
                    : 'no alerts waiting'
            ),
            'kpis' => $kpis,
            'server' => $server,
        ];
    }

    private function t_list_online_users(array $a, $user): array
    {
        [$params, $err] = $this->monitorScopeParams($a, $user);
        if ($err) {
            return $err;
        }
        $req = $this->monitorRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(PresenceController::class)->index($req, app(\Modules\SystemMonitor\Services\ProbeService::class)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['rows'] ?? []);

        if ($want = mb_strtolower(trim((string) ($a['status'] ?? '')))) {
            $rows = $rows->filter(fn ($r) => $r['status'] === $want)->values();
        }
        if ($search = mb_strtolower(trim((string) ($a['search'] ?? '')))) {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['user']['name'] ?? ''), $search)
                || str_contains(mb_strtolower($r['user']['email'] ?? ''), $search)
                || str_contains(mb_strtolower((string) ($r['page'] ?? '')), $search)
                || str_contains(mb_strtolower($this->monitorPageLabel($r['page'] ?? null)), $search))->values();
        }
        if ($rows->isEmpty()) {
            return ['summary' => 'Nobody matches that — no live sessions found.'];
        }

        $cols = [$this->col('who', 'Person'), $this->col('role', 'Role')];
        if ($user->isSuperadmin()) {
            $cols[] = $this->col('company', 'Company');
        }
        $cols = array_merge($cols, [
            $this->col('branch', 'Branch'), $this->col('state', 'State'),
            $this->col('on_page', 'On page'), $this->col('seen', 'Last seen'),
            $this->col('ip', 'Address'), $this->col('device', 'Device'),
        ]);

        return [
            'summary' => $this->monitorPlural($rows->count(), 'live session')
                . ' — ' . $rows->where('status', 'active')->count() . ' active now.',
            'table' => self::tbl($cols, $rows->map(function ($r) use ($user) {
                $row = [
                    'who' => trim(($r['user']['name'] ?? '—') . ' (' . ($r['user']['email'] ?? '') . ')'),
                    'role' => $r['role'] ?? '—',
                ];
                if ($user->isSuperadmin()) {
                    $row['company'] = $r['company'] ?? '—';
                }
                return $row + [
                    'branch' => $r['branch'] ?? '—',
                    'state' => $r['status'] === 'active' ? 'active now' : 'idle',
                    'on_page' => $this->monitorPageLabel($r['page'] ?? null),
                    'seen' => $this->monitorAgo((int) ($r['last_seen_seconds'] ?? 0)),
                    'ip' => $r['ip'] ?? '—',
                    'device' => trim(($r['browser'] ?? '?') . ' on ' . ($r['os'] ?? '?')),
                ];
            })->all()),
        ];
    }

    private function t_list_pos_terminals(array $a, $user): array
    {
        [$params, $err] = $this->monitorScopeParams($a, $user);
        if ($err) {
            return $err;
        }
        $want = mb_strtolower(trim((string) ($a['status'] ?? '')));
        if (in_array($want, ['open', 'closed'], true)) {
            $params['status'] = strtoupper($want);
        }
        $req = $this->monitorRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(TerminalsController::class)->index($req));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['rows'] ?? []);
        if (in_array($want, ['online', 'idle', 'offline'], true)) {
            $rows = $rows->filter(fn ($r) => $r['status'] === $want)->values();
        }
        if ($rows->isEmpty()) {
            return ['summary' => 'No tills match — nothing is open right now' . ($want !== '' ? " in the '{$want}' state" : '') . '.'];
        }

        $cols = [$this->col('till', 'Till'), $this->col('state', 'State'), $this->col('cashier', 'Cashier')];
        if ($user->isSuperadmin()) {
            $cols[] = $this->col('company', 'Company');
        }
        $cols = array_merge($cols, [
            $this->col('branch', 'Branch'), $this->col('opened', 'Opened', 'date'),
            $this->col('expected', 'Expected cash', 'currency'), $this->col('sales', 'Sales', 'currency'),
            $this->col('refunds', 'Refunds', 'currency'), $this->col('variance', 'Variance', 'currency'),
        ]);

        return [
            'summary' => $this->monitorPlural($rows->count(), 'till')
                . ' — ' . $rows->where('status', 'online')->count() . ' online, '
                . $rows->where('status', 'idle')->count() . ' idle, '
                . $rows->where('status', 'offline')->count() . ' offline.',
            'table' => self::tbl($cols, $rows->map(function ($r) use ($user) {
                $row = [
                    'till' => $r['register_no'],
                    'state' => $r['status'] === 'online' ? 'online' : ($r['status'] === 'idle' ? 'open — cashier idle' : 'offline (closed)'),
                    'cashier' => $r['cashier'] ?? '—',
                ];
                if ($user->isSuperadmin()) {
                    $row['company'] = $r['company'] ?? '—';
                }
                return $row + [
                    'branch' => $r['branch'] ?? '—',
                    'opened' => $r['opened_at'],
                    'expected' => $r['expected_cash'] !== null ? (float) $r['expected_cash'] : null,
                    'sales' => $r['total_sales'] !== null ? (float) $r['total_sales'] : null,
                    'refunds' => $r['total_refunds'] !== null ? (float) $r['total_refunds'] : null,
                    'variance' => $r['variance'] !== null ? (float) $r['variance'] : null,
                ];
            })->all()),
        ];
    }

    private function t_list_system_alerts(array $a, $user): array
    {
        [$params, $err] = $this->monitorScopeParams($a, $user);
        if ($err) {
            return $err;
        }
        if ($status = mb_strtolower(trim((string) ($a['status'] ?? '')))) {
            $map = ['needs review' => 'open', 'open' => 'open', 'being worked on' => 'acknowledged',
                'acknowledged' => 'acknowledged', 'resolved' => 'resolved'];
            if (! isset($map[$status])) {
                return ['summary' => "Unknown alert state '{$status}' — use needs review, being worked on or resolved."];
            }
            $params['status'] = $map[$status];
        }
        if ($sev = mb_strtolower(trim((string) ($a['severity'] ?? '')))) {
            if (! in_array($sev, ['critical', 'warning', 'info'], true)) {
                return ['summary' => "Unknown level '{$sev}' — use critical, warning or info."];
            }
            $params['severity'] = $sev;
        }
        $params['per_page'] = $this->limit($a, 15);
        $params['page'] = max(1, (int) ($a['page'] ?? 1));

        $req = $this->monitorRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(AlertsController::class)->index($req));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        $total = (int) ($body['total'] ?? $rows->count());
        if ($rows->isEmpty()) {
            return ['summary' => 'No alerts match — nothing needs attention in that view.'];
        }

        $cols = [$this->col('when', 'Raised', 'date'), $this->col('level', 'Level'),
            $this->col('about', 'About'), $this->col('detail', 'Detail'), $this->col('state', 'State')];
        if ($user->isSuperadmin()) {
            $cols[] = $this->col('company', 'Company');
        }
        $cols[] = $this->col('seen_by', 'Seen by');

        return [
            'summary' => "{$total} alert(s)" . ($total > $rows->count() ? " — page {$body['current_page']} of {$body['last_page']}" : '') . '.',
            'table' => self::tbl($cols, $rows->map(function ($r) use ($user) {
                $row = [
                    'when' => $r['triggered_at'],
                    'level' => $r['severity'],
                    'about' => $this->monitorRuleLabel($r['rule'] ?? ''),
                    'detail' => $r['message'] ?? '—',
                    'state' => match ($r['status'] ?? 'open') {
                        'resolved' => 'resolved',
                        'acknowledged' => 'seen — being worked on',
                        default => 'needs review',
                    },
                ];
                if ($user->isSuperadmin()) {
                    $row['company'] = $r['company_name'] ?? 'server-wide';
                }
                $row['seen_by'] = $r['acknowledged_by_name'] ?? '—';
                return $row;
            })->all()),
        ];
    }

    private function t_system_security_panel(array $a, $user): array
    {
        [$params, $err] = $this->monitorScopeParams($a, $user);
        if ($err) {
            return $err;
        }
        $params['per_page'] = $this->limit($a, 15);
        $req = $this->monitorRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(SecurityController::class)->index($req));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $events = collect($body['data'] ?? []);
        $locked = collect($body['locked_accounts'] ?? []);
        $failed = collect($body['failed_by_ip'] ?? []);
        $blocked = collect($body['blocked_ips'] ?? []);

        $out = [
            'summary' => sprintf(
                '%s locked or flagging accounts, %s producing failed sign-ins in the last hour, %s currently blocked.',
                $this->monitorPlural($locked->count(), 'account'),
                $this->monitorPlural($failed->count(), 'network address'),
                $this->monitorPlural($blocked->count(), 'address')
            ),
        ];

        if ($locked->isNotEmpty()) {
            $cols = [$this->col('who', 'Account'), $this->col('fails', 'Failed tries', 'number'),
                $this->col('locked', 'Locked until', 'date'), $this->col('last_ip', 'Last address')];
            if ($user->isSuperadmin()) {
                $cols[] = $this->col('company', 'Company');
            }
            $out['locked_accounts'] = self::tbl($cols, $locked->map(function ($r) use ($user) {
                $row = [
                    'who' => trim(($r['name'] ?? '—') . ' (' . ($r['email'] ?? '') . ')'),
                    'fails' => (int) ($r['failed_login_count'] ?? 0),
                    'locked' => $r['locked_until'] ?? 'not locked — failures counted',
                    'last_ip' => $r['last_login_ip'] ?? '—',
                ];
                if ($user->isSuperadmin()) {
                    $row['company'] = $r['company_name'] ?? '—';
                }
                return $row;
            })->all());
        }

        if ($failed->isNotEmpty()) {
            $out['failed_signins_by_address'] = self::tbl(
                [$this->col('ip', 'Address'), $this->col('tries', 'Tries', 'number'), $this->col('last', 'Last attempt', 'date')],
                $failed->map(fn ($r) => ['ip' => $r['ip_address'], 'tries' => (int) $r['attempts'], 'last' => $r['last_at']])->all()
            );
        }

        if ($blocked->isNotEmpty()) {
            $out['blocked_addresses'] = self::tbl(
                [$this->col('ip', 'Address'), $this->col('why', 'Reason'), $this->col('how', 'Placed'), $this->col('ends', 'Expires', 'date')],
                $blocked->map(fn ($r) => $this->monitorBlockedRow($r, $user))->all()
            );
        }

        if ($events->isNotEmpty()) {
            $cols = [$this->col('when', 'When', 'date'), $this->col('who', 'Person'), $this->col('event', 'Event'), $this->col('ip', 'Address')];
            if ($user->isSuperadmin()) {
                $cols[] = $this->col('company', 'Company');
            }
            $out['recent_signin_events'] = self::tbl($cols, $events->map(function ($r) use ($user) {
                $row = [
                    'when' => $r['created_at'],
                    'who' => $r['user_name'] ?? 'unknown',
                    'event' => $this->monitorAuthEventLabel($r['action'] ?? ''),
                    'ip' => $r['ip_address'] ?? '—',
                ];
                if ($user->isSuperadmin()) {
                    $row['company'] = $r['company_name'] ?? '—';
                }
                return $row;
            })->all());
        }

        if (count($out) === 1) {
            $out['summary'] = 'All quiet — no locked accounts, no failed-login bursts, no blocked addresses, and no recent sign-in events in scope.';
        }

        return $out;
    }

    private function t_list_blocked_ips(array $a, $user): array
    {
        $req = $this->monitorRequest([], $user);
        $res = $this->callSalesEndpoint(fn () => app(BlockedIpsController::class)->index($req, app(\Modules\SystemMonitor\Services\IpBlockService::class)));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        if ($search = mb_strtolower(trim((string) ($a['search'] ?? '')))) {
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower($r['ip_address'] ?? ''), $search)
                || str_contains(mb_strtolower($r['reason'] ?? ''), $search))->values();
        }
        if ($rows->isEmpty()) {
            return ['summary' => 'The blocklist is empty — no addresses are being refused.'];
        }

        return [
            'summary' => $this->monitorPlural($rows->count(), 'address') . ' currently blocked.',
            'table' => self::tbl(
                [$this->col('ip', 'Address'), $this->col('why', 'Reason'), $this->col('how', 'Placed'), $this->col('ends', 'Expires', 'date')],
                $rows->map(fn ($r) => $this->monitorBlockedRow($r, $user))->all()
            ),
        ];
    }

    private function t_system_metrics(array $a, $user): array
    {
        $minutes = min(1440, max(5, (int) ($a['minutes'] ?? 60)));
        $params = ['minutes' => $minutes];
        if ($user->isSuperadmin() && ($co = trim((string) ($a['company'] ?? ''))) !== '') {
            $cid = $this->monitorCompanyId($co);
            if ($cid === null) {
                return ['summary' => "No company matching '{$co}'."];
            }
            $params['company_id'] = $cid;
        }
        $req = $this->monitorRequest($params, $user);
        $res = $this->callSalesEndpoint(fn () => app(MetricsController::class)->index($req));
        if (is_array($res)) {
            return $res;
        }
        $series = $res->getData(true)['series'] ?? [];

        $stat = function (string $key, bool $pct = false) use ($series): ?string {
            $vals = collect($series['server'][$key] ?? [])->filter(fn ($v) => $v !== null);
            if ($vals->isEmpty()) {
                return null;
            }
            $unit = $pct ? '%' : '';
            return 'latest ' . round((float) $vals->last(), 1) . $unit
                . ', peak ' . round((float) $vals->max(), 1) . $unit
                . ', low ' . round((float) $vals->min(), 1) . $unit;
        };

        $server = array_filter([
            'processor load' => $stat('cpu'),
            'memory used' => $stat('mem', true),
            'disk used' => $stat('disk', true),
            'jobs waiting' => $stat('queue'),
            'average response (ms)' => $stat('resp_ms'),
            'live sessions' => $stat('active_sessions'),
        ]);

        $window = $minutes >= 60 ? 'last ' . round($minutes / 60, 1) . ' hour(s)' : "last {$minutes} minutes";
        if (empty($server)) {
            return ['summary' => "No server readings for the {$window} yet — the monitor collector samples once a minute and may not have run."];
        }

        // Business lines — for a tenant there is exactly one (their own
        // company); a superadmin may see several, labeled by name.
        $business = collect($series['business'] ?? []);
        $bizOut = [];
        foreach ($business as $cid => $lines) {
            $peakUsers = collect($lines['active_users'] ?? [])->filter(fn ($v) => $v !== null)->max();
            $peakRegs = collect($lines['open_registers'] ?? [])->filter(fn ($v) => $v !== null)->max();
            $peakSales = collect($lines['sales_last_min'] ?? [])->filter(fn ($v) => $v !== null)->max();
            $name = $user->isSuperadmin()
                ? (\App\Models\Company::find($cid)?->name ?? "company #{$cid}")
                : 'your company';
            $bizOut[$name] = "{$peakUsers} people online, {$peakRegs} till(s) open, {$peakSales} sale(s)/min at peak";
        }

        $out = [
            'summary' => "Server readings over the {$window}: " . collect($server)->map(fn ($v, $k) => "{$k} {$v}")->implode('; ') . '.',
            'server' => $server,
        ];
        if ($bizOut !== []) {
            $out['business'] = $bizOut;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Sub-request for the monitor controllers — the scope trait reads
     * $request->user() (superadmin → all companies, everyone else → the
     * session company) so the resolver must be the real actor. Session
     * company/branch are read globally by the trait itself.
     */
    private function monitorRequest(array $params, $user): Request
    {
        $req = Request::create('', 'GET', $params);
        $req->setUserResolver(fn () => $user);
        return $req;
    }

    /**
     * Resolve the optional company/branch name filters into the request
     * params the controllers already read. company_id only reaches the
     * query for a superadmin (scopeCompanyIds ignores it for tenants,
     * but we refuse early so the answer isn't silently the wrong scope).
     * Returns [params, error-response|null].
     */
    private function monitorScopeParams(array $a, $user): array
    {
        $params = [];
        if (($co = trim((string) ($a['company'] ?? ''))) !== '') {
            if (! $user->isSuperadmin()) {
                return [[], ['summary' => 'The company filter is a superadmin view — your session company is already the only one you can see.']];
            }
            $cid = $this->monitorCompanyId($co);
            if ($cid === null) {
                return [[], ['summary' => "No company matching '{$co}'."]];
            }
            $params['company_id'] = $cid;
        }
        if (($br = trim((string) ($a['branch'] ?? ''))) !== '') {
            $b = \App\Models\Branch::where('name', 'like', "%{$br}%")->orderBy('name')->first();
            if (! $b) {
                return [[], ['summary' => "No branch matching '{$br}'."]];
            }
            $params['branch_id'] = $b->id;
        }
        return [$params, null];
    }

    private function monitorCompanyId(string $name): ?int
    {
        $c = \App\Models\Company::where('name', 'like', "%{$name}%")->orderBy('name')->first();
        return $c?->id;
    }

    /** One blocked-IP row in English — the controller already hid
     *  company/creator attribution from tenant viewers, and "manual vs
     *  auto" becomes who placed it, not the backend source code. */
    private function monitorBlockedRow(object|array $r, $user): array
    {
        $r = (array) $r;
        return [
            'ip' => $r['ip_address'] ?? '—',
            'why' => $r['reason'] ?? '—',
            'how' => ($r['source'] ?? '') === 'auto'
                ? 'automatic — failed sign-in burst'
                : 'set by an administrator',
            'ends' => $r['expires_at'] ?? 'until lifted',
        ];
    }

    /** Backend alert-rule code → what a person calls it. */
    private function monitorRuleLabel(string $rule): string
    {
        return [
            'cpu_high' => 'server under heavy load',
            'disk_full' => 'disk nearly full',
            'queue_backlog' => 'queued work backing up',
            'failed_logins' => 'repeated failed sign-ins',
            'register_idle' => 'till left idle',
            'register_unclosed' => 'till left open too long',
            'ip_blocked' => 'address blocked',
            'shared_ip_burst' => 'failed sign-ins from a shared network',
            'new_device' => 'sign-in from a new device',
            'new_ip' => 'sign-in from a new network',
        ][$rule] ?? ucwords(str_replace('_', ' ', $rule));
    }

    /** Audit action code → plain-English event name. */
    private function monitorAuthEventLabel(string $action): string
    {
        return [
            'login' => 'signed in',
            'login_failed' => 'failed sign-in (wrong password)',
            'login_denied' => 'sign-in refused (locked or disabled)',
            'login_new_device' => 'signed in from a new device',
            'login_new_ip' => 'signed in from a new network',
            'account_locked' => 'account locked',
            'logout' => 'signed out',
            'password_changed' => 'password changed',
            'password_reset' => 'password reset',
            'impersonate' => 'impersonation',
            'session_revoked' => 'session ended remotely',
            'ip_blocked' => 'address blocked',
            'ip_unbanned' => 'address unblocked',
        ][$action] ?? ucwords(str_replace('_', ' ', $action));
    }

    /** A presence `page` nav key → the destination label the UI uses. */
    private function monitorPageLabel(?string $page): string
    {
        if (! $page) {
            return '—';
        }
        foreach (self::DESTINATIONS as $d) {
            if ($d['key'] === $page) {
                return $d['label'];
            }
        }
        return ucwords(str_replace(['.', '_', '-'], ' ', $page));
    }

    private function monitorAgo(int $seconds): string
    {
        if ($seconds < 15) {
            return 'just now';
        }
        if ($seconds < 90) {
            return 'under a minute ago';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . ' min ago';
        }
        return intdiv($seconds, 3600) . ' hr ago';
    }

    private function monitorPlural(int $n, string $one, ?string $many = null): string
    {
        return $n . ' ' . ($n === 1 ? $one : ($many ?? \Illuminate\Support\Str::plural($one)));
    }

    // ------------------------------------------------------------------
    // Writes — alert workflow + session kill (preview → confirm_token)
    // ------------------------------------------------------------------

    private function t_acknowledge_system_alert(array $a, $user): array
    {
        return $this->monitorAlertTransition($a, $user, 'acknowledge');
    }

    private function t_resolve_system_alert(array $a, $user): array
    {
        return $this->monitorAlertTransition($a, $user, 'resolve');
    }

    /**
     * Shared ack/resolve flow: resolve the alert by friendly words, mirror
     * the controller's guards BEFORE minting a token, then replay the real
     * endpoint so the transaction + audit row are the page's own.
     */
    private function monitorAlertTransition(array $a, $user, string $action): array
    {
        [$row, $err] = $this->monitorAlertFind($a, $user);
        if ($err) {
            return $err;
        }

        // The controller's own guards — refuse before a token exists so the
        // preview never promises a mutation the endpoint would reject.
        if ($row->company_id === null && ! $user->isSuperadmin()) {
            return ['summary' => "That is a server-level alert — only a platform administrator can change it. You can still see it, but acknowledge and resolve are locked."];
        }
        if ($row->status === \Modules\SystemMonitor\Models\SystemAlert::STATUS_RESOLVED) {
            return ['summary' => "That alert is already resolved — nothing left to do."];
        }
        if ($action === 'acknowledge' && $row->status === \Modules\SystemMonitor\Models\SystemAlert::STATUS_ACK) {
            $by = $row->acknowledged_by ? \App\Models\User::find($row->acknowledged_by)?->name : null;
            return ['summary' => "That alert is already marked as being worked on" . ($by ? " by {$by}" : '') . " — nothing left to do."];
        }

        $what = $action === 'acknowledge'
            ? "mark the alert '{$row->message}' as seen — it stays on the alerts list but shows someone is handling it; a log entry is written"
            : "resolve the alert '{$row->message}' — it leaves the open list permanently; if the problem comes back a fresh alert is raised; a log entry is written";

        $scope = "alert:{$row->id}:{$action}";
        if (! self::confirmTokenValid($a, "{$action}_system_alert", $scope, $user)) {
            return $this->monitorPreview($a, $user, "{$action}_system_alert", $scope, $what);
        }

        $req = $this->monitorRequest([], $user);
        $ctrl = app(AlertsController::class);
        $res = $this->callSalesEndpoint(fn () => $action === 'acknowledge'
            ? $ctrl->acknowledge($req, $row->id)
            : $ctrl->resolve($req, $row->id));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => $action === 'acknowledge'
            ? "Marked as seen — '{$row->message}' now shows someone is handling it."
            : "Resolved — '{$row->message}' is off the open list."];
    }

    /**
     * Find one in-scope alert by words/id. Returns [row, ?error].
     * Visibility mirrors the list: tenants see their company's alerts plus
     * server-level rows; a superadmin sees all (optionally narrowed).
     */
    private function monitorAlertFind(array $a, $user): array
    {
        $ref = trim((string) ($a['alert'] ?? ''));
        if ($ref === '') {
            return [null, ['summary' => 'Which alert? Describe it — "the disk alert", "queue backing up" — or say "latest".']];
        }

        $q = \Modules\SystemMonitor\Models\SystemAlert::query()->orderByDesc('triggered_at');
        if (! $user->isSuperadmin()) {
            $cid = (int) session('current_company_id');
            $q->where(fn ($w) => $w->where('company_id', $cid)->orWhereNull('company_id'));
        } elseif (($co = trim((string) ($a['company'] ?? ''))) !== '') {
            $cid = $this->monitorCompanyId($co);
            if ($cid === null) {
                return [null, ['summary' => "No company matching '{$co}'."]];
            }
            $q->where('company_id', $cid);
        }

        if (mb_strtolower($ref) === 'latest') {
            $row = (clone $q)->where('status', '!=', 'resolved')->first();
            return $row ? [$row, null]
                : [null, ['summary' => 'No alert needs attention right now — nothing unresolved in scope.']];
        }

        $candidates = (clone $q)->where(function ($w) use ($ref) {
            $w->where('message', 'like', "%{$ref}%")
                ->orWhere('rule', 'like', '%' . str_replace(' ', '_', $ref) . '%')
                ->when(is_numeric($ref), fn ($x) => $x->orWhere('id', (int) $ref));
        })->limit(8)->get();

        // Friendly label match too — every word of "till idle" must appear
        // in the rule's label ("till left idle"), so word order/filler
        // words like "left" don't block the match.
        if ($candidates->isEmpty()) {
            $words = array_filter(preg_split('/\s+/', mb_strtolower($ref)));
            if ($words) {
                $candidates = (clone $q)->get()->filter(function ($r) use ($words) {
                    $label = mb_strtolower($this->monitorRuleLabel($r->rule ?? ''));
                    foreach ($words as $w) {
                        if (! str_contains($label, $w)) {
                            return false;
                        }
                    }
                    return true;
                })->take(8)->values();
            }
        }

        if ($candidates->isEmpty()) {
            return [null, ['summary' => "No alert matching '{$ref}' — check the alerts list (list_system_alerts) for what is actually open."]];
        }
        if ($candidates->count() > 1) {
            $names = $candidates->map(fn ($x) => "'" . mb_substr($x->message, 0, 60) . "' (" . $this->monitorRuleLabel($x->rule) . ')')->implode(', ');
            return [null, ['summary' => "Several alerts match '{$ref}' — which one? {$names}"]];
        }
        return [$candidates->first(), null];
    }

    private function t_force_logout_session(array $a, $user): array
    {
        $ref = trim((string) ($a['who'] ?? ''));
        if ($ref === '') {
            return ['summary' => 'Who should be signed out? Give their name or email.'];
        }

        $idleCut = now()->subSeconds((int) config('systemmonitor.idle_window_seconds', 900))->getTimestamp();
        $targets = \App\Models\User::where(fn ($q) => $q->where('name', 'like', "%{$ref}%")->orWhere('email', 'like', "%{$ref}%"))
            ->orderBy('name')->limit(6)->get();
        if ($targets->isEmpty()) {
            return ['summary' => "No person matching '{$ref}'."];
        }
        if ($targets->count() > 1) {
            return ['summary' => "Several people match '{$ref}' — which one? " . $targets->map(fn ($u) => "{$u->name} ({$u->email})")->implode(', ')];
        }
        $target = $targets->first();

        // Live sessions for that user — the same idle window the page uses.
        $sessions = \Illuminate\Support\Facades\DB::table('sessions as s')
            ->leftJoin('sm_user_presence as p', 'p.session_id', '=', 's.id')
            ->where('s.user_id', $target->id)
            ->where('s.last_activity', '>=', $idleCut)
            ->orderByDesc('s.last_activity')
            ->get(['s.id as session_id', 's.last_activity', 's.ip_address', 's.user_agent',
                'p.company_id as p_company', 'p.branch_id as p_branch', 'p.page']);
        if ($sessions->isEmpty()) {
            return ['summary' => "{$target->name} has no live sessions — they are not signed in right now."];
        }

        // Pick the sessions to kill: all, the one matching `which`, or the
        // single one. Several sessions without a pick → ask, don't guess.
        $kill = $sessions;
        if (! empty($a['all'])) {
            // all of them
        } elseif ($sessions->count() > 1) {
            if (($which = mb_strtolower(trim((string) ($a['which'] ?? '')))) === '') {
                $list = $sessions->map(fn ($s) => "'" . $this->monitorSessionDesc($s) . "'")->implode('; ');
                return ['summary' => "{$target->name} has {$sessions->count()} live sessions — {$list}. Say 'all' to end every one, or describe which (" . '"the one on ' . $this->monitorPageLabel($sessions->first()->page) . '"' . ")."];
            }
            $kill = $sessions->filter(fn ($s) => str_contains(mb_strtolower($this->monitorSessionDesc($s)), $which)
                || str_contains(mb_strtolower((string) ($s->page ?? '')), $which)
                || str_contains(mb_strtolower((string) ($s->ip_address ?? '')), $which))->values();
            if ($kill->isEmpty()) {
                return ['summary' => "None of {$target->name}'s live sessions match '{$which}' — " . $sessions->map(fn ($s) => "'" . $this->monitorSessionDesc($s) . "'")->implode('; ') . '.'];
            }
            if ($kill->count() > 1) {
                $list = $kill->map(fn ($s) => "'" . $this->monitorSessionDesc($s) . "'")->implode('; ');
                return ['summary' => "'{$which}' still matches {$kill->count()} sessions — {$list}. Be more specific or say 'all'."];
            }
        }

        // Never let the assistant kill the very session this chat runs on —
        // confirming would sign the user out mid-conversation.
        $own = session()->getId();
        if ($kill->contains(fn ($s) => $s->session_id === $own)) {
            if ($kill->count() === 1) {
                return ['summary' => 'That is YOUR own session — ending it signs you out mid-chat. Open the monitor page and use another device or browser if you really want it gone.'];
            }
            $kill = $kill->reject(fn ($s) => $s->session_id === $own)->values();
            if ($kill->isEmpty()) {
                return ['summary' => 'Your own session is the only match — refusing to sign you out mid-chat.'];
            }
        }

        // Mirror the controller's company/branch guards BEFORE minting a
        // token — a restricted manager must never get a hopeful preview for
        // a session the endpoint will refuse.
        foreach ($kill as $s) {
            if ($block = $this->monitorSessionBlocker($s, $target, $user)) {
                return ['summary' => $block];
            }
        }

        $ids = $kill->pluck('session_id')->sort()->values()->all();
        $scope = 'sess:' . md5(implode(',', $ids));
        $desc = $kill->count() === 1
            ? "end {$target->name}'s session ({$this->monitorSessionDesc($kill->first())})"
            : "end ALL {$kill->count()} of {$target->name}'s live sessions";
        $what = "{$desc} — they are signed out on their very next click; a log entry is written";

        if (! self::confirmTokenValid($a, 'force_logout_session', $scope, $user)) {
            return $this->monitorPreview($a, $user, 'force_logout_session', $scope, $what);
        }

        $ctrl = app(PresenceController::class);
        $done = 0;
        $failed = [];
        foreach ($kill as $s) {
            $req = $this->monitorRequest([], $user);
            $res = $this->callSalesEndpoint(fn () => $ctrl->destroy($req, $s->session_id));
            if (is_array($res)) {
                $failed[] = $this->monitorSessionDesc($s);
            } else {
                $done++;
            }
        }
        if ($failed) {
            return ['summary' => "Ended {$done} of " . count($ids) . " session(s); refused on: " . implode('; ', $failed) . ' (likely a scope restriction — try the page for detail).'];
        }
        return ['summary' => $kill->count() === 1
            ? "Done — {$target->name} is signed out on their next click ({$this->monitorSessionDesc($kill->first())})."
            : "Done — all {$done} of {$target->name}'s live sessions are ended."];
    }

    /**
     * Replicates PresenceController::destroy's scope checks so previews
     * refuse early with the same outcome — company match, then the
     * restricted-manager branch check (bare sessions resolve through the
     * target's memberships just like the endpoint).
     */
    private function monitorSessionBlocker(object $s, $target, $user): ?string
    {
        if ($user->isSuperadmin()) {
            return null;
        }
        $cid = (int) session('current_company_id');
        $db = \Illuminate\Support\Facades\DB::class;

        if ($s->p_company !== null) {
            if ((int) $s->p_company !== $cid) {
                return 'That session belongs to another company — outside your scope.';
            }
        } else {
            $member = $db::table('company_user')->where('user_id', $target->id)->where('company_id', $cid)->exists()
                || $db::table('branch_user')->join('branches', 'branches.id', '=', 'branch_user.branch_id')
                    ->where('branch_user.user_id', $target->id)->where('branches.company_id', $cid)->exists();
            if (! $member) {
                return 'That session belongs to another company — outside your scope.';
            }
        }

        $branches = $user->accessibleBranchIds($cid); // null = unrestricted
        if ($branches !== null) {
            if ($s->p_branch !== null) {
                if (! in_array((int) $s->p_branch, $branches, true)) {
                    return 'That session is outside your branch access.';
                }
            } else {
                $shared = $db::table('branch_user')
                    ->where('user_id', $target->id)
                    ->whereIn('branch_id', $branches ?: [-1])->exists();
                if (! $shared) {
                    return 'That session is outside your branch access.';
                }
            }
        }
        return null;
    }

    /** One live session described for a human — page label + device + age. */
    private function monitorSessionDesc(object $s): string
    {
        $agent = app(\Modules\SystemMonitor\Services\ProbeService::class)->parseAgent($s->user_agent ?? null);
        $age = $this->monitorAgo(max(0, now()->getTimestamp() - (int) $s->last_activity));
        $page = $this->monitorPageLabel($s->page ?? null);
        return ($s->page ? "on {$page}" : 'no page reported')
            . ', ' . $agent['browser'] . ' on ' . $agent['os']
            . ', last seen ' . $age;
    }

    private function t_block_ip_address(array $a, $user): array
    {
        // The controller's own gate — manual bans are global pre-auth
        // enforcement, so even a tenant system_monitor.manage holder
        // cannot place one. Refuse before a token exists.
        if (! $user->isSuperadmin()) {
            return ['summary' => 'Blocking a network address is a platform-level control — it reaches every company at once, so only a superadmin can place blocks. The page offers it to superadmins only.'];
        }

        $ip = trim((string) ($a['ip'] ?? ''));
        if ($ip === '') {
            return ['summary' => 'Which address should be blocked? Give the IP, e.g. 41.90.10.5.'];
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return ['summary' => "'{$ip}' is not a valid address — give the IP as written, e.g. 41.90.10.5."];
        }

        $blocks = app(\Modules\SystemMonitor\Services\IpBlockService::class);
        if ($blocks->isAllowlisted($ip)) {
            return ['summary' => "{$ip} is on the never-block list (loopback or a configured safe range) — it cannot be blocked."];
        }
        if ($ip === request()->ip()) {
            return ['summary' => "That is the address this chat is running on — blocking it would cut you off mid-conversation. Refusing; use a different device or the page if you truly mean it."];
        }

        $existing = \Modules\SystemMonitor\Models\BlockedIp::active()->where('ip_address', $ip)->first();
        if ($existing) {
            $how = $existing->source === 'auto'
                ? 'an automatic block from a failed sign-in burst'
                : 'a block set by an administrator';
            return ['summary' => "{$ip} is already blocked — {$how}. Check the blocklist (list_blocked_ips) for the live entry, or lift it first with unblock_ip_address."];
        }

        $minutes = (int) ($a['minutes'] ?? 0);
        $reason = trim((string) ($a['reason'] ?? '')) ?: 'Manually blocked';
        $duration = $minutes > 0 ? "for {$minutes} minute(s)" : 'until it is lifted';

        $what = "block {$ip} {$duration} — EVERYONE on that address is refused immediately, including people already signed in (shared networks like carrier NATs can carry innocent users); reason: {$reason}; a log entry and an alert are written";
        $scope = 'block:' . md5($ip . '|' . $reason . '|' . $minutes);
        if (! self::confirmTokenValid($a, 'block_ip_address', $scope, $user)) {
            return $this->monitorPreview($a, $user, 'block_ip_address', $scope, $what);
        }

        $req = $this->monitorRequest([
            'ip_address' => $ip,
            'reason' => $reason,
            'minutes' => $minutes,
        ], $user);
        $res = $this->callSalesEndpoint(fn () => app(BlockedIpsController::class)->store($req, $blocks));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => "Blocked — {$ip} is refused at sign-in and everywhere else {$duration}."];
    }

    private function t_unblock_ip_address(array $a, $user): array
    {
        if (! $user->isSuperadmin()) {
            return ['summary' => 'Lifting a network block is a platform-level control — blocks apply to every company at once, so only a superadmin can lift them.'];
        }

        $ip = trim((string) ($a['ip'] ?? ''));
        if ($ip === '') {
            return ['summary' => 'Which blocked address should be lifted? Give the IP, e.g. 41.90.10.5.'];
        }
        $block = \Modules\SystemMonitor\Models\BlockedIp::active()->where('ip_address', $ip)->first();
        if (! $block) {
            return ['summary' => "No active block on {$ip} — check the blocklist (list_blocked_ips) for what is actually blocked."];
        }

        $what = "lift the block on {$ip} — everyone on that address can sign in and browse again immediately; a log entry is written";
        $scope = 'unblock:' . $block->id;
        if (! self::confirmTokenValid($a, 'unblock_ip_address', $scope, $user)) {
            return $this->monitorPreview($a, $user, 'unblock_ip_address', $scope, $what);
        }

        $req = $this->monitorRequest([], $user);
        $blocks = app(\Modules\SystemMonitor\Services\IpBlockService::class);
        $res = $this->callSalesEndpoint(fn () => app(BlockedIpsController::class)->destroy($block, $req, $blocks));
        if (is_array($res)) {
            return $res;
        }

        return ['summary' => "Lifted — {$ip} can sign in and browse again."];
    }

    private function monitorPreview(array $a, $user, string $tool, string $scope, string $what): array
    {
        return [
            'summary' => "PREVIEW ONLY — nothing changed yet: {$what}. Show this, ask the user to confirm, then call again with confirm_token.",
            'data' => [
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->monitorPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
        ];
    }

    private function monitorPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        \Illuminate\Support\Facades\Cache::put('assist-monitor-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingMonitorConfirmation($user): ?array
    {
        $pending = \Illuminate\Support\Facades\Cache::get('assist-monitor-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = \Illuminate\Support\Facades\Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
