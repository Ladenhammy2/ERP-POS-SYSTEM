<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['sale_items', 'quotation_items', 'proforma_items'] as $table) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, 'notes')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->text('notes')->nullable()->after('line_total');
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['sale_items', 'quotation_items', 'proforma_items'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'notes')) {
                Schema::table($table, function (Blueprint $table) {
                    $table->dropColumn('notes');
                });
            }
        }
    }
};
