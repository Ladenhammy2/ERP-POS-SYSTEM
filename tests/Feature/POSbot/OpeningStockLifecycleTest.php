<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\OpeningStockHeader;
use App\Models\POSbot\Product;
use App\Models\POSbot\StockMovement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Opening stock drafts are soft-deleted (Recycle Bin), posted rows stay
 * undeletable, and the draft→posted transition is guarded by a locked
 * in-transaction status re-check — posting can only ever run once, so
 * batches/stock can never double-count even if the outer gate opened.
 */
class OpeningStockLifecycleTest extends TestCase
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
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);
        Session::put('current_branch_id', $branch->id);

        return [$admin, $company, $branch];
    }

    private function makeProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function payload(Product $product, Branch $branch, string $status): array
    {
        return [
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'entry_date' => '2026-10-30',
            'status' => $status,
            'items' => [['quantity' => 4, 'unit_cost' => 5]],
        ];
    }

    private function stockQty(Product $product, Branch $branch): float
    {
        return (float) (MasterProductStock::withoutGlobalScope('branch')
            ->where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->value('quantity') ?? 0);
    }

    public function test_draft_delete_is_soft_and_restores_via_recycle_bin(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);

        $this->actingAs($admin)->postJson('/api/opening-stock',
            $this->payload($product, $branch, 'draft'))->assertStatus(201);
        $header = OpeningStockHeader::firstOrFail();

        $this->actingAs($admin)->deleteJson("/api/opening-stock/{$header->id}")
            ->assertStatus(200);

        // Soft-deleted: row + items intact, listed in the bin.
        $this->assertNotNull($header->fresh()->deleted_at);
        $this->assertSame(1, $header->items()->count());
        $this->actingAs($admin)->getJson('/api/trash?type=opening_stock')
            ->assertStatus(200)
            ->assertJsonFragment(['reference_no' => $header->reference_no]);

        // Restore brings it back whole.
        $this->actingAs($admin)->postJson("/api/trash/opening_stock/{$header->id}/restore")
            ->assertStatus(200);
        $this->assertNull($header->fresh()->deleted_at);
        $this->assertSame(1, $header->fresh()->items->count());
    }

    public function test_posted_header_still_cannot_be_deleted(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);

        $this->actingAs($admin)->postJson('/api/opening-stock',
            $this->payload($product, $branch, 'posted'))->assertStatus(201);
        $header = OpeningStockHeader::firstOrFail();

        $this->actingAs($admin)->deleteJson("/api/opening-stock/{$header->id}")
            ->assertStatus(422);
        $this->assertNull($header->fresh()->deleted_at);
    }

    public function test_trashed_draft_cannot_be_updated(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);

        $this->actingAs($admin)->postJson('/api/opening-stock',
            $this->payload($product, $branch, 'draft'))->assertStatus(201);
        $header = OpeningStockHeader::firstOrFail();
        $header->delete();

        // Implicit binding excludes trashed rows → 404, and no stock posts.
        $this->actingAs($admin)->putJson("/api/opening-stock/{$header->id}",
            $this->payload($product, $branch, 'posted'))->assertStatus(404);
        $this->assertSame(0.0, $this->stockQty($product, $branch));
    }

    public function test_draft_post_runs_once_even_if_repeated(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);

        $this->actingAs($admin)->postJson('/api/opening-stock',
            $this->payload($product, $branch, 'draft'))->assertStatus(201);
        $header = OpeningStockHeader::firstOrFail();
        $this->assertSame(0.0, $this->stockQty($product, $branch));

        // Draft → posted applies stock once.
        $putPayload = $this->payload($product, $branch, 'posted');
        unset($putPayload['product_id']);
        $this->actingAs($admin)->putJson("/api/opening-stock/{$header->id}", $putPayload)
            ->assertStatus(200);
        $this->assertSame(4.0, $this->stockQty($product, $branch));
        $this->assertSame(1, StockMovement::where('movement_type', 'OPENING_STOCK')->count());

        // A repeated post attempt is rejected and cannot double-count.
        $this->actingAs($admin)->putJson("/api/opening-stock/{$header->id}", $putPayload)
            ->assertStatus(422);
        $this->assertSame(4.0, $this->stockQty($product, $branch));
        $this->assertSame(1, StockMovement::where('movement_type', 'OPENING_STOCK')->count());
    }

    // ------------------------------------------------------------------
    // expiry_tracking enforcement — posted opening stock for an
    // expiry-tracked product must carry an expiry date per item row.
    // ------------------------------------------------------------------
    public function test_posted_opening_stock_requires_expiry_for_tracked_product(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);
        $product->expiry_tracking = true;
        $product->save();

        $payload = $this->payload($product, $branch, 'posted');
        $this->actingAs($admin)->postJson('/api/opening-stock', $payload)
            ->assertStatus(422)
            ->assertJson(['expiry_required' => true]);

        $this->assertSame(0.0, $this->stockQty($product, $branch));

        // Dated rows post fine.
        $payload['items'][0]['expiry_date'] = '2027-01-01';
        $this->actingAs($admin)->postJson('/api/opening-stock', $payload)
            ->assertStatus(201);
        $this->assertSame(4.0, $this->stockQty($product, $branch));
    }

    /**
     * Posting opening stock with an already-past expiry needs an explicit
     * receive_expired confirm — same guard as the GRN path.
     */
    public function test_posting_expired_batch_requires_confirm(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);

        $payload = $this->payload($product, $branch, 'posted');
        $payload['items'][0]['expiry_date'] = now()->subDay()->toDateString();

        $this->actingAs($admin)->postJson('/api/opening-stock', $payload)
            ->assertStatus(422)
            ->assertJsonPath('receiving_expired', true);

        $this->assertSame(0, OpeningStockHeader::count());
    }

    public function test_confirmed_expired_posting_lands_unsellable_batch(): void
    {
        [$admin, $company, $branch] = $this->setupScope();
        $product = $this->makeProduct($company);

        $payload = $this->payload($product, $branch, 'posted');
        $payload['items'][0]['expiry_date'] = now()->subDay()->toDateString();
        $payload['items'][0]['receive_expired'] = true;

        $this->actingAs($admin)->postJson('/api/opening-stock', $payload)
            ->assertStatus(201);

        $batch = \App\Models\POSbot\ProductBatch::firstOrFail();
        $this->assertSame('EXPIRED', $batch->status);
        $this->assertTrue(\App\Support\BatchExpiryPolicy::isExpired($batch));

        // Drafts skip the gate entirely — no batches are created yet.
        $draft = $this->payload($product, $branch, 'draft');
        $draft['items'][0]['expiry_date'] = now()->subDay()->toDateString();
        $this->actingAs($admin)->postJson('/api/opening-stock', $draft)
            ->assertStatus(201);
    }
}
