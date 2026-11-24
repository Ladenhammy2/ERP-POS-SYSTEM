<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantProductPurchaseReportToolsTest extends TestCase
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
     * Two received POs across two suppliers, categories and brands:
     *
     *  PO-T1 FULLY_RECEIVED (2026-11-03, ABACUS): 10 × Amox 500 @ 30,
     *      line discount 10 → ratio 1: gross 300 · discounts 10 ·
     *      net 290 · tax 0 · cost 290.
     *  PO-T2 PARTIALLY_RECEIVED (2026-12-05, MERIDIAN): 8 × Ceta 250 @ 20,
     *      4 received → ratio 0.5: gross 160→80 · net 160→80 ·
     *      tax 8→4 · cost 168→84.
     *
     *  Totals: ordered 18 · received 14 · pending 4 · rate 77.78% ·
     *  2 lines / 2 products / 2 POs · gross 380 · discounts 10 ·
     *  net 370 · tax 4 · TOTAL COST 374 · avg unit 21.1111 · avg PO 187.
     */
    private function seedReportFixtures(): array
    {
        $abx = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $mer = Supplier::create(['name' => 'MERIDIAN', 'code' => 'SP-0002', 'is_active' => true]);

        $antibiotics = ProductCategory::create(['name' => 'Antibiotics', 'is_active' => true]);
        $painkillers = ProductCategory::create(['name' => 'Painkillers', 'is_active' => true]);
        $genx = ProductBrand::create(['name' => 'GENX', 'is_active' => true]);
        $zenco = ProductBrand::create(['name' => 'ZENCO', 'is_active' => true]);

        $p1 = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'category_id' => $antibiotics->id, 'brand_id' => $genx->id, 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $p2 = Product::create(['name' => 'Ceta 250', 'sku' => 'PRD-0002', 'type' => 'physical', 'category_id' => $painkillers->id, 'brand_id' => $zenco->id, 'cost_price' => 20, 'selling_price' => 35, 'is_active' => true]);

        $po1 = PurchaseOrder::create([
            'po_number' => 'PO-T1', 'supplier_id' => $abx->id,
            'order_date' => '2026-11-03', 'status' => 'FULLY_RECEIVED',
            'grand_total' => 290, 'gross_subtotal' => 300, 'net_subtotal' => 290,
            'discount_total' => 10, 'invoice_discount_amount' => 0,
            'tax_total' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po1->id, 'product_id' => $p1->id,
            'ordered_qty' => 10, 'received_qty' => 10, 'unit_cost' => 30,
            'discount_amount' => 10, 'tax_amount' => 0, 'net_cost' => 290, 'line_total' => 290,
        ]);

        $po2 = PurchaseOrder::create([
            'po_number' => 'PO-T2', 'supplier_id' => $mer->id,
            'order_date' => '2026-12-05', 'status' => 'PARTIALLY_RECEIVED',
            'grand_total' => 168, 'gross_subtotal' => 160, 'net_subtotal' => 160,
            'discount_total' => 0, 'invoice_discount_amount' => 0,
            'tax_total' => 8, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po2->id, 'product_id' => $p2->id,
            'ordered_qty' => 8, 'received_qty' => 4, 'unit_cost' => 20,
            'discount_amount' => 0, 'tax_amount' => 8, 'net_cost' => 160, 'line_total' => 168,
        ]);

        return [$abx, $mer, $p1, $p2, $po1, $po2];
    }

    // =====================================================================

    public function test_summary_kpis_are_received_basis(): void
    {
        [$actor, $company] = $this->context();
        $this->seedReportFixtures();

        $res = ToolCatalog::execute('product_purchase_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(2, $d['total_pos']);
        $this->assertSame(2, $d['total_line_items']);
        $this->assertSame(2, $d['total_products_purchased']);
        $this->assertSame(18.0, (float) $d['total_ordered_qty']);
        $this->assertSame(14.0, (float) $d['total_received_qty']);
        $this->assertSame(4.0, (float) $d['pending_qty']);
        $this->assertSame(77.78, (float) $d['received_rate']);
        // gross = 300×1 + 160×0.5 = 380; discounts = 10×1 + 0 = 10
        $this->assertEqualsWithDelta(380.0, (float) $d['gross_cost'], 0.01);
        $this->assertEqualsWithDelta(10.0, (float) $d['total_discounts'], 0.01);
        // net = 290 + 80 = 370; tax = 0 + 8×0.5 = 4; cost = 290 + 84 = 374
        $this->assertEqualsWithDelta(370.0, (float) $d['net_cost'], 0.01);
        $this->assertEqualsWithDelta(4.0, (float) $d['total_tax'], 0.01);
        $this->assertEqualsWithDelta(374.0, (float) $d['total_cost'], 0.01);
        $this->assertEqualsWithDelta(21.1111, (float) $d['avg_unit_cost'], 0.001);
        $this->assertEqualsWithDelta(187.0, (float) $d['avg_po_value'], 0.01);

        // Pies + top-10 bars ride along.
        $cats = collect($res['table_category_distribution']['rows'])->keyBy('slice');
        $this->assertEqualsWithDelta(290.0, (float) $cats['Antibiotics']['value'], 0.01);
        $this->assertEqualsWithDelta(84.0, (float) $cats['Painkillers']['value'], 0.01);
        $this->assertSame('GENX', $res['table_brand_distribution']['rows'][0]['slice']);
        $this->assertSame('Amox 500', $res['table_top_by_cost']['rows'][0]['slice']);
        $this->assertSame('Ceta 250', $res['table_top_by_pending']['rows'][0]['slice']);
        $this->assertSame(4.0, (float) $res['table_top_by_pending']['rows'][0]['value']);
    }

    public function test_unreceived_lines_are_excluded_entirely(): void
    {
        [$actor, $company] = $this->context();
        [$abx] = $this->seedReportFixtures();

        // A third PO ordered but with ZERO received lines — invisible.
        $po3 = PurchaseOrder::create([
            'po_number' => 'PO-T3', 'supplier_id' => $abx->id,
            'order_date' => '2026-12-10', 'status' => 'ORDERED',
            'grand_total' => 999, 'gross_subtotal' => 999, 'net_subtotal' => 999,
            'total_paid' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po3->id, 'product_id' => Product::first()->id,
            'ordered_qty' => 5, 'received_qty' => 0, 'unit_cost' => 30,
            'discount_amount' => 0, 'tax_amount' => 0, 'net_cost' => 150, 'line_total' => 150,
        ]);

        $res = ToolCatalog::execute('product_purchase_report', [], $actor);
        $this->assertSame(2, $res['data']['total_pos'], 'unreceived PO must be excluded');
        $this->assertEqualsWithDelta(374.0, (float) $res['data']['total_cost'], 0.01);

        $res = ToolCatalog::execute('product_purchase_report_details', [], $actor);
        $this->assertStringContainsString('2 purchase line', $res['summary']);
        $this->assertStringNotContainsString('PO-T3', json_encode($res['table']['rows']));
    }

    public function test_trend_groups_periods_and_zero_fills(): void
    {
        [$actor, $company] = $this->context();
        $this->seedReportFixtures();

        $res = ToolCatalog::execute('product_purchase_report_trend', [
            'date_from' => '2026-10-01', 'date_to' => '2026-12-31', 'group_by' => 'monthly',
        ], $actor);
        $rows = collect($res['table']['rows'])->keyBy('period');
        $this->assertEqualsWithDelta(290.0, (float) $rows['Nov 2026']['cost'], 0.01);
        $this->assertSame(10.0, (float) $rows['Nov 2026']['ordered']);
        $this->assertSame(10.0, (float) $rows['Nov 2026']['received']);
        $this->assertEqualsWithDelta(84.0, (float) $rows['Dec 2026']['cost'], 0.01);
        $this->assertSame(8.0, (float) $rows['Dec 2026']['ordered']);
        $this->assertSame(4.0, (float) $rows['Dec 2026']['received']);
        // Zero-filled quiet period.
        $this->assertSame(0.0, (float) $rows['Oct 2026']['cost']);
    }

    public function test_breakdowns_cover_every_tab_dimension(): void
    {
        [$actor, $company] = $this->context();
        $this->seedReportFixtures();

        $byProduct = ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'product'], $actor);
        $rows = collect($byProduct['table']['rows'])->keyBy('name');
        $this->assertSame(10.0, (float) $rows['Amox 500']['ordered']);
        $this->assertSame('100%', $rows['Amox 500']['rate']);
        $this->assertEqualsWithDelta(290.0, (float) $rows['Amox 500']['total'], 0.01);
        $this->assertSame('50%', $rows['Ceta 250']['rate']);
        $this->assertEqualsWithDelta(84.0, (float) $rows['Ceta 250']['total'], 0.01);

        $byCategory = ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'category'], $actor);
        $rows = collect($byCategory['table']['rows'])->keyBy('name');
        $this->assertEqualsWithDelta(290.0, (float) $rows['Antibiotics']['cost'], 0.01);
        $this->assertEqualsWithDelta(84.0, (float) $rows['Painkillers']['cost'], 0.01);

        $byBrand = ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'brand'], $actor);
        $rows = collect($byBrand['table']['rows'])->keyBy('name');
        $this->assertEqualsWithDelta(290.0, (float) $rows['GENX']['cost'], 0.01);
        $this->assertEqualsWithDelta(84.0, (float) $rows['ZENCO']['cost'], 0.01);

        $bySupplier = ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'supplier'], $actor);
        $rows = collect($bySupplier['table']['rows'])->keyBy('name');
        $this->assertSame('SP-0001', $rows['ABACUS']['code']);
        $this->assertEqualsWithDelta(290.0, (float) $rows['ABACUS']['cost'], 0.01);
        $this->assertSame(4.0, (float) $rows['MERIDIAN']['received']);
        $this->assertEqualsWithDelta(84.0, (float) $rows['MERIDIAN']['cost'], 0.01);

        $byBranch = ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertSame('Unassigned', $byBranch['table']['rows'][0]['name']);
        $this->assertEqualsWithDelta(374.0, (float) $byBranch['table']['rows'][0]['cost'], 0.01);

        $bad = ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_grid_filters_and_sorting(): void
    {
        [$actor, $company] = $this->context();
        $this->seedReportFixtures();

        // Default sort = order_date desc → PO-T2 first.
        $res = ToolCatalog::execute('product_purchase_report_details', [], $actor);
        $this->assertStringContainsString('2 purchase line', $res['summary']);
        $this->assertSame('PO-T2', $res['table']['rows'][0]['po']);
        $this->assertSame('50%', $res['table']['rows'][0]['rate']);
        $this->assertEqualsWithDelta(84.0, (float) $res['table']['rows'][0]['total'], 0.01);
        $this->assertSame('PO-T1', $res['table']['rows'][1]['po']);
        $this->assertEqualsWithDelta(10.0, (float) $res['table']['rows'][1]['discount'], 0.01);

        // Ascending sort flips the order.
        $res = ToolCatalog::execute('product_purchase_report_details', ['sort' => 'order_date', 'direction' => 'asc'], $actor);
        $this->assertSame('PO-T1', $res['table']['rows'][0]['po']);

        // Friendly filters resolve to ids.
        $res = ToolCatalog::execute('product_purchase_report_details', ['supplier' => 'ABACUS'], $actor);
        $this->assertStringContainsString('1 purchase line', $res['summary']);
        $res = ToolCatalog::execute('product_purchase_report_details', ['product' => 'Ceta'], $actor);
        $this->assertSame('PO-T2', $res['table']['rows'][0]['po']);
        $res = ToolCatalog::execute('product_purchase_report_details', ['category' => 'Antibiotic'], $actor);
        $this->assertSame('PO-T1', $res['table']['rows'][0]['po']);
        $res = ToolCatalog::execute('product_purchase_report_details', ['brand' => 'ZENCO'], $actor);
        $this->assertSame('PO-T2', $res['table']['rows'][0]['po']);
        $res = ToolCatalog::execute('product_purchase_report_details', ['status' => 'fully_received'], $actor);
        $this->assertSame('PO-T1', $res['table']['rows'][0]['po']);
        $res = ToolCatalog::execute('product_purchase_report_details', ['search' => 'PO-T2'], $actor);
        $this->assertStringContainsString('1 purchase line', $res['summary']);
        $res = ToolCatalog::execute('product_purchase_report_details', ['date_from' => '2026-12-01'], $actor);
        $this->assertSame('PO-T2', $res['table']['rows'][0]['po']);

        // Bad filters fail early with guidance.
        $res = ToolCatalog::execute('product_purchase_report', ['supplier' => 'nobody'], $actor);
        $this->assertStringContainsString('No supplier matching', $res['summary']);
        $res = ToolCatalog::execute('product_purchase_report', ['status' => 'weird'], $actor);
        $this->assertStringContainsString('status', $res['summary']);
        $res = ToolCatalog::execute('product_purchase_report', ['product' => 'nothing like this'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
        $res = ToolCatalog::execute('product_purchase_report_trend', ['group_by' => 'hourly'], $actor);
        $this->assertStringContainsString('group_by', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedReportFixtures();

        $buyer = $this->scopedUser($company, ['purchases.view']);
        $this->actingAs($buyer);
        foreach (['product_purchase_report', 'product_purchase_report_trend', 'product_purchase_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $buyer), "$tool should deny purchases.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'supplier'], $buyer));

        $reporter = $this->scopedUser($company, ['pos_reports.product_purchase']);
        $this->actingAs($reporter);
        foreach (['product_purchase_report', 'product_purchase_report_trend', 'product_purchase_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.product_purchase");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('product_purchase_report_breakdown', ['dimension' => 'supplier'], $reporter));
    }
}
