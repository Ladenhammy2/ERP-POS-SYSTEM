<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee-create idempotency — same convention as the POS document tables:
 * the form mints one client_request_id per attempt; the unique
 * (company_id, client_request_id) index collapses double-clicks, network
 * retries and replayed POSTs onto the row the first request created.
 * NULL is allowed so legacy rows need no backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('employees') || Schema::hasColumn('employees', 'client_request_id')) {
            return;
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->string('client_request_id', 64)->nullable()->after('company_id');
            $table->unique(['company_id', 'client_request_id'], 'employees_client_request_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('employees') || ! Schema::hasColumn('employees', 'client_request_id')) {
            return;
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique('employees_client_request_unique');
            $table->dropColumn('client_request_id');
        });
    }
};
