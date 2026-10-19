<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'sales',
            'products',
            'customers',
            'suppliers',
            'quotations',
            'proformas',
            'purchase_orders',
            'expenses',
            'sales_returns',
            'stock_transfers',
            'stock_adjustment_headers',
            'goods_received_notes',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->softDeletes()->after('id');
                });
            }
        }
    }

    public function down(): void
    {
        $tables = [
            'sales',
            'products',
            'customers',
            'suppliers',
            'quotations',
            'proformas',
            'purchase_orders',
            'expenses',
            'sales_returns',
            'stock_transfers',
            'stock_adjustment_headers',
            'goods_received_notes',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'deleted_at')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->dropSoftDeletes();
                });
            }
        }
    }
};
