<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_shift_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shift_definition_id')->constrained('shift_definitions')->cascadeOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->tinyInteger('day_of_week')->nullable();
            $table->enum('recording_method', ['POSITIVE', 'NEGATIVE', 'OVERTIME_ONLY'])->default('POSITIVE');
            $table->timestamps();

            $table->index(['employee_id', 'effective_from']);
            $table->index(['company_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_shift_assignments');
    }
};
