<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            // Idempotency key — a retried create returns the same delivery
            // instead of a duplicate (same contract as meetings/plans).
            $table->string('client_request_id', 64)->nullable()->after('notes');
            $table->unique(['company_id', 'client_request_id'], 'deliveries_company_req_unique');
            // POD — the recipient name recorded at mark-delivered time.
            $table->string('received_by')->nullable()->after('signature');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->json('delivery_settings')->nullable()->after('weekly_plan_settings');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropUnique('deliveries_company_req_unique');
            $table->dropColumn('client_request_id');
            $table->dropColumn('received_by');
        });
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('delivery_settings');
        });
    }
};
