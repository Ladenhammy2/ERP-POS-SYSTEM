<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'products_company_name_idx');
            $table->index(['company_id', 'type', 'name'], 'products_company_type_name_idx');
            $table->index(['company_id', 'is_active', 'name'], 'products_company_active_name_idx');
            $table->index(['company_id', 'category_id', 'name'], 'products_company_category_name_idx');
            $table->index(['company_id', 'brand_id', 'name'], 'products_company_brand_name_idx');
            $table->index(['company_id', 'created_at'], 'products_company_created_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_company_name_idx');
            $table->dropIndex('products_company_type_name_idx');
            $table->dropIndex('products_company_active_name_idx');
            $table->dropIndex('products_company_category_name_idx');
            $table->dropIndex('products_company_brand_name_idx');
            $table->dropIndex('products_company_created_at_idx');
        });
    }
};
