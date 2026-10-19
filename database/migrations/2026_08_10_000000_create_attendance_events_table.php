<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('shift_instance_id')->nullable();
            $table->enum('event_type', ['CLOCK_IN', 'BREAK_START', 'BREAK_END', 'CLOCK_OUT']);
            $table->timestamp('event_time');
            $table->string('timezone', 50);
            $table->enum('source', ['WEB', 'MOBILE_APP', 'KIOSK', 'BIOMETRIC', 'MANUAL']);
            $table->unsignedBigInteger('device_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->decimal('latitude', 10, 8)->nullable();
            $table->decimal('longitude', 11, 8)->nullable();
            $table->enum('verification_method', ['GPS', 'PIN', 'RFID', 'FINGERPRINT', 'FACE', 'MANUAL'])->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['employee_id', 'event_time']);
            $table->index(['company_id', 'event_time']);
            $table->index('shift_instance_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_events');
    }
};
