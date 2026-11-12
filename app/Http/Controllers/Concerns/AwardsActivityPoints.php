<?php

namespace App\Http\Controllers\Concerns;

use App\Models\HRMbot\Activity;
use Illuminate\Support\Facades\DB;

trait AwardsActivityPoints
{
    /**
     * Adds engagement points to the user's per-activity wallet
     * (activity_user_points, unique(user_id, activity_id)) — once per
     * (user, activity, event). The activity_point_events ledger is written
     * first via insertOrIgnore: only the request that wins the insert gets
     * to award, so RSVP flip-flops, duplicate check-ins, and media spam
     * can't re-farm points. The atomic upsert then can't lose or double
     * the increment itself.
     */
    private function awardPoints(int $userId, Activity $activity, int $points, string $event): void
    {
        $inserted = DB::table('activity_point_events')->insertOrIgnore([
            'user_id' => $userId,
            'activity_id' => $activity->id,
            'company_id' => $activity->company_id,
            'branch_id' => $activity->branch_id,
            'event' => $event,
            'created_at' => now(),
        ]);

        if ($inserted === 0) {
            return;
        }

        DB::table('activity_user_points')->upsert(
            [[
                'user_id' => $userId,
                'activity_id' => $activity->id,
                'company_id' => $activity->company_id,
                'branch_id' => $activity->branch_id,
                'points' => $points,
                'created_at' => now(),
                'updated_at' => now(),
            ]],
            ['user_id', 'activity_id'],
            ['points' => DB::raw('points + ' . (int) $points), 'updated_at' => now()]
        );
    }
}
