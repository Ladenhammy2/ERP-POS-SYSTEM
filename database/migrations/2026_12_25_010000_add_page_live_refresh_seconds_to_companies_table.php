<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-company live-refresh interval (seconds). The SPA's
     * LiveRefreshProvider re-fetches shared table data on this cadence;
     * NULL/0 disables auto-refresh.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedSmallInteger('page_live_refresh_seconds')->nullable()->after('pos_idle_lock_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('page_live_refresh_seconds');
        });
    }
};
