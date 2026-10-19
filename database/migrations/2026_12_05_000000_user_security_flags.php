<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User-security flags:
 *  - must_change_password — set on admin-created accounts and admin password
 *    resets; the user is walled off from the API until they pick their own.
 *  - deleted_at           — soft deletes so offboarded users keep their
 *    identity for historical attribution (audit rows, created_by links).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')->default(false)->after('status');
            }
            if (! Schema::hasColumn('users', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
            $table->dropSoftDeletes();
        });
    }
};
