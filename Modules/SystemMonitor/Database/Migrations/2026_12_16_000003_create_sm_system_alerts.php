<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One OPEN row per (rule, company) at a time — repeated breaches
        // update triggered_at/context instead of stacking rows.
        Schema::create('sm_system_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('rule', 50);
            $table->string('severity', 20)->default('warning'); // info | warning | critical
            $table->string('message');
            $table->json('context')->nullable();
            $table->string('status', 20)->default('open');      // open | acknowledged | resolved
            $table->timestamp('triggered_at');
            $table->unsignedBigInteger('acknowledged_by')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['rule', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sm_system_alerts');
    }
};
