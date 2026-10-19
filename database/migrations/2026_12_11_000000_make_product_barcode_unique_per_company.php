<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Barcode uniqueness was a controller pre-check only — two concurrent
 * creates could both pass it and write a duplicate barcode, letting one
 * product's scan ring up another at the terminal.
 *
 * A plain (company_id, barcode) unique index is wrong here for two reasons:
 *  - Soft-deleted products keep their barcode and its reuse is a tested
 *    contract (Recycle Bin restore / recreate flows).
 *  - MySQL treats NULLs as distinct, so deleted_at in the key would never
 *    fire for live rows anyway.
 *
 * Instead we add a generated column `barcode_live` = barcode while the row
 * is live, NULL once trashed — then a unique index on
 * (company_id, barcode_live). Live rows collide, trashed/blank rows don't.
 */
return new class extends Migration
{
    public function up(): void
    {
        // '' is not NULL — under a unique index two empty-string barcodes
        // would collide. Normalise to NULL first (live data shows none,
        // but the sweep is cheap insurance for other environments).
        DB::table('products')->where('barcode', '')->update(['barcode' => null]);

        // Refuse loudly if live data already violates the constraint —
        // an operator must resolve the listed dupes before the index
        // can be created.
        $dupes = DB::table('products')
            ->whereNull('deleted_at')
            ->whereNotNull('barcode')
            ->select('company_id', 'barcode')
            ->groupBy('company_id', 'barcode')
            ->havingRaw('COUNT(*) > 1')
            ->limit(20)
            ->get();

        if ($dupes->isNotEmpty()) {
            $list = $dupes->map(fn ($d) => "company {$d->company_id}: {$d->barcode}")->implode('; ');
            throw new RuntimeException(
                "Cannot add barcode unique index — duplicate live barcodes exist: {$list}"
            );
        }

        $expr = DB::getDriverName() === 'sqlite'
            ? 'CASE WHEN deleted_at IS NULL THEN barcode ELSE NULL END'
            : 'IF(deleted_at IS NULL, barcode, NULL)';

        DB::statement(
            "ALTER TABLE products ADD COLUMN barcode_live VARCHAR(255) " .
            "GENERATED ALWAYS AS ({$expr}) VIRTUAL"
        );
        DB::statement(
            'CREATE UNIQUE INDEX products_company_id_barcode_live_unique ' .
            'ON products (company_id, barcode_live)'
        );
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique('products_company_id_barcode_live_unique');
            $table->dropColumn('barcode_live');
        });
    }
};
