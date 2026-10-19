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
        Schema::create('activity_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('activity_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('rsvp_status', ['Attending', 'Declined', 'Waitlisted', 'Interested'])->default('Interested');
            $table->enum('attendance_status', ['Absent', 'Present'])->nullable();
            $table->dateTime('check_in_time')->nullable();
            $table->string('ticket_hash', 64)->unique()->nullable();
            $table->text('dietary_or_special_notes')->nullable();
            $table->integer('plus_ones')->default(0);
            $table->dateTime('notified_at')->nullable();
            $table->dateTime('reminder_sent_at')->nullable();
            $table->timestamps();
            $table->unique(['activity_id', 'user_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('activity_participants');
    }
};
