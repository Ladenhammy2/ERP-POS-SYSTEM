<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notification-hardening schema:
 *  - ntf_logs.resend_count       — bounded resend attempts
 *  - ntf_settings.low_stock_state— alert dedupe state (hash + last sent)
 *  - customers/suppliers.notification_opt_out — consent flag enforced by
 *    the dispatch engine on external channels
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ntf_logs', 'resend_count')) {
            Schema::table('ntf_logs', function (Blueprint $table) {
                $table->unsignedSmallInteger('resend_count')->default(0)->after('status');
            });
        }

        if (! Schema::hasColumn('ntf_settings', 'low_stock_state')) {
            Schema::table('ntf_settings', function (Blueprint $table) {
                $table->json('low_stock_state')->nullable()->after('daily_summary_time');
            });
        }

        foreach (['customers', 'suppliers'] as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'notification_opt_out')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->boolean('notification_opt_out')->default(false)->after('is_active');
                });
            }
        }
    }

    public function down(): void
    {
        // Intentionally left intact — module removal keeps data for reinstall.
    }
};
