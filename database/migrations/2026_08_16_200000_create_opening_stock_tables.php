<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opening_stock_headers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('reference_no')->unique();
            $table->date('entry_date');
            $table->decimal('total_amount', 16, 4)->default(0);
            $table->text('notes')->nullable();
            $table->enum('status', ['draft', 'posted'])->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('product_id');
        });

        Schema::create('opening_stock_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('opening_stock_header_id')->constrained('opening_stock_headers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('batch_number')->nullable();
            $table->date('mfg_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity', 16, 4)->default(0);
            $table->decimal('unit_cost', 16, 4)->default(0);
            $table->decimal('subtotal', 16, 4)->default(0);
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index('opening_stock_header_id');
            $table->index('product_id');
        });

        Schema::create('product_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('batch_number');
            $table->date('mfg_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('initial_quantity', 16, 4)->default(0);
            $table->decimal('current_quantity', 16, 4)->default(0);
            $table->decimal('unit_cost', 16, 4)->default(0);
            $table->enum('status', ['ACTIVE', 'EXPIRED', 'DEPLETED'])->default('ACTIVE');
            $table->timestamps();

            $table->unique(['product_id', 'batch_number', 'branch_id']);
            $table->index(['company_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_batches');
        Schema::dropIfExists('opening_stock_items');
        Schema::dropIfExists('opening_stock_headers');
    }
};
