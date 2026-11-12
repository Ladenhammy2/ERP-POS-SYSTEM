<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * GRN receiving integrity — every received line must bind to a PO item of
 * THIS order with the same product, receiving cannot exceed the ordered
 * remainder, and an existing batch may only gain quantity — never new
 * dates or a new unit cost (supplying an expired batch's number must not
 * launder dead stock back into sellable).
 */
class GoodsReceivedNoteTest extends TestCase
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
            'type' => 'product',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function makeSupplier(Company $company): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
    }

    private function makeOrder(User $user, Company $company, Supplier $supplier, Product $product, float $qty = 10): PurchaseOrder
    {
        $this->actingAs($user)->postJson('/api/purchase-orders', [
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-28',
            'status' => 'ORDERED',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => $qty,
                'unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
                'tax_rate' => 0,
            ]],
        ])->assertStatus(201);

        return PurchaseOrder::latest('id')->firstOrFail();
    }

    private function receivePayload(PurchaseOrder $po, array $itemOverrides = []): array
    {
        $poItem = $po->items()->firstOrFail();

        return [
            'purchase_order_id' => $po->id,
            'supplier_id' => $po->supplier_id,
            'received_date' => '2026-10-28',
            'items' => [array_merge([
                'po_item_id' => $poItem->id,
                'product_id' => $poItem->product_id,
                'receiving_now' => 4,
                'gross_unit_cost' => 5,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ], $itemOverrides)],
        ];
    }

    public function test_valid_receipt_updates_stock_and_received_qty(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po))
            ->assertStatus(201);

        $this->assertEqualsWithDelta(4.0, (float) $po->items()->firstOrFail()->received_qty, 0.0001);
        $this->assertSame('PARTIALLY_RECEIVED', $po->fresh()->status);
        $this->assertEqualsWithDelta(4.0,
            (float) MasterProductStock::where('product_id', $product->id)->firstOrFail()->quantity, 0.0001);
    }

    public function test_over_receipt_is_rejected(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product, qty: 10);

        $this->actingAs($admin)->postJson('/api/grns',
            $this->receivePayload($po, ['receiving_now' => 11]))
            ->assertStatus(422);

        $this->assertSame(0, GoodsReceivedNote::count());
        $this->assertEqualsWithDelta(0.0, (float) $po->items()->firstOrFail()->received_qty, 0.0001);
    }

    public function test_cumulative_receipts_cannot_exceed_ordered(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product, qty: 10);

        $this->actingAs($admin)->postJson('/api/grns',
            $this->receivePayload($po, ['receiving_now' => 6]))->assertStatus(201);

        // 6 received, 4 outstanding — a second receipt of 5 overruns.
        $this->actingAs($admin)->postJson('/api/grns',
            $this->receivePayload($po->fresh(), ['receiving_now' => 5]))
            ->assertStatus(422);

        $this->assertSame(1, GoodsReceivedNote::count());
        $this->assertEqualsWithDelta(6.0, (float) $po->items()->firstOrFail()->received_qty, 0.0001);
    }

    public function test_po_item_from_another_order_is_rejected(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po1 = $this->makeOrder($admin, $company, $supplier, $product);
        $po2 = $this->makeOrder($admin, $company, $supplier, $product);

        $foreignItem = $po2->items()->firstOrFail();

        $this->actingAs($admin)->postJson('/api/grns',
            $this->receivePayload($po1, ['po_item_id' => $foreignItem->id]))
            ->assertStatus(422);

        $this->assertSame(0, GoodsReceivedNote::count());
    }

    public function test_product_id_must_match_the_po_item(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $other = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns',
            $this->receivePayload($po, ['product_id' => $other->id]))
            ->assertStatus(422);

        $this->assertSame(0, GoodsReceivedNote::count());
    }

    public function test_supplier_must_match_the_po(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $other = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $payload = $this->receivePayload($po);
        $payload['supplier_id'] = $other->id;

        $this->actingAs($admin)->postJson('/api/grns', $payload)
            ->assertStatus(422)
            ->assertJsonPath('supplier_mismatch', true);

        $this->assertSame(0, GoodsReceivedNote::count());
    }

    public function test_receiving_into_existing_batch_adds_quantity_and_blends_cost(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $batch = ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'LOT-1',
            'branch_id' => null,
            'mfg_date' => '2026-01-01',
            'expiry_date' => '2027-01-01',
            'initial_quantity' => 3,
            'current_quantity' => 3,
            'unit_cost' => 5,
        ]);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'batch_no' => 'LOT-1',
            'gross_unit_cost' => 99, // blends batch-level WAC: (3×5 + 4×99)/7
        ]))->assertStatus(201);

        $batch->refresh();
        // Top-up grows initial_quantity too — consumed % must stay a real
        // fraction of lifetime received, not go negative.
        $this->assertEqualsWithDelta(7.0, (float) $batch->initial_quantity, 0.0001);
        $this->assertEqualsWithDelta(7.0, (float) $batch->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(411.0 / 7.0, (float) $batch->unit_cost, 0.001);
        $this->assertSame('2027-01-01', $batch->expiry_date->toDateString());
    }

    public function test_conflicting_dates_on_existing_batch_mint_a_derived_lot(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'LOT-2',
            'branch_id' => null,
            'expiry_date' => '2027-01-01',
            'initial_quantity' => 3,
            'current_quantity' => 3,
            'unit_cost' => 5,
        ]);

        // Same batch number, different expiry → a different physical lot:
        // mint a derived identity (LOT-2-GRN-{n}) instead of rejecting.
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'batch_no' => 'LOT-2',
            'expiry_date' => '2028-06-01',
        ]))->assertStatus(201);

        $grn = GoodsReceivedNote::firstOrFail();
        $derived = ProductBatch::where('batch_number', "LOT-2-{$grn->grn_number}")->firstOrFail();
        $this->assertSame('2028-06-01', $derived->expiry_date->toDateString());
        $this->assertEqualsWithDelta(4.0, (float) $derived->current_quantity, 0.0001);

        // The original batch is untouched — never re-dated or topped up.
        $original = ProductBatch::where('batch_number', 'LOT-2')->firstOrFail();
        $this->assertSame('2027-01-01', $original->expiry_date->toDateString());
        $this->assertEqualsWithDelta(3.0, (float) $original->current_quantity, 0.0001);

        // The GRN item records the resolved (derived) number so the delete
        // path reverses the right batch.
        $this->assertSame("LOT-2-{$grn->grn_number}",
            $grn->items()->firstOrFail()->batch_no);
    }

    public function test_repeat_receipt_of_derived_lot_tops_it_up(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);

        ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'LOT-3',
            'branch_id' => null,
            'expiry_date' => '2027-01-01',
            'initial_quantity' => 3,
            'current_quantity' => 3,
            'unit_cost' => 5,
        ]);

        // Two separate POs, both typing "LOT-3" with the conflicting date —
        // the second must find and top up the derived lot from the first.
        $po1 = $this->makeOrder($admin, $company, $supplier, $product);
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po1, [
            'batch_no' => 'LOT-3',
            'expiry_date' => '2028-06-01',
        ]))->assertStatus(201);

        $grn1 = GoodsReceivedNote::firstOrFail();
        $derivedNo = "LOT-3-{$grn1->grn_number}";

        $po2 = $this->makeOrder($admin, $company, $supplier, $product);
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po2, [
            'batch_no' => 'LOT-3',
            'expiry_date' => '2028-06-01',
        ]))->assertStatus(201);

        // Same derived lot topped up — no third batch was minted.
        $derived = ProductBatch::where('batch_number', $derivedNo)->firstOrFail();
        $this->assertEqualsWithDelta(8.0, (float) $derived->current_quantity, 0.0001);
        $this->assertSame(2, ProductBatch::where('product_id', $product->id)->count());
    }

    public function test_receiving_into_expired_batch_is_rejected(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'DEAD-1',
            'branch_id' => null,
            'expiry_date' => '2020-01-01',
            'initial_quantity' => 3,
            'current_quantity' => 3,
            'unit_cost' => 5,
        ]);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'batch_no' => 'DEAD-1',
        ]))->assertStatus(422);

        $this->assertSame(0, GoodsReceivedNote::count());
        $this->assertEqualsWithDelta(3.0,
            (float) ProductBatch::where('batch_number', 'DEAD-1')->firstOrFail()->current_quantity, 0.0001);
    }

    // ── P10: sold-stock check precision ──────────────────────────────────

    private function recordSale(Company $company, User $actor, Product $product, ?int $batchId, string $status): void
    {
        $sale = Sale::create([
            'company_id' => $company->id,
            'invoice_no' => 'INV-' . uniqid(),
            'sale_date' => '2026-10-28',
            'status' => $status,
            'grand_total' => 10,
            'created_by' => $actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id,
            'product_id' => $product->id,
            'batch_id' => $batchId,
            'quantity' => 1,
            'unit_price' => 10,
        ]);
    }

    public function test_draft_sale_of_product_does_not_block_grn_delete(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'batch_no' => 'LOT-A',
        ]))->assertStatus(201);
        $grn = GoodsReceivedNote::firstOrFail();
        $batch = ProductBatch::where('batch_number', 'LOT-A')->firstOrFail();

        $this->recordSale($company, $admin, $product, $batch->id, 'DRAFT');

        $this->actingAs($admin)->deleteJson("/api/grns/{$grn->id}")->assertStatus(200);
        $this->assertSoftDeleted('goods_received_notes', ['id' => $grn->id]);
    }

    public function test_completed_sale_from_another_batch_does_not_block(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'batch_no' => 'LOT-A',
        ]))->assertStatus(201);
        $grn = GoodsReceivedNote::firstOrFail();

        // Stock was sold from a different batch (a different receipt).
        $otherBatch = ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'LOT-OTHER',
            'branch_id' => null,
            'initial_quantity' => 5,
            'current_quantity' => 0,
            'unit_cost' => 5,
        ]);
        $this->recordSale($company, $admin, $product, $otherBatch->id, 'COMPLETED');

        $this->actingAs($admin)->deleteJson("/api/grns/{$grn->id}")->assertStatus(200);
    }

    public function test_completed_sale_from_same_batch_blocks_grn_delete(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'batch_no' => 'LOT-A',
        ]))->assertStatus(201);
        $grn = GoodsReceivedNote::firstOrFail();
        $batch = ProductBatch::where('batch_number', 'LOT-A')->firstOrFail();

        $this->recordSale($company, $admin, $product, $batch->id, 'COMPLETED');

        $this->actingAs($admin)->deleteJson("/api/grns/{$grn->id}")->assertStatus(422);
        $this->assertDatabaseHas('goods_received_notes', ['id' => $grn->id, 'deleted_at' => null]);
    }

    public function test_unbatched_completed_sale_blocks_grn_delete(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        // Unnamed line — receipt mints the implicit GRN-{no}-{pid} batch.
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po))->assertStatus(201);
        $grn = GoodsReceivedNote::firstOrFail();

        $this->recordSale($company, $admin, $product, null, 'COMPLETED');

        $this->actingAs($admin)->deleteJson("/api/grns/{$grn->id}")->assertStatus(422);
    }

    // ── P11: billed-cost deviation audit ─────────────────────────────────

    public function test_cost_deviation_over_threshold_is_audit_logged(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product); // ordered cost 5

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'gross_unit_cost' => 10, // +100% vs the ordered 5
        ]))->assertStatus(201);

        $log = AuditLog::where('action', 'cost_deviation')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame('GoodsReceivedNote', $log->subject_type);
        $this->assertEqualsWithDelta(100.0, (float) $log->new_values['deviations'][0]['deviation_pct'], 0.01);
    }

    public function test_cost_within_threshold_is_not_audit_logged(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'gross_unit_cost' => 5.5, // +10% — inside the 25% threshold
        ]))->assertStatus(201);

        $this->assertSame(0, AuditLog::where('action', 'cost_deviation')->count());
    }

    // ── P9: payment delete is atomic and recalculates ────────────────────

    public function test_purchase_payment_delete_recalculates_totals(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'receiving_now' => 10,
        ]))->assertStatus(201);

        $this->actingAs($admin)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-28',
            'amount' => 50,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);
        $payment = PurchasePayment::firstOrFail();
        $this->assertSame(50.0, (float) $po->fresh()->total_paid);

        $this->actingAs($admin)->deleteJson("/api/purchase-orders/{$po->id}/payments/{$payment->id}")
            ->assertStatus(200);

        $po->refresh();
        $this->assertSame(0, PurchasePayment::count());
        $this->assertSame(0.0, (float) $po->total_paid);
        $this->assertSame(50.0, (float) $po->balance_due);
        $this->assertSame('UNPAID', $po->payment_status);
    }

    // ------------------------------------------------------------------
    // expiry_tracking enforcement — an expiry-tracked product can't
    // receive an undated batch (NULL expiry silently bypasses every
    // expiry alert/guard downstream).
    // ------------------------------------------------------------------
    public function test_expiry_tracked_product_requires_expiry_date_on_receipt(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $product->expiry_tracking = true;
        $product->save();
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po))
            ->assertStatus(422)
            ->assertJson(['expiry_required' => true]);

        $this->assertSame(0, \App\Models\POSbot\GoodsReceivedNote::count());
    }

    public function test_expiry_tracked_product_receives_with_expiry_date(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $product->expiry_tracking = true;
        $product->save();
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'expiry_date' => '2027-01-01',
        ]))->assertStatus(201);

        $this->assertSame('2027-01-01',
            \App\Models\POSbot\ProductBatch::firstOrFail()->expiry_date->toDateString());
    }

    public function test_non_expiry_tracked_product_still_allows_blank_expiry(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po))
            ->assertStatus(201);
    }

    /**
     * A GRN never lands expired stock — a past expiry date is rejected
     * outright, and the legacy receive_expired flag is not an override.
     */
    public function test_receiving_expired_stock_is_rejected(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        $past = now()->subDay()->toDateString();
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'expiry_date' => $past,
        ]))->assertStatus(422)
            ->assertJsonPath('expired_expiry_date', true);

        // The old confirm flag must not slip expired stock through.
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'expiry_date' => $past,
            'receive_expired' => true,
        ]))->assertStatus(422)
            ->assertJsonPath('expired_expiry_date', true);

        $this->assertSame(0, GoodsReceivedNote::count());
        $this->assertSame(0, ProductBatch::where('product_id', $product->id)->count());
    }

    public function test_expiry_today_is_still_receivable(): void
    {
        [$admin, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company);
        $supplier = $this->makeSupplier($company);
        $po = $this->makeOrder($admin, $company, $supplier, $product);

        // "Expired" = strictly before today in the company timezone.
        $this->actingAs($admin)->postJson('/api/grns', $this->receivePayload($po, [
            'expiry_date' => \App\Support\BatchExpiryPolicy::today()->toDateString(),
        ]))->assertStatus(201);
    }
}
