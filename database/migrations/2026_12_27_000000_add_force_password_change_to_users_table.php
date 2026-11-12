<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SA-01 — credential rotation flag. Accounts that must rotate their
 * password before touching the API (seeded platform owner, anything an
 * admin flags later) carry force_password_change = true; the
 * ForcePasswordChange middleware API-locks them until
 * api/auth/change-password clears it. The column name differs from the
 * dropped `must_change_password` so the two features never conflate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'force_password_change')) {
                $table->boolean('force_password_change')->default(false)->after('password');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('force_password_change');
        });
    }
};
