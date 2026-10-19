<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Natural keys (employee_number, email, codes) were globally unique, so a
 * value used by one tenant blocked every other tenant — with a 1062 or a
 * misleading validation error. Scope each to (company_id, column).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['employee_number']);
            $table->dropUnique(['email']);
            $table->unique(['company_id', 'employee_number']);
            $table->unique(['company_id', 'email']);
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->unique(['company_id', 'code']);
        });

        Schema::table('allowances', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->unique(['company_id', 'code']);
        });

        Schema::table('deductions', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->unique(['company_id', 'code']);
        });

        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropUnique(['code']);
            $table->unique(['company_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'employee_number']);
            $table->dropUnique(['company_id', 'email']);
            $table->unique(['employee_number']);
            $table->unique(['email']);
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'code']);
            $table->unique(['code']);
        });

        Schema::table('allowances', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'code']);
            $table->unique(['code']);
        });

        Schema::table('deductions', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'code']);
            $table->unique(['code']);
        });

        Schema::table('leave_types', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'code']);
            $table->unique(['code']);
        });
    }
};
