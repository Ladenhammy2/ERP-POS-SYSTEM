<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The products table originally defined `sku` as a GLOBALLY unique column.
     * This prevents two companies from sharing the same SKU (e.g. PRD-0001),
     * which breaks product imports when a new company is created and the
     * auto-generated SKUs collide with existing ones from other companies.
     *
     * This migration replaces the global unique index on `sku` with a
     * composite unique index on `(company_id, sku)` so that SKUs remain
     * unique within each company but can be reused across companies.
     */
    public function up(): void
    {
        // Drop the global unique index on `sku`.
        // Index name differs by driver: MySQL uses `products_sku_unique`,
        // SQLite uses `sku_unique`.
        $indexListing = collect(Schema::getIndexListing('products'))
            ->map(fn ($i) => strtolower($i))
            ->all();

        if (in_array('products_sku_unique', $indexListing)) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropUnique('products_sku_unique');
            });
        } elseif (in_array('sku_unique', $indexListing)) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropUnique('sku_unique');
            });
        }

        // Add a composite unique index so SKUs are unique per company.
        $compositeListing = collect(Schema::getIndexListing('products'))
            ->map(fn ($i) => strtolower($i))
            ->all();

        if (!in_array('products_company_id_sku_unique', $compositeListing)) {
            Schema::table('products', function (Blueprint $table) {
                $table->unique(['company_id', 'sku'], 'products_company_id_sku_unique');
            });
        }
    }

    public function down(): void
    {
        // Drop the composite unique index.
        $indexListing = collect(Schema::getIndexListing('products'))
            ->map(fn ($i) => strtolower($i))
            ->all();

        if (in_array('products_company_id_sku_unique', $indexListing)) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropUnique('products_company_id_sku_unique');
            });
        }

        // Restore the original global unique index on `sku`.
        // Note: this will fail if there are duplicate SKUs across companies,
        // which is expected — the composite index is the correct schema.
        Schema::table('products', function (Blueprint $table) {
            $table->unique('sku', 'products_sku_unique');
        });
    }
};
