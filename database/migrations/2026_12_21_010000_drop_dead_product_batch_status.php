<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * product_batches.status was a dead enum — nothing ever wrote EXPIRED or
 * DEPLETED; expiry is derived from expiry_date at query time. The column
 * is dropped and ProductBatch exposes a derived `status` accessor:
 * current_quantity <= 0 → DEPLETED, expiry_date < today → EXPIRED,
 * otherwise ACTIVE.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('product_batches', 'status')) {
            Schema::table('product_batches', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('product_batches', 'status')) {
            Schema::table('product_batches', function (Blueprint $table) {
                $table->enum('status', ['ACTIVE', 'EXPIRED', 'DEPLETED'])->default('ACTIVE');
            });
        }
    }
};
