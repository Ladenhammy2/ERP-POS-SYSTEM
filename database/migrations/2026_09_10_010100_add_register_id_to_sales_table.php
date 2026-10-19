<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('register_id')->nullable()->after('branch_id')
                ->constrained('pos_registers')->nullOnDelete();
            $table->index('register_id');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['register_id']);
            $table->dropForeign(['register_id']);
            $table->dropColumn('register_id');
        });
    }
};
