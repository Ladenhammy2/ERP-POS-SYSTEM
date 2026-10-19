<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_adjustment_headers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('reference_no')->unique();
            $table->date('adjustment_date');
            $table->integer('total_items')->default(0);
            $table->decimal('net_quantity', 16, 4)->default(0);
            $table->text('notes')->nullable();
            $table->enum('status', ['draft', 'posted', 'cancelled'])->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
        });

        Schema::create('stock_adjustment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_adjustment_header_id')->constrained('stock_adjustment_headers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->enum('direction', ['ADD', 'SUBTRACT']);
            $table->decimal('current_quantity', 16, 4)->default(0);
            $table->decimal('adjusted_quantity', 16, 4)->default(0);
            $table->decimal('new_quantity', 16, 4)->default(0);
            $table->enum('reason', ['DAMAGED', 'EXPIRED', 'FOUND', 'SHRINKAGE', 'INTERNAL_USE', 'CORRECTION'])->default('CORRECTION');
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index('stock_adjustment_header_id');
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_adjustment_items');
        Schema::dropIfExists('stock_adjustment_headers');
    }
};
