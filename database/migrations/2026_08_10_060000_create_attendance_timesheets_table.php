<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_timesheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->integer('total_worked_minutes')->default(0);
            $table->integer('total_overtime_minutes')->default(0);
            $table->integer('total_late_minutes')->default(0);
            $table->integer('total_early_leave_minutes')->default(0);
            $table->integer('days_present')->default(0);
            $table->integer('days_absent')->default(0);
            $table->integer('days_on_leave')->default(0);
            $table->enum('lock_status', ['OPEN', 'LOCKED', 'EXPORTED'])->default('OPEN');
            $table->foreignId('locked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'period_start', 'period_end']);
            $table->index(['company_id', 'lock_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_timesheets');
    }
};
