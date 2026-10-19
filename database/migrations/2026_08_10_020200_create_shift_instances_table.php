<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_instances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_definition_id')->constrained('shift_definitions')->cascadeOnDelete();
            $table->date('instance_date');
            $table->timestamp('scheduled_start')->nullable();
            $table->timestamp('scheduled_end')->nullable();
            $table->timestamp('grace_deadline')->nullable();
            $table->enum('status', ['SCHEDULED', 'IN_PROGRESS', 'COMPLETED', 'MISSED', 'CANCELLED'])->default('SCHEDULED');
            $table->timestamps();

            $table->index(['employee_id', 'instance_date']);
            $table->index(['company_id', 'instance_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_instances');
    }
};
