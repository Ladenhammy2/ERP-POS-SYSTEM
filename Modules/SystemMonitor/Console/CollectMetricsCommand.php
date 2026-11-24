<?php

namespace Modules\SystemMonitor\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\SystemMonitor\Models\SystemAlert;
use Modules\SystemMonitor\Models\SystemMetric;
use Modules\SystemMonitor\Services\ProbeService;

/**
 * system-monitor:collect — scheduled everyMinute (registered by the
 * provider, so it vanishes with the module). Writes one server-level
 * metrics row + one row per company, evaluates the alert rules, then
 * prunes aged data.
 */
class CollectMetricsCommand extends Command
{
    protected $signature = 'system-monitor:collect';

    protected $description = 'Sample server + per-company metrics, evaluate alert rules, prune old monitor data.';

    public function handle(ProbeService $probe): int
    {
        $now = now();
        $activeCut = $now->copy()->subSeconds((int) config('systemmonitor.active_window_seconds', 300))->getTimestamp();
        $queue = $probe->queue();
        $disk = $probe->disk();
        $load = $probe->loadAvg();
        $mem = $probe->memory();
        $db = $probe->database();
        $sess = $probe->sessions();

        // ── 1. Server-level row (company_id NULL) ─────────────────────
        SystemMetric::create([
            'company_id' => null,
            'captured_at' => $now,
            'cpu_load_1' => $load['1m'] ?? null,
            'cpu_load_5' => $load['5m'] ?? null,
            'cpu_load_15' => $load['15m'] ?? null,
            'mem_pct' => $mem['pct'] ?? null,
            'disk_used_pct' => $disk['pct'] ?? null,
            'db_size_mb' => $db['size_mb'] ?? null,
            'db_threads' => $db['threads_connected'] ?? null,
            'queue_pending' => $queue['pending'] ?? null,
            'queue_failed' => $queue['failed'] ?? null,
            'resp_ms_avg' => $probe->drainResponseTimes(),
            'active_sessions' => $sess['total'],
        ]);

        // ── 2. Per-company business row ───────────────────────────────
        $companyIds = DB::table('companies')->pluck('id');
        foreach ($companyIds as $cid) {
            SystemMetric::create([
                'company_id' => $cid,
                'captured_at' => $now,
                'active_users' => DB::table('sessions as s')
                    ->leftJoin('sm_user_presence as p', 'p.session_id', '=', 's.id')
                    ->whereNotNull('s.user_id')
                    ->where('s.last_activity', '>=', $activeCut)
                    ->where('p.company_id', $cid)
                    ->distinct()->count('s.user_id'),
                'open_registers' => DB::table('pos_registers')->where('company_id', $cid)->where('status', 'OPEN')->count(),
                'sales_last_min' => DB::table('sales')->where('company_id', $cid)->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES)
                    ->where('created_at', '>=', $now->copy()->subMinute())->count(),
            ]);
        }

        // ── 3. Alert rules ────────────────────────────────────────────
        $this->evaluateAlerts($probe, $load, $disk, $queue, $activeCut);

        // ── 4. Pruning ────────────────────────────────────────────────
        SystemMetric::where('captured_at', '<', $now->copy()->subDays((int) config('systemmonitor.metrics_retention_days', 7)))->delete();
        SystemAlert::where('status', SystemAlert::STATUS_RESOLVED)
            ->where('resolved_at', '<', $now->copy()->subDays((int) config('systemmonitor.resolved_alerts_retention_days', 30)))
            ->delete();
        // Presence rows whose session is gone or stale past the window.
        $maxAge = $now->copy()->subHours((int) config('systemmonitor.presence_max_age_hours', 24));
        DB::table('sm_user_presence as p')
            ->leftJoin('sessions as s', 's.id', '=', 'p.session_id')
            ->where(function ($q) use ($maxAge) {
                $q->whereNull('s.id')->orWhere('p.last_seen_at', '<', $maxAge);
            })
            ->delete();

        // Device-trust rows age out — next login from an aged-out device
        // re-baselines silently rather than alerting on ancient history.
        $trustCut = $now->copy()->subDays((int) config('systemmonitor.device_trust.retention_days', 90));
        DB::table('sm_known_devices')->where('last_seen_at', '<', $trustCut)->delete();
        DB::table('sm_known_networks')->where('last_seen_at', '<', $trustCut)->delete();

        // Dead IP blocks age out after the retention window — a row is dead
        // once revoked or past expiry, and its end timestamp starts the clock.
        $deadCut = $now->copy()->subDays((int) config('systemmonitor.resolved_alerts_retention_days', 30));
        DB::table('sm_blocked_ips')
            ->where(function ($q) use ($deadCut) {
                $q->where('revoked_at', '<', $deadCut)
                    ->orWhere(function ($w) use ($deadCut) {
                        $w->whereNull('revoked_at')->where('expires_at', '<', $deadCut);
                    });
            })->delete();

        return self::SUCCESS;
    }

    /**
     * Raise-or-clear per rule. One OPEN row per (rule, company); clearing
     * a rule auto-resolves its open row. Alerts also fan out through the
     * Notifications module when it's enabled.
     */
    private function evaluateAlerts(ProbeService $probe, ?array $load, ?array $disk, ?array $queue, int $activeCut): void
    {
        $cfg = config('systemmonitor.alerts', []);

        // CPU: 1-min load over ~logical core count * threshold, sustained
        // across N consecutive samples (metrics history = memory of it).
        if ($load && ($load['1m'] ?? 0) > 0) {
            $cores = max(1, (int) (shell_exec('nproc 2>/dev/null') ?: 1));
            $pct = ($load['1m'] / $cores) * 100;
            $sustained = (int) ($cfg['cpu_sustained_samples'] ?? 3);
            $recent = SystemMetric::whereNull('company_id')->orderByDesc('captured_at')->limit($sustained - 1)
                ->pluck('cpu_load_1')->all();
            $over = $pct > (float) ($cfg['cpu_percent'] ?? 85)
                && collect($recent)->every(fn ($l) => $l !== null && ($l / $cores) * 100 > (float) ($cfg['cpu_percent'] ?? 85));
            if (count($recent) >= $sustained - 1 && $over) {
                $this->fireAlert('cpu_high', null, 'critical',
                    __('Server CPU load high: :load for :n+ minutes', ['load' => $load['1m'], 'n' => $sustained]), ['load' => $load, 'pct' => round($pct, 1)]);
            } else {
                SystemAlert::clear('cpu_high', null);
            }
        }

        if ($disk && ($disk['pct'] ?? 0) > (float) ($cfg['disk_percent'] ?? 90)) {
            $this->fireAlert('disk_full', null, 'critical',
                __('Disk usage at :pct% (:used GB of :total GB)', ['pct' => $disk['pct'], 'used' => $disk['used_gb'], 'total' => $disk['total_gb']]), $disk);
        } else {
            SystemAlert::clear('disk_full', null);
        }

        if ($queue) {
            if (($queue['failed'] ?? 0) > 0 || ($queue['pending'] ?? 0) > (int) ($cfg['queue_pending'] ?? 50)) {
                $this->fireAlert('queue_backlog', null, 'warning',
                    __('Queue: :pending pending, :failed failed', ['pending' => $queue['pending'], 'failed' => $queue['failed']]), $queue);
            } else {
                SystemAlert::clear('queue_backlog', null);
            }
        }

        // Failed logins per company in the last 10 minutes — both audit
        // actions count: login_failed (bad password) and login_denied
        // (locked/deactivated refusal).
        $threshold = (int) ($cfg['failed_logins_10m'] ?? 5);
        $byCompany = DB::table('audit_logs')
            ->whereIn('action', ['login_failed', 'login_denied'])
            ->where('created_at', '>=', now()->subMinutes(10))
            ->select('company_id', DB::raw('COUNT(*) as n'))
            ->groupBy('company_id')
            ->having('n', '>=', $threshold)
            ->pluck('n', 'company_id');
        foreach (DB::table('companies')->pluck('id') as $cid) {
            $n = (int) ($byCompany[$cid] ?? 0);
            if ($n >= $threshold) {
                $this->fireAlert('failed_logins', $cid, 'warning',
                    __(':n failed logins in the last 10 minutes', ['n' => $n]), ['attempts' => $n, 'window_min' => 10]);
            } else {
                SystemAlert::clear('failed_logins', $cid);
            }
        }

        // Auto IP blocking — a single source IP producing a burst of
        // failed-auth audit rows gets network-level banned. box-wide:
        // the attacker's reach isn't limited to the tenant they probed.
        $ipCfg = config('systemmonitor.ip_blocking', []);
        if (($ipCfg['enabled'] ?? true) && ($ipCfg['auto_ban'] ?? true)) {
            $banWindow = (int) ($ipCfg['window_minutes'] ?? 10);
            $banThreshold = (int) ($ipCfg['ban_threshold'] ?? 20);
            $banMinutes = (int) ($ipCfg['ban_minutes'] ?? 30);
            $blocks = app(\Modules\SystemMonitor\Services\IpBlockService::class);

            $offenders = DB::table('audit_logs')
                ->whereIn('action', ['login_failed', 'login_denied'])
                ->where('created_at', '>=', now()->subMinutes($banWindow))
                ->whereNotNull('ip_address')
                ->where('ip_address', '!=', '')
                ->select('ip_address', 'company_id', DB::raw('COUNT(*) as n'))
                ->groupBy('ip_address', 'company_id')
                ->having('n', '>=', $banThreshold)
                ->get();

            foreach ($offenders as $o) {
                if ($blocks->isAllowlisted($o->ip_address)) {
                    continue;
                }
                // Several different users signed in from here recently —
                // a carrier NAT / office / shop connection. Banning it would
                // lock out real users, so flag it for a human instead.
                if ($blocks->isSharedNetwork($o->ip_address)) {
                    SystemAlert::raise('shared_ip_burst', $o->company_id, 'warning',
                        __(':n failed logins in :window minutes from shared network :ip — not auto-banned (many users sign in from it); review and ban manually if needed', ['n' => $o->n, 'window' => $banWindow, 'ip' => $o->ip_address]),
                        ['ip' => $o->ip_address, 'attempts' => $o->n, 'window_min' => $banWindow],
                        "ip:{$o->ip_address}:shared");
                    continue;
                }
                $blocks->ban(
                    $o->ip_address,
                    __(':n failed logins in :window minutes — auto-banned', ['n' => $o->n, 'window' => $banWindow]),
                    'auto',
                    $o->company_id,
                    $banMinutes,
                    null
                );
            }
        }

        // Registers: OPEN but cashier gone (idle), or open far too long.
        $idleMin = (int) ($cfg['register_idle_minutes'] ?? 30);
        $maxHrs = (int) ($cfg['register_max_hours'] ?? 16);
        $registers = DB::table('pos_registers as r')
            ->leftJoin('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('sessions as s', function ($j) {
                $j->on('s.user_id', '=', 'r.user_id')
                    ->whereRaw('s.last_activity = (SELECT MAX(last_activity) FROM sessions WHERE user_id = r.user_id)');
            })
            ->where('r.status', 'OPEN')
            ->select(['r.id', 'r.register_no', 'r.company_id', 'r.opened_at', 'u.name as cashier', 's.last_activity'])
            ->get();

        foreach ($registers as $reg) {
            $stale = $reg->last_activity === null || $reg->last_activity < now()->subMinutes($idleMin)->getTimestamp();
            if ($stale) {
                $this->fireAlert('register_idle', $reg->company_id, 'info',
                    __('Register :no is open but :cashier has been idle :min+ minutes', ['no' => $reg->register_no, 'cashier' => $reg->cashier, 'min' => $idleMin]),
                    ['register_id' => $reg->id]);
            } else {
                SystemAlert::clear('register_idle', $reg->company_id);
            }
            if ($reg->opened_at && now()->diffInHours($reg->opened_at) >= $maxHrs) {
                $this->fireAlert('register_unclosed', $reg->company_id, 'warning',
                    __('Register :no has been open over :hours hours — was it left overnight?', ['no' => $reg->register_no, 'hours' => $maxHrs]),
                    ['register_id' => $reg->id, 'opened_at' => (string) $reg->opened_at]);
            } else {
                SystemAlert::clear('register_unclosed', $reg->company_id);
            }
        }
    }

    /**
     * Alert labels for the security_alert template's {event} tag.
     */
    private static function alertLabels(): array
    {
        return [
            'cpu_high' => __('Server CPU load high'),
            'disk_full' => __('Disk nearly full'),
            'queue_backlog' => __('Queue backlog'),
            'failed_logins' => __('Repeated failed logins'),
            'register_idle' => __('Register idle'),
            'register_unclosed' => __('Register left open'),
        ];
    }

    /**
     * Raise the alert row AND notify — the Notifications module's
     * security_alert trigger carries it; absent the module the shim
     * no-ops and the Alerts tab still shows it.
     */
    private function fireAlert(string $rule, ?int $companyId, string $severity, string $message, array $context): void
    {
        $alert = SystemAlert::raise($rule, $companyId, $severity, $message, $context);

        // raise() refreshes an open row every collection cycle — notify
        // only when the breach first opens (or escalates severity), or
        // staff get a new bell alert every minute while it persists.
        if (! $alert->wasRecentlyCreated && ! $alert->wasChanged('severity')) {
            return;
        }

        // Company-scoped alerts notify that company; server-level alerts
        // fan out to every company (each one's template enablement and
        // recipient config decides whether anything actually sends).
        $targets = $companyId ? [$companyId] : DB::table('companies')->pluck('id')->all();
        foreach ($targets as $cid) {
            try {
                app(\App\Support\NotificationDispatcher::class)->triggerSystem('security_alert', $cid, array_merge([
                    'alert_rule' => $rule,
                    'alert_severity' => $severity,
                    'alert_message' => $message,
                    // The seeded security_alert template renders {event}/
                    // {actor}/{subject_name}/{detail}/{ip_address}/
                    // {occurred_at} — without them the bell shows literal
                    // placeholders.
                    'event' => (self::alertLabels()[$rule] ?? ucwords(str_replace('_', ' ', $rule))) . " ({$severity})",
                    'actor' => 'system monitor',
                    'subject_name' => $context['subject_name'] ?? ($companyId
                        ? (DB::table('companies')->where('id', $companyId)->value('name') ?? "company #{$companyId}")
                        : 'server-wide'),
                    'detail' => $message,
                    'ip_address' => '—',
                    'occurred_at' => now()->toDateTimeString(),
                ], $context));
            } catch (\Throwable $e) {
                // Never let notification delivery kill metrics collection.
            }
        }
    }
}
