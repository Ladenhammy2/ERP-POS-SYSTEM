<?php

namespace App\Support;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;

/**
 * Backdating guard for money documents.
 *
 * A client-controlled date rewrites daily reports, register Z-reports, and
 * accounting periods — a cashier could move revenue (or a refund) into a
 * closed day. Past dates require the given backdate permission
 * ({ns}.manage / admin satisfy it via the {ns}.manage expansion).
 * Today and future dates are always allowed.
 */
class BackdatePolicy
{
    public static function assert(?string $date, string $label = 'date', string $permission = 'sales.backdate'): void
    {
        if (! $date || $date >= now()->toDateString()) {
            return;
        }

        if (Auth::user()?->hasPermission($permission)) {
            return;
        }

        throw new HttpResponseException(response()->json([
            'message' => __('Backdating the :p1 requires the :p2 permission.', ['p1' => $label, 'p2' => $permission]),
            'backdate_denied' => true,
        ], 422));
    }
}
