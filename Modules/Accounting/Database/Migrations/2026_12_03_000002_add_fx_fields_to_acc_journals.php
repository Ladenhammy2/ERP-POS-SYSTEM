<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FX capture: a journal's lines are always in company base currency, but
 * the source document may have been in another currency. These columns
 * record what the document's currency was, how much it totalled in that
 * currency, and the conversion rate applied — cross-currency postings
 * become traceable instead of silently booked as base amounts.
 *
 * fx_rate convention: base_amount = foreign_amount × fx_rate.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('acc_journals', function (Blueprint $table) {
            $table->string('currency_code', 3)->nullable()->after('memo');
            $table->decimal('fx_rate', 20, 8)->nullable()->after('currency_code');
            $table->decimal('foreign_amount', 20, 4)->nullable()->after('fx_rate');
        });
    }

    public function down(): void
    {
        Schema::table('acc_journals', function (Blueprint $table) {
            $table->dropColumn(['currency_code', 'fx_rate', 'foreign_amount']);
        });
    }
};
