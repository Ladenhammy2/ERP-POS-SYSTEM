<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_plan_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('weekly_plan_id')->constrained()->cascadeOnDelete();
            $table->date('plan_date');
            $table->unsignedTinyInteger('day_of_week')->default(0);

            // Planned (baseline, locked once plan_approved)
            $table->string('planned_location')->nullable();
            $table->string('planned_area')->nullable();
            $table->enum('planned_priority', ['low', 'medium', 'high'])->default('medium');
            $table->text('planned_description')->nullable();

            // Executed (editable while plan_approved / execution_pending)
            $table->string('actual_location')->nullable();
            $table->string('actual_area')->nullable();
            $table->enum('actual_priority', ['low', 'medium', 'high'])->nullable();
            $table->text('actual_description')->nullable();
            $table->text('execution_notes')->nullable();

            $table->timestamps();

            $table->unique(['weekly_plan_id', 'plan_date']);
            $table->index('plan_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_plan_days');
    }
};
