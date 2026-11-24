<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Return from an impersonated session to the real superadmin account.
 */
class ImpersonationController extends Controller
{
    public function leave(Request $request): JsonResponse
    {
        $impersonatorId = $request->session()->pull('impersonator_id');
        if (! $impersonatorId) {
            return response()->json(['message' => __('Not impersonating.')], 422);
        }

        $impersonator = User::find($impersonatorId);
        if (! $impersonator || ! $impersonator->isSuperadmin()) {
            return response()->json(['message' => __('Impersonator account unavailable — please log in again.')], 422);
        }

        $leaving = Auth::user();
        $leavingCompanyId = $request->session()->get('current_company_id');
        Auth::login($impersonator);
        $request->session()->forget(['current_company_id', 'current_branch_id']);

        AuditLog::create([
            // Attribute to the tenant that was being impersonated; when
            // it can't be resolved the row is a platform-level event —
            // never fabricate a company id (audit_logs.company_id is
            // nullable, and `?? 1` would pin the event on an unrelated
            // tenant).
            'company_id' => $leavingCompanyId ?? $leaving?->companies()->value('companies.id'),
            'user_id' => $impersonator->id,
            // Session key was already pulled — the auto-tag in
            // AuditLog::creating sees nothing; stamp it so the end
            // row is findable alongside the impersonated window.
            'impersonated_by' => $impersonator->id,
            'module' => 'superadmin',
            'action' => 'impersonation_ended',
            'subject_type' => 'User',
            'subject_id' => $leaving?->id,
            'subject_name' => $leaving?->name,
            'description' => "Stopped impersonating \"{$leaving?->name}\"",
            'old_values' => null,
            'new_values' => null,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json(['message' => __('Returned to your account.')]);
    }
}
