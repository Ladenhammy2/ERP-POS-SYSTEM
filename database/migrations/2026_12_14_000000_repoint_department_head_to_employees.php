<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A department head is a staff member, not a login. Repoint
     * head_of_department_id from users to employees so heads without
     * user accounts can be selected. Stored user ids are remapped to
     * the employee linked via employees.user_id in the same company;
     * heads with no employee record become NULL.
     */
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['head_of_department_id']);
        });

        DB::statement('UPDATE departments SET head_of_department_id = (SELECT id FROM employees WHERE employees.user_id = departments.head_of_department_id AND employees.company_id = departments.company_id LIMIT 1) WHERE head_of_department_id IS NOT NULL');

        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('head_of_department_id')->references('id')->on('employees')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['head_of_department_id']);
        });

        DB::statement('UPDATE departments SET head_of_department_id = (SELECT user_id FROM employees WHERE employees.id = departments.head_of_department_id) WHERE head_of_department_id IS NOT NULL');

        Schema::table('departments', function (Blueprint $table) {
            $table->foreign('head_of_department_id')->references('id')->on('users')->nullOnDelete();
        });
    }
};
