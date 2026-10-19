<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $adminRole = Role::updateOrCreate(
            ['code' => 'admin'],
            [
                'name' => 'Admin',
                'description' => 'System administrator with full access.',
                'status' => 'active',
            ]
        );

        Role::updateOrCreate(
            ['code' => 'employee'],
            [
                'name' => 'Employee',
                'description' => 'Employee with self-service portal access.',
                'status' => 'active',
            ]
        );

        $adminUser = User::where('email', 'admin@pay.com')->first();

        if ($adminUser) {
            $adminUser->update(['role' => 'admin']);
        }
    }
}
