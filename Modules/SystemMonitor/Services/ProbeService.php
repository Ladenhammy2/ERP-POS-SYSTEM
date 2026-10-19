<?php

namespace Modules\SystemMonitor\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Server/app probes for the System Monitor. Every probe returns null
 * (or a "null when unavailable" shape) rather than throwing — a monitor
 * page that 500s because /proc is unreadable is useless, and Windows
 * dev boxes legitimately lack the Linux sources.
 */
class ProbeService
{
    /** [1m, 5m, 15m] load averages — Linux only; null on Windows. */
    public function loadAvg(): ?array
    {
        if (! function_exists('sys_getloadavg')) {
            return null;
        }
        $load = @sys_getloadavg();
        if (! is_array($load) || count($load) < 3) {
            return null;
        }

        return ['1m' => round($load[0], 2), '5m' => round($load[1], 2), '15m' => round($load[2], 2)];
    }

    /** ['total_mb'=>x,'used_mb'=>y,'pct'=>z] — Linux /proc/meminfo only. */
    public function memory(): ?array
    {
        if (! is_readable('/proc/meminfo')) {
            return null;
        }
        $info = @file_get_contents('/proc/meminfo');
        if (! $info) {
            return null;
        }
        preg_match('/MemTotal:\s+(\d+)/', $info, $t);
        preg_match('/MemAvailable:\s+(\d+)/', $info, $a);
        if (empty($t[1]) || empty($a[1])) {
            return null;
        }
        $total = (int) $t[1] / 1024;
        $used = $total - ((int) $a[1] / 1024);

        return [
            'total_mb' => round($total),
            'used_mb' => round($used),
            'pct' => $total > 0 ? round($used / $total * 100, 1) : null,
        ];
    }

    /** Disk usage of the drive hosting the app — portable. */
    public function disk(): ?array
    {
        $total = @disk_total_space(base_path());
        $free = @disk_free_space(base_path());
        if (! $total || $free === false) {
            return null;
        }
        $used = $total - $free;

        return [
            'total_gb' => round($total / 1073741824, 1),
            'used_gb' => round($used / 1073741824, 1),
            'free_gb' => round($free / 1073741824, 1),
            'pct' => round($used / $total * 100, 1),
        ];
    }

    /** DB size + live connection/thread counts (account-scoped on shared hosts). */
    public function database(): ?array
    {
        try {
            $dbName = DB::connection()->getDatabaseName();
            $size = DB::table('information_schema.TABLES')
                ->where('TABLE_SCHEMA', $dbName)
                ->selectRaw('SUM(DATA_LENGTH + INDEX_LENGTH) as bytes')
                ->value('bytes');

            $status = collect(DB::select('SHOW GLOBAL STATUS'))
                ->keyBy('Variable_name');

            return [
                'size_mb' => $size ? round($size / 1048576, 1) : null,
                'threads_connected' => (int) ($status['Threads_connected']->Value ?? 0),
                'queries' => (int) ($status['Queries']->Value ?? 0),
                'uptime_seconds' => (int) ($status['Uptime']->Value ?? 0),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Queue depth — the app drains `jobs` via the scheduled worker. */
    public function queue(): ?array
    {
        try {
            return [
                'pending' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
                'failed' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
                'oldest_pending_at' => Schema::hasTable('jobs')
                    ? DB::table('jobs')->min('available_at') : null,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Session counts by the active/idle windows (users only). */
    public function sessions(): array
    {
        $activeCut = now()->subSeconds((int) config('systemmonitor.active_window_seconds', 300))->getTimestamp();
        $idleCut = now()->subSeconds((int) config('systemmonitor.idle_window_seconds', 900))->getTimestamp();

        $rows = DB::table('sessions')
            ->whereNotNull('user_id')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(last_activity >= ?) as active', [$activeCut])
            ->selectRaw('SUM(last_activity >= ? AND last_activity < ?) as idle', [$idleCut, $activeCut])
            ->selectRaw('COUNT(DISTINCT user_id) as users')
            ->first();

        return [
            'total' => (int) ($rows->total ?? 0),
            'active' => (int) ($rows->active ?? 0),
            'idle' => (int) ($rows->idle ?? 0),
            'users' => (int) ($rows->users ?? 0),
        ];
    }

    /**
     * Mean sampled response time since the last drain — Cache::pull
     * resets the pair atomically-ish so the next window starts clean.
     */
    public function drainResponseTimes(): ?int
    {
        try {
            $n = (int) Cache::pull('sm:rt:n', 0);
            $ms = (int) Cache::pull('sm:rt:ms', 0);

            return $n > 0 ? (int) round($ms / $n) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Peek (no drain) for the live overview tile. */
    public function currentResponseTimeMs(): ?int
    {
        try {
            $n = (int) Cache::get('sm:rt:n', 0);
            $ms = (int) Cache::get('sm:rt:ms', 0);

            return $n > 0 ? (int) round($ms / $n) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Rough browser/OS labels — no dependency, display only. */
    public function parseAgent(?string $agent): array
    {
        if (! $agent) {
            return ['browser' => 'Unknown', 'os' => 'Unknown'];
        }

        $browser = match (true) {
            str_contains($agent, 'Edg') => 'Edge',
            str_contains($agent, 'OPR') || str_contains($agent, 'Opera') => 'Opera',
            str_contains($agent, 'Chrome') => 'Chrome',
            str_contains($agent, 'Firefox') => 'Firefox',
            str_contains($agent, 'Safari') => 'Safari',
            default => 'Other',
        };
        $os = match (true) {
            str_contains($agent, 'Windows NT') => 'Windows',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Mac OS X') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Other',
        };

        return ['browser' => $browser, 'os' => $os];
    }
}
