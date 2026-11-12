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

/**
 * Regression: FEFO must prefer the earliest-EXPIRING batch. A plain
 * `ORDER BY expiry_date ASC` sorts NULL first in MySQL/SQLite, which
 * silently sold never-expiring stock before dated stock — the inverse of
 * FEFO.
 */
class BatchFefoTest extends TestCase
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

    private function createLotProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'FEFO Product',
            'sku' => 'FEFO-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'lot_batch_tracking' => true,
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

    private function createBatch(Company $company, Product $product, string $no, ?string $expiry, float $qty): ProductBatch
    {
        return ProductBatch::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'batch_number' => $no,
            'expiry_date' => $expiry,
            'initial_quantity' => $qty,
            'current_quantity' => $qty,
            'unit_cost' => $product->cost_price,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_fefo_consumes_dated_batch_before_never_expiring_batch(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);

        // A never-expiring batch + one expiring tomorrow — ASC ordering
        // used to pick the NULL first.
        $neverBatch = $this->createBatch($company, $product, 'B-NEVER', null, 10);
        $datedBatch = $this->createBatch($company, $product, 'B-EXPIRING', now()->addDay()->toDateString(), 10);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 20,
            'reserved_quantity' => 0,
            'available_quantity' => 20,
        ]);

        $sale = Sale::create([
            'company_id' => $company->id,
            'customer_id' => $this->makeCustomer($company),
            'invoice_no' => Sale::generateInvoiceNo(),
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'payment_status' => 'UNPAID',
            'grand_total' => 10,
            'amount_paid' => 0,
            'balance_due' => 10,
        ]);
        \App\Models\POSbot\SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 10,
            'line_total' => 10,
        ]);

        $this->actingAs($user)->post("/api/sales/{$sale->id}/complete")->assertStatus(200);

        $item = $sale->items()->first();
        $this->assertSame($datedBatch->id, $item->batch_id, 'FEFO must consume the expiring batch, not the NULL-expiry one');
        $this->assertEqualsWithDelta(9.0, (float) $datedBatch->fresh()->current_quantity, 0.001);
        $this->assertEqualsWithDelta(10.0, (float) $neverBatch->fresh()->current_quantity, 0.001);
    }

    /**
     * Partial-coverage expiry guard: sellable batches cover only PART of a
     * batchless line, and the remainder can only exist as expired stock.
     * complete() used to assert just the FEFO leftover against
     * onHand−expired — which still counted the units FEFO had just
     * consumed, so the sale slipped expired stock out unattributed.
     * The whole line must be refused.
     */
    public function test_complete_refuses_line_when_only_expired_stock_covers_remainder(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);

        $sellable = $this->createBatch($company, $product, 'B-OK', now()->addWeek()->toDateString(), 150);
        $expired = $this->createBatch($company, $product, 'B-EXP', now()->subDay()->toDateString(), 10);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 160,
            'reserved_quantity' => 0,
            'available_quantity' => 160,
        ]);

        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => Sale::generateInvoiceNo(),
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'payment_status' => 'UNPAID',
            'grand_total' => 1600,
            'amount_paid' => 0,
            'balance_due' => 1600,
        ]);
        \App\Models\POSbot\SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 160,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 1600,
            'line_total' => 1600,
        ]);

        $this->actingAs($user)
            ->post("/api/sales/{$sale->id}/complete")
            ->assertStatus(422)
            ->assertJsonPath('message', "Only expired stock remains for {$product->name} at this location. Write it off via a stock adjustment before selling.");

        // The refusal happened before any deduction — nothing moved.
        $this->assertEqualsWithDelta(150.0, (float) $sellable->fresh()->current_quantity, 0.001);
        $this->assertEqualsWithDelta(160.0, (float) MasterProductStock::where('product_id', $product->id)->first()->quantity, 0.001);
        $this->assertSame('DRAFT', $sale->fresh()->status);
    }

    /**
     * Same hole through update(): a batchless draft line completed via the
     * edit form asserted only the FEFO remainder. The full qty minus units
     * grandfathered into already-expired batches must be unexpired-coverable.
     */
    public function test_update_refuses_completion_when_only_expired_stock_covers_remainder(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);

        $sellable = $this->createBatch($company, $product, 'B-OK', now()->addWeek()->toDateString(), 150);
        $expired = $this->createBatch($company, $product, 'B-EXP', now()->subDay()->toDateString(), 10);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 160,
            'reserved_quantity' => 0,
            'available_quantity' => 160,
        ]);

        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => Sale::generateDraftNo(),
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'payment_status' => 'UNPAID',
            'grand_total' => 1600,
            'amount_paid' => 0,
            'balance_due' => 1600,
        ]);
        $item = \App\Models\POSbot\SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 160,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 1600,
            'line_total' => 1600,
        ]);

        $this->actingAs($user)->putJson("/api/sales/{$sale->id}", [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'id' => $item->id,
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 160,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(422)
            ->assertJsonPath('message', "Only expired stock remains for {$product->name} at this location. Write it off via a stock adjustment before selling.");

        $this->assertEqualsWithDelta(150.0, (float) $sellable->fresh()->current_quantity, 0.001);
        $this->assertEqualsWithDelta(160.0, (float) MasterProductStock::where('product_id', $product->id)->first()->quantity, 0.001);
    }

    public function test_fefo_orders_earlier_expiry_first(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);

        $later = $this->createBatch($company, $product, 'B-LATER', now()->addDays(30)->toDateString(), 10);
        $sooner = $this->createBatch($company, $product, 'B-SOONER', now()->addDays(5)->toDateString(), 10);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 20,
            'reserved_quantity' => 0,
            'available_quantity' => 20,
        ]);

        $sale = Sale::create([
            'company_id' => $company->id,
            'customer_id' => $this->makeCustomer($company),
            'invoice_no' => Sale::generateInvoiceNo(),
            'sale_date' => now()->toDateString(),
            'status' => 'DRAFT',
            'payment_status' => 'UNPAID',
            'grand_total' => 10,
            'amount_paid' => 0,
            'balance_due' => 10,
        ]);
        \App\Models\POSbot\SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'unit_price' => 10,
            'unit_cost' => 5,
            'discount_type' => 'NONE',
            'discount_value' => 0,
            'discount_amount' => 0,
            'tax_rate' => 0,
            'tax_amount' => 0,
            'net_base' => 10,
            'line_total' => 10,
        ]);

        $this->actingAs($user)->post("/api/sales/{$sale->id}/complete")->assertStatus(200);

        $item = $sale->items()->first();
        $this->assertSame($sooner->id, $item->batch_id);
    }

    /**
     * #6 — expiry_tracking without lot_batch_tracking must still block
     * when only expired stock can cover the sale (was silently allowed).
     */
    public function test_expiry_tracked_non_lot_product_refuses_expired_only_stock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);
        $product->lot_batch_tracking = false;
        $product->expiry_tracking = true;
        $product->save();

        $this->createBatch($company, $product, 'B-OLD', now()->subDay()->toDateString(), 10);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 10,
            'reserved_quantity' => 0,
            'available_quantity' => 10,
        ]);

        $this->actingAs($user)->postJson('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => now()->toDateString(),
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
        ])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'expired'));
    }

    /**
     * #6 — store() FEFO-consumes the earliest-expiring batch for a
     * tracked product even when batch_id is not submitted.
     */
    public function test_store_auto_fefo_consumes_earliest_expiry_for_tracked_product(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);

        $this->createBatch($company, $product, 'B-LATER', now()->addDays(30)->toDateString(), 10);
        $sooner = $this->createBatch($company, $product, 'B-SOONER', now()->addDays(5)->toDateString(), 2);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 12,
            'reserved_quantity' => 0,
            'available_quantity' => 12,
        ]);

        $this->actingAs($user)->postJson('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 4,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(201);

        // Multi-batch split: 2 from B-SOONER, 2 from B-LATER.
        $item = \App\Models\POSbot\SaleItem::latest('id')->firstOrFail();
        $this->assertSame($sooner->id, $item->batch_id);
        $this->assertEqualsWithDelta(0.0, (float) \App\Models\POSbot\ProductBatch::where('batch_number', 'B-SOONER')->value('current_quantity'), 0.001);
        $this->assertEqualsWithDelta(8.0, (float) \App\Models\POSbot\ProductBatch::where('batch_number', 'B-LATER')->value('current_quantity'), 0.001);
    }

    /**
     * #4 — expiry decisions must use the company's calendar day, not the
     * server timezone: a batch "expiring tomorrow" in company time should
     * not be blocked at the sale at UTC midnight.
     */
    public function test_expiry_policy_today_uses_company_timezone(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $company->timezone = 'Pacific/Chatham'; // UTC+13:45 — ahead of UTC
        $company->save();

        \Illuminate\Support\Facades\Session::put('current_company_id', $company->id);

        $this->assertSame('Pacific/Chatham',
            \App\Support\BatchExpiryPolicy::today()->getTimezone()->getName());

        // Console/no-company context falls back to the app timezone.
        \Illuminate\Support\Facades\Session::forget('current_company_id');
        $this->assertSame(config('app.timezone'),
            \App\Support\BatchExpiryPolicy::today()->getTimezone()->getName());
    }

    /**
     * Per-batch attribution: a line spanning two lots records both splits,
     * and a resalable return re-enters each lot pro-rata — not wholesale
     * into the first batch.
     */
    public function test_multi_batch_line_splits_and_return_restores_pro_rata(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->createLotProduct($company);

        $batchA = $this->createBatch($company, $product, 'B-A', now()->addDays(30)->toDateString(), 10);
        $batchB = $this->createBatch($company, $product, 'B-B', now()->addDays(60)->toDateString(), 100);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 110,
            'reserved_quantity' => 0,
            'available_quantity' => 110,
        ]);

        $this->actingAs($user)->postJson('/api/sales', [
            'customer_id' => $this->makeCustomer($company),
            'sale_date' => now()->toDateString(),
            'price_type' => 'retail',
            'status' => 'COMPLETED',
            'items' => [[
                'product_id' => $product->id,
                'batch_id' => null,
                'quantity' => 20,
                'unit_price' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(201);

        $sale = \App\Models\POSbot\Sale::firstOrFail();
        $item = $sale->items()->firstOrFail();

        // Quantities + first-batch stamp are right…
        $this->assertSame($batchA->id, $item->batch_id);
        $this->assertEqualsWithDelta(0.0, (float) $batchA->fresh()->current_quantity, 0.001);
        $this->assertEqualsWithDelta(90.0, (float) $batchB->fresh()->current_quantity, 0.001);

        // …and the full attribution is recorded per lot.
        $splits = $item->batchSplits()->orderBy('batch_id')->get();
        $this->assertCount(2, $splits);
        $splitMap = $splits->mapWithKeys(fn ($s) => [$s->batch_id => (float) $s->quantity]);
        $this->assertEqualsWithDelta(10.0, $splitMap[$batchA->id], 0.001);
        $this->assertEqualsWithDelta(10.0, $splitMap[$batchB->id], 0.001);

        // Return half the line resalable — pro-rata, not all into B-A.
        $this->actingAs($user)->postJson('/api/sales-returns', [
            'sale_id' => $sale->id,
            'return_date' => now()->toDateString(),
            'reason' => 'CUSTOMER_RETURN',
            'items' => [[
                'sale_item_id' => $item->id,
                'quantity' => 10,
                'condition' => 'RESALABLE',
            ]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(5.0, (float) $batchA->fresh()->current_quantity, 0.001);
        $this->assertEqualsWithDelta(95.0, (float) $batchB->fresh()->current_quantity, 0.001);
    }
}
