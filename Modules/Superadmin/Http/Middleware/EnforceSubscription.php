<?php

namespace Modules\Superadmin\Http\Middleware;

use App\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Services\SubscriptionGate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Write-lock + package-limit enforcement, pushed onto the `web` middleware
 * group by the module provider — so it vanishes with the module folder.
 *
 *  - Mutating requests for a company whose subscription is past expiry +
 *    grace get HTTP 402.
 *  - Create endpoints for limited resources (branches, users, products,
 *    invoices) get HTTP 402 when the package cap is reached.
 *  - Companies with no subscription (created before the module existed)
 *    are never blocked.
 */
class EnforceSubscription
{
    /** path → limit resource for create endpoints */
    private const LIMIT_ROUTES = [
        'api/branches' => 'branch',
        'api/users' => 'user',
        'api/products' => 'product',
        'api/sales' => 'invoice',
    ];

    /** Mutating endpoints a locked company must still reach. */
    private const ALWAYS_ALLOWED = [
        'api/login',
        'api/logout',
        'api/company/switch',
        'api/branch/switch',
        'api/auth/change-password',
        'superadmin/api/',      // checkout + payment proof stay reachable
        'api/modules',          // nav visibility
        'api/company/current',
        'api/companies/search',
    ];

    public function __construct(private SubscriptionGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $gate = $this->gate;
        $user = Auth::user();
        if (! $user || $user->isSuperadmin()) {
            return $next($request);
        }

        $path = ltrim($request->path(), '/');
        foreach (self::ALWAYS_ALLOWED as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $next($request);
            }
        }

        $companyId = (int) session('current_company_id');
        if (! $companyId) {
            return $next($request);
        }

        // Suspended tenants lose access entirely — core never enforced
        // companies.is_active, so the module owns it. Browser page loads
        // get a friendly suspension screen; API/XHR stays a JSON 403.
        $company = Company::select('id', 'name', 'is_active')->find($companyId);
        if ($company && ! $company->is_active) {
            if ($request->isMethod('GET') && ! $request->expectsJson()) {
                // Settings lookup is defensive — sa_settings may not exist
                // yet if migrations haven't run after module install.
                try {
                    $supportEmail = SaSetting::get('support_email', (string) config('mail.from.address'));
                    $supportPhone = SaSetting::get('support_phone');
                } catch (\Throwable) {
                    $supportEmail = (string) config('mail.from.address');
                    $supportPhone = null;
                }

                return response()->view('superadmin::suspended', [
                    'companyName' => $company->name,
                    'supportEmail' => $supportEmail,
                    'supportPhone' => $supportPhone,
                ], 403);
            }

            return response()->json([
                'message' => 'This business account has been suspended. Contact support.',
                'code' => 'company_suspended',
            ], 403);
        }

        if (! $request->isMethod('POST') && ! $request->isMethod('PUT') && ! $request->isMethod('DELETE') && ! $request->isMethod('PATCH')) {
            return $next($request);
        }

        if (! $gate->writable($companyId)) {
            // A payment sitting in review gets a gentler lock message than
            // a lapsed subscription — the tenant has already paid.
            if ($gate->effectiveStatus($companyId) === 'pending') {
                return response()->json([
                    'message' => 'Your payment is pending verification by the administrator. Your account is read-only until it is approved.',
                    'code' => 'subscription_pending',
                ], 402);
            }

            return response()->json([
                'message' => 'Your subscription has expired. Please renew to continue making changes.',
                'code' => 'subscription_expired',
            ], 402);
        }

        if ($request->isMethod('POST')) {
            foreach (self::LIMIT_ROUTES as $route => $resource) {
                if ($path === $route && ($message = $gate->limitExceeded($companyId, $resource))) {
                    return response()->json([
                        'message' => $message,
                        'code' => 'package_limit_reached',
                        'resource' => $resource,
                    ], 402);
                }
            }
        }

        return $next($request);
    }
}
