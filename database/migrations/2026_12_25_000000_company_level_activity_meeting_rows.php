<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Activities and meetings are company-social records — targeting lives
     * in target_audience (departments/locations) and attendee lists, never
     * in branch_id. Rows stamped with the creator's session branch (or
     * children inheriting it) were invisible to every other branch's
     * restricted users, and branch-stamped participant rows could desync
     * isAudienceMember into a unique-key 500 on re-RSVP.
     *
     * All these tables now write branch_id = NULL going forward and opt
     * into branchScopeIncludesSharedRows()=true; existing stamps are
     * cleared to match.
     */
    public function up(): void
    {
        foreach ([
            'activities',
            'activity_participants',
            'activity_feedback',
            'activity_media',
            'activity_user_points',
            'activity_user_badges',
            'activity_point_events',
            'meetings',
        ] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'branch_id')) {
                DB::table($table)->whereNotNull('branch_id')->update(['branch_id' => null]);
            }
        }
    }

    public function down(): void
    {
        // Original branch stamps are unrecoverable — intentionally a no-op.
    }
};
