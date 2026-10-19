<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\StockTransfer;
use App\Models\POSbot\StockTransferItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Transfer receive integrity — received lines must belong to THIS transfer,
 * receipt is cumulative across calls (PARTIALLY_RECEIVED stays receivable),
 * and cancelling a partially received transfer returns only the unreceived
 * remainder to the source.
 */
class StockTransferReceiveTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        $source = Branch::create(['company_id' => $company->id, 'name' => 'Source', 'is_active' => true]);
        $dest = Branch::create(['company_id' => $company->id, 'name' => 'Dest', 'is_active' => true]);

        return [$user, $company, $source, $dest];
    }

    private function makeProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'product',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function seedSourceStock(Product $product, Branch $source, Company $company, float $qty): void
    {
        MasterProductStock::getOrCreateForLocation($product->id, $source->id, $company->id)
            ->addQuantity($qty);
    }

    private function dispatchTransfer(User $user, Branch $source, Branch $dest, Product $product, float $qty): StockTransfer
    {
        $this->actingAs($user)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [[
                'product_id' => $product->id,
                'quantity' => $qty,
                'unit_cost' => 5,
            ]],
        ])->assertStatus(201);

        // Restricted creators leave branch_id NULL — the branch global scope
        // would hide the row from the test's scoped query.
        return StockTransfer::withoutGlobalScope('branch')->latest('id')->firstOrFail();
    }

    private function sourceStock(Product $product, Branch $source, Company $company): float
    {
        return (float) MasterProductStock::withoutGlobalScope('branch')
            ->where('company_id', $company->id)
            ->where('product_id', $product->id)
            ->where('branch_id', $source->id)
            ->value('quantity');
    }

    private function destStock(Product $product, Branch $dest, Company $company): float
    {
        return (float) (MasterProductStock::withoutGlobalScope('branch')
            ->where('company_id', $company->id)
            ->where('product_id', $product->id)
            ->where('branch_id', $dest->id)
            ->value('quantity') ?? 0);
    }

    public function test_foreign_transfer_item_is_rejected(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $productA = $this->makeProduct($company);
        $productB = $this->makeProduct($company);
        $this->seedSourceStock($productA, $source, $company, 100);
        $this->seedSourceStock($productB, $source, $company, 100);

        $transferA = $this->dispatchTransfer($admin, $source, $dest, $productA, 10);
        $transferB = $this->dispatchTransfer($admin, $source, $dest, $productB, 10);
        $foreignItem = $transferB->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transferA->id}/receive", [
            'items' => [['id' => $foreignItem->id, 'quantity_received' => 10]],
        ])->assertStatus(422);

        $this->assertSame('IN_TRANSIT', $transferA->fresh()->status);
        $this->assertEqualsWithDelta(0.0, $this->destStock($productA, $dest, $company), 0.0001);
    }

    public function test_receive_zero_progress_does_not_complete(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 0]],
        ])->assertStatus(200);

        $this->assertSame('PARTIALLY_RECEIVED', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(0.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_partial_receipt_can_be_completed_in_follow_up(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 4]],
        ])->assertStatus(200);
        $this->assertSame('PARTIALLY_RECEIVED', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(4.0, $this->destStock($product, $dest, $company), 0.0001);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 6]],
        ])->assertStatus(200);

        $this->assertSame('COMPLETED', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(10.0, (float) $item->fresh()->quantity_received, 0.0001);
        $this->assertEqualsWithDelta(10.0, $this->destStock($product, $dest, $company), 0.0001);
        $this->assertEqualsWithDelta(90.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_receive_beyond_remaining_is_rejected(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 4]],
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 7]],
        ])->assertStatus(422);

        $this->assertSame('PARTIALLY_RECEIVED', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(4.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_cancel_partially_received_returns_only_remainder(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();
        $this->assertEqualsWithDelta(90.0, $this->sourceStock($product, $source, $company), 0.0001);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 4]],
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/cancel")
            ->assertStatus(200);

        $this->assertSame('CANCELLED', $transfer->fresh()->status);
        // 4 arrived at dest, 6 returned to source — nothing stranded.
        $this->assertEqualsWithDelta(4.0, $this->destStock($product, $dest, $company), 0.0001);
        $this->assertEqualsWithDelta(96.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_completed_transfer_cannot_receive_again(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(200);
        $this->assertSame('COMPLETED', $transfer->fresh()->status);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 1]],
        ])->assertStatus(422);

        $this->assertEqualsWithDelta(10.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    private function makeBatch(Product $product, Branch $branch, Company $company, array $overrides = []): \App\Models\POSbot\ProductBatch
    {
        return \App\Models\POSbot\ProductBatch::create(array_merge([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'B-' . uniqid(),
            'mfg_date' => '2026-01-01',
            'expiry_date' => '2027-06-01',
            'initial_quantity' => 50,
            'current_quantity' => 50,
            'unit_cost' => 5,
            'status' => 'ACTIVE',
        ], $overrides));
    }

    public function test_expired_source_batch_is_rejected(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $batch = $this->makeBatch($product, $source, $company, ['expiry_date' => '2020-01-01']);
        $this->seedSourceStock($product, $source, $company, 100);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => 5,
                'unit_cost' => 5,
            ]],
        ])->assertStatus(422);

        $this->assertSame(0, StockTransfer::count());
    }

    public function test_batch_from_another_product_is_rejected(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $other = $this->makeProduct($company);
        $batch = $this->makeBatch($other, $source, $company);
        $this->seedSourceStock($product, $source, $company, 100);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => 5,
                'unit_cost' => 5,
            ]],
        ])->assertStatus(422);

        $this->assertSame(0, StockTransfer::count());
    }

    public function test_forged_batch_provenance_is_overwritten_by_source_batch(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $batch = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'REAL-LOT-1',
            'mfg_date' => '2026-02-02',
            'expiry_date' => '2027-03-03',
        ]);
        $this->seedSourceStock($product, $source, $company, 100);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => 5,
                'unit_cost' => 5,
                'batch_number' => 'FORGED-LOT',
                'mfg_date' => '2026-01-01',
                'expiry_date' => '2035-01-01',
            ]],
        ])->assertStatus(201);

        $item = StockTransfer::latest('id')->firstOrFail()->items()->firstOrFail();
        $this->assertSame('REAL-LOT-1', $item->batch_number);
        $this->assertSame('2026-02-02', $item->mfg_date?->toDateString());
        $this->assertSame('2027-03-03', $item->expiry_date?->toDateString());
    }

    public function test_dispatch_rejects_batch_that_expired_since_draft(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $batch = $this->makeBatch($product, $source, $company);
        $this->seedSourceStock($product, $source, $company, 100);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => 5,
                'unit_cost' => 5,
            ]],
        ])->assertStatus(201);
        $transfer = StockTransfer::latest('id')->firstOrFail();

        $batch->update(['expiry_date' => '2020-01-01']);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/dispatch")
            ->assertStatus(422);
        $this->assertSame('DRAFT', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(50.0, (float) $batch->fresh()->current_quantity, 0.0001);
    }

    public function test_dispatch_fails_when_source_stock_drained_since_draft(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 5]],
        ])->assertStatus(201);
        $transfer = StockTransfer::latest('id')->firstOrFail();

        // Stock is sold between drafting and dispatching — only 3 left.
        MasterProductStock::getOrCreateForLocation($product->id, $source->id, $company->id)
            ->subtractQuantityIfAvailable(97);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/dispatch")
            ->assertStatus(422);

        $this->assertSame('DRAFT', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(3.0, $this->sourceStock($product, $source, $company), 0.0001);
        $this->assertEqualsWithDelta(0.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_dispatch_fails_when_batch_insufficient_and_goes_not_negative(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $batch = $this->makeBatch($product, $source, $company);
        $this->seedSourceStock($product, $source, $company, 100);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => 10,
                'unit_cost' => 5,
            ]],
        ])->assertStatus(201);
        $transfer = StockTransfer::latest('id')->firstOrFail();

        // Batch drained to 2 units after the draft was created.
        $batch->subtractQuantityIfAvailable(48);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/dispatch")
            ->assertStatus(422);

        // Guarded deduction: batch stays at 2 — never negative, master untouched.
        $this->assertSame('DRAFT', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(2.0, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(100.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_in_transit_create_fails_when_stock_no_longer_sufficient(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 5);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 5]],
        ])->assertStatus(422);

        $this->assertSame(0, StockTransfer::count());
        $this->assertEqualsWithDelta(5.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    private function makeUser(Company $company, string $roleCode, array $permissionCodes): User
    {
        $role = \App\Models\Role::create(['name' => ucfirst($roleCode), 'code' => $roleCode, 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                \App\Models\Permission::create(['name' => $code, 'code' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $roleCode]);
        $user->companies()->attach($company);

        return $user;
    }

    public function test_destination_branch_staff_can_receive(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);
        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $receiver = $this->makeUser($company, 'dest_clerk', ['stock_transfer.view', 'stock_transfer.receive']);
        $receiver->branches()->attach($dest);

        // The receiving side can both see the transfer and confirm receipt.
        $this->actingAs($receiver)->getJson("/api/stock-transfers/{$transfer->id}")
            ->assertStatus(200);

        $this->actingAs($receiver)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(200);

        $this->assertSame('COMPLETED', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(10.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_source_side_user_cannot_receive_into_foreign_destination(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);
        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $sender = $this->makeUser($company, 'src_clerk', ['stock_transfer.view', 'stock_transfer.receive']);
        $sender->branches()->attach($source);   // can see the transfer, but not the destination

        $this->actingAs($sender)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(403);

        $this->assertSame('IN_TRANSIT', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(0.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_creator_cannot_receive_own_transfer_without_manage(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $both = $this->makeUser($company, 'both_clerk', [
            'stock_transfer.view', 'stock_transfer.create', 'stock_transfer.receive',
        ]);
        $both->branches()->attach([$source->id, $dest->id]);

        $transfer = $this->dispatchTransfer($both, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($both)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(422);

        $this->assertSame('IN_TRANSIT',
            StockTransfer::withoutGlobalScope('branch')->findOrFail($transfer->id)->status);
        $this->assertEqualsWithDelta(0.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_manage_user_may_receive_own_transfer(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $manager = $this->makeUser($company, 'stk_mgr', ['stock_transfer.manage']);
        $manager->branches()->attach([$source->id, $dest->id]);

        $transfer = $this->dispatchTransfer($manager, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($manager)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(200);

        $this->assertSame('COMPLETED',
            StockTransfer::withoutGlobalScope('branch')->findOrFail($transfer->id)->status);
    }

    public function test_untrusted_unit_cost_is_normalized_to_cost_basis(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);   // cost_price 5, no WAC history
        $this->seedSourceStock($product, $source, $company, 100);

        $clerk = $this->makeUser($company, 'cost_clerk', ['stock_transfer.create', 'stock_transfer.view']);

        // A penny-cost transfer would drag the destination's WAC to ~0.
        $this->actingAs($clerk)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 0.01]],
        ])->assertStatus(201);

        $item = StockTransfer::latest('id')->firstOrFail()->items()->firstOrFail();
        $this->assertEqualsWithDelta(5.0, (float) $item->unit_cost, 0.0001);
    }

    public function test_batch_unit_cost_wins_over_client_cost(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $batch = $this->makeBatch($product, $source, $company, ['unit_cost' => 7.5]);
        $this->seedSourceStock($product, $source, $company, 100);

        $clerk = $this->makeUser($company, 'cost_clerk2', ['stock_transfer.create', 'stock_transfer.view']);

        $this->actingAs($clerk)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => 5,
                'unit_cost' => 0.01,
            ]],
        ])->assertStatus(201);

        $item = StockTransfer::latest('id')->firstOrFail()->items()->firstOrFail();
        $this->assertEqualsWithDelta(7.5, (float) $item->unit_cost, 0.0001);
    }

    public function test_manage_user_may_override_transfer_cost(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $manager = $this->makeUser($company, 'cost_mgr', ['stock_transfer.manage']);

        $this->actingAs($manager)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 12.5]],
        ])->assertStatus(201);

        $item = StockTransfer::latest('id')->firstOrFail()->items()->firstOrFail();
        $this->assertEqualsWithDelta(12.5, (float) $item->unit_cost, 0.0001);
    }

    public function test_receive_audit_log_carries_per_line_quantities(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 4]],
        ])->assertStatus(200);

        $log = AuditLog::where('module', 'stock_transfer')->where('action', 'received')->latest('id')->firstOrFail();
        $items = collect($log->new_values['items']);
        $line = $items->firstWhere('id', $item->id);

        $this->assertSame($transfer->id, $log->subject_id);
        $this->assertEqualsWithDelta(4.0, (float) $line['received_now'], 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) $line['quantity_received'], 0.0001);
        $this->assertEqualsWithDelta(10.0, (float) $line['quantity_transferred'], 0.0001);
    }

    public function test_cancel_audit_log_records_returned_quantities(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $transfer = $this->dispatchTransfer($admin, $source, $dest, $product, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 4]],
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/cancel")
            ->assertStatus(200);

        $log = AuditLog::where('module', 'stock_transfer')->where('action', 'cancelled')->latest('id')->firstOrFail();
        $line = collect($log->new_values['items'])->firstWhere('id', $item->id);

        // 4 received at destination, 6 returned to source — both recorded.
        $this->assertEqualsWithDelta(6.0, (float) $line['returned_to_source'], 0.0001);
        $this->assertEqualsWithDelta(4.0, (float) $line['quantity_received'], 0.0001);
    }

    public function test_update_rejects_destination_branch_of_another_company(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedSourceStock($product, $source, $company, 100);

        $otherCompany = Company::create(['name' => 'Other Co', 'is_active' => true]);
        $foreignBranch = Branch::create(['company_id' => $otherCompany->id, 'name' => 'Foreign', 'is_active' => true]);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 5]],
        ])->assertStatus(201);
        $transfer = StockTransfer::latest('id')->firstOrFail();

        $this->actingAs($admin)->putJson("/api/stock-transfers/{$transfer->id}", [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $foreignBranch->id,
            'dispatch_date' => '2026-10-30',
            'items' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 5]],
        ])->assertStatus(422);

        $this->assertSame($dest->id, $transfer->fresh()->destination_branch_id);
    }

    private function makeTrackedProduct(Company $company, bool $lot = true, bool $expiry = false): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Tracked ' . uniqid(),
            'sku' => 'TRK-' . uniqid(),
            'type' => 'product',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'lot_batch_tracking' => $lot,
            'expiry_tracking' => $expiry,
            'is_active' => true,
        ]);
    }

    private function dispatchBatchedTransfer(User $user, Branch $source, Branch $dest, Product $product, $batch, float $qty): StockTransfer
    {
        $this->actingAs($user)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [[
                'product_id' => $product->id,
                'source_batch_id' => $batch->id,
                'quantity' => $qty,
                'unit_cost' => 5,
            ]],
        ])->assertStatus(201);

        return StockTransfer::withoutGlobalScope('branch')->latest('id')->firstOrFail();
    }

    public function test_auto_fefo_splits_line_across_source_batches(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batchA = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'A-EARLY', 'expiry_date' => '2027-01-01',
            'initial_quantity' => 150, 'current_quantity' => 150,
        ]);
        $batchB = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B-LATE', 'expiry_date' => '2027-06-01',
            'initial_quantity' => 50, 'current_quantity' => 50,
        ]);
        $this->seedSourceStock($product, $source, $company, 200);

        // Batchless Auto line of 160 → FEFO drains A fully then B.
        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => 160, 'unit_cost' => 5]],
        ])->assertStatus(201);

        $transfer = StockTransfer::withoutGlobalScope('branch')->latest('id')->firstOrFail();
        $item = $transfer->items()->firstOrFail();

        $splits = $item->batchSplits()->orderBy('id')->get();
        $this->assertCount(2, $splits);
        $this->assertSame($batchA->id, $splits[0]->source_batch_id);
        $this->assertEqualsWithDelta(150.0, (float) $splits[0]->quantity, 0.0001);
        $this->assertSame($batchB->id, $splits[1]->source_batch_id);
        $this->assertEqualsWithDelta(10.0, (float) $splits[1]->quantity, 0.0001);
        // Display/back-compat fields carry the first portion.
        $this->assertSame('A-EARLY', $item->batch_number);
        $this->assertSame($batchA->id, $item->source_batch_id);

        // Portions deducted per lot + master down by the full line.
        $this->assertEqualsWithDelta(0.0, (float) $batchA->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(40.0, (float) $batchB->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(40.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_auto_line_with_only_expired_stock_is_rejected(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $this->makeBatch($product, $source, $company, ['expiry_date' => '2020-01-01']);
        $this->seedSourceStock($product, $source, $company, 50);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 5]],
        ])->assertStatus(422)
            ->assertJsonPath('message', "Only expired stock remains for {$product->name} at this location. Write it off via a stock adjustment before selling.");

        $this->assertSame(0, StockTransfer::count());
        $this->assertEqualsWithDelta(50.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_auto_line_uncoverable_beyond_expired_stock_is_rejected(): void
    {
        // The 150-sellable + 10-expired hole: full demand is measured
        // against non-expired stock before FEFO commits any portion.
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batch = $this->makeBatch($product, $source, $company, [
            'initial_quantity' => 150, 'current_quantity' => 150,
        ]);
        $this->makeBatch($product, $source, $company, [
            'expiry_date' => '2020-01-01', 'initial_quantity' => 10, 'current_quantity' => 10,
        ]);
        $this->seedSourceStock($product, $source, $company, 160);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => 160, 'unit_cost' => 5]],
        ])->assertStatus(422)
            ->assertJsonPath('message', "Only expired stock remains for {$product->name} at this location. Write it off via a stock adjustment before selling.");

        $this->assertSame(0, StockTransfer::count());
        $this->assertEqualsWithDelta(150.0, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(160.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_batchless_tracked_product_with_unbatched_remainder_is_allowed(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        // No batch rows at all — the master-stock remainder genuinely
        // isn't in any lot, so batchless is the honest representation.
        $this->seedSourceStock($product, $source, $company, 30);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 5]],
        ])->assertStatus(201);

        $this->assertEqualsWithDelta(20.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    public function test_auto_fefo_applies_to_expiry_only_products(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company, lot: false, expiry: true);
        $batch = $this->makeBatch($product, $source, $company);
        $this->seedSourceStock($product, $source, $company, 50);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 5]],
        ])->assertStatus(201);

        $transfer = StockTransfer::withoutGlobalScope('branch')->latest('id')->firstOrFail();
        $item = $transfer->items()->firstOrFail();
        $this->assertCount(1, $item->batchSplits);
        $this->assertEqualsWithDelta(40.0, (float) $batch->fresh()->current_quantity, 0.0001);
    }

    public function test_receive_same_number_different_dates_derives_new_lot(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batch = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B1',
            'expiry_date' => '2027-06-01',
        ]);
        $this->seedSourceStock($product, $source, $company, 50);

        // Destination already holds a DIFFERENT physical lot reusing "B1".
        $existing = $this->makeBatch($product, $dest, $company, [
            'batch_number' => 'B1',
            'mfg_date' => '2025-05-05',
            'expiry_date' => '2026-05-05',
            'initial_quantity' => 20,
            'current_quantity' => 20,
        ]);

        $transfer = $this->dispatchBatchedTransfer($admin, $source, $dest, $product, $batch, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(200);

        // Original "B1" at destination untouched — the arriving lot landed
        // on a derived identity carrying its own dates.
        $this->assertEqualsWithDelta(20.0, (float) $existing->fresh()->current_quantity, 0.0001);
        $derived = \App\Models\POSbot\ProductBatch::where('product_id', $product->id)
            ->where('branch_id', $dest->id)
            ->where('batch_number', 'B1-' . $transfer->transfer_number)
            ->firstOrFail();
        $this->assertSame('2027-06-01', $derived->expiry_date?->toDateString());
        $this->assertEqualsWithDelta(10.0, (float) $derived->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(10.0, (float) $derived->initial_quantity, 0.0001);
    }

    public function test_receive_tops_up_matching_lot_and_accumulates_initial(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batch = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B2',
            'mfg_date' => '2026-01-01',
            'expiry_date' => '2027-06-01',
            'unit_cost' => 6,
        ]);
        $this->seedSourceStock($product, $source, $company, 50);

        $existing = $this->makeBatch($product, $dest, $company, [
            'batch_number' => 'B2',
            'mfg_date' => '2026-01-01',
            'expiry_date' => '2027-06-01',
            'initial_quantity' => 20,
            'current_quantity' => 20,
            'unit_cost' => 4,
        ]);

        $transfer = $this->dispatchBatchedTransfer($admin, $source, $dest, $product, $batch, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(200);

        $existing = $existing->fresh();
        $this->assertEqualsWithDelta(30.0, (float) $existing->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(30.0, (float) $existing->initial_quantity, 0.0001);
        // Batch-level WAC blend: (20×4 + 10×5) / 30 — the transfer item's
        // unit_cost is normalized to the source batch cost basis (5).
        $this->assertEqualsWithDelta((20 * 4 + 10 * 5) / 30, (float) $existing->unit_cost, 0.0001);
        $this->assertSame(1, \App\Models\POSbot\ProductBatch::where('product_id', $product->id)
            ->where('branch_id', $dest->id)->count());
    }

    public function test_receive_creates_destination_batch_with_initial_quantity(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batch = $this->makeBatch($product, $source, $company);
        $this->seedSourceStock($product, $source, $company, 50);

        $transfer = $this->dispatchBatchedTransfer($admin, $source, $dest, $product, $batch, 10);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 10]],
        ])->assertStatus(200);

        $destBatch = \App\Models\POSbot\ProductBatch::where('product_id', $product->id)
            ->where('branch_id', $dest->id)
            ->where('batch_number', $batch->batch_number)
            ->firstOrFail();
        $this->assertEqualsWithDelta(10.0, (float) $destBatch->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(10.0, (float) $destBatch->initial_quantity, 0.0001);
    }

    public function test_dispatch_of_legacy_batchless_draft_is_rejected(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batch = $this->makeBatch($product, $source, $company);
        $this->seedSourceStock($product, $source, $company, 50);

        // Simulate a pre-fix batchless draft by writing the item directly.
        $transfer = StockTransfer::create([
            'company_id' => $company->id,
            'transfer_number' => 'STR-LEGACY-1',
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'created_by' => $admin->id,
            'total_items' => 1,
            'total_quantity' => 10,
        ]);
        \App\Models\POSbot\StockTransferItem::create([
            'stock_transfer_id' => $transfer->id,
            'product_id' => $product->id,
            'quantity_transferred' => 10,
            'unit_cost' => 5,
            'total_value' => 50,
        ]);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/dispatch")
            ->assertStatus(422);

        $this->assertSame('DRAFT', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(50.0, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(50.0, $this->sourceStock($product, $source, $company), 0.0001);
    }

    private function dispatchAutoTransfer(User $user, Branch $source, Branch $dest, Product $product, float $qty): StockTransfer
    {
        $this->actingAs($user)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'IN_TRANSIT',
            'items' => [['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => 5]],
        ])->assertStatus(201);

        return StockTransfer::withoutGlobalScope('branch')->latest('id')->firstOrFail();
    }

    public function test_receive_split_line_lands_each_portion_under_its_own_lot(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batchA = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'A-EARLY', 'expiry_date' => '2027-01-01',
            'initial_quantity' => 150, 'current_quantity' => 150, 'unit_cost' => 4,
        ]);
        $batchB = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B-LATE', 'expiry_date' => '2027-06-01',
            'initial_quantity' => 50, 'current_quantity' => 50, 'unit_cost' => 8,
        ]);
        $this->seedSourceStock($product, $source, $company, 200);

        $transfer = $this->dispatchAutoTransfer($admin, $source, $dest, $product, 160);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 160]],
        ])->assertStatus(200);

        // Each portion created its own destination lot with real dates+cost.
        $destA = \App\Models\POSbot\ProductBatch::where('product_id', $product->id)
            ->where('branch_id', $dest->id)->where('batch_number', 'A-EARLY')->firstOrFail();
        $destB = \App\Models\POSbot\ProductBatch::where('product_id', $product->id)
            ->where('branch_id', $dest->id)->where('batch_number', 'B-LATE')->firstOrFail();
        $this->assertEqualsWithDelta(150.0, (float) $destA->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(150.0, (float) $destA->initial_quantity, 0.0001);
        $this->assertSame('2027-01-01', $destA->expiry_date?->toDateString());
        $this->assertEqualsWithDelta(4.0, (float) $destA->unit_cost, 0.0001);
        $this->assertEqualsWithDelta(10.0, (float) $destB->current_quantity, 0.0001);
        $this->assertSame('2027-06-01', $destB->expiry_date?->toDateString());

        $this->assertEqualsWithDelta(160.0, $this->destStock($product, $dest, $company), 0.0001);
        $this->assertSame('COMPLETED', $transfer->fresh()->status);
    }

    public function test_partial_receive_allocates_to_portions_in_order(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batchA = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'A-EARLY', 'expiry_date' => '2027-01-01',
            'initial_quantity' => 150, 'current_quantity' => 150,
        ]);
        $batchB = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B-LATE', 'expiry_date' => '2027-06-01',
            'initial_quantity' => 50, 'current_quantity' => 50,
        ]);
        $this->seedSourceStock($product, $source, $company, 200);

        $transfer = $this->dispatchAutoTransfer($admin, $source, $dest, $product, 160);
        $item = $transfer->items()->firstOrFail();

        // Receive only 155 — all of A lands, 5 of B lands, B keeps 5 in transit.
        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 155]],
        ])->assertStatus(200);

        $splits = $item->batchSplits()->orderBy('id')->get();
        $this->assertEqualsWithDelta(150.0, (float) $splits[0]->quantity_received, 0.0001);
        $this->assertEqualsWithDelta(5.0, (float) $splits[1]->quantity_received, 0.0001);
        $this->assertSame('PARTIALLY_RECEIVED', $transfer->fresh()->status);
        $this->assertEqualsWithDelta(155.0, $this->destStock($product, $dest, $company), 0.0001);
    }

    public function test_cancel_restores_unreceived_portions_to_their_own_lots(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batchA = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'A-EARLY', 'expiry_date' => '2027-01-01',
            'initial_quantity' => 150, 'current_quantity' => 150,
        ]);
        $batchB = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B-LATE', 'expiry_date' => '2027-06-01',
            'initial_quantity' => 50, 'current_quantity' => 50,
        ]);
        $this->seedSourceStock($product, $source, $company, 200);

        $transfer = $this->dispatchAutoTransfer($admin, $source, $dest, $product, 160);
        $item = $transfer->items()->firstOrFail();

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/receive", [
            'items' => [['id' => $item->id, 'quantity_received' => 155]],
        ])->assertStatus(200);

        $this->actingAs($admin)->postJson("/api/stock-transfers/{$transfer->id}/cancel")
            ->assertStatus(200);

        // 5 unreceived units were allocated to portion B — they return to
        // B's source lot, not A's.
        $this->assertEqualsWithDelta(0.0, (float) $batchA->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(45.0, (float) $batchB->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(45.0, $this->sourceStock($product, $source, $company), 0.0001);
        $this->assertSame('CANCELLED', $transfer->fresh()->status);
    }

    public function test_draft_edit_re_resolves_fefo_plan(): void
    {
        [$admin, $company, $source, $dest] = $this->setupScope();
        $product = $this->makeTrackedProduct($company);
        $batchA = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'A-EARLY', 'expiry_date' => '2027-01-01',
            'initial_quantity' => 150, 'current_quantity' => 150,
        ]);
        $batchB = $this->makeBatch($product, $source, $company, [
            'batch_number' => 'B-LATE', 'expiry_date' => '2027-06-01',
            'initial_quantity' => 50, 'current_quantity' => 50,
        ]);
        $this->seedSourceStock($product, $source, $company, 200);

        $this->actingAs($admin)->postJson('/api/stock-transfers', [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'status' => 'DRAFT',
            'items' => [['product_id' => $product->id, 'quantity' => 160, 'unit_cost' => 5]],
        ])->assertStatus(201);
        $transfer = StockTransfer::latest('id')->firstOrFail();
        $this->assertSame(2, $transfer->items()->firstOrFail()->batchSplits()->count());

        // Edit down to 50 — the plan re-resolves to portion A alone.
        $this->actingAs($admin)->putJson("/api/stock-transfers/{$transfer->id}", [
            'source_branch_id' => $source->id,
            'destination_branch_id' => $dest->id,
            'dispatch_date' => '2026-10-30',
            'items' => [['product_id' => $product->id, 'quantity' => 50, 'unit_cost' => 5]],
        ])->assertStatus(200);

        $item = $transfer->fresh()->items()->firstOrFail();
        $splits = $item->batchSplits()->get();
        $this->assertCount(1, $splits);
        $this->assertSame($batchA->id, $splits->first()->source_batch_id);
        $this->assertEqualsWithDelta(50.0, (float) $splits->first()->quantity, 0.0001);
    }
}
