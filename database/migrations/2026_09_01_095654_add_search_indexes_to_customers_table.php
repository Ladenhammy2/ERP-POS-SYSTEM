<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Add B-tree indexes for LIKE queries (helps with prefix searches)
        Schema::table('customers', function (Blueprint $table) {
            $table->index('name');
            $table->index('code');
            $table->index('phone');
        });

        // Add a FULLTEXT index for MySQL/MariaDB full-text search
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE customers ADD FULLTEXT INDEX customers_fulltext_search (name, code, phone, email)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE customers DROP INDEX customers_fulltext_search');
        }

        Schema::table('customers', function (Blueprint $table) {
            $table->dropIndex(['phone']);
            $table->dropIndex(['code']);
            $table->dropIndex(['name']);
        });
    }
};
