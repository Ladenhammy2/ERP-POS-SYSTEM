<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distinguish auto-populated payslip items (rebuilt from employee
 * allowance/deduction assignments by PayslipSyncService) from manually
 * added rows. Regenerate deletes only is_manual=false rows, so a manual
 * adjustment survives a re-sync. Legacy rows default to auto — same
 * rebuild semantics as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payslip_items') || Schema::hasColumn('payslip_items', 'is_manual')) {
            return;
        }

        Schema::table('payslip_items', function (Blueprint $table) {
            $table->boolean('is_manual')->default(false)->after('calculation_base');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payslip_items') || ! Schema::hasColumn('payslip_items', 'is_manual')) {
            return;
        }

        Schema::table('payslip_items', function (Blueprint $table) {
            $table->dropColumn('is_manual');
        });
    }
};
