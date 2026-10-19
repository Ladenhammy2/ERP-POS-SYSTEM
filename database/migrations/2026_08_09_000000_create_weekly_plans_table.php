<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('week_start_date');
            $table->date('week_end_date');
            $table->string('title')->nullable();
            $table->enum('status', ['draft', 'plan_pending', 'plan_approved', 'executing', 'execution_pending', 'completed', 'rejected'])->default('draft');
            $table->timestamp('plan_submitted_at')->nullable();
            $table->foreignId('plan_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('plan_approved_at')->nullable();
            $table->text('plan_rejection_reason')->nullable();
            $table->timestamp('execution_submitted_at')->nullable();
            $table->foreignId('execution_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('execution_approved_at')->nullable();
            $table->text('execution_rejection_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
            $table->index(['company_id', 'status']);
            $table->index('week_start_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_plans');
    }
};
