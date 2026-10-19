<?php

namespace Modules\Superadmin\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaPackage;

class SuperadminSeeder extends Seeder
{
    /**
     * Tenant-facing permission — view/manage own subscription. Console
     * routes need no code: the `superadmin` middleware gates on the flag.
     */
    private const PERMISSIONS = [
        ['name' => 'View Subscription', 'code' => 'subscription.view', 'description' => 'View and manage the company subscription and billing.'],
    ];

    public function run(): void
    {
        static::seedPermissions();
        static::seedPackages();
        static::seedAccounts();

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

    /** Default plans — idempotent so reseeding never duplicates. */
    public static function seedPackages(): void
    {
        $packages = [
            [
                'name' => 'Starter', 'price' => 0, 'interval' => 'month',
                'trial_days' => 14, 'grace_days' => 3, 'sort_order' => 1,
                'branch_limit' => 1, 'user_limit' => 5, 'product_limit' => 500,
                'invoice_limit' => 200, 'enabled_modules' => null,
                'description' => 'Free plan for small businesses getting started.',
            ],
            [
                'name' => 'Standard', 'price' => 29, 'interval' => 'month',
                'trial_days' => 14, 'grace_days' => 5, 'sort_order' => 2,
                'branch_limit' => 3, 'user_limit' => 25, 'product_limit' => 5000,
                'invoice_limit' => null, 'enabled_modules' => null,
                'description' => 'For growing businesses — more branches and unlimited invoicing.',
            ],
            [
                'name' => 'Premium', 'price' => 79, 'interval' => 'month',
                'trial_days' => 30, 'grace_days' => 7, 'sort_order' => 3,
                'branch_limit' => null, 'user_limit' => null, 'product_limit' => null,
                'invoice_limit' => null, 'enabled_modules' => null,
                'description' => 'Unlimited everything with priority support.',
            ],
        ];

        foreach ($packages as $data) {
            SaPackage::updateOrCreate(['name' => $data['name']], array_merge($data, ['is_active' => true]));
        }
    }

    /**
     * The platform owner is a dedicated account created by the module —
     * never a promoted tenant user. admin@pay.com stays the tenant admin
     * of the seeded company (SEHACORE LIMITED).
     */
    public static function seedAccounts(): void
    {
        // firstOrNew — reseeding must never reset a rotated password back
        // to a seeded value.
        $superadmin = User::firstOrNew(['email' => 'superadmin@pay.com']);

        if (! $superadmin->exists) {
            $superadmin->fill([
                'name' => 'Superadmin',
                'password' => \Illuminate\Support\Facades\Hash::make('password'),
                'role' => 'admin',
            ]);
            $superadmin->forceFill(['is_superadmin' => true])->save();
        } else {
            // is_superadmin is not mass-assignable — set it explicitly.
            $superadmin->forceFill(['is_superadmin' => true])->save();
        }

        $admin = User::where('email', 'admin@pay.com')->first();
        if (! $admin) {
            return;
        }

        $admin->forceFill(['is_superadmin' => false])->save();

        $company = Company::where('name', 'SEHACORE LIMITED')->first()
            ?? Company::orderBy('id')->first();

        if ($company && ! $admin->companies()->where('companies.id', $company->id)->exists()) {
            $admin->companies()->attach($company->id);
        }
    }

    /**
     * Per-company backfill — records the tenant owner (first attached
     * user) so suspension mail and impersonation have a target. Runs for
     * companies created before or while the module was absent.
     */
    public static function seedForCompany(int $companyId): void
    {
        if (SaCompanyMeta::where('company_id', $companyId)->exists()) {
            return;
        }

        $ownerId = Company::find($companyId)?->users()->orderBy('users.id')->value('users.id');

        SaCompanyMeta::firstOrCreate(
            ['company_id' => $companyId],
            ['owner_user_id' => $ownerId]
        );
    }
}
