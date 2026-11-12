<?php

namespace Modules\Assets\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\ExpenseCategory;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Modules\Assets\Models\AssetSetting;

class AssetsSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees asset permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View Assets', 'code' => 'asset.view', 'description' => 'View assets, allocations and maintenance records.'],
        ['name' => 'Create Assets', 'code' => 'asset.create', 'description' => 'Register new assets.'],
        ['name' => 'Edit Assets', 'code' => 'asset.edit', 'description' => 'Edit asset details.'],
        ['name' => 'Delete Assets', 'code' => 'asset.delete', 'description' => 'Delete unallocated assets.'],
        ['name' => 'Allocate Assets', 'code' => 'asset.allocate', 'description' => 'Allocate assets to users and revoke allocations.'],
        ['name' => 'Manage Maintenance', 'code' => 'asset.maintenance', 'description' => 'Send assets to maintenance and complete maintenance work.'],
        ['name' => 'Manage Asset Settings', 'code' => 'asset.manage', 'description' => 'Manage asset categories, prefixes and notification settings.'],
    ];

    private const DEFAULT_SETTINGS = [
        'asset_prefix' => 'AST',
        'allocation_prefix' => 'ALLC',
        'revocation_prefix' => 'RVK',
        'maintenance_prefix' => 'MNT',
        'notify_sent_maintenance' => '1',
        'notify_assigned_maintenance' => '1',
        'notify_recipients' => '[]',
        'create_expense_on_completion' => '0',
        'expense_category_id' => '',
    ];

    public function run(): void
    {
        static::seedPermissions();

        foreach (Company::all() as $company) {
            static::seedForCompany($company->id);
        }
    }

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
     * Default settings + the "Repair & Maintenance" expense category used
     * by the optional maintenance-cost → expense coupling.
     */
    public static function seedForCompany(int $companyId): void
    {
        foreach (self::DEFAULT_SETTINGS as $key => $value) {
            AssetSetting::query()->firstOrCreate(
                ['company_id' => $companyId, 'key' => $key],
                ['value' => $value]
            );
        }

        ExpenseCategory::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId, 'name' => 'Repair & Maintenance'],
            ['code' => 'REPMAINT', 'status' => 'active']
        );
    }
}
