<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;

/**
 * Live activity feed — reads audit_logs directly (it IS the activity
 * trail); the filters below surface it in monitor form. "Sensitive"
 * restricts to actions that move money, data or access.
 */
class ActivityController extends Controller
{
    use ScopeCompanies;

    private const SENSITIVE_ACTIONS = [
        'session_revoked', 'login_failed', 'login_denied', 'login_new_device', 'login_new_ip', 'account_locked', 'impersonate',
        'ip_blocked', 'ip_unbanned',
        'sale_return', 'credit_override', 'tax_override', 'price_override',
        'delete', 'force_delete', 'restore', 'role_assigned', 'permissions_assigned',
        'approve_role', 'reject_role', 'password_reset', 'settings_updated',
    ];

    public function index(Request $request)
    {
        $companies = $this->scopeCompanyIds($request);
        $branches = $this->scopeBranchIds($request);

        $rows = DB::table('audit_logs as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->leftJoin('companies as c', 'c.id', '=', 'a.company_id')
            ->when($companies !== null, fn ($q) => $q->whereIn('a.company_id', $companies))
            ->when($request->filled('user_id'), fn ($q) => $q->where('a.user_id', $request->integer('user_id')))
            ->when($request->filled('module'), fn ($q) => $q->where('a.module', $request->string('module')))
            ->when($request->filled('action'), fn ($q) => $q->where('a.action', $request->string('action')))
            ->when($request->boolean('sensitive'), fn ($q) => $q->whereIn('a.action', self::SENSITIVE_ACTIONS))
            ->when($request->filled('search'), function ($q) use ($request) {
                $s = '%'.$request->string('search').'%';
                $q->where(fn ($w) => $w->where('a.description', 'like', $s)
                    ->orWhere('a.subject_name', 'like', $s)
                    ->orWhere('u.name', 'like', $s));
            })
            ->orderByDesc('a.id')
            ->select([
                'a.id', 'a.module', 'a.action', 'a.subject_type', 'a.subject_id',
                'a.subject_name', 'a.description', 'a.ip_address', 'a.created_at',
                'u.name as user_name', 'c.name as company_name',
            ]);

        // Restricted viewers see only events at their branches — a NULL
        // branch_id is a company-level event and stays hidden from them.
        $this->applyBranchScope($rows, $branches, 'a.branch_id');

        $rows = $rows->paginate($request->integer('per_page', 25));

        // Top-level paginator keys — useServerTable reads them directly.
        return response()->json(array_merge($rows->toArray(), [
            'captured_at' => now()->toIso8601String(),
            'sensitive_actions' => self::SENSITIVE_ACTIONS,
        ]));
    }
}
