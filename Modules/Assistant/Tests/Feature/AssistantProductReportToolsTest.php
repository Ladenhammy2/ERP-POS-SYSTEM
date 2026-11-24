<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantProductReportToolsTest extends TestCase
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
     * Amox 500 (ANTIBIOTICS / ACME LABS): batch B-001 of 25 on hand at
     * Downtown → OVERSTOCK (reorder 5). Cetaphil: 0 on hand → OUT_OF_STOCK.
     * One COMPLETED sale sells 4 × Amox @ 50 (cost 30) → net 200, cogs 120,
     * profit 80 (40% margin). One FULLY_RECEIVED PO for 10 × Amox @ 30 →
     * received-basis purchase cost 300. Two stock movements ride the ledger.
     */
    private function seedCatalog(Company $company): array
    {
        $category = ProductCategory::create(['name' => 'ANTIBIOTICS', 'is_active' => true]);
        $brand = ProductBrand::create(['name' => 'ACME LABS', 'is_active' => true]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'ABACUS PHARMA', 'code' => 'SP-0001', 'type' => 'business', 'is_active' => true]);
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);

        $amox = Product::create([
            'name' => 'Amoxicillin 500', 'sku' => 'PRD-AMOX', 'type' => 'physical',
            'category_id' => $category->id, 'brand_id' => $brand->id,
            'cost_price' => 30, 'selling_price' => 50, 'reorder_level' => 5, 'is_active' => true,
        ]);
        $ceta = Product::create([
            'name' => 'Cetaphil Wash', 'sku' => 'PRD-CETA', 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 25, 'is_active' => true,
        ]);

        ProductBatch::create([
            'product_id' => $amox->id, 'branch_id' => $branch->id, 'batch_number' => 'B-001',
            'expiry_date' => now()->addYear()->toDateString(),
            'initial_quantity' => 25, 'current_quantity' => 25, 'unit_cost' => 30,
        ]);
        MasterProductStock::create([
            'product_id' => $amox->id, 'branch_id' => $branch->id,
            'quantity' => 25, 'reserved_quantity' => 0, 'available_quantity' => 25,
        ]);
        MasterProductStock::create([
            'product_id' => $ceta->id, 'branch_id' => null,
            'quantity' => 0, 'reserved_quantity' => 0, 'available_quantity' => 0,
        ]);

        $sale = Sale::create([
            'invoice_no' => 'INV-P1', 'customer_id' => $customer->id, 'branch_id' => $branch->id,
            'sales_person_id' => $this->actor->id, 'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'gross_subtotal' => 200, 'net_subtotal' => 200, 'grand_total' => 200,
            'amount_paid' => 200, 'balance_due' => 0, 'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $amox->id,
            'quantity' => 4, 'unit_price' => 50, 'unit_cost' => 30,
            'discount_amount' => 0, 'tax_amount' => 0, 'net_base' => 200, 'line_total' => 200,
        ]);

        $po = PurchaseOrder::create([
            'po_number' => 'PO-P1', 'supplier_id' => $supplier->id, 'branch_id' => $branch->id,
            'order_date' => now()->subDays(3)->toDateString(), 'status' => 'FULLY_RECEIVED',
            'gross_subtotal' => 300, 'net_subtotal' => 300, 'grand_total' => 300,
            'total_paid' => 0, 'created_by' => $this->actor->id,
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $amox->id,
            'ordered_qty' => 10, 'received_qty' => 10, 'unit_cost' => 30,
            'discount_amount' => 0, 'tax_amount' => 0, 'net_cost' => 300, 'line_total' => 300,
        ]);

        StockMovement::create([
            'product_id' => $amox->id, 'branch_id' => $branch->id,
            'movement_type' => 'POS_SALE', 'reference_no' => 'INV-P1', 'reference_type' => 'SALE',
            'party_name' => 'AARONS CLINIC', 'quantity_delta' => -4, 'new_qty' => 21,
            'unit_cost' => 30, 'user_name' => 'Cashier One',
        ]);
        StockMovement::create([
            'product_id' => $amox->id, 'branch_id' => $branch->id,
            'movement_type' => 'PURCHASE_RECEIPT', 'reference_no' => 'GRN-1', 'reference_type' => 'GRN',
            'party_name' => 'ABACUS PHARMA', 'quantity_delta' => 10, 'new_qty' => 25,
            'unit_cost' => 30, 'user_name' => 'Receiver One',
        ]);

        return [$category, $brand, $branch, $supplier, $customer, $amox, $ceta, $sale, $po];
    }

    // =====================================================================

    public function test_summary_kpis_and_charts(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $res = ToolCatalog::execute('product_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(2, $d['total_products']);
        $this->assertSame(2, $d['active_products']);
        $this->assertSame(1, $d['products_sold']);
        $this->assertSame(1, $d['products_purchased']);
        $this->assertSame(0, $d['low_stock_count']);
        $this->assertSame(1, $d['out_of_stock_count']);
        $this->assertSame(4.0, (float) $d['total_qty_sold']);
        $this->assertSame(10.0, (float) $d['total_qty_purchased']);
        $this->assertSame(10.0, (float) $d['total_qty_received']);
        $this->assertSame(200.0, (float) $d['net_revenue']);
        $this->assertSame(120.0, (float) $d['cogs']);
        $this->assertSame(80.0, (float) $d['gross_profit']);
        $this->assertSame(40.0, (float) $d['margin']);
        $this->assertSame(300.0, (float) $d['total_purchase_cost']);
        $this->assertSame(25.0, (float) $d['stock_on_hand']);
        $this->assertSame(750.0, (float) $d['stock_value_cost']);
        $this->assertSame(1250.0, (float) $d['stock_value_retail']);

        // Every chart rides along.
        $this->assertSame('ANTIBIOTICS', $res['table_category_distribution']['rows'][0]['slice']);
        $this->assertSame('ACME LABS', $res['table_brand_distribution']['rows'][0]['slice']);
        $this->assertSame('Amoxicillin 500', $res['table_top_by_revenue']['rows'][0]['slice']);
        $this->assertSame('Amoxicillin 500', $res['table_top_by_profit']['rows'][0]['slice']);
        $stock = collect($res['table_stock_status_distribution']['rows'])->keyBy('slice');
        $this->assertSame(1, $stock['Out of Stock']['value']);
        $this->assertSame(1, $stock['Overstock']['value']);
        $this->assertSame(200.0, (float) collect($res['table_trend']['rows'])->sum('revenue'));
    }

    public function test_trend_buckets(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $res = ToolCatalog::execute('product_report_trend', [
            'date_from' => now()->startOfMonth()->toDateString(),
            'date_to' => now()->endOfMonth()->toDateString(),
            'group_by' => 'monthly',
        ], $actor);
        $this->assertSame(200.0, (float) $res['table']['rows'][0]['revenue']);
        $this->assertSame(80.0, (float) $res['table']['rows'][0]['profit']);
        $this->assertSame(4.0, (float) $res['table']['rows'][0]['qty']);

        $bad = ToolCatalog::execute('product_report_trend', ['group_by' => 'hourly'], $actor);
        $this->assertStringContainsString('group_by', $bad['summary']);
    }

    public function test_breakdowns_cover_every_tab(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $byProduct = ToolCatalog::execute('product_report_breakdown', ['dimension' => 'product'], $actor);
        $rows = collect($byProduct['table']['rows'])->keyBy('name');
        $this->assertSame(4.0, (float) $rows['Amoxicillin 500']['sold']);
        $this->assertSame(200.0, (float) $rows['Amoxicillin 500']['revenue']);
        $this->assertSame(80.0, (float) $rows['Amoxicillin 500']['profit']);
        $this->assertSame('overstocked', $rows['Amoxicillin 500']['stock']);
        $this->assertSame('out of stock', $rows['Cetaphil Wash']['stock']);

        $byCategory = ToolCatalog::execute('product_report_breakdown', ['dimension' => 'category'], $actor);
        $catRows = collect($byCategory['table']['rows'])->keyBy('name');
        $this->assertSame(200.0, (float) $catRows['ANTIBIOTICS']['revenue']);
        $this->assertSame(80.0, (float) $catRows['ANTIBIOTICS']['profit']);
        $this->assertSame(25.0, (float) $catRows['ANTIBIOTICS']['onhand']);
        $this->assertSame(750.0, (float) $catRows['ANTIBIOTICS']['stockval']);
        $this->assertArrayHasKey('Uncategorized', collect($byCategory['data'])->keyBy('category_name'));

        $byBrand = ToolCatalog::execute('product_report_breakdown', ['dimension' => 'brand'], $actor);
        $brRows = collect($byBrand['table']['rows'])->keyBy('name');
        $this->assertSame(200.0, (float) $brRows['ACME LABS']['revenue']);
        $this->assertSame(10.0, (float) $brRows['ACME LABS']['purchased']);
        $this->assertArrayHasKey('No Brand', collect($byBrand['data'])->keyBy('brand_name'));

        $byBranch = ToolCatalog::execute('product_report_breakdown', ['dimension' => 'branch'], $actor);
        $row = $byBranch['table']['rows'][0];
        $this->assertSame('Downtown', $row['name']);
        $this->assertSame(200.0, (float) $row['revenue']);
        $this->assertSame(80.0, (float) $row['profit']);
        $this->assertSame(10.0, (float) $row['purchased']);
        $this->assertSame(25.0, (float) $row['onhand']);

        $bad = ToolCatalog::execute('product_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_movements_ledger(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $res = ToolCatalog::execute('product_report_movements', [], $actor);
        $this->assertStringContainsString('2 stock movement', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('type');
        $this->assertSame(-4.0, (float) $rows['sale']['delta']);
        $this->assertSame(21.0, (float) $rows['sale']['newqty']);
        $this->assertSame(10.0, (float) $rows['purchase receipt']['delta']);
        $this->assertSame('GRN-1', $rows['purchase receipt']['ref']);
        $this->assertSame('ABACUS PHARMA', $rows['purchase receipt']['party']);

        // movement_type + search filters land.
        $res = ToolCatalog::execute('product_report_movements', ['movement_type' => 'pos sale'], $actor);
        $this->assertStringContainsString('1 stock movement', $res['summary']);
        $res = ToolCatalog::execute('product_report_movements', ['search' => 'GRN'], $actor);
        $this->assertStringContainsString('1 stock movement', $res['summary']);

        $bad = ToolCatalog::execute('product_report_movements', ['movement_type' => 'magic'], $actor);
        $this->assertStringContainsString('Movement type', $bad['summary']);
        $bad = ToolCatalog::execute('product_report_movements', ['sort' => 'nonsense'], $actor);
        $this->assertStringContainsString('sort', $bad['summary']);
    }

    public function test_details_grid_search_sort_filters(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $res = ToolCatalog::execute('product_report_details', [], $actor);
        $this->assertStringContainsString('2 line item', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('type');
        $this->assertSame('INV-P1', $rows['sale']['ref']);
        $this->assertSame('AARONS CLINIC', $rows['sale']['party']);
        $this->assertSame(4.0, (float) $rows['sale']['qty']);
        $this->assertSame(80.0, (float) $rows['sale']['profit']);
        $this->assertSame('PO-P1', $rows['purchase']['ref']);
        $this->assertSame('ABACUS PHARMA', $rows['purchase']['party']);
        $this->assertSame('—', $rows['purchase']['profit']); // purchase rows carry no profit

        $res = ToolCatalog::execute('product_report_details', ['search' => 'PO-P'], $actor);
        $this->assertStringContainsString('1 line item', $res['summary']);

        $res = ToolCatalog::execute('product_report_details', ['product' => 'PRD-CETA'], $actor);
        $this->assertStringContainsString('0 line item', $res['summary']);

        $bad = ToolCatalog::execute('product_report_details', ['sort' => 'evil'], $actor);
        $this->assertStringContainsString('sort', $bad['summary']);
    }

    public function test_friendly_filters_resolve(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $res = ToolCatalog::execute('product_report', ['product' => 'PRD-AMOX'], $actor);
        $this->assertSame(1, $res['data']['products_sold']);
        $res = ToolCatalog::execute('product_report', ['category' => 'ANTIBIOT'], $actor);
        $this->assertSame(1, $res['data']['total_products']);
        $res = ToolCatalog::execute('product_report', ['brand' => 'ACME'], $actor);
        $this->assertSame(1, $res['data']['total_products']);
        $res = ToolCatalog::execute('product_report', ['location' => 'Downtown'], $actor);
        $this->assertSame(200.0, (float) $res['data']['net_revenue']);
        $res = ToolCatalog::execute('product_report', ['supplier' => 'ABACUS'], $actor);
        $this->assertSame(300.0, (float) $res['data']['total_purchase_cost']);
        $res = ToolCatalog::execute('product_report', ['customer' => 'AARONS'], $actor);
        $this->assertSame(200.0, (float) $res['data']['net_revenue']);
        $res = ToolCatalog::execute('product_report', ['status' => 'cancelled'], $actor);
        $this->assertSame(0.0, (float) $res['data']['net_revenue']); // live-only default proves the filter landed

        // Bad refs fail early with a friendly message.
        $bad = ToolCatalog::execute('product_report', ['product' => 'nonexistent'], $actor);
        $this->assertStringContainsString('No product matching', $bad['summary']);
        $bad = ToolCatalog::execute('product_report', ['category' => 'nope'], $actor);
        $this->assertStringContainsString('No product category', $bad['summary']);
        $bad = ToolCatalog::execute('product_report', ['status' => 'bogus'], $actor);
        $this->assertStringContainsString('Sale status', $bad['summary']);
        $bad = ToolCatalog::execute('product_report', ['supplier' => 'nobody'], $actor);
        $this->assertStringContainsString('No supplier matching', $bad['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedCatalog($company);

        $staff = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($staff);
        foreach (['product_report', 'product_report_trend', 'product_report_movements', 'product_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny sales.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('product_report_breakdown', ['dimension' => 'product'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.product']);
        $this->actingAs($reporter);
        foreach (['product_report', 'product_report_trend', 'product_report_movements', 'product_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.product");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('product_report_breakdown', ['dimension' => 'product'], $reporter));
    }
}
