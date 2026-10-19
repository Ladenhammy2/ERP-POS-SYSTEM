<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index('name');
            $table->index('barcode');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE products ADD FULLTEXT INDEX products_fulltext_search (name, sku, barcode)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE products DROP INDEX products_fulltext_search');
        }

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['barcode']);
            $table->dropIndex(['name']);
        });
    }
};
