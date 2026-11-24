<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Support\SaAudit;

/**
 * Platform settings — offline-payment toggle and the payment
 * instructions shown to tenants at checkout.
 */
class SettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'data' => [
                'enable_offline_payment' => SaSetting::enabled('enable_offline_payment'),
                'offline_payment_details' => SaSetting::get('offline_payment_details'),
                'support_email' => SaSetting::get('support_email'),
                'support_phone' => SaSetting::get('support_phone'),
                'billing_currency' => SaSetting::billingCurrency(),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enable_offline_payment' => 'required|boolean',
            'offline_payment_details' => 'nullable|string|max:20000',
            'support_email' => 'nullable|email|max:255',
            'support_phone' => 'nullable|string|max:50',
            'billing_currency' => 'nullable|string|size:3',
        ]);

        $keys = ['enable_offline_payment', 'offline_payment_details', 'support_email', 'support_phone', 'billing_currency'];
        $before = collect($keys)->mapWithKeys(fn ($k) => [$k => SaSetting::get($k)])->all();

        SaSetting::set('enable_offline_payment', $validated['enable_offline_payment'] ? '1' : '0');
        SaSetting::set('offline_payment_details', $validated['offline_payment_details'] ?? null);
        SaSetting::set('support_email', $validated['support_email'] ?? null);
        SaSetting::set('support_phone', $validated['support_phone'] ?? null);
        if (! empty($validated['billing_currency'])) {
            SaSetting::set('billing_currency', strtoupper($validated['billing_currency']));
        }

        SaAudit::write('settings_updated', 'SaSetting', null, 'platform settings',
            'Platform billing/support settings updated', $before,
            collect($keys)->mapWithKeys(fn ($k) => [$k => SaSetting::get($k)])->all());

        return response()->json(['message' => __('Settings saved.')]);
    }
}
