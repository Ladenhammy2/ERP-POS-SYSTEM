<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $indexListing = collect(Schema::getIndexListing('master_product_stocks'))->map(fn ($i) => strtolower($i))->all();

        if (in_array('master_product_stocks_product_id_branch_id_unique', $indexListing)) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->dropUnique(['product_id', 'branch_id']);
            });

            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->unique(['company_id', 'product_id', 'branch_id'], 'mst_company_product_branch_unique');
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        $indexListing = collect(Schema::getIndexListing('master_product_stocks'))->map(fn ($i) => strtolower($i))->all();

        if (in_array('mst_company_product_branch_unique', $indexListing)) {
            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->dropForeign(['product_id']);
                $table->dropUnique('mst_company_product_branch_unique');
            });

            Schema::table('master_product_stocks', function (Blueprint $table) {
                $table->unique(['product_id', 'branch_id']);
                $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            });
        }
    }
};
