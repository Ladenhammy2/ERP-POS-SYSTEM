<?php

namespace Modules\SystemMonitor\Services;

use App\Models\HRMbot\AuditLog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Models\BlockedIp;
use Modules\SystemMonitor\Models\SystemAlert;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * IP blocklist. Enforcement lives in the BlockBannedIp middleware; this
 * service owns the storage, the per-request cache fast path, and the
 * ban/unban write path (row + alert + audit in one transaction — the
 * audit row is what notifies, via the SecurityAlertMap bridge).
 *
 * Two ban strengths:
 *  - `auto` (collector, failed-login bursts) blocks GUEST requests only —
 *    it stops sign-in attempts, but users already signed in on the same
 *    address keep working. Mobile carriers put many phones behind one
 *    public IP (carrier-grade NAT); a full ban would lock out every
 *    customer on that carrier IP.
 *  - `manual` (an admin's decision) blocks everything.
 */
class IpBlockService
{
    private const CACHE_KEY = 'sm:blocked_ips:v2';
    private const CACHE_TTL = 60; // seconds — a ban lands within a minute even without invalidation

    /**
     * Fast path for the middleware: cached map of active IP → whether the
     * ban is full (manual) or guest-only (auto).
     */
    public function isBlocked(?string $ip, bool $authenticated = false): bool
    {
        if (! $ip) {
            return false;
        }

        try {
            $map = Cache::remember(self::CACHE_KEY, self::CACHE_TTL, function () {
                $map = [];
                foreach (BlockedIp::active()->get(['ip_address', 'source']) as $row) {
                    $map[$row->ip_address] = ($map[$row->ip_address] ?? false) || $row->source !== 'auto';
                }

                return $map;
            });
        } catch (\Throwable $e) {
            // A cache/DB failure must fail OPEN-ish: check the table
            // directly once rather than locking everyone out over a
            // cache outage — but a table outage lets traffic through.
            try {
                return BlockedIp::active()->where('ip_address', $ip)
                    ->when($authenticated, fn ($q) => $q->where('source', '!=', 'auto'))
                    ->exists();
            } catch (\Throwable $e2) {
                return false;
            }
        }

        if (! array_key_exists($ip, $map)) {
            return false;
        }

        return $map[$ip] || ! $authenticated;
    }

    /** Currently active blocks (for the Security panel). */
    public function active()
    {
        return BlockedIp::active()
            ->leftJoin('users as u', 'u.id', '=', 'sm_blocked_ips.created_by')
            ->leftJoin('companies as c', 'c.id', '=', 'sm_blocked_ips.company_id')
            ->orderByDesc('sm_blocked_ips.id')
            ->select(['sm_blocked_ips.*', 'u.name as created_by_name', 'c.name as company_name'])
            ->limit(100)
            ->get();
    }

    /**
     * Ban an IP. No-ops (returns the existing block) when the IP is
     * already actively blocked or allowlisted/unspecified.
     *
     * @param  int|null  $minutes  NULL or 0 = permanent
     */
    public function ban(string $ip, string $reason, string $source, ?int $companyId = null, ?int $minutes = null, ?int $byUserId = null): ?BlockedIp
    {
        $ip = substr(trim($ip), 0, 45);
        if ($ip === '' || $this->isAllowlisted($ip)) {
            return null;
        }

        $minutes = (int) $minutes;

        return DB::transaction(function () use ($ip, $reason, $source, $companyId, $minutes, $byUserId) {
            $existing = BlockedIp::active()->where('ip_address', $ip)->first();
            if ($existing) {
                // Re-ban refreshes expiry/evidence — the record of the
                // original block stays intact. A manual ban upgrades an
                // auto (guest-only) block to a full one; an auto re-ban
                // never downgrades or shortens a manual block.
                if ($existing->source !== 'auto' && $source === 'auto') {
                    return $existing;
                }
                $existing->update([
                    'reason' => $reason,
                    'source' => $source,
                    'created_by' => $byUserId ?? $existing->created_by,
                    'expires_at' => $minutes > 0 ? now()->addMinutes($minutes) : null,
                ]);
                Cache::forget(self::CACHE_KEY);

                return $existing;
            }

            $block = BlockedIp::create([
                'ip_address' => $ip,
                'company_id' => $companyId,
                'reason' => $reason,
                'source' => $source,
                'created_by' => $byUserId,
                'expires_at' => $minutes > 0 ? now()->addMinutes($minutes) : null,
            ]);

            SystemAlert::raise(
                'ip_blocked', $companyId, 'warning',
                __('IP :ip blocked: :reason', ['ip' => $ip, 'reason' => $reason]),
                ['ip' => $ip, 'source' => $source, 'reason' => $reason],
                "ip:{$ip}"
            );

            if ($companyId) {
                AuditLog::create([
                    'company_id' => $companyId,
                    'user_id' => $byUserId,
                    'module' => 'system_monitor',
                    'action' => 'ip_blocked',
                    'subject_type' => 'BlockedIp',
                    'subject_id' => $block->id,
                    'subject_name' => $ip,
                    'description' => $reason,
                    'old_values' => null,
                    'new_values' => null,
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);
            }

            Cache::forget(self::CACHE_KEY);

            return $block;
        });
    }

    /** Lift a block — a BlockedIp row, or every active block for an IP string. */
    public function revoke(BlockedIp|string $target, ?int $byUserId = null): int
    {
        return DB::transaction(function () use ($target, $byUserId) {
            $rows = $target instanceof BlockedIp
                ? collect([$target])
                : BlockedIp::active()->where('ip_address', $target)->get();
            $rows = $rows->filter(fn ($r) => $r->revoked_at === null
                && ($r->expires_at === null || $r->expires_at->isFuture()));

            if ($rows->isEmpty()) {
                return 0;
            }

            BlockedIp::whereIn('id', $rows->pluck('id'))->update([
                'revoked_at' => now(),
                'revoked_by' => $byUserId,
            ]);

            foreach ($rows as $row) {
                if (! $row->company_id) {
                    continue;
                }
                AuditLog::create([
                    'company_id' => $row->company_id,
                    'user_id' => $byUserId,
                    'module' => 'system_monitor',
                    'action' => 'ip_unbanned',
                    'subject_type' => 'BlockedIp',
                    'subject_id' => $row->id,
                    'subject_name' => $row->ip_address,
                    'description' => 'IP block removed',
                    'old_values' => null,
                    'new_values' => null,
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);
            }

            Cache::forget(self::CACHE_KEY);

            return $rows->count();
        });
    }

    /**
     * Never-ban addresses — loopback plus the configured allowlist, which
     * accepts single IPs or CIDR ranges (e.g. an office or carrier range).
     */
    public function isAllowlisted(string $ip): bool
    {
        $allow = array_values(array_filter(array_merge(
            ['127.0.0.1', '::1'],
            (array) config('systemmonitor.ip_blocking.allowlist', [])
        )));

        try {
            return IpUtils::checkIp($ip, $allow);
        } catch (\Throwable $e) {
            return in_array($ip, $allow, true);
        }
    }

    /**
     * A shared network — enough DIFFERENT users have signed in from this
     * address recently that it is almost certainly a carrier NAT, office
     * or shop connection, not an attacker's box. Auto-banning it would
     * hurt real users, so the collector alerts instead.
     */
    public function isSharedNetwork(string $ip): bool
    {
        $cfg = config('systemmonitor.ip_blocking', []);
        $minUsers = (int) ($cfg['shared_ip_min_users'] ?? 3);
        if ($minUsers <= 0) {
            return false;
        }

        return DB::table('audit_logs')
            ->where('action', 'login')
            ->where('ip_address', $ip)
            ->where('created_at', '>=', now()->subHours((int) ($cfg['shared_ip_lookback_hours'] ?? 24)))
            ->distinct()
            ->count('user_id') >= $minUsers;
    }

    public function clearCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
