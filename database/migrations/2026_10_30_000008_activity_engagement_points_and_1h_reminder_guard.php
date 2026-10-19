<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // activity_user_points — engagement-point wallet, one row per
        // (user, activity). awardPoints previously only incremented an
        // existing activity_user_badges row, so every award no-oped until a
        // badge was granted. unique() backs an atomic upsert.
        if (!Schema::hasTable('activity_user_points')) {
            Schema::create('activity_user_points', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
                $table->foreignId('company_id')->nullable()->constrained()->cascadeOnDelete();
                $table->index('company_id');
                $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
                $table->index('branch_id');
                $table->integer('points')->default(0);
                $table->timestamps();
                $table->unique(['user_id', 'activity_id']);
            });
        }

        // The 1h reminder had no dedup guard — it re-fired on every 5-minute
        // scheduler run through the whole window (~12 duplicate emails).
        if (Schema::hasTable('activity_participants') && !Schema::hasColumn('activity_participants', 'reminder_1h_sent_at')) {
            Schema::table('activity_participants', function (Blueprint $table) {
                $table->dateTime('reminder_1h_sent_at')->nullable()->after('reminder_sent_at');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_user_points');

        if (Schema::hasTable('activity_participants') && Schema::hasColumn('activity_participants', 'reminder_1h_sent_at')) {
            Schema::table('activity_participants', function (Blueprint $table) {
                $table->dropColumn('reminder_1h_sent_at');
            });
        }
    }
};
