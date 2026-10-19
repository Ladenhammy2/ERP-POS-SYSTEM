<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();

            // Basic Information
            $table->string('name');
            $table->string('sku')->unique();
            $table->string('barcode')->nullable();
            $table->enum('type', ['physical', 'service', 'assembly', 'digital'])->default('physical');
            $table->foreignId('category_id')->nullable()->constrained('product_categories')->nullOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained('product_brands')->nullOnDelete();
            $table->text('description')->nullable();
            $table->string('image')->nullable();

            // Pricing & Tax
            $table->decimal('cost_price', 16, 4)->default(0);
            $table->decimal('retail_profit_percent', 8, 4)->default(0);
            $table->decimal('selling_price', 16, 4)->default(0);
            $table->decimal('wholesale_profit_percent', 8, 4)->default(0);
            $table->decimal('wholesale_price', 16, 4)->default(0);
            $table->enum('tax_class', ['standard', 'zero_rated', 'exempt'])->default('standard');
            $table->boolean('tax_inclusive')->default(false);
            $table->json('wholesale_tiers')->nullable();

            // Inventory & Stock Tracking
            $table->boolean('track_stock')->default(true);
            $table->decimal('opening_quantity', 16, 4)->default(0);
            $table->decimal('reorder_level', 16, 4)->default(0);
            $table->decimal('reorder_quantity', 16, 4)->default(0);
            $table->foreignId('unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->boolean('lot_batch_tracking')->default(false);
            $table->boolean('expiry_tracking')->default(false);
            $table->boolean('serial_tracking')->default(false);

            // Variants & Modifiers
            $table->boolean('has_variants')->default(false);
            $table->json('variant_data')->nullable();
            $table->json('modifiers')->nullable();

            // POS & Channel Settings
            $table->boolean('sellable_pos')->default(true);
            $table->boolean('sellable_online')->default(false);
            $table->boolean('fast_key')->default(false);
            $table->enum('age_restriction', ['none', '18_plus', '21_plus', 'prescription'])->default('none');

            // Supplier & Procurement
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('supplier_product_code')->nullable();
            $table->foreignId('warranty_policy_id')->nullable()->constrained('warranty_policies')->nullOnDelete();

            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('category_id');
            $table->index('brand_id');
            $table->index('supplier_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
