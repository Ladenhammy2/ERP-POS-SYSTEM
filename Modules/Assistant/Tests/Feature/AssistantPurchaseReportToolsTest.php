<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantPurchaseReportToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $this->actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $this->actor->companies()->attach($company);
        $this->actingAs($this->actor);
        return [$this->actor, $company];
    }

    private function scopedUser(Company $company, array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    /**
     * One ORDERED PO — ordered 10 × P1 @ 30 = 300 gross cost, line
     * discount 10, net_cost 290; only 6 of 10 received (ratio 0.6) and a
     * 100 cash payment. Expected received-basis figures:
     *   gross_cost 180 · net_cost 174 · spend ≈174 · outstanding ≈74
     *   ordered 10 / received 6 / fulfilment 60% · PARTIALLY_PAID.
     */
    private function poWithPartialReceipt(Company $company, Supplier $supplier, Product $product): PurchaseOrder
    {
        $po = PurchaseOrder::create([
            'po_number' => 'PO-T1', 'supplier_id' => $supplier->id,
            'order_date' => '2026-11-03', 'status' => 'PARTIALLY_RECEIVED',
            'grand_total' => 290, 'gross_subtotal' => 300, 'net_subtotal' => 290,
            'discount_total' => 10, 'invoice_discount_amount' => 0,
            'tax_total' => 0, 'order_tax_amount' => 0, 'shipping_charges' => 0,
            'total_paid' => 100, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $product->id,
            'ordered_qty' => 10, 'received_qty' => 6, 'unit_cost' => 30,
            'discount_amount' => 10, 'net_cost' => 290, 'line_total' => 290,
        ]);
        PurchasePayment::create([
            'payment_no' => 'PP-T1', 'purchase_order_id' => $po->id,
            'payment_date' => '2026-11-04', 'amount' => 100, 'payment_method' => 'CASH',
            'created_by' => $this->actor->id,
        ]);
        return $po;
    }

    // =====================================================================

    public function test_summary_kpis_are_received_basis(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->poWithPartialReceipt($company, $supplier, $product);

        $res = ToolCatalog::execute('purchases_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(1, $d['total_pos']);
        // Spend = Σ (line_total − share) × ratio = 290 × 0.6 = 174
        $this->assertEqualsWithDelta(174.0, (float) $d['total_spent'], 0.01);
        $this->assertSame(100.0, (float) $d['total_paid']);
        // Outstanding = received value − paid ≈ 174 − 100
        $this->assertEqualsWithDelta(74.0, (float) $d['total_outstanding'], 0.01);
        // gross_cost = 10×30×0.6 = 180; net_cost = 290×0.6 = 174
        $this->assertEqualsWithDelta(180.0, (float) $d['gross_cost'], 0.01);
        $this->assertEqualsWithDelta(174.0, (float) $d['net_cost'], 0.01);
        $this->assertSame(10.0, (float) $d['total_ordered_qty']);
        $this->assertSame(6.0, (float) $d['total_received_qty']);
        $this->assertSame(60.0, (float) $d['fulfilment_rate']);

        // Pies + top-5s ride along.
        $this->assertNotEmpty($res['table_status_distribution']['rows']);
        $this->assertSame('ABACUS', $res['table_top_suppliers']['rows'][0]['slice']);
    }

    public function test_unreceived_po_is_excluded_entirely(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->poWithPartialReceipt($company, $supplier, $product);

        // A second PO ordered but with ZERO received lines — invisible to the report.
        $po2 = PurchaseOrder::create([
            'po_number' => 'PO-T2', 'supplier_id' => $supplier->id,
            'order_date' => '2026-11-10', 'status' => 'ORDERED',
            'grand_total' => 999, 'gross_subtotal' => 999, 'net_subtotal' => 999,
            'total_paid' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po2->id, 'product_id' => $product->id,
            'ordered_qty' => 5, 'received_qty' => 0, 'unit_cost' => 30,
            'discount_amount' => 0, 'net_cost' => 150, 'line_total' => 150,
        ]);

        $res = ToolCatalog::execute('purchases_report', [], $actor);
        $this->assertSame(1, $res['data']['total_pos'], 'unreceived PO must be excluded');
        $this->assertEqualsWithDelta(174.0, (float) $res['data']['total_spent'], 0.01);

        $res = ToolCatalog::execute('purchases_report_details', [], $actor);
        $this->assertStringContainsString('1 purchase order', $res['summary']);
        $this->assertSame('PO-T1', $res['table']['rows'][0]['po']);
    }

    public function test_trend_groups_periods_and_zero_fills(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->poWithPartialReceipt($company, $supplier, $product);

        $res = ToolCatalog::execute('purchases_report_trend', [
            'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'group_by' => 'monthly',
        ], $actor);
        $rows = collect($res['table']['rows'])->keyBy('period');
        $this->assertEqualsWithDelta(174.0, (float) $rows['Nov 2026']['spend'], 0.01);
        $this->assertSame(100.0, (float) $rows['Nov 2026']['paid']);
        $this->assertEqualsWithDelta(174.0, (float) $rows['Nov 2026']['net_cost'], 0.01);
        $this->assertEqualsWithDelta(74.0, (float) $rows['Nov 2026']['outstanding'], 0.01);
        $this->assertSame(0.0, (float) $rows['Dec 2026']['spend']);
    }

    public function test_breakdowns_cover_every_tab_dimension(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->poWithPartialReceipt($company, $supplier, $product);

        $bySupplier = ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'supplier'], $actor);
        $row = $bySupplier['table']['rows'][0];
        $this->assertSame('ABACUS', $row['name']);
        $this->assertEqualsWithDelta(174.0, (float) $row['spent'], 0.01);
        $this->assertEqualsWithDelta(74.0, (float) $row['outstanding'], 0.01);

        $byProduct = ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'product'], $actor);
        $row = $byProduct['table']['rows'][0];
        $this->assertSame(10.0, (float) $row['ordered']);
        $this->assertSame(6.0, (float) $row['received']);
        $this->assertSame('60%', $row['rate']);

        $byMethod = ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'payment_method'], $actor);
        $this->assertSame(100.0, (float) $byMethod['table']['rows'][0]['amount']);

        $byBuyer = ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'buyer'], $actor);
        $this->assertNotEmpty($byBuyer['table']['rows']);

        $bad = ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_payment_status_and_friendly_filters(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->poWithPartialReceipt($company, $supplier, $product);

        $res = ToolCatalog::execute('purchases_report_details', ['supplier' => 'ABACUS'], $actor);
        $this->assertSame('PO-T1', $res['table']['rows'][0]['po'], json_encode($res));
        $this->assertSame('partially paid', $res['table']['rows'][0]['pay']);

        // payment_status filter is against RECEIVED value.
        $res = ToolCatalog::execute('purchases_report_details', ['payment_status' => 'partial'], $actor);
        $this->assertStringContainsString('1 purchase order', $res['summary']);
        $res = ToolCatalog::execute('purchases_report_details', ['payment_status' => 'paid'], $actor);
        $this->assertStringContainsString('0 purchase order', $res['summary']);

        $res = ToolCatalog::execute('purchases_report', ['supplier' => 'nobody'], $actor);
        $this->assertStringContainsString('No supplier matching', $res['summary']);
        $res = ToolCatalog::execute('purchases_report', ['status' => 'weird'], $actor);
        $this->assertStringContainsString('status', $res['summary']);
        $res = ToolCatalog::execute('purchases_report_trend', ['group_by' => 'hourly'], $actor);
        $this->assertStringContainsString('group_by', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->poWithPartialReceipt($company, $supplier, $product);

        $buyer = $this->scopedUser($company, ['purchases.view']);
        $this->actingAs($buyer);
        foreach (['purchases_report', 'purchases_report_trend', 'purchases_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $buyer), "$tool should deny purchases.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'supplier'], $buyer));

        $reporter = $this->scopedUser($company, ['pos_reports.purchases']);
        $this->actingAs($reporter);
        foreach (['purchases_report', 'purchases_report_trend', 'purchases_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.purchases");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('purchases_report_breakdown', ['dimension' => 'supplier'], $reporter));
    }
}
