<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Landed-cost components allocated to each received line at GRN time —
     * the PO's invoice-level discount, order tax and shipping charges are
     * apportioned by billed line value so net_unit_cost carries the full
     * cost of the goods and the AP journal equals the payable slice.
     */
    public function up(): void
    {
        Schema::table('goods_received_note_items', function (Blueprint $table) {
            $table->decimal('invoice_discount_share', 16, 4)->default(0)->after('discount_amount');
            $table->decimal('order_tax_share', 16, 4)->default(0)->after('invoice_discount_share');
            $table->decimal('shipping_share', 16, 4)->default(0)->after('order_tax_share');
        });
    }

    public function down(): void
    {
        Schema::table('goods_received_note_items', function (Blueprint $table) {
            $table->dropColumn(['invoice_discount_share', 'order_tax_share', 'shipping_share']);
        });
    }
};
