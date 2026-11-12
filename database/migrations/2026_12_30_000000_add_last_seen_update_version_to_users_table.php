<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "What's new" acknowledgement — the newest entry in
 * resources/js/modules/admin/systemUpdates.js is the current published
 * update. The login modal shows it whenever this column differs from
 * that entry's version, and api/system-updates/seen stamps it on
 * dismiss, so each release surfaces exactly once per user. NULL means
 * never acknowledged — existing users see the current update once on
 * their next login.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'last_seen_update_version')) {
                $table->string('last_seen_update_version', 40)->nullable()->after('last_login_ip');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('last_seen_update_version');
        });
    }
};
