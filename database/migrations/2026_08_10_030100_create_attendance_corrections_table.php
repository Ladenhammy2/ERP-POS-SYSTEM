<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_daily_id')->nullable()->constrained('attendance_daily')->nullOnDelete();
            $table->unsignedBigInteger('exception_id')->nullable();
            $table->enum('correction_type', ['MISSING_PUNCH', 'TIME_ADJUSTMENT', 'STATUS_OVERRIDE', 'MANUAL_ENTRY']);
            $table->date('target_date');
            $table->enum('requested_event_type', ['CLOCK_IN', 'BREAK_START', 'BREAK_END', 'CLOCK_OUT'])->nullable();
            $table->timestamp('requested_time')->nullable();
            $table->text('reason');
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['employee_id', 'target_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_corrections');
    }
};
