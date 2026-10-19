<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->nullOnDelete();
            $table->string('transfer_number')->unique();
            $table->foreignId('source_branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('destination_branch_id')->constrained('branches')->cascadeOnDelete();
            $table->date('dispatch_date');
            $table->date('received_date')->nullable();
            $table->string('carrier_name')->nullable();
            $table->string('reference_no')->nullable();
            $table->text('notes')->nullable();
            $table->integer('total_items')->default(0);
            $table->decimal('total_quantity', 16, 4)->default(0);
            $table->decimal('total_value', 16, 4)->default(0);
            $table->enum('status', ['DRAFT', 'IN_TRANSIT', 'COMPLETED', 'PARTIALLY_RECEIVED', 'CANCELLED'])->default('DRAFT');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'branch_id']);
            $table->index('status');
            $table->index('transfer_number');
            $table->index('source_branch_id');
            $table->index('destination_branch_id');
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('source_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->decimal('quantity_transferred', 16, 4);
            $table->decimal('quantity_received', 16, 4)->nullable();
            $table->decimal('unit_cost', 16, 4)->default(0);
            $table->decimal('total_value', 16, 4)->default(0);
            $table->string('batch_number')->nullable();
            $table->date('mfg_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->timestamps();

            $table->index('stock_transfer_id');
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
    }
};
