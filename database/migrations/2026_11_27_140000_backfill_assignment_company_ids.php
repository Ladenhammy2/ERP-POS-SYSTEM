<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Legacy rows were written before BelongsToCompany auto-stamped
        // company_id — NULL rows are invisible under the company scope,
        // which hides entire currencies from the allowance/deduction
        // reports. Backfill from the owning employee's company.
        foreach (['employee_allowance', 'employee_deduction'] as $table) {
            DB::statement("
                UPDATE {$table}
                SET company_id = (
                    SELECT employees.company_id
                    FROM employees
                    WHERE employees.id = {$table}.employee_id
                )
                WHERE {$table}.company_id IS NULL
                  AND EXISTS (
                    SELECT 1 FROM employees
                    WHERE employees.id = {$table}.employee_id
                      AND employees.company_id IS NOT NULL
                  )
            ");
        }
    }

    public function down(): void
    {
        // Data backfill — deliberately irreversible (restoring NULLs would
        // re-hide rows under the tenant scope).
    }
};
