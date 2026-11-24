<?php

namespace Modules\Crm\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Crm\Models\CrmContactLogin;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client-portal session guard. Contacts authenticate via
 * POST crm/api/portal/login which stores session('crm_contact_id');
 * every other crm/api/portal/* endpoint requires it.
 */
class CrmPortalAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $contactId = $request->session()->get('crm_contact_id');

        if (! $contactId) {
            return response()->json(['message' => __('Unauthenticated.')], 401);
        }

        $login = CrmContactLogin::where('contact_id', $contactId)
            ->where('is_active', true)
            ->first();

        if (! $login) {
            $request->session()->forget('crm_contact_id');

            return response()->json(['message' => __('Portal access is disabled.')], 403);
        }

        // Password was reset after this session started — kill it.
        if ($login->password_changed_at
            && $login->password_changed_at->toDateTimeString() !== $request->session()->get('crm_portal_pwd_stamp')) {
            $request->session()->forget('crm_contact_id');
            $request->session()->forget('crm_portal_pwd_stamp');

            return response()->json(['message' => __('Your password was changed — please log in again.')], 403);
        }

        $request->attributes->set('crm_contact_id', (int) $contactId);

        return $next($request);
    }
}
