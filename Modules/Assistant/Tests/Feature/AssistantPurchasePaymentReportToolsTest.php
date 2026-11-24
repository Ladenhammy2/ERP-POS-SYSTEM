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

class AssistantPurchasePaymentReportToolsTest extends TestCase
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
     * Two payments against one fully-received PO (ordered value 300,
     * all received): 120 CASH + 60 BANK_TRANSFER = 180 paid,
     * 120 still owed → PARTIALLY_PAID. A second PO with nothing
     * received is invisible to the payables side.
     */
    private function seedPayments(Company $company, Supplier $supplier, Product $product): PurchaseOrder
    {
        $po = PurchaseOrder::create([
            'po_number' => 'PO-P1', 'supplier_id' => $supplier->id,
            'order_date' => now()->subDays(10)->toDateString(), 'status' => 'FULLY_RECEIVED',
            'grand_total' => 300, 'gross_subtotal' => 300, 'net_subtotal' => 300,
            'total_paid' => 180, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $product->id,
            'ordered_qty' => 10, 'received_qty' => 10, 'unit_cost' => 30,
            'discount_amount' => 0, 'net_cost' => 300, 'line_total' => 300,
        ]);
        PurchasePayment::create([
            'payment_no' => 'PP-001', 'purchase_order_id' => $po->id,
            'payment_date' => now()->toDateString(), 'amount' => 120,
            'payment_method' => 'CASH', 'reference_no' => 'RCPT-1', 'created_by' => $this->actor->id,
        ]);
        PurchasePayment::create([
            'payment_no' => 'PP-002', 'purchase_order_id' => $po->id,
            'payment_date' => now()->toDateString(), 'amount' => 60,
            'payment_method' => 'BANK_TRANSFER', 'reference_no' => 'TXN-2', 'created_by' => $this->actor->id,
        ]);
        return $po;
    }

    // =====================================================================

    public function test_summary_payment_kpis_and_payables_block(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedPayments($company, $supplier, $product);

        $res = ToolCatalog::execute('purchase_payments_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(2, $d['total_payments']);
        $this->assertSame(180.0, (float) $d['total_paid']);
        $this->assertSame(90.0, (float) $d['avg_payment_value']);
        $this->assertSame(180.0, (float) $d['total_this_month']);
        // Payables side — received basis.
        $this->assertSame(1, $d['total_pos']);
        $this->assertSame(300.0, (float) $d['total_ordered']);
        $this->assertSame(120.0, (float) $d['total_outstanding']); // 300 − 180
        $this->assertSame(1, $d['partially_paid_count']);
        $this->assertSame(0, $d['unpaid_count']);

        // Method pie + aging + top-owed ride along.
        $pie = collect($res['table_method_distribution']['rows'])->keyBy('slice');
        $this->assertSame(120.0, (float) $pie['cash']['value']);
        $this->assertSame(60.0, (float) $pie['bank transfer']['value']);
        $this->assertSame('ABACUS', $res['table_top_suppliers']['rows'][0]['slice']);
        // Aging — order is 10 days old → 0-30 bucket.
        $aging = collect($res['table_aging']['rows'])->keyBy('slice');
        $this->assertSame(120.0, (float) $aging['0-30 days']['value']);
        $this->assertSame(0.0, (float) $aging['90+ days']['value']);
    }

    public function test_trend_buckets_by_payment_date(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedPayments($company, $supplier, $product);

        $res = ToolCatalog::execute('purchase_payments_trend', [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'group_by' => 'monthly',
        ], $actor);
        $this->assertSame(180.0, (float) $res['table']['rows'][0]['paid']);
    }

    public function test_breakdowns_cover_every_tab(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedPayments($company, $supplier, $product);

        $bySupplier = ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'supplier'], $actor);
        $row = $bySupplier['table']['rows'][0];
        $this->assertSame('ABACUS', $row['name']);
        $this->assertSame(2, $row['count']);
        $this->assertSame(180.0, (float) $row['paid']);

        $byMethod = ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'payment_method'], $actor);
        $rows = collect($byMethod['table']['rows'])->keyBy('method');
        $this->assertSame(120.0, (float) $rows['cash']['amount']);
        $this->assertSame('66.67%', $rows['cash']['share']); // 120/180

        $byBuyer = ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'buyer'], $actor);
        $this->assertNotEmpty($byBuyer['table']['rows']);
        $byBranch = ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertNotEmpty($byBranch['table']['rows']);

        $bad = ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_outstanding_lists_open_payables_with_aging(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedPayments($company, $supplier, $product);

        $res = ToolCatalog::execute('purchase_payments_outstanding', [], $actor);
        $row = $res['table']['rows'][0];
        $this->assertSame('PO-P1', $row['po']);
        $this->assertSame('ABACUS', $row['supplier']);
        $this->assertSame(300.0, (float) $row['value']);
        $this->assertSame(120.0, (float) $row['due']);
        $this->assertSame('partially paid', $row['status']);
        $this->assertSame('0-30', $row['bucket']);
        $this->assertStringContainsString('120.00 owed', $res['summary']);
    }

    public function test_details_grid_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedPayments($company, $supplier, $product);

        $res = ToolCatalog::execute('purchase_payments_details', [], $actor);
        $this->assertStringContainsString('2 payment', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('no');
        $this->assertSame('PO-P1', $rows['PP-001']['po']);
        $this->assertSame('ABACUS', $rows['PP-001']['supplier']);
        $this->assertSame('RCPT-1', $rows['PP-001']['ref']);
        $this->assertSame('bank transfer', $rows['PP-002']['method']);

        // Method + supplier filters resolve.
        $res = ToolCatalog::execute('purchase_payments_details', ['payment_method' => 'bank', 'supplier' => 'ABACUS'], $actor);
        $this->assertStringContainsString('1 payment', $res['summary']);
        $this->assertSame('PP-002', $res['table']['rows'][0]['no']);

        // Bad filters fail early.
        $res = ToolCatalog::execute('purchase_payments_details', ['payment_method' => 'bitcoin'], $actor);
        $this->assertStringContainsString('Payment method', $res['summary']);
        $res = ToolCatalog::execute('purchase_payments_report', ['supplier' => 'nobody'], $actor);
        $this->assertStringContainsString('No supplier matching', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $supplier = Supplier::create(['name' => 'ABACUS', 'code' => 'SP-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox', 'sku' => 'PRD-1', 'type' => 'physical', 'cost_price' => 30, 'selling_price' => 50, 'is_active' => true]);
        $this->seedPayments($company, $supplier, $product);

        $staff = $this->scopedUser($company, ['purchases.view']);
        $this->actingAs($staff);
        foreach (['purchase_payments_report', 'purchase_payments_trend', 'purchase_payments_outstanding', 'purchase_payments_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny purchases.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'supplier'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.purchase_payment']);
        $this->actingAs($reporter);
        foreach (['purchase_payments_report', 'purchase_payments_trend', 'purchase_payments_outstanding', 'purchase_payments_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.purchase_payment");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('purchase_payments_breakdown', ['dimension' => 'supplier'], $reporter));
    }
}
