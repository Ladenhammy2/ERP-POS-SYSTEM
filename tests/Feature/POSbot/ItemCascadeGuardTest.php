<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\GoodsReceivedNoteItem;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Item-table cascade guards — sales_return_items.original_sale_item_id and
 * goods_received_note_items.po_item_id are cascading FKs, so removing a
 * referenced line (or hard-deleting a referenced product/sale) would
 * silently erase downstream records. These paths must refuse instead.
 */
class ItemCascadeGuardTest extends TestCase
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
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function makeCustomer(Company $company): Customer
    {
        return Customer::create([
            'company_id' => $company->id,
            'name' => 'Customer ' . uniqid(),
            'code' => 'CU-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function createStock(Product $product, Company $company, float $qty): void
    {
        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => $qty,
            'reserved_quantity' => 0,
            'available_quantity' => $qty,
        ]);
    }

    /** A completed, partially-paid two-line sale. Returns [Sale, itemA, itemB]. */
    private function makeSale(Company $company, Customer $customer, Product $a, Product $b): array
    {
        $sale = Sale::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => Sale::generateInvoiceNo(),
            'customer_id' => $customer->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'PARTIALLY_PAID',
            'gross_subtotal' => 150,
            'discount_total' => 0,
            'net_subtotal' => 150,
            'tax_total' => 0,
            'grand_total' => 150,
            'amount_paid' => 60,
            'balance_due' => 90,
            'total_returned_amount' => 0,
        ]);

        $itemA = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $a->id,
            'quantity' => 10,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 100,
            'line_total' => 100,
        ]);
        $itemB = SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $b->id,
            'quantity' => 5,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 50,
            'line_total' => 50,
        ]);

        return [$sale, $itemA, $itemB];
    }

    private function recordReturn(User $user, Sale $sale, SaleItem $item, float $qty): void
    {
        $this->actingAs($user)->postJson('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => now()->toDateString(),
            'items' => [[
                'sale_item_id' => $item->id,
                'quantity' => $qty,
                'condition' => 'RESALABLE',
            ]],
            'reason' => 'CUSTOMER_RETURN',
        ])->assertStatus(201);
    }

    private function updatePayload(Sale $sale, array $items): array
    {
        return [
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'edit_reason' => 'correcting the invoice',
            'customer_id' => $sale->customer_id,
            'items' => $items,
        ];
    }

    private function lineFor(SaleItem $item): array
    {
        return [
            'id' => $item->id,
            'product_id' => $item->product_id,
            'quantity' => (float) $item->quantity,
            'unit_price' => (float) $item->unit_price,
            'discount_type' => 'NONE',
            'discount_value' => 0,
        ];
    }

    public function test_sale_update_cannot_remove_a_line_with_a_recorded_return(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $a = $this->makeProduct($company);
        $b = $this->makeProduct($company);
        $this->createStock($a, $company, 100);
        $this->createStock($b, $company, 100);
        $customer = $this->makeCustomer($company);
        [$sale, $itemA, $itemB] = $this->makeSale($company, $customer, $a, $b);
        $this->recordReturn($user, $sale, $itemA, 2);

        $response = $this->actingAs($user)->putJson("/api/sales/{$sale->id}",
            $this->updatePayload($sale, [$this->lineFor($itemB)]));

        $response->assertStatus(422);
        $this->assertStringContainsString('returns', $response->json('message'));

        // Rollback: both lines and the return's item row survive.
        $this->assertDatabaseHas('sale_items', ['id' => $itemA->id]);
        $this->assertEquals(1, SalesReturnItem::where('original_sale_item_id', $itemA->id)->count());
    }

    public function test_sale_update_can_drop_an_unreferenced_line(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $a = $this->makeProduct($company);
        $b = $this->makeProduct($company);
        $this->createStock($a, $company, 100);
        $this->createStock($b, $company, 100);
        $customer = $this->makeCustomer($company);
        [$sale, $itemA, $itemB] = $this->makeSale($company, $customer, $a, $b);
        $this->recordReturn($user, $sale, $itemA, 2);

        // Keep the returned line, drop the unreferenced one.
        $response = $this->actingAs($user)->putJson("/api/sales/{$sale->id}",
            $this->updatePayload($sale, [$this->lineFor($itemA)]));

        $response->assertStatus(200);
        $this->assertDatabaseMissing('sale_items', ['id' => $itemB->id]);
        $this->assertEquals(1, SalesReturnItem::where('original_sale_item_id', $itemA->id)->count());
    }

    public function test_sale_with_returns_cannot_convert_to_proforma_or_quotation(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $a = $this->makeProduct($company);
        $b = $this->makeProduct($company);
        $this->createStock($a, $company, 100);
        $this->createStock($b, $company, 100);
        $customer = $this->makeCustomer($company);
        [$sale, $itemA] = $this->makeSale($company, $customer, $a, $b);
        $this->recordReturn($user, $sale, $itemA, 2);

        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/make-proforma")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cannot convert a sale that has recorded returns.');
        $this->actingAs($user)->postJson("/api/sales/{$sale->id}/convert-to-quotation")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cannot convert a sale that has recorded returns.');

        // The sale keeps its return lifecycle status — COMPLETED was
        // replaced by PARTIALLY_RETURNED when the return posted.
        $this->assertSame('PARTIALLY_RETURNED', $sale->fresh()->status);
        $this->assertEquals(1, SalesReturnItem::where('original_sale_item_id', $itemA->id)->count());
    }

    public function test_trash_force_delete_of_sale_with_returns_is_blocked(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $a = $this->makeProduct($company);
        $b = $this->makeProduct($company);
        $this->createStock($a, $company, 100);
        $this->createStock($b, $company, 100);
        $customer = $this->makeCustomer($company);
        [$sale, $itemA] = $this->makeSale($company, $customer, $a, $b);
        $this->recordReturn($user, $sale, $itemA, 2);

        $sale->delete();

        $this->actingAs($user)->deleteJson("/api/trash/sales/{$sale->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cannot permanently delete a sale that has recorded returns.');

        $this->assertTrue($sale->fresh()->trashed());
        $this->assertEquals(1, SalesReturnItem::where('original_sale_item_id', $itemA->id)->count());
    }

    public function test_trash_force_delete_of_product_with_history_is_blocked(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $a = $this->makeProduct($company);
        $b = $this->makeProduct($company);
        $this->createStock($a, $company, 100);
        $this->createStock($b, $company, 100);
        $customer = $this->makeCustomer($company);
        $this->makeSale($company, $customer, $a, $b);

        $a->delete();

        $this->actingAs($user)->deleteJson("/api/trash/products/{$a->id}")
            ->assertStatus(422)
            ->assertJsonPath('message', 'Cannot permanently delete a product that has transaction history.');

        $this->assertTrue($a->fresh()->trashed());
        $this->assertDatabaseHas('sale_items', ['product_id' => $a->id]);
    }

    public function test_trash_force_delete_of_clean_product_succeeds(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $product->delete();

        $this->actingAs($user)->deleteJson("/api/trash/products/{$product->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_po_update_blocked_when_any_grn_exists_even_zero_qty(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);

        $this->actingAs($user)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'ORDERED',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 10,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(201);
        $po = PurchaseOrder::latest('id')->firstOrFail();
        $poItem = $po->items()->firstOrFail();

        // A zero-quantity receipt still binds po_item_id — received_qty
        // alone must not be the only guard.
        $grn = GoodsReceivedNote::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'grn_number' => 'GRN-' . uniqid(),
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_date' => now()->toDateString(),
        ]);
        GoodsReceivedNoteItem::create([
            'goods_received_note_id' => $grn->id,
            'po_item_id' => $poItem->id,
            'product_id' => $product->id,
            'quantity_received' => 0,
            'gross_unit_cost' => 5,
            'net_unit_cost' => 5,
        ]);

        $this->assertEquals(0, (float) $poItem->fresh()->received_qty);

        $this->actingAs($user)->putJson("/api/purchase-orders/{$po->id}", [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'ORDERED',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 20,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Cannot edit a purchase order that has received items.');

        $this->assertDatabaseHas('purchase_order_items', ['id' => $poItem->id]);
        $this->assertDatabaseHas('goods_received_note_items', ['po_item_id' => $poItem->id]);
    }
}
