<?php

use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

// Global helpers for the closure routes in routes/web.php. They must live
// OUTSIDE the routes file: under `php artisan route:cache` the closures are
// serialized and web.php never executes at request time, so functions
// declared there do not exist (production hit
// "Call to undefined function pay_finalize_login()" on every login —
// AFTER Auth::attempt had already created the session, so a reload
// landed users on the dashboard despite the 500). Required from
// bootstrap/app.php.

/**
 * Shared post-authentication tail: permissionless-role gate, identity
 * payload, login metadata stamp, and the 'login' audit row.
 */
if (! function_exists('pay_finalize_login')) {
    function pay_finalize_login(Request $request, \App\Models\User $user): \Illuminate\Http\JsonResponse
    {
    $role = $user->resolvedRole();

    // A non-admin user whose role grants no active permissions has nothing
    // to do in the app — deny the session outright. Employees are exempt:
    // the 'employee' role is intentionally permissionless and routes to the
    // self-service portal instead of the dashboard.
    if (! $user->isAdmin()
        && $user->role !== 'employee'
        && $role?->code !== 'employee'
        && $user->permissionCodes() === []) {
        // audit_logs.company_id is NOT NULL — resolve through accessible
        // companies (covers branch-only users); skip if truly orphaned.
        $deniedCompanyId = $user->accessibleCompanies()->first()?->id;
        if ($deniedCompanyId) {
            AuditLog::create([
                'company_id' => $deniedCompanyId,
                'user_id' => $user->id,
                'module' => 'auth',
                'action' => 'login_denied',
                'subject_type' => 'User',
                'subject_id' => $user->id,
                'subject_name' => $user->name,
                'description' => "Login denied for \"{$user->name}\" — role grants no permissions",
                'old_values' => null,
                'new_values' => null,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => __('Your account has no permissions assigned. Contact an administrator.'),
            'csrf_token' => csrf_token(),
        ], 403);
    }

    // U13 — login metadata for access reviews + anomaly detection, and
    // U8 — clear the failed-login counter on a successful authentication.
    $previousLoginIp = $user->last_login_ip;
    \Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->update([
        'failed_login_count' => 0,
        'lockout_count' => 0,
        'last_login_at' => now(),
        'last_login_ip' => $request->ip(),
    ]);

    // A real sign-in resets the targeted throttle bucket — a legit user who
    // typo'd twice shouldn't carry the minute's penalty. Only the email|ip
    // key is cleared: the IP-wide bucket stays, so one success on a shared
    // office address can't hand an attacker a fresh stuffing budget.
    // (Key shape mirrors ThrottleRequests: md5(limiterName . by-value).)
    \Illuminate\Support\Facades\RateLimiter::clear(
        md5('login' . $request->input('email') . '|' . $request->ip())
    );

    // SA-01 — a superadmin still holding the shipped default credential
    // is flagged HERE at login: unrotated installs pick up the rotation
    // gate without waiting for a reseed. One bcrypt check, superadmins
    // only — tenant logins pay nothing.
    if ($user->isSuperadmin()
        && ! $user->force_password_change
        && Hash::check('password', $user->password)) {
        $user->forceFill(['force_password_change' => true])->save();
    }

    $userData = $user->only('id', 'name', 'email', 'role');
    $userData['permissions'] = $user->permissionCodes();
    $userData['is_admin'] = $user->isAdmin();
    $userData['is_superadmin'] = $user->isSuperadmin();
    $userData['force_password_change'] = (bool) $user->force_password_change;
    $userData['impersonated_by'] = $request->session()->get('impersonator_id');
    $userData['role_expires_at'] = $user->role_expires_at;
    $userData['pending_role'] = $user->pending_role;
    $userData['last_seen_update_version'] = $user->last_seen_update_version;

    $isEmployee = $user->role === 'employee';
    $userData['is_employee'] = $isEmployee;

    $employee = \App\Models\HRMbot\Employee::where('user_id', $user->id)->first();
    $userData['employee_id'] = $employee?->id;

    if ($isEmployee && $employee) {
        $userData['companies'] = collect([$employee->company])->filter()->values();
        $userData['current_company_id'] = $employee->company_id;
        session(['current_company_id' => $employee->company_id]);
    } else {
        $companies = $user->accessibleCompanies();
        $userData['companies'] = $companies;

        $currentCompany = $companies->first();
        if ($currentCompany) {
            session(['current_company_id' => $currentCompany->id]);
            $userData['current_company_id'] = $currentCompany->id;
        } else {
            $userData['current_company_id'] = null;
        }
    }

    AuditLog::create([
        'company_id' => $userData['current_company_id'] ?? null,
        'user_id' => $user->id,
        'module' => 'auth',
        'action' => 'login',
        'subject_type' => 'User',
        'subject_id' => $user->id,
        'subject_name' => $user->name,
        'description' => "User \"{$user->name}\" logged in",
        'old_values' => null,
        'new_values' => null,
        'ip_address' => $request->ip(),
        'user_agent' => $request->userAgent(),
    ]);

    // U13 — a successful login from an address that isn't the user's last
    // known IP is flagged for review: the session still proceeds, but the
    // trail records old→new so access reviews can spot account sharing or
    // credential theft. First-ever login (no previous IP) doesn't flag.
    if ($previousLoginIp && $previousLoginIp !== $request->ip()) {
        AuditLog::create([
            'company_id' => $userData['current_company_id'] ?? null,
            'user_id' => $user->id,
            'module' => 'auth',
            'action' => 'login_new_ip',
            'subject_type' => 'User',
            'subject_id' => $user->id,
            'subject_name' => $user->name,
            'description' => "User \"{$user->name}\" logged in from a new IP ({$previousLoginIp} → {$request->ip()})",
            'old_values' => ['last_login_ip' => $previousLoginIp],
            'new_values' => ['last_login_ip' => $request->ip()],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }

    return response()->json([
        'message' => __('Login successful'),
        'user' => $userData,
        'csrf_token' => csrf_token(),
    ]);
    }
}

/**
 * Auth-event audit row — resolves the (nullable-required) company through
 * the user's accessible companies, then writes audit_logs.
 */
if (! function_exists('pay_audit_auth_event')) {
    function pay_audit_auth_event(\App\Models\User $user, Request $request, string $action, string $description): void
    {
        $companyId = session('current_company_id') ?? $user->accessibleCompanies()->first()?->id;
        if (! $companyId) {
            return;
        }

        AuditLog::create([
            'company_id' => $companyId,
            'user_id' => $user->id,
            'module' => 'auth',
            'action' => $action,
            'subject_type' => 'User',
            'subject_id' => $user->id,
            'subject_name' => $user->name,
            'description' => $description,
            'old_values' => null,
            'new_values' => null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
