<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Crm\Models\CrmContactLogin;

class PortalAuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'username' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
        ]);

        // Throttle per IP+username — an IP-only key both lets attackers
        // rotate addresses past the limit and locks out offices behind NAT.
        $throttleKey = 'crm-portal:'.$request->ip().'|'.strtolower($credentials['username']);
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return response()->json([
                'message' => __('Too many login attempts. Try again in :seconds seconds.', [
                    'seconds' => RateLimiter::availableIn($throttleKey),
                ]),
            ], 429);
        }

        $login = CrmContactLogin::where('username', $credentials['username'])->first();

        // Server-side account lockout — survives distributed slow attacks
        // that never trip the per-IP limiter.
        if ($login?->locked_until && $login->locked_until->isFuture()) {
            return response()->json([
                'message' => __('This account is temporarily locked. Try again later.'),
            ], 429);
        }

        if (! $login || ! Hash::check($credentials['password'], $login->password)) {
            RateLimiter::hit($throttleKey, 60);

            if ($login) {
                // Known-account failures are attributed and auditable —
                // unknown usernames can't be tied to a tenant and are
                // skipped to keep brute force from flooding audit_logs.
                DB::transaction(function () use ($login) {
                    $attempts = $login->failed_attempts + 1;
                    $login->update([
                        'failed_attempts' => $attempts >= 10 ? 0 : $attempts,
                        'locked_until' => $attempts >= 10 ? now()->addMinutes(15) : null,
                    ]);
                    $this->logAuthEvent(
                        $attempts >= 10 ? 'locked' : 'login_failed',
                        $login,
                        $attempts >= 10 ? '10 failed attempts — locked 15 minutes' : ''
                    );
                });
            }

            return response()->json(['message' => __('Invalid credentials.')], 422);
        }

        if (! $login->is_active) {
            return response()->json(['message' => __('Portal access is disabled for this account.')], 403);
        }

        // The contact global scope filters by current_company_id, which
        // doesn't exist in portal requests — bypass it like me() does.
        $contact = \Modules\Crm\Models\CrmContact::withoutGlobalScopes()->findOrFail($login->contact_id);

        RateLimiter::clear($throttleKey);
        DB::transaction(function () use ($login) {
            $login->update(['last_login_at' => now(), 'failed_attempts' => 0, 'locked_until' => null]);
            $this->logAuthEvent('login_success', $login);
        });

        $request->session()->regenerate();
        $request->session()->put('crm_contact_id', $login->contact_id);
        // Stale-session stamp: a password change bumps the column, the
        // middleware compares and kills sessions created before it.
        $request->session()->put('crm_portal_pwd_stamp', $login->password_changed_at?->toDateTimeString());

        return response()->json([
            'message' => __('Logged in.'),
            'data' => ['contact' => $contact->only('id', 'first_name', 'last_name', 'company_name', 'email', 'type')],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->session()->forget('crm_contact_id');

        return response()->json(['message' => __('Logged out.')]);
    }

    /**
     * Portal requests carry no company session — attribute the event to
     * the owning contact's company. user_id stays null: portal users
     * are contacts, not platform users.
     */
    private function logAuthEvent(string $action, CrmContactLogin $login, string $detail = ''): void
    {
        $companyId = \Modules\Crm\Models\CrmContact::withoutGlobalScopes()
            ->whereKey($login->contact_id)->value('company_id');

        if (! $companyId) {
            return;
        }

        AuditLog::create([
            'company_id' => $companyId,
            'branch_id' => null,
            'user_id' => null,
            'module' => 'crm_portal',
            'action' => $action,
            'subject_type' => 'CrmContactLogin',
            'subject_id' => $login->id,
            'subject_name' => $login->username,
            'description' => "Portal account {$login->username} {$action}"
                .($detail !== '' ? " — {$detail}" : ''),
            'new_values' => ['username' => $login->username],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $contactId = $request->attributes->get('crm_contact_id');
        $contact = \Modules\Crm\Models\CrmContact::withoutGlobalScopes()->findOrFail($contactId);

        return response()->json([
            'data' => $contact->only('id', 'first_name', 'last_name', 'company_name', 'email', 'mobile', 'type', 'company_id'),
        ]);
    }
}
