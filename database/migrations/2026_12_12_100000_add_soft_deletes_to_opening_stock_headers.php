<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Opening stock drafts used to hard-delete — inconsistent with sales,
 * POs and adjustments which all flow through the Recycle Bin. A draft
 * now soft-deletes so it can be restored or reviewed; only posted rows
 * stay undeletable (they already 422 on delete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('opening_stock_headers', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('opening_stock_headers', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
