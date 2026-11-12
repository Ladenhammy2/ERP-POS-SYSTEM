<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // activity_point_events — award ledger backing idempotent point
        // grants. awardPoints writes an event row first; the points wallet
        // only increments when the event insert wins, so RSVP flip-flops,
        // double check-ins, and media spam can't re-farm points.
        // unique(user_id, activity_id, event) makes the guard atomic.
        if (!Schema::hasTable('activity_point_events')) {
            Schema::create('activity_point_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->index('company_id');
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->index('branch_id');
                $table->string('event', 50);
                $table->timestamp('created_at')->nullable();
                $table->unique(['user_id', 'activity_id', 'event']);
            });
        }

        // weekly_plan_days — optional GPS evidence for field execution:
        // the employee's device coordinates at save-time, so an "actual
        // location" claim carries verifiable data instead of only text.
        if (Schema::hasTable('weekly_plan_days') && !Schema::hasColumn('weekly_plan_days', 'execution_latitude')) {
            Schema::table('weekly_plan_days', function (Blueprint $table) {
                $table->decimal('execution_latitude', 10, 7)->nullable()->after('execution_notes');
                $table->decimal('execution_longitude', 11, 7)->nullable()->after('execution_latitude');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_point_events');

        if (Schema::hasTable('weekly_plan_days') && Schema::hasColumn('weekly_plan_days', 'execution_latitude')) {
            Schema::table('weekly_plan_days', function (Blueprint $table) {
                $table->dropColumn(['execution_latitude', 'execution_longitude']);
            });
        }
    }
};
