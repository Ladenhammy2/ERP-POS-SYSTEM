<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * P6/P7 — purchase-side race guards.
 *
 * P6: payment balance caps are re-evaluated inside the transaction under
 * a locked PO row — concurrent payments (or payments racing a receipt)
 * serialize on the lock instead of both passing a stale read.
 *
 * P7: PurchaseOrderController::update locks the PO row (StateLock) before
 * deleting/recreating items — a GRN receive commits under the same lock,
 * so a racing update can no longer wipe received_qty onto dead item rows.
 */
class PurchaseConcurrencyGuardTest extends TestCase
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

    private function makeSupplier(Company $company): Supplier
    {
        return Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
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

    private function makeOrder(Company $company, User $actor, Supplier $supplier, Product $product, float $qty = 10, float $cost = 10): array
    {
        $po = PurchaseOrder::create([
            'company_id' => $company->id,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-28',
            'status' => 'ORDERED',
            'payment_status' => 'UNPAID',
            'total_amount' => $qty * $cost,
            'grand_total' => $qty * $cost,
            'total_paid' => 0,
            'balance_due' => $qty * $cost,
            'created_by' => $actor->id,
        ]);
        $item = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'ordered_qty' => $qty,
            'received_qty' => 0,
            'unit_cost' => $cost,
            'line_total' => $qty * $cost,
        ]);

        return [$po, $item];
    }

    private function receive(User $user, PurchaseOrder $po, PurchaseOrderItem $item, float $qty, float $cost = 10): void
    {
        $this->actingAs($user)->postJson('/api/grns', [
            'purchase_order_id' => $po->id,
            'supplier_id' => $po->supplier_id,
            'received_date' => '2026-10-28',
            'items' => [[
                'po_item_id' => $item->id,
                'product_id' => $item->product_id,
                'receiving_now' => $qty,
                'gross_unit_cost' => $cost,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(201);
    }

    public function test_payment_over_remaining_balance_is_rejected_under_lock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);
        [$po, $item] = $this->makeOrder($company, $user, $supplier, $product);
        $this->receive($user, $po, $item, 10); // receivable 100

        // First payment takes 60 of the 100 receivable.
        $this->actingAs($user)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-29',
            'amount' => 60,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);

        // Second payment of 50 now exceeds the 40 remaining — the locked
        // re-check inside the transaction must reject it.
        $this->actingAs($user)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-29',
            'amount' => 50,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(422);

        $po->refresh();
        $this->assertSame(60.0, (float) $po->total_paid);
        $this->assertSame(40.0, (float) $po->balance_due);
    }

    public function test_payment_update_over_balance_is_rejected_under_lock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);
        [$po, $item] = $this->makeOrder($company, $user, $supplier, $product);
        $this->receive($user, $po, $item, 10); // receivable 100

        $this->actingAs($user)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-29', 'amount' => 60, 'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);
        $this->actingAs($user)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-29', 'amount' => 40, 'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);
        $payment = PurchasePayment::where('purchase_order_id', $po->id)->orderBy('id')->get()->last();

        // Growing the 40 payment to 60 would push total_paid to 120 > 100.
        $this->actingAs($user)->putJson("/api/purchase-orders/{$po->id}/payments/{$payment->id}", [
            'payment_date' => '2026-10-29',
            'amount' => 60,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(422);

        $this->assertSame(40.0, (float) $payment->fresh()->amount);
        $this->assertSame(100.0, (float) $po->fresh()->total_paid);
    }

    public function test_grn_inline_payment_over_balance_is_rejected_under_lock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);
        [$po, $item] = $this->makeOrder($company, $user, $supplier, $product);

        // Receive half → receivable 50. Pay it.
        $this->receive($user, $po, $item, 5);
        $this->actingAs($user)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-29', 'amount' => 50, 'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(201);

        // Receive the rest with an inline payment of 60 — receivable is now
        // 100, paid 50, so only 50 is outstanding.
        $this->actingAs($user)->postJson('/api/grns', [
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_date' => '2026-10-29',
            'items' => [[
                'po_item_id' => $item->id,
                'product_id' => $product->id,
                'receiving_now' => 5,
                'gross_unit_cost' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
            'payment' => [
                'enabled' => true,
                'method' => 'BANK_TRANSFER',
                'amount' => 60,
                'date' => '2026-10-29',
            ],
        ])->assertStatus(422);

        // Whole GRN rolled back — no stock credited, no payment row.
        $this->assertSame(1, GoodsReceivedNote::count());
        $this->assertSame(1, PurchasePayment::count());
        $this->assertSame(5.0, (float) $item->fresh()->received_qty);
    }

    public function test_po_update_rejected_once_receipts_exist(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);
        [$po, $item] = $this->makeOrder($company, $user, $supplier, $product);
        $this->receive($user, $po, $item, 4); // PARTIALLY_RECEIVED

        $this->actingAs($user)->putJson("/api/purchase-orders/{$po->id}", [
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-28',
            'status' => 'ORDERED',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 10,
                'unit_cost' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(422);

        // received_qty untouched.
        $this->assertSame(4.0, (float) $item->fresh()->received_qty);
    }

    public function test_po_update_rejects_dirty_received_state_under_lock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $supplier = $this->makeSupplier($company);
        $product = $this->makeProduct($company);
        [$po, $item] = $this->makeOrder($company, $user, $supplier, $product);

        // Dirty state: ORDERED status but an item carries received_qty
        // (e.g. legacy data). The in-transaction guard must refuse the
        // item wipe.
        $item->update(['received_qty' => 3]);

        $this->actingAs($user)->putJson("/api/purchase-orders/{$po->id}", [
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-28',
            'status' => 'ORDERED',
            'items' => [[
                'product_id' => $product->id,
                'ordered_qty' => 10,
                'unit_cost' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
        ])->assertStatus(422);

        $this->assertSame(3.0, (float) $item->fresh()->received_qty);
    }
}
