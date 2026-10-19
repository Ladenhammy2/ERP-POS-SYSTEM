<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Reports filter sales by company + status + sale_date range on nearly
        // every query, and join/filter sale_payments by sale_id + payment_date.
        Schema::table('sales', function (Blueprint $table) {
            $table->index(['company_id', 'status', 'sale_date'], 'sales_company_status_sale_date_idx');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->index(['sale_id', 'payment_date'], 'sale_payments_sale_payment_date_idx');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->index(['sale_id', 'product_id'], 'sale_items_sale_product_idx');
        });

        Schema::table('sales_returns', function (Blueprint $table) {
            $table->index(['company_id', 'status', 'return_date'], 'sales_returns_company_status_return_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->dropIndex('sales_returns_company_status_return_date_idx');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex('sale_items_sale_product_idx');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropIndex('sale_payments_sale_payment_date_idx');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex('sales_company_status_sale_date_idx');
        });
    }
};
