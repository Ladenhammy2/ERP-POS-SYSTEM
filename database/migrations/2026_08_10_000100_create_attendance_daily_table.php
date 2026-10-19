<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shift_instance_id')->nullable();
            $table->date('work_date');
            $table->timestamp('first_in')->nullable();
            $table->timestamp('last_out')->nullable();
            $table->integer('scheduled_minutes')->default(0);
            $table->integer('worked_minutes')->default(0);
            $table->integer('break_minutes')->default(0);
            $table->integer('late_minutes')->default(0);
            $table->integer('early_leave_minutes')->default(0);
            $table->integer('overtime_minutes')->default(0);
            $table->enum('status', ['PRESENT', 'ABSENT', 'LATE', 'ON_LEAVE', 'HOLIDAY', 'INCOMPLETE', 'MISSED_PUNCH'])->default('ABSENT');
            $table->enum('recording_method', ['POSITIVE', 'NEGATIVE', 'OVERTIME_ONLY'])->default('POSITIVE');
            $table->integer('calculation_version')->default(1);
            $table->enum('approval_status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['employee_id', 'work_date']);
            $table->index(['company_id', 'work_date']);
            $table->index(['employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_daily');
    }
};
