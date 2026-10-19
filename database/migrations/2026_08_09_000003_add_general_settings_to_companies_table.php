<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedInteger('default_pagination')->default(10)->after('date_format');
            $table->unsignedTinyInteger('default_currency_precision')->default(2)->after('default_pagination');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['default_pagination', 'default_currency_precision']);
        });
    }
};
