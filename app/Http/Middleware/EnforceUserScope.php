<?php

namespace App\Http\Middleware;

use App\Models\Branch;
use App\Models\Company;
use App\Support\BranchScope;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class EnforceUserScope
{
    /**
     * Ensure the session's current_company_id and current_branch_id
     * are valid for the authenticated user's access level.
     */
    public function handle(Request $request, Closure $next): Response
    {
        // ?branch_id=all → flag the explicit union view and strip the param
        // so per-endpoint filled()/int-cast checks treat it as "no filter".
        BranchScope::normalizeBranchParam($request);

        $user = Auth::user();

        if (!$user) {
            return $next($request);
        }

        // U1 — `status=inactive` must bite mid-session, not just at login.
        // Deactivated employees keep no working session.
        if (($user->status ?? 'active') !== 'active') {
            Auth::logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json([
                'message' => __('Your account has been deactivated.'),
                'code' => 'account_deactivated',
            ], 403);
        }

        $companyId = Session::get('current_company_id');

        // If no company in session, auto-select the user's first accessible company.
        if (!$companyId) {
            $company = $user->companies()->where('companies.is_active', true)->first();

            if (!$company && !$user->isSuperadmin()) {
                // User has no company assignment — try a branch's company.
                $branch = $user->branches()->with('company')->first();
                $company = $branch?->company;
            }

            if ($company) {
                Session::put('current_company_id', $company->id);
                $companyId = $company->id;
            }
        }

        if (!$companyId) {
            return $next($request);
        }

        // Validate the user can access this company.
        if (!$user->isSuperadmin() && !$user->hasCompanyAccess($companyId)) {
            // Check if the user has any branch in this company.
            $hasBranch = $user->branches()
                ->whereHas('company', fn ($q) => $q->where('companies.id', $companyId))
                ->exists();

            if (!$hasBranch) {
                Session::forget('current_company_id');
                Session::forget('current_branch_id');

                if ($request->expectsJson()) {
                    return response()->json(['message' => __('Access denied to this company')], 403);
                }
            }
        }

        // Suspended tenants (companies.is_active = false) are closed to
        // members. The session pointer is dropped only when the user has
        // a healthier tenant to land on (multi-company escape) — a
        // single-company suspended member keeps the pointer so every
        // request returns the suspended screen consistently instead of
        // falling back to an orphaned session. Superadmins keep
        // operating: the flag is their lever. Response shapes mirror
        // EnforceSubscription's suspended branch so clients see one
        // contract either way.
        if (!$user->isSuperadmin() && !\App\Models\Company::where('id', $companyId)->where('is_active', true)->exists()) {
            // Identity/logout paths stay reachable (a suspended member
            // can still sign out or switch to a healthy tenant) — same
            // escapes EnforceSubscription grants.
            $path = ltrim($request->path(), '/');
            foreach (['api/logout', 'api/user', 'api/csrf-token', 'api/csp-report',
                'api/auth/change-password', 'api/company/switch', 'api/branch/switch',
                'api/modules', 'api/company/current', 'api/companies/search',
                'superadmin/api/'] as $allowed) {
                if (str_starts_with($path, $allowed)) {
                    return $next($request);
                }
            }

            $hasHealthyCompany = $user->companies()->where('companies.is_active', true)->exists()
                || $user->branches()->whereHas('company', fn ($q) => $q->where('is_active', true))->exists();
            if ($hasHealthyCompany) {
                Session::forget('current_company_id');
                Session::forget('current_branch_id');
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => __('This business has been suspended.'),
                    'code' => 'company_suspended',
                ], 403);
            }

            // Non-XHR page load → the module's suspension screen rather
            // than booting the SPA into a company the user can't act on.
            if ($request->isMethod('GET')) {
                try {
                    return response()->view('superadmin::suspended', [
                        'companyName' => \App\Models\Company::whereKey($companyId)->value('name'),
                        'supportEmail' => \Modules\Superadmin\Models\SaSetting::get('support_email', (string) config('mail.from.address')),
                        'supportPhone' => \Modules\Superadmin\Models\SaSetting::get('support_phone'),
                    ], 403);
                } catch (\Throwable) {
                    return response('This business has been suspended.', 403);
                }
            }
        }

        // Validate the branch in session if one is set.
        $branchId = Session::get('current_branch_id');
        if ($branchId && !$user->isSuperadmin() && !$user->hasCompanyAccess($companyId)) {
            $accessible = $user->accessibleBranchIds($companyId);

            if (is_array($accessible) && !in_array($branchId, $accessible)) {
                Session::forget('current_branch_id');
            }
        }

        // Ensure the branch actually belongs to the current company.
        if ($branchId) {
            $branch = Branch::find($branchId);
            if (!$branch || $branch->company_id != $companyId) {
                Session::forget('current_branch_id');
                $branchId = null;
            }
        }

        // A user restricted to exactly one branch is scoped to it automatically —
        // the UltimatePOS "permitted location" behaviour for cashiers.
        if (!$branchId && !$user->isSuperadmin() && !$user->hasCompanyAccess($companyId)) {
            $accessible = $user->accessibleBranchIds($companyId);

            if (is_array($accessible) && count($accessible) === 1) {
                Session::put('current_branch_id', $accessible[0]);
            }
        }

        return $next($request);
    }
}
