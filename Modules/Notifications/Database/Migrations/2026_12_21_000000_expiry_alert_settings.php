<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Expiry-alert cadence per company:
 *  - expiry_alert_schedule — 'daily'|'weekly'|'off'
 *  - expiry_alert_days     — alert window in days (default 30)
 *  - expiry_alert_state    — fatigue dedupe state {hash, sent_at}
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ntf_settings', 'expiry_alert_schedule')) {
            Schema::table('ntf_settings', function (Blueprint $table) {
                $table->string('expiry_alert_schedule', 10)->default('daily');
                $table->unsignedSmallInteger('expiry_alert_days')->default(30);
                $table->json('expiry_alert_state')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ntf_settings', 'expiry_alert_schedule')) {
            Schema::table('ntf_settings', function (Blueprint $table) {
                $table->dropColumn(['expiry_alert_schedule', 'expiry_alert_days', 'expiry_alert_state']);
            });
        }
    }
};
