<?php

namespace Modules\Backup\Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class BackupSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees backup permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View Backups', 'code' => 'backup.view', 'description' => 'List backups and view schedule settings (no downloads).'],
        ['name' => 'Download Backups', 'code' => 'backup.download', 'description' => 'Download full database dumps — contains ALL companies\' data. Grant with extreme care.'],
        ['name' => 'Manage Backups', 'code' => 'backup.manage', 'description' => 'Run, delete and configure database backups (includes download).'],
    ];

    public function run(): void
    {
        static::seedPermissions();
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
}
