<?php

namespace Modules\SystemMonitor\Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class SystemMonitorSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only
     * install never sees monitor permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View System Monitor', 'code' => 'system_monitor.view', 'description' => 'Access the System Monitor page — online users, terminals, activity, server resources, alerts and security.'],
        ['name' => 'Manage System Monitor', 'code' => 'system_monitor.manage', 'description' => 'Force-logout sessions and acknowledge/resolve alerts — kept separate so view-only roles cannot revoke access.'],
    ];

    public function run(): void
    {
        static::seedPermissions();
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
}
