<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SaleRefund;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\StockMovement;
use App\Models\User;
use App\Services\POSbot\SalesReturnService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class SalesReturnTest extends TestCase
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

    private function createTrackedProduct(Company $company, float $costPrice = 5, float $sellingPrice = 10): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Test Product',
            'sku' => 'TP-' . uniqid(),
            'type' => 'physical',
            'cost_price' => $costPrice,
            'selling_price' => $sellingPrice,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function createStock(Product $product, Company $company, float $qty): MasterProductStock
    {
        return MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => $qty,
            'reserved_quantity' => 0,
            'available_quantity' => $qty,
        ]);
    }

    private function createCustomer(Company $company): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => 'Test Customer ' . uniqid(),
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);
    }

    /**
     * Create a completed sale with a single product and optional payment.
     * Returns [Sale, SaleItem].
     */
    private function createSale(Company $company, Product $product, float $qty, float $unitPrice, ?float $paidAmount = null): array
    {
        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => Sale::generateInvoiceNo(),
            'customer_id' => null,
            'sale_date' => '2026-08-25',
            'status' => 'COMPLETED',
            'payment_status' => $paidAmount > 0 ? ($paidAmount >= $qty * $unitPrice ? 'PAID' : 'PARTIALLY_PAID') : 'UNPAID',
            'gross_subtotal' => $qty * $unitPrice,
            'discount_total' => 0,
            'net_subtotal' => $qty * $unitPrice,
            'tax_total' => 0,
            'grand_total' => $qty * $unitPrice,
            'amount_paid' => $paidAmount ?? 0,
            'balance_due' => ($qty * $unitPrice) - ($paidAmount ?? 0),
            'total_returned_amount' => 0,
            'created_by' => null,
        ]);

        // amount_paid must have matching payment rows — payment endpoints
        // recompute the balance from SUM(sale_payments.amount).
        if ($paidAmount > 0) {
            \App\Models\POSbot\SalePayment::create([
                'company_id' => $company->id,
                'branch_id' => null,
                'payment_no' => \App\Models\POSbot\SalePayment::generatePaymentNo(),
                'sale_id' => $sale->id,
                'payment_date' => '2026-08-25',
                'amount' => $paidAmount,
                'payment_method' => 'CASH',
                'created_by' => null,
            ]);
        }

        $item = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'batch_id' => null,
            'quantity' => $qty,
            'unit_price' => $unitPrice,
            'unit_cost' => $product->cost_price,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => $qty * $unitPrice,
            'line_total' => $qty * $unitPrice,
        ]);

        // Deduct stock
        $stock = MasterProductStock::getOrCreateForCompanyLevel($product->id, $company->id);
        $stock->subtractQuantity($qty);

        return [$sale, $item];
    }

    // ------------------------------------------------------------------
    // 1. Fully paid sale return
    // ------------------------------------------------------------------
    public function test_fully_paid_sale_return_creates_refund(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        // Sale: $100, Paid: $100
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        $response = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 3,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');

        // Return $30, Net Sale $70, Paid $100 → refund $30
        $this->assertEqualsWithDelta(30, $data['return_total'], 0.01);
        $this->assertEqualsWithDelta(70, $data['net_sale_total'], 0.01);
        $this->assertEqualsWithDelta(30, $data['refund_required'], 0.01);
        $this->assertEqualsWithDelta(0, $data['new_due'], 0.01);
        $this->assertEquals('PARTIALLY_RETURNED', $data['sale_status']);
        $this->assertEqualsWithDelta(30, $data['total_returned_amount'], 0.01);

        // Verify refund record
        $this->assertDatabaseHas('sale_refunds', [
            'sales_return_id' => $data['id'],
            'original_sale_id' => $sale->id,
            'amount' => 30,
            'payment_method' => 'CASH',
        ]);

        // Verify sale's amount_paid reduced by refund, balance_due = 0
        $sale->refresh();
        $this->assertEqualsWithDelta(70, (float) $sale->amount_paid, 0.01);
        $this->assertEqualsWithDelta(0, (float) $sale->balance_due, 0.01);
    }

    // ------------------------------------------------------------------
    // 2. Partially paid sale, no overpayment
    // ------------------------------------------------------------------
    public function test_partially_paid_sale_return_reduces_due(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        // Sale: $100, Paid: $60, Due: $40
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 60);

        $response = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 3,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');

        // Return $30, Net Sale $70, Paid $60 → new due $10, refund $0
        $this->assertEqualsWithDelta(30, $data['return_total'], 0.01);
        $this->assertEqualsWithDelta(10, $data['new_due'], 0.01);
        $this->assertEqualsWithDelta(0, $data['refund_required'], 0.01);
        $this->assertNull($data['refund']);

        // Verify sale's balance_due reduced (no refund, so amount_paid unchanged)
        $sale->refresh();
        $this->assertEqualsWithDelta(60, (float) $sale->amount_paid, 0.01);
        $this->assertEqualsWithDelta(10, (float) $sale->balance_due, 0.01);
    }

    // ------------------------------------------------------------------
    // 3. Partially paid sale, overpayment → refund
    // ------------------------------------------------------------------
    public function test_partially_paid_sale_return_with_overpayment_creates_refund(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        // Sale: $100, Paid: $90, Due: $10
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 90);

        $response = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 3,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'BANK_TRANSFER',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');

        // Return $30, Net Sale $70, Paid $90 → refund $20, new due $0
        $this->assertEqualsWithDelta(30, $data['return_total'], 0.01);
        $this->assertEqualsWithDelta(20, $data['refund_required'], 0.01);
        $this->assertEqualsWithDelta(0, $data['new_due'], 0.01);
        $this->assertEquals('BANK_TRANSFER', $data['refund_method']);
    }

    // ------------------------------------------------------------------
    // 4. Fully due sale return
    // ------------------------------------------------------------------
    public function test_fully_due_sale_return_reduces_balance(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        // Sale: $100, Paid: $0, Due: $100
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 0);

        $response = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 3,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');

        // Return $30, Net Sale $70, Paid $0 → new due $70, refund $0
        $this->assertEqualsWithDelta(30, $data['return_total'], 0.01);
        $this->assertEqualsWithDelta(70, $data['new_due'], 0.01);
        $this->assertEqualsWithDelta(0, $data['refund_required'], 0.01);
        $this->assertNull($data['refund']);
    }

    // ------------------------------------------------------------------
    // 5. Full invoice return
    // ------------------------------------------------------------------
    public function test_full_invoice_return_marks_fully_returned(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        // Sale: $100, Paid: $100
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        $response = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [[
                'sale_item_id' => $saleItem->id,
                'quantity' => 10,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);

        $response->assertStatus(201);
        $data = $response->json('data');

        $this->assertEqualsWithDelta(100, $data['return_total'], 0.01);
        $this->assertEqualsWithDelta(100, $data['refund_required'], 0.01);
        $this->assertEquals('FULLY_RETURNED', $data['sale_status']);
        $this->assertEqualsWithDelta(100, $data['total_returned_amount'], 0.01);
        $this->assertEquals('FULLY_RETURNED', $sale->fresh()->status);
    }

    // ------------------------------------------------------------------
    // 6. Multiple returns against one invoice
    // ------------------------------------------------------------------
    public function test_multiple_returns_against_one_invoice(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // First return: 3 units
        $r1 = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r1->assertStatus(201);
        $this->assertEquals('PARTIALLY_RETURNED', $r1->json('data.sale_status'));
        $this->assertEqualsWithDelta(30, $r1->json('data.total_returned_amount'), 0.01);

        // Second return: 2 units
        $r2 = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 2, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r2->assertStatus(201);
        $this->assertEquals('PARTIALLY_RETURNED', $r2->json('data.sale_status'));
        $this->assertEqualsWithDelta(50, $r2->json('data.total_returned_amount'), 0.01);

        // Third return: 5 units (total = 10 = full)
        $r3 = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 5, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r3->assertStatus(201);
        $this->assertEquals('FULLY_RETURNED', $r3->json('data.sale_status'));
        $this->assertEqualsWithDelta(100, $r3->json('data.total_returned_amount'), 0.01);

        // Verify 3 return records
        $this->assertEquals(3, SalesReturn::where('original_sale_id', $sale->id)->count());
    }

    // ------------------------------------------------------------------
    // 7. Prevent excessive returns
    // ------------------------------------------------------------------
    public function test_cannot_return_more_than_returnable(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // First return: 7 units
        $r1 = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 7, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r1->assertStatus(201);

        // Try to return 6 (only 3 returnable)
        $r2 = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 6, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);

        $r2->assertStatus(422);
        $this->assertStringContainsString('returnable', $r2->json('message'));
    }

    // ------------------------------------------------------------------
    // 8. Resalable condition restores stock
    // ------------------------------------------------------------------
    public function test_resalable_return_restores_stock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // After sale: stock = 90
        $stock = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $product->id)->first();
        $this->assertEquals(90, (float) $stock->quantity);

        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 4, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ])->assertStatus(201);

        // After return: stock = 90 + 4 = 94
        $stock->refresh();
        $this->assertEquals(94, (float) $stock->quantity);

        // Verify stock movement logged
        $movement = StockMovement::withoutGlobalScopes()
            ->where('movement_type', 'SALES_RETURN')
            ->where('product_id', $product->id)
            ->first();
        $this->assertNotNull($movement);
        $this->assertEquals(4, (float) $movement->quantity_delta);
    }

    // ------------------------------------------------------------------
    // 9. Damaged condition does not restore stock
    // ------------------------------------------------------------------
    public function test_damaged_return_does_not_restore_stock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // After sale: stock = 90
        $stock = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $product->id)->first();
        $this->assertEquals(90, (float) $stock->quantity);

        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 4, 'condition' => 'DAMAGED']],
            'reason' => 'DAMAGED',
            'refund_method' => 'CASH',
        ])->assertStatus(201);

        // After damaged return: stock stays at 90
        $stock->refresh();
        $this->assertEquals(90, (float) $stock->quantity);

        // Verify damaged movement logged
        $movement = StockMovement::withoutGlobalScopes()
            ->where('movement_type', 'SALES_RETURN_DAMAGED')
            ->where('product_id', $product->id)
            ->first();
        $this->assertNotNull($movement);
        $this->assertEquals(0, (float) $movement->quantity_delta);
    }

    // ------------------------------------------------------------------
    // 10. Cancel a return
    // ------------------------------------------------------------------
    public function test_cancel_return_reverses_stock_and_refund(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // Process return
        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 4, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r->assertStatus(201);
        $returnId = $r->json('data.id');

        // After return: stock = 94
        $stock = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $product->id)->first();
        $this->assertEquals(94, (float) $stock->quantity);

        // Cancel the return
        $cancel = $this->actingAs($user)->post("/api/sales-returns/{$returnId}/cancel");
        $cancel->assertStatus(200);

        // After cancel: stock back to 90
        $stock->refresh();
        $this->assertEquals(90, (float) $stock->quantity);

        // Refund should be deleted
        $this->assertEquals(0, SaleRefund::where('sales_return_id', $returnId)->count());

        // Return status should be CANCELLED
        $this->assertEquals('CANCELLED', SalesReturn::find($returnId)->status);

        // Sale status should still be COMPLETED (never changed)
        $sale->refresh();
        $this->assertEquals('COMPLETED', $sale->status);
        $this->assertEquals(0, (float) $sale->total_returned_amount);
        // amount_paid and balance_due should be restored to original values
        $this->assertEqualsWithDelta(100, (float) $sale->amount_paid, 0.01);
        $this->assertEqualsWithDelta(0, (float) $sale->balance_due, 0.01);
    }

    // ------------------------------------------------------------------
    // 11. Returnable quantities endpoint
    // ------------------------------------------------------------------
    public function test_returnable_quantities_endpoint(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // First return: 3 units
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ])->assertStatus(201);

        // Get returnable quantities
        $response = $this->actingAs($user)->get("/api/sales/{$sale->id}/returnable");
        $response->assertStatus(200);

        $items = $response->json('data.items');
        $this->assertCount(1, $items);
        $this->assertEquals(10, $items[0]['original_qty']);
        $this->assertEquals(3, $items[0]['already_returned']);
        $this->assertEquals(7, $items[0]['returnable']);
    }

    // ------------------------------------------------------------------
    // 11b. Index endpoint returns paginated results
    // ------------------------------------------------------------------
    public function test_index_endpoint_returns_paginated_results(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 1000);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // Create 3 returns
        for ($i = 0; $i < 3; $i++) {
            $this->actingAs($user)->post('/api/sales-returns', [
                'sale_id' => $sale->id,
                'return_date' => '2026-08-26',
                'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 1, 'condition' => 'RESALABLE']],
                'reason' => 'CUSTOMER_RETURN',
                'refund_method' => 'CASH',
            ])->assertStatus(201);
        }

        // Default pagination
        $response = $this->actingAs($user)->get('/api/sales-returns');
        $response->assertStatus(200);
        $response->assertJsonStructure(['data', 'current_page', 'per_page', 'total']);
        $this->assertCount(3, $response->json('data'));

        // per_page = 2
        $response = $this->actingAs($user)->get('/api/sales-returns?per_page=2');
        $response->assertStatus(200);
        $this->assertCount(2, $response->json('data'));
        $this->assertEquals(3, $response->json('total'));
        $this->assertEquals(2, $response->json('per_page'));

        // Filter by status
        $response = $this->actingAs($user)->get('/api/sales-returns?status=COMPLETED');
        $response->assertStatus(200);
        $this->assertCount(3, $response->json('data'));
    }

    // ------------------------------------------------------------------
    // 12. Cannot return against a fully returned sale
    // ------------------------------------------------------------------
    public function test_cannot_return_fully_returned_sale(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 60, 10);
        $this->createStock($product, $company, 100);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // Full return
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 10, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ])->assertStatus(201);

        // Try to return again
        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 1, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);

        $r->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // 13. Resalable return recalculates WAC
    // ------------------------------------------------------------------
    public function test_resalable_return_recalculates_wac(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        // cost_price = 5, initial WAC = 5
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $product->weighted_average_cost = 5;
        $product->save();

        // Sell 10 units at unit_cost = 5 (WAC at sale time). Stock = 90.
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // Simulate a subsequent purchase at $8 → WAC = (90*5 + 10*8)/100 = 5.3
        $stock = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $product->id)->first();
        $stock->addQuantity(10); // stock = 100
        $product->weighted_average_cost = 5.3;
        $product->save();

        // Return 4 units (RESALABLE) at original unit_cost = 5.
        // Stock = 104. WAC should be (100*5.3 + 4*5)/104 = 5.1923...
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 4, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ])->assertStatus(201);

        $product->refresh();
        $stock->refresh();
        $this->assertEquals(104, (float) $stock->quantity);
        // Expected WAC = (100*5.3 + 4*5) / 104 = 550/104 = 5.2885...
        $this->assertEqualsWithDelta(5.2885, (float) $product->weighted_average_cost, 0.01);
    }

    // ------------------------------------------------------------------
    // 14. Cancel return reverses WAC
    // ------------------------------------------------------------------
    public function test_cancel_return_reverses_wac(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $product->weighted_average_cost = 5;
        $product->save();

        // Sell 10 units. Stock = 90.
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        // Return 4 units (RESALABLE) at unit_cost = 5.
        // WAC = (90*5 + 4*5)/94 = 5 (unchanged since same cost)
        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 4, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r->assertStatus(201);
        $returnId = $r->json('data.id');

        // Simulate a purchase at $8 → WAC = (94*5 + 10*8)/104 = 5.2885...
        $stock = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $product->id)->first();
        $stock->addQuantity(10); // stock = 104
        $product->weighted_average_cost = 5.2885;
        $product->save();

        // Cancel the return → removes 4 units at cost 5.
        // reverseReceipt: existingQty = 100+4 = 104, remainingQty = 100
        // newWAC = (104*5.2885 - 4*5) / 100 = (550 - 20) / 100 = 5.3
        $this->actingAs($user)->post("/api/sales-returns/{$returnId}/cancel")
            ->assertStatus(200);

        $product->refresh();
        $stock->refresh();
        $this->assertEquals(100, (float) $stock->quantity);
        $this->assertEqualsWithDelta(5.3, (float) $product->weighted_average_cost, 0.01);
    }

// ------------------------------------------------------------------
    // P1: payment is capped at the return-adjusted effective total
    // ------------------------------------------------------------------
    public function test_payment_capped_at_return_adjusted_total(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);

        // Sale $100, paid $60, due $40
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 60);

        // Return $30 -> effective total $70, due shrinks to $10
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
        ])->assertStatus(201);

        // A payment beyond the $10 effective due must be rejected
        $this->actingAs($user)->post("/api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-08-26',
            'amount' => 20,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(422);

        // Exactly the due is accepted
        $this->actingAs($user)->post("/api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-08-26',
            'amount' => 10,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);

        $sale->refresh();
        $this->assertEqualsWithDelta(70, (float) $sale->amount_paid, 0.01);
        $this->assertEqualsWithDelta(0, (float) $sale->balance_due, 0.01);
        $this->assertEquals('PAID', $sale->payment_status);
    }

    // ------------------------------------------------------------------
    // P1c: sales with returns can't be deleted or reverted to draft
    // ------------------------------------------------------------------
    public function test_sale_with_returns_cannot_be_deleted_or_reverted(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 1, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ])->assertStatus(201);

        $this->actingAs($user)->delete("/api/sales/{$sale->id}")->assertStatus(422);
        $this->actingAs($user)->post("/api/sales/{$sale->id}/make-draft")->assertStatus(422);

        // The sale and its return are untouched
        $this->assertDatabaseHas('sales', ['id' => $sale->id, 'status' => 'PARTIALLY_RETURNED', 'deleted_at' => null]);
    }

    // ------------------------------------------------------------------
    // P3: STORE_CREDIT refund issues customer credit + refund is PAID
    // ------------------------------------------------------------------
    public function test_store_credit_refund_issues_customer_credit(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'STORE_CREDIT',
        ]);
        $r->assertStatus(201);

        $customer->refresh();
        $this->assertEqualsWithDelta(30, (float) $customer->credit_balance, 0.01);
        $this->assertDatabaseHas('customer_credit_transactions', [
            'customer_id' => $customer->id,
            'type' => 'ISSUE',
            'amount' => 30,
        ]);
        $this->assertDatabaseHas('sale_refunds', [
            'sales_return_id' => $r->json('data.id'),
            'payment_method' => 'STORE_CREDIT',
            'status' => 'PAID',
        ]);
    }

    // ------------------------------------------------------------------
    // P3: STORE_CREDIT payment redeems credit; insufficient credit 422s
    // ------------------------------------------------------------------
    public function test_store_credit_payment_redeems_and_caps(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        // Issue $30 credit via a return
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'STORE_CREDIT',
        ])->assertStatus(201);

        // Second unpaid sale for the same customer
        [$sale2] = $this->createSale($company, $product, 5, 10, 0);
        $sale2->customer_id = $customer->id;
        $sale2->save();

        // Over-credit redemption must fail (only $30 held)
        $this->actingAs($user)->post("/api/sales/{$sale2->id}/payments", [
            'payment_date' => '2026-08-26',
            'amount' => 40,
            'payment_method' => 'STORE_CREDIT',
        ])->assertStatus(422);

        // Redeem $20 against the $50 due
        $this->actingAs($user)->post("/api/sales/{$sale2->id}/payments", [
            'payment_date' => '2026-08-26',
            'amount' => 20,
            'payment_method' => 'STORE_CREDIT',
        ])->assertStatus(201);

        $customer->refresh();
        $sale2->refresh();
        $this->assertEqualsWithDelta(10, (float) $customer->credit_balance, 0.01);
        $this->assertEqualsWithDelta(20, (float) $sale2->amount_paid, 0.01);
        $this->assertEqualsWithDelta(30, (float) $sale2->balance_due, 0.01);
        $this->assertDatabaseHas('customer_credit_transactions', [
            'customer_id' => $customer->id,
            'type' => 'REDEEM',
            'amount' => 20,
        ]);
    }

    // ------------------------------------------------------------------
    // P3: walk-in sale cannot pay with STORE_CREDIT
    // ------------------------------------------------------------------
    public function test_walk_in_cannot_pay_with_store_credit(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        [$sale] = $this->createSale($company, $product, 5, 10, 0); // customer_id null

        $this->actingAs($user)->post("/api/sales/{$sale->id}/payments", [
            'payment_date' => '2026-08-26',
            'amount' => 10,
            'payment_method' => 'STORE_CREDIT',
        ])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // P3: cancelling a return revokes the credit it issued
    // ------------------------------------------------------------------
    public function test_cancel_return_revokes_store_credit(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'STORE_CREDIT',
        ]);
        $r->assertStatus(201);
        $returnId = $r->json('data.id');

        $this->actingAs($user)->post("/api/sales-returns/{$returnId}/cancel")->assertStatus(200);

        $customer->refresh();
        $this->assertEqualsWithDelta(0, (float) $customer->credit_balance, 0.01);
        $this->assertDatabaseHas('customer_credit_transactions', [
            'customer_id' => $customer->id,
            'type' => 'ADJUST',
            'source_type' => 'sales_return_cancel',
        ]);
        $sale->refresh();
        $this->assertEquals('COMPLETED', $sale->status);
    }

    // ------------------------------------------------------------------
    // P5: non-cash refund starts PENDING, settles via mark-paid
    // ------------------------------------------------------------------
    public function test_non_cash_refund_pending_then_paid(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'BANK_TRANSFER',
        ]);
        $r->assertStatus(201);

        $refund = \App\Models\POSbot\SaleRefund::where('sales_return_id', $r->json('data.id'))->firstOrFail();
        $this->assertEquals('PENDING', $refund->status);
        $this->assertNull($refund->paid_at);

        // Settle it
        $this->actingAs($user)->post("/api/sale-refunds/{$refund->id}/mark-paid", [])->assertStatus(200);

        $refund->refresh();
        $this->assertEquals('PAID', $refund->status);
        $this->assertNotNull($refund->paid_at);

        // Second mark-paid is rejected
        $this->actingAs($user)->post("/api/sale-refunds/{$refund->id}/mark-paid", [])->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // P5: settled non-cash refunds block return cancellation
    // ------------------------------------------------------------------
    public function test_cancel_blocked_after_refund_settled(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);

        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'BANK_TRANSFER',
        ]);
        $returnId = $r->json('data.id');
        $refund = \App\Models\POSbot\SaleRefund::where('sales_return_id', $returnId)->firstOrFail();
        $this->actingAs($user)->post("/api/sale-refunds/{$refund->id}/mark-paid", [])->assertStatus(200);

        $this->actingAs($user)->post("/api/sales-returns/{$returnId}/cancel")->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // P4: even exchange — credit covers the new sale exactly
    // ------------------------------------------------------------------
    public function test_exchange_even(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);

        $replacement = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($replacement, $company, 50);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        // Return 3 ($30 credit) -> buy 3 of replacement at $30 -> even
        $r = $this->actingAs($user)->post('/api/sale-exchanges', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'reason' => 'CUSTOMER_RETURN',
            'return_items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'new_items' => [['product_id' => $replacement->id, 'quantity' => 3, 'unit_price' => 10]],
        ]);
        $r->assertStatus(201);
        $data = $r->json('data');

        $this->assertEquals('even', $data['exchange']['outcome']);
        $this->assertEqualsWithDelta(30, $data['exchange']['credit_applied'], 0.01);
        $this->assertEqualsWithDelta(0, $data['exchange']['difference'], 0.01);
        $this->assertNotNull($data['new_sale']);
        $this->assertEquals('COMPLETED', $data['new_sale']['status']);
        $this->assertEquals('PAID', $data['new_sale']['payment_status']);
        // No credit left over
        $customer->refresh();
        $this->assertEqualsWithDelta(0, (float) $customer->credit_balance, 0.01);
        // Replacement stock was deducted
        $stock = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $replacement->id)->first();
        $this->assertEqualsWithDelta(47, (float) $stock->quantity, 0.01);
    }

    // ------------------------------------------------------------------
    // P4: upsell — customer pays the difference
    // ------------------------------------------------------------------
    public function test_exchange_upsell_collects_difference(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);
        $replacement = $this->createTrackedProduct($company, 5, 50);
        $this->createStock($replacement, $company, 50);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        // Return 3 ($30 credit) -> replacement $50 -> $20 difference paid by CASH
        $r = $this->actingAs($user)->post('/api/sale-exchanges', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'reason' => 'CUSTOMER_RETURN',
            'return_items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'new_items' => [['product_id' => $replacement->id, 'quantity' => 1, 'unit_price' => 50]],
            'settlement_method' => 'CASH',
        ]);
        $r->assertStatus(201);
        $data = $r->json('data');

        $this->assertEquals('upsell', $data['exchange']['outcome']);
        $this->assertEqualsWithDelta(30, $data['exchange']['credit_applied'], 0.01);
        $this->assertEqualsWithDelta(20, $data['exchange']['difference'], 0.01);
        $this->assertEquals('PAID', $data['new_sale']['payment_status']);
        $this->assertEqualsWithDelta(50, (float) $data['new_sale']['amount_paid'], 0.01);
    }

    // ------------------------------------------------------------------
    // P4: downsell — leftover stays as customer credit
    // ------------------------------------------------------------------
    public function test_exchange_downsell_keeps_credit(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);
        $replacement = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($replacement, $company, 50);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        // Return 5 ($50 credit) -> replacement 1x$10 -> $40 stays on account
        $r = $this->actingAs($user)->post('/api/sale-exchanges', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'reason' => 'CUSTOMER_RETURN',
            'return_items' => [['sale_item_id' => $saleItem->id, 'quantity' => 5, 'condition' => 'RESALABLE']],
            'new_items' => [['product_id' => $replacement->id, 'quantity' => 1, 'unit_price' => 10]],
        ]);
        $r->assertStatus(201);
        $data = $r->json('data');

        $this->assertEquals('downsell', $data['exchange']['outcome']);
        $this->assertEqualsWithDelta(10, $data['exchange']['credit_applied'], 0.01);
        $customer->refresh();
        $this->assertEqualsWithDelta(40, (float) $customer->credit_balance, 0.01);
        $this->assertEquals('PAID', $data['new_sale']['payment_status']);
    }

    // ------------------------------------------------------------------
    // P4: exchange is atomic — an invalid new item rolls back the return
    // ------------------------------------------------------------------
    public function test_exchange_rolls_back_when_new_sale_fails(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);
        $customer = $this->createCustomer($company);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100);
        $sale->customer_id = $customer->id;
        $sale->save();

        // Inactive product in new_items -> TenantRule::assertActive throws
        $inactive = $this->createTrackedProduct($company, 5, 10);
        $inactive->is_active = false;
        $inactive->save();

        $this->actingAs($user)->post('/api/sale-exchanges', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'reason' => 'CUSTOMER_RETURN',
            'return_items' => [['sale_item_id' => $saleItem->id, 'quantity' => 3, 'condition' => 'RESALABLE']],
            'new_items' => [['product_id' => $inactive->id, 'quantity' => 1, 'unit_price' => 10]],
        ])->assertStatus(422);

        // Nothing was created — no return, no credit, no new sale
        $this->assertEquals(0, SalesReturn::count());
        $customer->refresh();
        $this->assertEqualsWithDelta(0, (float) $customer->credit_balance, 0.01);
    }

    // ------------------------------------------------------------------
    // 13. Invoice-level discount + order tax apportionment
    // ------------------------------------------------------------------
    public function test_return_apportions_invoice_discount_and_order_tax(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createTrackedProduct($company, 5, 10);
        $this->createStock($product, $company, 100);

        // Two lines: 60 + 40 = 100 line_total. Invoice discount 10% (−10)
        // → afterInvoiceDiscount 90 → order tax 5% (+4.5) → grand_total 94.5.
        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => Sale::generateInvoiceNo(),
            'sale_date' => '2026-08-25',
            'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'gross_subtotal' => 100,
            'discount_total' => 0,
            'invoice_discount_type' => 'PERCENTAGE',
            'invoice_discount_value' => 10,
            'invoice_discount_amount' => 10,
            'net_subtotal' => 90,
            'tax_total' => 0,
            'order_tax_amount' => 4.5,
            'grand_total' => 94.5,
            'amount_paid' => 94.5,
            'balance_due' => 0,
            'total_returned_amount' => 0,
        ]);
        \App\Models\POSbot\SalePayment::create([
            'company_id' => $company->id,
            'payment_no' => \App\Models\POSbot\SalePayment::generatePaymentNo(),
            'sale_id' => $sale->id,
            'payment_date' => '2026-08-25',
            'amount' => 94.5,
            'payment_method' => 'CASH',
        ]);
        $lineA = SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 6, 'unit_price' => 10, 'unit_cost' => 5,
            'discount_type' => 'NONE', 'discount_value' => 0, 'discount_amount' => 0,
            'tax_rate' => 0, 'tax_amount' => 0, 'net_base' => 60, 'line_total' => 60,
        ]);
        $lineB = SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 4, 'unit_price' => 10, 'unit_cost' => 5,
            'discount_type' => 'NONE', 'discount_value' => 0, 'discount_amount' => 0,
            'tax_rate' => 0, 'tax_amount' => 0, 'net_base' => 40, 'line_total' => 40,
        ]);

        // Return line A only (weight 60/100 = 0.6):
        //   discount share = 6.0, order-tax share = 2.7
        //   effective return = 60 − 6 + 2.7 = 56.7
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH_UNLINKED',
            'items' => [['sale_item_id' => $lineA->id, 'quantity' => 6, 'condition' => 'RESALABLE']],
        ])->assertStatus(201);

        $return = SalesReturn::first();
        $this->assertEqualsWithDelta(56.7, (float) $return->return_total, 0.001);
        $this->assertEqualsWithDelta(6.0, (float) $return->invoice_discount_total, 0.001);
        $this->assertEqualsWithDelta(2.7, (float) $return->order_tax_total, 0.001);
        $this->assertEqualsWithDelta(54.0, (float) $return->net_subtotal, 0.001);
        $this->assertEqualsWithDelta(56.7, (float) $return->refund_amount, 0.001);

        // Return item carries its allocated shares for the audit trail.
        $ri = $return->items->first();
        $this->assertEqualsWithDelta(6.0, (float) $ri->invoice_discount_share, 0.001);
        $this->assertEqualsWithDelta(2.7, (float) $ri->order_tax_share, 0.001);
        $this->assertEqualsWithDelta(54.0, (float) $ri->net_base, 0.001);
        $this->assertEqualsWithDelta(2.7, (float) $ri->tax_amount, 0.001);

        // Journal: Dr returns 54 + Dr tax 2.7 = Cr tender 56.7
        $sale->refresh();
        $this->assertEquals('PARTIALLY_RETURNED', $sale->status);
        $this->assertEqualsWithDelta(37.8, (float) $sale->amount_paid, 0.001);
        $this->assertEqualsWithDelta(0, (float) $sale->balance_due, 0.001);

        // Returning line B too → full coverage: 40 − 4 + 1.8 = 37.8,
        // cumulative 94.5 ≥ refundable total → FULLY_RETURNED.
        $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-27',
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH_UNLINKED',
            'items' => [['sale_item_id' => $lineB->id, 'quantity' => 4, 'condition' => 'RESALABLE']],
        ])->assertStatus(201);

        $sale->refresh();
        $this->assertEquals('FULLY_RETURNED', $sale->status);
        $this->assertEqualsWithDelta(94.5, (float) $sale->total_returned_amount, 0.001);
    }

    // ------------------------------------------------------------------
    // Batch-path regressions: resalable returns restock the originating
    // lot atomically; cancellation decrements it guarded — never negative.
    // ------------------------------------------------------------------
    private function createLotProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Lot Product',
            'sku' => 'LOT-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'lot_batch_tracking' => true,
            'is_active' => true,
        ]);
    }

    private function createBatch(Company $company, Product $product, string $no, float $qty): ProductBatch
    {
        return ProductBatch::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'batch_number' => $no,
            'expiry_date' => now()->addMonth()->toDateString(),
            'initial_quantity' => $qty,
            'current_quantity' => $qty,
            'unit_cost' => $product->cost_price,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_resalable_return_restock_and_cancel_decrement_originating_lot(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);
        $batch = $this->createBatch($company, $product, 'LOT-A', 20);
        $this->createStock($product, $company, 30);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100); // master → 20
        $saleItem->update(['batch_id' => $batch->id]); // legacy unsplit attribution
        // Reflect the sale's lot drawdown.
        $batch->update(['current_quantity' => 10]);

        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 6, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r->assertStatus(201);

        // Restock went back to lot A, not just master.
        $this->assertEqualsWithDelta(16, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(26, (float) MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)->first()->quantity, 0.0001);

        $cancel = $this->actingAs($user)->post("/api/sales-returns/{$r->json('data.id')}/cancel");
        $cancel->assertStatus(200);

        // Cancel removed the restored units from the same lot.
        $this->assertEqualsWithDelta(10, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(20, (float) MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)->first()->quantity, 0.0001);
    }

    public function test_cancel_return_after_restocked_units_resold_never_negative(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);
        $batch = $this->createBatch($company, $product, 'LOT-A', 20);
        $this->createStock($product, $company, 30);

        [$sale, $saleItem] = $this->createSale($company, $product, 10, 10, 100); // master → 20
        $saleItem->update(['batch_id' => $batch->id]);
        $batch->update(['current_quantity' => 10]);

        // Return all 10 → lot back to 20, master back to 30.
        $r = $this->actingAs($user)->post('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => '2026-08-26',
            'items' => [['sale_item_id' => $saleItem->id, 'quantity' => 10, 'condition' => 'RESALABLE']],
            'reason' => 'CUSTOMER_RETURN',
            'refund_method' => 'CASH',
        ]);
        $r->assertStatus(201);
        $this->assertEqualsWithDelta(20, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(30, (float) MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)->first()->quantity, 0.0001);

        // A subsequent sale drains the lot below the restored amount —
        // physically the returned units left again.
        $batch->subtractQuantityIfAvailable(18);
        $master = MasterProductStock::withoutGlobalScope('branch')->where('product_id', $product->id)->first();
        $master->subtractQuantity(18);
        $this->assertEqualsWithDelta(2, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(12, (float) $master->fresh()->quantity, 0.0001);

        $cancel = $this->actingAs($user)->post("/api/sales-returns/{$r->json('data.id')}/cancel");
        $cancel->assertStatus(200);

        // Lot floors at 0 — never negative — while the master debit
        // still removes the full returned qty (the units genuinely left
        // the building via the later sale).
        $this->assertEqualsWithDelta(0, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(2, (float) $master->fresh()->quantity, 0.0001);
        $this->assertEquals('CANCELLED', SalesReturn::find($r->json('data.id'))->status);
    }
}
