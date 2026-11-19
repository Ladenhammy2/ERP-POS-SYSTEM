<?php

namespace Modules\Assistant\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class AssistantSeeder extends Seeder
{
    private const PERMISSIONS = [
        ['name' => 'Use AI Assistant', 'code' => 'assistant.view', 'description' => 'Ask the AI assistant questions about company data.'],
        ['name' => 'Manage AI Assistant', 'code' => 'assistant.manage', 'description' => 'Administer assistant settings.'],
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
        foreach (self::PERMISSIONS as $p) {
            $ids[] = Permission::updateOrCreate(
                ['code' => $p['code']],
                ['name' => $p['name'], 'description' => $p['description'], 'status' => 'active']
            )->id;
        }
        $adminRole = Role::where('code', 'admin')->first();
        if ($adminRole) {
            $adminRole->permissions()->syncWithoutDetaching($ids);
        }
    }

    /**
     * Nothing per-company to seed — kept for the core module-seeding
     * convention called when new companies are created.
     */
    public static function seedForCompany(int $companyId): void
    {
        static::seedPermissions();
    }
}
