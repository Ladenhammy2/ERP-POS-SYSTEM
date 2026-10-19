<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * U8 — escalating lockout. A flat lockout_minutes window lets a persistent
 * attacker just wait out each lock and resume; lockout_count persists the
 * number of times the account has been locked so each repeat trip doubles
 * the window (30 → 60 → 120, capped at 4× the base). Cleared alongside
 * failed_login_count/locked_until by a successful login, an admin unlock,
 * or any password reset.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'lockout_count')) {
                $table->unsignedSmallInteger('lockout_count')->default(0)->after('locked_until');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'lockout_count')) {
                $table->dropColumn('lockout_count');
            }
        });
    }
};
