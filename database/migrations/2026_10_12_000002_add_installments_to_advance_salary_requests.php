<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('advance_salary_requests', function (Blueprint $table) {
            $table->unsignedSmallInteger('installments')->default(1)->after('requested_month');
        });
    }

    public function down(): void
    {
        Schema::table('advance_salary_requests', function (Blueprint $table) {
            $table->dropColumn('installments');
        });
    }
};
