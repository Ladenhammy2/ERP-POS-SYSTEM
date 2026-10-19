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
        Schema::create('activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->enum('category', ['TeamBuilding', 'Wellness', 'CSR', 'Social', 'Workshop', 'Training']);
            $table->text('description')->nullable();
            $table->enum('location_type', ['InPerson', 'Virtual', 'Hybrid'])->default('InPerson');
            $table->text('venue_address_or_link')->nullable();
            $table->dateTime('start_datetime');
            $table->dateTime('end_datetime');
            $table->integer('max_capacity')->nullable();
            $table->dateTime('rsvp_deadline')->nullable();
            $table->decimal('budget', 15, 2)->nullable();
            $table->decimal('budget_2', 15, 2)->nullable();
            $table->decimal('actual_cost', 15, 2)->nullable();
            $table->decimal('actual_cost_2', 15, 2)->nullable();
            $table->foreignId('organizer_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('target_audience')->nullable();
            $table->enum('status', ['Draft', 'Published', 'Ongoing', 'Completed', 'Cancelled'])->default('Draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('activities');
    }
};
