<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Point-in-time alerts (new-device/new-IP sign-ins) dedupe per
        // subject — e.g. "u5:d<hash>" — while condition alerts (disk_full,
        // cpu_high) keep the one-row-per-(rule,company) behaviour by
        // leaving the key NULL.
        Schema::table('sm_system_alerts', function (Blueprint $table) {
            $table->string('dedupe_key', 100)->nullable()->after('rule');
            $table->index(['rule', 'company_id', 'dedupe_key', 'status'], 'sm_alerts_dedupe_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sm_system_alerts', function (Blueprint $table) {
            $table->dropIndex('sm_alerts_dedupe_idx');
            $table->dropColumn('dedupe_key');
        });
    }
};
