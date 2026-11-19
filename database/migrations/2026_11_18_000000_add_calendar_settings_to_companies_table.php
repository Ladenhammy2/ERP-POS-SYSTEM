<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            // Calendar policy store — working hours, reminder/invitation
            // limits and culture limits, one JSON row per company, read by
            // the backend (conflicts, caps, slot search) and the assistant's
            // get_calendar_policy so they can never disagree.
            $table->json('calendar_settings')->nullable()->after('receipt_settings');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('calendar_settings');
        });
    }
};
