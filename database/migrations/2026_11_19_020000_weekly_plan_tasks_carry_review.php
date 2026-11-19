<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            // Effort / progress — user-stated, never model-computed.
            $table->unsignedInteger('planned_effort_minutes')->nullable()->after('planned_description');
            $table->unsignedTinyInteger('progress_percent')->nullable()->after('execution_notes');
            $table->text('blocker')->nullable()->after('progress_percent');
            // Carry-over — links an entry to the one it was carried from.
            $table->unsignedSmallInteger('carry_count')->default(0)->after('blocker');
            $table->foreignId('carried_from_day_id')->nullable()->after('carry_count')
                ->constrained('weekly_plan_days')->nullOnDelete();
            $table->string('disposition', 20)->nullable()->after('carried_from_day_id'); // carried | deferred | cancelled
        });

        Schema::table('weekly_plans', function (Blueprint $table) {
            // End-of-week self review — user's own words, verbatim.
            $table->text('review_summary')->nullable()->after('notes');
            $table->text('review_achievements')->nullable()->after('review_summary');
            $table->text('review_challenges')->nullable()->after('review_achievements');
            $table->text('review_next_focus')->nullable()->after('review_challenges');
            $table->text('review_support_needed')->nullable()->after('review_next_focus');
            // Deadline flag — computed server-side at submit time from the
            // company policy, never supplied by the caller.
            $table->boolean('is_late')->default(false)->after('plan_submitted_at');
            $table->text('late_reason')->nullable()->after('is_late');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_plans', function (Blueprint $table) {
            $table->dropColumn(['review_summary', 'review_achievements', 'review_challenges',
                'review_next_focus', 'review_support_needed', 'is_late', 'late_reason']);
        });
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            $table->dropConstrainedForeignId('carried_from_day_id');
            $table->dropColumn(['planned_effort_minutes', 'progress_percent', 'blocker',
                'carry_count', 'disposition']);
        });
    }
};
