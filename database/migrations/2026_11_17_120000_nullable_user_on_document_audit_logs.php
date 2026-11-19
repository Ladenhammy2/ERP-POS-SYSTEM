<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automated actions (the documents:sweep expiry/reminder job) have no human
 * actor — user_id must allow NULL. ip_address stays nullable already.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('document_audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('document_audit_logs', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
        });
    }
};
