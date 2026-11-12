<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AttendanceLocation;
use App\Models\HRMbot\Employee;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * SEC hardening regression coverage:
 *  - SEC-001 PricingPolicy — catalog floor + discount cap on sales,
 *    quotations and proformas, gated by sales.price_override /
 *    sales.discount_override.
 *  - SEC-002 — employee/supplier PII encrypted at rest.
 *  - SEC-006 — web-punch verification whitelist + geofence enforcement.
 *  - SEC-004/009 — registration verification flag, daily cap, and
 *    non-enumerating duplicate responses.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(array $companyAttrs = []): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
            ...$companyAttrs,
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    private function makeUser(Company $company, string $roleCode, array $permissionCodes): User
    {
        $role = Role::create(['name' => ucfirst($roleCode) . ' ' . uniqid(), 'code' => $roleCode . '_' . uniqid(), 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $user->companies()->attach($company);

        return $user;
    }

    private function makeProduct(Company $company, float $cost = 5, float $price = 10): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'service',
            'cost_price' => $cost,
            'selling_price' => $price,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    private function salePayload(Product $product, float $paidAmount = 20, array $overrides = []): array
    {
        // Fully-paid by bank transfer — walk-in sales may not close
        // unpaid (customer_required), and CASH would demand a register.
        return [
            'customer_id' => null,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'BANK_TRANSFER',
                'amount' => $paidAmount,
                'date' => now()->toDateString(),
            ],
            ...$overrides,
        ];
    }

    // ── SEC-001 ─────────────────────────────────────────────────────

    public function test_cashier_cannot_sell_below_catalog_price(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $payload = $this->salePayload($product);
        $payload['items'][0]['unit_price'] = 5; // catalog is 100

        $this->actingAs($cashier)
            ->postJson('/api/sales', $payload)
            ->assertStatus(403)
            ->assertJsonPath('pricing_override_required', true);
    }

    public function test_price_override_permission_allows_below_catalog_price(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $manager = $this->makeUser($company, 'manager', ['sales.view', 'sales.create', 'sales.price_override']);

        $payload = $this->salePayload($product, 10);
        $payload['items'][0]['unit_price'] = 5;

        $this->actingAs($manager)
            ->postJson('/api/sales', $payload)
            ->assertStatus(201);
    }

    public function test_catalog_price_sale_succeeds_without_override(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $payload = $this->salePayload($product, 200);
        $payload['items'][0]['unit_price'] = 100;

        $this->actingAs($cashier)
            ->postJson('/api/sales', $payload)
            ->assertStatus(201);
    }

    public function test_line_discount_above_company_cap_requires_permission(): void
    {
        [, $company] = $this->setupCompanyScope(['pos_max_discount_percent' => 10]);
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $payload = $this->salePayload($product);
        $payload['items'][0]['unit_price'] = 100;
        $payload['items'][0]['discount_type'] = 'PERCENTAGE';
        $payload['items'][0]['discount_value'] = 50;

        $this->actingAs($cashier)
            ->postJson('/api/sales', $payload)
            ->assertStatus(403)
            ->assertJsonPath('pricing_override_required', true);
    }

    public function test_discount_override_permission_allows_above_cap(): void
    {
        [, $company] = $this->setupCompanyScope(['pos_max_discount_percent' => 10]);
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $manager = $this->makeUser($company, 'manager', ['sales.view', 'sales.create', 'sales.discount_override']);

        $payload = $this->salePayload($product, 100);
        $payload['items'][0]['unit_price'] = 100;
        $payload['items'][0]['discount_type'] = 'PERCENTAGE';
        $payload['items'][0]['discount_value'] = 50;

        $this->actingAs($manager)
            ->postJson('/api/sales', $payload)
            ->assertStatus(201);
    }

    public function test_invoice_discount_above_cap_requires_permission(): void
    {
        [, $company] = $this->setupCompanyScope(['pos_max_discount_percent' => 10]);
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create']);

        $payload = $this->salePayload($product);
        $payload['items'][0]['unit_price'] = 100;
        $payload['invoice_discount_type'] = 'PERCENTAGE';
        $payload['invoice_discount_value'] = 50;

        $this->actingAs($cashier)
            ->postJson('/api/sales', $payload)
            ->assertStatus(403);
    }

    public function test_quotation_below_catalog_requires_override(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'quotations.create']);

        $this->actingAs($cashier)->postJson('/api/quotations', [
            'customer_id' => null,
            'quote_date' => now()->toDateString(),
            'valid_until' => now()->addMonth()->toDateString(),
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10, // catalog 100
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(403)->assertJsonPath('pricing_override_required', true);
    }

    public function test_proforma_below_catalog_requires_override(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, cost: 5, price: 100);
        $cashier = $this->makeUser($company, 'cashier', ['sales.view', 'sales.create', 'proforma.create']);

        $this->actingAs($cashier)->postJson('/api/proformas', [
            'customer_id' => null,
            'proforma_date' => now()->toDateString(),
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(403)->assertJsonPath('pricing_override_required', true);
    }

    // ── SEC-002 ─────────────────────────────────────────────────────

    public function test_employee_pii_is_encrypted_at_rest(): void
    {
        [, $company] = $this->setupCompanyScope();
        $employee = Employee::create([
            'company_id' => $company->id,
            'employee_number' => 'EMP-' . uniqid(),
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane-' . uniqid() . '@test.com',
            'job_title' => 'Tester',
            'salary_1' => 5000,
            'currency_1' => 'USD',
            'status' => 'active',
            'national_id' => 'ID-123456789',
            'bank_account' => 'ACCT-998877',
            'tax_id' => 'TAX-5566',
        ]);

        $raw = DB::table('employees')->where('id', $employee->id)->first();
        $this->assertNotSame('ID-123456789', $raw->national_id);
        $this->assertNotSame('ACCT-998877', $raw->bank_account);
        $this->assertNotSame('TAX-5566', $raw->tax_id);
        $this->assertStringNotContainsString('ID-123456789', json_encode($raw));

        $this->assertSame('ID-123456789', $employee->fresh()->national_id);
        $this->assertSame('ACCT-998877', $employee->fresh()->bank_account);
        $this->assertSame('TAX-5566', $employee->fresh()->tax_id);
    }

    public function test_supplier_bank_account_is_encrypted_at_rest(): void
    {
        [, $company] = $this->setupCompanyScope();
        $supplier = Supplier::create([
            'company_id' => $company->id,
            'name' => 'Sup ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
            'bank_account' => 'SUP-ACCT-4321',
        ]);

        $raw = DB::table('suppliers')->where('id', $supplier->id)->value('bank_account');
        $this->assertNotSame('SUP-ACCT-4321', $raw);
        $this->assertSame('SUP-ACCT-4321', $supplier->fresh()->bank_account);
    }

    // ── SEC-006 ─────────────────────────────────────────────────────

    private function makeEmployeeUser(Company $company, Branch $branch): User
    {
        $user = User::factory()->create(['role' => 'employee']);
        $user->branches()->attach($branch); // scope: employees are branch-granted
        Employee::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'user_id' => $user->id,
            'employee_number' => 'EMP-' . uniqid(),
            'first_name' => 'Emp',
            'last_name' => 'User',
            'email' => 'emp-' . uniqid() . '@test.com',
            'job_title' => 'Staff',
            'salary_1' => 3000,
            'currency_1' => 'USD',
            'status' => 'active',
        ]);

        return $user;
    }

    public function test_web_punch_rejects_biometric_verification_claims(): void
    {
        [, $company] = $this->setupCompanyScope();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        $user = $this->makeEmployeeUser($company, $branch);

        $this->actingAs($user)->postJson('/api/self/attendance/clock-in', [
            'timezone' => 'UTC',
            'verification_method' => 'FINGERPRINT',
        ])->assertStatus(422);
    }

    public function test_geofence_required_refuses_missing_coordinates(): void
    {
        [, $company] = $this->setupCompanyScope(['attendance_geofence_required' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        AttendanceLocation::create([
            'company_id' => $company->id,
            'name' => 'Office',
            'latitude' => -1.2921,
            'longitude' => 36.8219,
            'geofence_radius_meters' => 200,
            'is_active' => true,
        ]);
        $user = $this->makeEmployeeUser($company, $branch);

        $this->actingAs($user)->postJson('/api/self/attendance/clock-in', [
            'timezone' => 'UTC',
        ])->assertStatus(422);
    }

    public function test_geofence_required_refuses_out_of_range_coordinates(): void
    {
        [, $company] = $this->setupCompanyScope(['attendance_geofence_required' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        AttendanceLocation::create([
            'company_id' => $company->id,
            'name' => 'Office',
            'latitude' => -1.2921,
            'longitude' => 36.8219,
            'geofence_radius_meters' => 100,
            'is_active' => true,
        ]);
        $user = $this->makeEmployeeUser($company, $branch);

        // ~800km away — the refusal is audited, not silently dropped.
        $this->actingAs($user)->postJson('/api/self/attendance/clock-in', [
            'timezone' => 'UTC',
            'latitude' => 40.7128,
            'longitude' => -74.0060,
        ])->assertStatus(422);
    }

    public function test_geofence_required_allows_inside_radius(): void
    {
        [, $company] = $this->setupCompanyScope(['attendance_geofence_required' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'HQ', 'is_active' => true]);
        AttendanceLocation::create([
            'company_id' => $company->id,
            'name' => 'Office',
            'latitude' => -1.2921,
            'longitude' => 36.8219,
            'geofence_radius_meters' => 1000,
            'is_active' => true,
        ]);
        $user = $this->makeEmployeeUser($company, $branch);

        $this->actingAs($user)->postJson('/api/self/attendance/clock-in', [
            'timezone' => 'UTC',
            'latitude' => -1.2921,
            'longitude' => 36.8219,
            'verification_method' => 'GPS',
        ])->assertStatus(201);
    }

    // ── SEC-004/009 ─────────────────────────────────────────────────

    public function test_registration_sets_email_verification_flag(): void
    {
        $password = 'Str0ng!Pass123';
        $email = 'owner-' . uniqid() . '@test.com';
        $this->postJson('/superadmin/api/register', [
            'company_name' => 'Acme ' . uniqid(),
            'first_name' => 'Owner',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertStatus(201);

        $user = User::where('email', $email)->first();
        $this->assertNotNull($user);
        $this->assertTrue((bool) $user->email_verification_required);
        $this->assertNull($user->email_verified_at);
    }

    public function test_unverified_owner_is_api_locked_until_verified(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->forceFill([
            'email_verification_required' => true,
            'email_verified_at' => null, // factories pre-verify — this row simulates a fresh signup
        ])->save();
        $company = Company::create(['name' => 'C', 'is_active' => true]);
        $user->companies()->attach($company);

        $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id])
            ->getJson('/api/customers')
            ->assertStatus(403)
            ->assertJsonPath('code', 'email_unverified');

        $this->actingAs($user)->getJson('/api/user')->assertOk();
    }

    public function test_duplicate_registration_returns_same_response_as_success(): void
    {
        $existing = User::factory()->create(['email' => 'dup@test.com', 'username' => 'dupuser']);

        $password = 'Str0ng!Pass123';
        $res = $this->postJson('/superadmin/api/register', [
            'company_name' => 'Dup ' . uniqid(),
            'first_name' => 'X',
            'email' => 'dup@test.com',
            'password' => $password,
            'password_confirmation' => $password,
        ]);

        $res->assertStatus(201);
        $this->assertSame('Business registered — check your email to verify your address!', $res->json('message'));
        // Nothing provisioned for the duplicate.
        $this->assertSame(1, User::where('email', 'dup@test.com')->count());
    }

    public function test_daily_registration_cap(): void
    {
        $password = 'Str0ng!Pass123';
        $payload = fn () => [
            'company_name' => 'C ' . uniqid(),
            'first_name' => 'O',
            'email' => 'o-' . uniqid() . '@test.com',
            'password' => $password,
            'password_confirmation' => $password,
        ];

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/superadmin/api/register', $payload())->assertStatus(201);
        }

        $this->postJson('/superadmin/api/register', $payload())->assertStatus(429);
    }
}
