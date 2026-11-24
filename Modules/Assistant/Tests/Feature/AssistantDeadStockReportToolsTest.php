<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\MasterProductStock;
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

class AssistantDeadStockReportToolsTest extends TestCase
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

    private function completedSale(string $invoice, string $saleDate, ?int $branchId, array $items): Sale
    {
        $sale = Sale::create([
            'invoice_no' => $invoice, 'branch_id' => $branchId,
            'sale_date' => $saleDate, 'status' => 'COMPLETED', 'payment_status' => 'PAID',
            'grand_total' => 100, 'amount_paid' => 100, 'balance_due' => 0,
            'created_by' => $this->actor->id,
        ]);
        foreach ($items as [$productId, $qty]) {
            SaleItem::create([
                'sale_id' => $sale->id, 'product_id' => $productId,
                'quantity' => $qty, 'unit_price' => 10, 'unit_cost' => 5,
                'line_total' => $qty * 10,
            ]);
        }
        return $sale;
    }

    /**
     * Three stocked products (default dead_after = 90, as_of = today):
     *   NEVER — 10 units @5 (50 at cost) at Head Office, created 200d ago,
     *           never sold                       → NEVER_SOLD, 200d idle
     *   STALE — 5 units @20 (100 at cost) at Downtown, last sold 200d ago
     *           (3 units, inside the 12-month window)
     *           → CRITICAL (≥180d), 200d idle
     *   ALIVE — 8 units @7 (56 at cost), sold 5 days ago → NOT dead
     * Dead totals: 2 items / 15 units / 150 at cost / 300 at retail —
     * 72.82% of the 206 total inventory value at cost.
     */
    private function seedDeadStock(Company $company): array
    {
        $antibiotics = ProductCategory::create(['company_id' => $company->id, 'name' => 'Antibiotics', 'is_active' => true]);
        $analgesics = ProductCategory::create(['company_id' => $company->id, 'name' => 'Analgesics', 'is_active' => true]);
        $pharmaco = ProductBrand::create(['company_id' => $company->id, 'name' => 'Pharmaco', 'is_active' => true]);
        $generic = ProductBrand::create(['company_id' => $company->id, 'name' => 'Generic', 'is_active' => true]);
        $downtown = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);

        $never = Product::create(['name' => 'Dusty Pills', 'sku' => 'PRD-DEAD1', 'type' => 'physical', 'cost_price' => 5, 'selling_price' => 10, 'is_active' => true, 'category_id' => $antibiotics->id, 'brand_id' => $pharmaco->id]);
        $never->created_at = now()->subDays(200);
        $never->save();
        MasterProductStock::create(['company_id' => $company->id, 'branch_id' => null, 'product_id' => $never->id, 'quantity' => 10]);

        $stale = Product::create(['name' => 'Stale Syrup', 'sku' => 'PRD-DEAD2', 'type' => 'physical', 'cost_price' => 20, 'selling_price' => 40, 'is_active' => true, 'category_id' => $analgesics->id, 'brand_id' => $generic->id]);
        MasterProductStock::create(['company_id' => $company->id, 'branch_id' => $downtown->id, 'product_id' => $stale->id, 'quantity' => 5]);
        $this->completedSale('INV-OLD', now()->subDays(200)->toDateString(), $downtown->id, [[$stale->id, 3]]);

        $alive = Product::create(['name' => 'Fast Tabs', 'sku' => 'PRD-LIVE1', 'type' => 'physical', 'cost_price' => 7, 'selling_price' => 14, 'is_active' => true]);
        MasterProductStock::create(['company_id' => $company->id, 'branch_id' => null, 'product_id' => $alive->id, 'quantity' => 8]);
        $this->completedSale('INV-NEW', now()->subDays(5)->toDateString(), null, [[$alive->id, 4]]);

        return [$never, $stale, $alive, $downtown];
    }

    // =====================================================================

    public function test_summary_kpis_and_charts(): void
    {
        [$actor, $company] = $this->context();
        [$never, $stale] = $this->seedDeadStock($company);

        $res = ToolCatalog::execute('dead_stock_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(2, $d['dead_items']);
        $this->assertSame(15.0, (float) $d['dead_quantity']);
        $this->assertSame(150.0, (float) $d['dead_value_cost']);      // 50 + 100
        $this->assertSame(300.0, (float) $d['dead_value_retail']);   // 100 + 200
        $this->assertSame(206.0, (float) $d['total_inventory_value_cost']);
        $this->assertEqualsWithDelta(72.82, (float) $d['dead_pct_of_inventory'], 0.01);
        $this->assertSame(1, $d['never_sold_count']);
        $this->assertSame(1, $d['critical_count']);                  // STALE is 200d idle
        $this->assertSame(200.0, (float) $d['avg_days_idle']);       // sold-dead = STALE only

        // Aging distribution covers ALL stocked products, not just dead ones:
        // NEVER 50 → 'Never Sold', STALE 100 → '180+ Days', ALIVE 56 → '0-30 Days'.
        $aging = collect($res['table_aging_distribution']['rows'])->keyBy('slice');
        $this->assertSame(50.0, (float) $aging['Never Sold']['value']);
        $this->assertSame(100.0, (float) $aging['180+ Days']['value']);
        $this->assertSame(56.0, (float) $aging['0-30 Days']['value']);

        $byCat = collect($res['table_dead_value_by_category']['rows'])->keyBy('slice');
        $this->assertSame(100.0, (float) $byCat['Analgesics']['value']);
        $this->assertSame(50.0, (float) $byCat['Antibiotics']['value']);
        $this->assertSame('Stale Syrup', $res['table_top_dead_by_value']['rows'][0]['slice']);
    }

    public function test_items_grid_metrics_search_sort_and_filters(): void
    {
        [$actor, $company] = $this->context();
        [$never, $stale, $alive] = $this->seedDeadStock($company);

        $res = ToolCatalog::execute('dead_stock_report_items', [], $actor);
        $this->assertStringContainsString('2 dead item', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('product');

        // Default sort = value at cost desc → STALE (100) first.
        $this->assertSame('Stale Syrup', $res['table']['rows'][0]['product']);
        $s = $rows['Stale Syrup'];
        $this->assertSame(5.0, (float) $s['on_hand']);
        $this->assertSame(100.0, (float) $s['value_cost']);
        $this->assertSame(200.0, (float) $s['value_retail']);
        $this->assertSame(200, (int) $s['days_idle']);
        $this->assertSame('CRITICAL', $s['aging']);
        $this->assertSame(3.0, (float) $s['sold_year']);
        $this->assertSame(now()->subDays(200)->toDateString(), $s['last_sale']);

        $n = $rows['Dusty Pills'];
        $this->assertSame('NEVER_SOLD', $n['aging']);
        $this->assertSame('—', $n['last_sale']);
        $this->assertSame(200, (int) $n['days_idle']);   // days since product creation

        // Search narrows the grid.
        $res = ToolCatalog::execute('dead_stock_report_items', ['search' => 'dusty'], $actor);
        $this->assertSame(['Dusty Pills'], collect($res['table']['rows'])->pluck('product')->all());

        // Friendly filters resolve to the controller's ids.
        $res = ToolCatalog::execute('dead_stock_report_items', ['product' => 'stale'], $actor);
        $this->assertSame(['Stale Syrup'], collect($res['table']['rows'])->pluck('product')->all());
        $res = ToolCatalog::execute('dead_stock_report_items', ['category' => 'Antibiotics'], $actor);
        $this->assertSame(['Dusty Pills'], collect($res['table']['rows'])->pluck('product')->all());
        $res = ToolCatalog::execute('dead_stock_report_items', ['brand' => 'Generic'], $actor);
        $this->assertSame(['Stale Syrup'], collect($res['table']['rows'])->pluck('product')->all());
        $res = ToolCatalog::execute('dead_stock_report_items', ['location' => 'Downtown'], $actor);
        $this->assertSame(['Stale Syrup'], collect($res['table']['rows'])->pluck('product')->all());

        // Threshold / never-sold toggles mirror the page filters.
        $res = ToolCatalog::execute('dead_stock_report_items', ['dead_after' => 250], $actor);
        $this->assertSame(0, count($res['table']['rows']));
        $res = ToolCatalog::execute('dead_stock_report_items', ['include_never_sold' => false], $actor);
        $this->assertSame(['Stale Syrup'], collect($res['table']['rows'])->pluck('product')->all());

        // Sorting by days_idle asc still returns both dead items.
        $res = ToolCatalog::execute('dead_stock_report_items', ['sort' => 'days_idle', 'direction' => 'asc'], $actor);
        $this->assertCount(2, $res['table']['rows']);

        // Bad refs fail early with a friendly summary.
        $res = ToolCatalog::execute('dead_stock_report_items', ['product' => 'nothing-here'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
        $res = ToolCatalog::execute('dead_stock_report_items', ['category' => 'nothing'], $actor);
        $this->assertStringContainsString('No product category matching', $res['summary']);
        $res = ToolCatalog::execute('dead_stock_report_items', ['location' => 'Atlantis'], $actor);
        $this->assertStringContainsString('No active location matching', $res['summary']);
    }

    public function test_breakdowns_by_category_brand_and_branch(): void
    {
        [$actor, $company] = $this->context();
        $this->seedDeadStock($company);

        $byCat = ToolCatalog::execute('dead_stock_report_breakdown', ['dimension' => 'category'], $actor);
        $rows = collect($byCat['table']['rows'])->keyBy('name');
        $this->assertSame(100.0, (float) $rows['Analgesics']['value_cost']);
        $this->assertSame(1, $rows['Analgesics']['items']);
        $this->assertSame(0, $rows['Analgesics']['never_sold']);
        $this->assertSame(50.0, (float) $rows['Antibiotics']['value_cost']);
        $this->assertSame(1, $rows['Antibiotics']['never_sold']);
        $this->assertSame(200, $rows['Antibiotics']['oldest']);

        $byBrand = ToolCatalog::execute('dead_stock_report_breakdown', ['dimension' => 'brand'], $actor);
        $rows = collect($byBrand['table']['rows'])->keyBy('name');
        $this->assertSame(100.0, (float) $rows['Generic']['value_cost']);
        $this->assertSame(50.0, (float) $rows['Pharmaco']['value_cost']);

        // Branch tab evaluates dead stock per branch: STALE at Downtown,
        // NEVER's NULL-branch stock folds into Head Office.
        $byBranch = ToolCatalog::execute('dead_stock_report_breakdown', ['dimension' => 'branch'], $actor);
        $rows = collect($byBranch['table']['rows'])->keyBy('name');
        $this->assertSame(100.0, (float) $rows['Downtown']['value_cost']);
        $this->assertSame(5.0, (float) $rows['Downtown']['qty']);
        $this->assertSame(0, $rows['Downtown']['never_sold']);
        $this->assertSame(50.0, (float) $rows['Head Office']['value_cost']);
        $this->assertSame(1, $rows['Head Office']['never_sold']);
        $this->assertSame(200, $rows['Head Office']['oldest']);

        $bad = ToolCatalog::execute('dead_stock_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedDeadStock($company);

        $staff = $this->scopedUser($company, ['products.view']);
        $this->actingAs($staff);
        foreach (['dead_stock_report', 'dead_stock_report_items'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny products.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('dead_stock_report_breakdown', ['dimension' => 'category'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.dead_stock']);
        $this->actingAs($reporter);
        foreach (['dead_stock_report', 'dead_stock_report_items'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.dead_stock");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('dead_stock_report_breakdown', ['dimension' => 'category'], $reporter));
    }
}
