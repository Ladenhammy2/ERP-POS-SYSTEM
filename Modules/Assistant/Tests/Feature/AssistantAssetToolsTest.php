<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Assets\Database\Seeders\AssetsSeeder;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetAllocation;
use Modules\Assets\Models\AssetCategory;
use Modules\Assets\Models\AssetMaintenance;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class AssistantAssetToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Asset Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssetsSeeder::seedPermissions();
        AssetsSeeder::seedForCompany($company->id);
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function scopedUser(Company $company, array $codes): User
    {
        static $n = 0;
        $n++;
        $role = Role::create(['name' => 'Scoped '.$n, 'code' => 'scoped'.$n, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = \App\Models\Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function category(string $name = 'IT Equipment'): AssetCategory
    {
        return AssetCategory::create([
            'company_id' => Company::first()->id, 'name' => $name,
        ]);
    }

    private function asset(array $over = []): Asset
    {
        return Asset::create(array_merge([
            'company_id' => Company::first()->id,
            'asset_code' => 'AST-'.str_pad((string) (Asset::max('id') + 1), 4, '0', STR_PAD_LEFT),
            'name' => 'Projector',
            'category_id' => AssetCategory::first()?->id ?? $this->category()->id,
            'quantity' => 3,
            'purchase_price' => 45000,
            'serial_number' => 'SN-PRJ-9',
            'warranty_expiry_date' => now()->addYear()->toDateString(),
            'is_allocatable' => true,
            'status' => Asset::STATUS_UNALLOCATED,
            'created_by' => User::first()?->id,
        ], $over));
    }

    private function allocation(Asset $asset, User $receiver, array $over = []): AssetAllocation
    {
        return AssetAllocation::create(array_merge([
            'company_id' => $asset->company_id,
            'branch_id' => $asset->branch_id,
            'allocation_code' => 'ALC-'.str_pad((string) (AssetAllocation::max('id') + 1), 4, '0', STR_PAD_LEFT),
            'asset_id' => $asset->id,
            'receiver_id' => $receiver->id,
            'allocated_qty' => 1,
            'allocated_date' => now()->toDateString(),
            'reason' => 'field work',
            'status' => 'active',
            'created_by' => User::first()?->id,
        ], $over));
    }

    private function maintenance(Asset $asset, array $over = []): AssetMaintenance
    {
        return AssetMaintenance::create(array_merge([
            'company_id' => $asset->company_id,
            'branch_id' => $asset->branch_id,
            'maintenance_code' => 'MNT-'.str_pad((string) (AssetMaintenance::max('id') + 1), 4, '0', STR_PAD_LEFT),
            'asset_id' => $asset->id,
            'details' => 'lamp flickering',
            'status' => AssetMaintenance::STATUS_PENDING,
            'cost' => 0,
            'created_by' => User::first()?->id,
        ], $over));
    }

    // ------------------------------------------------------------------

    public function test_list_assets_register(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset();
        $holder = $this->scopedUser($company, ['asset.view']);
        $this->allocation($a, $holder, ['allocated_qty' => 2]);

        $res = ToolCatalog::execute('list_assets', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('AST-0001', $flat);
        $this->assertStringContainsString('Projector', $flat);
        $this->assertStringContainsString('IT Equipment', $flat);
        $this->assertStringContainsString('in the pool', $flat); // partial allocation keeps it free
        foreach (['ast_assets', 'allocated_qty_sum', 'category_id', 'branch_id', 'created_by', 'UNALLOCATED', 'is_allocatable', 'asset_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // fully allocated → out on loan
        $full = $this->asset(['asset_code' => 'AST-0099', 'name' => 'Laptop Cart', 'quantity' => 1]);
        $this->allocation($full, $holder);
        $full->update(['status' => Asset::STATUS_ALLOCATED]);

        $res = ToolCatalog::execute('list_assets', ['status' => 'out on loan'], $actor);
        $this->assertStringContainsString('Laptop Cart', json_encode($res));
        $res = ToolCatalog::execute('list_assets', ['status' => 'allocated'], $actor);
        $this->assertStringContainsString('out on loan', json_encode($res));

        // bogus state refuses in English
        $res = ToolCatalog::execute('list_assets', ['status' => 'banana'], $actor);
        $this->assertStringContainsString('Unknown asset state', $res['summary']);

        // category + search filters
        $res = ToolCatalog::execute('list_assets', ['search' => 'SN-PRJ'], $actor);
        $this->assertStringContainsString('Projector', json_encode($res));
        $res = ToolCatalog::execute('list_assets', ['category' => 'no such cat'], $actor);
        $this->assertStringContainsString('No asset category matching', $res['summary']);
    }

    public function test_get_asset_card(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset();
        $holder = $this->scopedUser($company, ['asset.view']);
        $this->allocation($a, $holder, ['allocated_qty' => 2]);
        $this->maintenance($a, ['assigned_to' => $holder->id, 'status' => 'completed', 'cost' => 1200, 'completion_date' => now()->toDateString()]);

        $res = ToolCatalog::execute('get_asset', ['asset' => 'AST-0001'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('Projector', $flat);
        $this->assertStringContainsString('held by', $res['summary']);
        $this->assertStringContainsString('completed', $flat);
        $this->assertStringContainsString($holder->name, $flat);
        foreach (['ast_assets', 'asset_id', 'receiver_id', 'assigned_to', 'expense_id', 'UNALLOCATED', 'allocated_qty'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // ambiguity + miss
        $this->asset(['name' => 'Projector Mini', 'asset_code' => 'AST-PRJ-2']);
        $res = ToolCatalog::execute('get_asset', ['asset' => 'Projector'], $actor);
        $this->assertStringContainsString('which one', $res['summary']);
        $res = ToolCatalog::execute('get_asset', ['asset' => 'nope-nothing'], $actor);
        $this->assertStringContainsString('No asset matching', $res['summary']);
    }

    public function test_allocations_and_returns(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset();
        $holder = $this->scopedUser($company, ['asset.view']);
        $this->allocation($a, $holder);

        $res = ToolCatalog::execute('list_asset_allocations', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('ALC-0001', $flat);
        $this->assertStringContainsString($holder->name, $flat);
        $this->assertStringContainsString('field work', $flat);
        foreach (['ast_allocations', 'receiver_id', 'asset_id', 'revoked_date', 'allocation_code\''] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // filter by holder name
        $res = ToolCatalog::execute('list_asset_allocations', ['receiver' => 'zzz-no-one'], $actor);
        $this->assertStringContainsString('No user matching', $res['summary']);

        // revoke → lands in the return history with both parties named
        $al = $a->activeAllocations()->first();
        $al->update([
            'status' => 'revoked', 'revoke_code' => 'RVK-0001',
            'revoked_date' => now()->toDateString(), 'revoke_reason' => 'returned scratched',
            'revoked_by' => $actor->id,
        ]);

        $res = ToolCatalog::execute('list_asset_allocations', [], $actor);
        $this->assertStringNotContainsString('ALC-0001', json_encode($res)); // no longer live

        $res = ToolCatalog::execute('list_revoked_allocations', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('RVK-0001', $flat);
        $this->assertStringContainsString('ALC-0001', $flat);
        $this->assertStringContainsString('returned scratched', $flat);
        $this->assertStringContainsString($actor->name, $flat);
    }

    public function test_maintenance_log(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset();
        $tech = $this->scopedUser($company, ['asset.view']);
        $this->maintenance($a, ['assigned_to' => $tech->id]);
        $done = $this->maintenance($a, ['status' => 'completed', 'cost' => 3500, 'completion_date' => now()->toDateString()]);

        $res = ToolCatalog::execute('list_asset_maintenances', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('MNT-0001', $flat);
        $this->assertStringContainsString($tech->name, $flat);
        $this->assertStringContainsString('pending', $flat);
        $this->assertStringContainsString('completed', $flat);
        foreach (['ast_maintenances', 'maintenance_code\'', 'assigned_to', 'IN_PROGRESS', 'asset_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // "open" merges pending + in progress, excludes completed
        $res = ToolCatalog::execute('list_asset_maintenances', ['status' => 'open'], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('MNT-0001', $flat);
        $this->assertStringNotContainsString('MNT-0002', $flat);

        // "in progress" maps to the backend code
        $res = ToolCatalog::execute('list_asset_maintenances', ['status' => 'completed'], $actor);
        $this->assertStringContainsString('MNT-0002', json_encode($res));

        $res = ToolCatalog::execute('list_asset_maintenances', ['status' => 'bogus'], $actor);
        $this->assertStringContainsString('Unknown maintenance state', $res['summary']);
    }

    public function test_categories_and_settings(): void
    {
        [$actor] = $this->context();
        $this->category('Vehicles');
        $it = $this->category('IT Equipment');
        $this->asset(['name' => 'Van', 'category_id' => $it->id]);

        $res = ToolCatalog::execute('list_asset_categories', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('Vehicles', $flat);
        $this->assertStringContainsString('IT Equipment', $flat);
        foreach (['ast_categories', 'assets_count', 'category_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        $res = ToolCatalog::execute('asset_settings', [], $actor);
        $flat = json_encode($res);
        $this->assertStringContainsString('AST', $flat);          // asset prefix
        $this->assertStringContainsString('code prefixes', $flat);
        foreach (['ast_settings', 'notify_recipients', 'expense_category_id', 'create_expense_on_completion'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }
    }

    public function test_permission_matrix(): void
    {
        [, $company] = $this->context();
        $this->asset();
        $holder = $this->scopedUser($company, ['asset.view']);

        foreach (['list_assets', 'list_asset_allocations', 'list_revoked_allocations',
                  'list_asset_maintenances', 'list_asset_categories'] as $tool) {
            $res = ToolCatalog::execute($tool, [], $holder);
            $this->assertArrayNotHasKey('error', $res, "{$tool}: " . json_encode($res));
        }

        // asset.view is NOT enough for settings — asset.manage required
        $res = ToolCatalog::execute('asset_settings', [], $holder);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // unrelated grant sees nothing
        $outsider = $this->scopedUser($company, ['sales.view']);
        foreach (['list_assets', 'list_asset_allocations', 'list_asset_maintenances'] as $tool) {
            $res = ToolCatalog::execute($tool, [], $outsider);
            $this->assertTrue(isset($res['error']) || isset($res['summary']), json_encode($res));
            $this->assertArrayNotHasKey('table', $res, "{$tool} leaked a table to an unscoped user");
        }
    }

    // ------------------------------------------------------------------
    // Custody writes
    // ------------------------------------------------------------------

    public function test_allocate_asset_previews_then_hands_over(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset(['quantity' => 2]);
        $holder = $this->scopedUser($company, ['asset.view']);
        $allocator = $this->scopedUser($company, ['asset.allocate']);

        $preview = ToolCatalog::execute('allocate_asset', [
            'asset' => 'AST-0001', 'receiver' => $holder->name, 'quantity' => 1, 'reason' => 'field work',
        ], $allocator);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('field work', $preview['summary']);
        $this->assertStringContainsString('1 unit(s) stay in the pool', $preview['summary']);
        $this->assertSame(0, AssetAllocation::count()); // preview hands over nothing

        $res = ToolCatalog::execute('allocate_asset', [
            'asset' => 'AST-0001', 'receiver' => $holder->name, 'quantity' => 1,
            'reason' => 'field work', 'confirm_token' => $preview['data']['confirm_token'],
        ], $allocator);
        $this->assertStringContainsString('ALLC-0001', $res['summary']);
        $this->assertStringContainsString('remain in the pool', $res['summary']);

        $al = AssetAllocation::first();
        $this->assertSame('active', $al->status);
        $this->assertSame($holder->id, $al->receiver_id);
        $this->assertSame('field work', $al->reason);
        $this->assertSame(Asset::STATUS_UNALLOCATED, $a->fresh()->status); // partial stays free

        // hand over the last unit → asset reads out on loan
        $preview2 = ToolCatalog::execute('allocate_asset', [
            'asset' => 'AST-0001', 'receiver' => $holder->name, 'quantity' => 1,
        ], $allocator);
        $this->assertStringContainsString('every unit', $preview2['summary']);
        ToolCatalog::execute('allocate_asset', [
            'asset' => 'AST-0001', 'receiver' => $holder->name, 'quantity' => 1,
            'confirm_token' => $preview2['data']['confirm_token'],
        ], $allocator);
        $this->assertSame(Asset::STATUS_ALLOCATED, $a->fresh()->status);
    }

    public function test_allocate_asset_guards(): void
    {
        [, $company] = $this->context();
        $a = $this->asset(['quantity' => 1]);
        $holder = $this->scopedUser($company, ['asset.view']);
        $allocator = $this->scopedUser($company, ['asset.allocate']);

        // not allocatable
        $no = $this->asset(['asset_code' => 'AST-NO', 'is_allocatable' => false]);
        $res = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-NO', 'receiver' => $holder->name], $allocator);
        $this->assertStringContainsString('not allocatable', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // in maintenance
        $a->update(['status' => Asset::STATUS_MAINTENANCE]);
        $res = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-0001', 'receiver' => $holder->name], $allocator);
        $this->assertStringContainsString('in maintenance', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $a->update(['status' => Asset::STATUS_UNALLOCATED]);

        // more than free
        $res = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-0001', 'receiver' => $holder->name, 'quantity' => 5], $allocator);
        $this->assertStringContainsString('Only 1 unit(s)', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // missing receiver + foreign receiver
        $res = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-0001'], $allocator);
        $this->assertStringContainsString('Who receives it', $res['summary']);
        $res = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-0001', 'receiver' => 'zzz-nobody'], $allocator);
        $this->assertStringContainsString('No user matching', $res['summary']);

        // wrong token re-previews, no write
        $preview = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-0001', 'receiver' => $holder->name], $allocator);
        $res = ToolCatalog::execute('allocate_asset', [
            'asset' => 'AST-0001', 'receiver' => $holder->name, 'confirm_token' => 'bogus-token',
        ], $allocator);
        $this->assertTrue($res['data']['token_rejected']);
        $this->assertSame(0, AssetAllocation::count());
    }

    public function test_revoke_allocation_previews_then_returns(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset(['quantity' => 1]);
        $holder = $this->scopedUser($company, ['asset.view']);
        $allocator = $this->scopedUser($company, ['asset.allocate']);
        $al = $this->allocation($a, $holder);
        $a->update(['status' => Asset::STATUS_ALLOCATED]);

        // by asset + holder
        $preview = ToolCatalog::execute('revoke_asset_allocation', [
            'asset' => 'AST-0001', 'holder' => $holder->name, 'reason' => 'returned scratched',
        ], $allocator);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('return history', $preview['summary']);
        $this->assertSame('active', $al->fresh()->status); // nothing logged yet

        $res = ToolCatalog::execute('revoke_asset_allocation', [
            'asset' => 'AST-0001', 'holder' => $holder->name, 'reason' => 'returned scratched',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $allocator);
        $this->assertStringContainsString('RVK-0001', $res['summary']);
        $this->assertStringContainsString('back in the pool', $res['summary']);

        $fresh = $al->fresh();
        $this->assertSame('revoked', $fresh->status);
        $this->assertSame('returned scratched', $fresh->revoke_reason);
        $this->assertSame($actor->id, $fresh->revoked_by);
        $this->assertSame(Asset::STATUS_UNALLOCATED, $a->fresh()->status);

        // already returned — refused in English
        $res = ToolCatalog::execute('revoke_asset_allocation', ['allocation' => 'ALC-0001'], $allocator);
        $this->assertStringContainsString('already returned', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // by code
        $al2 = $this->allocation($a, $holder, ['allocation_code' => 'ALC-0099']);
        $preview = ToolCatalog::execute('revoke_asset_allocation', ['allocation' => 'ALC-0099'], $allocator);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $res = ToolCatalog::execute('revoke_asset_allocation', [
            'allocation' => 'ALC-0099', 'confirm_token' => $preview['data']['confirm_token'],
        ], $allocator);
        $this->assertStringContainsString('RVK-0002', $res['summary']);
    }

    public function test_custody_permission_matrix(): void
    {
        [, $company] = $this->context();
        $a = $this->asset(['quantity' => 1]);
        $holder = $this->scopedUser($company, ['asset.view']);
        $this->allocation($a, $holder);

        // asset.view reads but cannot move custody
        $res = ToolCatalog::execute('allocate_asset', ['asset' => 'AST-0001', 'receiver' => $holder->name], $holder);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $res = ToolCatalog::execute('revoke_asset_allocation', ['allocation' => 'ALC-0001'], $holder);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // unrelated grant — nothing
        $outsider = $this->scopedUser($company, ['sales.view']);
        foreach (['allocate_asset', 'revoke_asset_allocation'] as $tool) {
            $res = ToolCatalog::execute($tool, ['asset' => 'AST-0001', 'receiver' => $holder->name, 'allocation' => 'ALC-0001'], $outsider);
            $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? [], "{$tool} previewed for an unscoped user");
        }
        $this->assertSame('active', AssetAllocation::first()->status);
    }

    // ------------------------------------------------------------------
    // Maintenance writes
    // ------------------------------------------------------------------

    public function test_send_to_maintenance_locks_asset(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset();
        $tech = $this->scopedUser($company, ['asset.view']);
        $maint = $this->scopedUser($company, ['asset.maintenance']);

        $preview = ToolCatalog::execute('send_asset_to_maintenance', [
            'asset' => 'AST-0001', 'assigned_to' => $tech->name, 'details' => 'lamp flickering',
        ], $maint);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('locks', $preview['summary']);
        $this->assertStringContainsString($tech->name, $preview['summary']);
        $this->assertSame(0, AssetMaintenance::count()); // preview sends nothing

        $res = ToolCatalog::execute('send_asset_to_maintenance', [
            'asset' => 'AST-0001', 'assigned_to' => $tech->name, 'details' => 'lamp flickering',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $maint);
        $this->assertStringContainsString('MNT-0001', $res['summary']);
        $this->assertStringContainsString('locked', $res['summary']);

        $m = AssetMaintenance::first();
        $this->assertSame($tech->id, $m->assigned_to);
        $this->assertSame('lamp flickering', $m->details);
        $this->assertSame(Asset::STATUS_MAINTENANCE, $a->fresh()->status);

        // already in service — refused
        $res = ToolCatalog::execute('send_asset_to_maintenance', ['asset' => 'AST-0001'], $maint);
        $this->assertStringContainsString('already in service', $res['summary']);
        $this->assertStringContainsString('MNT-0001', $res['summary']);

        // allocated — refused, told to return first
        $b = $this->asset(['asset_code' => 'AST-0002', 'name' => 'Drill']);
        $this->allocation($b, $tech);
        $b->update(['status' => Asset::STATUS_ALLOCATED]);
        $res = ToolCatalog::execute('send_asset_to_maintenance', ['asset' => 'AST-0002'], $maint);
        $this->assertStringContainsString('out on loan', $res['summary']);
        $this->assertStringContainsString('return first', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
    }

    public function test_update_and_complete_maintenance(): void
    {
        [$actor, $company] = $this->context();
        $a = $this->asset();
        $maint = $this->scopedUser($company, ['asset.maintenance']);
        $m = $this->maintenance($a);
        $a->update(['status' => Asset::STATUS_MAINTENANCE]);

        // update: note + cost + in progress
        $preview = ToolCatalog::execute('update_asset_maintenance', [
            'maintenance' => 'MNT-0001', 'note' => 'lamp replaced', 'cost' => 1500, 'status' => 'in progress',
        ], $maint);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('work note', $preview['summary']);
        $this->assertSame('pending', $m->fresh()->status); // nothing yet

        $res = ToolCatalog::execute('update_asset_maintenance', [
            'maintenance' => 'MNT-0001', 'note' => 'lamp replaced', 'cost' => 1500,
            'status' => 'in progress', 'confirm_token' => $preview['data']['confirm_token'],
        ], $maint);
        $this->assertStringContainsString('in progress', $res['summary']);
        $fresh = $m->fresh();
        $this->assertSame('lamp replaced', $fresh->maintenance_note);
        $this->assertSame(1500.0, (float) $fresh->cost);

        // resolve by asset → its open job; bogus status refused
        $res = ToolCatalog::execute('update_asset_maintenance', ['asset' => 'AST-0001', 'status' => 'bogus'], $maint);
        $this->assertStringContainsString('Unknown state', $res['summary']);

        // complete — the one-click path
        $preview = ToolCatalog::execute('complete_asset_maintenance', ['asset' => 'AST-0001'], $maint);
        $this->assertStringContainsString('returns to the pool', $preview['summary']);
        $this->assertStringNotContainsString('REAL MONEY', $preview['summary']); // expense toggle off

        $res = ToolCatalog::execute('complete_asset_maintenance', [
            'asset' => 'AST-0001', 'confirm_token' => $preview['data']['confirm_token'],
        ], $maint);
        $this->assertStringContainsString('back in the pool', $res['summary']);
        $this->assertSame(Asset::STATUS_UNALLOCATED, $a->fresh()->status);
        $this->assertSame('completed', $m->fresh()->status);
        $this->assertNotNull($m->fresh()->completion_date);

        // already completed — refused
        $res = ToolCatalog::execute('complete_asset_maintenance', ['maintenance' => 'MNT-0001'], $maint);
        $this->assertStringContainsString('already completed', $res['summary']);
    }

    public function test_completion_books_expense_when_enabled(): void
    {
        [$actor, $company] = $this->context();
        \Modules\Assets\Models\AssetSetting::set('create_expense_on_completion', '1', $company->id);
        $a = $this->asset();
        $maint = $this->scopedUser($company, ['asset.maintenance']);
        $m = $this->maintenance($a, ['cost' => 2500]);
        $a->update(['status' => Asset::STATUS_MAINTENANCE]);

        // the preview MUST flag the money side-effect
        $preview = ToolCatalog::execute('complete_asset_maintenance', ['maintenance' => 'MNT-0001'], $maint);
        $this->assertStringContainsString('REAL MONEY', $preview['summary']);
        $this->assertStringContainsString('2,500', $preview['summary']);
        $this->assertStringContainsString('Repair & Maintenance', $preview['summary']);

        $res = ToolCatalog::execute('complete_asset_maintenance', [
            'maintenance' => 'MNT-0001', 'confirm_token' => $preview['data']['confirm_token'],
        ], $maint);
        $this->assertStringContainsString('booked as an expense', $res['summary']);

        $fresh = $m->fresh();
        $this->assertNotNull($fresh->expense_id);
        $expense = \App\Models\POSbot\Expense::find($fresh->expense_id);
        $this->assertSame(2500.0, (float) $expense->amount);
        $this->assertSame('Repair & Maintenance', $expense->category);
    }

    public function test_maintenance_permission_matrix(): void
    {
        [, $company] = $this->context();
        $a = $this->asset();
        $viewer = $this->scopedUser($company, ['asset.view']);
        $this->maintenance($a);

        // asset.view reads the log but cannot work the jobs
        foreach ([
            'send_asset_to_maintenance' => ['asset' => 'AST-0001'],
            'update_asset_maintenance' => ['maintenance' => 'MNT-0001', 'cost' => 10],
            'complete_asset_maintenance' => ['maintenance' => 'MNT-0001'],
        ] as $tool => $args) {
            $res = ToolCatalog::execute($tool, $args, $viewer);
            $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? [], "{$tool} previewed for asset.view");
        }
        $this->assertSame('pending', AssetMaintenance::first()->status);
    }

    // ------------------------------------------------------------------
    // Register + admin writes
    // ------------------------------------------------------------------

    public function test_create_update_delete_asset(): void
    {
        [$actor, $company] = $this->context();
        $this->category();
        $creator = $this->scopedUser($company, ['asset.create', 'asset.edit', 'asset.delete']);

        // create — full form, code auto-generated
        $preview = ToolCatalog::execute('create_asset', [
            'name' => 'Backup Generator', 'category' => 'IT Equipment', 'quantity' => 2,
            'purchase_price' => 90000, 'serial' => 'GEN-77', 'warranty' => now()->addYear()->toDateString(),
        ], $creator);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('code auto-generated', $preview['summary']);
        $this->assertSame(0, Asset::count());

        $res = ToolCatalog::execute('create_asset', [
            'name' => 'Backup Generator', 'category' => 'IT Equipment', 'quantity' => 2,
            'purchase_price' => 90000, 'serial' => 'GEN-77', 'warranty' => now()->addYear()->toDateString(),
            'confirm_token' => $preview['data']['confirm_token'],
        ], $creator);
        $this->assertStringContainsString('AST-0001', $res['summary']);
        $asset = Asset::first();
        $this->assertSame('Backup Generator', $asset->name);
        $this->assertSame(Asset::STATUS_UNALLOCATED, $asset->status);
        $this->assertSame(2, $asset->quantity);

        // missing category refused before a token
        $res = ToolCatalog::execute('create_asset', ['name' => 'X', 'category' => 'nope'], $creator);
        $this->assertStringContainsString('No asset category', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // update — merge rename + price
        $preview = ToolCatalog::execute('update_asset', [
            'asset' => 'AST-0001', 'name' => 'Standby Generator', 'purchase_price' => 95000,
        ], $creator);
        $this->assertStringContainsString('rename to', $preview['summary']);
        $res = ToolCatalog::execute('update_asset', [
            'asset' => 'AST-0001', 'name' => 'Standby Generator', 'purchase_price' => 95000,
            'confirm_token' => $preview['data']['confirm_token'],
        ], $creator);
        $fresh = $asset->fresh();
        $this->assertSame('Standby Generator', $fresh->name);
        $this->assertSame(95000.0, (float) $fresh->purchase_price);
        $this->assertSame('GEN-77', $fresh->serial_number); // untouched fields survive

        // delete blocked while on loan
        $holder = $this->scopedUser($company, ['asset.view']);
        $this->allocation($asset, $holder, ['allocated_qty' => 2]);
        $asset->update(['status' => Asset::STATUS_ALLOCATED]);
        $res = ToolCatalog::execute('delete_asset', ['asset' => 'AST-0001'], $creator);
        $this->assertStringContainsString('cannot be deleted', $res['summary']);
        $this->assertStringContainsString('out on loan', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // back in the pool → delete works
        AssetAllocation::query()->update(['status' => 'revoked']);
        $asset->update(['status' => Asset::STATUS_UNALLOCATED]);
        $preview = ToolCatalog::execute('delete_asset', ['asset' => 'AST-0001'], $creator);
        $this->assertStringContainsString('leaves the register', $preview['summary']);
        ToolCatalog::execute('delete_asset', [
            'asset' => 'AST-0001', 'confirm_token' => $preview['data']['confirm_token'],
        ], $creator);
        $this->assertSame(0, Asset::count());
    }

    public function test_category_crud_lifecycle(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['asset.manage']);

        // create
        $preview = ToolCatalog::execute('create_asset_category', ['name' => 'Furniture', 'description' => 'desks & chairs'], $manager);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertSame(0, AssetCategory::count());
        ToolCatalog::execute('create_asset_category', [
            'name' => 'Furniture', 'description' => 'desks & chairs',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $manager);
        $this->assertSame(1, AssetCategory::count());

        // duplicate refused before a token
        $res = ToolCatalog::execute('create_asset_category', ['name' => 'Furniture'], $manager);
        $this->assertStringContainsString('already exists', $res['summary']);

        // rename
        $preview = ToolCatalog::execute('update_asset_category', ['category' => 'Furniture', 'name' => 'Office Furniture'], $manager);
        ToolCatalog::execute('update_asset_category', [
            'category' => 'Furniture', 'name' => 'Office Furniture',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $manager);
        $this->assertSame('Office Furniture', AssetCategory::first()->name);

        // in-use delete refused
        $this->asset(['category_id' => AssetCategory::first()->id]);
        $res = ToolCatalog::execute('delete_asset_category', ['category' => 'Office Furniture'], $manager);
        $this->assertStringContainsString('has 1 asset(s)', $res['summary']);
        $this->assertStringContainsString('reassign', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // empty → delete works
        Asset::query()->delete();
        $preview = ToolCatalog::execute('delete_asset_category', ['category' => 'Office Furniture'], $manager);
        ToolCatalog::execute('delete_asset_category', [
            'category' => 'Office Furniture', 'confirm_token' => $preview['data']['confirm_token'],
        ], $manager);
        $this->assertSame(0, AssetCategory::count());
    }

    public function test_update_asset_settings(): void
    {
        [$actor, $company] = $this->context();
        $manager = $this->scopedUser($company, ['asset.manage']);
        $watcher = $this->scopedUser($company, ['asset.view']);

        $preview = ToolCatalog::execute('update_asset_settings', [
            'asset_prefix' => 'EQP', 'auto_expense' => true,
            'expense_category' => 'Repair & Maintenance', 'notify_recipients' => [$watcher->name],
        ], $manager);
        $this->assertStringContainsString('PREVIEW ONLY', $preview['summary']);
        $this->assertStringContainsString('EQP', $preview['summary']);
        // preview writes nothing — the seeded default is still in place
        $this->assertSame('AST', \Modules\Assets\Models\AssetSetting::get('asset_prefix', null, $company->id));

        $res = ToolCatalog::execute('update_asset_settings', [
            'asset_prefix' => 'EQP', 'auto_expense' => true,
            'expense_category' => 'Repair & Maintenance', 'notify_recipients' => [$watcher->name],
            'confirm_token' => $preview['data']['confirm_token'],
        ], $manager);
        $this->assertStringContainsString('saved', $res['summary']);
        $this->assertSame('EQP', \Modules\Assets\Models\AssetSetting::get('asset_prefix', null, $company->id));
        $this->assertTrue(\Modules\Assets\Models\AssetSetting::getBool('create_expense_on_completion', false, $company->id));
        $this->assertSame([$watcher->id], \Modules\Assets\Models\AssetSetting::getArray('notify_recipients', [], $company->id));

        // bogus category refused before a token
        $res = ToolCatalog::execute('update_asset_settings', ['expense_category' => 'no such'], $manager);
        $this->assertStringContainsString('No active expense category', $res['summary']);
    }

    public function test_register_permission_matrix(): void
    {
        [, $company] = $this->context();
        $this->category();
        $creator = $this->scopedUser($company, ['asset.create']);
        $editor = $this->scopedUser($company, ['asset.edit']);
        $deleter = $this->scopedUser($company, ['asset.delete']);

        // each grant is separate — a creator cannot edit or delete
        $res = ToolCatalog::execute('update_asset', ['asset' => 'x', 'name' => 'y'], $creator);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $res = ToolCatalog::execute('delete_asset', ['asset' => 'x'], $creator);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // an editor cannot create or manage
        $res = ToolCatalog::execute('create_asset', ['name' => 'x', 'category' => 'IT Equipment'], $editor);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $res = ToolCatalog::execute('update_asset_settings', ['asset_prefix' => 'X'], $editor);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        // asset.view alone gets nothing
        $viewer = $this->scopedUser($company, ['asset.view']);
        foreach (['create_asset', 'update_asset', 'delete_asset', 'create_asset_category', 'update_asset_settings'] as $tool) {
            $res = ToolCatalog::execute($tool, ['asset' => 'x', 'category' => 'x', 'name' => 'x'], $viewer);
            $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? [], "{$tool} previewed for asset.view");
        }
        $this->assertSame(0, Asset::count());
        $this->assertSame(1, AssetCategory::count());
    }
}
