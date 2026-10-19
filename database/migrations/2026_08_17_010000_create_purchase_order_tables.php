<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('po_number')->unique();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->enum('status', ['PENDING', 'ORDERED', 'PARTIALLY_RECEIVED', 'FULLY_RECEIVED', 'CANCELLED'])->default('PENDING');
            $table->date('order_date');
            $table->date('expected_date')->nullable();
            $table->text('notes')->nullable();

            // Aggregate Financial Summaries
            $table->decimal('gross_subtotal', 16, 4)->default(0);
            $table->decimal('discount_total', 16, 4)->default(0);
            $table->decimal('net_subtotal', 16, 4)->default(0);
            $table->decimal('tax_total', 16, 4)->default(0);
            $table->decimal('grand_total', 16, 4)->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('supplier_id');
            $table->index('status');
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('ordered_qty', 16, 4);
            $table->decimal('received_qty', 16, 4)->default(0);
            $table->decimal('unit_cost', 16, 4);

            // Line-Item Discount Fields
            $table->enum('discount_type', ['NONE', 'FIXED', 'PERCENTAGE'])->default('NONE');
            $table->decimal('discount_value', 16, 4)->default(0);
            $table->decimal('discount_amount', 16, 4)->default(0);

            // Tax & Totals
            $table->decimal('tax_rate', 8, 4)->default(0);
            $table->decimal('tax_amount', 16, 4)->default(0);
            $table->decimal('net_cost', 16, 4)->default(0);
            $table->decimal('line_total', 16, 4)->default(0);

            $table->timestamps();

            $table->index('purchase_order_id');
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
    }
};
