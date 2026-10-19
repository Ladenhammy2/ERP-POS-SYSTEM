<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->index(['company_id', 'status', 'created_at'], 'sales_company_status_created_at_idx');
            $table->index(['company_id', 'payment_status', 'created_at'], 'sales_company_payment_status_created_at_idx');
            $table->index(['company_id', 'branch_id', 'created_at'], 'sales_company_branch_created_at_idx');
            $table->index(['company_id', 'created_by', 'created_at'], 'sales_company_creator_created_at_idx');
            $table->index(['company_id', 'sale_date'], 'sales_company_sale_date_idx');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->index(['company_id', 'status', 'created_at'], 'purchase_orders_company_status_created_at_idx');
            $table->index(['company_id', 'payment_status', 'created_at'], 'purchase_orders_company_payment_status_created_at_idx');
            $table->index(['company_id', 'branch_id', 'created_at'], 'purchase_orders_company_branch_created_at_idx');
            $table->index(['company_id', 'created_by', 'created_at'], 'purchase_orders_company_creator_created_at_idx');
            $table->index(['company_id', 'order_date'], 'purchase_orders_company_order_date_idx');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->index(['company_id', 'payment_method', 'payment_date'], 'sale_payments_company_method_date_idx');
        });

        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->index(['company_id', 'payment_method', 'payment_date'], 'purchase_payments_company_method_date_idx');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_payments', function (Blueprint $table) {
            $table->dropIndex('purchase_payments_company_method_date_idx');
        });

        Schema::table('sale_payments', function (Blueprint $table) {
            $table->dropIndex('sale_payments_company_method_date_idx');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropIndex('purchase_orders_company_status_created_at_idx');
            $table->dropIndex('purchase_orders_company_payment_status_created_at_idx');
            $table->dropIndex('purchase_orders_company_branch_created_at_idx');
            $table->dropIndex('purchase_orders_company_creator_created_at_idx');
            $table->dropIndex('purchase_orders_company_order_date_idx');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex('sales_company_status_created_at_idx');
            $table->dropIndex('sales_company_payment_status_created_at_idx');
            $table->dropIndex('sales_company_branch_created_at_idx');
            $table->dropIndex('sales_company_creator_created_at_idx');
            $table->dropIndex('sales_company_sale_date_idx');
        });
    }
};
