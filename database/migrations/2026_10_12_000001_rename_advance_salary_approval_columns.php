<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_salary_requests', function (Blueprint $table) {
            $table->renameColumn('approved_by', 'processed_by');
            $table->renameColumn('approved_at', 'processed_at');
        });
    }

    public function down(): void
    {
        Schema::table('advance_salary_requests', function (Blueprint $table) {
            $table->renameColumn('processed_by', 'approved_by');
            $table->renameColumn('processed_at', 'approved_at');
        });
    }
};
