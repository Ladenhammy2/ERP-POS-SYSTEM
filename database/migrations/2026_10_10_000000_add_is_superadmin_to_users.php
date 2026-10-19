<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Platform-owner tier for multi-tenant SaaS.
     *
     * `is_superadmin` grants global company access — the behaviour `role
     * === 'admin'` used to imply. Company admins keep full permissions
     * inside their own tenant but can no longer cross tenants. The flag
     * stays meaningful if the Superadmin module is removed (same global
     * access as before multi-tenancy).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_superadmin')->default(false)->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_superadmin');
        });
    }
};
