<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * X2 — sale payment mutations must leave a non-repudiable audit trail.
 *
 * Every POST/PUT/DELETE on /api/sales/{sale}/payments writes an audit row
 * inside the same transaction carrying the full payment snapshot + the sale
 * it belongs to — recording and deleting a cash payment can no longer move
 * money silently. Update/delete also serialize on a sale row lock so a
 * failed recalc or journal void rolls the mutation back together.
 */
class SalePaymentAuditTest extends TestCase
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
            'opening_balance' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * A COMPLETED sale carrying balance_due = grand_total (the customer's
     * credit limit allows the due).
     */
    private function makeDueSale(User $user, Product $product, Customer $customer): Sale
    {
        $response = $this->actingAs($user)->postJson('/api/sales', [
            'customer_id' => $customer->id,
            'sale_date' => '2026-10-28',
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
        ]);

        $response->assertStatus(201);

        return Sale::findOrFail($response->json('data.id'));
    }

    private function paymentPayload(float $amount, array $overrides = []): array
    {
        return array_merge([
            'payment_date' => '2026-10-28',
            'amount' => $amount,
            'payment_method' => 'BANK_TRANSFER',
        ], $overrides);
    }

    public function test_recording_a_payment_writes_an_audit_row(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->makeDueSale($user, $this->makeProduct($company), $this->makeCustomer($company));

        $response = $this->actingAs($user)
            ->postJson("/api/sales/{$sale->id}/payments", $this->paymentPayload(10));

        $response->assertStatus(201);
        $payment = SalePayment::findOrFail($response->json('data.id'));

        $audit = AuditLog::where('action', 'payment_recorded')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame('sales', $audit->module);
        $this->assertSame('SalePayment', $audit->subject_type);
        $this->assertSame($payment->id, $audit->subject_id);
        $this->assertSame($payment->payment_no, $audit->subject_name);
        $this->assertSame($user->id, $audit->user_id);
        $this->assertEquals(10.0, (float) $audit->new_values['amount']);
        $this->assertSame($sale->invoice_no, $audit->new_values['invoice_no']);
        $this->assertSame($sale->id, $audit->new_values['sale_id']);
    }

    public function test_updating_a_payment_writes_before_and_after_amounts(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->makeDueSale($user, $this->makeProduct($company), $this->makeCustomer($company));

        $this->actingAs($user)
            ->postJson("/api/sales/{$sale->id}/payments", $this->paymentPayload(10))
            ->assertStatus(201);
        $payment = SalePayment::first();

        $response = $this->actingAs($user)
            ->putJson("/api/sales/{$sale->id}/payments/{$payment->id}", $this->paymentPayload(15));

        $response->assertStatus(200);

        $audit = AuditLog::where('action', 'payment_updated')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($payment->id, $audit->subject_id);
        $this->assertEquals(10.0, (float) $audit->old_values['amount']);
        $this->assertEquals(15.0, (float) $audit->new_values['amount']);
        $this->assertEquals(15.0, (float) $payment->fresh()->amount);
    }

    public function test_deleting_a_payment_restores_balance_and_logs_the_snapshot(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->makeDueSale($user, $this->makeProduct($company), $this->makeCustomer($company));

        $this->actingAs($user)
            ->postJson("/api/sales/{$sale->id}/payments", $this->paymentPayload(10))
            ->assertStatus(201);
        $payment = SalePayment::first();
        $paymentNo = $payment->payment_no;

        $response = $this->actingAs($user)
            ->deleteJson("/api/sales/{$sale->id}/payments/{$payment->id}");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('sale_payments', ['id' => $payment->id]);
        $this->assertEquals(20.0, (float) $sale->fresh()->balance_due);

        $audit = AuditLog::where('action', 'payment_deleted')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertSame($paymentNo, $audit->subject_name);
        $this->assertEquals(10.0, (float) $audit->old_values['amount']);
        $this->assertSame('BANK_TRANSFER', $audit->old_values['payment_method']);
    }

    public function test_replayed_payment_request_does_not_duplicate_the_audit_row(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $sale = $this->makeDueSale($user, $this->makeProduct($company), $this->makeCustomer($company));
        $payload = $this->paymentPayload(10, ['client_request_id' => 'replay-me-1']);

        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/payments", $payload)->assertStatus(201);
        $replay = $this->actingAs($user)->postJson("/api/sales/{$sale->id}/payments", $payload);
        $replay->assertStatus(201); // replay returns the existing payment

        $this->assertSame(1, SalePayment::count());
        $this->assertSame(1, AuditLog::where('action', 'payment_recorded')->count());
    }
}
