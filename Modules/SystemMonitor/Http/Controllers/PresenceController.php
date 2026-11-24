<?php

namespace Modules\SystemMonitor\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\SystemMonitor\Http\Controllers\Concerns\ScopeCompanies;
use Modules\SystemMonitor\Models\UserPresence;
use Modules\SystemMonitor\Services\ProbeService;

/**
 * Online users: one row per live session, decorated with the presence row
 * (page, login time, resolved company/branch) when the SPA has pulsed.
 * Liveness itself is sessions.last_activity — updated by every request.
 */
class PresenceController extends Controller
{
    use ScopeCompanies;

    public function index(Request $request, ProbeService $probe)
    {
        $companies = $this->scopeCompanyIds($request);
        $branches = $this->scopeBranchIds($request);
        $activeCut = now()->subSeconds((int) config('systemmonitor.active_window_seconds', 300))->getTimestamp();
        $idleCut = now()->subSeconds((int) config('systemmonitor.idle_window_seconds', 900))->getTimestamp();

        $rows = DB::table('sessions as s')
            ->leftJoin('sm_user_presence as p', 'p.session_id', '=', 's.id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->leftJoin('roles as r', 'r.code', '=', 'u.role')
            ->leftJoin('companies as c', 'c.id', '=', 'p.company_id')
            ->leftJoin('branches as b', 'b.id', '=', 'p.branch_id')
            ->whereNotNull('s.user_id')
            ->where('s.last_activity', '>=', $idleCut) // beyond this they're gone
            ->when($companies !== null, function ($q) use ($companies) {
                $q->where(function ($inner) use ($companies) {
                    $inner->whereIn('p.company_id', $companies)
                        ->orWhere(function ($q2) use ($companies) {
                            $q2->whereNull('p.id');
                            $this->whereSessionMember($q2, $companies, 's.user_id');
                        });
                });
            })
            ->orderByDesc('s.last_activity')
            ->select([
                'p.id as presence_id', 's.id as session_id', 's.last_activity',
                'u.id as user_id', 'u.name', 'u.email', 'u.role',
                'r.name as role_name',
                'c.name as company_name', 'b.name as branch_name',
                DB::raw('COALESCE(p.ip_address, s.ip_address) as ip'),
                DB::raw('COALESCE(p.user_agent, s.user_agent) as agent'),
                'p.page', 'p.first_seen_at',
                'u.last_login_at',
            ]);

        // A non-null branch set restricts to presence rows at those branches;
        // never-pulsed sessions have no branch attribution and drop out.
        $this->applyBranchScope($rows, $branches, 'p.branch_id');

        $rows = $rows->limit(200)->get();

        return response()->json([
            'captured_at' => now()->toIso8601String(),
            'active_window_seconds' => (int) config('systemmonitor.active_window_seconds', 300),
            'rows' => $rows->map(function ($r) use ($activeCut, $probe) {
                $agent = $probe->parseAgent($r->agent);

                return [
                    'presence_id' => $r->presence_id,
                    'session_id' => $r->session_id,
                    'user' => ['id' => $r->user_id, 'name' => $r->name, 'email' => $r->email],
                    'role' => $r->role_name ?? $r->role,
                    'company' => $r->company_name,
                    'branch' => $r->branch_name,
                    'login_at' => $r->first_seen_at ?? $r->last_login_at,
                    'last_activity' => $r->last_activity,               // unix ts
                    'last_seen_seconds' => now()->getTimestamp() - $r->last_activity,
                    'status' => $r->last_activity >= $activeCut ? 'active' : 'idle',
                    'page' => $r->page,
                    'ip' => $r->ip,
                    'browser' => $agent['browser'],
                    'os' => $agent['os'],
                ];
            }),
        ]);
    }

    /**
     * Force-logout one session — deletes the session row (invalidates the
     * cookie) and its presence row, inside a transaction with the audit
     * row so neither can commit without the other.
     */
    public function destroy(Request $request, string $presence)
    {
        // Accepts a presence id OR a session id — sessions that never pulsed
        // have no presence row but must still be revocable.
        $row = UserPresence::find($presence) ?? UserPresence::where('session_id', $presence)->first();
        $bareSession = null;

        if (! $row) {
            $bareSession = DB::table('sessions')->where('id', $presence)->first();
            abort_unless($bareSession && $bareSession->user_id, 404);
        }

        $user = $request->user();
        $companies = $this->scopeCompanyIds($request);

        // Company admins can only kill sessions inside their own company.
        // For a bare session (no presence) the company comes from the
        // target user's memberships — an admin with no shared company
        // cannot touch it.
        if ($companies !== null) {
            // branch_user has no company_id — membership resolves via branches.
            $allowed = $row
                ? in_array($row->company_id, $companies)
                : DB::table('company_user')->where('user_id', $bareSession->user_id)->whereIn('company_id', $companies)->exists()
                    || DB::table('branch_user')
                        ->join('branches', 'branches.id', '=', 'branch_user.branch_id')
                        ->where('branch_user.user_id', $bareSession->user_id)
                        ->whereIn('branches.company_id', $companies)->exists();

            if (! $allowed) {
                return response()->json(['message' => __('This session belongs to another company.')], 403);
            }
        }

        // Branch-restricted managers only reach sessions pinned to their
        // own locations — a NULL/other-branch presence, or a bare session
        // whose owner shares none of the actor's branches, stays untouchable.
        $branches = $this->scopeBranchIds($request);
        if ($branches !== null && ! $user->isSuperadmin()) {
            $allowed = $row
                ? ($row->branch_id !== null && in_array($row->branch_id, $branches, true))
                : DB::table('branch_user')
                    ->where('user_id', $bareSession->user_id)
                    ->whereIn('branch_id', $branches ?: [-1])->exists();

            if (! $allowed) {
                return response()->json(['message' => __('This session is outside your branch access.')], 403);
            }
        }

        if (! $row) {
            $row = new UserPresence();
            $row->session_id = $bareSession->id;
            $row->user_id = $bareSession->user_id;
            $row->company_id = $companies[0] ?? session('current_company_id');
        }

        DB::transaction(function () use ($row, $user) {
            DB::table('sessions')->where('id', $row->session_id)->delete();
            $row->delete();

            DB::table('audit_logs')->insert([
                'company_id' => $row->company_id ?? session('current_company_id'),
                'user_id' => $user->id,
                'module' => 'system_monitor',
                'action' => 'session_revoked',
                'subject_type' => 'App\\Models\\User',
                'subject_id' => $row->user_id,
                'description' => "Force-logged out session {$row->session_id}",
                'new_values' => json_encode(['session_id' => $row->session_id, 'target_user_id' => $row->user_id]),
                'ip_address' => request()->ip(),
                'user_agent' => substr((string) request()->userAgent(), 0, 1000),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json(['message' => __('Session revoked.')]);
    }
}
