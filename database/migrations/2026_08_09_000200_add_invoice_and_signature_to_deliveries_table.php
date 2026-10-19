<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->string('invoice_number')->nullable()->after('tracking_number');
            $table->decimal('invoice_total', 12, 4)->nullable()->after('invoice_number');
            $table->string('requested_by')->nullable()->after('invoice_total');
            $table->longText('signature')->nullable()->after('requested_by');
        });
    }

    public function down(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropColumn(['invoice_number', 'invoice_total', 'requested_by', 'signature']);
        });
    }
};
