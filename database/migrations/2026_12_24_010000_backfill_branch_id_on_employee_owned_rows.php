<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Employee-owned rows written by session-less contexts (device ingest,
     * CalculateAttendanceJob, observers) carried a NULL branch_id — with
     * branchScopeIncludesSharedRows=false that hid them from every
     * branch-restricted user. Stamp each row with its employee's branch.
     *
     * Child tables inherit their parent's branch instead.
     */
    public function up(): void
    {
        // employee_id-bearing tables → employees.branch_id
        $employeeOwned = [
            'attendance_events',
            'attendance_daily',
            'attendance_exceptions',
            'attendance_timesheets',
            'attendance_corrections',
            'attendance_offline_queue',
            'shift_instances',
            'employee_shift_assignments',
            'employee_allowance',
            'employee_deduction',
            'leave_balances',
            'leave_requests',
            'deliveries',
            'weekly_plans',
            'employee_documents',
            'advance_salary_requests',
            'payslips',
        ];

        foreach ($employeeOwned as $table) {
            if (! Schema::hasTable($table)
                || ! Schema::hasColumn($table, 'branch_id')
                || ! Schema::hasColumn($table, 'employee_id')) {
                continue;
            }

            DB::statement(
                "UPDATE {$table} SET branch_id = (
                    SELECT branch_id FROM employees WHERE employees.id = {$table}.employee_id
                ) WHERE branch_id IS NULL"
            );
        }

        // Parent-inheriting children → parent.branch_id
        $viaParent = [
            // child table => [parent table, fk column on child]
            'weekly_plan_days' => ['weekly_plans', 'weekly_plan_id'],
            'weekly_plan_change_logs' => ['weekly_plans', 'weekly_plan_id'],
            'delivery_trackings' => ['deliveries', 'delivery_id'],
            'payslip_items' => ['payslips', 'payslip_id'],
            'document_versions' => ['employee_documents', 'employee_document_id'],
        ];

        foreach ($viaParent as $table => [$parentTable, $fk]) {
            if (! Schema::hasTable($table)
                || ! Schema::hasColumn($table, 'branch_id')
                || ! Schema::hasColumn($table, $fk)
                || ! Schema::hasTable($parentTable)) {
                continue;
            }

            DB::statement(
                "UPDATE {$table} SET branch_id = (
                    SELECT branch_id FROM {$parentTable} WHERE {$parentTable}.id = {$table}.{$fk}
                ) WHERE branch_id IS NULL"
            );
        }
    }

    public function down(): void
    {
        // Backfill is data repair — reversing it would re-hide correctly
        // stamped rows. Intentionally a no-op.
    }
};
