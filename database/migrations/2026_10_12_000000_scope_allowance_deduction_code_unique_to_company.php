<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['allowances', 'deductions'] as $tableName) {
            $indexes = collect(Schema::getIndexListing($tableName))->map(fn ($i) => strtolower($i))->all();

            if (in_array("{$tableName}_code_unique", $indexes)) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropUnique(['code']);
                });
            }

            if (!in_array("{$tableName}_company_id_code_unique", $indexes)) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unique(['company_id', 'code']);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['allowances', 'deductions'] as $tableName) {
            $indexes = collect(Schema::getIndexListing($tableName))->map(fn ($i) => strtolower($i))->all();

            if (in_array("{$tableName}_company_id_code_unique", $indexes)) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropUnique(['company_id', 'code']);
                });
            }

            if (!in_array("{$tableName}_code_unique", $indexes)) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->unique('code');
                });
            }
        }
    }
};
