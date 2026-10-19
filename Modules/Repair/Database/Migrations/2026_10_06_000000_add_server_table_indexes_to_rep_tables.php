<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rep_job_sheets')) {
            Schema::table('rep_job_sheets', function (Blueprint $table) {
                $table->index(['company_id', 'branch_id', 'created_at'], 'rep_job_sheets_company_branch_created_at_idx');
                $table->index(['company_id', 'technician_id', 'created_at'], 'rep_job_sheets_company_technician_created_at_idx');
                $table->index(['company_id', 'expected_delivery_at'], 'rep_job_sheets_company_expected_delivery_idx');
            });
        }

        if (Schema::hasTable('rep_brands')) {
            Schema::table('rep_brands', function (Blueprint $table) {
                $table->index(['company_id', 'is_active', 'name'], 'rep_brands_company_active_name_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rep_brands')) {
            Schema::table('rep_brands', function (Blueprint $table) {
                $table->dropIndex('rep_brands_company_active_name_idx');
            });
        }

        if (Schema::hasTable('rep_job_sheets')) {
            Schema::table('rep_job_sheets', function (Blueprint $table) {
                $table->dropIndex('rep_job_sheets_company_branch_created_at_idx');
                $table->dropIndex('rep_job_sheets_company_technician_created_at_idx');
                $table->dropIndex('rep_job_sheets_company_expected_delivery_idx');
            });
        }
    }
};
