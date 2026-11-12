<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class SaleStockConcurrencyTest extends TestCase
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

    private function createTrackedProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Last Unit Product',
            'sku' => 'LAST-001',
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function salePayload(Product $product): array
    {
        return [
            'customer_id' => Customer::create([
                'company_id' => $product->company_id,
                'name' => 'Customer ' . uniqid(),
                'code' => 'CUST-' . uniqid(),
                'is_active' => true,
            ])->id,
            'sale_date' => '2026-09-25',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 1,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ];
    }

    /**
     * Two checkouts racing for the last unit: the first wins, the second
     * gets a clean 422 and nothing is written — no oversell, no partial
     * sale, stock never drops below zero.
     */
    public function test_last_unit_can_only_be_sold_once(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 1,
            'reserved_quantity' => 0,
            'available_quantity' => 1,
        ]);

        $first = $this->actingAs($user)->post('/api/sales', $this->salePayload($product));
        $first->assertStatus(201);

        $second = $this->actingAs($user)->post('/api/sales', $this->salePayload($product));
        $second->assertStatus(422);
        $this->assertStringContainsString("Insufficient stock for product {$product->name}", $second->json('message'));

        // Exactly one sale exists; stock is 0, not negative.
        $this->assertSame(1, Sale::count());
        $stock = MasterProductStock::withoutGlobalScope('branch')->firstOrFail();
        $this->assertSame(0.0, (float) $stock->quantity);
        $this->assertSame(0.0, (float) $stock->available_quantity);
    }

    /**
     * The guarded decrement itself: the second call must affect 0 rows
     * (return false) and leave the stored quantity untouched — this is the
     * WHERE quantity >= qty guard that serializes concurrent checkouts.
     */
    public function test_guarded_decrement_is_atomic_and_refuses_oversell(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company);

        $stock = MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 1,
            'reserved_quantity' => 0,
            'available_quantity' => 1,
        ]);

        $this->assertTrue($stock->subtractQuantityIfAvailable(1));
        $this->assertSame(0.0, (float) $stock->quantity);
        $this->assertSame(0.0, (float) $stock->available_quantity);

        // Loser of the race — returns false, writes nothing.
        $this->assertFalse($stock->subtractQuantityIfAvailable(0.5));
        $this->assertSame(0.0, (float) $stock->fresh()->quantity);
    }

    public function test_batch_guarded_decrement_refuses_oversell(): void
    {
        [, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company);

        $batch = ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'B-1',
            'initial_quantity' => 1,
            'current_quantity' => 1,
            'unit_cost' => 5,
        ]);

        $this->assertTrue($batch->subtractQuantityIfAvailable(1));
        $this->assertSame(0.0, (float) $batch->current_quantity);
        $this->assertFalse($batch->subtractQuantityIfAvailable(1));
        $this->assertSame(0.0, (float) $batch->fresh()->current_quantity);
    }
}
