<?php

namespace Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Notifications\Models\NtfPushToken;
use Modules\Notifications\Support\FcmClient;

/**
 * Device registration for mobile push. Any signed-in user may register or
 * remove their OWN device — no notifications.* permission is involved, since
 * which alerts a user receives is still decided by DispatchService.
 */
class PushTokenController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:512', 'regex:/^[A-Za-z0-9_:\-]+$/'],
            'platform' => 'nullable|in:android,ios,web',
            'device_name' => 'nullable|string|max:120',
        ]);

        $userId = $request->user()->id;

        // A token identifies a device. If someone else signed in on this
        // phone before, the device now belongs to the current user — the
        // previous owner must stop receiving its alerts.
        DB::transaction(function () use ($validated, $userId) {
            $token = NtfPushToken::where('token', $validated['token'])->lockForUpdate()->first() ?? new NtfPushToken(['token' => $validated['token']]);
            $token->fill([
                'user_id' => $userId,
                'platform' => $validated['platform'] ?? 'android',
                'device_name' => $validated['device_name'] ?? null,
                'last_used_at' => now(),
            ])->save();

            // Cap stale registrations per user.
            $keep = NtfPushToken::where('user_id', $userId)->orderByDesc('last_used_at')->limit(10)->pluck('id');
            NtfPushToken::where('user_id', $userId)->whereNotIn('id', $keep)->delete();
        });

        return response()->json([
            'message' => __('Device registered for push notifications.'),
            'push_configured' => FcmClient::configured(),
        ]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['token' => 'required|string|max:512']);

        NtfPushToken::where('token', $validated['token'])
            ->where('user_id', $request->user()->id)
            ->delete();

        return response()->json(['message' => __('Device unregistered.')]);
    }
}
