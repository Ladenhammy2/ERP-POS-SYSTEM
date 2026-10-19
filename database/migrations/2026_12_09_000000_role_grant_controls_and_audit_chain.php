<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * F8  — users.role_expires_at: time-boxed role grants (temporary elevation
 *       lapses automatically instead of relying on someone remembering to
 *       revoke it).
 * F13 — users.pending_role / pending_role_expires_at / role_change_requested_*:
 *       maker-checker on privileged grants. Elevated roles (admin, any
 *       sensitive-code or *.manage holder) requested by a non-superadmin
 *       land in pending_* and only become effective after a different
 *       authorized user approves them.
 * F15a — audit_logs.prev_hash/row_hash: SHA-256 chain so deletion or
 *        mutation of an audit row breaks every subsequent hash.
 * F11 — users.role numeric-id fallback removed; legacy numeric values are
 *       rewritten to role codes here.
 */
return new class extends Migration
{
    public function up(): void
    {
        // MySQL doesn't roll back failed migrations — hasColumn guards keep
        // this safe to re-run after a partial failure.
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'role_expires_at')) {
                $table->timestamp('role_expires_at')->nullable()->after('role');
            }
            if (! Schema::hasColumn('users', 'role_granted_by')) {
                $table->unsignedBigInteger('role_granted_by')->nullable()->after('role_expires_at');
            }
            if (! Schema::hasColumn('users', 'pending_role')) {
                $table->string('pending_role')->nullable()->after('role_granted_by');
            }
            if (! Schema::hasColumn('users', 'pending_role_expires_at')) {
                $table->timestamp('pending_role_expires_at')->nullable()->after('pending_role');
            }
            if (! Schema::hasColumn('users', 'role_change_requested_by')) {
                $table->unsignedBigInteger('role_change_requested_by')->nullable()->after('pending_role_expires_at');
            }
            if (! Schema::hasColumn('users', 'role_change_requested_at')) {
                $table->timestamp('role_change_requested_at')->nullable()->after('role_change_requested_by');
            }
        });

        if (! collect(Schema::getIndexes('users'))->contains('name', 'users_pending_role_index')) {
            Schema::table('users', fn (Blueprint $table) => $table->index('pending_role'));
        }

        Schema::table('audit_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('audit_logs', 'prev_hash')) {
                $table->char('prev_hash', 64)->nullable()->after('id');
            }
            if (! Schema::hasColumn('audit_logs', 'row_hash')) {
                $table->char('row_hash', 64)->nullable()->after('prev_hash');
            }
        });

        // F11 — users.role only stores role CODES now. Convert any legacy
        // rows that stored the numeric role id; values that match no role
        // (e.g. '0') are left alone and simply resolve to no role.
        if (Schema::hasTable('roles')) {
            // Portable backfill (works on MySQL and the sqlite test DB):
            // numeric users.role values become the role code; values that
            // match no role are left alone and resolve to nothing.
            $codesById = DB::table('roles')->pluck('code', 'id');

            DB::table('users')->whereNotNull('role')->orderBy('id')
                ->chunk(500, function ($users) use ($codesById) {
                    foreach ($users as $u) {
                        $role = (string) $u->role;
                        if (ctype_digit($role) && isset($codesById[(int) $role])) {
                            DB::table('users')->where('id', $u->id)
                                ->update(['role' => $codesById[(int) $role]]);
                        }
                    }
                });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['pending_role']);
            $table->dropColumn([
                'role_expires_at', 'role_granted_by',
                'pending_role', 'pending_role_expires_at',
                'role_change_requested_by', 'role_change_requested_at',
            ]);
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropColumn(['prev_hash', 'row_hash']);
        });
    }
};
