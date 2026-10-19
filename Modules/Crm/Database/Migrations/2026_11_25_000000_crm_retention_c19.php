<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // C19 — retention: per-company anonymization window plus markers
        // on contacts so a run is idempotent and a re-registration of the
        // same person can still be deduplicated via pii_hash.
        Schema::table('crm_settings', function (Blueprint $table) {
            $table->unsignedInteger('contact_retention_days')->nullable()->after('sms_gateway_config');
        });

        Schema::table('crm_leads_and_customers', function (Blueprint $table) {
            $table->timestamp('anonymized_at')->nullable()->index()->after('unsubscribed_at');
            $table->string('pii_hash', 64)->nullable()->after('anonymized_at');
        });
    }

    public function down(): void
    {
        Schema::table('crm_settings', function (Blueprint $table) {
            $table->dropColumn('contact_retention_days');
        });

        Schema::table('crm_leads_and_customers', function (Blueprint $table) {
            $table->dropIndex(['anonymized_at']);
            $table->dropColumn(['anonymized_at', 'pii_hash']);
        });
    }
};
