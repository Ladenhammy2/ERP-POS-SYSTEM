<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class SaleStockMovementEditTest extends TestCase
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
            'name' => 'Tracked Product',
            'sku' => 'TRK-001',
            'type' => 'physical',
            'cost_price' => 5,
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

    public function test_editing_completed_sale_updates_original_stock_movement_row(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 100,
            'reserved_quantity' => 0,
            'available_quantity' => 100,
        ]);

        $createResponse = $this->actingAs($user)->post('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => '2026-08-25',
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
            'payment' => ['enabled' => false],
        ]);

        $createResponse->assertStatus(201);

        $sale = Sale::query()->firstOrFail();
        $saleItem = $sale->items()->firstOrFail();
        $originalMovement = StockMovement::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('reference_no', $sale->invoice_no)
            ->where('movement_type', 'POS_SALE')
            ->firstOrFail();

        $this->assertSame(95.0, (float) MasterProductStock::withoutGlobalScope('branch')->firstOrFail()->quantity);
        $this->assertSame(-5.0, (float) $originalMovement->quantity_delta);
        $this->assertSame(95.0, (float) $originalMovement->new_qty);

        $updateResponse = $this->actingAs($user)->put("/api/sales/{$sale->id}", [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => '2026-08-25',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'edit_reason' => 'Quantity correction after till count',
            'items' => [[
                'id' => $saleItem->id,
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

        $updateResponse->assertStatus(200);

        $stock = MasterProductStock::withoutGlobalScope('branch')->firstOrFail();
        $movements = StockMovement::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('reference_no', $sale->invoice_no)
            ->orderBy('id')
            ->get();

        $this->assertCount(1, $movements);
        $updatedMovement = $movements->first();

        $this->assertSame($originalMovement->id, $updatedMovement->id);
        $this->assertSame('SALE', $updatedMovement->reference_type);
        $this->assertSame(100.0, (float) $updatedMovement->original_qty);
        $this->assertSame(-3.0, (float) $updatedMovement->quantity_delta);
        $this->assertSame(97.0, (float) $updatedMovement->new_qty);
        $this->assertSame(97.0, (float) $stock->quantity);
        $this->assertSame(97.0, (float) $stock->available_quantity);
    }

    /**
     * A DRAFT→COMPLETED edit mints a real invoice — movements must carry it,
     * not the stale DRAFT-xxxx number the row held at write time.
     */
    public function test_draft_completed_via_update_stamps_movements_with_invoice_number(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 100,
            'reserved_quantity' => 0,
            'available_quantity' => 100,
        ]);

        $this->actingAs($user)->post('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => '2026-08-25',
            'price_type' => 'retail',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 5,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(201);

        $sale = Sale::query()->firstOrFail();
        $saleItem = $sale->items()->firstOrFail();
        $draftNo = $sale->invoice_no;
        $this->assertStringStartsWith('DRT', $draftNo);

        $this->actingAs($user)->put("/api/sales/{$sale->id}", [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => '2026-08-25',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'edit_reason' => 'Complete the draft',
            'items' => [[
                'id' => $saleItem->id,
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 5,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(200);

        $invoiceNo = $sale->fresh()->invoice_no;
        $this->assertStringStartsWith('INV', $invoiceNo);

        $movements = StockMovement::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('movement_type', 'POS_SALE')
            ->get();

        $this->assertCount(1, $movements);
        $this->assertSame($invoiceNo, $movements->first()->reference_no,
            'Movement must reference the real invoice, not the stale draft number');
        $this->assertStringNotContainsString('DRT', $movements->first()->reference_no);
    }
}
