<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('employee_id');
            $table->string('delivery_number')->unique();
            $table->string('title')->nullable();
            $table->text('description')->nullable();

            $table->string('pickup_location');
            $table->string('pickup_contact_name')->nullable();
            $table->string('pickup_contact_phone')->nullable();

            $table->string('delivery_location');
            $table->string('delivery_contact_name')->nullable();
            $table->string('delivery_contact_phone')->nullable();

            $table->enum('priority', ['low', 'medium', 'high'])->default('medium');
            $table->string('status')->default('draft');

            $table->date('requested_date');
            $table->date('scheduled_date')->nullable();
            $table->datetime('dispatched_at')->nullable();
            $table->datetime('delivered_at')->nullable();
            $table->datetime('completed_at')->nullable();

            $table->unsignedBigInteger('approved_by')->nullable();
            $table->datetime('approved_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('cancellation_reason')->nullable();

            $table->string('driver_name')->nullable();
            $table->string('driver_phone')->nullable();
            $table->string('tracking_number')->nullable();

            $table->decimal('cost', 12, 4)->nullable();
            $table->string('cost_currency', 10)->nullable();

            $table->text('notes')->nullable();

            $table->timestamps();

            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('employee_id')->references('id')->on('employees')->cascadeOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();

            $table->index(['company_id', 'status']);
            $table->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliveries');
    }
};
