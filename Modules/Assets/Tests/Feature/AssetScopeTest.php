<?php

namespace Modules\Assets\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assets\Database\Seeders\AssetsSeeder;
use Modules\Assets\Models\Asset;
use Modules\Assets\Models\AssetAllocation;
use Modules\Assets\Models\AssetCategory;
use Modules\Assets\Models\AssetMaintenance;
use Modules\Assets\Models\AssetSetting;
use Tests\TestCase;

/**
 * AS1–AS3 — company-level (NULL-branch) asset rows are shared records;
 * mutating them is company-level authority, and meta/settings never
 * widen a restricted viewer's slice.
 */
class AssetScopeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Branch $branchA;
    private Branch $branchB;
    private AssetCategory $category;
    private User $creator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = User::factory()->create();
        $this->company = Company::create([
            'name' => 'Co', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        $this->branchA = Branch::create(['company_id' => $this->company->id, 'name' => 'A', 'is_active' => true]);
        $this->branchB = Branch::create(['company_id' => $this->company->id, 'name' => 'B', 'is_active' => true]);

        AssetsSeeder::seedPermissions();
        AssetsSeeder::seedForCompany($this->company->id);
        Session::put('current_company_id', $this->company->id);

        $this->category = AssetCategory::create([
            'company_id' => $this->company->id, 'name' => 'IT', 'created_by' => $this->creator->id,
        ]);
    }

    private function userWith(array $codes, bool $restricted = false): User
    {
        $role = Role::create([
            'name' => 'AM ' . uniqid(),
            'code' => 'am_' . uniqid(),
            'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        $role->permissions()->syncWithoutDetaching(Permission::whereIn('code', $codes)->pluck('id'));

        $user = User::factory()->create(['role' => $role->code]);
        if ($restricted) {
            $user->branches()->attach($this->branchA->id);
        } else {
            $user->companies()->attach($this->company->id);
        }

        return $user;
    }

    private function asset(array $attrs = []): Asset
    {
        return Asset::create(array_merge([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'asset_code' => 'AST-' . uniqid(),
            'name' => 'Laptop',
            'category_id' => $this->category->id,
            'quantity' => 1,
            'status' => Asset::STATUS_UNALLOCATED,
            'created_by' => $this->creator->id,
        ], $attrs));
    }

    private function acting(User $user, ?int $branchPin = null)
    {
        return $this->actingAs($user)->withSession([
            'current_company_id' => $this->company->id,
            'current_branch_id' => $branchPin,
        ]);
    }

    // ── AS1: NULL-branch writes are company-level ────────────────────

    public function test_restricted_cannot_create_company_level_asset(): void
    {
        $u = $this->userWith(['asset.create', 'asset.view'], restricted: true);

        $this->acting($u, $this->branchA->id)
            ->postJson('asset/api/assets', [
                'name' => 'Shared Laptop',
                'category_id' => $this->category->id,
                'quantity' => 1,
                'branch_id' => null,
            ])->assertForbidden();
    }

    public function test_restricted_creates_own_branch_asset(): void
    {
        $u = $this->userWith(['asset.create', 'asset.view'], restricted: true);

        $this->acting($u, $this->branchA->id)
            ->postJson('asset/api/assets', [
                'name' => 'Branch Laptop',
                'category_id' => $this->category->id,
                'quantity' => 1,
                'branch_id' => $this->branchA->id,
            ])->assertCreated();

        $this->assertSame($this->branchA->id, Asset::latest('id')->first()->branch_id);
    }

    public function test_restricted_cannot_edit_shared_asset(): void
    {
        $u = $this->userWith(['asset.edit'], restricted: true);
        $asset = $this->asset(['branch_id' => null]); // shared company row

        $this->acting($u, $this->branchA->id)
            ->putJson("asset/api/assets/{$asset->id}", [
                'name' => 'Renamed',
                'category_id' => $this->category->id,
                'quantity' => 1,
                'branch_id' => $this->branchA->id, // trying to claim it too
            ])->assertForbidden();

        $this->assertSame('Laptop', $asset->fresh()->name);
        $this->assertNull($asset->fresh()->branch_id);
    }

    public function test_restricted_cannot_delete_or_allocate_shared_asset(): void
    {
        $u = $this->userWith(['asset.delete', 'asset.allocate'], restricted: true);
        $asset = $this->asset(['branch_id' => null]);

        $this->acting($u, $this->branchA->id)
            ->deleteJson("asset/api/assets/{$asset->id}")
            ->assertForbidden();

        $this->acting($u, $this->branchA->id)
            ->postJson("asset/api/assets/{$asset->id}/allocate", [
                'receiver_id' => $u->id,
                'allocated_qty' => 1,
                'allocated_date' => '2026-01-01',
            ])->assertForbidden();

        $this->assertSame(0, AssetAllocation::count());
    }

    public function test_restricted_cannot_manage_shared_maintenance_or_revoke(): void
    {
        $u = $this->userWith(['asset.maintenance', 'asset.allocate'], restricted: true);
        $asset = $this->asset(['branch_id' => null]);

        $maint = AssetMaintenance::create([
            'company_id' => $this->company->id,
            'branch_id' => null,
            'maintenance_code' => 'MNT-1',
            'asset_id' => $asset->id,
            'status' => 'pending',
            'created_by' => $this->creator->id,
        ]);
        $alloc = AssetAllocation::create([
            'company_id' => $this->company->id,
            'branch_id' => null,
            'allocation_code' => 'ALLC-1',
            'asset_id' => $asset->id,
            'receiver_id' => $u->id,
            'allocated_qty' => 1,
            'allocated_date' => '2026-01-01',
            'status' => 'active',
            'created_by' => $this->creator->id,
        ]);

        $this->acting($u, $this->branchA->id)
            ->postJson("asset/api/maintenances/{$maint->id}/complete")
            ->assertForbidden();

        $this->acting($u, $this->branchA->id)
            ->postJson("asset/api/allocations/{$alloc->id}/revoke", [
                'revoked_date' => '2026-02-01',
            ])->assertForbidden();
    }

    public function test_unrestricted_manages_company_level_asset(): void
    {
        $u = $this->userWith(['asset.edit']);
        $asset = $this->asset(['branch_id' => null]);

        $this->acting($u)
            ->putJson("asset/api/assets/{$asset->id}", [
                'name' => 'Company Laptop',
                'category_id' => $this->category->id,
                'quantity' => 1,
                'branch_id' => null,
            ])->assertOk();

        $this->assertSame('Company Laptop', $asset->fresh()->name);
    }

    // ── AS2: settings are company-level config ───────────────────────

    public function test_restricted_cannot_update_asset_settings(): void
    {
        $u = $this->userWith(['asset.manage'], restricted: true);

        $this->acting($u, $this->branchA->id)
            ->putJson('asset/api/settings', [
                'create_expense_on_completion' => true,
            ])->assertForbidden();
    }

    public function test_unrestricted_updates_asset_settings(): void
    {
        $u = $this->userWith(['asset.manage']);

        $this->acting($u)
            ->putJson('asset/api/settings', [
                'create_expense_on_completion' => true,
            ])->assertOk();

        $this->assertTrue(AssetSetting::getBool('create_expense_on_completion', false, $this->company->id));
    }

    // ── AS3: meta follows real access, not the role string ───────────

    public function test_meta_hides_foreign_branches_from_restricted(): void
    {
        // Even a user carrying the 'admin' code must not bypass the slice —
        // only actual company membership widens the branch list.
        $adminRole = Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        $u = User::factory()->create(['role' => 'admin']);
        $u->branches()->attach($this->branchA->id); // branch-only "admin"

        $res = $this->acting($u, $this->branchA->id)
            ->getJson('asset/api/meta')
            ->assertOk();

        $ids = collect($res->json('data.branches'))->pluck('id');
        $this->assertTrue($ids->contains($this->branchA->id));
        $this->assertFalse($ids->contains($this->branchB->id));
    }
}
