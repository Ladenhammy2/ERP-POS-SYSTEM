<?php

namespace Modules\Assistant\Tests\Feature;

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

class AssistantProductTrendReportToolsTest extends TestCase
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
     * The page's two windows, made explicit everywhere: current = the last
     * 10 days, prior = the 10 days immediately before that.
     */
    private function window(): array
    {
        return [
            'date_from' => now()->subDays(9)->toDateString(),
            'date_to' => now()->toDateString(),
        ];
    }

    private function makeSale(string $invoiceNo, string $saleDate, array $lines): void
    {
        $net = collect($lines)->sum(fn ($l) => $l[1] * $l[2]); // Σ qty × price
        $sale = Sale::create([
            'invoice_no' => $invoiceNo,
            'sales_person_id' => $this->actor->id,
            'sale_date' => $saleDate,
            'status' => 'COMPLETED',
            'payment_status' => 'PAID',
            'gross_subtotal' => $net,
            'net_subtotal' => $net,
            'invoice_discount_amount' => 0,
            'grand_total' => $net,
            'amount_paid' => $net,
            'balance_due' => 0,
            'created_by' => $this->actor->id,
        ]);
        foreach ($lines as [$product, $qty, $price]) {
            SaleItem::create([
                'sale_id' => $sale->id,
                'product_id' => $product->id,
                'quantity' => $qty,
                'unit_price' => $price,
                'unit_cost' => 5,
                'net_base' => $qty * $price,
                'line_total' => $qty * $price,
            ]);
        }
    }

    /**
     * Five products with deliberately different momentum:
     *   Riser   prior 10 → current 20  (+100% → RISING)
     *   Faller  prior 20 → current 5   (−75%  → FALLING)
     *   Steady  prior 10 → current 12  (+20%  → STABLE)
     *   Newbie  prior 0  → current 8   (NEW — no baseline)
     *   Goner   prior 6  → current 0   (LOST)
     * All unit price 10 → revenue_current = qty_current × 10.
     */
    private function seedTrends(): array
    {
        $beverages = ProductCategory::create(['name' => 'Beverages', 'is_active' => true]);
        $snacks = ProductCategory::create(['name' => 'Snacks', 'is_active' => true]);
        $acme = ProductBrand::create(['name' => 'Acme', 'is_active' => true]);
        $bestco = ProductBrand::create(['name' => 'BestCo', 'is_active' => true]);

        $mk = fn (string $name, string $sku, $cat, $brand) => Product::create([
            'name' => $name, 'sku' => $sku, 'category_id' => $cat->id, 'brand_id' => $brand->id,
            'selling_price' => 10, 'cost_price' => 5, 'is_active' => true, 'type' => 'physical',
        ]);
        $riser = $mk('Riser', 'SKU-RSR', $beverages, $acme);
        $faller = $mk('Faller', 'SKU-FLR', $beverages, $bestco);
        $steady = $mk('Steady', 'SKU-STD', $beverages, $bestco);
        $newbie = $mk('Newbie', 'SKU-NWB', $snacks, $acme);
        $goner = $mk('Goner', 'SKU-GNR', $snacks, $bestco);

        MasterProductStock::create(['product_id' => $riser->id, 'quantity' => 40]);

        $priorDate = now()->subDays(15)->toDateString();
        $currentDate = now()->subDays(5)->toDateString();
        $this->makeSale('INV-P1', $priorDate, [[$riser, 10, 10], [$faller, 20, 10], [$steady, 10, 10], [$goner, 6, 10]]);
        $this->makeSale('INV-C1', $currentDate, [[$riser, 20, 10], [$faller, 5, 10], [$steady, 12, 10], [$newbie, 8, 10]]);

        return compact('beverages', 'snacks', 'acme', 'bestco', 'riser', 'faller', 'steady', 'newbie', 'goner');
    }

    // =====================================================================

    public function test_report_kpis_direction_pie_bars_and_velocity(): void
    {
        [$actor, $company] = $this->context();
        $this->seedTrends();

        $res = ToolCatalog::execute('product_trend_report', $this->window(), $actor);
        $this->assertArrayNotHasKey('error', $res);
        $d = $res['data'];

        $this->assertSame(5, $d['products_tracked']);
        $this->assertSame(1, $d['rising_count']);
        $this->assertSame(1, $d['falling_count']);
        $this->assertSame(1, $d['stable_count']);
        $this->assertSame(1, $d['new_count']);
        $this->assertSame(1, $d['lost_count']);
        $this->assertSame(45.0, (float) $d['total_qty_current']);
        $this->assertSame(46.0, (float) $d['total_qty_prior']);
        $this->assertEqualsWithDelta(-2.1739, (float) $d['overall_change_pct'], 0.001);
        $this->assertSame('Riser', $d['top_gainer']);
        $this->assertSame(10.0, (float) $d['top_gainer_change']);
        $this->assertSame(10, $d['window_days']);

        // Direction pie + gainers/losers bars ride along.
        $pie = collect($res['table_direction_distribution']['rows'])->keyBy('slice');
        $this->assertSame(1, $pie['Rising']['value']);
        $this->assertSame(1, $pie['Lost']['value']);
        $this->assertSame('Riser', $res['table_top_gainers']['rows'][0]['slice']);
        $this->assertSame(10.0, (float) $res['table_top_gainers']['rows'][0]['value']);
        $this->assertSame('Faller', $res['table_top_losers']['rows'][0]['slice']);
        $this->assertSame(15.0, (float) $res['table_top_losers']['rows'][0]['value']);

        // Velocity chart: daily → 10 periods, one column per top-5 product.
        $velCols = collect($res['table_velocity_trend']['columns'])->pluck('label');
        $this->assertContains('Riser', $velCols);
        $this->assertCount(10, $res['table_velocity_trend']['rows']);
    }

    public function test_items_grid_metrics_sort_search_and_direction(): void
    {
        [$actor, $company] = $this->context();
        $this->seedTrends();

        $res = ToolCatalog::execute('product_trend_items', $this->window(), $actor);
        $this->assertStringContainsString('5 product', $res['summary']);
        $rows = collect($res['table']['rows'])->keyBy('product');

        $r = $rows['Riser'];
        $this->assertSame(20.0, (float) $r['qty_cur']);
        $this->assertSame(10.0, (float) $r['qty_prior']);
        $this->assertSame(10.0, (float) $r['change']);
        $this->assertSame('100.0%', $r['pct']);
        $this->assertEqualsWithDelta(2.0, (float) $r['velocity'], 0.001); // 20 units / 10 days
        $this->assertSame(200.0, (float) $r['revenue']);
        $this->assertSame(40.0, (float) $r['on_hand']);
        $this->assertSame('rising', $r['trend']);

        $this->assertSame('-75.0%', $rows['Faller']['pct']);
        $this->assertSame('falling', $rows['Faller']['trend']);
        $this->assertSame('—', $rows['Newbie']['pct']); // no prior baseline
        $this->assertSame('new', $rows['Newbie']['trend']);
        $this->assertSame('lost', $rows['Goner']['trend']);
        $this->assertSame('stable', $rows['Steady']['trend']);

        // Default sort = biggest qty gain first.
        $this->assertSame('Riser', $res['table']['rows'][0]['product']);

        // Direction filter (the page tabs).
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['direction' => 'new'], $actor);
        $this->assertCount(1, $res['table']['rows']);
        $this->assertSame('Newbie', $res['table']['rows'][0]['product']);

        // Search + explicit sort.
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['search' => 'goner'], $actor);
        $this->assertCount(1, $res['table']['rows']);
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['sort' => 'product_name', 'order' => 'asc'], $actor);
        $this->assertSame('Faller', $res['table']['rows'][0]['product']);

        // Filter refs resolve.
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['category' => 'Beverages'], $actor);
        $this->assertCount(3, $res['table']['rows']);
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['brand' => 'Acme'], $actor);
        $this->assertCount(2, $res['table']['rows']);
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['product' => 'Riser'], $actor);
        $this->assertCount(1, $res['table']['rows']);

        // Bad filters fail early with friendly messages.
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['direction' => 'skyrocketing'], $actor);
        $this->assertStringContainsString('direction', $res['summary']);
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['product' => 'nothing-like-this'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
        $res = ToolCatalog::execute('product_trend_items', $this->window() + ['category' => 'zzz'], $actor);
        $this->assertStringContainsString('No product category', $res['summary']);
    }

    public function test_breakdowns_cover_category_and_brand(): void
    {
        [$actor, $company] = $this->context();
        $this->seedTrends();

        $byCat = ToolCatalog::execute('product_trend_report_breakdown', $this->window() + ['dimension' => 'category'], $actor);
        $cats = collect($byCat['table']['rows'])->keyBy('name');
        $this->assertSame(3, $cats['Beverages']['products']);
        $this->assertSame(37.0, (float) $cats['Beverages']['qty_cur']);   // 20 + 5 + 12
        $this->assertSame(40.0, (float) $cats['Beverages']['qty_prior']); // 10 + 20 + 10
        $this->assertSame(-3.0, (float) $cats['Beverages']['change']);
        $this->assertSame('-7.5%', $cats['Beverages']['pct']);
        $this->assertSame(2, $cats['Snacks']['products']);
        $this->assertSame(2.0, (float) $cats['Snacks']['change']);        // 8 + 0 − 6

        $byBrand = ToolCatalog::execute('product_trend_report_breakdown', $this->window() + ['dimension' => 'brand'], $actor);
        $brands = collect($byBrand['table']['rows'])->keyBy('name');
        $this->assertSame(2, $brands['Acme']['products']);                // Riser + Newbie
        $this->assertSame(28.0, (float) $brands['Acme']['qty_cur']);
        $this->assertSame(10.0, (float) $brands['Acme']['qty_prior']);
        $this->assertSame('180.0%', $brands['Acme']['pct']);
        $this->assertSame(1, $brands['Acme']['rising']);
        $this->assertSame(1, $brands['Acme']['new']);
        $this->assertSame(3, $brands['BestCo']['products']);
        $this->assertSame(280.0, (float) $brands['Acme']['revenue']);     // 28 × 10

        $bad = ToolCatalog::execute('product_trend_report_breakdown', $this->window() + ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_filters_narrow_the_report(): void
    {
        [$actor, $company] = $this->context();
        $f = $this->seedTrends();

        // Category filter narrows the KPI set to Beverages products only.
        $res = ToolCatalog::execute('product_trend_report', $this->window() + ['category' => 'Beverages'], $actor);
        $d = $res['data'];
        $this->assertSame(3, $d['products_tracked']);
        $this->assertSame(37.0, (float) $d['total_qty_current']);

        // Product filter → single product report.
        $res = ToolCatalog::execute('product_trend_report', $this->window() + ['product' => 'Riser'], $actor);
        $this->assertSame(1, $res['data']['products_tracked']);
        $this->assertSame('Riser', $res['data']['top_gainer']);

        // group_by on the velocity lines validates.
        $res = ToolCatalog::execute('product_trend_report', $this->window() + ['group_by' => 'fortnightly'], $actor);
        $this->assertStringContainsString('group_by', $res['summary']);
        $res = ToolCatalog::execute('product_trend_report', $this->window() + ['group_by' => 'monthly'], $actor);
        $this->assertArrayHasKey('table_velocity_trend', $res);
        $this->assertCount(1, $res['table_velocity_trend']['rows']); // whole window is one month
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedTrends();
        $w = $this->window();

        $staff = $this->scopedUser($company, ['sales.view']);
        $this->actingAs($staff);
        $this->assertArrayHasKey('error', ToolCatalog::execute('product_trend_report', $w, $staff));
        $this->assertArrayHasKey('error', ToolCatalog::execute('product_trend_items', $w, $staff));
        $this->assertArrayHasKey('error', ToolCatalog::execute('product_trend_report_breakdown', $w + ['dimension' => 'category'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.product_trend']);
        $this->actingAs($reporter);
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('product_trend_report', $w, $reporter));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('product_trend_items', $w, $reporter));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('product_trend_report_breakdown', $w + ['dimension' => 'category'], $reporter));
    }
}
