<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call([
            AdminUserSeeder::class,
            RoleSeeder::class,
            PermissionSeeder::class,
            CurrencySeeder::class,
            CompanyUserSeeder::class,
            WalkInCustomerSeeder::class,
        ]);

        // Enabled modules seed their own data (permissions, defaults).
        // Convention: Modules\<Name>\Database\Seeders\<Name>Seeder — the
        // class_exists guard keeps core seeding working when a module
        // folder is removed.
        foreach (\App\Support\Modules::enabled() as $module) {
            $seeder = "Modules\\{$module['name']}\\Database\\Seeders\\{$module['name']}Seeder";
            if (class_exists($seeder)) {
                $this->call($seeder);
            }
        }

        // Grant the admin role every permission — including any seeded by
        // modules above — so installs never lose admin access.
        $this->call(AdminPermissionSeeder::class);
    }
}
