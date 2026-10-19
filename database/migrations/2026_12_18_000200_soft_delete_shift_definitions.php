<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Hard deletes cascade through assignments and every historical
        // shift_instance — soft delete keeps the schedule trail intact.
        Schema::table('shift_definitions', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('shift_definitions', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
