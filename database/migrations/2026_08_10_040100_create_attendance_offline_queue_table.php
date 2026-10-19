<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_offline_queue', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->json('payload');
            $table->string('client_signature', 255);
            $table->timestamp('client_timestamp')->nullable();
            $table->enum('sync_status', ['PENDING', 'SYNCED', 'REJECTED'])->default('PENDING');
            $table->unsignedBigInteger('synced_event_id')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'sync_status']);
            $table->index(['employee_id', 'sync_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_offline_queue');
    }
};
