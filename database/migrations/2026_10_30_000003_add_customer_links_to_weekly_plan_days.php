<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            // Real customer links for planned/actual visits — the *_location
            // strings stay as denormalized name snapshots so a deleted
            // customer (link nulls) still leaves the name on the plan.
            $table->foreignId('planned_customer_id')->nullable()->after('planned_location')
                ->constrained('customers')->nullOnDelete();
            $table->foreignId('actual_customer_id')->nullable()->after('actual_location')
                ->constrained('customers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('weekly_plan_days', function (Blueprint $table) {
            $table->dropConstrainedForeignId('planned_customer_id');
            $table->dropConstrainedForeignId('actual_customer_id');
        });
    }
};
