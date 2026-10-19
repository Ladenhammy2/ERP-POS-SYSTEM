<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Tables that only need branch_id (already have company_id)
        $branchOnly = [
            'attendance_devices',
            'attendance_locations',
            'attendance_offline_queue',
            'audit_logs',
            'delivery_trackings',
            'document_audit_logs',
            'document_types',
            'document_versions',
            'leave_types',
            'shift_instances',
        ];

        foreach ($branchOnly as $tableName) {
            if (Schema::hasTable($tableName) && !Schema::hasColumn($tableName, 'branch_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $afterColumn = Schema::hasColumn($tableName, 'company_id') ? 'company_id' : 'id';
                    $table->foreignId('branch_id')->nullable()->after($afterColumn)->constrained('branches')->nullOnDelete();
                    $table->index('branch_id');
                });
            }
        }

        // Tables that need both company_id and branch_id
        $bothColumns = [
            'leave_balances',
            'payslip_items',
            'weekly_plan_change_logs',
            'weekly_plan_days',
        ];

        foreach ($bothColumns as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (!Schema::hasColumn($tableName, 'company_id')) {
                        $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
                        $table->index('company_id');
                    }
                    if (!Schema::hasColumn($tableName, 'branch_id')) {
                        $afterColumn = Schema::hasColumn($tableName, 'company_id') ? 'company_id' : 'id';
                        $table->foreignId('branch_id')->nullable()->after($afterColumn)->constrained('branches')->nullOnDelete();
                        $table->index('branch_id');
                    }
                });
            }
        }

        // leave_requests — only needs company_id (already has branch_id)
        if (Schema::hasTable('leave_requests') && !Schema::hasColumn('leave_requests', 'company_id')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                $afterColumn = Schema::hasColumn('leave_requests', 'branch_id') ? 'branch_id' : 'id';
                $table->foreignId('company_id')->nullable()->after($afterColumn)->constrained()->cascadeOnDelete();
                $table->index('company_id');
            });
        }
    }

    public function down(): void
    {
        $branchOnly = [
            'attendance_devices',
            'attendance_locations',
            'attendance_offline_queue',
            'audit_logs',
            'delivery_trackings',
            'document_audit_logs',
            'document_types',
            'document_versions',
            'leave_types',
            'shift_instances',
        ];

        foreach (array_reverse($branchOnly) as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'branch_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->dropForeign(['branch_id']);
                    $table->dropIndex(['branch_id']);
                    $table->dropColumn('branch_id');
                });
            }
        }

        $bothColumns = [
            'leave_balances',
            'payslip_items',
            'weekly_plan_change_logs',
            'weekly_plan_days',
        ];

        foreach (array_reverse($bothColumns) as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (Schema::hasColumn($tableName, 'branch_id')) {
                        $table->dropForeign(['branch_id']);
                        $table->dropIndex(['branch_id']);
                        $table->dropColumn('branch_id');
                    }
                    if (Schema::hasColumn($tableName, 'company_id')) {
                        $table->dropForeign(['company_id']);
                        $table->dropIndex(['company_id']);
                        $table->dropColumn('company_id');
                    }
                });
            }
        }

        if (Schema::hasTable('leave_requests') && Schema::hasColumn('leave_requests', 'company_id')) {
            Schema::table('leave_requests', function (Blueprint $table) {
                $table->dropForeign(['company_id']);
                $table->dropIndex(['company_id']);
                $table->dropColumn('company_id');
            });
        }
    }
};
