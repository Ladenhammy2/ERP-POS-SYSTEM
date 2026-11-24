<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantStockAdjustmentToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function product(string $name, string $sku, array $extra = []): Product
    {
        return Product::create(array_merge([
            'name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true,
            'track_stock' => true,
        ], $extra));
    }

    /** Seed company-level stock (+ optional batch). */
    private function stockUp(Product $p, float $qty, bool $withBatch = false): void
    {
        if ($withBatch) {
            ProductBatch::create([
                'company_id' => $p->company_id,
                'branch_id' => null,
                'product_id' => $p->id,
                'batch_number' => 'B-' . $p->sku,
                'initial_quantity' => $qty,
                'current_quantity' => $qty,
                'unit_cost' => (float) ($p->cost_price ?? 10),
            ]);
        }
        MasterProductStock::getOrCreateForLocation($p->id, 0, $p->company_id)
            ->update(['quantity' => $qty, 'reserved_quantity' => 0, 'available_quantity' => $qty]);
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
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

    private function stockOf(Product $p): float
    {
        return (float) MasterProductStock::getOrCreateForLocation($p->id, 0, $p->company_id)->quantity;
    }

    // =====================================================================

    public function test_create_posted_adjustment_moves_stock_and_is_immutable(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100);

        $preview = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0001', 'direction' => 'subtract', 'quantity' => 25, 'reason' => 'damaged']],
            'status' => 'posted', 'notes' => 'Water damage in storage',
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(100.0, $this->stockOf($p)); // preview moved nothing

        $done = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0001', 'direction' => 'subtract', 'quantity' => 25, 'reason' => 'damaged']],
            'status' => 'posted', 'notes' => 'Water damage in storage',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('Posted', $done['summary'], json_encode($done));
        $this->assertSame(75.0, $this->stockOf($p));

        $header = StockAdjustmentHeader::firstOrFail();
        $this->assertSame('posted', $header->status);
        $this->assertMatchesRegularExpression('/^ADJ-\d{8}-\d{3}$/', $header->reference_no);
        $this->assertSame(-25.0, (float) $header->net_quantity);

        // Posted = immutable — every mutation path refuses.
        foreach (['update_stock_adjustment', 'cancel_stock_adjustment', 'delete_stock_adjustment', 'post_stock_adjustment'] as $tool) {
            $r = ToolCatalog::execute($tool, ['adjustment' => $header->reference_no] + ($tool === 'update_stock_adjustment' ? ['notes' => 'x'] : []), $actor);
            $this->assertStringContainsStringIgnoringCase('posted', $r['summary'], "$tool: " . json_encode($r));
            $this->assertArrayNotHasKey('confirm_token', $r['data'] ?? []);
        }
    }

    public function test_create_draft_then_post_applies_stock(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0002');
        $this->stockUp($p, 50);

        $done = $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0002', 'direction' => 'add', 'quantity' => 40, 'reason' => 'found']],
        ], $actor);
        $this->assertStringContainsString('Draft saved', $done['summary'], json_encode($done));
        $this->assertSame(50.0, $this->stockOf($p)); // a draft moves no stock

        $header = StockAdjustmentHeader::firstOrFail();
        // Admin holds manage → may post own draft.
        $res = $this->confirm('post_stock_adjustment', ['adjustment' => $header->reference_no], $actor);
        $this->assertStringContainsString('Posted', $res['summary'], json_encode($res));
        $this->assertSame(90.0, $this->stockOf($p));
        $this->assertSame('posted', $header->fresh()->status);
    }

    public function test_subtract_beyond_stock_is_refused_before_any_token(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Ibuprofen 400mg', 'PRD-0003');
        $this->stockUp($p, 10);

        $res = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0003', 'direction' => 'subtract', 'quantity' => 11, 'reason' => 'shrinkage']],
        ], $actor);
        $this->assertStringContainsString('only 10', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertSame(0, StockAdjustmentHeader::count());
    }

    public function test_expiry_tracked_add_requires_a_named_batch(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Insulin Pen', 'PRD-0004', ['expiry_tracking' => true]);
        $this->stockUp($p, 5, true);

        $res = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0004', 'direction' => 'add', 'quantity' => 5, 'reason' => 'correction']],
            'status' => 'posted',
        ], $actor);
        $this->assertStringContainsString('expiry-tracked', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // With the batch named it lands on that batch.
        $done = $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0004', 'direction' => 'add', 'quantity' => 5, 'reason' => 'correction', 'batch' => 'B-PRD-0004']],
            'status' => 'posted',
        ], $actor);
        $this->assertStringContainsString('Posted', $done['summary'], json_encode($done));
        $this->assertSame(10.0, (float) ProductBatch::where('product_id', $p->id)->firstOrFail()->current_quantity);
    }

    public function test_subtract_with_named_batch_drains_that_batch(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Cough Syrup', 'PRD-0005');
        $this->stockUp($p, 30, true);

        $done = $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0005', 'direction' => 'subtract', 'quantity' => 12, 'reason' => 'expired', 'batch' => 'B-PRD-0005']],
            'status' => 'posted',
        ], $actor);
        $this->assertStringContainsString('Posted', $done['summary'], json_encode($done));
        $this->assertSame(18.0, (float) ProductBatch::where('product_id', $p->id)->firstOrFail()->current_quantity);
        $this->assertSame(18.0, $this->stockOf($p));
    }

    public function test_update_draft_replaces_lines_and_fields(): void
    {
        [$actor] = $this->context();
        $p1 = $this->product('Product A', 'PRD-A');
        $p2 = $this->product('Product B', 'PRD-B');
        $this->stockUp($p1, 10);
        $this->stockUp($p2, 20);

        $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-A', 'direction' => 'subtract', 'quantity' => 3, 'reason' => 'damaged']],
        ], $actor);
        $header = StockAdjustmentHeader::firstOrFail();
        $this->assertSame(1, $header->total_items);

        $done = $this->confirm('update_stock_adjustment', [
            'adjustment' => $header->reference_no,
            'items' => [
                ['product' => 'PRD-A', 'direction' => 'subtract', 'quantity' => 3, 'reason' => 'damaged'],
                ['product' => 'PRD-B', 'direction' => 'add', 'quantity' => 8, 'reason' => 'found'],
            ],
            'notes' => 'Full recount',
        ], $actor);
        $this->assertStringContainsString('Updated', $done['summary'], json_encode($done));
        $header = $header->fresh();
        $this->assertSame(2, $header->total_items);
        $this->assertSame(5.0, (float) $header->net_quantity);
        $this->assertSame('Full recount', $header->notes);
    }

    public function test_cancel_and_delete_drafts(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Vitamins', 'PRD-0006');
        $this->stockUp($p, 10);

        $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0006', 'direction' => 'subtract', 'quantity' => 2, 'reason' => 'internal_use']],
        ], $actor);
        $h1 = StockAdjustmentHeader::firstOrFail();
        $res = $this->confirm('cancel_stock_adjustment', ['adjustment' => $h1->reference_no], $actor);
        $this->assertStringContainsString('Cancelled', $res['summary'], json_encode($res));
        $this->assertSame('cancelled', $h1->fresh()->status);

        $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0006', 'direction' => 'subtract', 'quantity' => 1, 'reason' => 'correction']],
        ], $actor);
        $h2 = StockAdjustmentHeader::latest('id')->firstOrFail();
        $res = $this->confirm('delete_stock_adjustment', ['adjustment' => $h2->reference_no], $actor);
        $this->assertStringContainsString('Deleted', $res['summary'], json_encode($res));
        $this->assertSoftDeleted('stock_adjustment_headers', ['id' => $h2->id]);

        // A cancelled/deleted header can never be posted.
        $r = ToolCatalog::execute('post_stock_adjustment', ['adjustment' => $h1->reference_no], $actor);
        $this->assertStringContainsString('cancelled', $r['summary']);
        $this->assertSame(10.0, $this->stockOf($p));
    }

    public function test_sod_creator_cannot_post_own_draft(): void
    {
        [$actor, $company] = $this->context();
        $p = $this->product('Bandages', 'PRD-0007');
        $this->stockUp($p, 20);

        // Creator holds create+post but NOT manage.
        $creator = $this->scopedUser($company, ['stock_adjustment.create', 'stock_adjustment.post']);
        $this->actingAs($creator);
        $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0007', 'direction' => 'subtract', 'quantity' => 4, 'reason' => 'damaged']],
        ], $creator);
        $header = StockAdjustmentHeader::firstOrFail();

        $res = ToolCatalog::execute('post_stock_adjustment', ['adjustment' => $header->reference_no], $creator);
        $this->assertStringContainsString("won't let the creator post", $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // A DIFFERENT posting user applies it.
        $poster = $this->scopedUser($company, ['stock_adjustment.post']);
        $this->actingAs($poster);
        $done = $this->confirm('post_stock_adjustment', ['adjustment' => $header->reference_no], $poster);
        $this->assertStringContainsString('Posted', $done['summary'], json_encode($done));
        $this->assertSame(16.0, $this->stockOf($p));
    }

    public function test_reads_detail_lookup_and_report(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Gloves', 'PRD-0008');
        $this->stockUp($p, 100, true);

        $stock = ToolCatalog::execute('stock_adjustment_product_stock', ['product' => 'PRD-0008'], $actor);
        $this->assertStringContainsString('100', $stock['summary'], json_encode($stock));
        $this->assertNotEmpty($stock['table']['rows']);

        $this->confirm('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0008', 'direction' => 'subtract', 'quantity' => 15, 'reason' => 'expired', 'batch' => 'B-PRD-0008']],
            'status' => 'posted',
        ], $actor);
        $header = StockAdjustmentHeader::firstOrFail();

        $list = ToolCatalog::execute('list_stock_adjustments', ['status' => 'posted'], $actor);
        $this->assertStringContainsString('1 stock adjustment', $list['summary'], json_encode($list));

        $get = ToolCatalog::execute('get_stock_adjustment', ['adjustment' => $header->reference_no], $actor);
        $this->assertStringContainsString($header->reference_no, $get['summary']);
        $row = collect($get['table']['rows'])->first();
        $this->assertSame(100.0, $row['before']);
        $this->assertSame(85.0, $row['after']);
        $this->assertSame('expired', $row['reason']);

        $report = ToolCatalog::execute('stock_adjustments_report', [], $actor);
        $this->assertStringContainsString('1 adjustment', $report['summary'], json_encode($report));
        $this->assertSame(15.0, (float) $report['data']['total_removed_qty']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $p = $this->product('Syringes', 'PRD-0009');
        $this->stockUp($p, 50);

        $viewer = $this->scopedUser($company, ['stock_adjustment.view']);
        $this->actingAs($viewer);

        // Reads pass, every write is denied at the def gate.
        $ok = ToolCatalog::execute('list_stock_adjustments', [], $viewer);
        $this->assertArrayNotHasKey('error', $ok);
        foreach (['create_stock_adjustment' => ['items' => [['product' => 'PRD-0009', 'direction' => 'add', 'quantity' => 1, 'reason' => 'found']]],
                  'update_stock_adjustment' => ['adjustment' => 'x'],
                  'post_stock_adjustment' => ['adjustment' => 'x'],
                  'cancel_stock_adjustment' => ['adjustment' => 'x'],
                  'delete_stock_adjustment' => ['adjustment' => 'x']] as $tool => $args) {
            $r = ToolCatalog::execute($tool, $args, $viewer);
            $this->assertArrayHasKey('error', $r, "$tool should deny a view-only user");
        }
    }

    public function test_create_posted_requires_post_permission(): void
    {
        [$actor, $company] = $this->context();
        $p = $this->product('Masks', 'PRD-0010');
        $this->stockUp($p, 50);

        $creator = $this->scopedUser($company, ['stock_adjustment.create']);
        $res = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0010', 'direction' => 'subtract', 'quantity' => 5, 'reason' => 'damaged']],
            'status' => 'posted',
        ], $creator);
        $this->assertStringContainsString('stock_adjustment.post', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // Same args as draft → previews fine.
        $ok = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0010', 'direction' => 'subtract', 'quantity' => 5, 'reason' => 'damaged']],
            'status' => 'draft',
        ], $creator);
        $this->assertArrayHasKey('confirm_token', $ok['data'] ?? [], json_encode($ok));
    }

    public function test_pending_replays_verbatim_arguments(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Tape', 'PRD-0011');
        $this->stockUp($p, 9);

        $preview = ToolCatalog::execute('create_stock_adjustment', [
            'items' => [['product' => 'PRD-0011', 'direction' => 'subtract', 'quantity' => 1, 'reason' => 'damaged']],
        ], $actor);
        $pending = ToolCatalog::pendingStockAdjustmentConfirmation($actor);
        $this->assertSame('create_stock_adjustment', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
        $this->assertSame($preview['data']['confirm_token'], $pending['arguments']['confirm_token']);
        $this->assertSame('subtract', $pending['arguments']['items'][0]['direction']);
    }
}
