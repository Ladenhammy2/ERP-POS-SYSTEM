<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            // 'full' | 'first_half' | 'second_half' — half days require a
            // single date and store total_days = 0.5.
            $table->string('day_part', 20)->default('full')->after('total_days');
            // Soft delete so deleting a pending/rejected request keeps the
            // row + its rejection_reason for audit/history.
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['day_part', 'deleted_at']);
        });
    }
};
