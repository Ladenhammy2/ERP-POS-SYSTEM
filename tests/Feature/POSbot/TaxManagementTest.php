<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\TaxRate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * F2 remediation — server-authoritative tax.
 *
 * The client may submit tax_rate/order_tax_rate numerics for compat, but the
 * applied rate always comes from the configured tax_rates rows: product
 * default, stored line snapshot (update), or an id-based override gated by
 * sales.tax_override.
 */
class TaxManagementTest extends TestCase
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

    private function makeRate(Company $company, string $name, float $rate, bool $active = true): TaxRate
    {
        return TaxRate::forceCreate([
            'company_id' => $company->id,
            'name' => $name,
            'rate' => $rate,
            'is_group' => false,
            'is_active' => $active,
        ]);
    }

    private function makeProduct(Company $company, ?TaxRate $rate = null, string $taxType = 'exclusive'): Product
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
            'tax_rate_id' => $rate?->id,
            'tax_type' => $taxType,
            'tax_inclusive' => $taxType === 'inclusive',
        ]);
    }

    private function makeRestrictedUser(Company $company, array $permissionCodes): User
    {
        $role = Role::create(['name' => 'Cashier', 'code' => 'cashier', 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::create(['name' => $code, 'code' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => 'cashier']);
        $user->companies()->attach($company);

        return $user;
    }

    private function salePayload(Product $product, array $overrides = []): array
    {
        return array_merge([
            'customer_id' => null,
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => 2,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ], $overrides);
    }

    // --- Item-level authority -------------------------------------------------

    public function test_sale_applies_product_tax_rate_and_ignores_client_percentage(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $rate = $this->makeRate($company, 'VAT@10%', 10);
        $product = $this->makeProduct($company, $rate);

        // Tampered request claims 0% — the configured 10% must win.
        $response = $this->actingAs($user)->post('/api/sales', $this->salePayload($product));

        $response->assertStatus(201);

        $item = SaleItem::query()->firstOrFail();
        $this->assertSame(10.0, (float) $item->tax_rate);
        $this->assertSame($rate->id, (int) $item->tax_rate_id);
        $this->assertEqualsWithDelta(2.0, (float) $item->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(22.0, (float) $item->line_total, 0.0001);

        $sale = Sale::query()->firstOrFail();
        $this->assertEqualsWithDelta(2.0, (float) $sale->tax_total, 0.0001);
        $this->assertEqualsWithDelta(22.0, (float) $sale->grand_total, 0.0001);
    }

    public function test_inflated_client_tax_rate_is_also_ignored(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $rate = $this->makeRate($company, 'VAT@10%', 10);
        $product = $this->makeProduct($company, $rate);

        $payload = $this->salePayload($product);
        $payload['items'][0]['tax_rate'] = 99;

        $this->actingAs($user)->post('/api/sales', $payload)->assertStatus(201);

        $item = SaleItem::query()->firstOrFail();
        $this->assertSame(10.0, (float) $item->tax_rate);
        $this->assertEqualsWithDelta(2.0, (float) $item->tax_amount, 0.0001);
    }

    public function test_inclusive_product_extracts_tax_from_price(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $rate = $this->makeRate($company, 'VAT@10%', 10);
        $product = $this->makeProduct($company, $rate, 'inclusive');
        $product->update(['selling_price' => 110]);

        $payload = $this->salePayload($product);
        $payload['items'][0]['quantity'] = 1;
        $payload['items'][0]['unit_price'] = 110;

        $this->actingAs($user)->post('/api/sales', $payload)->assertStatus(201);

        $item = SaleItem::query()->firstOrFail();
        // 110 inclusive @10% → net 100 + tax 10, line stays 110.
        $this->assertEqualsWithDelta(100.0, (float) $item->net_base, 0.0001);
        $this->assertEqualsWithDelta(10.0, (float) $item->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(110.0, (float) $item->line_total, 0.0001);
    }

    public function test_untaxed_product_stays_untaxed(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, null);

        $payload = $this->salePayload($product);
        $payload['items'][0]['tax_rate'] = 25; // tampered — must not apply

        $this->actingAs($user)->post('/api/sales', $payload)->assertStatus(201);

        $item = SaleItem::query()->firstOrFail();
        $this->assertSame(0.0, (float) $item->tax_rate);
        $this->assertNull($item->tax_rate_id);
        $this->assertEqualsWithDelta(0.0, (float) $item->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(20.0, (float) $item->line_total, 0.0001);
    }

    // --- Overrides ------------------------------------------------------------

    public function test_line_tax_override_requires_sales_tax_override_permission(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $default = $this->makeRate($company, 'VAT@10%', 10);
        $other = $this->makeRate($company, 'Reduced@5%', 5);
        $product = $this->makeProduct($company, $default);

        $cashier = $this->makeRestrictedUser($company, ['sales.create']);

        $payload = $this->salePayload($product);
        $payload['items'][0]['tax_rate_id'] = $other->id;

        $response = $this->actingAs($cashier)->post('/api/sales', $payload);

        $response->assertStatus(403);
        $response->assertJson(['tax_override_required' => true]);
        $this->assertSame(0, Sale::query()->count());
    }

    public function test_authorized_line_tax_override_applies(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $default = $this->makeRate($company, 'VAT@10%', 10);
        $other = $this->makeRate($company, 'Reduced@5%', 5);
        $product = $this->makeProduct($company, $default);

        $payload = $this->salePayload($product);
        $payload['items'][0]['tax_rate_id'] = $other->id;

        $this->actingAs($user)->post('/api/sales', $payload)->assertStatus(201);

        $item = SaleItem::query()->firstOrFail();
        $this->assertSame(5.0, (float) $item->tax_rate);
        $this->assertSame($other->id, (int) $item->tax_rate_id);
        $this->assertEqualsWithDelta(1.0, (float) $item->tax_amount, 0.0001);
    }

    public function test_inactive_tax_rate_id_is_rejected(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $inactive = $this->makeRate($company, 'Old VAT', 10, false);
        $product = $this->makeProduct($company, null);

        $payload = $this->salePayload($product);
        $payload['items'][0]['tax_rate_id'] = $inactive->id;

        $response = $this->actingAs($user)->postJson('/api/sales', $payload);

        $response->assertStatus(422);
        $this->assertSame(0, Sale::query()->count());
    }

    public function test_cross_company_tax_rate_id_is_rejected(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $otherCompany = Company::create(['name' => 'Other', 'is_active' => true]);
        $foreign = $this->makeRate($otherCompany, 'Foreign VAT', 15);
        $product = $this->makeProduct($company, null);

        $payload = $this->salePayload($product);
        $payload['items'][0]['tax_rate_id'] = $foreign->id;

        $this->actingAs($user)->postJson('/api/sales', $payload)->assertStatus(422);
    }

    // --- Order-level tax ------------------------------------------------------

    public function test_order_tax_derived_from_configured_rate(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $orderRate = $this->makeRate($company, 'Order Tax 8%', 8);
        $product = $this->makeProduct($company, null);

        $payload = $this->salePayload($product);
        $payload['order_tax_rate_id'] = $orderRate->id;
        $payload['order_tax_rate'] = 0; // tampered low — ignored

        $this->actingAs($user)->post('/api/sales', $payload)->assertStatus(201);

        $sale = Sale::query()->firstOrFail();
        $this->assertSame($orderRate->id, (int) $sale->order_tax_rate_id);
        $this->assertSame(8.0, (float) $sale->order_tax_rate);
        $this->assertEqualsWithDelta(1.6, (float) $sale->order_tax_amount, 0.0001);
    }

    public function test_tampered_order_tax_rate_without_id_applies_nothing(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, null);

        $payload = $this->salePayload($product);
        $payload['order_tax_rate'] = 50; // no configured id — ignored

        $this->actingAs($user)->post('/api/sales', $payload)->assertStatus(201);

        $sale = Sale::query()->firstOrFail();
        $this->assertNull($sale->order_tax_rate_id);
        $this->assertEqualsWithDelta(0.0, (float) $sale->order_tax_amount, 0.0001);
    }

    // --- Snapshot preservation on update --------------------------------------

    public function test_update_preserves_stored_tax_snapshot_after_rate_change(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $rate = $this->makeRate($company, 'VAT@10%', 10);
        $product = $this->makeProduct($company, $rate);

        $this->actingAs($user)->post('/api/sales', $this->salePayload($product))->assertStatus(201);
        $sale = Sale::query()->firstOrFail();
        $item = $sale->items->first();

        // The configured rate changes later — history must not re-rate.
        $rate->update(['rate' => 20]);

        $payload = $this->salePayload($product);
        $payload['items'][0]['id'] = $item->id;
        $payload['items'][0]['quantity'] = 3;

        $this->actingAs($user)->put("/api/sales/{$sale->id}", $payload)->assertStatus(200);

        $item->refresh();
        $this->assertSame(10.0, (float) $item->tax_rate);
        $this->assertEqualsWithDelta(3.0, (float) $item->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(33.0, (float) $item->line_total, 0.0001);
    }

    // --- Tax groups -----------------------------------------------------------

    public function test_tax_group_effective_rate_is_sum_of_components(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cgst = $this->makeRate($company, 'CGST@9%', 9);
        $sgst = $this->makeRate($company, 'SGST@9%', 9);

        $response = $this->actingAs($user)->postJson('/api/tax-rates', [
            'name' => 'GST Group',
            'rate' => 0,
            'is_group' => true,
            'is_active' => true,
            'sub_tax_ids' => [$cgst->id, $sgst->id],
        ]);

        $response->assertStatus(201);
        $group = TaxRate::query()->where('name', 'GST Group')->firstOrFail();
        $this->assertTrue((bool) $group->is_group);
        $this->assertEqualsWithDelta(18.0, $group->effectiveRate(), 0.0001);
    }

    public function test_tax_group_rejects_group_components(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $cgst = $this->makeRate($company, 'CGST@9%', 9);
        $sgst = $this->makeRate($company, 'SGST@9%', 9);
        $group = TaxRate::create([
            'company_id' => $company->id,
            'name' => 'GST',
            'rate' => 18,
            'is_group' => true,
            'is_active' => true,
        ]);
        $group->subTaxes()->sync([$cgst->id, $sgst->id]);

        $response = $this->actingAs($user)->postJson('/api/tax-rates', [
            'name' => 'Nested Group',
            'rate' => 0,
            'is_group' => true,
            'is_active' => true,
            'sub_tax_ids' => [$cgst->id, $group->id],
        ]);

        $response->assertStatus(422);
    }

    // --- Purchases ------------------------------------------------------------

    public function test_purchase_order_uses_configured_tax_not_client_percentage(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $rate = $this->makeRate($company, 'Input VAT 10%', 10);
        $supplier = Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier',
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
        $product = $this->makeProduct($company, null);

        $response = $this->actingAs($user)->post('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 10,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,           // tampered — ignored
                'tax_rate_id' => $rate->id, // authoritative
            ]],
            'order_tax_rate' => 50, // tampered — ignored, no id
        ]);

        $response->assertStatus(201);

        $order = PurchaseOrder::query()->firstOrFail();
        $item = $order->items->first();
        $this->assertSame(10.0, (float) $item->tax_rate);
        $this->assertSame($rate->id, (int) $item->tax_rate_id);
        $this->assertEqualsWithDelta(5.0, (float) $item->tax_amount, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $order->order_tax_amount, 0.0001);
    }

    // --- Tax report -----------------------------------------------------------

    public function test_tax_report_aggregates_output_input_and_net(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $rate = $this->makeRate($company, 'VAT@10%', 10);
        $product = $this->makeProduct($company, $rate);
        $supplier = Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier',
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);

        // Completed sale: 20 net + 2 output tax. Named customer — an unpaid
        // completed sale needs a credit identity.
        $salePayload = $this->salePayload($product, [
            'status' => 'COMPLETED',
            'customer_id' => Customer::create([
                'company_id' => $company->id,
                'name' => 'Customer ' . uniqid(),
                'code' => 'CUST-' . uniqid(),
                'is_active' => true,
            ])->id,
        ]);
        $this->actingAs($user)->post('/api/sales', $salePayload)->assertStatus(201);

        // Received purchase: 50 cost + 5 input tax.
        $this->actingAs($user)->post('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => now()->toDateString(),
            'status' => 'PENDING',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 10,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate_id' => $rate->id,
            ]],
        ])->assertStatus(201);
        PurchaseOrder::query()->firstOrFail()->update(['status' => 'FULLY_RECEIVED']);

        $response = $this->actingAs($user)->getJson('/api/tax-reports');
        $response->assertStatus(200);

        $summary = $response->json('data.summary');
        $this->assertEqualsWithDelta(2.0, (float) $summary['output_item_tax'], 0.0001);
        $this->assertEqualsWithDelta(5.0, (float) $summary['input_tax'], 0.0001);
        $this->assertEqualsWithDelta(-3.0, (float) $summary['net_payable'], 0.0001);

        $bucket = collect($response->json('data.by_rate'))->firstWhere('tax_rate_id', $rate->id);
        $this->assertNotNull($bucket);
        $this->assertEqualsWithDelta(2.0, (float) $bucket['output_tax'], 0.0001);
        $this->assertEqualsWithDelta(5.0, (float) $bucket['input_tax'], 0.0001);
    }
}
