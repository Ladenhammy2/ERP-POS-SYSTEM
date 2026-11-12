<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Expense;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\Product;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * F5 remediation — checkout/document idempotency.
 *
 * Every creating endpoint accepts a client_request_id and holds a
 * UNIQUE (company_id, client_request_id) index. A replayed submission —
 * double-click, network retry, resent POST — returns the row the first
 * request created instead of minting a second document, deducting stock
 * twice, or posting a second journal.
 */
class IdempotencyTest extends TestCase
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

    private function makeTrackedProduct(Company $company, float $stock = 10): Product
    {
        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Tracked Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => $stock,
            'reserved_quantity' => 0,
            'available_quantity' => $stock,
        ]);

        return $product;
    }

    private function salePayload(Product $product, ?string $key = null, array $overrides = []): array
    {
        return array_merge([
            'client_request_id' => $key,
            'customer_id' => null,
            'sale_date' => '2026-10-28',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'CASH',
                'amount' => 20,
                'date' => '2026-10-28',
            ],
        ], $overrides);
    }

    public function test_replayed_checkout_returns_same_sale_and_deducts_stock_once(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        $key = 'chk-' . uniqid();
        $first = $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, $key));
        $first->assertStatus(201);
        $this->assertFalse((bool) $first->json('replayed'));

        $second = $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, $key));
        $second->assertStatus(201);
        $this->assertTrue((bool) $second->json('replayed'));

        // One sale, one invoice, one inline payment — stock deducted once.
        $this->assertSame(1, Sale::count());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, SalePayment::count());

        $stock = MasterProductStock::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(8.0, (float) $stock->quantity);
    }

    public function test_distinct_request_ids_create_distinct_sales(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, 'key-a-' . uniqid()))->assertStatus(201);
        $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, 'key-b-' . uniqid()))->assertStatus(201);

        $this->assertSame(2, Sale::count());
        $stock = MasterProductStock::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(6.0, (float) $stock->quantity);
    }

    public function test_replayed_sale_payment_records_once(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        // Completed sale on credit (payment disabled → balance due) —
        // credit needs an owned receivable, walk-ins are hard-rejected.
        $customer = \App\Models\POSbot\Customer::create([
            'company_id' => $company->id,
            'name' => 'Credit Customer',
            'credit_limit' => 1000000,
            'is_active' => true,
        ]);
        $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, 'sale-' . uniqid(), [
            'customer_id' => $customer->id,
            'payment' => ['enabled' => false],
        ]))->assertStatus(201);
        $sale = Sale::firstOrFail();
        $this->assertSame('UNPAID', $sale->payment_status);

        $key = 'pay-' . uniqid();
        $payload = [
            'client_request_id' => $key,
            'payment_date' => '2026-10-28',
            'amount' => 20,
            'payment_method' => 'CASH',
        ];

        $first = $this->actingAs($user)->postJson("/api/sales/{$sale->id}/payments", $payload);
        $first->assertStatus(201);

        $second = $this->actingAs($user)->postJson("/api/sales/{$sale->id}/payments", $payload);
        $second->assertStatus(201);

        $this->assertSame(1, SalePayment::count());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(20.0, (float) $sale->fresh()->amount_paid);
    }

    public function test_replayed_register_movement_records_once(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $register = PosRegister::create([
            'company_id' => $company->id,
            'register_no' => 'REG-TEST-1',
            'user_id' => $user->id,
            'status' => 'OPEN',
            'opened_at' => now(),
            'branch_id' => null,
            'opening_float' => 100,
            'created_by' => $user->id,
        ]);

        $payload = [
            'client_request_id' => 'mov-' . uniqid(),
            'type' => 'PAYIN',
            'amount' => 50,
            'reason' => 'Float top-up',
        ];

        $first = $this->actingAs($user)->postJson("/api/pos-registers/{$register->id}/movements", $payload);
        $first->assertStatus(201);

        $second = $this->actingAs($user)->postJson("/api/pos-registers/{$register->id}/movements", $payload);
        $second->assertStatus(201);

        $this->assertSame(1, PosRegisterMovement::count());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_replayed_quotation_creates_one_document(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        $payload = [
            'client_request_id' => 'qt-' . uniqid(),
            'customer_id' => null,
            'quote_date' => '2026-10-28',
            'valid_until' => '2026-11-28',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 3,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ];

        $first = $this->actingAs($user)->postJson('/api/quotations', $payload);
        $first->assertStatus(201);

        $second = $this->actingAs($user)->postJson('/api/quotations', $payload);
        $second->assertStatus(201);

        $this->assertSame(1, Quotation::count());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_replayed_expense_creates_one_document(): void
    {
        [$user] = $this->setupCompanyScope();

        $payload = [
            'client_request_id' => 'exp-' . uniqid(),
            'expense_date' => '2026-10-28',
            'description' => 'Office supplies',
            'amount' => 45,
            'status' => 'DRAFT',
        ];

        $first = $this->actingAs($user)->postJson('/api/expenses', $payload);
        $first->assertStatus(201);

        $second = $this->actingAs($user)->postJson('/api/expenses', $payload);
        $second->assertStatus(201);

        $this->assertSame(1, Expense::count());
    }

    public function test_replayed_sales_return_creates_one_return(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, 'sale-' . uniqid()))
            ->assertStatus(201);
        $sale = Sale::firstOrFail();
        $saleItem = $sale->items()->firstOrFail();

        $payload = [
            'client_request_id' => 'ret-' . uniqid(),
            'sale_id' => $sale->id,
            'return_date' => '2026-10-28',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 1,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ];

        $first = $this->actingAs($user)->postJson('/api/sales-returns', $payload);
        $first->assertStatus(201);

        $second = $this->actingAs($user)->postJson('/api/sales-returns', $payload);
        $second->assertStatus(201);

        $this->assertSame(1, SalesReturn::count());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));

        // Stock restored exactly once: 10 − 2 sold + 1 returned = 9.
        $stock = MasterProductStock::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(9.0, (float) $stock->quantity);
    }

    public function test_malformed_client_request_id_is_rejected(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        $response = $this->actingAs($user)->postJson('/api/sales',
            $this->salePayload($product, 'bad key with spaces!!'));

        $response->assertStatus(422);
        $this->assertSame(0, Sale::count());
    }

    public function test_same_request_id_in_different_company_does_not_collide(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        // Second tenant with its own user + product.
        $company2 = Company::create([
            'name' => 'Other Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user2 = User::factory()->create(['role' => 'admin']);
        $user2->companies()->attach($company2);
        $product2 = $this->makeTrackedProduct($company2, 10);

        $sharedKey = 'shared-key-123';

        $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, $sharedKey))
            ->assertStatus(201);

        Session::put('current_company_id', $company2->id);
        $this->actingAs($user2)->postJson('/api/sales', $this->salePayload($product2, $sharedKey))
            ->assertStatus(201);

        // Each company owns exactly one sale — the composite unique index
        // scopes the key per tenant.
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('company_id', $company->id)->count());
        $this->assertSame(1, Sale::withoutGlobalScopes()->where('company_id', $company2->id)->count());
    }

    public function test_completing_sale_twice_rejects_the_replay(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeTrackedProduct($company, 10);

        // Draft sale — no stock deducted yet. Completing it mints an
        // unpaid COMPLETED sale, so it needs a credit-bearing customer.
        $customer = \App\Models\POSbot\Customer::create([
            'company_id' => $company->id,
            'name' => 'Credit Customer',
            'credit_limit' => 1000000,
            'is_active' => true,
        ]);
        $this->actingAs($user)->postJson('/api/sales', $this->salePayload($product, 'sale-' . uniqid(), [
            'customer_id' => $customer->id,
            'status' => 'DRAFT',
            'payment' => ['enabled' => false],
        ]))->assertStatus(201);
        $sale = Sale::firstOrFail();

        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/complete")->assertStatus(200);

        // Sequential replay — the same rejection a concurrent loser gets
        // after StateLock re-reads the row under FOR UPDATE.
        $second = $this->actingAs($user)->postJson("/api/sales/{$sale->id}/complete");
        $second->assertStatus(422);

        $stock = MasterProductStock::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(8.0, (float) $stock->quantity);
    }
}
