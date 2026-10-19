<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('contact_id')->constrained('crm_leads_and_customers')->cascadeOnDelete();
            $table->foreignId('template_id')->nullable()->constrained('crm_proposal_templates')->nullOnDelete();
            $table->unsignedBigInteger('proforma_id')->nullable();
            $table->string('subject');
            $table->longText('body');
            $table->enum('status', ['draft', 'sent', 'accepted', 'declined', 'revised'])->default('draft');
            $table->dateTime('sent_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('proforma_id')->references('id')->on('proformas')->nullOnDelete();
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_proposals');
    }
};
