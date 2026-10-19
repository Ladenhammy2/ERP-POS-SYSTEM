<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Thermal receipt preferences, grouped as one JSON blob (same pattern
        // as email_gateway_config / sms_gateway_config): mode, paper_width,
        // show_logo, show_customer, show_cashier, show_tax_breakdown,
        // show_due_balance, show_barcode, header_note, footer_text,
        // auto_print, copies.
        Schema::table('companies', function (Blueprint $table) {
            $table->json('receipt_settings')->nullable()->after('invoice_header_color');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('receipt_settings');
        });
    }
};
