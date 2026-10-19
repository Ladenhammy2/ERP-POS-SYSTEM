<?php

namespace Modules\Repair\Database\Seeders;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Modules\Repair\Models\RepChecklist;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Models\RepStatus;

class RepairSeeder extends Seeder
{
    /**
     * Module permission codes — seeded by the module so a core-only install
     * never sees repair permissions in the role editor.
     */
    private const PERMISSIONS = [
        ['name' => 'View Repair Job Sheets', 'code' => 'repair.job_sheets.view', 'description' => 'View repair job sheets and their history.'],
        ['name' => 'Manage Repair Job Sheets', 'code' => 'repair.job_sheets.manage', 'description' => 'Create/edit job sheets and update statuses (incl. closing).'],
        ['name' => 'Reveal Device Credentials', 'code' => 'repair.reveal_credentials', 'description' => 'View a stored device PIN/password (assigned technician only; reason required; every reveal is audited).'],
        ['name' => 'Archive Repair Job Sheets', 'code' => 'repair.archive_jobs', 'description' => 'Archive open, never-invoiced job sheets (reason required; audited).'],
        ['name' => 'Refund Repair Deposits', 'code' => 'repair.refund_deposits', 'description' => 'Refund held repair deposits (reason required; cannot refund a deposit you received; cash goes out through the drawer).'],
        ['name' => 'Export Repair Records', 'code' => 'repair.export', 'description' => 'Export job sheets/invoices (IMEI masked unless Repair Manager; every export is audited).'],
        ['name' => 'Update Repair Job Status', 'code' => 'repair.job_sheets.status', 'description' => 'Move jobs through in-progress statuses (technicians). Cannot close, cancel or release jobs.'],
        ['name' => 'Release Unpaid Repairs', 'code' => 'repair.release_unpaid', 'description' => 'Hand a device back (release status) before its invoice is fully paid. A note is required.'],
        ['name' => 'Repair Manager', 'code' => 'repair.manage', 'description' => 'Full repair access, incl. reopening closed jobs and voiding own invoices.'],
        ['name' => 'View Repair Invoices', 'code' => 'repair.invoices.view', 'description' => 'View invoices generated from repair jobs.'],
        ['name' => 'Manage Repair Invoices', 'code' => 'repair.invoices.manage', 'description' => 'Convert job sheets to invoices and collect payments.'],
        ['name' => 'Void Repair Invoices', 'code' => 'repair.void_invoices', 'description' => 'Void repair invoices (reason required; cannot void own invoices; payments must be reversed first).'],
        ['name' => 'Manage Repair Brands', 'code' => 'repair.brands.manage', 'description' => 'Manage device brands and models.'],
        ['name' => 'Manage Repair Settings', 'code' => 'repair.settings.manage', 'description' => 'Configure statuses, checklists, notifications, numbering and print settings.'],
    ];

    /**
     * Default repair workflow — colors drive the status chips in the UI.
     */
    private const STATUSES = [
        ['name' => 'Pending',            'color' => '#6b7280', 'sort_order' => 10, 'is_default' => true,  'is_terminal' => false, 'releases_device' => false, 'notify_customer' => false],
        ['name' => 'Diagnosing',         'color' => '#8b5cf6', 'sort_order' => 20, 'is_default' => false, 'is_terminal' => false, 'releases_device' => false, 'notify_customer' => false],
        ['name' => 'In Progress',        'color' => '#3b82f6', 'sort_order' => 30, 'is_default' => false, 'is_terminal' => false, 'releases_device' => false, 'notify_customer' => false],
        ['name' => 'Waiting for Parts',  'color' => '#f59e0b', 'sort_order' => 40, 'is_default' => false, 'is_terminal' => false, 'releases_device' => false, 'notify_customer' => true],
        ['name' => 'Ready for Pickup',   'color' => '#10b981', 'sort_order' => 50, 'is_default' => false, 'is_terminal' => false, 'releases_device' => false, 'notify_customer' => true],
        ['name' => 'Delivered',          'color' => '#059669', 'sort_order' => 60, 'is_default' => false, 'is_terminal' => true,  'releases_device' => true,  'notify_customer' => true],
        ['name' => 'Completed',          'color' => '#0d9488', 'sort_order' => 70, 'is_default' => false, 'is_terminal' => true,  'releases_device' => false, 'notify_customer' => false],
        ['name' => 'Cancelled',          'color' => '#ef4444', 'sort_order' => 80, 'is_default' => false, 'is_terminal' => true,  'releases_device' => false, 'notify_customer' => false],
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
     * Idempotently seed statuses, settings, service products and a default
     * checklist for one company. Callable when a new company is created.
     */
    public static function seedForCompany(int $companyId): void
    {
        foreach (self::STATUSES as $status) {
            RepStatus::withoutGlobalScopes()->firstOrCreate(
                ['company_id' => $companyId, 'name' => $status['name']],
                $status
            );
        }

        $settings = RepSetting::forCompany($companyId);

        // Service products for labor/diagnostic billing lines — created once
        // per company and recorded on settings so Billing config works
        // out of the box. type=service + track_stock=false means the sale
        // engine never touches stock for them.
        $laborId = $settings->labor_product_id ?: static::serviceProduct($companyId, 'Repair Labor', 'REP-LABOR');
        $diagId = $settings->diagnostic_product_id ?: static::serviceProduct($companyId, 'Diagnostic Fee', 'REP-DIAG');
        if (! $settings->labor_product_id || ! $settings->diagnostic_product_id) {
            $settings->update([
                'labor_product_id' => $laborId,
                'diagnostic_product_id' => $diagId,
            ]);
        }

        RepChecklist::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId, 'name' => 'Standard Device Inspection'],
            [
                'brand_id' => null,
                'items' => [
                    ['label' => 'Powers on'],
                    ['label' => 'Screen intact'],
                    ['label' => 'Charging port works'],
                    ['label' => 'Buttons functional'],
                    ['label' => 'No liquid damage'],
                ],
                'is_active' => true,
            ]
        );
    }

    private static function serviceProduct(int $companyId, string $name, string $sku): int
    {
        $product = Product::withoutGlobalScopes()->firstOrCreate(
            ['company_id' => $companyId, 'sku' => $sku],
            [
                'name' => $name,
                'type' => 'service',
                'track_stock' => false,
                'selling_price' => 0,
                'cost_price' => 0,
                'tax_class' => 'standard',
                'is_active' => true,
                'sellable_pos' => true,
            ]
        );

        return $product->id;
    }
}
