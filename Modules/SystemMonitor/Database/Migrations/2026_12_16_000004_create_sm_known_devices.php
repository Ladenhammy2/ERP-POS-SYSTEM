<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Device trust baseline — one row per (user, normalized device
        // signature). "New device"/"new IP" sign-in alerts compare each
        // login against this table; the first-ever login records the
        // baseline silently.
        Schema::create('sm_known_devices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('agent_hash', 40)->index();   // sha1("browser|os")
            $table->string('agent_label', 80);           // "Chrome on Windows"
            $table->string('user_agent')->nullable();    // raw UA, truncated
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['user_id', 'agent_hash']);
            $table->index(['user_id', 'ip_address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sm_known_devices');
    }
};
