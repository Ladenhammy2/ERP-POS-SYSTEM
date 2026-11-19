<?php

namespace Modules\LoyaltyPromotions\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;

class LoyaltyPromotionsSeeder extends Seeder
{
    private const PERMISSIONS = [
        ['name' => 'View Loyalty & Promotions', 'code' => 'loyalty.view', 'description' => 'Access promotions, loyalty programs and customer points.'],
        ['name' => 'Manage Loyalty & Promotions', 'code' => 'loyalty.manage', 'description' => 'Create and edit promotions, promo codes, tiers and program settings.'],
        ['name' => 'Adjust Customer Points', 'code' => 'loyalty.adjust', 'description' => 'Manually add or deduct customer loyalty points with audit logging.'],
        ['name' => 'Export Loyalty Data', 'code' => 'loyalty.export', 'description' => 'Export promo codes, customer accounts and liability reports.'],
    ];

    private const DEFAULT_TIERS = [
        ['name' => 'Bronze', 'threshold' => 0, 'earn_multiplier' => 1.00, 'color' => '#cd7f32', 'priority' => 1],
        ['name' => 'Silver', 'threshold' => 500, 'earn_multiplier' => 1.15, 'color' => '#94a3b8', 'priority' => 2],
        ['name' => 'Gold', 'threshold' => 2000, 'earn_multiplier' => 1.25, 'color' => '#f59e0b', 'priority' => 3],
        ['name' => 'Platinum', 'threshold' => 5000, 'earn_multiplier' => 1.50, 'color' => '#8b5cf6', 'priority' => 4],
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
        foreach (self::PERMISSIONS as $p) {
            $ids[] = Permission::updateOrCreate(
                ['code' => $p['code']],
                ['name' => $p['name'], 'description' => $p['description'], 'status' => 'active']
            )->id;
        }

        $adminRoles = Role::where('code', 'admin')->get();
        foreach ($adminRoles as $role) {
            $role->permissions()->syncWithoutDetaching($ids);
        }

        // Cashiers / staff with sales.create get loyalty.view so POS works
        $cashierRoles = Role::whereIn('code', ['cashier', 'staff'])->get();
        $viewPerm = Permission::where('code', 'loyalty.view')->first();
        if ($viewPerm) {
            foreach ($cashierRoles as $role) {
                $role->permissions()->syncWithoutDetaching([$viewPerm->id]);
            }
        }
    }

    public static function seedForCompany(int $companyId): void
    {
        LpLoyaltyProgram::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId],
            [
                'is_active' => true,
                'program_name' => 'Loyalty Rewards',
                'earn_rate' => 1.0000,
                'point_value' => 0.0100,
                'min_points_to_redeem' => 100,
                'max_points_per_order' => null,
                'max_discount_percentage' => 100.00,
                'expiry_months' => 12,
                'rounding_rule' => 'ROUND',
            ]
        );

        foreach (self::DEFAULT_TIERS as $tier) {
            LpLoyaltyTier::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'name' => $tier['name']],
                [
                    'threshold' => $tier['threshold'],
                    'earn_multiplier' => $tier['earn_multiplier'],
                    'color' => $tier['color'],
                    'priority' => $tier['priority'],
                ]
            );
        }
    }
}
