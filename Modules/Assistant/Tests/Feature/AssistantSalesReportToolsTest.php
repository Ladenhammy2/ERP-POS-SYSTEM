<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Product;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\SalesReturnItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSalesReportToolsTest extends TestCase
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
     * One COMPLETED sale (10 × P1 @ 50 = 500 gross, cost 20 → COGS 200,
     * line discount 10, net 490; paid 200, due 300) plus a COMPLETED
     * return of 2 units (gross 100, COGS 40). Expected net-of-returns:
     * gross 400 / net 390 / cogs 160 / profit 230 / margin ≈58.97%.
     */
    private function saleWithReturn(Company $company, Customer $customer, Product $product): Sale
    {
        $sale = Sale::create([
            'invoice_no' => 'INV-T1', 'customer_id' => $customer->id,
            'sale_date' => '2026-11-05', 'status' => 'COMPLETED', 'payment_status' => 'PARTIAL',
            'grand_total' => 500, 'amount_paid' => 200, 'balance_due' => 300,
            'gross_subtotal' => 500, 'net_subtotal' => 490,
            'discount_total' => 10, 'invoice_discount_amount' => 0,
            'tax_total' => 0, 'order_tax_amount' => 0, 'shipping_charges' => 0,
            'created_by' => $this->actor->id,
        ]);
        $item = SaleItem::create([
            'sale_id' => $sale->id, 'product_id' => $product->id,
            'quantity' => 10, 'unit_price' => 50, 'unit_cost' => 20,
            'discount_amount' => 10, 'net_base' => 490, 'line_total' => 490,
        ]);
        SalePayment::create([
            'payment_no' => 'PAY-T1', 'sale_id' => $sale->id,
            'payment_date' => '2026-11-05', 'amount' => 200, 'payment_method' => 'CASH',
            'created_by' => $this->actor->id,
        ]);
        $return = SalesReturn::create([
            'return_number' => 'RET-T1', 'original_sale_id' => $sale->id,
            'customer_id' => $customer->id, 'return_date' => '2026-11-06',
            'status' => 'COMPLETED', 'return_total' => 100,
        ]);
        SalesReturnItem::create([
            'sales_return_id' => $return->id, 'original_sale_item_id' => $item->id,
            'product_id' => $product->id, 'quantity' => 2, 'unit_price' => 50,
            'unit_cost' => 20, 'discount_amount' => 0, 'invoice_discount_share' => 0,
            'net_base' => 100, 'line_total' => 100,
        ]);
        return $sale;
    }

    // =====================================================================

    public function test_summary_kpis_and_profit_block_are_net_of_returns(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true]);
        $this->saleWithReturn($company, $customer, $product);

        $res = ToolCatalog::execute('sales_report', [], $actor);
        $d = $res['data'];

        // KPI cards — sale-level sums.
        $this->assertSame(1, $d['total_sales']);
        $this->assertSame(500.0, (float) $d['total_revenue']);
        $this->assertSame(200.0, (float) $d['total_collected']);
        $this->assertSame(300.0, (float) $d['total_outstanding']);
        $this->assertSame(10.0, (float) $d['total_discount']);
        $this->assertSame(500.0, (float) $d['avg_sale_value']);

        // Profit block — net of the return.
        $this->assertSame(400.0, (float) $d['gross_revenue']);   // 500 − 100
        $this->assertSame(390.0, (float) $d['net_revenue']);    // 490 − 100
        $this->assertSame(160.0, (float) $d['cogs']);           // 200 − 40
        $this->assertSame(230.0, (float) $d['gross_profit']);   // 390 − 160
        $this->assertEqualsWithDelta(58.97, (float) $d['gross_profit_margin'], 0.01);
        $this->assertSame(1, $d['sales_returns_count']);
        $this->assertSame(100.0, (float) $d['sales_returns_net']);

        // Pies + top-5 bars ride along.
        $this->assertNotEmpty($res['table_status_distribution']['rows']);
        $this->assertSame('AARONS', $res['table_top_customers']['rows'][0]['slice']);
        $this->assertSame('Amox 500', $res['table_top_products']['rows'][0]['slice']);
    }

    public function test_trend_groups_periods_and_zero_fills(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true]);
        $this->saleWithReturn($company, $customer, $product);

        $res = ToolCatalog::execute('sales_report_trend', [
            'date_from' => '2026-11-01', 'date_to' => '2026-12-31', 'group_by' => 'monthly',
        ], $actor);
        $rows = collect($res['table']['rows'])->keyBy('period');
        $this->assertSame(500.0, (float) $rows['Nov 2026']['revenue']);
        $this->assertSame(200.0, (float) $rows['Nov 2026']['collected']);
        $this->assertSame(160.0, (float) $rows['Nov 2026']['cogs']);       // 200 − 40 return cost
        $this->assertSame(230.0, (float) $rows['Nov 2026']['profit']);     // net 390 − cogs 160
        $this->assertSame(0.0, (float) $rows['Dec 2026']['revenue']);      // zero-filled, not skipped
    }

    public function test_breakdowns_cover_every_tab_dimension(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true]);
        $this->saleWithReturn($company, $customer, $product);

        $byCustomer = ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'customer'], $actor);
        $row = $byCustomer['table']['rows'][0];
        $this->assertSame('AARONS', $row['name']);
        $this->assertSame(400.0, (float) $row['revenue']);   // 500 − 100 returned
        $this->assertSame(300.0, (float) $row['outstanding']);

        $byProduct = ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'product'], $actor);
        $row = $byProduct['table']['rows'][0];
        $this->assertSame(8.0, (float) $row['qty']);          // 10 − 2 returned
        $this->assertSame(230.0, (float) $row['profit']);

        $byMethod = ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'payment_method'], $actor);
        $row = $byMethod['table']['rows'][0];
        $this->assertSame('cash', $row['method']);
        $this->assertSame(200.0, (float) $row['amount']);

        $byBranch = ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertNotEmpty($byBranch['table']['rows']);

        $bad = ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_details_grid_lists_invoices_and_respects_status_scope(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true]);
        $this->saleWithReturn($company, $customer, $product);

        // A draft sale exists but is excluded from the default live-only scope.
        Sale::create([
            'invoice_no' => 'INV-DRAFT', 'customer_id' => $customer->id,
            'sale_date' => '2026-11-07', 'status' => 'DRAFT', 'payment_status' => 'UNPAID',
            'grand_total' => 999, 'amount_paid' => 0, 'balance_due' => 999,
            'created_by' => $this->actor->id,
        ]);

        $res = ToolCatalog::execute('sales_report_details', [], $actor);
        $this->assertStringContainsString('1 invoice', $res['summary'], json_encode($res));
        $this->assertSame('INV-T1', $res['table']['rows'][0]['invoice']);
        $this->assertSame('AARONS', $res['table']['rows'][0]['customer']);
        $this->assertSame(300.0, (float) $res['table']['rows'][0]['due']);

        // Explicit status filter surfaces the draft.
        $res = ToolCatalog::execute('sales_report_details', ['status' => 'draft'], $actor);
        $this->assertSame('INV-DRAFT', $res['table']['rows'][0]['invoice']);
    }

    public function test_friendly_filters_resolve_and_bad_ones_fail_early(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true]);
        $this->saleWithReturn($company, $customer, $product);

        // Friendly refs resolve: customer name, payment method alias.
        $res = ToolCatalog::execute('sales_report', ['customer' => 'AARONS', 'payment_method' => 'cash'], $actor);
        $this->assertSame(1, $res['data']['total_sales'], json_encode($res));

        $res = ToolCatalog::execute('sales_report', ['customer' => 'nobody'], $actor);
        $this->assertStringContainsString('No customer matching', $res['summary']);

        $res = ToolCatalog::execute('sales_report', ['status' => 'weird'], $actor);
        $this->assertStringContainsString('status', $res['summary']);

        $res = ToolCatalog::execute('sales_report', ['payment_method' => 'bitcoin'], $actor);
        $this->assertStringContainsString('Payment method', $res['summary']);

        $res = ToolCatalog::execute('sales_report_trend', ['group_by' => 'hourly'], $actor);
        $this->assertStringContainsString('group_by', $res['summary']);
    }

    public function test_emitted_schema_keeps_optional_filters_optional(): void
    {
        [$actor] = $this->context();
        $tools = collect(ToolCatalog::forUser($actor))->keyBy('name');

        // Regression: a legacy rule force-marked every param named customer/
        // supplier/employee/product/etc. as required — the provider then
        // rejected bare totals calls ("missing properties: 'customer'")
        // before the tool ever ran.
        $this->assertArrayNotHasKey('required', $tools['sales_report']['parameters']);
        foreach (['sales_report_trend', 'sales_report_details', 'purchases_report', 'sale_payments_report', 'purchase_payments_report'] as $name) {
            if (isset($tools[$name])) {
                $this->assertArrayNotHasKey('required', $tools[$name]['parameters'], "{$name} filters must stay optional");
            }
        }
        $this->assertSame(['dimension'], $tools['sales_report_breakdown']['parameters']['required'] ?? []);

        // Genuinely required params still emit a required list.
        $this->assertContains('destination', $tools['navigate']['parameters']['required'] ?? []);
        $this->assertContains('topic', $tools['how_to']['parameters']['required'] ?? []);
        $this->assertContains('min_amount', $tools['large_sales']['parameters']['required'] ?? []);
        $this->assertContains('customer', $tools['customer_ledger']['parameters']['required'] ?? []);
        $this->assertContains('supplier', $tools['supplier_purchases']['parameters']['required'] ?? []);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'AARONS', 'code' => 'CU-0001', 'is_active' => true]);
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 50, 'is_active' => true]);
        $this->saleWithReturn($company, $customer, $product);

        // sales.view alone is NOT the report permission.
        $seller = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($seller);
        foreach (['sales_report', 'sales_report_trend', 'sales_report_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $seller), "$tool should deny sales.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'branch'], $seller));

        // The page's real permission opens every tool.
        $reporter = $this->scopedUser($company, ['pos_reports.sales']);
        $this->actingAs($reporter);
        foreach (['sales_report', 'sales_report_trend', 'sales_report_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.sales");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('sales_report_breakdown', ['dimension' => 'branch'], $reporter));
    }
}
