<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->enum('device_type', ['BIOMETRIC', 'RFID', 'NFC', 'KIOSK', 'PIN_PAD']);
            $table->string('serial_number', 100)->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('api_key', 255)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'is_active']);
            $table->index('api_key');
        });

        Schema::table('attendance_events', function (Blueprint $table) {
            $table->foreign('device_id', 'att_events_device_fk')
                ->references('id')->on('attendance_devices')->nullOnDelete();
            $table->foreign('location_id', 'att_events_location_fk')
                ->references('id')->on('attendance_locations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropForeign('att_events_device_fk');
            $table->dropForeign('att_events_location_fk');
        });

        Schema::dropIfExists('attendance_devices');
    }
};
