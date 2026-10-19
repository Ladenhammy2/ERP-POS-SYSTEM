<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;

/**
 * Security panel — auth events from audit_logs plus lockout state from
 * users. No writes.
 */
class SecurityController extends Controller
{
    use ScopeCompanies;

    // Both denial flavours: login_failed = wrong password (written per
    // attempt), login_denied = locked/deactivated account refused.
    // ip_blocked/ip_unbanned are written under module 'system_monitor' —
    // the action names are unique enough that no module filter is needed.
    private const AUTH_ACTIONS = ['login', 'login_failed', 'login_denied', 'login_new_device', 'login_new_ip', 'account_locked', 'logout', 'password_changed', 'password_reset', 'impersonate', 'session_revoked', 'ip_blocked', 'ip_unbanned'];

    public function index(Request $request)
    {
        $companies = $this->scopeCompanyIds($request);
        $branches = $this->scopeBranchIds($request);

        $events = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('companies as c', 'c.id', '=', 'a.company_id')
            ->whereIn('a.action', self::AUTH_ACTIONS)
            ->when($companies !== null, fn ($q) => $q->whereIn('a.company_id', $companies))
            ->orderByDesc('a.id')
            ->select([
                'a.id', 'a.action', 'a.description', 'a.ip_address', 'a.created_at',
                'u.name as user_name', 'c.name as company_name',
            ]);

        $this->applyBranchScope($events, $branches, 'a.branch_id');

        $events = $events->paginate($request->integer('per_page', 25));

        // Currently-locked / recently-failed accounts, scoped the same way.
        $locked = DB::table('users as u')
            ->leftJoin('companies as c', 'c.id', '=', DB::raw('(SELECT cu.company_id FROM company_user cu WHERE cu.user_id = u.id LIMIT 1)'))
            ->where(function ($q) {
                $q->where('u.locked_until', '>', now())->orWhere('u.failed_login_count', '>', 0);
            })
            ->when($companies !== null, function ($q) use ($companies) {
                $q->where(function ($w) use ($companies) {
                    $this->whereSessionMember($w, $companies, 'u.id');
                });
            })
            // Branch-restricted viewers only see accounts holding at least one
            // of their branches — company-wide lockout state stays admin-only.
            ->when($branches !== null, function ($q) use ($branches) {
                $ids = array_values(array_filter($branches, fn ($i) => $i !== 0));
                $q->whereExists(fn ($e) => $e->select(DB::raw(1))->from('branch_user')
                    ->whereColumn('branch_user.user_id', 'u.id')
                    ->whereIn('branch_user.branch_id', $ids ?: [-1]));
            })
            ->select(['u.id', 'u.name', 'u.email', 'u.failed_login_count', 'u.locked_until', 'u.last_login_at', 'u.last_login_ip', 'c.name as company_name'])
            ->limit(50)
            ->get();

        // Failed logins per IP over the last hour — brute-force clusters.
        $failedByIp = DB::table('audit_logs')
            ->whereIn('action', ['login_failed', 'login_denied'])
            ->where('created_at', '>=', now()->subHour())
            ->when($companies !== null, fn ($q) => $q->whereIn('company_id', $companies))
            ->select('ip_address', DB::raw('COUNT(*) as attempts'), DB::raw('MAX(created_at) as last_at'))
            ->groupBy('ip_address')
            ->orderByDesc('attempts');
        $this->applyBranchScope($failedByIp, $branches, 'branch_id');
        $failedByIp = $failedByIp->limit(20)->get();

        // Active IP blocks — box-wide records (with the attributed company
        // name); any monitor viewer may see them, manage lifts them.
        $blocked = app(\Modules\SystemMonitor\Services\IpBlockService::class)->active();

        // Paginator keys land under 'events' so the tab's DataTable and the
        // side panels share one response without colliding keys.
        return response()->json(array_merge($events->toArray(), [
            'captured_at' => now()->toIso8601String(),
            'locked_accounts' => $locked,
            'failed_by_ip' => $failedByIp,
            'blocked_ips' => $blocked,
        ]));
    }
}
