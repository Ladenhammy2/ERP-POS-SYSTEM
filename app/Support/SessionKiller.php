<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side session revocation for the database session driver.
 *
 * Deactivating an account, deleting a user or resetting a password must
 * end live sessions immediately — otherwise a terminated employee (or an
 * attacker mid-takeover) keeps operating until the 120-minute expiry.
 */
class SessionKiller
{
    /**
     * Delete a user's session rows. Pass the current session id to keep it
     * alive (self-service password change should not log the user out).
     */
    public static function forUser(int $userId, ?string $exceptSessionId = null): int
    {
        if (! Schema::hasTable('sessions')) {
            return 0;
        }

        return DB::table('sessions')
            ->where('user_id', $userId)
            ->when($exceptSessionId, fn ($q) => $q->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}
