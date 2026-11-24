<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantProductSaleReportToolsTest extends TestCase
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
     * Two COMPLETED sales, one line each:
     *   INV-T1 (2026-11-05, customer AARONS, seller = actor): 10 × Amox 500
     *     @ 50 = 500 gross, line discount 10 → net_base 490; invoice
     *     discount 49 → net revenue 441, COGS 200, profit 241.
     *   INV-T2 (2026-11-12, walk-in, wholesale): 4 × Para 500 @ 25 = 100
     *     gross, no discounts → net 100, COGS 40, profit 60.
     * Company totals: qty 14, 2 products, 2 lines, 2 orders, gross 600,
     * discounts 59, net 541, cogs 240, profit 301.
     */
    private function seedSales(Customer $customer): void
    {
        $catA = ProductCategory::create(['name' => 'Antibiotics', 'is_active' => true]);
        $catB = ProductCategory::create(['name' => 'Painkillers', 'is_active' => true]);
        $brandA = ProductBrand::create(['name' => 'PharmaCo', 'is_active' => true]);
        $brandB = ProductBrand::create(['name' => 'MediLab', 'is_active' => true]);
        $p1 = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'category_id' => $catA->id, 'brand_id' => $brandA->id, 'is_active' => true]);
        $p2 = Product::create(['name' => 'Para 500', 'sku' => 'PRD-0002', 'type' => 'physical', 'cost_price' => 10, 'selling_price' => 25, 'category_id' => $catB->id, 'brand_id' => $brandB->id, 'is_active' => true]);

        $s1 = Sale::create([
            'invoice_no' => 'INV-T1', 'customer_id' => $customer->id,
            'sales_person_id' => $this->actor->id,
            'sale_date' => '2026-11-05', 'status' => 'COMPLETED', 'payment_status' => 'PARTIAL',
            'gross_subtotal' => 500, 'discount_total' => 10, 'net_subtotal' => 490,
            'invoice_discount_type' => 'PERCENTAGE', 'invoice_discount_value' => 10,
            'invoice_discount_amount' => 49,
            'tax_total' => 0, 'order_tax_amount' => 0, 'shipping_charges' => 0,
            'grand_total' => 441, 'amount_paid' => 200, 'balance_due' => 241,
            'price_type' => 'retail',
            'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $s1->id, 'product_id' => $p1->id,
            'quantity' => 10, 'unit_price' => 50, 'unit_cost' => 20,
            'discount_type' => 'FIXED', 'discount_value' => 10, 'discount_amount' => 10,
            'tax_rate' => 0, 'tax_amount' => 0, 'net_base' => 490, 'line_total' => 490,
        ]);

        $s2 = Sale::create([
            'invoice_no' => 'INV-T2', 'customer_id' => null,
            'sale_date' => '2026-11-12', 'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'gross_subtotal' => 100, 'discount_total' => 0, 'net_subtotal' => 100,
            'invoice_discount_amount' => 0,
            'tax_total' => 0, 'order_tax_amount' => 0, 'shipping_charges' => 0,
            'grand_total' => 100, 'amount_paid' => 100, 'balance_due' => 0,
            'price_type' => 'wholesale',
            'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $s2->id, 'product_id' => $p2->id,
            'quantity' => 4, 'unit_price' => 25, 'unit_cost' => 10,
            'discount_amount' => 0,
            'tax_rate' => 0, 'tax_amount' => 0, 'net_base' => 100, 'line_total' => 100,
        ]);

        // A draft exists but is excluded from the default live-only scope.
        $draft = Sale::create([
            'invoice_no' => 'INV-D1', 'customer_id' => $customer->id,
            'sale_date' => '2026-11-20', 'status' => 'DRAFT', 'payment_status' => 'UNPAID',
            'gross_subtotal' => 999, 'net_subtotal' => 999, 'invoice_discount_amount' => 0,
            'grand_total' => 999, 'amount_paid' => 0, 'balance_due' => 999,
            'created_by' => $this->actor->id,
        ]);
        SaleItem::create([
            'sale_id' => $draft->id, 'product_id' => $p1->id,
            'quantity' => 1, 'unit_price' => 999, 'unit_cost' => 20,
            'discount_amount' => 0, 'tax_amount' => 0, 'net_base' => 999, 'line_total' => 999,
        ]);
    }

    // =====================================================================

    public function test_summary_kpis_and_all_charts(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedSales($customer);

        $res = ToolCatalog::execute('product_sale_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(14.0, (float) $d['total_qty_sold']);
        $this->assertSame(2, $d['total_products_sold']);
        $this->assertSame(2, $d['total_line_items']);
        $this->assertSame(2, $d['total_orders']);
        $this->assertSame(600.0, (float) $d['gross_sales']);
        $this->assertSame(59.0, (float) $d['total_discounts']);   // 10 line + 49 invoice share
        $this->assertSame(541.0, (float) $d['net_revenue']);     // 441 + 100
        $this->assertSame(240.0, (float) $d['cogs']);
        $this->assertSame(301.0, (float) $d['gross_profit']);
        $this->assertEqualsWithDelta(55.64, (float) $d['margin'], 0.01);
        $this->assertEqualsWithDelta(42.8571, (float) $d['avg_selling_price'], 0.001);
        $this->assertSame(270.5, (float) $d['avg_order_value']);

        // Pies + top-10 bars ride along.
        $cats = collect($res['table_category_distribution']['rows'])->keyBy('slice');
        $this->assertSame(441.0, (float) $cats['Antibiotics']['value']);
        $this->assertSame(100.0, (float) $cats['Painkillers']['value']);
        $brands = collect($res['table_brand_distribution']['rows'])->keyBy('slice');
        $this->assertSame(441.0, (float) $brands['PharmaCo']['value']);
        $this->assertSame('Amox 500', $res['table_top_by_revenue']['rows'][0]['slice']);
        $this->assertSame(10.0, (float) $res['table_top_by_quantity']['rows'][0]['value']);
        $this->assertSame('Amox 500', $res['table_top_by_profit']['rows'][0]['slice']);
    }

    public function test_trend_buckets_revenue_profit_and_qty(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedSales($customer);

        $res = ToolCatalog::execute('product_sale_report_trend', [
            'date_from' => '2026-10-01', 'date_to' => '2026-12-31', 'group_by' => 'monthly',
        ], $actor);
        $rows = collect($res['table']['rows'])->keyBy('period');
        $this->assertSame(541.0, (float) $rows['Nov 2026']['revenue']);
        $this->assertSame(301.0, (float) $rows['Nov 2026']['profit']);
        $this->assertSame(14.0, (float) $rows['Nov 2026']['qty']);
        $this->assertSame(0.0, (float) $rows['Oct 2026']['revenue']);   // zero-filled

        $daily = ToolCatalog::execute('product_sale_report_trend', [
            'date_from' => '2026-11-01', 'date_to' => '2026-11-30', 'group_by' => 'daily',
        ], $actor);
        $days = collect($daily['table']['rows'])->keyBy('period');
        $this->assertSame(441.0, (float) $days['Nov 05']['revenue']);
        $this->assertSame(100.0, (float) $days['Nov 12']['revenue']);

        $bad = ToolCatalog::execute('product_sale_report_trend', ['group_by' => 'hourly'], $actor);
        $this->assertStringContainsString('group_by', $bad['summary']);
    }

    public function test_breakdowns_cover_every_tab_dimension(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedSales($customer);

        $byProduct = ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'product'], $actor);
        $this->assertSame(2, count($byProduct['table']['rows']));
        $row = $byProduct['table']['rows'][0];   // ordered by net_revenue desc → Amox
        $this->assertSame('Amox 500', $row['name']);
        $this->assertSame('PRD-0001', $row['sku']);
        $this->assertSame('Antibiotics', $row['category']);
        $this->assertSame(10.0, (float) $row['qty']);
        $this->assertSame(1, $row['orders']);
        $this->assertSame(500.0, (float) $row['gross']);
        $this->assertSame(59.0, (float) $row['discounts']);
        $this->assertSame(441.0, (float) $row['net']);
        $this->assertSame(241.0, (float) $row['profit']);
        $this->assertSame('54.65%', $row['margin']);

        $byCategory = ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'category'], $actor);
        $rows = collect($byCategory['table']['rows'])->keyBy('category');
        $this->assertSame('Amox 500', $rows['Antibiotics']['name']);
        $this->assertSame(441.0, (float) $rows['Antibiotics']['net']);
        $this->assertSame('Para 500', $rows['Painkillers']['name']);
        $this->assertSame(100.0, (float) $rows['Painkillers']['net']);

        $byBrand = ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'brand'], $actor);
        $rows = collect($byBrand['table']['rows'])->keyBy('brand');
        $this->assertSame(441.0, (float) $rows['PharmaCo']['net']);
        $this->assertSame(60.0, (float) $rows['MediLab']['profit']);

        $byBranch = ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'branch'], $actor);
        $row = $byBranch['table']['rows'][0];   // both sales are branch-less → Unassigned
        $this->assertSame('Unassigned', $row['name']);
        $this->assertSame(14.0, (float) $row['qty']);
        $this->assertSame(541.0, (float) $row['net']);
        $this->assertSame(301.0, (float) $row['profit']);

        $bad = ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_grid_rows_sort_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedSales($customer);

        $res = ToolCatalog::execute('product_sale_report_details', [], $actor);
        $this->assertStringContainsString('2 line item', $res['summary'], json_encode($res));
        $rows = collect($res['table']['rows'])->keyBy('invoice');
        $this->assertSame('Amox 500', $rows['INV-T1']['product']);
        $this->assertSame('AARONS CLINIC', $rows['INV-T1']['customer']);
        $this->assertSame(10.0, (float) $rows['INV-T1']['qty']);
        $this->assertSame(10.0, (float) $rows['INV-T1']['discount']);
        $this->assertSame(49.0, (float) $rows['INV-T1']['inv_discount']);
        $this->assertSame(490.0, (float) $rows['INV-T1']['total']);
        $this->assertSame(241.0, (float) $rows['INV-T1']['profit']);   // 490 − 49 share − 200 cost
        $this->assertSame('Walk-in Customer', $rows['INV-T2']['customer']);

        // Search + filters resolve.
        $res = ToolCatalog::execute('product_sale_report_details', ['search' => 'INV-T2'], $actor);
        $this->assertStringContainsString('1 line item', $res['summary']);
        $this->assertSame('Para 500', $res['table']['rows'][0]['product']);

        $res = ToolCatalog::execute('product_sale_report_details', ['product' => 'Amox'], $actor);
        $this->assertStringContainsString('1 line item', $res['summary']);
        $this->assertSame('INV-T1', $res['table']['rows'][0]['invoice']);

        $res = ToolCatalog::execute('product_sale_report_details', ['category' => 'Painkillers'], $actor);
        $this->assertStringContainsString('1 line item', $res['summary']);

        $res = ToolCatalog::execute('product_sale_report_details', ['price_type' => 'wholesale'], $actor);
        $this->assertStringContainsString('1 line item', $res['summary']);
        $this->assertSame('INV-T2', $res['table']['rows'][0]['invoice']);

        // Explicit status filter surfaces the draft line.
        $res = ToolCatalog::execute('product_sale_report_details', ['status' => 'draft'], $actor);
        $this->assertStringContainsString('1 line item', $res['summary']);
        $this->assertSame('INV-D1', $res['table']['rows'][0]['invoice']);

        // Bad filters fail early.
        $res = ToolCatalog::execute('product_sale_report_details', ['product' => 'nothing'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
        $res = ToolCatalog::execute('product_sale_report_details', ['price_type' => 'retail-plus'], $actor);
        $this->assertStringContainsString('price_type', $res['summary']);
        $res = ToolCatalog::execute('product_sale_report', ['category' => 'furniture'], $actor);
        $this->assertStringContainsString('No product category matching', $res['summary']);
        $res = ToolCatalog::execute('product_sale_report', ['brand' => 'nokia'], $actor);
        $this->assertStringContainsString('No product brand matching', $res['summary']);
        $res = ToolCatalog::execute('product_sale_report', ['status' => 'weird'], $actor);
        $this->assertStringContainsString('status', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS CLINIC', 'code' => 'CU-0001', 'is_active' => true]);
        $this->seedSales($customer);

        // products.view alone is NOT the report permission.
        $staff = $this->scopedUser($company, ['products.view']);
        $this->actingAs($staff);
        foreach (['product_sale_report', 'product_sale_report_trend', 'product_sale_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny products.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'product'], $staff));

        // The page's real permission opens every tool.
        $reporter = $this->scopedUser($company, ['pos_reports.product_sale']);
        $this->actingAs($reporter);
        foreach (['product_sale_report', 'product_sale_report_trend', 'product_sale_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.product_sale");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('product_sale_report_breakdown', ['dimension' => 'product'], $reporter));
    }
}
