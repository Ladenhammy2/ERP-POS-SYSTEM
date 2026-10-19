<?php

namespace Modules\Labels\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Auth;
use Modules\Labels\Models\LabelSetting;

class LabelsSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees label permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View Labels', 'code' => 'label.view', 'description' => 'Open the label printing workbench and view barcode presets.'],
        ['name' => 'Manage Labels', 'code' => 'label.manage', 'description' => 'Create, edit, delete and set-default barcode label presets.'],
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
     * Default paper presets for a company — called by the core module-seeding
     * convention when new companies are created.
     */
    public static function seedForCompany(int $companyId): void
    {
        $defaults = [
            [
                'name' => 'A4 Sheet — 24 per page',
                'description' => 'A4 sheet, 4 columns × 6 rows of 1.5in × 1in stickers.',
                'is_continuous' => false,
                'width' => 1.5,
                'height' => 1.0,
                'paper_width' => 8.5,
                'paper_height' => 11.0,
                'top_margin' => 0.5,
                'left_margin' => 0.5,
                'row_distance' => 0.1,
                'col_distance' => 0.1,
                'stickers_in_one_row' => 4,
                'is_default' => true,
            ],
            [
                'name' => 'Continuous Roll — 2in × 1in',
                'description' => 'Thermal roll, one 2in × 1in sticker per label feed.',
                'is_continuous' => true,
                'width' => 2.0,
                'height' => 1.0,
                'paper_width' => null,
                'paper_height' => null,
                'top_margin' => 0,
                'left_margin' => 0,
                'row_distance' => 0,
                'col_distance' => 0,
                'stickers_in_one_row' => 1,
                'is_default' => false,
            ],
        ];

        foreach ($defaults as $preset) {
            LabelSetting::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'name' => $preset['name']],
                $preset + ['company_id' => $companyId, 'created_by' => Auth::id()]
            );
        }
    }
}
