<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Restoring a trashed sale/adjustment re-applies its stock effect inside
 * the restore transaction. That deduction must be guarded: if the stock
 * has since been sold or moved elsewhere, the restore must fail with a
 * reasoned 422 — never silently clamp at zero (which would leave
 * inventory overstated) and never a raw 500.
 */
class TrashRestoreGuardTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $admin->companies()->attach($company);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);
        Session::put('current_branch_id', $branch->id);

        return [$admin, $company, $branch];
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

    private function seedStock(Product $product, Branch $branch, Company $company, float $qty): void
    {
        MasterProductStock::getOrCreateForLocation($product->id, $branch->id, $company->id)
            ->addQuantity($qty);
    }

    private function stockQty(Product $product, Branch $branch, Company $company): float
    {
        return (float) (MasterProductStock::withoutGlobalScope('branch')
            ->where('company_id', $company->id)
            ->where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->value('quantity') ?? 0);
    }

    private function completedSale(User $user, Product $product, float $qty): Sale
    {
        $response = $this->actingAs($user)->postJson('/api/sales', [
            'customer_id' => Customer::create([
                'company_id' => $product->company_id,
                'name' => 'Customer ' . uniqid(),
                'code' => 'CUST-' . uniqid(),
                'is_active' => true,
            ])->id,
            'sale_date' => '2026-10-30',
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => $qty,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ]);
        $response->assertStatus(201);

        return Sale::latest('id')->first();
    }

    public function test_sale_restore_fails_cleanly_when_stock_no_longer_covers_it(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 5);

        $sale = $this->completedSale($admin, $product, 5);
        $this->assertSame(0.0, $this->stockQty($product, $branch, $company));

        // Trashing the sale re-adds its stock — now 5 again.
        $this->actingAs($admin)->deleteJson("/api/sales/{$sale->id}")->assertStatus(200);
        $this->assertSame(5.0, $this->stockQty($product, $branch, $company));

        // Three units are sold/moved elsewhere while it sits in the bin.
        MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)->where('branch_id', $branch->id)
            ->update(['quantity' => 2, 'available_quantity' => 2]);

        $response = $this->actingAs($admin)->postJson("/api/trash/sales/{$sale->id}/restore");

        $response->assertStatus(422);
        $this->assertStringContainsString('insufficient stock', $response->json('message'));
        $this->assertNotNull($sale->fresh()->deleted_at);
        $this->assertSame(2.0, $this->stockQty($product, $branch, $company));
    }

    public function test_sale_restore_succeeds_when_stock_covers_it(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 5);

        $sale = $this->completedSale($admin, $product, 5);
        $this->actingAs($admin)->deleteJson("/api/sales/{$sale->id}")->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/trash/sales/{$sale->id}/restore")
            ->assertStatus(200);

        $this->assertNull($sale->fresh()->deleted_at);
        $this->assertSame(0.0, $this->stockQty($product, $branch, $company));
    }

    public function test_adjustment_subtract_restore_fails_cleanly_when_stock_low(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 10);

        // Posted SUBTRACT 8 → stock 2. (API can't delete posted rows, so
        // land it in the bin directly — the path reApplyAdjustmentStock
        // exists for.)
        $this->actingAs($admin)->postJson('/api/stock-adjustments', [
            'branch_id' => $branch->id,
            'adjustment_date' => '2026-10-30',
            'status' => 'posted',
            'items' => [[
                'product_id' => $product->id,
                'direction' => 'SUBTRACT',
                'adjusted_quantity' => 8,
                'reason' => 'SHRINKAGE',
            ]],
        ])->assertStatus(201);
        $this->assertSame(2.0, $this->stockQty($product, $branch, $company));

        $adjustment = StockAdjustmentHeader::latest('id')->first();
        $adjustment->delete();
        $this->assertNotNull($adjustment->fresh()->deleted_at);

        // The two remaining units leave while it's in the bin — the
        // SUBTRACT can no longer be re-applied.
        MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)->where('branch_id', $branch->id)
            ->update(['quantity' => 1, 'available_quantity' => 1]);

        $response = $this->actingAs($admin)->postJson("/api/trash/stock_adjustments/{$adjustment->id}/restore");

        $response->assertStatus(422);
        $this->assertStringContainsString('insufficient stock', $response->json('message'));
        $this->assertNotNull($adjustment->fresh()->deleted_at);
        $this->assertSame(1.0, $this->stockQty($product, $branch, $company));
    }

    public function test_received_po_restore_re_adds_stock_and_grns(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $supplier = Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);

        $this->actingAs($admin)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-30',
            'status' => 'ORDERED',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 6,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(201);
        $po = PurchaseOrder::latest('id')->firstOrFail();
        $poItem = $po->items()->firstOrFail();

        // Receive 4 — stock arrives.
        $this->actingAs($admin)->postJson('/api/grns', [
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_date' => '2026-10-30',
            'items' => [[
                'po_item_id' => $poItem->id,
                'product_id' => $poItem->product_id,
                'receiving_now' => 4,
                'gross_unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(201);
        $this->assertSame(4.0, $this->stockQty($product, $branch, $company));

        // Trash the PO — delete reverses the receipt.
        $this->actingAs($admin)->deleteJson("/api/purchase-orders/{$po->id}")->assertStatus(200);
        $this->assertSame(0.0, $this->stockQty($product, $branch, $company));

        // Restore — stock comes back, the GRN is un-trashed, movement logs
        // must use the real PURCHASE_RECEIPT type (a wrong value 500s here).
        $this->actingAs($admin)->postJson("/api/trash/purchases/{$po->id}/restore")
            ->assertStatus(200);

        $this->assertNull($po->fresh()->deleted_at);
        $this->assertSame(4.0, $this->stockQty($product, $branch, $company));
        $this->assertSame(1, GoodsReceivedNote::where('purchase_order_id', $po->id)
            ->whereNull('deleted_at')->count());
    }
}
