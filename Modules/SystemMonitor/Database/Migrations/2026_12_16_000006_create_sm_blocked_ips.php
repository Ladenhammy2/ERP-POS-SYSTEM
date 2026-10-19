<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Network-level blocks. Enforcement is box-wide (an IP attacking
        // one tenant is a brute-force source for all); company_id records
        // which tenant's audit trail triggered it. Active = revoked_at
        // NULL and (expires_at NULL or in the future). History rows are
        // kept for review until pruning.
        Schema::create('sm_blocked_ips', function (Blueprint $table) {
            $table->id();
            $table->string('ip_address', 45)->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->string('reason')->nullable();
            $table->json('context')->nullable();
            $table->string('source', 10)->default('auto'); // auto | manual
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('expires_at')->nullable();   // NULL = permanent
            $table->unsignedBigInteger('revoked_by')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['ip_address', 'revoked_at'], 'sm_blocked_ips_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sm_blocked_ips');
    }
};
