<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_daily_id')->constrained('attendance_daily')->cascadeOnDelete();
            $table->unsignedBigInteger('shift_instance_id')->nullable();
            $table->enum('exception_type', ['MISSING_PUNCH', 'MISSING_CLOCK_IN', 'MISSING_CLOCK_OUT', 'DUPLICATE_PUNCH', 'EARLY_LEAVE', 'LATE_ARRIVAL', 'LONG_BREAK', 'OUTSIDE_SCHEDULE']);
            $table->date('exception_date');
            $table->enum('severity', ['LOW', 'MEDIUM', 'HIGH'])->default('MEDIUM');
            $table->enum('status', ['OPEN', 'RESOLVED', 'IGNORED'])->default('OPEN');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['employee_id', 'exception_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_exceptions');
    }
};
