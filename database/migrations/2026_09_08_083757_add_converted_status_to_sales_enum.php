<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales MODIFY COLUMN status ENUM('DRAFT','COMPLETED','PARTIALLY_RETURNED','FULLY_RETURNED','CANCELLED','CONVERTED') NOT NULL DEFAULT 'COMPLETED'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales MODIFY COLUMN status ENUM('DRAFT','COMPLETED','PARTIALLY_RETURNED','FULLY_RETURNED','CANCELLED') NOT NULL DEFAULT 'COMPLETED'");
        }
    }
};
