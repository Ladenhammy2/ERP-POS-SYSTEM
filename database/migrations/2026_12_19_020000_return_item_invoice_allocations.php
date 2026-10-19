<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales returns previously recomputed only line-level pricing — the
 * invoice-level discount and the order-level tax were never apportioned
 * into returned lines, so a return on a discounted/order-taxed sale
 * over-credited the customer and the contra-revenue journal overstated
 * the revenue reversal.
 *
 * These columns store each returned line's share of the invoice discount
 * and order tax (weighted by the line's share of the invoice's
 * line-total). Shipping is deliberately never apportioned — freight is a
 * consumed service, not refundable goods.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->decimal('invoice_discount_share', 16, 4)->default(0)->after('discount_amount');
            $table->decimal('order_tax_share', 16, 4)->default(0)->after('tax_amount');
        });

        Schema::table('sales_returns', function (Blueprint $table) {
            $table->decimal('invoice_discount_total', 16, 4)->default(0)->after('discount_total');
            $table->decimal('order_tax_total', 16, 4)->default(0)->after('tax_total');
        });
    }

    public function down(): void
    {
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->dropColumn(['invoice_discount_share', 'order_tax_share']);
        });
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->dropColumn(['invoice_discount_total', 'order_tax_total']);
        });
    }
};
