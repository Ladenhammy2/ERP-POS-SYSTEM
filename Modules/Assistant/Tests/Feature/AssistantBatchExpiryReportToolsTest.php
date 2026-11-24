<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantBatchExpiryReportToolsTest extends TestCase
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
     * Four batches exercising every bucket boundary:
     *   B-OLD     — 10 units @5  expired 10d ago   (value 50)
     *   B-SOON    — 20 units @5  expires in 10d    (value 100)
     *   B-MID     — 30 units @4  expires in 60d    (value 120)
     *   B-SAFE    — 40 units @3  expires in 200d   (value 120)
     *   B-OPEN    — 50 units @2  no expiry         (value 100)
     *   B-EMPTY   — depleted, expired date
     */
    private function seedBatches(Product $product): void
    {
        $today = \App\Support\BatchExpiryPolicy::today();
        $mk = fn (array $x) => ProductBatch::create(array_merge([
            'product_id' => $product->id,
            'initial_quantity' => $x['current_quantity'] ?? 10,
            'unit_cost' => $x['unit_cost'] ?? 5,
        ], $x));

        $mk(['batch_number' => 'B-OLD', 'expiry_date' => $today->copy()->subDays(10)->toDateString(), 'current_quantity' => 10, 'unit_cost' => 5]);
        $mk(['batch_number' => 'B-SOON', 'expiry_date' => $today->copy()->addDays(10)->toDateString(), 'current_quantity' => 20, 'unit_cost' => 5]);
        $mk(['batch_number' => 'B-MID', 'expiry_date' => $today->copy()->addDays(60)->toDateString(), 'current_quantity' => 30, 'unit_cost' => 4]);
        $mk(['batch_number' => 'B-SAFE', 'expiry_date' => $today->copy()->addDays(200)->toDateString(), 'current_quantity' => 40, 'unit_cost' => 3]);
        $mk(['batch_number' => 'B-OPEN', 'expiry_date' => null, 'current_quantity' => 50, 'unit_cost' => 2]);
        $mk(['batch_number' => 'B-EMPTY', 'expiry_date' => $today->copy()->subDays(5)->toDateString(), 'current_quantity' => 0, 'unit_cost' => 5]);
    }

    // =====================================================================

    public function test_summary_kpis_and_bucket_pies(): void
    {
        [$actor, $company] = $this->context();
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 5, 'selling_price' => 10, 'is_active' => true]);
        $this->seedBatches($product);

        $res = ToolCatalog::execute('batch_expiry_report', [], $actor);
        $d = $res['data'];

        $this->assertSame(6, $d['total_batches']);
        $this->assertSame(150.0, (float) $d['total_current_quantity']);   // 10+20+30+40+50+0
        $this->assertSame(490.0, (float) $d['total_stock_value']);         // 50+100+120+120+100+0
        // Expired bucket: B-OLD + B-EMPTY both have expiry < today
        $this->assertSame(2, $d['expired_batches']);
        $this->assertSame(10.0, (float) $d['expired_quantity']);           // B-EMPTY has 0 qty
        $this->assertSame(50.0, (float) $d['expired_stock_value']);
        // Expiring soon (≤30d): B-SOON only
        $this->assertSame(1, $d['expiring_soon_batches']);
        $this->assertSame(20.0, (float) $d['expiring_soon_quantity']);
        $this->assertSame(100.0, (float) $d['expiring_soon_stock_value']);
        $this->assertSame(1, $d['no_expiry_batches']);

        // Both pies + the two top-5 bars ride along.
        $pie = collect($res['table_status_distribution']['rows'])->keyBy('slice');
        $this->assertSame(2, $pie['Expired']['value']);
        $this->assertSame(1, $pie['Expiring Soon (≤30d)']['value']);
        $this->assertSame('Amox 500', $res['table_top_expiring_soon']['rows'][0]['slice']);
    }

    public function test_forecast_buckets_next_12_months(): void
    {
        [$actor, $company] = $this->context();
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 5, 'selling_price' => 10, 'is_active' => true]);
        $this->seedBatches($product);

        $res = ToolCatalog::execute('batch_expiry_forecast', [], $actor);
        $this->assertCount(12, $res['table']['rows']);

        $today = \App\Support\BatchExpiryPolicy::today();
        $soonMonth = $today->copy()->addDays(10)->format('M Y');
        $midMonth = $today->copy()->addDays(60)->format('M Y');
        $rows = collect($res['table']['rows'])->keyBy('month');
        $this->assertSame(20.0, (float) $rows[$soonMonth]['qty']);
        $this->assertSame(100.0, (float) $rows[$soonMonth]['value']);
        $this->assertSame(30.0, (float) $rows[$midMonth]['qty']);
    }

    public function test_breakdowns_by_product_and_branch(): void
    {
        [$actor, $company] = $this->context();
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 5, 'selling_price' => 10, 'is_active' => true]);
        $this->seedBatches($product);

        $byProduct = ToolCatalog::execute('batch_expiry_breakdown', ['dimension' => 'product'], $actor);
        $row = $byProduct['table']['rows'][0];
        $this->assertSame('Amox 500', $row['name']);
        $this->assertSame(6, $row['batches']);
        $this->assertSame(10.0, (float) $row['expired']);
        $this->assertSame(20.0, (float) $row['soon']);
        // Nearest expiry = the expired batch's date (MIN of dated, in-stock batches)
        $this->assertSame(\App\Support\BatchExpiryPolicy::today()->subDays(10)->toDateString(), $row['nearest']);

        $byBranch = ToolCatalog::execute('batch_expiry_breakdown', ['dimension' => 'branch'], $actor);
        $this->assertNotEmpty($byBranch['table']['rows']);

        $bad = ToolCatalog::execute('batch_expiry_breakdown', ['dimension' => 'color'], $actor);
        $this->assertStringContainsString('product or branch', $bad['summary']);
    }

    public function test_details_grid_days_left_labels_and_filters(): void
    {
        [$actor, $company] = $this->context();
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 5, 'selling_price' => 10, 'is_active' => true]);
        $this->seedBatches($product);

        // Default sort = expiry_date ASC → NULL expiry sorts first, then
        // the oldest (expired) date — matching the page's grid order.
        $res = ToolCatalog::execute('batch_expiry_details', [], $actor);
        $rows = collect($res['table']['rows'])->keyBy('batch');
        $this->assertSame('B-OPEN', $res['table']['rows'][0]['batch']);
        $this->assertSame('B-OLD', $res['table']['rows'][1]['batch']);
        $this->assertSame(-10, (int) $rows['B-OLD']['days']);
        $this->assertSame('Expired', $rows['B-OLD']['bucket']);
        $this->assertSame(10, (int) $rows['B-SOON']['days']);
        $this->assertSame('Expiring Soon', $rows['B-SOON']['bucket']);
        $this->assertSame('Expiring Mid', $rows['B-MID']['bucket']);
        $this->assertSame('Safe', $rows['B-SAFE']['bucket']);
        $this->assertSame('No Expiry', $rows['B-OPEN']['bucket']);
        $this->assertSame(50.0, (float) $rows['B-OLD']['value']);

        // Bucket filter: only the ≤30d batch survives.
        $res = ToolCatalog::execute('batch_expiry_details', ['expiry_status' => 'expiring_soon'], $actor);
        $this->assertSame(['B-SOON'], collect($res['table']['rows'])->pluck('batch')->all());

        // Derived status: depleted shows only the empty batch.
        $res = ToolCatalog::execute('batch_expiry_details', ['status' => 'depleted'], $actor);
        $this->assertSame(['B-EMPTY'], collect($res['table']['rows'])->pluck('batch')->all());

        // Search matches product name.
        $res = ToolCatalog::execute('batch_expiry_details', ['search' => 'amox'], $actor);
        $this->assertCount(6, $res['table']['rows']);

        // Bad filters fail early.
        $res = ToolCatalog::execute('batch_expiry_details', ['expiry_status' => 'whenever'], $actor);
        $this->assertStringContainsString('expiry_status', $res['summary']);
        $res = ToolCatalog::execute('batch_expiry_details', ['status' => 'frozen'], $actor);
        $this->assertStringContainsString('derived', $res['summary']);
        $res = ToolCatalog::execute('batch_expiry_details', ['product' => 'nothing-here'], $actor);
        $this->assertStringContainsString('No product matching', $res['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $product = Product::create(['name' => 'Amox 500', 'sku' => 'PRD-0001', 'type' => 'physical', 'cost_price' => 5, 'selling_price' => 10, 'is_active' => true]);
        $this->seedBatches($product);

        $staff = $this->scopedUser($company, ['products.view']);
        $this->actingAs($staff);
        foreach (['batch_expiry_report', 'batch_expiry_forecast', 'batch_expiry_details'] as $tool) {
            $this->assertArrayHasKey('error', ToolCatalog::execute($tool, [], $staff), "$tool should deny products.view");
        }
        $this->assertArrayHasKey('error', ToolCatalog::execute('batch_expiry_breakdown', ['dimension' => 'product'], $staff));

        $reporter = $this->scopedUser($company, ['pos_reports.batch_expiry']);
        $this->actingAs($reporter);
        foreach (['batch_expiry_report', 'batch_expiry_forecast', 'batch_expiry_details'] as $tool) {
            $this->assertArrayNotHasKey('error', ToolCatalog::execute($tool, [], $reporter), "$tool denied pos_reports.batch_expiry");
        }
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('batch_expiry_breakdown', ['dimension' => 'product'], $reporter));
    }
}
