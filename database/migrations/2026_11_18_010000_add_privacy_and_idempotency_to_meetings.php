<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            // Private = visible to organiser + attendees ONLY — enforced in
            // the API, never in prompts. Everyone else sees "Busy" at most.
            $table->boolean('is_private')->default(false)->after('status');
            // Idempotency key — a retried save returns the same meeting
            // instead of a second row with duplicated invitations.
            $table->string('client_request_id', 64)->nullable()->after('updated_by');
            $table->unique(['company_id', 'client_request_id'], 'meetings_company_req_unique');
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropUnique('meetings_company_req_unique');
            $table->dropColumn(['is_private', 'client_request_id']);
        });
    }
};
