<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class AdminPermissionSeeder extends Seeder
{
    public function run(): void
    {
        $adminRole = Role::where('code', 'admin')->first();

        if ($adminRole) {
            $permissionIds = Permission::pluck('id')->toArray();
            $adminRole->permissions()->sync($permissionIds);
        }
    }
}
