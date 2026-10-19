<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('weekly_plan_days', function (Blueprint $table) {
                $table->string('day_status')->default('draft');
                $table->timestamp('day_submitted_at')->nullable();
                $table->foreignId('day_approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('day_approved_at')->nullable();
                $table->text('day_rejection_reason')->nullable();
            });
        } else {
            DB::statement("ALTER TABLE weekly_plan_days ADD COLUMN day_status ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'draft'");
            DB::statement("ALTER TABLE weekly_plan_days ADD COLUMN day_submitted_at TIMESTAMP NULL");
            DB::statement("ALTER TABLE weekly_plan_days ADD COLUMN day_approved_by BIGINT UNSIGNED NULL");
            DB::statement("ALTER TABLE weekly_plan_days ADD COLUMN day_approved_at TIMESTAMP NULL");
            DB::statement("ALTER TABLE weekly_plan_days ADD COLUMN day_rejection_reason TEXT NULL");
            DB::statement("ALTER TABLE weekly_plan_days ADD CONSTRAINT fk_wpd_day_approved_by FOREIGN KEY (day_approved_by) REFERENCES users(id) ON DELETE SET NULL");
            DB::statement("ALTER TABLE weekly_plan_days ADD INDEX idx_wpd_day_status (day_status)");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('weekly_plan_days', function (Blueprint $table) {
                $table->dropColumn(['day_status', 'day_submitted_at', 'day_approved_by', 'day_approved_at', 'day_rejection_reason']);
            });
        } else {
            DB::statement("ALTER TABLE weekly_plan_days DROP INDEX idx_wpd_day_status");
            DB::statement("ALTER TABLE weekly_plan_days DROP FOREIGN KEY fk_wpd_day_approved_by");
            DB::statement("ALTER TABLE weekly_plan_days DROP COLUMN day_rejection_reason");
            DB::statement("ALTER TABLE weekly_plan_days DROP COLUMN day_approved_at");
            DB::statement("ALTER TABLE weekly_plan_days DROP COLUMN day_approved_by");
            DB::statement("ALTER TABLE weekly_plan_days DROP COLUMN day_submitted_at");
            DB::statement("ALTER TABLE weekly_plan_days DROP COLUMN day_status");
        }
    }
};
