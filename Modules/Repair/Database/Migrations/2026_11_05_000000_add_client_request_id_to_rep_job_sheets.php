<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotent job-sheet intake (RP3).
 *
 * The (company_id, client_request_id) unique index makes the database —
 * not application state — guarantee that a double-click, network retry or
 * replayed POST produces exactly one job sheet. NULL keys are never
 * deduplicated (MySQL treats NULLs as distinct), so rows created before
 * this column existed are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('rep_job_sheets') && ! Schema::hasColumn('rep_job_sheets', 'client_request_id')) {
            Schema::table('rep_job_sheets', function (Blueprint $table) {
                $table->string('client_request_id', 64)->nullable()->after('branch_id');
                $table->unique(['company_id', 'client_request_id']);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('rep_job_sheets') && Schema::hasColumn('rep_job_sheets', 'client_request_id')) {
            Schema::table('rep_job_sheets', function (Blueprint $table) {
                $table->dropUnique(['company_id', 'client_request_id']);
                $table->dropColumn('client_request_id');
            });
        }
    }
};
