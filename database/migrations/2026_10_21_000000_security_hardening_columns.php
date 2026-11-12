<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security-hardening columns:
 *
 *  - companies.pos_max_discount_percent — per-company discount ceiling
 *    enforced by PricingPolicy (NULL/>=100 = uncapped).
 *  - companies.attendance_geofence_required — when set, self-service web
 *    punches outside every configured location radius are refused.
 *  - users.email_verification_required — set on self-registered tenant
 *    owners; api mutations are blocked until the email link is clicked.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'pos_max_discount_percent')) {
                // Anchored to default_pagination (added 2026_08_09) — this
                // migration runs before pos_idle_lock_minutes exists.
                $table->decimal('pos_max_discount_percent', 5, 2)->nullable()
                    ->after('default_pagination');
            }
            if (! Schema::hasColumn('companies', 'attendance_geofence_required')) {
                $table->boolean('attendance_geofence_required')->default(false)
                    ->after('pos_max_discount_percent');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'email_verification_required')) {
                $table->boolean('email_verification_required')->default(false)
                    ->after('email_verified_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(array_filter([
                Schema::hasColumn('companies', 'pos_max_discount_percent') ? 'pos_max_discount_percent' : null,
                Schema::hasColumn('companies', 'attendance_geofence_required') ? 'attendance_geofence_required' : null,
            ]));
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'email_verification_required')) {
                $table->dropColumn('email_verification_required');
            }
        });
    }
};
