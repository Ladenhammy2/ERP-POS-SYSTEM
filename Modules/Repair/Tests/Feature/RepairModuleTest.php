<?php

namespace Modules\Repair\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Repair\Database\Seeders\RepairSeeder;
use Modules\Repair\Models\RepBrand;
use Modules\Repair\Models\RepDeposit;
use Modules\Repair\Models\RepDepositApplication;
use Modules\Repair\Models\RepDeviceModel;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepJobStatusLog;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Models\RepStatus;
use Modules\Repair\Services\RepairInvoiceService;
use Tests\TestCase;

class RepairModuleTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Co'): Company
    {
        $company = Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
        RepairSeeder::seedForCompany($company->id);

        return $company;
    }

    private function makeAdmin(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function makeStaff(Company $company, array $codes): User
    {
        // roles.code is looked up from users.role — unique per fixture.
        $code = 'tech_'.substr(uniqid(), -6);
        $role = Role::create(['name' => 'Tech '.$code, 'code' => $code, 'status' => 'active']);
        foreach ($codes as $perm) {
            $role->permissions()->attach(Permission::firstOrCreate(['code' => $perm], ['name' => $perm, 'status' => 'active']));
        }
        $user = User::factory()->create(['role' => $code]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return $user;
    }

    private function makeCustomer(Company $company): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => 'Jane Fixer',
            'code' => 'CUST-'.uniqid(),
            'phone' => '5551234',
            'email' => 'jane@example.com',
            'type' => 'individual',
            'is_active' => true,
        ]);
    }

    private function trackedProduct(Company $company, float $stock = 5): Product
    {
        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Screen Assembly',
            'sku' => 'SCR-'.uniqid(),
            'type' => 'physical',
            'cost_price' => 20,
            'selling_price' => 50,
            'track_stock' => true,
            'is_active' => true,
        ]);
        MasterProductStock::create([
            'company_id' => $company->id, 'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => $stock, 'reserved_quantity' => 0, 'available_quantity' => $stock,
        ]);

        return $product;
    }

    private function makeJobSheet(Company $company, ?Customer $customer = null, array $overrides = []): RepJobSheet
    {
        return RepJobSheet::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company->id,
            'job_sheet_no' => 'REP-2026-'.str_pad((string) random_int(1, 99999), 4, '0', STR_PAD_LEFT).uniqid(),
            'customer_id' => ($customer ?? $this->makeCustomer($company))->id,
            'serial_imei' => 'SN-1',
            'status_id' => RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('is_default', true)->value('id'),
        ], $overrides));
    }

    // ─── Module shell ────────────────────────────────────────────────

    public function test_seeder_creates_statuses_settings_and_permissions(): void
    {
        RepairSeeder::seedPermissions();
        $company = $this->makeCompany();

        $this->assertSame(8, RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertNotNull(RepSetting::withoutGlobalScopes()->where('company_id', $company->id)->first());

        foreach (['repair.job_sheets.view', 'repair.job_sheets.manage', 'repair.invoices.manage', 'repair.brands.manage', 'repair.settings.manage'] as $code) {
            $this->assertDatabaseHas('permissions', ['code' => $code]);
        }

        // Service products seeded + wired into billing settings.
        $settings = RepSetting::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $this->assertNotNull($settings->labor_product_id);
        $labor = Product::withoutGlobalScopes()->find($settings->labor_product_id);
        $this->assertSame('service', $labor->type);
        $this->assertFalse((bool) $labor->track_stock);
    }

    public function test_routes_require_module_permission(): void
    {
        $company = $this->makeCompany();
        $staff = $this->makeStaff($company, []); // no repair codes

        $this->actingAs($staff)->getJson('repair/api/job-sheets')->assertForbidden();
        $this->actingAs($staff)->postJson('repair/api/job-sheets', [])->assertForbidden();

        $viewer = $this->makeStaff($company, ['repair.job_sheets.view']);
        $this->actingAs($viewer)->getJson('repair/api/job-sheets')->assertOk();
        $this->actingAs($viewer)->postJson('repair/api/job-sheets', [])->assertForbidden(); // view ≠ manage
    }

    public function test_package_excluded_tenant_cannot_call_repair_api(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeStaff($company, ['repair.job_sheets.view']);

        // M1 — the Superadmin bridge filters nav, but granted codes still
        // resolved server-side. The middleware now consults the same
        // binding (SubscriptionGate::filterEnabled contract).
        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return array_values(array_diff($names, ['Repair']));
            }
        });

        $this->actingAs($viewer)->getJson('repair/api/job-sheets')
            ->assertForbidden()
            ->assertJsonPath('message', 'The Repair module is not enabled for this company.');

        // Tenant-level exclusion applies to admins too — the gate runs
        // before the isAdmin() permission bypass.
        $this->actingAs($this->makeAdmin($company))
            ->getJson('repair/api/job-sheets')->assertForbidden();
    }

    public function test_package_included_tenant_keeps_access(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeStaff($company, ['repair.job_sheets.view']);

        app()->instance('superadmin.gating', new class {
            public function filterEnabled(array $names, ?int $companyId): array
            {
                return $names; // Repair included in the package
            }
        });

        $this->actingAs($viewer)->getJson('repair/api/job-sheets')->assertOk();
    }

    // ─── Job sheets ──────────────────────────────────────────────────

    public function test_job_sheet_create_allocates_number_and_logs_status(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $brand = RepBrand::create(['company_id' => $company->id, 'name' => 'Apple']);

        $res = $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'brand_id' => $brand->id,
            'serial_imei' => 'IMEI-999',
            'issue_description' => 'Cracked screen',
            'device_password' => '1234',
        ]);

        $res->assertCreated();
        $job = RepJobSheet::withoutGlobalScopes()->findOrFail($res->json('data.id'));
        $this->assertMatchesRegularExpression('/^REP-\d{4}-\d{4}$/', $job->job_sheet_no);
        $this->assertSame(1, RepJobStatusLog::where('job_sheet_id', $job->id)->count());

        // Device registry row created for reuse.
        $this->assertDatabaseHas('rep_devices', ['customer_id' => $customer->id, 'serial_imei' => 'IMEI-999']);

        // Password stored encrypted (ciphertext in the raw column, never plain).
        $raw = $job->getRawOriginal('device_password');
        $this->assertNotSame('1234', $raw);
        $this->assertStringNotContainsString('1234', $raw);
        // …and never serialized.
        $this->assertArrayNotHasKey('device_password', $job->toArray());
        $this->assertTrue($job->has_password);
    }

    public function test_company_isolation_on_job_sheets(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $admin = $this->makeAdmin($companyA);

        $foreign = $this->makeJobSheet($companyB);

        // Route-model binding resolves under the global company scope → 404.
        $this->actingAs($admin)->getJson("repair/api/job-sheets/{$foreign->id}")->assertNotFound();
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$foreign->id}/status", ['status_id' => 1])->assertNotFound();
    }

    public function test_status_change_logs_and_notifies(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);

        $ready = RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('name', 'Ready for Pickup')->first();

        $res = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $ready->id,
            'note' => 'Fixed, awaiting pickup',
        ]);

        $res->assertOk();
        $this->assertSame($ready->id, $job->fresh()->status_id);
        $log = RepJobStatusLog::where('job_sheet_id', $job->id)->latest('id')->first();
        $this->assertSame($ready->id, $log->to_status_id);
        $this->assertSame('Fixed, awaiting pickup', $log->note);
    }

    public function test_reveal_credentials_is_permission_gated(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeStaff($company, ['repair.job_sheets.view']);
        $clerk = $this->makeStaff($company, ['repair.job_sheets.view', 'repair.job_sheets.manage']);
        $tech = $this->makeStaff($company, ['repair.job_sheets.view', 'repair.reveal_credentials']);
        $otherTech = $this->makeStaff($company, ['repair.job_sheets.view', 'repair.reveal_credentials']);
        $job = $this->makeJobSheet($company, null, ['device_password' => 'secret-pin', 'technician_id' => $tech->id]);
        $why = ['reason' => 'Testing touch after screen swap'];
        $url = "repair/api/job-sheets/{$job->id}/reveal-credentials";

        $this->actingAs($viewer)->postJson($url, $why)->assertForbidden();
        // R9: job_sheets.manage (intake clerks) no longer implies reveal.
        $this->actingAs($clerk)->postJson($url, $why)->assertForbidden();
        // Not the assigned technician.
        $this->actingAs($otherTech)->postJson($url, $why)->assertForbidden();
        // Reason required; GET no longer exists.
        $this->actingAs($tech)->postJson($url, [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertStringNotContainsString('secret-pin', $this->actingAs($tech)->getJson($url)->getContent());

        $res = $this->actingAs($tech)->postJson($url, $why);
        $res->assertOk();
        $this->assertSame('secret-pin', $res->json('data.device_password'));
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));

        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'reveal_device_credentials')->where('subject_id', $job->id)->first();
        $this->assertSame($tech->id, (int) $audit->user_id);
        $this->assertSame('Testing touch after screen swap', $audit->new_values['reason']);
    }

    public function test_reveal_fails_closed_when_audit_cannot_be_written(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company, null, ['device_password' => 'secret-pin']);

        \Illuminate\Support\Facades\Schema::drop('audit_logs');

        $res = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/reveal-credentials", ['reason' => 'Needs testing now']);
        $this->assertSame(500, $res->status());
        $this->assertStringNotContainsString('secret-pin', $res->getContent());
    }

    // ─── Billing ─────────────────────────────────────────────────────

    public function test_invoice_conversion_creates_core_sale_and_deducts_stock(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $part = $this->trackedProduct($company, 5);
        $settings = RepSetting::withoutGlobalScopes()->where('company_id', $company->id)->first();

        $job = $this->makeJobSheet($company, $customer);
        $job->parts()->create([
            'company_id' => $company->id, 'product_id' => $part->id,
            'quantity' => 2, 'unit_price' => 50, 'status' => 'allocated',
        ]);

        // Allocating parts moves no stock.
        $this->assertSame(5.0, (float) MasterProductStock::withoutGlobalScopes()->first()->quantity);

        $res = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 30], ['kind' => 'diagnostic', 'amount' => 10]],
            'payments' => [['method' => 'CASH', 'amount' => 140]],
        ]);

        $res->assertCreated();
        $sale = Sale::withoutGlobalScopes()->findOrFail($res->json('data.id'));

        $this->assertSame($customer->id, $sale->customer_id);
        $this->assertStringStartsWith('INV-', $sale->invoice_no);
        // 2×50 parts + 30 labor + 10 diagnostic = 140
        $this->assertSame(140.0, (float) $sale->grand_total);
        $this->assertSame('PAID', $sale->payment_status);
        $this->assertSame(3, $sale->items()->count());

        // Stock deducted only for the tracked part.
        $stock = MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->first();
        $this->assertSame(3.0, (float) $stock->quantity);

        // Job linked + parts consumed.
        $this->assertSame($sale->id, $job->fresh()->sale_id);
        $this->assertSame('used', $job->parts()->first()->status);
    }

    public function test_duplicate_invoice_is_rejected(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);

        $first = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 25]],
        ]);
        $first->assertCreated();

        $second = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 25]],
        ]);
        $second->assertStatus(422);
        $this->assertSame(1, Sale::count());
    }

    public function test_insufficient_stock_rolls_back_invoice(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $part = $this->trackedProduct($company, 1); // only 1 in stock

        $job = $this->makeJobSheet($company);
        $job->parts()->create([
            'company_id' => $company->id, 'product_id' => $part->id,
            'quantity' => 2, 'unit_price' => 50, 'status' => 'allocated',
        ]);

        $res = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", []);
        $res->assertStatus(422);

        $this->assertSame(0, Sale::count());
        $this->assertNull($job->fresh()->sale_id);
        $this->assertSame(1.0, (float) MasterProductStock::withoutGlobalScopes()->first()->quantity);
        $this->assertSame('allocated', $job->parts()->first()->status);
    }

    public function test_collect_payment_and_void_restore_stock(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $part = $this->trackedProduct($company, 3);
        $job = $this->makeJobSheet($company);
        $job->parts()->create([
            'company_id' => $company->id, 'product_id' => $part->id,
            'quantity' => 1, 'unit_price' => 100, 'status' => 'allocated',
        ]);

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [])->assertCreated();
        $sale = $job->fresh()->sale;

        // Partial payment first.
        $pay = $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 40,
            'payment_method' => 'CASH',
        ]);
        $pay->assertCreated();
        $this->assertSame('PARTIALLY_PAID', $sale->fresh()->payment_status);
        $this->assertSame(60.0, (float) $sale->fresh()->balance_due);

        // R1: collected cash must be reversed (audited) before a void.
        $blocked = $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Wrong job billed']);
        $blocked->assertStatus(422)->assertJson(['has_payments' => true]);
        $this->assertNull($sale->fresh()->deleted_at);
        $this->assertSame(2.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->first()->quantity);

        $paymentId = SalePayment::withoutGlobalScopes()->where('sale_id', $sale->id)->value('id');
        $this->actingAs($admin)->deleteJson("api/sales/{$sale->id}/payments/{$paymentId}")->assertOk();

        // Void restores stock, unlinks the job, parts return to allocated.
        $void = $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Wrong job billed']);
        $void->assertOk();
        $this->assertSame(3.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->first()->quantity);
        $this->assertNull($job->fresh()->sale_id);
        $this->assertSame('allocated', $job->parts()->first()->status);
        $this->assertNotNull(Sale::withTrashed()->find($sale->id)->deleted_at);
    }

    // ─── R1: void hardening ──────────────────────────────────────────

    private function billedJob(Company $company, User $biller, float $stock = 3): array
    {
        $part = $this->trackedProduct($company, $stock);
        $job = $this->makeJobSheet($company);
        $job->parts()->create([
            'company_id' => $company->id, 'product_id' => $part->id,
            'quantity' => 1, 'unit_price' => 100, 'status' => 'allocated',
        ]);
        $this->actingAs($biller)->postJson("repair/api/job-sheets/{$job->id}/invoice", [])->assertCreated();

        return [$job->fresh(), $job->fresh()->sale, $part];
    }

    public function test_void_requires_reason(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        [, $sale] = $this->billedJob($company, $admin);

        $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/void", [])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'x'])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertNull($sale->fresh()->deleted_at);
    }

    public function test_invoices_manage_does_not_imply_void(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        [, $sale] = $this->billedJob($company, $admin);
        $clerk = $this->makeStaff($company, ['repair.invoices.manage', 'repair.invoices.view']);

        $this->actingAs($clerk)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Customer changed mind'])->assertForbidden();
        $this->assertNull($sale->fresh()->deleted_at);
    }

    public function test_creator_cannot_void_own_invoice(): void
    {
        $company = $this->makeCompany();
        $staff = $this->makeStaff($company, ['repair.invoices.manage', 'repair.void_invoices']);
        [, $sale] = $this->billedJob($company, $staff);

        $this->actingAs($staff)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Covering my tracks'])
            ->assertStatus(422)->assertJsonFragment(['message' => 'You cannot void an invoice you created — ask a manager.']);
        $this->assertNull($sale->fresh()->deleted_at);
    }

    public function test_separate_voider_keeps_history_and_writes_audit(): void
    {
        $company = $this->makeCompany();
        $biller = $this->makeStaff($company, ['repair.invoices.manage']);
        [$job, $sale, $part] = $this->billedJob($company, $biller, 3);
        $voider = $this->makeStaff($company, ['repair.void_invoices']);

        $this->actingAs($voider)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Billed the wrong customer'])->assertOk();

        $this->assertSame(3.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->first()->quantity);

        // Original deduction survives; a compensating reversal is added.
        $moves = \App\Models\POSbot\StockMovement::withoutGlobalScopes()->where('reference_no', $sale->invoice_no)->pluck('movement_type')->all();
        $this->assertContains('POS_SALE', $moves);
        $this->assertContains('SALE_REVERSAL', $moves);
        $reversal = \App\Models\POSbot\StockMovement::withoutGlobalScopes()->where('reference_no', $sale->invoice_no)->where('movement_type', 'SALE_REVERSAL')->first();
        $this->assertSame(1.0, (float) $reversal->quantity_delta);
        $this->assertSame($voider->id, (int) $reversal->user_id);

        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'invoice_voided')->where('subject_id', $sale->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame($voider->id, (int) $audit->user_id);
        $this->assertSame('Billed the wrong customer', $audit->new_values['reason']);
        $this->assertEquals($sale->grand_total, $audit->old_values['grand_total']);

        $this->assertStringContainsString('Billed the wrong customer', \Modules\Repair\Models\RepJobStatusLog::where('job_sheet_id', $job->id)->latest('id')->value('note'));

        // A second void cannot restore stock twice.
        $this->actingAs($voider)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Billed the wrong customer'])->assertNotFound();
        $this->assertSame(3.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->first()->quantity);
    }

    // ─── R3: excluded parts ──────────────────────────────────────────

    public function test_excluded_part_stays_allocated_and_is_audited(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $billed = $this->trackedProduct($company, 5);
        $unused = $this->trackedProduct($company, 5);
        $job = $this->makeJobSheet($company);
        $billedPart = $job->parts()->create(['company_id' => $company->id, 'product_id' => $billed->id, 'quantity' => 1, 'unit_price' => 50, 'status' => 'allocated']);
        $unusedPart = $job->parts()->create(['company_id' => $company->id, 'product_id' => $unused->id, 'quantity' => 2, 'unit_price' => 30, 'status' => 'allocated']);

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'exclude_part_ids' => [$unusedPart->id],
        ])->assertCreated();

        $this->assertSame('used', $billedPart->fresh()->status);
        // Never marked consumed — it didn't leave stock.
        $this->assertSame('allocated', $unusedPart->fresh()->status);
        $this->assertSame(4.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $billed->id)->value('quantity'));
        $this->assertSame(5.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $unused->id)->value('quantity'));
        $this->assertSame(50.0, (float) $job->fresh()->sale->grand_total);

        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'parts_excluded_from_invoice')->where('subject_id', $job->id)->first();
        $this->assertNotNull($audit);
        $this->assertSame($unusedPart->id, $audit->new_values['parts'][0]['part_id']);
        $this->assertStringContainsString('Parts excluded', RepJobStatusLog::where('job_sheet_id', $job->id)->latest('id')->value('note'));
    }

    public function test_client_cannot_inject_job_part_marker_or_used_status(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $part = $this->trackedProduct($company, 5);
        $service = Product::withoutGlobalScopes()->find(RepSetting::withoutGlobalScopes()->where('company_id', $company->id)->value('labor_product_id'));
        $job = $this->makeJobSheet($company);
        $jobPart = $job->parts()->create(['company_id' => $company->id, 'product_id' => $part->id, 'quantity' => 1, 'unit_price' => 40, 'status' => 'allocated']);

        // A cheap service line claiming to be the excluded job part.
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'exclude_part_ids' => [$jobPart->id],
            'items' => [['product_id' => $service->id, 'quantity' => 1, 'unit_price' => 1, '_job_part_id' => $jobPart->id]],
        ])->assertCreated();
        $this->assertSame('allocated', $jobPart->fresh()->status);

        // Parts can't be written straight to 'used' via the job sheet.
        $job2 = $this->makeJobSheet($company);
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job2->id}", [
            'parts' => [['product_id' => $part->id, 'quantity' => 1, 'status' => 'used']],
        ])->assertStatus(422)->assertJsonValidationErrors('parts.0.status');
    }

    // ─── R4: drawer + backdating on repair payments ──────────────────

    private function openRegister(User $user, Company $company): \App\Models\POSbot\PosRegister
    {
        return \App\Models\POSbot\PosRegister::create([
            'company_id' => $company->id, 'register_no' => 'REG-'.uniqid(), 'user_id' => $user->id,
            'status' => 'OPEN', 'opened_at' => now(), 'branch_id' => null,
            'opening_float' => 100, 'created_by' => $user->id,
        ]);
    }

    public function test_invoice_cash_payment_requires_open_drawer(): void
    {
        $company = $this->makeCompany();
        $cashier = $this->makeStaff($company, ['repair.invoices.manage']);
        $job = $this->makeJobSheet($company);

        foreach (['CASH', 'CASH_UNLINKED'] as $method) {
            $this->actingAs($cashier)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
                'charges' => [['kind' => 'labor', 'amount' => 80]],
                'payments' => [['method' => $method, 'amount' => 80]],
            ])->assertStatus(422)->assertJson(['register_required' => true]);
        }
        $this->assertSame(0, Sale::count());
        $this->assertNull($job->fresh()->sale_id);

        // Non-cash needs no drawer.
        $this->actingAs($cashier)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 80]],
            'payments' => [['method' => 'MOBILE_MONEY', 'amount' => 80, 'reference_no' => 'MPESA-1']],
        ])->assertCreated();
    }

    public function test_invoice_cash_payment_lands_in_open_drawer(): void
    {
        $company = $this->makeCompany();
        $cashier = $this->makeStaff($company, ['repair.invoices.manage']);
        $register = $this->openRegister($cashier, $company);
        $job = $this->makeJobSheet($company);

        $this->actingAs($cashier)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 80]],
            'payments' => [['method' => 'CASH', 'amount' => 80]],
        ])->assertCreated();

        $this->assertSame($register->id, (int) $job->fresh()->sale->register_id);
    }

    public function test_invoice_backdated_payment_is_denied(): void
    {
        $company = $this->makeCompany();
        $cashier = $this->makeStaff($company, ['repair.invoices.manage']);
        $this->openRegister($cashier, $company);
        $job = $this->makeJobSheet($company);

        $this->actingAs($cashier)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 80]],
            'payments' => [['method' => 'CASH', 'amount' => 80, 'date' => now()->subDays(3)->toDateString()]],
        ])->assertStatus(422)->assertJson(['backdate_denied' => true]);
        $this->assertSame(0, Sale::count());
    }

    public function test_collect_payment_enforces_drawer_backdate_and_attaches_register(): void
    {
        $company = $this->makeCompany();
        $cashier = $this->makeStaff($company, ['repair.invoices.manage']);
        $job = $this->makeJobSheet($company);
        $this->actingAs($cashier)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 100]],
        ])->assertCreated();
        $sale = $job->fresh()->sale;
        $this->assertNull($sale->register_id);

        $cash = ['payment_date' => now()->toDateString(), 'amount' => 40, 'payment_method' => 'CASH'];

        $this->actingAs($cashier)->postJson("repair/api/invoices/{$sale->id}/payments", $cash)
            ->assertStatus(422)->assertJson(['register_required' => true]);

        $register = $this->openRegister($cashier, $company);

        $this->actingAs($cashier)->postJson("repair/api/invoices/{$sale->id}/payments", array_merge($cash, ['payment_date' => now()->subDay()->toDateString()]))
            ->assertStatus(422)->assertJson(['backdate_denied' => true]);
        $this->assertSame(0, SalePayment::withoutGlobalScopes()->where('sale_id', $sale->id)->count());

        $this->actingAs($cashier)->postJson("repair/api/invoices/{$sale->id}/payments", $cash)->assertCreated();
        $sale->refresh();
        $this->assertSame($register->id, (int) $sale->register_id);
        $this->assertSame(60.0, (float) $sale->balance_due);
        $this->assertTrue(\App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'payment_recorded')->where('subject_id', $sale->id)->exists());

        // Non-cash overpayment refused; exact non-cash settles without a drawer check.
        $this->actingAs($cashier)->postJson("repair/api/invoices/{$sale->id}/payments", ['payment_date' => now()->toDateString(), 'amount' => 61, 'payment_method' => 'BANK_TRANSFER'])->assertStatus(422);
        $this->actingAs($cashier)->postJson("repair/api/invoices/{$sale->id}/payments", ['payment_date' => now()->toDateString(), 'amount' => 60, 'payment_method' => 'BANK_TRANSFER'])->assertCreated();
        $this->assertSame('PAID', $sale->fresh()->payment_status);
    }

    // ─── R5: double-billing / replays ────────────────────────────────

    public function test_invoice_replay_returns_same_sale_and_deducts_once(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $part = $this->trackedProduct($company, 5);
        $job = $this->makeJobSheet($company);
        $job->parts()->create(['company_id' => $company->id, 'product_id' => $part->id, 'quantity' => 1, 'unit_price' => 50, 'status' => 'allocated']);

        $payload = ['client_request_id' => 'rep-bill-1', 'charges' => [['kind' => 'labor', 'amount' => 20]]];
        $first = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", $payload)->assertCreated();
        $second = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", $payload)->assertOk();

        $this->assertTrue($second->json('replayed'));
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, Sale::count());
        $this->assertSame(4.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->value('quantity'));
    }

    public function test_stale_job_cannot_be_billed_twice(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $part = $this->trackedProduct($company, 5);
        $job = $this->makeJobSheet($company);
        $job->parts()->create(['company_id' => $company->id, 'product_id' => $part->id, 'quantity' => 1, 'unit_price' => 50, 'status' => 'allocated']);

        // Simulates the losing request of a concurrent pair: it read the
        // job before the winner linked its sale.
        $stale = RepJobSheet::withoutGlobalScopes()->find($job->id);
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [])->assertCreated();

        $this->actingAs($admin);
        Session::put('current_company_id', $company->id);
        try {
            RepairInvoiceService::createFromJob($stale, [], [['kind' => 'labor', 'amount' => 10]], []);
            $this->fail('Second invoice should have been rejected.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }

        $this->assertSame(1, Sale::withoutGlobalScopes()->count());
        $this->assertSame(4.0, (float) MasterProductStock::withoutGlobalScopes()->where('product_id', $part->id)->value('quantity'));
    }

    public function test_collect_payment_replay_records_once(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", ['charges' => [['kind' => 'labor', 'amount' => 100]]])->assertCreated();
        $sale = $job->fresh()->sale;

        $pay = ['client_request_id' => 'rep-pay-1', 'payment_date' => now()->toDateString(), 'amount' => 30, 'payment_method' => 'BANK_TRANSFER'];
        $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/payments", $pay)->assertCreated();
        $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/payments", $pay)->assertOk()->assertJson(['replayed' => true]);

        $this->assertSame(1, SalePayment::withoutGlobalScopes()->where('sale_id', $sale->id)->count());
        $this->assertSame(70.0, (float) $sale->fresh()->balance_due);
    }

    // ─── R6: status authority + paid-before-release ──────────────────

    private function repStatus(Company $company, string $name): RepStatus
    {
        return RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('name', $name)->firstOrFail();
    }

    public function test_view_only_user_cannot_change_status(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeStaff($company, ['repair.job_sheets.view']);
        $job = $this->makeJobSheet($company);

        $this->actingAs($viewer)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'Cancelled')->id])->assertForbidden();
        $this->assertSame($this->repStatus($company, 'Pending')->id, $job->fresh()->status_id);
    }

    public function test_technician_moves_work_but_cannot_close(): void
    {
        $company = $this->makeCompany();
        $tech = $this->makeStaff($company, ['repair.job_sheets.view', 'repair.job_sheets.status']);
        $job = $this->makeJobSheet($company);

        $this->actingAs($tech)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'In Progress')->id])->assertOk();
        $this->actingAs($tech)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'Cancelled')->id])->assertForbidden();
        $this->assertSame($this->repStatus($company, 'In Progress')->id, $job->fresh()->status_id);
    }

    public function test_release_requires_paid_invoice(): void
    {
        $company = $this->makeCompany();
        $clerk = $this->makeStaff($company, ['repair.job_sheets.manage', 'repair.invoices.manage']);
        $delivered = $this->repStatus($company, 'Delivered');
        $job = $this->makeJobSheet($company);

        // No invoice yet.
        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id])
            ->assertStatus(422)->assertJson(['payment_required' => true]);

        // Invoiced but unpaid.
        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/invoice", ['charges' => [['kind' => 'labor', 'amount' => 100]]])->assertCreated();
        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id])
            ->assertStatus(422)->assertJson(['payment_required' => true]);

        // The edit form can't sneak the status through either.
        $this->actingAs($clerk)->putJson("repair/api/job-sheets/{$job->id}", ['status_id' => $delivered->id])
            ->assertStatus(422)->assertJson(['payment_required' => true]);
        $this->assertNotSame($delivered->id, $job->fresh()->status_id);

        // Fully paid → release allowed.
        $sale = $job->fresh()->sale;
        $this->actingAs($clerk)->postJson("repair/api/invoices/{$sale->id}/payments", ['payment_date' => now()->toDateString(), 'amount' => 100, 'payment_method' => 'MOBILE_MONEY'])->assertCreated();
        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id])->assertOk();
        $this->assertSame($delivered->id, $job->fresh()->status_id);
    }

    public function test_manager_can_release_unpaid_only_with_note_and_audit(): void
    {
        $company = $this->makeCompany();
        $manager = $this->makeStaff($company, ['repair.job_sheets.manage', 'repair.invoices.manage', 'repair.release_unpaid']);
        $delivered = $this->repStatus($company, 'Delivered');
        $job = $this->makeJobSheet($company);
        $this->actingAs($manager)->postJson("repair/api/job-sheets/{$job->id}/invoice", ['charges' => [['kind' => 'labor', 'amount' => 100]]])->assertCreated();

        $this->actingAs($manager)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id])
            ->assertStatus(422)->assertJson(['note_required' => true]);

        $this->actingAs($manager)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id, 'note' => 'Corporate account, pays monthly'])->assertOk();

        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'released_unpaid')->where('subject_id', $job->id)->first();
        $this->assertNotNull($audit);
        $this->assertEquals(100, $audit->new_values['balance_due']);
    }

    public function test_closed_job_reopens_only_for_repair_manager(): void
    {
        $company = $this->makeCompany();
        $clerk = $this->makeStaff($company, ['repair.job_sheets.manage']);
        $job = $this->makeJobSheet($company);
        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'Cancelled')->id])->assertOk();

        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'In Progress')->id])->assertForbidden();

        $manager = $this->makeStaff($company, ['repair.manage']);
        $this->actingAs($manager)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'In Progress')->id])->assertOk();
    }

    public function test_job_cannot_be_created_in_closed_status(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'status_id' => $this->repStatus($company, 'Delivered')->id,
        ])->assertStatus(422);
        $this->assertSame(0, RepJobSheet::withoutGlobalScopes()->count());
    }

    public function test_post_invoice_release_status_is_not_applied_when_unpaid(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $delivered = $this->repStatus($company, 'Delivered');
        RepSetting::forCompany($company->id)->update(['post_invoice_status_id' => $delivered->id]);
        $job = $this->makeJobSheet($company);

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", ['charges' => [['kind' => 'labor', 'amount' => 100]]])->assertCreated();
        $this->assertNotSame($delivered->id, $job->fresh()->status_id);
    }

    // ─── R7: credit limit ────────────────────────────────────────────

    public function test_repair_invoice_respects_customer_credit_limit(): void
    {
        $company = $this->makeCompany();
        $clerk = $this->makeStaff($company, ['repair.invoices.manage']);
        $customer = $this->makeCustomer($company);
        $customer->update(['credit_limit' => 50]);
        $job = $this->makeJobSheet($company, $customer);

        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/invoice", ['charges' => [['kind' => 'labor', 'amount' => 100]]])
            ->assertStatus(422)->assertJson(['credit_limit_exceeded' => true]);
        $this->assertSame(0, Sale::count());
        $this->assertNull($job->fresh()->sale_id);

        // Within limit once part is paid up-front.
        $this->actingAs($clerk)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 100]],
            'payments' => [['method' => 'MOBILE_MONEY', 'amount' => 60]],
        ])->assertCreated();
        $this->assertSame(40.0, (float) $job->fresh()->sale->balance_due);
    }

    public function test_credit_limit_blocks_repair_invoice_too(): void
    {
        $company = $this->makeCompany();
        // No permission bypasses the ceiling — not even full manage.
        $manager = $this->makeStaff($company, ['repair.invoices.manage', 'sales.manage']);
        $customer = $this->makeCustomer($company);
        $customer->update(['credit_limit' => 10]);
        $job = $this->makeJobSheet($company, $customer);

        $this->actingAs($manager)->postJson("repair/api/job-sheets/{$job->id}/invoice", ['charges' => [['kind' => 'labor', 'amount' => 100]]])
            ->assertStatus(422)
            ->assertJsonPath('credit_limit_exceeded', true);
    }

    // ─── R8: branch consistency ──────────────────────────────────────

    public function test_repair_sale_and_payments_take_the_jobs_branch(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $workshop = \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'Workshop', 'is_active' => true]);
        \App\Models\Branch::create(['company_id' => $company->id, 'name' => 'Counter', 'is_active' => true]);
        $job = $this->makeJobSheet($company, null, ['branch_id' => $workshop->id]);

        // Company-level clerk working across all branches (no session
        // branch) bills the workshop's job — the sale must still land at
        // the workshop, not at company level.
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
                'charges' => [['kind' => 'labor', 'amount' => 50]],
                'payments' => [['method' => 'MOBILE_MONEY', 'amount' => 50]],
            ])->assertCreated();

        $sale = Sale::withoutGlobalScopes()->where('id', RepJobSheet::withoutGlobalScopes()->find($job->id)->sale_id)->first();
        $this->assertSame($workshop->id, (int) $sale->branch_id);
        $this->assertSame([$workshop->id], SalePayment::withoutGlobalScopes()->where('sale_id', $sale->id)->pluck('branch_id')->map(fn ($b) => (int) $b)->all());
    }

    // ─── R9: credential lifecycle ────────────────────────────────────

    public function test_closing_a_job_purges_stored_credentials(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company, null, ['device_password' => 'secret-pin']);

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $this->repStatus($company, 'Cancelled')->id])->assertOk();

        $this->assertNull($job->fresh()->getRawOriginal('device_password'));
        $this->assertFalse($job->fresh()->has_password);
        $this->assertTrue(\App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'device_credentials_purged')->where('subject_id', $job->id)->exists());
    }

    public function test_blank_password_on_edit_keeps_stored_credentials(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company, null, ['device_password' => 'secret-pin']);

        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", ['device_password' => '', 'technician_notes' => 'Board cleaned'])->assertOk();
        $this->assertSame('secret-pin', $job->fresh()->device_password);

        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'job_updated')->where('subject_id', $job->id)->latest('id')->first();
        $this->assertArrayNotHasKey('device_password', $audit->new_values);

        // A real change is audited without the secret.
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", ['device_password' => '9999'])->assertOk();
        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'job_updated')->where('subject_id', $job->id)->latest('id')->first();
        $this->assertSame('[changed]', $audit->new_values['device_password']);
        $this->assertStringNotContainsString('9999', json_encode($audit->new_values));
    }

    // ─── R10: tamper-evident job sheets ──────────────────────────────

    public function test_edits_are_audited_with_old_and_new_values(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company, null, ['serial_imei' => 'IMEI-ORIGINAL']);

        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", ['serial_imei' => 'IMEI-SWAPPED'])->assertOk();

        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'job_updated')->where('subject_id', $job->id)->first();
        $this->assertSame('IMEI-ORIGINAL', $audit->old_values['serial_imei']);
        $this->assertSame('IMEI-SWAPPED', $audit->new_values['serial_imei']);
    }

    public function test_invoiced_job_locks_evidence_fields(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $part = $this->trackedProduct($company, 5);
        $job = $this->makeJobSheet($company, null, ['serial_imei' => 'IMEI-1', 'condition_notes' => 'Cracked back']);
        $job->parts()->create(['company_id' => $company->id, 'product_id' => $part->id, 'quantity' => 1, 'unit_price' => 50, 'status' => 'allocated']);
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [])->assertCreated();

        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", ['serial_imei' => 'IMEI-2'])
            ->assertStatus(422)->assertJson(['job_locked' => true, 'locked_fields' => ['serial_imei']]);
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", ['condition_notes' => 'Pristine'])->assertStatus(422);
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", ['parts' => [['product_id' => $part->id, 'quantity' => 3, 'unit_price' => 1]]])
            ->assertStatus(422)->assertJson(['locked_fields' => ['parts']]);
        $this->assertSame('IMEI-1', $job->fresh()->serial_imei);

        // Re-saving the form unchanged (what the UI sends) plus a notes edit is fine.
        $fresh = $job->fresh();
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", [
            'customer_id' => $fresh->customer_id,
            'serial_imei' => 'IMEI-1',
            'condition_notes' => 'Cracked back',
            'status_id' => $fresh->status_id,
            'technician_notes' => 'Customer called about pickup',
            'parts' => [],
        ])->assertOk();
        $this->assertSame('Customer called about pickup', $job->fresh()->technician_notes);
    }

    public function test_archive_requires_permission_reason_and_open_job(): void
    {
        $company = $this->makeCompany();
        $clerk = $this->makeStaff($company, ['repair.job_sheets.manage']);
        $archiver = $this->makeStaff($company, ['repair.archive_jobs']);
        $job = $this->makeJobSheet($company);

        $this->actingAs($clerk)->deleteJson("repair/api/job-sheets/{$job->id}", ['reason' => 'Duplicate ticket'])->assertForbidden();
        $this->actingAs($archiver)->deleteJson("repair/api/job-sheets/{$job->id}", [])->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->actingAs($archiver)->deleteJson("repair/api/job-sheets/{$job->id}", ['reason' => 'Duplicate of REP-1'])->assertOk();
        $this->assertNotNull(RepJobSheet::withTrashed()->withoutGlobalScopes()->find($job->id)->deleted_at);
        $audit = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'job_archived')->where('subject_id', $job->id)->first();
        $this->assertSame('Duplicate of REP-1', $audit->new_values['reason']);
        $this->assertArrayNotHasKey('device_password', $audit->old_values);

        // Closed jobs stay on record.
        $closed = $this->makeJobSheet($company, null, ['status_id' => $this->repStatus($company, 'Cancelled')->id]);
        $this->actingAs($archiver)->deleteJson("repair/api/job-sheets/{$closed->id}", ['reason' => 'Clean up the list'])->assertStatus(422);
    }

    // ─── R11: personal data exposure ─────────────────────────────────

    public function test_export_requires_permission_masks_imei_and_is_audited(): void
    {
        $company = $this->makeCompany();
        $this->makeJobSheet($company, null, ['serial_imei' => '356938035643809']);
        $viewer = $this->makeStaff($company, ['repair.job_sheets.view', 'export.view']);
        $exporter = $this->makeStaff($company, ['repair.job_sheets.view', 'export.view', 'repair.export']);
        $manager = $this->makeStaff($company, ['repair.manage', 'export.view']);

        $this->actingAs($viewer)->get('repair/api/job-sheets?export=json')->assertForbidden();

        $masked = $this->actingAs($exporter)->get('repair/api/job-sheets?export=json');
        $masked->assertOk();
        $rows = json_decode($masked->streamedContent(), true);
        $this->assertSame('***********3809', $rows[0]['Serial / IMEI']);

        $full = json_decode($this->actingAs($manager)->get('repair/api/job-sheets?export=json')->streamedContent(), true);
        $this->assertSame('356938035643809', $full[0]['Serial / IMEI']);

        $audits = \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'job_sheets_exported')->orderBy('id')->get();
        $this->assertCount(2, $audits);
        $this->assertFalse($audits[0]->new_values['unmasked']);
        $this->assertTrue($audits[1]->new_values['unmasked']);
        $this->assertSame(1, $audits[0]->new_values['rows']);
    }

    public function test_technician_lookup_hides_emails_and_print_is_audited(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);

        $tech = $this->actingAs($admin)->getJson('repair/api/lookup/technicians')->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('email', $tech);

        $this->actingAs($admin)->get("repair/api/job-sheets/{$job->id}/print")->assertOk();
        $this->assertTrue(\App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'intake_receipt_printed')->where('subject_id', $job->id)->exists());
    }

    public function test_seeder_registers_void_permission_for_admin_role(): void
    {
        $admin = Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        RepairSeeder::seedPermissions();

        $this->assertDatabaseHas('permissions', ['code' => 'repair.void_invoices']);
        $this->assertTrue($admin->permissions()->where('code', 'repair.void_invoices')->exists());
    }

    public function test_invoices_index_lists_only_repair_sales(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        // A normal (non-repair) sale must NOT appear in the module list.
        Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'invoice_no' => 'INV-NORMAL', 'customer_id' => $customer->id,
            'sale_date' => now(), 'status' => 'COMPLETED', 'payment_status' => 'UNPAID',
            'gross_subtotal' => 10, 'net_subtotal' => 10, 'grand_total' => 10, 'balance_due' => 10,
        ]);

        $job = $this->makeJobSheet($company, $customer);
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 50]],
        ])->assertCreated();

        $res = $this->actingAs($admin)->getJson('repair/api/invoices');
        $res->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame($job->job_sheet_no, $res->json('data.0.job_sheet_no'));
    }

    // ─── Intake receipt + settings ───────────────────────────────────

    public function test_intake_receipt_renders_pdf_with_terms(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        RepSetting::forCompany($company->id)->update(['terms_and_conditions' => 'Devices left 30 days are recycled.']);

        $job = $this->makeJobSheet($company);

        $res = $this->actingAs($admin)->get("repair/api/job-sheets/{$job->id}/print");
        $res->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('content-type'));
    }

    public function test_settings_update_persists_module_config(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $res = $this->actingAs($admin)->putJson('repair/api/settings', [
            'job_sheet_prefix' => 'WRK',
            'barcode_type' => 'code128',
            'terms_and_conditions' => 'No warranty on liquid damage.',
            'notify_sms_enabled' => true,
        ]);

        $res->assertOk();
        $settings = RepSetting::withoutGlobalScopes()->where('company_id', $company->id)->first();
        $this->assertSame('WRK', $settings->job_sheet_prefix);
        $this->assertSame('code128', $settings->barcode_type);
        $this->assertTrue($settings->notify_sms_enabled);

        // New prefix drives the next allocated number.
        $next = RepSetting::allocateJobSheetNo($company->id);
        $this->assertStringStartsWith('WRK-', $next);
    }

    // ─── Notifications bridge ────────────────────────────────────────

    public function test_status_notification_failure_never_breaks_status_change(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);
        $ready = RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('notify_customer', true)->first();

        RepSetting::forCompany($company->id)->update(['notify_email_enabled' => true]);

        // Notifications are fire-and-forget — even a throwing dispatcher
        // (module half-installed, gateway down) must not fail the update.
        app()->instance('notifications.dispatcher', new class {
            public function sendManual() { throw new \RuntimeException('gateway down'); }
        });

        $res = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $ready->id]);
        $res->assertOk();
        $this->assertSame($ready->id, $job->fresh()->status_id);
    }

    public function test_status_notification_dispatches_when_module_installed(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $job = $this->makeJobSheet($company, $customer);
        $ready = RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('notify_customer', true)->first();

        RepSetting::forCompany($company->id)->update(['notify_in_app_enabled' => true, 'notify_email_enabled' => true]);

        app()->instance('notifications.dispatcher', new class {
            public array $calls = [];
            public function sendManual($key, $model, $channels, $overrides = []) {
                $this->calls[] = compact('key', 'channels', 'overrides');
                return [];
            }
        });

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $ready->id])->assertOk();

        $spy = app('notifications.dispatcher');
        $this->assertCount(1, $spy->calls);
        $this->assertSame('repair_status_update', $spy->calls[0]['key']);
        $this->assertContains('email', $spy->calls[0]['channels']);
        $this->assertSame('jane@example.com', $spy->calls[0]['overrides']['email']);
    }

    // ─── Optional deposits (R13) ────────────────────────────────────

    public function test_deposit_received_applies_to_invoice_first(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);

        $dep = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 40, 'payment_method' => 'MOBILE_MONEY', 'reference_no' => 'MM-1',
        ]);
        $dep->assertCreated();
        $deposit = RepDeposit::withoutGlobalScopes()->findOrFail($dep->json('data.id'));
        $this->assertStringStartsWith('DEP-', $deposit->deposit_no);
        $this->assertSame(40.0, $deposit->balance);

        // Invoice 100: the held deposit settles 40, only 60 remains due.
        $res = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 100]],
        ]);
        $res->assertCreated();
        $sale = Sale::withoutGlobalScopes()->findOrFail($res->json('data.id'));

        $this->assertSame(40.0, (float) $sale->amount_paid);
        $this->assertSame(60.0, (float) $sale->balance_due);
        $this->assertSame('PARTIALLY_PAID', $sale->payment_status);
        $this->assertDatabaseHas('sale_payments', [
            'sale_id' => $sale->id, 'payment_method' => 'DEPOSIT', 'amount' => 40,
        ]);
        $this->assertSame(0.0, $deposit->fresh()->balance);
        $this->assertDatabaseHas('rep_deposit_applications', [
            'deposit_id' => $deposit->id, 'sale_id' => $sale->id, 'reversed_at' => null,
        ]);

        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'deposit_received']);
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'invoice_created']);
    }

    public function test_cash_deposit_requires_open_drawer(): void
    {
        $company = $this->makeCompany();
        // No sales.cash_without_register → drawer is mandatory for cash.
        $cashier = $this->makeStaff($company, ['repair.invoices.manage']);
        $job = $this->makeJobSheet($company);

        $res = $this->actingAs($cashier)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 50, 'payment_method' => 'CASH',
        ]);
        $res->assertStatus(422);
        $this->assertSame(0, RepDeposit::withoutGlobalScopes()->count());
    }

    public function test_deposit_refund_is_segregated_bounded_and_audited(): void
    {
        $company = $this->makeCompany();
        $both = $this->makeStaff($company, ['repair.invoices.manage', 'repair.refund_deposits']);
        $taker = $this->makeStaff($company, ['repair.invoices.manage']);
        $job = $this->makeJobSheet($company);

        $dep = $this->actingAs($taker)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 100, 'payment_method' => 'MOBILE_MONEY',
        ])->assertCreated();
        $depositId = $dep->json('data.id');

        // Refund needs its own permission — billing alone can't refund.
        $this->actingAs($taker)->postJson("repair/api/deposits/{$depositId}/refund", [
            'amount' => 10, 'payment_method' => 'MOBILE_MONEY', 'reason' => 'Customer cancelled the job',
        ])->assertForbidden();

        // Segregation: can't refund a deposit you received yourself.
        $own = $this->actingAs($both)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 20, 'payment_method' => 'MOBILE_MONEY',
        ])->assertCreated();
        $this->actingAs($both)->postJson("repair/api/deposits/{$own->json('data.id')}/refund", [
            'amount' => 20, 'payment_method' => 'MOBILE_MONEY', 'reason' => 'Customer cancelled the job',
        ])->assertStatus(422);

        // A different refunder can refund — but never more than the balance.
        $this->actingAs($both)->postJson("repair/api/deposits/{$depositId}/refund", [
            'amount' => 160, 'payment_method' => 'MOBILE_MONEY', 'reason' => 'Customer cancelled the job',
        ])->assertStatus(422);
        $this->actingAs($both)->postJson("repair/api/deposits/{$depositId}/refund", [
            'amount' => 60, 'payment_method' => 'MOBILE_MONEY', 'reason' => 'Customer cancelled the job',
        ])->assertCreated();

        $deposit = RepDeposit::withoutGlobalScopes()->findOrFail($depositId);
        $this->assertSame(40.0, $deposit->balance);
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'deposit_refunded']);
    }

    public function test_void_unapplies_deposit_back_to_held_balance(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);

        $dep = $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 100, 'payment_method' => 'BANK_TRANSFER',
        ])->assertCreated();
        $depositId = $dep->json('data.id');

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 100]],
        ])->assertCreated();
        $sale = $job->fresh()->sale;
        $this->assertSame('PAID', $sale->payment_status);
        $this->assertSame(0.0, RepDeposit::withoutGlobalScopes()->find($depositId)->balance);

        // Only DEPOSIT payments on the invoice → voidable without reversing payments.
        $this->actingAs($admin)->postJson("repair/api/invoices/{$sale->id}/void", [
            'reason' => 'Customer disputes the bill',
        ])->assertOk();

        // Money returns to the deposit — ready to re-apply or refund.
        $this->assertSame(100.0, RepDeposit::withoutGlobalScopes()->find($depositId)->balance);
        $this->assertSame(0, SalePayment::withoutGlobalScopes()->where('sale_id', $sale->id)->count());
        $this->assertDatabaseHas('rep_deposit_applications', ['deposit_id' => $depositId]);
        $this->assertNotNull(RepDepositApplication::withoutGlobalScopes()->where('deposit_id', $depositId)->first()->reversed_at);
    }

    public function test_closing_job_with_held_deposit_is_blocked(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company);
        $cancelled = RepStatus::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('is_terminal', true)->where('releases_device', false)->first();

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 25, 'payment_method' => 'MOBILE_MONEY',
        ])->assertCreated();

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $cancelled->id,
        ])->assertStatus(422)->assertJson(['deposit_held' => true]);

        // After refunding (as a different permitted user — admin bypasses
        // segregation via repair.manage), the job can close.
        $deposit = RepDeposit::withoutGlobalScopes()->first();
        $this->actingAs($admin)->postJson("repair/api/deposits/{$deposit->id}/refund", [
            'amount' => 25, 'payment_method' => 'MOBILE_MONEY', 'reason' => 'Job cancelled, money returned',
        ])->assertCreated();
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $cancelled->id,
        ])->assertOk();
    }

    public function test_deposit_requires_billing_permission(): void
    {
        $company = $this->makeCompany();
        $viewer = $this->makeStaff($company, ['repair.job_sheets.view']);
        $job = $this->makeJobSheet($company);

        $this->actingAs($viewer)->postJson("repair/api/job-sheets/{$job->id}/deposits", [
            'amount' => 10, 'payment_method' => 'MOBILE_MONEY',
        ])->assertForbidden();
        $this->actingAs($viewer)->getJson("repair/api/job-sheets/{$job->id}/deposits")->assertOk();
    }

    // ─── R12/R14/R15: config audit, integrity guards, input bounds ────

    public function test_settings_and_status_changes_are_audited(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->putJson('repair/api/settings', [
            'deposit_suggest_percent' => 50,
        ])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'settings_updated']);
        $this->assertSame(50.0, (float) RepSetting::withoutGlobalScopes()->where('company_id', $company->id)->first()->deposit_suggest_percent);

        // Single default: flagging a second default clears the first.
        $extra = $this->actingAs($admin)->postJson('repair/api/statuses', [
            'name' => 'QA Check', 'is_default' => true,
        ])->assertCreated();
        $defaults = RepStatus::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('is_default', true)->count();
        $this->assertSame(1, $defaults);
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'status_created']);
    }

    public function test_in_use_status_keeps_terminal_semantics(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $job = $this->makeJobSheet($company); // sits on the default status
        $default = RepStatus::withoutGlobalScopes()->find($job->status_id);

        // Flipping terminal/release on a status jobs already use is refused.
        $this->actingAs($admin)->putJson("repair/api/statuses/{$default->id}", [
            'name' => $default->name, 'is_terminal' => true,
        ])->assertStatus(422);

        // Renaming it is still fine.
        $this->actingAs($admin)->putJson("repair/api/statuses/{$default->id}", [
            'name' => 'Pending Intake',
        ])->assertOk();
        $this->assertSame('Pending Intake', $default->fresh()->name);
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'status_updated']);
    }

    public function test_checklist_in_use_cannot_be_deleted(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $checklist = $this->actingAs($admin)->postJson('repair/api/checklists', [
            'name' => 'Phone Intake', 'items' => [['label' => 'Powers on']],
        ])->assertCreated();
        $checklistId = $checklist->json('data.id');

        $this->makeJobSheet($company, null, ['checklist_id' => $checklistId]);
        $this->actingAs($admin)->deleteJson("repair/api/checklists/{$checklistId}")->assertStatus(422);
        $this->assertDatabaseHas('rep_checklists', ['id' => $checklistId]);
    }

    public function test_labor_product_must_be_an_active_service(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $physical = $this->trackedProduct($company, 5);

        // A stockable physical part as "labor" would silently deduct stock.
        $this->actingAs($admin)->putJson('repair/api/settings', [
            'labor_product_id' => $physical->id,
        ])->assertStatus(422)->assertJsonValidationErrors('labor_product_id');

        $service = Product::create([
            'company_id' => $company->id, 'name' => 'Labour', 'sku' => 'SVC-'.uniqid(),
            'type' => 'service', 'track_stock' => false, 'is_active' => true, 'selling_price' => 10,
        ]);
        $this->actingAs($admin)->putJson('repair/api/settings', [
            'labor_product_id' => $service->id,
        ])->assertOk();
    }

    public function test_input_bounds_reject_oversized_values(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'issue_description' => str_repeat('x', 5001),
        ])->assertStatus(422)->assertJsonValidationErrors('issue_description');

        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'estimated_charge' => 100000000,
        ])->assertStatus(422)->assertJsonValidationErrors('estimated_charge');

        // Prefix only takes letters/digits/dash — no spaces or symbols.
        $this->actingAs($admin)->putJson('repair/api/settings', [
            'job_sheet_prefix' => 'RE P!',
        ])->assertStatus(422)->assertJsonValidationErrors('job_sheet_prefix');
    }

    // ─── R16: warranty tracking ─────────────────────────────────────

    public function test_warranty_starts_on_release_and_is_audited(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        // Intake picks up the company default when none is supplied.
        RepSetting::forCompany($company->id)->update(['default_warranty_days' => 90]);
        $res = $this->actingAs($admin)->postJson('repair/api/job-sheets', ['customer_id' => $customer->id]);
        $res->assertCreated();
        $job = RepJobSheet::findOrFail($res->json('data.id'));
        $this->assertSame(90, $job->warranty_days);
        $this->assertNull($job->warranty_until);

        // Bill it, then release — the warranty clock starts at hand-over.
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 50]],
            'payments' => [['method' => 'MOBILE_MONEY', 'amount' => 50]],
        ])->assertCreated();

        $delivered = $this->repStatus($company, 'Delivered');
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $delivered->id,
        ])->assertOk();

        $job->refresh();
        $this->assertSame(now()->addDays(90)->toDateString(), $job->warranty_until->toDateString());
        $this->assertTrue($job->warranty_active);
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'warranty_started', 'subject_id' => $job->id]);
    }

    public function test_non_release_close_sets_no_warranty_and_reopen_does_not_extend(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        $res = $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id, 'warranty_days' => 30,
        ]);
        $job = RepJobSheet::findOrFail($res->json('data.id'));

        // Cancelled is terminal but hands nothing back — no warranty.
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $this->repStatus($company, 'Cancelled')->id,
        ])->assertOk();
        $this->assertNull($job->fresh()->warranty_until);

        // Release once, then reopen + re-deliver: the original expiry is
        // evidence and must not silently move.
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $this->repStatus($company, 'In Progress')->id,
        ])->assertOk();
        $job->update(['warranty_days' => 30]);
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [
            'charges' => [['kind' => 'labor', 'amount' => 10]],
            'payments' => [['method' => 'MOBILE_MONEY', 'amount' => 10]],
        ])->assertCreated();
        $delivered = $this->repStatus($company, 'Delivered');
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id])->assertOk();
        $first = $job->fresh()->warranty_until->toDateString();
        $this->assertNotNull($first);

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", [
            'status_id' => $this->repStatus($company, 'In Progress')->id,
        ])->assertOk();
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $delivered->id])->assertOk();
        $this->assertSame($first, $job->fresh()->warranty_until->toDateString());
    }

    public function test_warranty_days_bounds(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id, 'warranty_days' => -1,
        ])->assertStatus(422)->assertJsonValidationErrors('warranty_days');
        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id, 'warranty_days' => 9999,
        ])->assertStatus(422)->assertJsonValidationErrors('warranty_days');
    }

    // ─── R17: flagged + duplicate serials ────────────────────────────

    public function test_flagged_serial_is_refused_at_intake(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        // "ABC-123" flagged; " abc 123 " is the same device — refuse both.
        $this->actingAs($admin)->postJson('repair/api/imei-flags', [
            'serial_imei' => 'ABC-123', 'reason' => 'Reported stolen',
        ])->assertCreated();

        foreach (['ABC-123', 'abc 123'] as $serial) {
            $this->actingAs($admin)->postJson('repair/api/job-sheets', [
                'customer_id' => $customer->id, 'serial_imei' => $serial,
            ])->assertStatus(422)->assertJson(['imei_flagged' => true]);
        }
        $this->assertSame(0, RepJobSheet::count());
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'imei_flagged']);
    }

    public function test_imei_flag_is_company_scoped_and_permission_gated(): void
    {
        $companyA = $this->makeCompany('A Co');
        $adminA = $this->makeAdmin($companyA);
        $customerA = $this->makeCustomer($companyA);
        $this->actingAs($adminA)->postJson('repair/api/imei-flags', [
            'serial_imei' => 'STOLEN1', 'reason' => 'Police case 44/2026',
        ])->assertCreated();

        // Other company is unaffected.
        $companyB = $this->makeCompany('B Co');
        $adminB = $this->makeAdmin($companyB);
        $customerB = $this->makeCustomer($companyB);
        $this->actingAs($adminB)->postJson('repair/api/job-sheets', [
            'customer_id' => $customerB->id, 'serial_imei' => 'STOLEN1',
        ])->assertCreated();

        // Flagging needs settings.manage — a billing clerk can't edit it.
        $clerk = $this->makeStaff($companyA, ['repair.invoices.manage']);
        Session::put('current_company_id', $companyA->id);
        $this->actingAs($clerk)->postJson('repair/api/imei-flags', [
            'serial_imei' => 'OTHER1', 'reason' => 'not allowed',
        ])->assertForbidden();

        // Non-managers see masked serials; managers see the full flag.
        $listed = $this->actingAs($adminA)->getJson('repair/api/imei-flags')->assertOk()->json('data.0.serial_imei');
        $this->assertSame('STOLEN1', $listed);
        $clerk2 = $this->makeStaff($companyA, ['repair.job_sheets.manage']);
        $masked = $this->actingAs($clerk2)->getJson('repair/api/imei-flags')->json('data.0.serial_imei');
        $this->assertStringContainsString('*', $masked);
        $this->assertStringEndsWith('LEN1', $masked);
    }

    public function test_duplicate_open_serial_warns_but_allows(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);

        $first = $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id, 'serial_imei' => 'IMEI-777',
        ])->assertCreated();
        $this->assertNull($first->json('imei_warning'));

        // "imei 777" normalizes to the same device — the second intake is
        // allowed but loudly warned and noted in the job history.
        $second = $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id, 'serial_imei' => 'imei 777',
        ])->assertCreated();
        $this->assertStringContainsString('also open', (string) $second->json('imei_warning'));
        $this->assertTrue(RepJobStatusLog::where('job_sheet_id', $second->json('data.id'))
            ->where('note', 'like', 'Intake warning%')->exists());

        // Once the earlier jobs are closed the warning stops — a repeat
        // customer with the same device is normal business.
        $closed = $this->repStatus($company, 'Cancelled')->id;
        RepJobSheet::whereIn('id', [$first->json('data.id'), $second->json('data.id')])
            ->update(['status_id' => $closed]);
        $third = $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id, 'serial_imei' => 'IMEI777',
        ])->assertCreated();
        $this->assertNull($third->json('imei_warning'));
    }

    public function test_serial_change_rechecks_flag(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $job = RepJobSheet::findOrFail(
            $this->actingAs($admin)->postJson('repair/api/job-sheets', ['customer_id' => $customer->id])->json('data.id')
        );

        \Modules\Repair\Models\RepImeiFlag::create([
            'company_id' => $company->id, 'serial_imei' => 'BLOCKED9', 'reason' => 'Fraud return',
        ]);
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", [
            'serial_imei' => 'blocked-9',
        ])->assertStatus(422)->assertJson(['imei_flagged' => true]);
        $this->assertNull($job->fresh()->serial_imei);
    }

    // ─── R18: stock reservation for allocated parts ──────────────────

    private function stockOf(Product $product): MasterProductStock
    {
        return MasterProductStock::withoutGlobalScopes()->where('product_id', $product->id)->firstOrFail();
    }

    public function test_allocated_part_reserves_stock_until_invoiced(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $part = $this->trackedProduct($company, 5);

        $res = $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'parts' => [['product_id' => $part->id, 'quantity' => 2, 'unit_price' => 50]],
        ]);
        $res->assertCreated();

        $stock = $this->stockOf($part);
        $this->assertSame(5.0, (float) $stock->quantity);
        $this->assertSame(2.0, (float) $stock->reserved_quantity);
        $this->assertSame(3.0, (float) $stock->available_quantity);

        // Billing converts the reservation into the deduction — quantity
        // and availability land where a plain sale would put them.
        $job = RepJobSheet::findOrFail($res->json('data.id'));
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/invoice", [])->assertCreated();

        $stock->refresh();
        $this->assertSame(3.0, (float) $stock->quantity);
        $this->assertSame(0.0, (float) $stock->reserved_quantity);
        $this->assertSame(3.0, (float) $stock->available_quantity);
        $this->assertSame('used', $job->parts()->first()->status);
    }

    public function test_reservation_blocks_overselling_and_close_releases(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $part = $this->trackedProduct($company, 5);

        // Job A holds 4 of 5 — a second job can only take the 1 free unit.
        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'parts' => [['product_id' => $part->id, 'quantity' => 4, 'unit_price' => 10]],
        ])->assertCreated();

        $this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'parts' => [['product_id' => $part->id, 'quantity' => 2, 'unit_price' => 10]],
        ])->assertStatus(422)->assertJsonValidationErrors('parts');
        $this->assertSame(4.0, (float) $this->stockOf($part)->reserved_quantity);

        // Cancelling job A frees the shelf — estimated parts never held.
        $jobA = RepJobSheet::withoutGlobalScopes()->where('company_id', $company->id)->oldest('id')->firstOrFail();
        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$jobA->id}/status", [
            'status_id' => $this->repStatus($company, 'Cancelled')->id,
        ])->assertOk();
        $stock = $this->stockOf($part)->fresh();
        $this->assertSame(0.0, (float) $stock->reserved_quantity);
        $this->assertSame(5.0, (float) $stock->available_quantity);
    }

    public function test_part_edit_moves_the_reservation(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = $this->makeCustomer($company);
        $part = $this->trackedProduct($company, 5);
        $job = RepJobSheet::findOrFail($this->actingAs($admin)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'parts' => [['product_id' => $part->id, 'quantity' => 3, 'unit_price' => 10]],
        ])->json('data.id'));
        $this->assertSame(3.0, (float) $this->stockOf($part)->reserved_quantity);

        // Shrinking the allocation frees the difference.
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", [
            'parts' => [['product_id' => $part->id, 'quantity' => 1, 'unit_price' => 10]],
        ])->assertOk();
        $this->assertSame(1.0, (float) $this->stockOf($part)->reserved_quantity);

        // An estimated line reserves nothing; a service product neither.
        $service = Product::withoutGlobalScopes()->find(RepSetting::forCompany($company->id)->labor_product_id);
        $this->actingAs($admin)->putJson("repair/api/job-sheets/{$job->id}", [
            'parts' => [
                ['product_id' => $part->id, 'quantity' => 1, 'unit_price' => 10, 'status' => 'estimated'],
                ['product_id' => $service->id, 'quantity' => 1, 'unit_price' => 10],
            ],
        ])->assertOk();
        $this->assertSame(0.0, (float) $this->stockOf($part)->reserved_quantity);
    }

    public function test_void_re_reserves_returned_parts(): void
    {
        $company = $this->makeCompany();
        $biller = $this->makeStaff($company, ['repair.invoices.manage']);
        $voider = $this->makeStaff($company, ['repair.void_invoices']);
        [$job, $sale, $part] = $this->billedJob($company, $biller, 3);

        $this->actingAs($voider)->postJson("repair/api/invoices/{$sale->id}/void", ['reason' => 'Wrong parts billed'])->assertOk();

        $stock = $this->stockOf($part);
        $this->assertSame(3.0, (float) $stock->quantity);
        $this->assertSame(1.0, (float) $stock->reserved_quantity); // re-allocated to the reopened job
        $this->assertSame(2.0, (float) $stock->available_quantity);
        $this->assertSame('allocated', $job->parts()->first()->status);
    }

    // ─── R19: notification-template sanitization ─────────────────────

    public function test_email_body_escapes_customer_html_sms_stays_plain(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => '<script>alert(1)</script>',
            'code' => 'CUST-'.uniqid(), 'phone' => '5559999', 'email' => 'evil@example.com',
            'type' => 'individual', 'is_active' => true,
        ]);
        $job = $this->makeJobSheet($company, $customer, ['serial_imei' => '1234567890']);
        $ready = RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('notify_customer', true)->first();

        RepSetting::forCompany($company->id)->update([
            'notify_email_enabled' => true, 'notify_sms_enabled' => true,
            'notify_subject' => 'Update: {contact_name}',
            'notify_email_body' => '<p>Hi {contact_name}, your {serial_imei} is {status_name}.</p>',
            'notify_sms_body' => 'Hi {contact_name}, job {job_sheet_no} is {status_name}.',
        ]);

        app()->instance('notifications.dispatcher', new class {
            public array $calls = [];
            public function sendManual($key, $model, $channels, $overrides = []) {
                $this->calls[] = compact('key', 'channels', 'overrides');
                return [];
            }
        });

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $ready->id])->assertOk();

        $call = app('notifications.dispatcher')->calls[0];
        $email = $call['overrides']['bodies']['email'];
        $sms = $call['overrides']['bodies']['sms'];

        // Email: markup can't inject; serial masked to last 4.
        $this->assertStringContainsString('&lt;script&gt;', $email);
        $this->assertStringNotContainsString('<script>', $email);
        $this->assertStringContainsString('…7890', $email);
        $this->assertStringNotContainsString('1234567890', $email);

        // SMS is plain text — no HTML entities leaked into the message.
        $this->assertStringContainsString('<script>alert(1)</script>', $sms);
    }

    public function test_notification_subject_cannot_split_headers(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => "Jane\r\nBcc: attacker@x.io",
            'code' => 'CUST-'.uniqid(), 'phone' => '5550001', 'email' => 'jane2@example.com',
            'type' => 'individual', 'is_active' => true,
        ]);
        $job = $this->makeJobSheet($company, $customer);
        $ready = RepStatus::withoutGlobalScopes()->where('company_id', $company->id)->where('notify_customer', true)->first();
        RepSetting::forCompany($company->id)->update([
            'notify_email_enabled' => true, 'notify_subject' => 'Job update for {contact_name}',
        ]);

        app()->instance('notifications.dispatcher', new class {
            public array $calls = [];
            public function sendManual($key, $model, $channels, $overrides = []) {
                $this->calls[] = compact('key', 'channels', 'overrides');
                return [];
            }
        });

        $this->actingAs($admin)->postJson("repair/api/job-sheets/{$job->id}/status", ['status_id' => $ready->id])->assertOk();

        $subject = app('notifications.dispatcher')->calls[0]['overrides']['subject'];
        $this->assertStringNotContainsString("\r", $subject);
        $this->assertStringNotContainsString("\n", $subject);
    }

    // ─── R20: retention + anonymization ──────────────────────────────

    private function closedOldJob(Company $company, int $daysAgo, array $overrides = []): RepJobSheet
    {
        $job = $this->makeJobSheet($company, null, array_merge([
            'status_id' => $this->repStatus($company, 'Cancelled')->id,
            'device_password' => 'pin-1234',
        ], $overrides));
        DB::table('rep_job_sheets')->where('id', $job->id)
            ->update(['updated_at' => now()->subDays($daysAgo)]);

        return $job->fresh();
    }

    public function test_retention_anonymizes_closed_jobs_and_preserves_evidence(): void
    {
        $company = $this->makeCompany();
        RepSetting::forCompany($company->id)->update(['data_retention_days' => 30]);

        $old = $this->closedOldJob($company, 40);
        $recent = $this->closedOldJob($company, 10);
        $open = $this->makeJobSheet($company); // still open — never touched

        $this->artisan('repair:anonymize-jobs')->assertSuccessful();

        // Eligible: cleartext serial + credentials gone, hash survives.
        $old->refresh();
        $this->assertNull($old->serial_imei);
        $this->assertNull($old->device_password);
        $this->assertNotNull($old->serial_imei_hash);
        $this->assertNotNull($old->anonymized_at);

        // Ineligible: too recent, still open.
        $this->assertSame('SN-1', $recent->fresh()->serial_imei);
        $this->assertSame('SN-1', $open->fresh()->serial_imei);

        // Financial/job records stay — nothing was deleted.
        $this->assertDatabaseHas('rep_job_sheets', ['id' => $old->id]);
        $this->assertDatabaseHas('audit_logs', ['module' => 'repair', 'action' => 'retention_anonymized']);

        // Idempotent — a second run anonymizes nothing more.
        $this->artisan('repair:anonymize-jobs')->assertSuccessful();
        $this->assertSame(1, \App\Models\HRMbot\AuditLog::withoutGlobalScopes()->where('action', 'retention_anonymized')->count());
    }

    public function test_retention_skips_warranty_and_unpaid_invoices(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        RepSetting::forCompany($company->id)->update(['data_retention_days' => 30]);

        // Closed, old, but the device is still under warranty.
        $underWarranty = $this->closedOldJob($company, 40, ['warranty_until' => now()->addDays(10)->toDateString()]);

        // Closed, old, invoice unpaid — collection still needs the serial.
        $billed = $this->billedJob($company, $admin)[0];
        $billed->update(['status_id' => $this->repStatus($company, 'Delivered')->id, 'device_password' => 'x']);
        DB::table('rep_job_sheets')->where('id', $billed->id)->update(['updated_at' => now()->subDays(40)]);

        $this->artisan('repair:anonymize-jobs')->assertSuccessful();

        $this->assertSame('SN-1', $underWarranty->fresh()->serial_imei);
        $this->assertSame('SN-1', $billed->fresh()->serial_imei);
    }

    public function test_retention_zero_means_keep_forever(): void
    {
        $company = $this->makeCompany();
        $job = $this->closedOldJob($company, 365);

        $this->artisan('repair:anonymize-jobs')->assertSuccessful();
        $this->assertSame('SN-1', $job->fresh()->serial_imei);
        $this->assertNull($job->fresh()->anonymized_at);
    }

    // ─── Idempotent intake (RP3) ─────────────────────────────────────

    public function test_job_sheet_create_is_idempotent(): void
    {
        $company = $this->makeCompany();
        $staff = $this->makeStaff($company, ['repair.job_sheets.manage']);
        $customer = $this->makeCustomer($company);

        $payload = [
            'customer_id' => $customer->id,
            'serial_imei' => 'SN-IDEMPOTENT',
            'issue_description' => 'Screen replacement',
            'client_request_id' => 'req-double-click-1',
        ];

        $first = $this->actingAs($staff)->postJson('repair/api/job-sheets', $payload)->assertCreated();
        $second = $this->actingAs($staff)->postJson('repair/api/job-sheets', $payload)->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame(
            $first->json('data.id'),
            $second->json('data.id'),
        );
        $this->assertSame(1, RepJobSheet::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('client_request_id', 'req-double-click-1')->count());

        // One ticket, one create audit — the replay logs nothing.
        $this->assertSame(1, DB::table('audit_logs')
            ->where('module', 'repair')->where('action', 'job_created')
            ->where('company_id', $company->id)->count());
    }

    public function test_job_sheet_replay_returns_original_row(): void
    {
        $company = $this->makeCompany();
        $staff = $this->makeStaff($company, ['repair.job_sheets.manage']);
        $customer = $this->makeCustomer($company);

        $this->actingAs($staff)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'issue_description' => 'Original intake',
            'client_request_id' => 'req-replay-1',
        ])->assertCreated();

        // A retried request keeps the original even if the body differs.
        $replay = $this->actingAs($staff)->postJson('repair/api/job-sheets', [
            'customer_id' => $customer->id,
            'issue_description' => 'Changed while retrying',
            'client_request_id' => 'req-replay-1',
        ])->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame('Original intake', RepJobSheet::withoutGlobalScopes()
            ->findOrFail($replay->json('data.id'))->issue_description);
    }

    // ─── Module print route (RP5) ────────────────────────────────────

    public function test_invoice_print_uses_module_permission_not_sales_print(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        [, $sale] = $this->billedJob($company, $admin);

        // A repair-only viewer (no sales.* codes) prints via the module route.
        $viewer = $this->makeStaff($company, ['repair.invoices.view']);
        $res = $this->actingAs($viewer)->get("repair/api/invoices/{$sale->id}/print");
        $res->assertOk();
        $this->assertStringStartsWith('%PDF', $res->getContent());

        // The route is repair-scoped — a core (non-repair) sale 404s.
        $coreSale = Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-CORE-'.uniqid(),
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'grand_total' => 10,
            'amount_paid' => 10,
            'balance_due' => 0,
            'payment_status' => 'PAID',
            'created_by' => $admin->id,
        ]);
        $this->actingAs($viewer)->get("repair/api/invoices/{$coreSale->id}/print")->assertNotFound();
    }
}
