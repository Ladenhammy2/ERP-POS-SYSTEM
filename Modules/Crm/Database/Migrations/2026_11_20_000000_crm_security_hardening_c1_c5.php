<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C1–C5 CRM security hardening:
 *  - C5  marketing consent (marketing_opt_in) + opt-out (unsubscribed_at)
 *        + per-contact unsubscribe_token for public unsubscribe links.
 *        Existing contacts are backfilled as opted-in (legitimate-interest
 *        grandfathering); NEW contacts default to opted-out.
 *  - C3  portal brute-force/lockout + password-change session stamp.
 *  - C2  contact history must never cascade away — follow-ups, proposals
 *        and campaign logs now restrictOnDelete instead of cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crm_leads_and_customers', function (Blueprint $table) {
            $table->boolean('marketing_opt_in')->default(false)->after('contact_status');
            $table->dateTime('unsubscribed_at')->nullable()->after('marketing_opt_in');
            $table->string('unsubscribe_token', 64)->nullable()->after('unsubscribed_at');
            $table->unique('unsubscribe_token');
        });

        // Grandfather existing contacts into the audience (legitimate
        // interest for current relationships); new contacts start opted-out.
        DB::table('crm_leads_and_customers')->update(['marketing_opt_in' => true]);

        Schema::table('crm_contact_logins', function (Blueprint $table) {
            $table->unsignedSmallInteger('failed_attempts')->default(0)->after('is_active');
            $table->dateTime('locked_until')->nullable()->after('failed_attempts');
            $table->dateTime('password_changed_at')->nullable()->after('locked_until');
        });

        // A contact carrying any history can no longer be hard-deleted
        // through an unnoticed cascade — the controller refuses first.
        foreach (['crm_followups', 'crm_proposals', 'crm_campaign_logs'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropForeign(['contact_id']);
            });
            Schema::table($table, function (Blueprint $t) {
                $t->foreign('contact_id')
                    ->references('id')->on('crm_leads_and_customers')
                    ->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['crm_followups', 'crm_proposals', 'crm_campaign_logs'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropForeign(['contact_id']);
            });
            Schema::table($table, function (Blueprint $t) {
                $t->foreign('contact_id')
                    ->references('id')->on('crm_leads_and_customers')
                    ->cascadeOnDelete();
            });
        }

        Schema::table('crm_contact_logins', function (Blueprint $table) {
            $table->dropColumn(['failed_attempts', 'locked_until', 'password_changed_at']);
        });

        Schema::table('crm_leads_and_customers', function (Blueprint $table) {
            $table->dropUnique(['unsubscribe_token']);
            $table->dropColumn(['marketing_opt_in', 'unsubscribed_at', 'unsubscribe_token']);
        });
    }
};
