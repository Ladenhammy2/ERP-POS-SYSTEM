<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-batch attribution for sale lines. A multi-batch FEFO consume (or an
 * explicit batch pick) records exactly which lots supplied the line —
 * used for pro-rata return restocks, stock reversals on edit/delete/
 * draft-conversion, and precise batch reporting. sale_items.batch_id
 * remains the first consumed lot for display/back-compat.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sale_item_batches')) {
            return;
        }

        Schema::create('sale_item_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained('product_batches')->cascadeOnDelete();
            $table->decimal('quantity', 15, 4);
            $table->timestamps();

            $table->index(['sale_item_id']);
            $table->index(['batch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_item_batches');
    }
};
