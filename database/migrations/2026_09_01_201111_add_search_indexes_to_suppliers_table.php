<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->index('name');
            $table->index('code');
            $table->index('phone');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE suppliers ADD FULLTEXT INDEX suppliers_fulltext_search (name, code, phone, email, contact_person)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement('ALTER TABLE suppliers DROP INDEX suppliers_fulltext_search');
        }

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropIndex(['phone']);
            $table->dropIndex(['code']);
            $table->dropIndex(['name']);
        });
    }
};
