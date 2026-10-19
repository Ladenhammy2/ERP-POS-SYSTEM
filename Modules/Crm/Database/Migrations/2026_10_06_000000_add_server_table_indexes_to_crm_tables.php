<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('crm_leads_and_customers')) {
            Schema::table('crm_leads_and_customers', function (Blueprint $table) {
                $table->index(['company_id', 'type', 'created_at'], 'crm_contacts_company_type_created_at_idx');
                $table->index(['company_id', 'branch_id', 'type'], 'crm_contacts_company_branch_type_idx');
                $table->index(['company_id', 'source_id'], 'crm_contacts_company_source_idx');
                $table->index(['company_id', 'life_stage_id'], 'crm_contacts_company_life_stage_idx');
                $table->index(['company_id', 'assigned_to'], 'crm_contacts_company_assigned_to_idx');
                $table->index(['company_id', 'contact_status'], 'crm_contacts_company_status_idx');
            });
        }

        if (Schema::hasTable('crm_campaigns')) {
            Schema::table('crm_campaigns', function (Blueprint $table) {
                $table->index(['company_id', 'campaign_type'], 'crm_campaigns_company_type_idx');
                $table->index(['company_id', 'status', 'scheduled_at'], 'crm_campaigns_company_status_scheduled_at_idx');
                $table->index(['company_id', 'created_at'], 'crm_campaigns_company_created_at_idx');
            });
        }

        if (Schema::hasTable('crm_followups')) {
            Schema::table('crm_followups', function (Blueprint $table) {
                $table->index(['company_id', 'status', 'start_datetime'], 'crm_followups_company_status_start_dt_idx');
                $table->index(['company_id', 'branch_id', 'start_datetime'], 'crm_followups_company_branch_start_dt_idx');
                $table->index(['company_id', 'category_id', 'start_datetime'], 'crm_followups_company_category_start_dt_idx');
                $table->index(['company_id', 'assigned_to', 'start_datetime'], 'crm_followups_company_assigned_start_dt_idx');
            });
        }

        if (Schema::hasTable('crm_proposals')) {
            Schema::table('crm_proposals', function (Blueprint $table) {
                $table->index(['company_id', 'branch_id', 'status'], 'crm_proposals_company_branch_status_idx');
                $table->index(['company_id', 'contact_id', 'created_at'], 'crm_proposals_company_contact_created_at_idx');
                $table->index(['company_id', 'created_at'], 'crm_proposals_company_created_at_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('crm_proposals')) {
            Schema::table('crm_proposals', function (Blueprint $table) {
                $table->dropIndex('crm_proposals_company_branch_status_idx');
                $table->dropIndex('crm_proposals_company_contact_created_at_idx');
                $table->dropIndex('crm_proposals_company_created_at_idx');
            });
        }

        if (Schema::hasTable('crm_followups')) {
            Schema::table('crm_followups', function (Blueprint $table) {
                $table->dropIndex('crm_followups_company_status_start_dt_idx');
                $table->dropIndex('crm_followups_company_branch_start_dt_idx');
                $table->dropIndex('crm_followups_company_category_start_dt_idx');
                $table->dropIndex('crm_followups_company_assigned_start_dt_idx');
            });
        }

        if (Schema::hasTable('crm_campaigns')) {
            Schema::table('crm_campaigns', function (Blueprint $table) {
                $table->dropIndex('crm_campaigns_company_type_idx');
                $table->dropIndex('crm_campaigns_company_status_scheduled_at_idx');
                $table->dropIndex('crm_campaigns_company_created_at_idx');
            });
        }

        if (Schema::hasTable('crm_leads_and_customers')) {
            Schema::table('crm_leads_and_customers', function (Blueprint $table) {
                $table->dropIndex('crm_contacts_company_type_created_at_idx');
                $table->dropIndex('crm_contacts_company_branch_type_idx');
                $table->dropIndex('crm_contacts_company_source_idx');
                $table->dropIndex('crm_contacts_company_life_stage_idx');
                $table->dropIndex('crm_contacts_company_assigned_to_idx');
                $table->dropIndex('crm_contacts_company_status_idx');
            });
        }
    }
};
