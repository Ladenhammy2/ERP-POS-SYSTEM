<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_categories', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'product_categories_company_name_idx');
            $table->index(['company_id', 'is_active', 'sort_order'], 'product_categories_company_active_sort_idx');
            $table->index(['company_id', 'parent_id', 'sort_order'], 'product_categories_company_parent_sort_idx');
        });

        Schema::table('product_brands', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'product_brands_company_name_idx');
            $table->index(['company_id', 'is_active', 'sort_order'], 'product_brands_company_active_sort_idx');
        });

        Schema::table('product_units', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'product_units_company_name_idx');
            $table->index(['company_id', 'is_active', 'sort_order'], 'product_units_company_active_sort_idx');
        });

        Schema::table('product_attributes', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'product_attributes_company_name_idx');
            $table->index(['company_id', 'is_active', 'sort_order'], 'product_attributes_company_active_sort_idx');
            $table->index(['company_id', 'display_type', 'sort_order'], 'product_attributes_company_type_sort_idx');
        });

        Schema::table('product_attribute_values', function (Blueprint $table) {
            $table->index(['product_attribute_id', 'is_active', 'sort_order'], 'product_attribute_values_active_sort_idx');
        });

        Schema::table('warranty_policies', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'warranty_policies_company_name_idx');
            $table->index(['company_id', 'is_active', 'sort_order'], 'warranty_policies_company_active_sort_idx');
            $table->index(['company_id', 'type', 'sort_order'], 'warranty_policies_company_type_sort_idx');
        });

        Schema::table('expense_categories', function (Blueprint $table) {
            $table->index(['company_id', 'name'], 'expense_categories_company_name_idx');
            $table->index(['company_id', 'status', 'name'], 'expense_categories_company_status_name_idx');
            $table->index(['company_id', 'parent_id', 'name'], 'expense_categories_company_parent_name_idx');
        });
    }

    public function down(): void
    {
        Schema::table('expense_categories', function (Blueprint $table) {
            $table->dropIndex('expense_categories_company_parent_name_idx');
            $table->dropIndex('expense_categories_company_status_name_idx');
            $table->dropIndex('expense_categories_company_name_idx');
        });

        Schema::table('warranty_policies', function (Blueprint $table) {
            $table->dropIndex('warranty_policies_company_type_sort_idx');
            $table->dropIndex('warranty_policies_company_active_sort_idx');
            $table->dropIndex('warranty_policies_company_name_idx');
        });

        Schema::table('product_attribute_values', function (Blueprint $table) {
            $table->dropIndex('product_attribute_values_active_sort_idx');
        });

        Schema::table('product_attributes', function (Blueprint $table) {
            $table->dropIndex('product_attributes_company_type_sort_idx');
            $table->dropIndex('product_attributes_company_active_sort_idx');
            $table->dropIndex('product_attributes_company_name_idx');
        });

        Schema::table('product_units', function (Blueprint $table) {
            $table->dropIndex('product_units_company_active_sort_idx');
            $table->dropIndex('product_units_company_name_idx');
        });

        Schema::table('product_brands', function (Blueprint $table) {
            $table->dropIndex('product_brands_company_active_sort_idx');
            $table->dropIndex('product_brands_company_name_idx');
        });

        Schema::table('product_categories', function (Blueprint $table) {
            $table->dropIndex('product_categories_company_parent_sort_idx');
            $table->dropIndex('product_categories_company_active_sort_idx');
            $table->dropIndex('product_categories_company_name_idx');
        });
    }
};
