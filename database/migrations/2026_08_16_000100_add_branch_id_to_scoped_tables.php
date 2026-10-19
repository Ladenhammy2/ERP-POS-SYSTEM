<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'departments',
            'employees',
            'payroll_periods',
            'payslips',
            'allowances',
            'employee_allowance',
            'deductions',
            'employee_deduction',
            'leave_requests',
            'weekly_plans',
            'deliveries',
            'employee_documents',
            'attendance_events',
            'attendance_daily',
            'shift_definitions',
            'employee_shift_assignments',
            'holidays',
            'attendance_exceptions',
            'attendance_corrections',
            'attendance_timesheets',
            'meetings',
            'advance_salary_requests',
            'activities',
        ];

        foreach ($tables as $tableName) {
            if (Schema::hasTable($tableName) && !Schema::hasColumn($tableName, 'branch_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $afterColumn = Schema::hasColumn($tableName, 'company_id') ? 'company_id' : 'id';
                    $table->foreignId('branch_id')->nullable()->after($afterColumn)->constrained('branches')->nullOnDelete();
                    $table->index('branch_id');
                });
            }
        }
    }

    public function down(): void
    {
        $tables = [
            'departments',
            'employees',
            'payroll_periods',
            'payslips',
            'allowances',
            'employee_allowance',
            'deductions',
            'employee_deduction',
            'leave_requests',
            'weekly_plans',
            'deliveries',
            'employee_documents',
            'attendance_events',
            'attendance_daily',
            'shift_definitions',
            'employee_shift_assignments',
            'holidays',
            'attendance_exceptions',
            'attendance_corrections',
            'attendance_timesheets',
            'meetings',
            'advance_salary_requests',
            'activities',
        ];

        foreach (array_reverse($tables) as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'branch_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $table->dropForeign(['branch_id']);
                    $table->dropIndex(['branch_id']);
                    $table->dropColumn('branch_id');
                });
            }
        }
    }
};
