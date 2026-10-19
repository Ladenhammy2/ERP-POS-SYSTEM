<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            // The real platform user behind an impersonated session —
            // user_id keeps the session's effective identity so the row
            // records WHO the action was attributed to and WHO initiated it.
            $table->unsignedBigInteger('impersonated_by')->nullable()->after('user_id');
            $table->foreign('impersonated_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropForeign(['impersonated_by']);
            $table->dropColumn('impersonated_by');
        });
    }
};
