<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                if (! Schema::hasColumn('sales', 'loyalty_points_earned')) {
                    $table->integer('loyalty_points_earned')->default(0)->after('balance_due');
                }
                if (! Schema::hasColumn('sales', 'loyalty_points_redeemed')) {
                    $table->integer('loyalty_points_redeemed')->default(0)->after('loyalty_points_earned');
                }
                if (! Schema::hasColumn('sales', 'loyalty_discount_amount')) {
                    $table->decimal('loyalty_discount_amount', 14, 4)->default(0)->after('loyalty_points_redeemed');
                }
                if (! Schema::hasColumn('sales', 'promotions_discount_amount')) {
                    $table->decimal('promotions_discount_amount', 14, 4)->default(0)->after('loyalty_discount_amount');
                }
            });
        }

        if (Schema::hasTable('sale_items')) {
            Schema::table('sale_items', function (Blueprint $table) {
                if (! Schema::hasColumn('sale_items', 'promotion_discount_amount')) {
                    $table->decimal('promotion_discount_amount', 14, 4)->default(0)->after('discount_amount');
                }
                if (! Schema::hasColumn('sale_items', 'allocated_order_discount')) {
                    $table->decimal('allocated_order_discount', 14, 4)->default(0)->after('promotion_discount_amount');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales')) {
            Schema::table('sales', function (Blueprint $table) {
                $cols = array_filter([
                    'loyalty_points_earned',
                    'loyalty_points_redeemed',
                    'loyalty_discount_amount',
                    'promotions_discount_amount',
                ], fn ($c) => Schema::hasColumn('sales', $c));
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('sale_items')) {
            Schema::table('sale_items', function (Blueprint $table) {
                $cols = array_filter([
                    'promotion_discount_amount',
                    'allocated_order_discount',
                ], fn ($c) => Schema::hasColumn('sale_items', $c));
                if (! empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
