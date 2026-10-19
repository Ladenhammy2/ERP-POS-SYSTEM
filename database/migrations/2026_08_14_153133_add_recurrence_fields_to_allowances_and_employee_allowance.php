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
        Schema::table('allowances', function (Blueprint $table) {
            $table->enum('recurrence_type', ['forever', 'fixed_period'])->default('forever')->after('is_recurring');
            $table->unsignedInteger('recurrence_months')->nullable()->after('recurrence_type');
        });

        Schema::table('employee_allowance', function (Blueprint $table) {
            $table->enum('recurrence_type', ['forever', 'fixed_period'])->default('forever')->after('end_date');
            $table->unsignedInteger('recurrence_months')->nullable()->after('recurrence_type');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('employee_allowance', function (Blueprint $table) {
            $table->dropColumn(['recurrence_months', 'recurrence_type']);
        });

        Schema::table('allowances', function (Blueprint $table) {
            $table->dropColumn(['recurrence_months', 'recurrence_type']);
        });
    }
};
