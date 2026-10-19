<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // F2 — tenant-owned roles. NULL company_id = platform-owned role
        // (system roles + shared templates): assignable everywhere,
        // writable only by the superadmin. A role with company_id set is
        // visible/editable/assignable only inside that tenant.
        Schema::table('roles', function (Blueprint $table) {
            $table->foreignId('company_id')->nullable()->after('code')
                ->constrained()->nullOnDelete()->index();
        });

        // Role names only need to be unique inside a tenant (or among
        // platform roles); `code` stays globally unique because users.role
        // resolves by code.
        Schema::table('roles', function (Blueprint $table) {
            $table->dropUnique(['name']);
            $table->unique(['company_id', 'name']);
        });

        // F3 — permission codes are infrastructure. Seeded permissions are
        // marked system (immutable code + undeletable); permissions created
        // through the API are marked false explicitly by the controller.
        // Default TRUE fails closed for any unguarded creation path.
        Schema::table('permissions', function (Blueprint $table) {
            $table->boolean('is_system')->default(true)->after('status')->index();
        });
        DB::table('permissions')->update(['is_system' => true]);

        // F5 — payroll segregation of duties needs to know who generated
        // the payslip. Nullable so legacy rows stay approvable.
        Schema::table('payslips', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('notes')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payslips', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
        Schema::table('permissions', function (Blueprint $table) {
            $table->dropColumn('is_system');
        });
        Schema::table('roles', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'name']);
            $table->unique('name');
            $table->dropConstrainedForeignId('company_id');
        });
    }
};
