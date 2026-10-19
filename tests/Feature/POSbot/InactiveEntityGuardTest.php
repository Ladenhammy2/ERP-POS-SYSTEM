<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * is_active enforcement — pickers hide inactive records but the plain
 * exists rule still accepts them, so a crafted request could keep
 * transacting with deactivated parties. assertActive() closes that on
 * new references while grandfathering lines already on a document.
 */
class InactiveEntityGuardTest extends TestCase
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

    private function makeProduct(Company $company, bool $active = true): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => $active,
        ]);
    }

    private function makeSupplier(Company $company, bool $active = true): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => $active,
        ]);
    }

    private function saleLine(Product $product): array
    {
        return [
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'discount_type' => 'NONE',
            'discount_value' => 0,
        ];
    }

    public function test_sale_create_rejects_inactive_product(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, active: false);

        $this->actingAs($user)->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'items' => [$this->saleLine($product)],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $product->name);

        $this->assertSame(0, Sale::count());
    }

    public function test_draft_sale_update_keeps_deactivated_line_but_rejects_new_inactive(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $kept = $this->makeProduct($company);
        $swapped = $this->makeProduct($company, active: false);

        $this->actingAs($user)->postJson('/api/sales', [
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'items' => [$this->saleLine($kept)],
        ])->assertStatus(201);
        $sale = Sale::latest('id')->firstOrFail();

        // Product deactivated after the draft was created — keeping the
        // line must stay legal.
        $kept->update(['is_active' => false]);

        $this->actingAs($user)->putJson("/api/sales/{$sale->id}", [
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'items' => [$this->saleLine($kept)],
        ])->assertStatus(200);

        // Introducing a different inactive product is refused.
        $this->actingAs($user)->putJson("/api/sales/{$sale->id}", [
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'items' => [$this->saleLine($kept), $this->saleLine($swapped)],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $swapped->name);
    }

    public function test_purchase_order_rejects_inactive_supplier_and_product(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company, active: false);
        $product = $this->makeProduct($company);

        $this->actingAs($user)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 5,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $supplier->name);

        // Same for an inactive product with an active supplier.
        $activeSupplier = $this->makeSupplier($company);
        $inactiveProduct = $this->makeProduct($company, active: false);

        $this->actingAs($user)->postJson('/api/purchase-orders', [
            'supplier_id' => $activeSupplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $inactiveProduct->id,
                'ordered_qty' => 5,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $inactiveProduct->name);

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_po_update_allows_keeping_deactivated_supplier_but_rejects_swap(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company);
        $otherSupplier = $this->makeSupplier($company, active: false);
        $product = $this->makeProduct($company);

        $this->actingAs($user)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 5,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(201);
        $po = PurchaseOrder::latest('id')->firstOrFail();

        // Deactivate after creation — an open PO keeping its supplier
        // must stay editable.
        $supplier->update(['is_active' => false]);

        $this->actingAs($user)->putJson("/api/purchase-orders/{$po->id}", [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 8,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(200);

        // Swapping to a different inactive supplier is refused.
        $this->actingAs($user)->putJson("/api/purchase-orders/{$po->id}", [
            'supplier_id' => $otherSupplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 8,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $otherSupplier->name);
    }

    public function test_quotation_and_proforma_reject_inactive_product(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, active: false);
        $line = [
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'discount_type' => 'NONE',
            'discount_value' => 0,
        ];

        $this->actingAs($user)->postJson('/api/quotations', [
            'quote_date' => now()->toDateString(),
            'valid_until' => now()->addDays(30)->toDateString(),
            'items' => [$line],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $product->name);

        $this->actingAs($user)->postJson('/api/proformas', [
            'proforma_date' => now()->toDateString(),
            'items' => [$line],
        ])->assertStatus(422)
            ->assertJsonPath('message', 'Inactive records cannot be used: ' . $product->name);
    }

    public function test_stock_adjustment_still_allows_inactive_product(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        // Deactivated stock still needs write-offs/transfers — the stock
        // ops surfaces stay open by design.
        $product = $this->makeProduct($company, active: false);

        $this->actingAs($user)->postJson('/api/stock-adjustments', [
            'adjustment_date' => now()->toDateString(),
            'status' => 'draft',
            'items' => [[
                'product_id' => $product->id,
                'direction' => 'ADD',
                'adjusted_quantity' => 1,
                'reason' => 'CORRECTION',
            ]],
        ])->assertStatus(201);
    }
}
