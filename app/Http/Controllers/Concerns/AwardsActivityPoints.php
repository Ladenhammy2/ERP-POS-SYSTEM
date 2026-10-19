<?php

namespace App\Http\Controllers\Concerns;

use App\Models\HRMbot\Activity;
use Illuminate\Support\Facades\DB;

trait AwardsActivityPoints
{
    /**
     * Adds engagement points to the user's per-activity wallet
     * (activity_user_points, unique(user_id, activity_id)). The atomic
     * upsert means concurrent awards can't lose or double points — unlike
     * the old implementation, no prior badge row is required.
     */
    private function awardPoints(int $userId, Activity $activity, int $points): void
    {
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
