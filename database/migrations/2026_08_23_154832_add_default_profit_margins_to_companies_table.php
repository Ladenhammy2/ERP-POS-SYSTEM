<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->decimal('default_retail_profit_percent', 8, 4)->default(0)->after('invoice_header_color');
            $table->decimal('default_wholesale_profit_percent', 8, 4)->default(0)->after('default_retail_profit_percent');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['default_retail_profit_percent', 'default_wholesale_profit_percent']);
        });
    }
};
