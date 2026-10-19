<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropColumn('head_of_department');
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->foreignId('head_of_department_id')->nullable()->after('description')->constrained('users')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('departments', function (Blueprint $table) {
            $table->dropForeign(['head_of_department_id']);
            $table->dropColumn('head_of_department_id');
        });

        Schema::table('departments', function (Blueprint $table) {
            $table->string('head_of_department')->nullable()->after('description');
        });
    }
};
