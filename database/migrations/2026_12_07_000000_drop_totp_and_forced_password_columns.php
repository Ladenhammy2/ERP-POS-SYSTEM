<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the TOTP MFA and forced-password-change columns — both features
 * were removed from the codebase. Lockout (failed_login_count,
 * locked_until), login metadata (last_login_at/ip) and soft deletes
 * (deleted_at) remain in use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $drop = array_values(array_filter([
                Schema::hasColumn('users', 'totp_secret') ? 'totp_secret' : null,
                Schema::hasColumn('users', 'totp_enabled_at') ? 'totp_enabled_at' : null,
                Schema::hasColumn('users', 'totp_recovery_codes') ? 'totp_recovery_codes' : null,
                Schema::hasColumn('users', 'must_change_password') ? 'must_change_password' : null,
            ]));

            if ($drop) {
                $table->dropColumn($drop);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('totp_secret')->nullable();
            $table->timestamp('totp_enabled_at')->nullable();
            $table->text('totp_recovery_codes')->nullable();
            $table->boolean('must_change_password')->default(false);
        });
    }
};
