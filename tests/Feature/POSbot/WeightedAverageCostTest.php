<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\Supplier;
use App\Models\User;
use App\Services\POSbot\WeightedAverageCostService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class WeightedAverageCostTest extends TestCase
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

    private function createProduct(Company $company, float $costPrice = 5): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Test Product',
            'sku' => 'TST-' . uniqid(),
            'type' => 'physical',
            'cost_price' => $costPrice,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function makeCustomer(Company $company): int
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ])->id;
    }

    private function createSupplier(Company $company): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Test Supplier',
            'code' => 'SP-' . uniqid(),
            'is_active' => true,
        ]);
    }

    public function test_apply_receipt_calculates_wac_correctly(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 0);

        // Start with zero stock
        $stock = MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 0,
            'reserved_quantity' => 0,
            'available_quantity' => 0,
        ]);

        $service = app(WeightedAverageCostService::class);

        // First receipt: 100 units @ $5 (zero existing stock → WAC = 5.0)
        $wac1 = $service->applyReceipt($product->id, 100, 5.0);
        $this->assertEqualsWithDelta(5.0, $wac1, 0.01, 'First receipt WAC should be 5.0');

        // Update stock qty to reflect the receipt
        $stock->quantity = 100;
        $stock->save();

        // Second receipt: 100 units @ $7
        // WAC = (100 * 5 + 100 * 7) / 200 = (500 + 700) / 200 = 6.0
        $wac2 = $service->applyReceipt($product->id, 100, 7.0);
        $this->assertEqualsWithDelta(6.0, $wac2, 0.01, 'WAC after second receipt should be 6.0');

        // Verify the product's WAC was saved
        $product->refresh();
        $this->assertEqualsWithDelta(6.0, (float) $product->weighted_average_cost, 0.01);
    }

    public function test_apply_receipt_with_zero_stock_uses_new_cost(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 0);

        // No existing stock
        $service = app(WeightedAverageCostService::class);

        $wac = $service->applyReceipt($product->id, 50, 12.50);
        $this->assertEqualsWithDelta(12.50, $wac, 0.01, 'WAC with zero stock should be the receipt cost');
    }

    public function test_reverse_receipt_reverses_wac_correctly(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 0);

        $stock = MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 0,
            'reserved_quantity' => 0,
            'available_quantity' => 0,
        ]);

        $service = app(WeightedAverageCostService::class);

        // Receive 100 @ $5
        $service->applyReceipt($product->id, 100, 5.0);
        $stock->quantity = 100;
        $stock->save();

        // Receive 100 @ $7 → WAC = 6.0
        $service->applyReceipt($product->id, 100, 7.0);
        $stock->quantity = 200;
        $stock->save();

        $product->refresh();
        $this->assertEqualsWithDelta(6.0, (float) $product->weighted_average_cost, 0.01);

        // Now reverse the second receipt (delete GRN)
        // Stock was already subtracted (200 -> 100), so existingQty = 100 + 100 = 200
        // remainingQty = 200 - 100 = 100
        // totalValue = 200 * 6 = 1200, removedValue = 100 * 7 = 700
        // newWac = (1200 - 700) / 100 = 5.0
        $stock->quantity = 100; // simulate stock already reversed
        $stock->save();

        $reversedWac = $service->reverseReceipt($product->id, 100, 7.0);
        $this->assertEqualsWithDelta(5.0, $reversedWac, 0.01, 'WAC after reversal should be 5.0');
    }

    public function test_reverse_receipt_to_zero_stock_resets_wac(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 0);

        $stock = MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 0,
            'reserved_quantity' => 0,
            'available_quantity' => 0,
        ]);

        $service = app(WeightedAverageCostService::class);

        // Receive 100 @ $5
        $service->applyReceipt($product->id, 100, 5.0);
        $stock->quantity = 100;
        $stock->save();

        // Reverse the entire receipt
        $stock->quantity = 0;
        $stock->save();

        $reversedWac = $service->reverseReceipt($product->id, 100, 5.0);
        $this->assertEquals(0, $reversedWac, 'WAC should reset to 0 when all stock is removed');
    }

    public function test_recalculate_from_batches(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 0);

        // Create batches with different costs
        ProductBatch::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'batch_number' => 'BATCH-A',
            'initial_quantity' => 100,
            'current_quantity' => 80,
            'unit_cost' => 4.0,
            'status' => 'ACTIVE',
        ]);
        ProductBatch::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'batch_number' => 'BATCH-B',
            'initial_quantity' => 100,
            'current_quantity' => 20,
            'unit_cost' => 6.0,
            'status' => 'ACTIVE',
        ]);

        $service = app(WeightedAverageCostService::class);
        $wac = $service->recalculate($product->id);

        // WAC = (80 * 4 + 20 * 6) / (80 + 20) = (320 + 120) / 100 = 4.4
        $this->assertEqualsWithDelta(4.4, $wac, 0.01, 'Recalculated WAC should be 4.4');
    }

    public function test_sale_uses_wac_as_unit_cost(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 3.0);

        // Set WAC to a known value different from cost_price
        $product->weighted_average_cost = 8.50;
        $product->save();

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 100,
            'reserved_quantity' => 0,
            'available_quantity' => 100,
        ]);

        $response = $this->actingAs($user)->post('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => '2026-08-25',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 5,
                'unit_price' => 15,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ]);

        $response->assertStatus(201);

        $saleItem = SaleItem::where('product_id', $product->id)->first();
        $this->assertNotNull($saleItem);
        $this->assertEqualsWithDelta(8.50, (float) $saleItem->unit_cost, 0.01, 'Sale item unit_cost should use WAC');
    }

    public function test_sale_falls_back_to_cost_price_when_wac_is_zero(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 4.20);

        // WAC is 0 (no purchases yet)
        $product->weighted_average_cost = 0;
        $product->save();

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 100,
            'reserved_quantity' => 0,
            'available_quantity' => 100,
        ]);

        $response = $this->actingAs($user)->post('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => '2026-08-25',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 3,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ]);

        $response->assertStatus(201);

        $saleItem = SaleItem::where('product_id', $product->id)->first();
        $this->assertNotNull($saleItem);
        $this->assertEqualsWithDelta(4.20, (float) $saleItem->unit_cost, 0.01, 'Sale item should fall back to cost_price when WAC is 0');
    }

    // ------------------------------------------------------------------
    // Branch-scope regression: a receipt at one branch must weigh TOTAL
    // company stock, not just that branch's quantity — the stored WAC is
    // a single per-product value.
    // ------------------------------------------------------------------
    public function test_receipt_weighs_company_total_not_branch_slice(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createProduct($company, 0);
        $product->weighted_average_cost = 10.0;
        $product->save();

        $branch = \App\Models\Branch::create([
            'company_id' => $company->id,
            'name' => 'Branch A',
            'code' => 'BA',
            'is_active' => true,
        ]);

        // 90 units at company level (NULL branch) + 10 in Branch A,
        // all valued at the product WAC of 10 → company total 100 @ 10.
        MasterProductStock::create([
            'company_id' => $company->id, 'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 90, 'reserved_quantity' => 0, 'available_quantity' => 90,
        ]);
        MasterProductStock::create([
            'company_id' => $company->id, 'branch_id' => $branch->id,
            'product_id' => $product->id,
            'quantity' => 10, 'reserved_quantity' => 0, 'available_quantity' => 10,
        ]);

        // A 10-unit receipt at cost 20 (simulating the GRN landing at
        // Branch A): correct WAC = (100×10 + 10×20)/110 = 10.909.
        // The old branch-scoped bug computed (10×10 + 10×20)/20 = 15.
        $wac = app(WeightedAverageCostService::class)->applyReceipt($product->id, 10, 20.0);
        $this->assertEqualsWithDelta(10.909, $wac, 0.01, 'WAC must weigh total company stock, not the receiving branch only');
    }
}
