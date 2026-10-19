<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * X7 — client-controlled dates rewrite daily reports, register Z-reports,
 * and accounting periods. Past dates now require `sales.backdate`
 * (sales.manage / admin satisfy it); today and future are always allowed.
 */
class SaleBackdateTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $admin->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$admin, $company];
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

    private function makeProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'service',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    private function makeCustomer(Company $company): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'credit_limit' => 100000,
            'is_active' => true,
        ]);
    }

    private function salePayload(Product $product, string $saleDate): array
    {
        return [
            'sale_date' => $saleDate,
            'price_type' => 'retail',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ];
    }

    public function test_cashier_cannot_create_a_backdated_sale(): void
    {
        [, $company] = $this->setupCompanyScope();
        $cashier = $this->makeUser($company, 'cashier', ['sales.create', 'sales.view']);
        $product = $this->makeProduct($company);

        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, now()->subDays(3)->toDateString()));

        $response->assertStatus(422);
        $this->assertTrue((bool) $response->json('backdate_denied'));
        $this->assertSame(0, Sale::count());
    }

    public function test_cashier_can_create_a_sale_dated_today(): void
    {
        [, $company] = $this->setupCompanyScope();
        $cashier = $this->makeUser($company, 'cashier', ['sales.create', 'sales.view']);
        $product = $this->makeProduct($company);

        $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, now()->toDateString()))
            ->assertStatus(201);
    }

    public function test_backdate_permission_allows_past_sale_date(): void
    {
        [, $company] = $this->setupCompanyScope();
        $manager = $this->makeUser($company, 'manager', ['sales.create', 'sales.view', 'sales.backdate']);
        $product = $this->makeProduct($company);

        $this->actingAs($manager)->postJson('/api/sales',
            $this->salePayload($product, now()->subDays(3)->toDateString()))
            ->assertStatus(201);
    }

    public function test_backdated_inline_payment_is_rejected(): void
    {
        [, $company] = $this->setupCompanyScope();
        $cashier = $this->makeUser($company, 'cashier', ['sales.create', 'sales.view']);
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company);

        $response = $this->actingAs($cashier)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'BANK_TRANSFER',
                'amount' => 10,
                'date' => now()->subDays(2)->toDateString(),
            ],
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, Sale::count());
        $this->assertSame(0, SalePayment::count());
    }

    public function test_backdated_standalone_payment_is_rejected(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cashier = $this->makeUser($company, 'cashier', ['sales.payment', 'sales.view']);
        $product = $this->makeProduct($company);
        $customer = $this->makeCustomer($company);

        // Admin creates the due sale — admin bypasses the backdate gate.
        $saleId = $this->actingAs($admin)->postJson('/api/sales', [
            'customer_id' => $customer->id,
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
            'payment' => ['enabled' => false],
        ])->assertStatus(201)->json('data.id');

        $response = $this->actingAs($cashier)
            ->postJson("/api/sales/{$saleId}/payments", [
                'payment_date' => now()->subDays(5)->toDateString(),
                'amount' => 10,
                'payment_method' => 'BANK_TRANSFER',
            ]);

        $response->assertStatus(422);
        $this->assertSame(0, SalePayment::count());
    }
}
