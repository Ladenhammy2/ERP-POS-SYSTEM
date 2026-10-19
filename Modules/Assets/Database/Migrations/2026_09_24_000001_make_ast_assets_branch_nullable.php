<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // branch_id NULL = company-level asset (BelongsToCompany convention).
        Schema::table('ast_assets', function ($table) {
            $table->unsignedBigInteger('branch_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('ast_assets', function ($table) {
            $table->unsignedBigInteger('branch_id')->nullable(false)->change();
        });
    }
};
