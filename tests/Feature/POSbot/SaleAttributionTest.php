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
 * X5 — attribution spoofing: `sales_person_id` and `collected_by` used to
 * accept any company user, letting a cashier hang a sale or a collected
 * payment on a colleague (commission fraud / drawer blame-shifting).
 *
 * Non-managers can only attribute to themselves; `sales.manage` holders
 * retain the ability to record for another user.
 */
class SaleAttributionTest extends TestCase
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

    private function makeCashier(Company $company): User
    {
        $role = Role::create(['name' => 'Cashier', 'code' => 'cashier', 'status' => 'active']);
        foreach (['sales.view', 'sales.create', 'sales.edit', 'sales.payment'] as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(
                    ['code' => $code],
                    ['name' => $code, 'status' => 'active']
                )
            );
        }

        $cashier = User::factory()->create(['role' => 'cashier']);
        $cashier->companies()->attach($company);

        return $cashier;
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

    private function salePayload(Product $product, ?int $salesPersonId = null): array
    {
        return [
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'DRAFT',
            'sales_person_id' => $salesPersonId,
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

    public function test_cashier_cannot_attribute_sale_to_another_user(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cashier = $this->makeCashier($company);
        $product = $this->makeProduct($company);

        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $admin->id));

        $response->assertStatus(403);
        $this->assertSame(0, Sale::count());
    }

    public function test_cashier_can_attribute_sale_to_themselves(): void
    {
        [, $company] = $this->setupCompanyScope();
        $cashier = $this->makeCashier($company);
        $product = $this->makeProduct($company);

        $response = $this->actingAs($cashier)->postJson('/api/sales',
            $this->salePayload($product, $cashier->id));

        $response->assertStatus(201);
        $this->assertSame($cashier->id, Sale::first()->sales_person_id);
    }

    public function test_manager_can_attribute_sale_to_another_user(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cashier = $this->makeCashier($company);
        $product = $this->makeProduct($company);

        $response = $this->actingAs($admin)->postJson('/api/sales',
            $this->salePayload($product, $cashier->id));

        $response->assertStatus(201);
        $this->assertSame($cashier->id, Sale::first()->sales_person_id);
    }

    public function test_cashier_cannot_reattribute_sale_on_update(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cashier = $this->makeCashier($company);
        $product = $this->makeProduct($company);

        $saleId = $this->actingAs($cashier)
            ->postJson('/api/sales', $this->salePayload($product, null))
            ->assertStatus(201)
            ->json('data.id');

        $response = $this->actingAs($cashier)->putJson("/api/sales/{$saleId}",
            $this->salePayload($product, $admin->id));

        $response->assertStatus(403);
        $this->assertNull(Sale::find($saleId)->sales_person_id);
    }

    public function test_cashier_cannot_attribute_payment_to_another_collector(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cashier = $this->makeCashier($company);
        $product = $this->makeProduct($company);

        $customer = Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'credit_limit' => 100000,
            'is_active' => true,
        ]);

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
                'payment_date' => now()->toDateString(),
                'amount' => 10,
                'payment_method' => 'BANK_TRANSFER',
                'collected_by' => $admin->id,
            ]);

        $response->assertStatus(403);
        $this->assertSame(0, SalePayment::count());
    }

    public function test_cashier_collecting_for_self_is_still_allowed(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $cashier = $this->makeCashier($company);
        $product = $this->makeProduct($company);

        $customer = Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'credit_limit' => 100000,
            'is_active' => true,
        ]);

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
                'payment_date' => now()->toDateString(),
                'amount' => 10,
                'payment_method' => 'BANK_TRANSFER',
                'collected_by' => $cashier->id,
            ]);

        $response->assertStatus(201);
        $this->assertSame($cashier->id, SalePayment::first()->collected_by);
    }
}
