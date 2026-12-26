<?php

namespace Modules\Superadmin\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaSubscription;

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
        static::seedDefaultSubscription();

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
                'name' => 'Starter', 'price' => 15, 'interval' => 'month',
                'trial_days' => 14, 'grace_days' => 3, 'sort_order' => 1,
                'branch_limit' => 1, 'user_limit' => 5, 'product_limit' => 1000,
                'invoice_limit' => 500, 'storage_limit_mb' => 512, 'enabled_modules' => null,
                'description' => 'Entry plan for small businesses getting started.',
            ],
            [
                'name' => 'Standard', 'price' => 30, 'interval' => 'month',
                'trial_days' => 14, 'grace_days' => 5, 'sort_order' => 2,
                'branch_limit' => 3, 'user_limit' => 20, 'product_limit' => 5000,
                'invoice_limit' => null, 'storage_limit_mb' => 2048, 'enabled_modules' => null,
                'description' => 'For growing businesses — more branches and unlimited invoicing.',
            ],
            [
                'name' => 'Premium', 'price' => 45, 'interval' => 'month',
                'trial_days' => 30, 'grace_days' => 7, 'sort_order' => 3,
                'branch_limit' => null, 'user_limit' => null, 'product_limit' => null,
                'invoice_limit' => null, 'storage_limit_mb' => 10240, 'enabled_modules' => null,
                'description' => 'Unlimited everything with priority support.',
            ],
        ];

        $canonical = [];
        foreach ($packages as $data) {
            $canonical[] = $data['name'];
            SaPackage::updateOrCreate(['name' => $data['name']], array_merge(['is_active' => true], $data));
        }

        // Only the three plans exist — drop anything else, but never
        // orphan a live subscription: in-use packages are left alone.
        SaPackage::whereNotIn('name', $canonical)
            ->whereDoesntHave('subscriptions')
            ->delete();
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
            // SA-01 — the platform owner seeds with a known credential:
            // the operator supplies SUPERADMIN_SEED_PASSWORD or the fixed
            // default 12345678 is used. force_password_change requires
            // rotation on first login either way — the fixed default is
            // only safe because nobody can keep it past first sign-in.
            $seedPassword = env('SUPERADMIN_SEED_PASSWORD');
            $generated = $seedPassword === null || $seedPassword === '';
            $seedPassword = $generated ? '12345678' : $seedPassword;

            $superadmin->fill([
                'name' => 'Superadmin',
                'password' => $seedPassword,
                'role' => 'admin',
            ]);
            $superadmin->forceFill([
                'is_superadmin' => true,
                'email_verified_at' => now(),
                'force_password_change' => true,
            ])->save();

            if ($generated && app()->runningInConsole()) {
                fwrite(STDERR, "\n  [SECURITY] Seeded superadmin@pay.com — password rotation\n"
                    ."             is required at first login. Set SUPERADMIN_SEED_PASSWORD\n"
                    ."             in .env before seeding to supply your own credential.\n\n");
            }
        } else {
            // is_superadmin is not mass-assignable — set it explicitly.
            // The seeded owner is pre-verified — installs can't hit a login
            // block on an account with no mailbox to verify.
            $superadmin->forceFill([
                'is_superadmin' => true,
                'email_verified_at' => $superadmin->email_verified_at ?? now(),
            ])->save();

            // Installs that shipped with a known default ('password',
            // '12345678') and never rotated get flagged at reseed — the
            // login gate then forces rotation instead of continuing on a
            // known credential.
            if (! $superadmin->force_password_change
                && (\Illuminate\Support\Facades\Hash::check('password', $superadmin->password)
                    || \Illuminate\Support\Facades\Hash::check('12345678', $superadmin->password))) {
                $superadmin->forceFill(['force_password_change' => true])->save();
                if (app()->runningInConsole()) {
                    fwrite(STDERR, "  [SECURITY] superadmin@pay.com still uses a default password —"
                        ." password rotation will be required at next login.\n");
                }
            }
        }

        $admin = User::where('email', 'admin@pay.com')->first();
        if (! $admin) {
            return;
        }

        $admin->forceFill(['is_superadmin' => false])->save();

        // The seeded tenant resolves durably (rename-safe fallbacks) and
        // BOTH seeded accounts attach to it — the superadmin's pivot is
        // what pins its login landing company via accessibleCompanies'
        // attached-first ordering.
        $company = Company::where('name', 'SEHACORE LIMITED')
            ->orWhere('legal_name', 'SEHACORE LIMITED')
            ->orWhere('email', 'sehacoresupport@gmail.com')
            ->first()
            ?? Company::orderBy('id')->first();

        foreach ([$admin, $superadmin] as $account) {
            if ($company && $account && ! $account->companies()->where('companies.id', $company->id)->exists()) {
                $account->companies()->attach($company->id);
            }
        }
    }

    /**
     * The seeded tenant ships already on the free Starter plan — an
     * ACTIVE subscription with no end date (permanent, same shape as
     * BusinessController::assignPackage's NULL ends_at) so the demo
     * company exercises the same package-gated path a real free tenant
     * would. Only seeds when the company has NO subscription at all —
     * reseeding never clobbers a manually assigned or upgraded plan.
     */
    public static function seedDefaultSubscription(): void
    {
        $company = Company::where('name', 'SEHACORE LIMITED')
            ->orWhere('legal_name', 'SEHACORE LIMITED')
            ->orWhere('email', 'sehacoresupport@gmail.com')
            ->first()
            ?? Company::orderBy('id')->first();

        $starter = SaPackage::where('name', 'Starter')->first();

        if (! $company || ! $starter) {
            return;
        }

        if (SaSubscription::where('company_id', $company->id)->exists()) {
            return;
        }

        SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $starter->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => null,
            'price_paid' => 0,
        ]);

        // The enabled-modules cache keys on the company's package — the
        // new subscription's module set must bite immediately.
        Cache::forget('modules:enabled:' . $company->id);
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
