<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            // Invoice-level (overall) discount fields
            $table->enum('invoice_discount_type', ['NONE', 'FIXED', 'PERCENTAGE'])->default('NONE')->after('discount_total');
            $table->decimal('invoice_discount_value', 16, 4)->default(0)->after('invoice_discount_type');
            $table->decimal('invoice_discount_amount', 16, 4)->default(0)->after('invoice_discount_value');

            // Order-level tax (applied after invoice discount, before shipping)
            $table->decimal('order_tax_rate', 8, 4)->default(0)->after('tax_total');
            $table->decimal('order_tax_amount', 16, 4)->default(0)->after('order_tax_rate');

            // Shipping details
            $table->text('shipping_address')->nullable()->after('order_tax_amount');
            $table->decimal('shipping_charges', 16, 4)->default(0)->after('shipping_address');
            $table->enum('shipping_status', ['PENDING', 'IN_TRANSIT', 'DELIVERED', 'CANCELLED'])->default('PENDING')->after('shipping_charges');
            $table->string('delivered_to')->nullable()->after('shipping_status');
            $table->string('delivery_person')->nullable()->after('delivered_to');
            $table->string('shipping_document')->nullable()->after('delivery_person');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn([
                'invoice_discount_type',
                'invoice_discount_value',
                'invoice_discount_amount',
                'order_tax_rate',
                'order_tax_amount',
                'shipping_address',
                'shipping_charges',
                'shipping_status',
                'delivered_to',
                'delivery_person',
                'shipping_document',
            ]);
        });
    }
};
