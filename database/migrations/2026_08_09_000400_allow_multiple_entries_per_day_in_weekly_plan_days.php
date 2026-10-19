<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            // Drop the foreign key first (it uses the unique index)
            $table->dropForeign(['weekly_plan_id']);
            // Drop the unique constraint that prevented multiple entries per day
            $table->dropUnique(['weekly_plan_id', 'plan_date']);
            // Re-add the foreign key without the unique index
            $table->foreign('weekly_plan_id')->references('id')->on('weekly_plans')->cascadeOnDelete();
            // Add sort_order to allow ordering multiple entries within the same day
            $table->unsignedInteger('sort_order')->default(0)->after('day_of_week');
        });

        // Add composite index for efficient querying (non-unique)
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            $table->index(['weekly_plan_id', 'plan_date', 'sort_order'], 'wpd_plan_sort_idx');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            $table->dropIndex('wpd_plan_sort_idx');
            $table->dropColumn('sort_order');
            $table->dropForeign(['weekly_plan_id']);
            $table->unique(['weekly_plan_id', 'plan_date']);
            $table->foreign('weekly_plan_id')->references('id')->on('weekly_plans')->cascadeOnDelete();
        });
    }
};
