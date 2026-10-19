<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Department-create idempotency — same convention as employees and the POS
 * document tables: the form mints one client_request_id per attempt; the
 * unique (company_id, client_request_id) index collapses double-clicks,
 * network retries and replayed POSTs onto the row the first request
 * created. NULL is allowed so legacy rows need no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('departments') || Schema::hasColumn('departments', 'client_request_id')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->string('client_request_id', 64)->nullable()->after('company_id');
            $table->unique(['company_id', 'client_request_id'], 'departments_client_request_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('departments') || ! Schema::hasColumn('departments', 'client_request_id')) {
            return;
        }

        Schema::table('departments', function (Blueprint $table) {
            $table->dropUnique('departments_client_request_unique');
            $table->dropColumn('client_request_id');
        });
    }
};
