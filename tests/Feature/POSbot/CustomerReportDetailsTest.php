<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Customer Details report — the per-customer sales roll-up. Customers
 * without any sale must still list (zero-valued), never crash the
 * endpoint: a single no-sales customer used to 500 the whole table.
 */
class CustomerReportDetailsTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    private function makeCustomer(Company $company, string $name): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => $name,
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);
    }

    public function test_details_lists_customers_with_and_without_sales(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $buyer = $this->makeCustomer($company, 'Buyer');
        $this->makeCustomer($company, 'Idle');
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Widget', 'sku' => 'SKU-1', 'type' => 'service',
            'cost_price' => 5, 'selling_price' => 10, 'track_stock' => false, 'is_active' => true,
        ]);

        $this->actingAs($admin)->postJson('/api/sales', [
            'customer_id' => $buyer->id,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id, 'quantity' => 3, 'unit_price' => 10,
                'discount_type' => 'NONE', 'discount_value' => 0, 'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => true, 'method' => 'BANK_TRANSFER', 'amount' => 10, 'date' => now()->toDateString()],
        ])->assertStatus(201);

        $response = $this->actingAs($admin)->getJson('/api/customer-reports/details?sort=name&dir=asc');
        $response->assertStatus(200)->assertJsonPath('total', 2);

        $rows = collect($response->json('data'))->keyBy('name');

        $this->assertSame(1, $rows['Buyer']['total_orders']);
        $this->assertEqualsWithDelta(30.0, $rows['Buyer']['total_revenue'], 0.0001);
        $this->assertEqualsWithDelta(20.0, $rows['Buyer']['total_outstanding'], 0.0001);
        $this->assertSame(now()->toDateString(), substr((string) $rows['Buyer']['last_order_date'], 0, 10));

        $this->assertSame(0, $rows['Idle']['total_orders']);
        $this->assertEqualsWithDelta(0.0, $rows['Idle']['total_revenue'], 0.0001);
        $this->assertNull($rows['Idle']['last_order_date']);
    }
}
