<?php

namespace Modules\Assets\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Expense;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Session;
use Modules\Assets\Database\Seeders\AssetsSeeder;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetAllocation;
use Modules\Assets\Models\AssetCategory;
use Modules\Assets\Models\AssetMaintenance;
use Modules\Assets\Models\AssetSetting;
use Modules\Assets\Services\AssetService;
use Tests\TestCase;

class AssetModuleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Company $company;
    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $this->admin->companies()->attach($this->company);
        $this->branch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'HQ',
            'is_active' => true,
            'is_head_office' => true,
        ]);

        Session::put('current_company_id', $this->company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin']);
        AssetsSeeder::seedPermissions();
        AssetsSeeder::seedForCompany($this->company->id);
    }

    private function service(): AssetService
    {
        return app(AssetService::class);
    }

    private function makeAsset(array $attrs = []): Asset
    {
        return Asset::create(array_merge([
            'branch_id' => $this->branch->id,
            'asset_code' => 'AST-0001',
            'name' => 'Test Laptop',
            'category_id' => AssetCategory::create([
                'branch_id' => null, 'name' => 'IT '.uniqid(), 'created_by' => $this->admin->id,
            ])->id,
            'quantity' => 1,
            'created_by' => $this->admin->id,
        ], $attrs));
    }

    public function test_seeder_creates_permissions_and_defaults(): void
    {
        $this->assertDatabaseHas('permissions', ['code' => 'asset.view']);
        $this->assertDatabaseHas('permissions', ['code' => 'asset.allocate']);
        $this->assertDatabaseHas('permissions', ['code' => 'asset.maintenance']);

        $this->assertSame('AST', AssetSetting::get('asset_prefix', null, $this->company->id));
        $this->assertDatabaseHas('expense_categories', [
            'company_id' => $this->company->id,
            'name' => 'Repair & Maintenance',
        ]);
    }

    public function test_code_generation_uses_prefixes(): void
    {
        $this->assertSame('AST-0001', $this->service()->generateCode('asset'));
        $this->assertSame('ALLC-0001', $this->service()->generateCode('allocation'));
        $this->assertSame('RVK-0001', $this->service()->generateCode('revocation'));
        $this->assertSame('MNT-0001', $this->service()->generateCode('maintenance'));

        $this->makeAsset();
        $this->assertSame('AST-0002', $this->service()->generateCode('asset'));
    }

    public function test_allocate_and_revoke_cycle(): void
    {
        $asset = $this->makeAsset();
        $receiver = User::factory()->create();

        $allocation = $this->service()->allocate($asset, $receiver->id, 1, '2026-09-23', 'New hire', $this->admin->id);

        $this->assertSame('active', $allocation->status);
        $this->assertStringStartsWith('ALLC-', $allocation->allocation_code);
        $this->assertSame('allocated', $asset->refresh()->status);

        $this->service()->revoke($allocation, 'Resigned', '2026-09-24', $this->admin->id);

        $this->assertSame('revoked', $allocation->refresh()->status);
        $this->assertStringStartsWith('RVK-', $allocation->revoke_code);
        $this->assertSame('unallocated', $asset->refresh()->status);
    }

    public function test_partial_allocation_keeps_asset_unallocated(): void
    {
        $asset = $this->makeAsset(['quantity' => 3]);
        $receiver = User::factory()->create();

        $this->service()->allocate($asset, $receiver->id, 1, '2026-09-23', null, $this->admin->id);

        $this->assertSame('unallocated', $asset->refresh()->status);
        $this->assertSame(2, $asset->availableQuantity());
    }

    public function test_maintenance_cycle_and_expense_coupling(): void
    {
        Notification::fake();
        AssetSetting::set('create_expense_on_completion', true, $this->company->id);
        AssetSetting::set('expense_category_id',
            \App\Models\POSbot\ExpenseCategory::withoutGlobalScopes()
                ->where('company_id', $this->company->id)->value('id'),
            $this->company->id);

        $asset = $this->makeAsset();
        $tech = User::factory()->create();

        $m = $this->service()->sendToMaintenance($asset, [
            'assigned_to' => $tech->id,
            'details' => 'Screen flicker',
            'start_date' => '2026-09-23',
        ], $this->admin->id);

        $this->assertSame('maintenance', $asset->refresh()->status);
        $this->assertStringStartsWith('MNT-', $m->maintenance_code);
        Notification::assertSentTo($tech, \Modules\Assets\Notifications\AssetAssignedForMaintenanceNotification::class);

        $m->update(['cost' => 150.00]);
        $this->service()->completeMaintenance($m);

        $this->assertSame('completed', $m->refresh()->status);
        $this->assertSame('unallocated', $asset->refresh()->status);
        $this->assertNotNull($m->expense_id);
        $this->assertDatabaseHas('expenses', [
            'id' => $m->expense_id,
            'company_id' => $this->company->id,
            'amount' => 150.00,
        ]);
    }

    public function test_cannot_allocate_maintenance_asset(): void
    {
        $asset = $this->makeAsset();
        $this->service()->sendToMaintenance($asset, [], $this->admin->id);

        $this->expectException(\DomainException::class);
        $this->service()->allocate($asset->refresh(), User::factory()->create()->id, 1, '2026-09-23', null, null);
    }

    public function test_routes_require_auth_and_permission(): void
    {
        $this->getJson('asset/api/assets')->assertStatus(401);

        $this->actingAs($this->admin)->getJson('asset/api/assets')->assertOk();
        $this->actingAs($this->admin)->getJson('asset/api/meta')->assertOk();

        $plain = User::factory()->create(['role' => 'staff']);
        $this->actingAs($plain)->getJson('asset/api/assets')->assertStatus(403);
        $this->actingAs($plain)->postJson('asset/api/assets', [])->assertStatus(403);
    }

    public function test_asset_can_be_company_wide_without_branch(): void
    {
        $this->actingAs($this->admin)
            ->postJson('asset/api/assets', [
                'name' => 'Company Server',
                'category_id' => AssetCategory::create([
                    'branch_id' => null, 'name' => 'Infra '.uniqid(), 'created_by' => $this->admin->id,
                ])->id,
                'quantity' => 1,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('ast_assets', ['name' => 'Company Server', 'branch_id' => null]);
        $this->assertSame(1, Asset::whereNull('branch_id')->count());
    }

    public function test_company_scoping_isolates_assets(): void
    {
        $this->makeAsset();

        $otherCompany = Company::create([
            'name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $otherCompany->id);

        $this->assertSame(0, Asset::count());

        Session::put('current_company_id', $this->company->id);
        $this->assertSame(1, Asset::count());
    }
}
