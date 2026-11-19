<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // Weekly-plan policy — read by WeeklyPlanPolicy, merged over
            // defaults so an empty row still yields a complete policy.
            $table->json('weekly_plan_settings')->nullable()->after('calendar_settings');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('weekly_plan_settings');
        });
    }
};
