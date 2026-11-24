<?php

namespace App\Http\Middleware;

use App\Models\HRMbot\AttendanceDevice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dual-mode device authentication: an authenticated session user passes
 * through (CheckPermission enforces attendance.device.ingest); a raw device
 * call must present a valid active-device key in X-Device-Key.
 */
class DeviceAuthMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::user()) {
            return $next($request);
        }

        $apiKey = $request->header('X-Device-Key');

        if (!$apiKey) {
            return response()->json(['message' => __('Missing device API key')], 401);
        }

        // Looked up by secret — company scoping doesn't apply (the api_key
        // is globally unique) and no session exists to scope against.
        $device = AttendanceDevice::withoutGlobalScopes()
            ->where('api_key', $apiKey)
            ->where('is_active', true)
            ->first();

        if (!$device) {
            return response()->json(['message' => __('Invalid or inactive device')], 401);
        }

        $request->merge(['_device_id' => $device->id, '_device_company_id' => $device->company_id]);

        return $next($request);
    }
}
