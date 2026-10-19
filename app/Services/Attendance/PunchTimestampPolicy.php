<?php

namespace App\Services\Attendance;

use Carbon\Carbon;
use InvalidArgumentException;

/**
 * Honesty bounds for client/device-reported punch times. The recorded
 * event_time is when the punch happened (not ingest time) — but only when
 * the claimed time is parseable and plausible. Server ingest time is still
 * preserved on the row via created_at.
 */
class PunchTimestampPolicy
{
    // Clocks drift — a small future allowance avoids rejecting legit punches.
    private const MAX_FUTURE_SKEW_SECONDS = 300;

    // Backfill window: offline punches older than this need a correction,
    // not a silent trusted write.
    private const MAX_AGE_DAYS = 31;

    /**
     * @throws InvalidArgumentException with a client-safe reason
     */
    public function sanitize(?string $claimedTimestamp): Carbon
    {
        if ($claimedTimestamp === null || trim($claimedTimestamp) === '') {
            throw new InvalidArgumentException('Missing event timestamp');
        }

        try {
            $occurredAt = Carbon::parse($claimedTimestamp);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Unparseable event timestamp');
        }

        if ($occurredAt->gt(now()->addSeconds(self::MAX_FUTURE_SKEW_SECONDS))) {
            throw new InvalidArgumentException('Event timestamp is in the future');
        }

        if ($occurredAt->lt(now()->subDays(self::MAX_AGE_DAYS))) {
            throw new InvalidArgumentException('Event timestamp is older than ' . self::MAX_AGE_DAYS . ' days');
        }

        return $occurredAt;
    }
}
