<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Throttle marker for posting-failure alert notifications — one mail per
 * failure per day, not one per retried posting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acc_posting_failures', function (Blueprint $table) {
            $table->timestamp('notified_at')->nullable()->after('error');
        });
    }

    public function down(): void
    {
        Schema::table('acc_posting_failures', function (Blueprint $table) {
            $table->dropColumn('notified_at');
        });
    }
};
