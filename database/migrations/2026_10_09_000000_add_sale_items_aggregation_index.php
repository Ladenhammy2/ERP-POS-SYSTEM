<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Covering index for report aggregations on sale_items.
     *
     * Every report breakdown filters sale_items by sale_id (subquery against
     * the filtered sales set) and groups/sums product_id, quantity, unit_price,
     * discount_amount, net_base, line_total and unit_cost. Without a covering
     * index MySQL materializes the filtered set into a temp table and does a
     * full row fetch per item — measured 6.1s vs 1.9s on ~41k sales / 650k
     * items. GROUP BY product_id still needs a sort, but index-only reads cut
     * the row-fetch cost entirely.
     */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->index(
                ['sale_id', 'product_id', 'quantity', 'unit_price', 'discount_amount', 'net_base', 'line_total', 'unit_cost'],
                'sale_items_agg_cover'
            );
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex('sale_items_agg_cover');
        });
    }
};
