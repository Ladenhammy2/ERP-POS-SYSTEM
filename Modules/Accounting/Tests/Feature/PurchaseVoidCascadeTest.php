<?php

namespace Modules\Accounting\Tests\Feature;

use Modules\Accounting\Models\Journal;
use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\Supplier;
use App\Models\User;
use Modules\Accounting\Database\Seeders\AccountingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * P5 — purchase-side journals must never outlive their source rows.
 *
 * Deleting a PO soft-deletes its GRNs and keeps payment rows for the
 * recycle bin — every goods_received / purchase_payment journal must be
 * voided first. Restore reposts them (repost is idempotent), force-delete
 * leaves no posted journal pointing at a destroyed source.
 */
class PurchaseVoidCascadeTest extends TestCase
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
        AccountingSeeder::seedForCompany($company->id);

        return [$user, $company];
    }

    private function receivedPo(User $user, Company $company): PurchaseOrder
    {
        $supplier = Supplier::create([
            'company_id' => $company->id,
            'name' => 'Supplier ' . uniqid(),
            'code' => 'SUP-' . uniqid(),
            'is_active' => true,
        ]);
        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
        $po = PurchaseOrder::create([
            'company_id' => $company->id,
            'po_number' => 'PO-' . uniqid(),
            'supplier_id' => $supplier->id,
            'order_date' => '2026-10-28',
            'status' => 'ORDERED',
            'payment_status' => 'UNPAID',
            'total_amount' => 100,
            'grand_total' => 100,
            'total_paid' => 0,
            'balance_due' => 100,
            'created_by' => $user->id,
        ]);
        $item = PurchaseOrderItem::create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'ordered_qty' => 10,
            'received_qty' => 0,
            'unit_cost' => 10,
            'line_total' => 100,
        ]);

        $this->actingAs($user)->postJson('/api/grns', [
            'purchase_order_id' => $po->id,
            'supplier_id' => $supplier->id,
            'received_date' => '2026-10-28',
            'items' => [[
                'po_item_id' => $item->id,
                'product_id' => $product->id,
                'receiving_now' => 10,
                'gross_unit_cost' => 10,
                'discount_type' => 'NONE',
                'discount_value' => 0,
            ]],
            'payment' => ['enabled' => false],
        ])->assertStatus(201);

        return $po->fresh();
    }

    private function poPayment(User $user, PurchaseOrder $po): PurchasePayment
    {
        $this->actingAs($user)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => '2026-10-29',
            'amount' => 40,
            'payment_method' => 'CASH',
        ])->assertStatus(201);

        return PurchasePayment::query()->latest('id')->firstOrFail();
    }

    private function journal(string $sourceType, int $sourceId): ?Journal
    {
        return Journal::withoutGlobalScopes()
            ->where('source_type', $sourceType)
            ->where('source_id', $sourceId)
            ->latest('id')
            ->first();
    }

    public function test_po_delete_voids_grn_and_payment_journals(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $po = $this->receivedPo($user, $company);
        $payment = $this->poPayment($user, $po);
        $grn = GoodsReceivedNote::firstOrFail();

        $this->assertSame('posted', $this->journal('goods_received', $grn->id)->status);
        $this->assertSame('posted', $this->journal('purchase_payment', $payment->id)->status);

        $this->actingAs($user)->deleteJson("/api/purchase-orders/{$po->id}")->assertStatus(200);

        $this->assertSame('voided', $this->journal('goods_received', $grn->id)->status);
        $this->assertSame('voided', $this->journal('purchase_payment', $payment->id)->status);
        // Reversal trail survives — the voided journals keep a mirror entry.
        $this->assertDatabaseHas('acc_journals', [
            'source_type' => 'journal_reversal',
            'status' => 'posted',
        ]);
    }

    public function test_po_restore_reposts_grn_and_payment_journals(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $po = $this->receivedPo($user, $company);
        $payment = $this->poPayment($user, $po);
        $grn = GoodsReceivedNote::firstOrFail();
        $grnJournalId = $this->journal('goods_received', $grn->id)->id;
        $paymentJournalId = $this->journal('purchase_payment', $payment->id)->id;

        $this->actingAs($user)->deleteJson("/api/purchase-orders/{$po->id}")->assertStatus(200);
        $this->actingAs($user)->postJson("/api/trash/purchases/{$po->id}/restore")->assertStatus(200);

        // Fresh posted journals for both sources — voided originals stay.
        $restoredGrn = $this->journal('goods_received', $grn->id);
        $restoredPayment = $this->journal('purchase_payment', $payment->id);
        $this->assertSame('posted', $restoredGrn->status);
        $this->assertNotSame($grnJournalId, $restoredGrn->id);
        $this->assertSame('posted', $restoredPayment->status);
        $this->assertNotSame($paymentJournalId, $restoredPayment->id);
    }

    public function test_po_force_delete_leaves_no_posted_journals(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $po = $this->receivedPo($user, $company);
        $payment = $this->poPayment($user, $po);
        $grn = GoodsReceivedNote::firstOrFail();

        $this->actingAs($user)->deleteJson("/api/purchase-orders/{$po->id}")->assertStatus(200);
        $this->actingAs($user)->deleteJson("/api/trash/purchases/{$po->id}")->assertStatus(200);

        $this->assertSame(0, PurchasePayment::where('purchase_order_id', $po->id)->count());
        foreach ([['goods_received', $grn->id], ['purchase_payment', $payment->id]] as [$type, $id]) {
            $this->assertFalse(
                Journal::withoutGlobalScopes()
                    ->where('source_type', $type)
                    ->where('source_id', $id)
                    ->where('status', 'posted')
                    ->exists(),
                "{$type} journal must never stay posted after its source is destroyed"
            );
        }
    }
}
