<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockTransfer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantStockTransferToolsTest extends TestCase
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

    private function branch(string $name, Company $company): Branch
    {
        return Branch::create(['name' => $name, 'code' => strtoupper(substr(preg_replace('/\s+/', '', $name), 0, 4)) . rand(10, 99), 'company_id' => $company->id, 'is_active' => true]);
    }

    private function product(string $name, string $sku, array $extra = []): Product
    {
        return Product::create(array_merge([
            'name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true,
            'track_stock' => true,
        ], $extra));
    }

    /** Seed stock at a location: master row (+ optional batch for lot tests). */
    private function stockUp(Product $p, float $qty, ?int $branchId, bool $withBatch = false): void
    {
        if ($withBatch) {
            ProductBatch::create([
                'company_id' => $p->company_id,
                'branch_id' => $branchId,
                'product_id' => $p->id,
                'batch_number' => 'B-' . $p->sku,
                'initial_quantity' => $qty,
                'current_quantity' => $qty,
                'unit_cost' => (float) ($p->cost_price ?? 10),
            ]);
        }
        MasterProductStock::getOrCreateForLocation($p->id, $branchId ?? 0, $p->company_id)
            ->update(['quantity' => $qty, 'reserved_quantity' => 0, 'available_quantity' => $qty]);
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    /** A non-admin user holding only the listed permission codes — no admin bypass. */
    private function scopedUser(Company $company, array $codes, array $branches = []): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }
        return $user;
    }

    /** Drive a draft through create→confirm and return the StockTransfer. */
    private function createDraftTransfer(User $actor, Branch $src, Branch $dst, array $extra = []): StockTransfer
    {
        $res = $this->confirm('create_stock_transfer', array_merge([
            'source' => $src->name,
            'destination' => $dst->name,
            'items' => [['product' => 'PRD-0001', 'quantity' => 20]],
        ], $extra), $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        // A scoped (branch-restricted) actor's default query scope hides the
        // new row when the session pins no working branch — fetch unsocped.
        return StockTransfer::withoutGlobalScope('branch')->latest('id')->firstOrFail();
    }

    private function dispatchTransfer(User $actor, StockTransfer $t): void
    {
        $res = $this->confirm('dispatch_stock_transfer', ['transfer' => $t->transfer_number], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
    }

    // =====================================================================

    public function test_locations_and_availability_reads(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001', ['lot_batch_tracking' => true]);
        $this->stockUp($p, 100, $src->id, true);

        $loc = ToolCatalog::execute('stock_transfer_locations', [], $actor);
        $names = collect($loc['table']['rows'])->pluck('name')->all();
        $this->assertContains('Main Branch', $names);
        $this->assertContains('Downtown', $names);
        $this->assertStringContainsString('Head Office', implode(' ', $names));

        $av = ToolCatalog::execute('stock_transfer_availability', ['source' => 'Main Branch', 'search' => 'Amox'], $actor);
        $this->assertSame(100.0, (float) $av['table']['rows'][0]['available']);
        $this->assertStringContainsString('B-PRD-0001', $av['table']['rows'][0]['batches']);

        // The same lookup at the other branch shows nothing on the shelf.
        $av2 = ToolCatalog::execute('stock_transfer_availability', ['source' => 'Downtown', 'search' => 'Amox'], $actor);
        $this->assertSame(0.0, (float) $av2['table']['rows'][0]['available']);
    }

    public function test_create_preview_confirm_full_lifecycle(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p1 = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $p2 = $this->product('Paracetamol 500mg', 'PRD-0002');
        $this->stockUp($p1, 500, $src->id);
        $this->stockUp($p2, 300, $src->id);

        $args = [
            'source' => 'Main Branch',
            'destination' => 'Downtown',
            'items' => [
                ['product' => 'PRD-0001', 'quantity' => 50],
                ['product' => 'Paracetamol', 'quantity' => 30, 'unit_cost' => 8],
            ],
            'dispatch_date' => '2026-03-01',
            'carrier_name' => 'Fast Logistics',
            'reference_no' => 'REF-77',
            'notes' => 'Weekly replenishment',
        ];

        // Preview — nothing written.
        $preview = ToolCatalog::execute('create_stock_transfer', $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false);
        $this->assertSame(0, StockTransfer::count());
        $this->assertStringContainsString('Main Branch', $preview['summary']);
        $this->assertStringContainsString('Downtown', $preview['summary']);

        // Confirm — DRAFT created, source stock untouched.
        $done = ToolCatalog::execute('create_stock_transfer', $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $t = StockTransfer::with('items')->firstOrFail();
        $this->assertSame('DRAFT', $t->status);
        $this->assertSame($src->id, $t->source_branch_id);
        $this->assertSame($dst->id, $t->destination_branch_id);
        $this->assertSame('Fast Logistics', $t->carrier_name);
        $this->assertSame('REF-77', $t->reference_no);
        $this->assertSame('Weekly replenishment', $t->notes);
        $this->assertSame(2, $t->items->count());
        $this->assertSame(80.0, (float) $t->total_quantity);
        // Draft: nothing left the shelf.
        $this->assertSame(500.0, (float) MasterProductStock::getOrCreateForLocation($p1->id, $src->id, $company->id)->quantity);

        // Dispatch — source stock deducted.
        $this->dispatchTransfer($actor, $t);
        $this->assertSame('IN_TRANSIT', $t->fresh()->status);
        $this->assertSame(450.0, (float) MasterProductStock::getOrCreateForLocation($p1->id, $src->id, $company->id)->quantity);
        $this->assertSame(0.0, (float) MasterProductStock::getOrCreateForLocation($p1->id, $dst->id, $company->id)->quantity);

        // Partial receive — 30 of 50 on line 1, all of line 2 → PARTIALLY_RECEIVED.
        $line1 = $t->items->firstWhere('product_id', $p1->id);
        $partial = $this->confirm('receive_stock_transfer', [
            'transfer' => $t->transfer_number,
            'items' => [
                ['product' => 'PRD-0001', 'quantity' => 30],
                ['product' => 'PRD-0002', 'quantity' => 30],
            ],
        ], $actor);
        $this->assertArrayNotHasKey('error', $partial, json_encode($partial));
        $this->assertSame('PARTIALLY_RECEIVED', $t->fresh()->status);
        $this->assertSame(30.0, (float) $line1->fresh()->quantity_received);
        $this->assertSame(30.0, (float) MasterProductStock::getOrCreateForLocation($p1->id, $dst->id, $company->id)->quantity);

        // Receive the remainder — no items arg = everything outstanding → COMPLETED.
        $done2 = $this->confirm('receive_stock_transfer', ['transfer' => $t->transfer_number], $actor);
        $this->assertArrayNotHasKey('error', $done2, json_encode($done2));
        $this->assertSame('COMPLETED', $t->fresh()->status);
        $this->assertSame(50.0, (float) MasterProductStock::getOrCreateForLocation($p1->id, $dst->id, $company->id)->quantity);
        $this->assertSame(450.0, (float) MasterProductStock::getOrCreateForLocation($p1->id, $src->id, $company->id)->quantity);

        // Movements logged both ways.
        $this->assertDatabaseHas('stock_movements', ['reference_no' => $t->transfer_number, 'movement_type' => 'TRANSFER_OUT']);
        $this->assertDatabaseHas('stock_movements', ['reference_no' => $t->transfer_number, 'movement_type' => 'TRANSFER_IN']);
    }

    public function test_create_dispatched_status_deducts_immediately(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);

        $res = $this->confirm('create_stock_transfer', [
            'source' => 'Main Branch', 'destination' => 'Downtown',
            'items' => [['product' => 'PRD-0001', 'quantity' => 40]],
            'status' => 'dispatched',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $t = StockTransfer::firstOrFail();
        $this->assertSame('IN_TRANSIT', $t->status);
        $this->assertSame(60.0, (float) MasterProductStock::getOrCreateForLocation($p->id, $src->id, $company->id)->quantity);
    }

    public function test_create_refuses_same_location_and_short_stock(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 10, $src->id);

        $same = ToolCatalog::execute('create_stock_transfer', [
            'source' => 'Main Branch', 'destination' => 'Main Branch',
            'items' => [['product' => 'PRD-0001', 'quantity' => 5]],
        ], $actor);
        $this->assertStringContainsStringIgnoringCase('same', $same['summary']);
        $this->assertSame(0, StockTransfer::count());

        $short = ToolCatalog::execute('create_stock_transfer', [
            'source' => 'Main Branch', 'destination' => 'head office',
            'items' => [['product' => 'PRD-0001', 'quantity' => 50]],
        ], $actor);
        $this->assertStringContainsStringIgnoringCase('nsufficient', $short['summary']);
        $this->assertStringContainsString('only 10', $short['summary']);
        $this->assertSame(0, StockTransfer::count());

        // Unknown product — resolution guidance, nothing written.
        $bad = ToolCatalog::execute('create_stock_transfer', [
            'source' => 'Main Branch', 'destination' => 'head office',
            'items' => [['product' => 'NOPE-999', 'quantity' => 5]],
        ], $actor);
        $this->assertStringContainsString('Could not resolve', $bad['summary']);
    }

    public function test_head_office_destination(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);

        $res = $this->confirm('create_stock_transfer', [
            'source' => 'Main Branch', 'destination' => 'head office',
            'items' => [['product' => 'PRD-0001', 'quantity' => 10]],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $ho = StockTransfer::latest('id')->firstOrFail();
        $this->assertNull($ho->destination_branch_id);
    }

    public function test_update_draft_merges_fields(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $p2 = $this->product('Paracetamol 500mg', 'PRD-0002');
        $this->stockUp($p2, 100, $src->id);
        $p1 = Product::where('sku', 'PRD-0001')->first();
        $this->stockUp($p1, 100, $src->id);
        $t = $this->createDraftTransfer($actor, $src, $dst);

        // Header merge + line replacement.
        $res = $this->confirm('update_stock_transfer', [
            'transfer' => $t->transfer_number,
            'carrier_name' => 'DHL',
            'items' => [['product' => 'PRD-0002', 'quantity' => 12]],
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $t = $t->fresh();
        $this->assertSame('DHL', $t->carrier_name);
        $this->assertSame(1, $t->items()->count());
        $this->assertSame($p2->id, $t->items()->first()->product_id);

        // Nothing-to-change short-circuit.
        $noop = ToolCatalog::execute('update_stock_transfer', [
            'transfer' => $t->transfer_number, 'carrier_name' => 'DHL',
        ], $actor);
        $this->assertStringContainsString('Nothing to change', $noop['summary']);

        // Locked after dispatch.
        $this->dispatchTransfer($actor, $t);
        $locked = ToolCatalog::execute('update_stock_transfer', [
            'transfer' => $t->transfer_number, 'notes' => 'x',
        ], $actor);
        $this->assertStringContainsStringIgnoringCase('only DRAFT', $locked['summary']);
    }

    public function test_cancel_returns_unreceived_stock(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);
        $t = $this->createDraftTransfer($actor, $src, $dst);
        $this->dispatchTransfer($actor, $t);
        $this->assertSame(80.0, (float) MasterProductStock::getOrCreateForLocation($p->id, $src->id, $company->id)->quantity);

        // Receive 5 at the destination, then cancel — 15 return to source.
        $line = $t->items()->first();
        $this->confirm('receive_stock_transfer', [
            'transfer' => $t->transfer_number,
            'items' => [['line' => $line->id, 'quantity' => 5]],
        ], $actor);
        $this->assertSame(5.0, (float) MasterProductStock::getOrCreateForLocation($p->id, $dst->id, $company->id)->quantity);

        $res = $this->confirm('cancel_stock_transfer', ['transfer' => $t->transfer_number], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('CANCELLED', $t->fresh()->status);
        $this->assertSame(95.0, (float) MasterProductStock::getOrCreateForLocation($p->id, $src->id, $company->id)->quantity);
        $this->assertSame(5.0, (float) MasterProductStock::getOrCreateForLocation($p->id, $dst->id, $company->id)->quantity);
    }

    public function test_delete_draft_and_get_detail(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);
        $t = $this->createDraftTransfer($actor, $src, $dst, ['carrier_name' => 'UPS']);

        $get = ToolCatalog::execute('get_stock_transfer', ['transfer' => $t->transfer_number], $actor);
        $this->assertStringContainsString($t->transfer_number, $get['summary']);
        $this->assertStringContainsString('UPS', $get['summary']);
        $this->assertSame(20.0, (float) $get['table']['rows'][0]['transferred']);

        $list = ToolCatalog::execute('list_stock_transfers', ['status' => 'DRAFT'], $actor);
        $this->assertSame(1, count($list['table']['rows']));

        $res = $this->confirm('delete_stock_transfer', ['transfer' => $t->transfer_number], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(0, StockTransfer::count());
    }

    public function test_receive_refuses_creator_and_wrong_location(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $other = $this->branch('Uptown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);

        // A branch-scoped creator with access to BOTH ends — restricted, no
        // manage perm, so only the separation-of-duties rule can refuse him.
        $creator = $this->scopedUser($company, ['stock_transfer.create', 'stock_transfer.dispatch', 'stock_transfer.receive'], [$src, $dst]);
        $this->actingAs($creator);
        $t = $this->createDraftTransfer($creator, $src, $dst);
        $this->dispatchTransfer($creator, $t);

        // The creator can't confirm their own shipment (SoD).
        $self = ToolCatalog::execute('receive_stock_transfer', ['transfer' => $t->transfer_number], $creator);
        $this->assertStringContainsStringIgnoringCase('cannot confirm', $self['summary']);
        $this->assertSame('IN_TRANSIT', $t->fresh()->status);

        // A receiver at a THIRD branch — the transfer touches none of their
        // locations, so it isn't even visible to them.
        $wrongSide = $this->scopedUser($company, ['stock_transfer.receive'], [$other]);
        $this->actingAs($wrongSide);
        $wrong = ToolCatalog::execute('receive_stock_transfer', ['transfer' => $t->transfer_number], $wrongSide);
        $this->assertStringContainsStringIgnoringCase('No stock transfer', $wrong['summary']);

        // The destination-side user CAN receive — stock lands at Downtown.
        $receiver = $this->scopedUser($company, ['stock_transfer.receive'], [$dst]);
        $this->actingAs($receiver);
        $res = $this->confirm('receive_stock_transfer', ['transfer' => $t->transfer_number], $receiver);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('COMPLETED', $t->fresh()->status);
        $this->assertSame(20.0, (float) MasterProductStock::getOrCreateForLocation($p->id, $dst->id, $company->id)->quantity);
    }

    public function test_destination_user_sees_their_inbound_transfer(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $other = $this->branch('Uptown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);
        $t = $this->createDraftTransfer($actor, $src, $dst);
        $this->dispatchTransfer($actor, $t);

        // The destination user sees it in their list and detail views.
        $receiver = $this->scopedUser($company, ['stock_transfer.view'], [$dst]);
        $this->actingAs($receiver);
        $list = ToolCatalog::execute('list_stock_transfers', ['status' => 'IN_TRANSIT'], $receiver);
        $this->assertSame(1, count($list['table']['rows']));
        $get = ToolCatalog::execute('get_stock_transfer', ['transfer' => $t->transfer_number], $receiver);
        $this->assertStringContainsString('Downtown', $get['summary']);

        // A user at an unrelated branch sees nothing.
        $outsider = $this->scopedUser($company, ['stock_transfer.view'], [$other]);
        $this->actingAs($outsider);
        $list2 = ToolCatalog::execute('list_stock_transfers', [], $outsider);
        $this->assertSame(0, count($list2['table']['rows'] ?? []));
        $miss = ToolCatalog::execute('get_stock_transfer', ['transfer' => $t->transfer_number], $outsider);
        $this->assertStringContainsStringIgnoringCase('No stock transfer', $miss['summary']);
    }

    public function test_batch_tracked_auto_fefo_and_named_batch(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001', ['lot_batch_tracking' => true]);
        // Two lots — FEFO takes the earlier-expiry one first.
        ProductBatch::create(['company_id' => $company->id, 'branch_id' => $src->id, 'product_id' => $p->id, 'batch_number' => 'LATE-LOT', 'expiry_date' => now()->addMonths(24)->toDateString(), 'initial_quantity' => 60, 'current_quantity' => 60, 'unit_cost' => 10]);
        ProductBatch::create(['company_id' => $company->id, 'branch_id' => $src->id, 'product_id' => $p->id, 'batch_number' => 'EARLY-LOT', 'expiry_date' => now()->addMonths(6)->toDateString(), 'initial_quantity' => 40, 'current_quantity' => 40, 'unit_cost' => 9]);
        MasterProductStock::getOrCreateForLocation($p->id, $src->id, $company->id)
            ->update(['quantity' => 100, 'reserved_quantity' => 0, 'available_quantity' => 100]);

        // Auto/FEFO — 70 units splits 40×EARLY + 30×LATE.
        $t = $this->createDraftTransfer($actor, $src, $dst, [
            'items' => [['product' => 'PRD-0001', 'quantity' => 70]],
            'status' => 'dispatched',
        ]);
        $splits = \App\Models\POSbot\StockTransferItemBatch::whereHas('stockTransferItem', fn ($q) => $q->where('stock_transfer_id', $t->id))->get();
        $this->assertSame(2, $splits->count());
        $byLot = $splits->keyBy('batch_number');
        $this->assertSame(40.0, (float) $byLot['EARLY-LOT']->quantity);
        $this->assertSame(30.0, (float) $byLot['LATE-LOT']->quantity);
        $this->assertSame(0.0, (float) ProductBatch::where('batch_number', 'EARLY-LOT')->first()->current_quantity);
        $this->assertSame(30.0, (float) ProductBatch::where('batch_number', 'LATE-LOT')->first()->current_quantity);

        // Receive all — destination gets the two lots landed.
        $res = $this->confirm('receive_stock_transfer', ['transfer' => $t->transfer_number], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame('COMPLETED', $t->fresh()->status);
        $this->assertSame(40.0, (float) ProductBatch::where('batch_number', 'EARLY-LOT')->where('branch_id', $dst->id)->first()->current_quantity);

        // Named-batch create — explicit lot pick drains that lot only.
        $t2 = $this->createDraftTransfer($actor, $src, $dst, [
            'items' => [['product' => 'PRD-0001', 'quantity' => 10, 'batch' => 'LATE-LOT']],
            'status' => 'dispatched',
        ]);
        $this->assertSame('LATE-LOT', $t2->items()->first()->batch_number);
        $this->assertSame(20.0, (float) ProductBatch::where('batch_number', 'LATE-LOT')->where('branch_id', $src->id)->first()->current_quantity);
    }

    public function test_permissions_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);
        $t = $this->createDraftTransfer($actor, $src, $dst);

        $viewer = $this->scopedUser($company, ['stock_transfer.view']);
        $read = ToolCatalog::execute('list_stock_transfers', [], $viewer);
        $this->assertArrayHasKey('table', $read);
        foreach (['create_stock_transfer' => ['source' => 'Main Branch', 'destination' => 'Downtown', 'items' => [['product' => 'PRD-0001', 'quantity' => 1]]],
                  'update_stock_transfer' => ['transfer' => $t->transfer_number, 'notes' => 'x'],
                  'dispatch_stock_transfer' => ['transfer' => $t->transfer_number],
                  'receive_stock_transfer' => ['transfer' => $t->transfer_number],
                  'cancel_stock_transfer' => ['transfer' => $t->transfer_number],
                  'delete_stock_transfer' => ['transfer' => $t->transfer_number]] as $tool => $args) {
            $res = ToolCatalog::execute($tool, $args, $viewer);
            $this->assertArrayHasKey('error', $res, "{$tool} should be denied for a view-only user");
        }
        $this->assertSame('DRAFT', $t->fresh()->status);
    }

    public function test_pending_confirmation_carries_resubmit_arguments(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);

        $args = ['source' => 'Main Branch', 'destination' => 'Downtown',
                 'items' => [['product' => 'PRD-0001', 'quantity' => 5]]];
        ToolCatalog::execute('create_stock_transfer', $args, $actor);
        $pending = ToolCatalog::pendingStockTransferConfirmation($actor);
        $this->assertSame('create_stock_transfer', $pending['tool']);
        $this->assertSame($pending['confirm_token'], $pending['arguments']['confirm_token']);
        $this->assertSame('Main Branch', $pending['arguments']['source']);

        // A "yes" resubmits the verbatim arguments — the transfer is created.
        $done = ToolCatalog::execute($pending['tool'], $pending['arguments'], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertSame(1, StockTransfer::count());
    }

    public function test_idempotent_create_does_not_duplicate(): void
    {
        [$actor, $company] = $this->context();
        $src = $this->branch('Main Branch', $company);
        $dst = $this->branch('Downtown', $company);
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 100, $src->id);

        $args = ['source' => 'Main Branch', 'destination' => 'Downtown',
                 'items' => [['product' => 'PRD-0001', 'quantity' => 5]],
                 'client_request_id' => 'retry-abc'];
        $first = $this->confirm('create_stock_transfer', $args, $actor);
        $this->assertArrayNotHasKey('error', $first, json_encode($first));
        // A second identical confirm sequence replays to the same record.
        $preview2 = ToolCatalog::execute('create_stock_transfer', $args, $actor);
        $done2 = ToolCatalog::execute('create_stock_transfer', $args + ['confirm_token' => $preview2['data']['confirm_token']], $actor);
        $this->assertTrue($done2['data']['replayed'] ?? false);
        $this->assertSame(1, StockTransfer::count());
    }
}
