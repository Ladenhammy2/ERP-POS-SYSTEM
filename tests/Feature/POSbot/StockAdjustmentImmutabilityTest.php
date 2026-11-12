<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\StockAdjustmentHeader;
use App\Models\POSbot\StockMovement;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Posted stock adjustments are immutable: they cannot be edited or deleted,
 * posting requires the dedicated stock_adjustment.post permission, and the
 * creator of an adjustment cannot post it (separation of duties) unless
 * they hold stock_adjustment.manage.
 */
class StockAdjustmentImmutabilityTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $admin->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        return [$admin, $company, $branch];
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

    private function seedStock(Product $product, Branch $branch, Company $company, float $qty): void
    {
        MasterProductStock::getOrCreateForLocation($product->id, $branch->id, $company->id)
            ->addQuantity($qty);
    }

    private function stockQty(Product $product, Branch $branch, Company $company): float
    {
        return (float) (MasterProductStock::withoutGlobalScope('branch')
            ->where('company_id', $company->id)
            ->where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->value('quantity') ?? 0);
    }

    private function makeUser(Company $company, Branch $branch, string $roleCode, array $permissionCodes): User
    {
        $role = Role::create(['name' => ucfirst($roleCode), 'code' => $roleCode, 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $roleCode]);
        $user->companies()->attach($company);
        $user->branches()->attach($branch);

        return $user;
    }

    private function adjustmentPayload(Product $product, Branch $branch, string $status, float $qty = 5): array
    {
        return [
            'branch_id' => $branch->id,
            'adjustment_date' => '2026-10-30',
            'status' => $status,
            'items' => [[
                'product_id' => $product->id,
                'direction' => 'SUBTRACT',
                'adjusted_quantity' => $qty,
                'reason' => 'SHRINKAGE',
            ]],
        ];
    }

    public function test_create_with_posted_status_requires_post_permission(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $clerk = $this->makeUser($company, $branch, 'adj_clerk', ['stock_adjustment.create']);

        $this->actingAs($clerk)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'posted'))
            ->assertStatus(403);

        $this->assertSame(0, StockAdjustmentHeader::count());
        $this->assertEqualsWithDelta(100.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_create_posted_stamps_approved_by_with_post_permission(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $poster = $this->makeUser($company, $branch, 'adj_poster', [
            'stock_adjustment.create', 'stock_adjustment.post',
        ]);

        $this->actingAs($poster)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'posted'))
            ->assertStatus(201);

        $header = StockAdjustmentHeader::withoutGlobalScope('branch')->latest('id')->firstOrFail();
        $this->assertSame('posted', $header->status);
        $this->assertSame($poster->id, $header->approved_by);
        $this->assertEqualsWithDelta(95.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_update_draft_to_posted_requires_post_permission(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $this->actingAs($admin)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'draft'))
            ->assertStatus(201);
        $header = StockAdjustmentHeader::latest('id')->firstOrFail();

        $editor = $this->makeUser($company, $branch, 'adj_editor', [
            'stock_adjustment.view', 'stock_adjustment.edit',
        ]);

        $this->actingAs($editor)
            ->putJson("/api/stock-adjustments/{$header->id}", $this->adjustmentPayload($product, $branch, 'posted'))
            ->assertStatus(403);

        $this->assertSame('draft', $header->fresh()->status);
        $this->assertEqualsWithDelta(100.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_posted_adjustment_cannot_be_edited_or_deleted(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $this->actingAs($admin)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'posted'))
            ->assertStatus(201);
        $header = StockAdjustmentHeader::latest('id')->firstOrFail();

        $movementCount = StockMovement::where('reference_no', $header->reference_no)->count();
        $this->assertGreaterThan(0, $movementCount);

        $this->actingAs($admin)
            ->putJson("/api/stock-adjustments/{$header->id}", $this->adjustmentPayload($product, $branch, 'draft'))
            ->assertStatus(422);

        $this->actingAs($admin)
            ->deleteJson("/api/stock-adjustments/{$header->id}")
            ->assertStatus(422);

        // Nothing was rewritten: header live, stock still deducted, movements intact.
        $this->assertSame('posted', $header->fresh()->status);
        $this->assertNull($header->fresh()->deleted_at);
        $this->assertEqualsWithDelta(95.0, $this->stockQty($product, $branch, $company), 0.0001);
        $this->assertSame($movementCount, StockMovement::where('reference_no', $header->reference_no)->count());
    }

    public function test_creator_cannot_post_own_draft_but_second_user_can(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $creator = $this->makeUser($company, $branch, 'adj_creator', [
            'stock_adjustment.create', 'stock_adjustment.post', 'stock_adjustment.view',
        ]);

        $this->actingAs($creator)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'draft'))
            ->assertStatus(201);
        $header = StockAdjustmentHeader::withoutGlobalScope('branch')->latest('id')->firstOrFail();

        $this->actingAs($creator)
            ->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(422);
        $this->assertSame('draft', $header->fresh()->status);

        $approver = $this->makeUser($company, $branch, 'adj_approver', [
            'stock_adjustment.post', 'stock_adjustment.view',
        ]);

        $this->actingAs($approver)
            ->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(200);

        $header = $header->fresh();
        $this->assertSame('posted', $header->status);
        $this->assertSame($approver->id, $header->approved_by);
        $this->assertEqualsWithDelta(95.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_manage_holder_can_post_own_adjustment(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $manager = $this->makeUser($company, $branch, 'adj_mgr', [
            'stock_adjustment.manage', 'stock_adjustment.view',
        ]);

        $this->actingAs($manager)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'draft'))
            ->assertStatus(201);
        $header = StockAdjustmentHeader::withoutGlobalScope('branch')->latest('id')->firstOrFail();

        $this->actingAs($manager)
            ->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(200);
        $this->assertSame('posted', $header->fresh()->status);
    }

    private function makeBatch(Product $product, Branch $branch, Company $company): \App\Models\POSbot\ProductBatch
    {
        return \App\Models\POSbot\ProductBatch::create([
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
        ]);
    }

    private function draftWithBatch(User $user, Product $product, Branch $branch, ?int $batchId, float $qty = 5): StockAdjustmentHeader
    {
        $payload = $this->adjustmentPayload($product, $branch, 'draft', $qty);
        $payload['items'][0]['batch_id'] = $batchId;

        $this->actingAs($user)->postJson('/api/stock-adjustments', $payload)->assertStatus(201);

        return StockAdjustmentHeader::withoutGlobalScope('branch')->latest('id')->firstOrFail();
    }

    public function test_post_rejects_batch_of_another_product(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $other = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);
        $foreignBatch = $this->makeBatch($other, $branch, $company);

        $header = $this->draftWithBatch($admin, $product, $branch, $foreignBatch->id);

        $this->actingAs($admin)->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(422);

        $this->assertSame('draft', $header->fresh()->status);
        $this->assertEqualsWithDelta(50.0, (float) $foreignBatch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(100.0, $this->stockQty($product, $branch, $company), 0.0001);
        $this->assertSame(0, StockMovement::where('reference_no', $header->reference_no)->count());
    }

    public function test_post_rejects_batch_of_another_branch(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $other = Branch::create(['company_id' => $company->id, 'name' => 'Other', 'is_active' => true]);
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);
        $foreignBranchBatch = $this->makeBatch($product, $other, $company);

        $header = $this->draftWithBatch($admin, $product, $branch, $foreignBranchBatch->id);

        $this->actingAs($admin)->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(422);

        $this->assertSame('draft', $header->fresh()->status);
        $this->assertEqualsWithDelta(50.0, (float) $foreignBranchBatch->fresh()->current_quantity, 0.0001);
    }

    public function test_post_after_batch_deletion_uses_master_only_path(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);
        $batch = $this->makeBatch($product, $branch, $company);

        $header = $this->draftWithBatch($admin, $product, $branch, $batch->id);
        // batch_id is nullOnDelete — the FK clears the dangling reference.
        $batch->delete();

        $this->actingAs($admin)->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(200);

        $this->assertSame('posted', $header->fresh()->status);
        $this->assertNull($header->items()->firstOrFail()->batch_id);
        $this->assertEqualsWithDelta(95.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_post_applies_to_bound_batch(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);
        $batch = $this->makeBatch($product, $branch, $company);

        $header = $this->draftWithBatch($admin, $product, $branch, $batch->id);

        $this->actingAs($admin)->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(200);

        $this->assertSame('posted', $header->fresh()->status);
        $this->assertEqualsWithDelta(45.0, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(95.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_named_batch_cannot_go_negative(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);
        $batch = $this->makeBatch($product, $branch, $company);
        // Batch holds only 3 while master says 100 — the write-off must refuse,
        // never drive the batch negative.
        $batch->subtractQuantityIfAvailable(47);

        $header = $this->draftWithBatch($admin, $product, $branch, $batch->id);

        $this->actingAs($admin)->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(422);

        $this->assertSame('draft', $header->fresh()->status);
        $this->assertEqualsWithDelta(3.0, (float) $batch->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(100.0, $this->stockQty($product, $branch, $company), 0.0001);
    }

    public function test_unbatched_subtract_splits_across_batches_fifo(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 13);

        $b1 = $this->makeBatch($product, $branch, $company);
        $b1->subtractQuantityIfAvailable(47); // holds 3
        $b2 = $this->makeBatch($product, $branch, $company);
        $b2->subtractQuantityIfAvailable(40); // holds 10

        $header = $this->draftWithBatch($admin, $product, $branch, null, 8);

        $this->actingAs($admin)->postJson("/api/stock-adjustments/{$header->id}/post")
            ->assertStatus(200);

        $this->assertSame('posted', $header->fresh()->status);
        // FIFO consumed b1 fully (3) then 5 from b2 — neither went negative.
        $this->assertEqualsWithDelta(0.0, (float) $b1->fresh()->current_quantity, 0.0001);
        $this->assertSame('DEPLETED', $b1->fresh()->status);
        $this->assertEqualsWithDelta(5.0, (float) $b2->fresh()->current_quantity, 0.0001);
        $this->assertEqualsWithDelta(5.0, $this->stockQty($product, $branch, $company), 0.0001);

        // One movement per consumed batch — real provenance, not a single lump.
        $movements = StockMovement::where('reference_no', $header->reference_no)->get();
        $this->assertSame(2, $movements->count());
        $this->assertEqualsWithDelta(-3.0, (float) $movements[0]->quantity_delta, 0.0001);
        $this->assertEqualsWithDelta(-5.0, (float) $movements[1]->quantity_delta, 0.0001);
    }

    public function test_adjusted_quantity_over_max_is_rejected(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $payload = $this->adjustmentPayload($product, $branch, 'draft');
        $payload['items'][0]['adjusted_quantity'] = 1e12;

        $this->actingAs($admin)->postJson('/api/stock-adjustments', $payload)
            ->assertStatus(422);

        $this->assertSame(0, StockAdjustmentHeader::count());
    }

    public function test_update_audit_log_carries_old_and_new_items(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $this->actingAs($admin)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'draft'))
            ->assertStatus(201);
        $header = StockAdjustmentHeader::latest('id')->firstOrFail();

        $this->actingAs($admin)
            ->putJson("/api/stock-adjustments/{$header->id}", $this->adjustmentPayload($product, $branch, 'draft', 3))
            ->assertStatus(200);

        $audit = \App\Models\HRMbot\AuditLog::where('subject_id', $header->id)
            ->where('action', 'updated')
            ->latest('id')
            ->firstOrFail();

        $this->assertNotNull($audit->old_values);
        $this->assertEqualsWithDelta(5.0, (float) $audit->old_values['items'][0]['adjusted_quantity'], 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $audit->new_values['items'][0]['adjusted_quantity'], 0.0001);
        $this->assertSame('SHRINKAGE', $audit->new_values['items'][0]['reason']);
    }

    public function test_draft_lifecycle_still_works(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $this->seedStock($product, $branch, $company, 100);

        $this->actingAs($admin)
            ->postJson('/api/stock-adjustments', $this->adjustmentPayload($product, $branch, 'draft'))
            ->assertStatus(201);
        $header = StockAdjustmentHeader::latest('id')->firstOrFail();

        // Draft edit is allowed and does not move stock.
        $payload = $this->adjustmentPayload($product, $branch, 'draft', 3);
        $payload['notes'] = 'recount';
        $this->actingAs($admin)
            ->putJson("/api/stock-adjustments/{$header->id}", $payload)
            ->assertStatus(200);
        $this->assertEqualsWithDelta(100.0, $this->stockQty($product, $branch, $company), 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $header->items()->firstOrFail()->adjusted_quantity, 0.0001);

        // Draft delete is allowed.
        $this->actingAs($admin)
            ->deleteJson("/api/stock-adjustments/{$header->id}")
            ->assertStatus(200);
        $this->assertNotNull($header->fresh()->deleted_at);
    }

    public function test_adjustment_detail_returns_line_and_header_money_values(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company); // cost_price 5
        $this->seedStock($product, $branch, $company, 100);

        $batch = \App\Models\POSbot\ProductBatch::create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'batch_number' => 'LOT-1',
            'initial_quantity' => 50,
            'current_quantity' => 50,
            'unit_cost' => 3,
        ]);

        $payload = [
            'branch_id' => $branch->id,
            'adjustment_date' => '2026-10-30',
            'status' => 'draft',
            'items' => [
                // Unbatched — values at the product catalog cost (5): 4 × 5 = 20
                ['product_id' => $product->id, 'direction' => 'SUBTRACT', 'adjusted_quantity' => 4, 'reason' => 'SHRINKAGE'],
                // Bound batch — values at the batch's own cost (3): 6 × 3 = 18
                ['product_id' => $product->id, 'batch_id' => $batch->id, 'direction' => 'SUBTRACT', 'adjusted_quantity' => 6, 'reason' => 'EXPIRED'],
            ],
        ];

        $this->actingAs($admin)->postJson('/api/stock-adjustments', $payload)->assertStatus(201);
        $header = StockAdjustmentHeader::latest('id')->firstOrFail();

        $res = $this->actingAs($admin)->getJson("/api/stock-adjustments/{$header->id}")->assertOk();
        $data = $res->json('data');

        $this->assertEqualsWithDelta(5.0, (float) $data['items'][0]['unit_cost'], 0.0001);
        $this->assertEqualsWithDelta(20.0, (float) $data['items'][0]['line_value'], 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) $data['items'][1]['unit_cost'], 0.0001);
        $this->assertEqualsWithDelta(18.0, (float) $data['items'][1]['line_value'], 0.0001);
        $this->assertEqualsWithDelta(38.0, (float) $data['value_written_off'], 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $data['value_added'], 0.0001);
        $this->assertEqualsWithDelta(-38.0, (float) $data['net_value'], 0.0001);
        $this->assertEqualsWithDelta(38.0, (float) $data['total_value'], 0.0001);

        // The listing rows carry the same total.
        $list = $this->actingAs($admin)->getJson('/api/stock-adjustments')->assertOk();
        $row = collect($list->json('data'))->firstWhere('id', $header->id);
        $this->assertEqualsWithDelta(38.0, (float) $row['total_value'], 0.0001);

        // And the stock picker exposes the costs the form needs.
        $stock = $this->actingAs($admin)->getJson("/api/stock-adjustments/product-stock?product_id={$product->id}&branch_id={$branch->id}")->assertOk();
        $this->assertEqualsWithDelta(5.0, (float) $stock->json('data.cost_price'), 0.0001);
        $this->assertEqualsWithDelta(3.0, (float) collect($stock->json('data.batches'))->firstWhere('id', $batch->id)['unit_cost'], 0.0001);
    }
}
