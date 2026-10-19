<?php

namespace Modules\Crm\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Modules\Crm\Models\CrmFollowupCategory;
use Modules\Crm\Models\CrmLifeStage;
use Modules\Crm\Models\CrmSetting;
use Modules\Crm\Models\CrmSource;

class CrmSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees CRM permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View CRM', 'code' => 'crm.view', 'description' => 'Access the CRM module.'],
        ['name' => 'Manage CRM', 'code' => 'crm.manage', 'description' => 'Full CRM access including settings.'],
        ['name' => 'Manage Leads', 'code' => 'crm.leads.manage', 'description' => 'Create, edit, assign and convert leads and customers.'],
        ['name' => 'Manage Follow-ups', 'code' => 'crm.followups.manage', 'description' => 'Schedule and complete CRM follow-ups.'],
        ['name' => 'Manage Proposals', 'code' => 'crm.proposals.manage', 'description' => 'Manage proposal templates and send proposals.'],
        ['name' => 'Manage Campaigns', 'code' => 'crm.campaigns.manage', 'description' => 'Create and dispatch email and SMS campaigns.'],
        ['name' => 'Manage CRM Settings', 'code' => 'crm.settings.manage', 'description' => 'Configure sources, life stages, categories and gateways.'],
        ['name' => 'View CRM Reports', 'code' => 'crm.reports.view', 'description' => 'View CRM analytics and reports.'],
        ['name' => 'Manage Portal Access', 'code' => 'crm.portal.manage', 'description' => 'Create and reset client portal logins.'],
        ['name' => 'Export CRM Data', 'code' => 'crm.export', 'description' => 'Export CRM contacts, follow-ups and proposals (PII leaves the system).'],
        ['name' => 'Delete CRM Contacts', 'code' => 'crm.contacts.delete', 'description' => 'Permanently delete contacts — requires a reason; contacts with history cannot be deleted.'],
        ['name' => 'View All CRM Contacts', 'code' => 'crm.view_all', 'description' => 'See every contact — without it, crm.view is limited to contacts assigned to or created by the user.'],
    ];

    private const SOURCES = [
        ['name' => 'Referral', 'description' => 'Referred by an existing customer or partner'],
        ['name' => 'Google Ads', 'description' => 'Paid search campaigns'],
        ['name' => 'Facebook', 'description' => 'Facebook and Instagram leads'],
        ['name' => 'Tradeshow', 'description' => 'Exhibitions and trade events'],
        ['name' => 'Website', 'description' => 'Website enquiry forms'],
        ['name' => 'Walk-in', 'description' => 'Walk-in enquiries'],
        ['name' => 'Other', 'description' => 'Other sources'],
    ];

    private const LIFE_STAGES = [
        ['name' => 'New', 'display_order' => 1, 'is_default' => true],
        ['name' => 'Qualified', 'display_order' => 2, 'is_default' => false],
        ['name' => 'Proposal Sent', 'display_order' => 3, 'is_default' => false],
        ['name' => 'Negotiation', 'display_order' => 4, 'is_default' => false],
        ['name' => 'Won', 'display_order' => 5, 'is_default' => false],
        ['name' => 'Lost', 'display_order' => 6, 'is_default' => false],
    ];

    private const FOLLOWUP_CATEGORIES = [
        ['name' => 'Phone Call', 'color_code' => '#0ea5e9'],
        ['name' => 'Meeting', 'color_code' => '#8b5cf6'],
        ['name' => 'Email', 'color_code' => '#f59e0b'],
        ['name' => 'Demo', 'color_code' => '#10b981'],
    ];

    public function run(): void
    {
        static::seedPermissions();

        foreach (Company::all() as $company) {
            static::seedForCompany($company->id);
        }
    }

    /**
     * Upsert the module's permission codes and grant them to the admin role.
     */
    public static function seedPermissions(): void
    {
        $ids = [];
        foreach (self::PERMISSIONS as $permission) {
            $ids[] = Permission::updateOrCreate(
                ['code' => $permission['code']],
                ['name' => $permission['name'], 'description' => $permission['description'], 'status' => 'active']
            )->id;
        }

        $adminRole = Role::where('code', 'admin')->first();
        if ($adminRole) {
            $adminRole->permissions()->syncWithoutDetaching($ids);
        }
    }

    /**
     * Seed default CRM metadata for a company — idempotent.
     */
    public static function seedForCompany(int $companyId): void
    {
        foreach (self::SOURCES as $source) {
            CrmSource::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $companyId, 'name' => $source['name']],
                ['description' => $source['description']]
            );
        }

        foreach (self::LIFE_STAGES as $stage) {
            CrmLifeStage::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $companyId, 'name' => $stage['name']],
                ['display_order' => $stage['display_order'], 'is_default' => $stage['is_default']]
            );
        }

        foreach (self::FOLLOWUP_CATEGORIES as $category) {
            CrmFollowupCategory::withoutGlobalScopes()->updateOrCreate(
                ['company_id' => $companyId, 'name' => $category['name']],
                ['color_code' => $category['color_code']]
            );
        }

        $settings = CrmSetting::forCompany($companyId);

        // Backfill defaults once — don't clobber user-configured values.
        if (! $settings->default_lead_source_id) {
            $settings->default_lead_source_id = CrmSource::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('name', 'Other')->value('id');
        }
        if (! $settings->default_life_stage_id) {
            $settings->default_life_stage_id = CrmLifeStage::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('is_default', true)->value('id');
        }
        $settings->save();
    }
}
