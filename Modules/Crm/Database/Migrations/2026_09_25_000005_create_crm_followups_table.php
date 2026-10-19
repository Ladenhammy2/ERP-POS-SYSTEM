<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('contact_id')->constrained('crm_leads_and_customers')->cascadeOnDelete();
            $table->unsignedBigInteger('sale_id')->nullable();
            $table->foreignId('category_id')->nullable()->constrained('crm_followup_categories')->nullOnDelete();
            $table->string('title');
            $table->longText('description')->nullable();
            $table->dateTime('start_datetime')->index();
            $table->dateTime('end_datetime')->nullable();
            $table->enum('status', ['scheduled', 'completed', 'cancelled', 'overdue'])->default('scheduled');
            $table->enum('type', ['lead_followup', 'customer_followup', 'invoice_followup'])->default('lead_followup');
            $table->boolean('is_recurring')->default(false);
            $table->unsignedInteger('recurrence_interval')->nullable();
            $table->enum('recurrence_type', ['days', 'weeks', 'months'])->nullable();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('sale_id')->references('id')->on('sales')->nullOnDelete();
            $table->index(['company_id', 'status']);
            $table->index('assigned_to');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_followups');
    }
};
