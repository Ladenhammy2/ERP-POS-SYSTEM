<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\StockMovement;
use App\Models\POSbot\StockTransfer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantStockReportToolsTest extends TestCase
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
     * Four products across two locations covering every status class:
     *   A 'Amox 500'   cost 5 retail 10 wholesale 8 reorder 10 — 15 @Downtown (Meds/Pfizer)    → IN_STOCK
     *   B 'Para 500'   cost 2 retail 4  wholesale 3 reorder 5 reorder_qty 8 — 3 @Downtown (Meds) → LOW_STOCK
     *   C 'Cough Syrup' cost 1 retail 2 wholesale 2 reorder 5 reorder_qty 20 — 0 @Downtown (Supplements) → OUT_OF_STOCK
     *   D 'Vit C'      cost 3 retail 6  wholesale 5 reorder 10 — 100 @Head Office (Supplements)  → OVERSTOCK
     * Totals: products 4, units 118, value 381 cost / 762 retail / 629 wholesale.
     * Movements: +20 PURCHASE_RECEIPT, −5 POS_SALE, −10 TRANSFER_OUT, −2 ADJUSTMENT_SUBTRACT
     * (the last backdated 40 days for the date-window check) → 4 rows, in 20 / out 17 / net 3.
     * One IN_TRANSIT transfer STR-2025-00001 Downtown → Head Office, 10 units, value 50.
     */
    private function seedStock(Company $company): array
    {
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Downtown', 'code' => 'DT', 'is_active' => true]);
        $meds = ProductCategory::create(['name' => 'Meds', 'is_active' => true]);
        $supp = ProductCategory::create(['name' => 'Supplements', 'is_active' => true]);
        $pfizer = ProductBrand::create(['name' => 'Pfizer', 'is_active' => true]);
        $generic = ProductBrand::create(['name' => 'Generic', 'is_active' => true]);

        $a = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'category_id' => $meds->id, 'brand_id' => $pfizer->id,
            'cost_price' => 5, 'selling_price' => 10, 'wholesale_price' => 8, 'reorder_level' => 10, 'reorder_quantity' => 50, 'track_stock' => true, 'is_active' => true]);
        $b = Product::create(['name' => 'Para 500', 'sku' => 'PRD-0002', 'type' => 'physical', 'category_id' => $meds->id, 'brand_id' => $generic->id,
            'cost_price' => 2, 'selling_price' => 4, 'wholesale_price' => 3, 'reorder_level' => 5, 'reorder_quantity' => 8, 'track_stock' => true, 'is_active' => true]);
        $c = Product::create(['name' => 'Cough Syrup', 'sku' => 'PRD-0003', 'type' => 'physical', 'category_id' => $supp->id,
            'cost_price' => 1, 'selling_price' => 2, 'wholesale_price' => 2, 'reorder_level' => 5, 'reorder_quantity' => 20, 'track_stock' => true, 'is_active' => true]);
        $d = Product::create(['name' => 'Vit C', 'sku' => 'PRD-0004', 'type' => 'physical', 'category_id' => $supp->id,
            'cost_price' => 3, 'selling_price' => 6, 'wholesale_price' => 5, 'reorder_level' => 10, 'reorder_quantity' => 40, 'track_stock' => true, 'is_active' => true]);

        $stock = fn (Product $p, ?int $branchId, float $qty, float $reserved = 0) => MasterProductStock::create([
            'branch_id' => $branchId, 'product_id' => $p->id,
            'quantity' => $qty, 'reserved_quantity' => $reserved, 'available_quantity' => $qty - $reserved,
        ]);
        $stock($a, $branch->id, 15, 5);   // available 10
        $stock($b, $branch->id, 3);
        $stock($c, $branch->id, 0);
        $stock($d, null, 100);            // Head Office (company-level)

        ProductBatch::create(['product_id' => $a->id, 'branch_id' => $branch->id, 'batch_number' => 'B-A1',
            'initial_quantity' => 15, 'current_quantity' => 15, 'unit_cost' => 5]);
        ProductBatch::create(['product_id' => $b->id, 'branch_id' => $branch->id, 'batch_number' => 'B-B1',
            'initial_quantity' => 3, 'current_quantity' => 3, 'unit_cost' => 2]);

        $mv = fn (Product $p, string $type, float $delta, float $newQty, ?string $ref = null) => StockMovement::create([
            'branch_id' => $branch->id, 'product_id' => $p->id, 'movement_type' => $type,
            'reference_no' => $ref, 'reference_type' => 'TEST', 'original_qty' => abs($delta),
            'quantity_delta' => $delta, 'new_qty' => $newQty, 'unit_cost' => $p->cost_price,
            'user_id' => $this->actor->id, 'user_name' => $this->actor->name,
        ]);
        $mv($a, 'PURCHASE_RECEIPT', 20, 20, 'GRN-1');
        $mv($a, 'POS_SALE', -5, 15, 'INV-1');
        $mv($a, 'TRANSFER_OUT', -10, 5, 'STR-1');
        $old = $mv($b, 'ADJUSTMENT_SUBTRACT', -2, 3, 'ADJ-1');
        DB::table('stock_movements')->where('id', $old->id)->update(['created_at' => now()->subDays(40)->toDateTimeString()]);

        StockTransfer::create([
            'transfer_number' => 'STR-2025-00001', 'source_branch_id' => $branch->id,
            'destination_branch_id' => null, 'dispatch_date' => now()->toDateString(),
            'status' => 'IN_TRANSIT', 'total_items' => 1, 'total_quantity' => 10,
            'total_value' => 50, 'carrier_name' => 'DHL', 'created_by' => $this->actor->id,
        ]);

        return [$branch, $meds, $supp, $pfizer, $a, $b, $c, $d];
    }

    // =====================================================================

    public function test_report_kpis_and_charts(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $res = ToolCatalog::execute('stock_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(4, $d['total_products']);
        $this->assertSame(118.0, (float) $d['total_stock_quantity']);
        $this->assertSame(5.0, (float) $d['total_reserved']);
        $this->assertSame(113.0, (float) $d['total_available']);
        $this->assertSame(381.0, (float) $d['stock_value_cost']);      // 75+6+0+300
        $this->assertSame(762.0, (float) $d['stock_value_retail']);    // 150+12+0+600
        $this->assertSame(629.0, (float) $d['stock_value_wholesale']); // 120+9+0+500
        $this->assertSame(381.0, (float) $d['potential_profit_retail']);
        $this->assertSame(1, $d['low_stock_count']);
        $this->assertSame(1, $d['out_of_stock_count']);
        $this->assertSame(1, $d['overstock_count']);
        $this->assertSame(4, $d['total_movements']);
        $this->assertSame(20.0, (float) $d['total_inflow']);
        $this->assertSame(17.0, (float) $d['total_outflow']);
        $this->assertSame(3.0, (float) $d['net_movement']);
        $this->assertSame(1, $d['total_transfers']);
        $this->assertSame(1, $d['transfers_in_transit']);
        $this->assertSame(10.0, (float) $d['total_transfer_qty']);

        // Status pie + value-by-category + top-10s + type pie + trend ride along.
        $pie = collect($res['table_stock_status_distribution']['rows'])->keyBy('slice');
        $this->assertSame(1, $pie['In Stock']['value']);
        $this->assertSame(1, $pie['Low Stock']['value']);
        $this->assertSame(1, $pie['Out of Stock']['value']);
        $this->assertSame(1, $pie['Overstock']['value']);

        $catRetail = collect($res['table_stock_value_by_category_retail']['rows'])->keyBy('slice');
        $this->assertSame(162.0, (float) $catRetail['Meds']['value']);        // 150+12
        $this->assertSame(600.0, (float) $catRetail['Supplements']['value']); // 0+600

        $this->assertSame('Vit C', $res['table_top_by_stock_value']['rows'][0]['slice']);
        $this->assertSame('Vit C', $res['table_top_by_quantity']['rows'][0]['slice']);

        $types = collect($res['table_movement_type_distribution']['rows'])->keyBy('slice');
        $this->assertSame(1, $types['Purchase Receipt']['value']);
        $this->assertSame(1, $types['Pos Sale']['value']);
        $this->assertSame(1, $types['Transfer Out']['value']);
        $this->assertSame(1, $types['Adjustment Subtract']['value']);

        // Monthly movement trend — this month carries in 20 / out 15.
        $trend = collect($res['table_movement_trend']['rows'])->keyBy('period');
        $thisMonth = now()->format('M Y');
        $this->assertSame(20.0, (float) $trend[$thisMonth]['inflow']);
        $this->assertSame(15.0, (float) $trend[$thisMonth]['outflow']);
    }

    public function test_levels_grid_math_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $res = ToolCatalog::execute('stock_report_levels', [], $actor);
        $rows = collect($res['table']['rows'])->keyBy('sku');
        $this->assertCount(4, $rows);
        $this->assertSame(15.0, (float) $rows['PRD-0001']['on_hand']);
        $this->assertSame(5.0, (float) $rows['PRD-0001']['reserved']);
        $this->assertSame(10.0, (float) $rows['PRD-0001']['available']);
        $this->assertSame('in stock', $rows['PRD-0001']['status']);
        $this->assertSame(75.0, (float) $rows['PRD-0001']['value_cost']);
        $this->assertSame(150.0, (float) $rows['PRD-0001']['value_retail']);
        $this->assertSame(1, $rows['PRD-0001']['batches']);
        $this->assertSame('low stock', $rows['PRD-0002']['status']);
        $this->assertSame('out of stock', $rows['PRD-0003']['status']);
        $this->assertSame('overstocked', $rows['PRD-0004']['status']);

        // Location filter narrows the whole query (name-sorted rows).
        $res = ToolCatalog::execute('stock_report_levels', ['location' => 'Downtown'], $actor);
        $this->assertSame(['PRD-0001', 'PRD-0003', 'PRD-0002'], collect($res['table']['rows'])->pluck('sku')->all());

        // Status filter.
        $res = ToolCatalog::execute('stock_report_levels', ['stock_status' => 'low_stock'], $actor);
        $this->assertSame(['PRD-0002'], collect($res['table']['rows'])->pluck('sku')->all());
        $res = ToolCatalog::execute('stock_report_levels', ['stock_status' => 'out_of_stock'], $actor);
        $this->assertSame(['PRD-0003'], collect($res['table']['rows'])->pluck('sku')->all());

        // Category + brand + product resolution, search.
        $res = ToolCatalog::execute('stock_report_levels', ['category' => 'Meds'], $actor);
        $this->assertSame(['PRD-0001', 'PRD-0002'], collect($res['table']['rows'])->pluck('sku')->all());
        $res = ToolCatalog::execute('stock_report_levels', ['brand' => 'Pfizer'], $actor);
        $this->assertSame(['PRD-0001'], collect($res['table']['rows'])->pluck('sku')->all());
        $res = ToolCatalog::execute('stock_report_levels', ['product' => 'PRD-0004'], $actor);
        $this->assertSame(['PRD-0004'], collect($res['table']['rows'])->pluck('sku')->all());
        $res = ToolCatalog::execute('stock_report_levels', ['search' => 'cough'], $actor);
        $this->assertSame(['PRD-0003'], collect($res['table']['rows'])->pluck('sku')->all());

        // Bad filters fail early.
        $res = ToolCatalog::execute('stock_report_levels', ['stock_status' => 'broken'], $actor);
        $this->assertStringContainsString('stock_status', $res['summary']);
        $res = ToolCatalog::execute('stock_report_levels', ['product' => 'nothing-here'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
        $res = ToolCatalog::execute('stock_report_levels', ['category' => 'nope'], $actor);
        $this->assertStringContainsString('No product category', $res['summary']);
    }

    public function test_breakdowns_by_branch_category_and_brand(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $byBranch = ToolCatalog::execute('stock_report_breakdown', ['dimension' => 'branch'], $actor);
        $rows = collect($byBranch['table']['rows'])->keyBy('name');
        // Vit C @HO is the biggest value at cost (300) → Head Office first.
        $this->assertSame('Head Office', $byBranch['table']['rows'][0]['name']);
        $this->assertSame(300.0, (float) $rows['Head Office']['value_cost']);
        $this->assertSame(81.0, (float) $rows['Downtown']['value_cost']);
        $this->assertSame(18.0, (float) $rows['Downtown']['qty']);
        $this->assertSame(1, $rows['Downtown']['low']);
        $this->assertSame(1, $rows['Downtown']['out']);

        $byCat = ToolCatalog::execute('stock_report_breakdown', ['dimension' => 'category'], $actor);
        $rows = collect($byCat['table']['rows'])->keyBy('name');
        $this->assertSame(81.0, (float) $rows['Meds']['value_cost']);
        $this->assertSame(162.0, (float) $rows['Meds']['value_retail']);
        $this->assertSame(81.0, (float) $rows['Meds']['profit_retail']);
        $this->assertSame(1, $rows['Meds']['low_out']);        // B low
        $this->assertSame(300.0, (float) $rows['Supplements']['value_cost']);
        $this->assertSame(1, $rows['Supplements']['low_out']); // C out

        $byBrand = ToolCatalog::execute('stock_report_breakdown', ['dimension' => 'brand'], $actor);
        $rows = collect($byBrand['table']['rows'])->keyBy('name');
        $this->assertSame(75.0, (float) $rows['Pfizer']['value_cost']);
        // C + D have no brand → 'No Brand' = 0 + 300.
        $this->assertSame(300.0, (float) $rows['No Brand']['value_cost']);

        $bad = ToolCatalog::execute('stock_report_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('dimension', $bad['summary']);
    }

    public function test_movements_ledger_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $res = ToolCatalog::execute('stock_report_movements', [], $actor);
        $this->assertStringContainsString('4 movement', $res['summary']);
        $rows = collect($res['table']['rows']);
        $this->assertCount(4, $rows);
        $byType = $rows->keyBy('type');
        $this->assertSame(20.0, (float) $byType['purchase receipt']['delta']);
        $this->assertSame(20.0, (float) $byType['purchase receipt']['new_qty']);
        $this->assertSame(-5.0, (float) $byType['sale']['delta']);
        $this->assertSame('GRN-1', $byType['purchase receipt']['ref']);
        $this->assertSame('Downtown', $byType['sale']['branch']);

        // Type + date-window filters.
        $res = ToolCatalog::execute('stock_report_movements', ['movement_type' => 'pos sale'], $actor);
        $this->assertSame(['sale'], collect($res['table']['rows'])->pluck('type')->all());
        $res = ToolCatalog::execute('stock_report_movements', [
            'date_from' => now()->subDays(60)->toDateString(),
            'date_to' => now()->subDays(30)->toDateString(),
        ], $actor);
        $this->assertSame(['stock removed by adjustment'], collect($res['table']['rows'])->pluck('type')->all());
        $res = ToolCatalog::execute('stock_report_movements', ['movement_type' => 'warp'], $actor);
        $this->assertStringContainsString('Movement type', $res['summary']);
    }

    public function test_transfers_tab(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $res = ToolCatalog::execute('stock_report_transfers', [], $actor);
        $this->assertStringContainsString('1 transfer', $res['summary']);
        $row = $res['table']['rows'][0];
        $this->assertSame('STR-2025-00001', $row['no']);
        $this->assertSame('in transit', $row['status']);
        $this->assertSame('Downtown', $row['from']);
        $this->assertSame('Head Office', $row['to']);
        $this->assertSame(10.0, (float) $row['qty']);
        $this->assertSame(50.0, (float) $row['value']);

        $res = ToolCatalog::execute('stock_report_transfers', ['transfer_status' => 'in transit'], $actor);
        $this->assertCount(1, $res['table']['rows']);
        $res = ToolCatalog::execute('stock_report_transfers', ['transfer_status' => 'completed'], $actor);
        $this->assertCount(0, $res['table']['rows']);
        // Location matches source OR destination.
        $res = ToolCatalog::execute('stock_report_transfers', ['location' => 'Downtown'], $actor);
        $this->assertCount(1, $res['table']['rows']);
        $res = ToolCatalog::execute('stock_report_transfers', ['transfer_status' => 'lost'], $actor);
        $this->assertStringContainsString('Transfer status', $res['summary']);
    }

    public function test_low_stock_grid_shortfall_and_suggestion(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $res = ToolCatalog::execute('stock_report_low_stock', [], $actor);
        $rows = collect($res['table']['rows'])->keyBy('sku');
        $this->assertCount(2, $rows);
        $this->assertSame('low stock', $rows['PRD-0002']['status']);
        $this->assertSame(2.0, (float) $rows['PRD-0002']['shortfall']);    // 5 − 3
        $this->assertSame(8.0, (float) $rows['PRD-0002']['suggested']);    // max(8, 2)
        $this->assertSame('out of stock', $rows['PRD-0003']['status']);
        $this->assertSame(20.0, (float) $rows['PRD-0003']['shortfall']);   // empty → reorder_quantity
        $this->assertSame(20.0, (float) $rows['PRD-0003']['suggested']);

        $res = ToolCatalog::execute('stock_report_low_stock', ['stock_status' => 'out_of_stock'], $actor);
        $this->assertSame(['PRD-0003'], collect($res['table']['rows'])->pluck('sku')->all());
    }

    public function test_valuation_grid_per_product_per_branch(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $res = ToolCatalog::execute('stock_report_valuation', [], $actor);
        $rows = collect($res['table']['rows']);
        $this->assertCount(4, $rows);
        $amox = $rows->firstWhere('sku', 'PRD-0001');
        $this->assertSame('Downtown', $amox['branch']);
        $this->assertSame(75.0, (float) $amox['value_cost']);
        $this->assertSame(150.0, (float) $amox['value_retail']);
        $this->assertSame(120.0, (float) $amox['value_wholesale']);
        $this->assertSame(75.0, (float) $amox['profit_retail']);
        $vit = $rows->firstWhere('sku', 'PRD-0004');
        $this->assertSame('Head Office', $vit['branch']);
        $this->assertSame(300.0, (float) $vit['value_cost']);

        $this->assertStringContainsString('381.00', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->seedStock($company);

        $staff = $this->scopedUser($company, ['products.view']);
        $this->actingAs($staff);
        foreach (['stock_report', 'stock_report_levels', 'stock_report_movements', 'stock_report_transfers', 'stock_report_low_stock', 'stock_report_valuation'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny products.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('stock_report_breakdown', ['dimension' => 'branch'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.stock']);
        $this->actingAs($reporter);
        foreach (['stock_report', 'stock_report_levels', 'stock_report_movements', 'stock_report_transfers', 'stock_report_low_stock', 'stock_report_valuation'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.stock");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('stock_report_breakdown', ['dimension' => 'branch'], $reporter));
    }
}
