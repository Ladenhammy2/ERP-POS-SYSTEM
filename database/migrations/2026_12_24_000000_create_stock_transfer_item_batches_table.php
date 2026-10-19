<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-batch attribution for transfer lines — the Auto/FEFO mirror of
 * sale_item_batches. A batchless line for a tracked product resolves a
 * FEFO plan at save time: one row per source lot, with the lot's own
 * provenance + cost pinned server-side. quantity_received tracks how
 * much of each portion has landed so receives can create the right
 * destination lots and cancels can return each remainder to its origin.
 * The parent item's batch_number/mfg/expiry/source_batch_id keep the
 * first portion's values for display/back-compat, like sale_items.batch_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_transfer_item_batches')) {
            return;
        }

        Schema::create('stock_transfer_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_item_id')->constrained('stock_transfer_items')->cascadeOnDelete();
            $table->foreignId('source_batch_id')->nullable()->constrained('product_batches')->nullOnDelete();
            $table->string('batch_number')->nullable();
            $table->date('mfg_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity', 15, 4);
            $table->decimal('quantity_received', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->timestamps();

            $table->index(['stock_transfer_item_id']);
            $table->index(['source_batch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_item_batches');
    }
};
