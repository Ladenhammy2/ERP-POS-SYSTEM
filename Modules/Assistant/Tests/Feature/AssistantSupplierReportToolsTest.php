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

class AssistantSupplierReportToolsTest extends TestCase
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
     * Supplier A (business, lead 7d): 300 PO fully received, 180 paid
     * (one payment 10 days after order) → 120 outstanding.
     * Supplier B (individual, lead 3d): 100 PO fully received, unpaid →
     * 100 outstanding. A third supplier has an ordered-but-unreceived
     * PO — invisible to the received-basis aggregates.
     */
    private function seedPortfolio(): array
    {
        $a = Supplier::create([
            'name' => 'ABACUS PHARMA', 'code' => 'SP-0001', 'type' => 'business',
            'is_active' => true, 'lead_time_days' => 7, 'payment_terms' => 'Net 30',
        ]);
        $b = Supplier::create([
            'name' => 'BETA SUPPLY', 'code' => 'SP-0002', 'type' => 'individual',
            'is_active' => true, 'lead_time_days' => 3,
        ]);
        $ghost = Supplier::create(['name' => 'GHOST TRADERS', 'code' => 'SP-0003', 'type' => 'business', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);

        $poA = PurchaseOrder::create([
            'po_number' => 'PO-A1', 'supplier_id' => $a->id,
            'order_date' => now()->subDays(10)->toDateString(), 'status' => 'FULLY_RECEIVED',
            'grand_total' => 300, 'gross_subtotal' => 300, 'net_subtotal' => 300,
            'total_paid' => 180, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $poA->id, 'product_id' => $product->id,
            'ordered_qty' => 10, 'received_qty' => 10, 'unit_cost' => 30,
            'discount_amount' => 0, 'net_cost' => 300, 'line_total' => 300,
        ]);
        PurchasePayment::create([
            'payment_no' => 'PP-A1', 'purchase_order_id' => $poA->id,
            'payment_date' => now()->toDateString(), 'amount' => 180,
            'payment_method' => 'CASH', 'created_by' => $this->actor->id,
        ]);

        $poB = PurchaseOrder::create([
            'po_number' => 'PO-B1', 'supplier_id' => $b->id,
            'order_date' => now()->subDays(5)->toDateString(), 'status' => 'FULLY_RECEIVED',
            'grand_total' => 100, 'gross_subtotal' => 100, 'net_subtotal' => 100,
            'total_paid' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $poB->id, 'product_id' => $product->id,
            'ordered_qty' => 5, 'received_qty' => 5, 'unit_cost' => 20,
            'discount_amount' => 0, 'net_cost' => 100, 'line_total' => 100,
        ]);

        $poG = PurchaseOrder::create([
            'po_number' => 'PO-G1', 'supplier_id' => $ghost->id,
            'order_date' => now()->toDateString(), 'status' => 'ORDERED',
            'grand_total' => 999, 'gross_subtotal' => 999, 'net_subtotal' => 999,
            'total_paid' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $poG->id, 'product_id' => $product->id,
            'ordered_qty' => 50, 'received_qty' => 0, 'unit_cost' => 20,
            'discount_amount' => 0, 'net_cost' => 999, 'line_total' => 999,
        ]);
        return [$a, $b, $ghost];
    }

    // =====================================================================

    public function test_report_kpis_charts_and_payment_analysis(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $res = ToolCatalog::execute('suppliers_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(3, $d['total_suppliers']);
        $this->assertSame(2, $d['business_suppliers']);
        $this->assertSame(1, $d['individual_suppliers']);
        $this->assertSame(5.0, (float) $d['avg_lead_time_days']); // (7+3)/2
        // Received-basis: ghost's unreceived 999 contributes nothing.
        $this->assertSame(2, $d['total_pos']);
        $this->assertSame(400.0, (float) $d['total_spend']);
        $this->assertSame(180.0, (float) $d['total_paid']);
        $this->assertSame(220.0, (float) $d['total_outstanding']);
        $this->assertSame(200.0, (float) $d['avg_po_value']);

        // Pies + bars ride along.
        $this->assertSame('ABACUS PHARMA', $res['table_top_by_spend']['rows'][0]['slice']);
        $this->assertSame(120.0, (float) $res['table_top_by_outstanding']['rows'][0]['value']);
        $this->assertSame(2, collect($res['table_type_distribution']['rows'])->keyBy('slice')['Business']['value']);
    }

    public function test_trend_and_breakdowns(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $trend = ToolCatalog::execute('suppliers_report_trend', [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'group_by' => 'monthly',
        ], $actor);
        $this->assertSame(400.0, (float) $trend['table']['rows'][0]['spend']);

        $top = ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'top_suppliers'], $actor);
        $row = $top['table']['rows'][0];
        $this->assertSame('ABACUS PHARMA', $row['name']);
        $this->assertSame(1, $row['pos']);
        $this->assertSame(300.0, (float) $row['spend']);
        $this->assertSame(120.0, (float) $row['outstanding']);
        $this->assertSame(7, $row['lead']);

        $byType = ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'type'], $actor);
        $rows = collect($byType['table']['rows'])->keyBy('type');
        $this->assertSame(300.0, (float) $rows['Business']['spend']);
        $this->assertSame(100.0, (float) $rows['Individual']['avg']);

        $byBranch = ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertSame(3, $byBranch['table']['rows'][0]['count']);

        $pay = ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'payment_analysis'], $actor);
        $rows = collect($pay['table']['rows'])->keyBy('name');
        $this->assertCount(2, $rows); // only suppliers with outstanding
        $this->assertSame('Net 30', $rows['ABACUS PHARMA']['terms']);
        $this->assertSame(10.0, (float) $rows['ABACUS PHARMA']['avgdays']); // paid 10 days after order
        $this->assertSame(100.0, (float) $rows['BETA SUPPLY']['outstanding']);

        $bad = ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_grid_search_sort_filters(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $res = ToolCatalog::execute('suppliers_report_details', [], $actor);
        $this->assertStringContainsString('3 supplier', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('code');
        $this->assertSame(300.0, (float) $rows['SP-0001']['spend']);
        $this->assertSame(120.0, (float) $rows['SP-0001']['outstanding']);
        $this->assertSame(0.0, (float) $rows['SP-0003']['spend']); // unreceived = invisible
        $this->assertSame(0, $rows['SP-0003']['pos']);

        $res = ToolCatalog::execute('suppliers_report_details', ['search' => 'BETA'], $actor);
        $this->assertStringContainsString('1 supplier', $res['summary']);

        $res = ToolCatalog::execute('suppliers_report_details', ['type' => 'individual', 'sort' => 'total_spend', 'direction' => 'desc'], $actor);
        $this->assertStringContainsString('1 supplier', $res['summary']);
        $this->assertSame('BETA SUPPLY', $res['table']['rows'][0]['name']);

        $bad = ToolCatalog::execute('suppliers_report_details', ['type' => 'alien'], $actor);
        $this->assertStringContainsString('business or individual', $bad['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedPortfolio();

        $staff = $this->scopedUser($company, ['suppliers.view']);
        $this->actingAs($staff);
        foreach (['suppliers_report', 'suppliers_report_trend', 'suppliers_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny suppliers.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'type'], $staff));

        $reporter = $this->scopedUser($company, ['suppliers.reports']);
        $this->actingAs($reporter);
        foreach (['suppliers_report', 'suppliers_report_trend', 'suppliers_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied suppliers.reports");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('suppliers_report_breakdown', ['dimension' => 'type'], $reporter));
    }
}
