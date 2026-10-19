<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * U7/U8/U11/U13 security columns:
 *  - totp_*              — RFC 6238 authenticator MFA (secret encrypted via cast)
 *  - failed_login_count  — cumulative counter for slow brute force
 *  - locked_until        — 30-min account lockout after repeated failures
 *  - last_login_at/ip    — access-review and anomaly-detection metadata
 *
 * Also normalizes users.role to store the role CODE (legacy rows stored
 * the numeric role id — resolvedRole() handled both, but identity
 * references must not be ambiguous).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'totp_secret')) {
                $table->text('totp_secret')->nullable()->after('must_change_password');
                $table->timestamp('totp_enabled_at')->nullable()->after('totp_secret');
                $table->text('totp_recovery_codes')->nullable()->after('totp_enabled_at');
            }
            if (! Schema::hasColumn('users', 'failed_login_count')) {
                $table->unsignedSmallInteger('failed_login_count')->default(0)->after('totp_recovery_codes');
                $table->timestamp('locked_until')->nullable()->after('failed_login_count');
            }
            if (! Schema::hasColumn('users', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable()->after('locked_until');
                $table->string('last_login_ip', 45)->nullable()->after('last_login_at');
            }
        });

        // U11 — numeric users.role values become the role code.
        $codesById = DB::table('roles')->pluck('code', 'id');
        DB::table('users')->whereNotNull('role')->orderBy('id')->chunk(500, function ($users) use ($codesById) {
            foreach ($users as $user) {
                if (is_numeric($user->role) && isset($codesById[(int) $user->role])) {
                    DB::table('users')->where('id', $user->id)
                        ->update(['role' => $codesById[(int) $user->role]]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'totp_secret', 'totp_enabled_at', 'totp_recovery_codes',
                'failed_login_count', 'locked_until',
                'last_login_at', 'last_login_ip',
            ]);
        });
    }
};
