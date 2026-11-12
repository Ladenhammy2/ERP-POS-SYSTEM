<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class SaleChangeReturnTest extends TestCase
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

    private function createProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Service Item',
            'sku' => 'SVC-001',
            'type' => 'service',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => false,
            'is_active' => true,
        ]);
    }

    private function salePayload(Product $product, array $payment): array
    {
        return [
            'customer_id' => Customer::create([
                'company_id' => $product->company_id,
                'name' => 'Customer ' . uniqid(),
                'code' => 'CUST-' . uniqid(),
                'is_active' => true,
            ])->id,
            'sale_date' => '2026-09-15',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 5,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => $payment,
        ];
    }

    public function test_cash_overpayment_records_change_and_caps_applied_amount(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);

        $response = $this->actingAs($user)->post('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 100,
            'date' => '2026-09-15',
        ]));

        $response->assertStatus(201);

        $sale = Sale::query()->firstOrFail();
        $payment = SalePayment::query()->firstOrFail();

        // grand total = 50, tendered = 100, change = 50
        $this->assertSame(50.0, (float) $payment->amount);
        $this->assertSame(100.0, (float) $payment->tendered_amount);
        $this->assertSame(50.0, (float) $payment->change_given);
        $this->assertSame(50.0, (float) $sale->amount_paid);
        $this->assertSame(0.0, (float) $sale->balance_due);
        $this->assertSame('PAID', $sale->payment_status);
    }

    public function test_non_cash_overpayment_is_rejected(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);

        $response = $this->actingAs($user)->post('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'BANK_TRANSFER',
            'amount' => 100,
            'date' => '2026-09-15',
        ]));

        $response->assertStatus(422);
        $this->assertSame(0, Sale::query()->count());
        $this->assertSame(0, SalePayment::query()->count());
    }

    public function test_partial_cash_payment_records_no_change(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);

        $response = $this->actingAs($user)->post('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 30,
            'date' => '2026-09-15',
        ]));

        $response->assertStatus(201);

        $sale = Sale::query()->firstOrFail();
        $payment = SalePayment::query()->firstOrFail();

        $this->assertSame(30.0, (float) $payment->amount);
        $this->assertSame(30.0, (float) $payment->tendered_amount);
        $this->assertSame(0.0, (float) $payment->change_given);
        $this->assertSame(30.0, (float) $sale->amount_paid);
        $this->assertSame(20.0, (float) $sale->balance_due);
        $this->assertSame('PARTIALLY_PAID', $sale->payment_status);
    }

    public function test_standalone_cash_payment_records_change_against_balance(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);

        // Create a completed sale paid partially (30 of 50 due)
        $this->actingAs($user)->post('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 30,
            'date' => '2026-09-15',
        ]))->assertStatus(201);

        $sale = Sale::query()->firstOrFail();

        // Customer settles the 20 balance with a 50 note → 30 change
        $response = $this->actingAs($user)->post("/api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-09-15',
            'amount' => 50,
            'payment_method' => 'CASH',
        ]);

        $response->assertStatus(201);

        $payment = $response->json('data');
        $this->assertSame(20.0, (float) $payment['amount']);
        $this->assertSame(50.0, (float) $payment['tendered_amount']);
        $this->assertSame(30.0, (float) $payment['change_given']);
        $this->assertSame(30.0, (float) $response->json('summary.change_given'));

        $sale->refresh();
        $this->assertSame(50.0, (float) $sale->amount_paid);
        $this->assertSame(0.0, (float) $sale->balance_due);
        $this->assertSame('PAID', $sale->payment_status);
    }

    public function test_standalone_non_cash_payment_over_balance_is_rejected(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company);

        $this->actingAs($user)->post('/api/sales', $this->salePayload($product, [
            'enabled' => true,
            'method' => 'CASH',
            'amount' => 30,
            'date' => '2026-09-15',
        ]))->assertStatus(201);

        $sale = Sale::query()->firstOrFail();

        $response = $this->actingAs($user)->post("/api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-09-15',
            'amount' => 50,
            'payment_method' => 'MOBILE_MONEY',
        ]);

        $response->assertStatus(422);
    }
}
