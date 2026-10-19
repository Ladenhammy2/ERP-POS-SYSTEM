<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->enum('movement_type', [
                'OPENING_STOCK',
                'PURCHASE_RECEIPT',
                'POS_SALE',
                'SALE_REVERSAL',
                'GRN_REVERSAL',
                'CUSTOMER_RETURN',
                'SUPPLIER_RETURN',
                'ADJUSTMENT_ADD',
                'ADJUSTMENT_SUBTRACT',
                'TRANSFER_IN',
                'TRANSFER_OUT',
                'SALES_RETURN',
                'SALES_RETURN_DAMAGED',
                'SALES_RETURN_REVERSAL',
            ]);
            $table->string('reference_no');
            $table->string('reference_type');
            $table->string('party_name')->nullable();
            $table->decimal('original_qty', 16, 4)->default(0);
            $table->decimal('quantity_delta', 16, 4)->default(0);
            $table->decimal('new_qty', 16, 4)->default(0);
            $table->decimal('unit_cost', 16, 4)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('user_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'branch_id']);
            $table->index(['reference_no']);
            $table->index(['movement_type']);
            $table->index(['created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
