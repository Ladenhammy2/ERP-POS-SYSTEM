<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checkout / document idempotency.
 *
 * Every create endpoint that moves money or stock accepts an optional
 * client_request_id — a UUID the form mints once per instance. The unique
 * (company_id, client_request_id) index makes a double-click, network
 * retry or replayed POST collapse onto the row the first request created,
 * instead of allocating a second invoice number and deducting stock twice.
 *
 * NULL is allowed (MySQL permits repeated NULLs in a unique index) so legacy
 * rows and server-initiated writes need no backfill.
 */
return new class extends Migration
{
    private const TABLES = [
        'sales',
        'sale_payments',
        'sales_returns',
        'purchase_orders',
        'purchase_payments',
        'goods_received_notes',
        'expenses',
        'expense_payments',
        'pos_register_movements',
        'stock_adjustment_headers',
        'stock_transfers',
        'quotations',
        'proformas',
        'pos_holds',
        'opening_stock_headers',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (!Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'client_request_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->string('client_request_id', 64)->nullable()->after('company_id');
                $table->unique(['company_id', 'client_request_id'], self::indexName($tableName));
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'client_request_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropUnique(self::indexName($tableName));
                $table->dropColumn('client_request_id');
            });
        }
    }

    private static function indexName(string $table): string
    {
        return $table . '_client_request_unique';
    }
};
