<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-company POS terminal idle timeout — after this many minutes of
        // zero interaction the terminal soft-locks and requires the signed-in
        // cashier's password to resume.
        Schema::table('companies', function (Blueprint $table) {
            $table->unsignedSmallInteger('pos_idle_lock_minutes')->default(5)->after('default_pagination');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn('pos_idle_lock_minutes');
        });
    }
};
