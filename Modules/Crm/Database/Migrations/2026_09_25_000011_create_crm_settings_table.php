<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crm_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained('companies')->cascadeOnDelete();
            $table->unsignedBigInteger('default_lead_source_id')->nullable();
            $table->unsignedBigInteger('default_life_stage_id')->nullable();
            $table->boolean('auto_assign_leads')->default(false);
            $table->enum('assignment_mode', ['round_robin', 'least_loaded'])->nullable();
            $table->json('email_gateway_config')->nullable();
            $table->json('sms_gateway_config')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crm_settings');
    }
};
