<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('weekly_plans', function (Blueprint $table) {
            // Idempotency key — a retried save returns the same plan
            // instead of a second row (same contract as meetings).
            $table->string('client_request_id', 64)->nullable()->after('notes');
            $table->unique(['company_id', 'client_request_id'], 'weekly_plans_company_req_unique');
        });
    }

    public function down(): void
    {
        Schema::table('weekly_plans', function (Blueprint $table) {
            $table->dropUnique('weekly_plans_company_req_unique');
            $table->dropColumn('client_request_id');
        });
    }
};
