<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotent creates across the CRM module (C5).
 *
 * The (company_id, client_request_id) unique index makes the database —
 * not application state — guarantee that a double-click, network retry or
 * replayed POST produces exactly one contact / follow-up / proposal /
 * campaign. NULL keys are never deduplicated (MySQL treats NULLs as
 * distinct), so rows created before this column existed are unaffected.
 *
 * crm_contact_logins needs no key — the unique contact_id index already
 * makes a second login for the same contact a 422, not a duplicate.
 */
return new class extends Migration
{
    private const TABLES = [
        'crm_leads_and_customers',
        'crm_followups',
        'crm_proposals',
        'crm_campaigns',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'client_request_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->string('client_request_id', 64)->nullable();
                    $blueprint->unique(['company_id', 'client_request_id']);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'client_request_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropUnique(['company_id', 'client_request_id']);
                    $blueprint->dropColumn('client_request_id');
                });
            }
        }
    }
};
