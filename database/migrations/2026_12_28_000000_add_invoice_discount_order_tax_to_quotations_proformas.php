<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['quotations', 'proformas'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                // Invoice-level discount
                $table->enum('invoice_discount_type', ['NONE', 'FIXED', 'PERCENTAGE'])->default('NONE')->after('discount_total');
                $table->decimal('invoice_discount_value', 16, 4)->default(0)->after('invoice_discount_type');
                $table->decimal('invoice_discount_amount', 16, 4)->default(0)->after('invoice_discount_value');

                // Order tax (applied after invoice discount)
                $table->decimal('order_tax_rate', 8, 4)->default(0)->after('tax_total');
                $table->decimal('order_tax_amount', 16, 4)->default(0)->after('order_tax_rate');
            });
        }
    }

    public function down(): void
    {
        foreach (['quotations', 'proformas'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn([
                    'invoice_discount_type',
                    'invoice_discount_value',
                    'invoice_discount_amount',
                    'order_tax_rate',
                    'order_tax_amount',
                ]);
            });
        }
    }
};
