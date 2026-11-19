<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantRoleToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Accounts', 'is_active' => true, 'default_currency_code' => 'USD']);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function role(string $code, array $permissions = [], ?int $companyId = null): Role
    {
        $role = Role::create(['name' => ucfirst($code), 'code' => $code, 'status' => 'active', 'company_id' => $companyId]);
        foreach ($permissions as $permCode) {
            $perm = Permission::firstOrCreate(['code' => $permCode], ['name' => $permCode, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        return $role;
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_roles_catalog_is_tenant_scoped_and_veils_reserved_codes(): void
    {
        [$actor, $company] = $this->context();
        $platform = $this->role('shared-template', ['backup.download']); // reserved code inside a platform role
        $own = $this->role('clerk', ['products.view'], $company->id);
        $other = Company::create(['name' => 'Other', 'is_active' => true]);
        $foreign = $this->role('foreign-role', [], $other->id);

        $search = ToolCatalog::execute('roles_search', [], $actor);
        $names = collect($search['table']['rows'])->pluck('code');
        $this->assertContains('clerk', $names);
        $this->assertContains('shared-template', $names);
        $this->assertNotContains('foreign-role', $names);
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_role', ['role_id' => $foreign->id], $actor));

        $detail = ToolCatalog::execute('get_role', ['role_id' => $platform->id], $actor);
        $codes = collect($detail['data']['permissions'])->pluck('code');
        $this->assertNotContains('backup.download', $codes); // veiled from tenant viewers
        $this->assertFalse($detail['data']['writable_by_you']); // platform role
        $ownDetail = ToolCatalog::execute('get_role', ['role_id' => $own->id], $actor);
        $this->assertTrue($ownDetail['data']['writable_by_you']);
    }

    public function test_create_update_delete_role_flow_with_confirmation(): void
    {
        [$actor, $company] = $this->context();
        $preview = ToolCatalog::execute('create_role', ['name' => 'Branch Clerk', 'code' => 'branch_clerk'], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data']);
        $this->assertDatabaseMissing('roles', ['code' => 'branch_clerk']);
        $done = ToolCatalog::execute('create_role', ['name' => 'Branch Clerk', 'code' => 'branch_clerk', 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $role = Role::where('code', 'branch_clerk')->firstOrFail();
        $this->assertSame($company->id, $role->company_id); // owned by session company

        $ok = $this->confirm('update_role', ['role_id' => $role->id, 'changes' => ['description' => 'Store-front staff']], $actor);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertSame('Store-front staff', $role->fresh()->description);

        $bad = ToolCatalog::execute('delete_role', ['role_id' => $role->id, 'confirm_name' => 'wrong'], $actor);
        $this->assertArrayHasKey('error', $bad);
        $ok = $this->confirm('delete_role', ['role_id' => $role->id, 'confirm_name' => 'Branch Clerk'], $actor);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertDatabaseMissing('roles', ['code' => 'branch_clerk']);
    }

    public function test_system_roles_and_in_use_roles_are_protected(): void
    {
        [$actor, $company] = $this->context();
        $adminRole = Role::where('code', 'admin')->firstOrFail();
        $this->assertArrayHasKey('error', ToolCatalog::execute('update_role', ['role_id' => $adminRole->id, 'changes' => ['description' => 'x']], $actor));
        $this->assertArrayHasKey('error', ToolCatalog::execute('delete_role', ['role_id' => $adminRole->id, 'confirm_name' => 'Admin'], $actor));

        $used = $this->role('staff', [], $company->id);
        User::factory()->create(['role' => 'staff'])->companies()->attach($company);
        $blocked = ToolCatalog::execute('delete_role', ['role_id' => $used->id, 'confirm_name' => 'Staff'], $actor);
        $this->assertArrayHasKey('error', $blocked);
        $this->assertDatabaseHas('roles', ['code' => 'staff']);

        $renamed = ToolCatalog::execute('update_role', ['role_id' => $used->id, 'changes' => ['code' => 'staff2'], 'confirm_token' => 'x'], $actor);
        // preview allowed; confirm path hits backend which refuses while assigned
        if (isset($renamed['data']['confirm_token'])) {
            $res = ToolCatalog::execute('update_role', ['role_id' => $used->id, 'changes' => ['code' => 'staff2'], 'confirm_token' => $renamed['data']['confirm_token']], $actor);
            $this->assertArrayHasKey('error', $res);
            $this->assertSame('staff', $used->fresh()->code);
        }
    }

    public function test_assign_role_permissions_syncs_with_full_set_and_rules(): void
    {
        [$actor, $company] = $this->context();
        $role = $this->role('cashier', [], $company->id);
        $view = Permission::firstOrCreate(['code' => 'sales.view'], ['name' => 'x', 'status' => 'active']);
        $create = Permission::firstOrCreate(['code' => 'sales.create'], ['name' => 'x', 'status' => 'active']);
        $reserved = Permission::firstOrCreate(['code' => 'backup.download'], ['name' => 'x', 'status' => 'active']);

        $deny = ToolCatalog::execute('assign_role_permissions', ['role_id' => $role->id, 'permission_ids' => [$reserved->id]], $actor);
        $this->assertArrayHasKey('error', $deny); // platform-reserved, tenant actor

        $preview = ToolCatalog::execute('assign_role_permissions', ['role_id' => $role->id, 'add_permission_ids' => [$view->id, $create->id]], $actor);
        $this->assertSame(['sales.create', 'sales.view'], $preview['data']['adding']);
        $done = ToolCatalog::execute('assign_role_permissions', ['role_id' => $role->id, 'add_permission_ids' => [$view->id, $create->id], 'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertEqualsCanonicalizing([$view->id, $create->id], $role->fresh()->permissions->pluck('id')->all());

        $ok = $this->confirm('assign_role_permissions', ['role_id' => $role->id, 'remove_permission_ids' => [$create->id]], $actor);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertEqualsCanonicalizing([$view->id], $role->fresh()->permissions->pluck('id')->all());
    }

    public function test_sod_conflicts_and_subset_rule_apply_to_non_superadmin(): void
    {
        [$actor, $company] = $this->context();
        // a tenant manager holding assign+list+the SoD pair — subset rule applies
        $mgrRole = $this->role('grant-mgr', ['permissions.assign', 'permissions.list', 'expense.create', 'expense.approve'], $company->id);
        $manager = User::factory()->create(['role' => 'grant-mgr', 'status' => 'active']);
        $manager->companies()->attach($company);
        $role = $this->role('assistant-mgr', [], $company->id);
        $sodA = Permission::firstOrCreate(['code' => 'expense.create'], ['name' => 'x', 'status' => 'active']);
        $sodB = Permission::firstOrCreate(['code' => 'expense.approve'], ['name' => 'x', 'status' => 'active']);
        $other = Permission::firstOrCreate(['code' => 'payslip.delete'], ['name' => 'x', 'status' => 'active']);

        $subset = ToolCatalog::execute('assign_role_permissions', ['role_id' => $role->id, 'add_permission_ids' => [$other->id]], $manager);
        $this->assertStringContainsString('do not hold', $subset['error'] ?? '');
        $sod = ToolCatalog::execute('assign_role_permissions', ['role_id' => $role->id, 'permission_ids' => [$sodA->id, $sodB->id]], $manager);
        $this->assertStringContainsString('egregation', $sod['error'] ?? '');
    }

    public function test_branch_restricted_actor_is_read_only_for_roles(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $mgrRole = $this->role('mgr', ['roles.view', 'roles.create'], $company->id);
        $manager = User::factory()->create(['role' => 'mgr', 'status' => 'active']);
        $manager->branches()->attach($branch);
        $result = ToolCatalog::execute('create_role', ['name' => 'X', 'code' => 'x_code'], $manager);
        $this->assertArrayHasKey('error', $result);
        $this->assertDatabaseMissing('roles', ['code' => 'x_code']);
    }

    public function test_pending_role_confirmation_surfaces_for_next_turn(): void
    {
        [$actor, $company] = $this->context();
        $role = $this->role('temp-role', [], $company->id);
        ToolCatalog::execute('update_role', ['role_id' => $role->id, 'changes' => ['description' => 'q']], $actor);
        $pending = ToolCatalog::pendingRoleConfirmation($actor);
        $this->assertSame('update_role', $pending['tool']);
        $this->assertSame($role->id, $pending['role_id']);
        $done = ToolCatalog::execute('update_role', ['role_id' => $role->id, 'changes' => ['description' => 'q'], 'confirm_token' => $pending['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertSame('q', $role->fresh()->description);
    }

    public function test_permission_definition_crud_is_platform_owner_only(): void
    {
        [$actor] = $this->context();
        $denied = ToolCatalog::execute('create_permission_definition', ['name' => 'X', 'code' => 'x.test'], $actor);
        $this->assertStringContainsString('permission', $denied['error'] ?? '');

        $super = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $this->actingAs($super);
        $done = $this->confirm('create_permission_definition', ['name' => 'Test Perm', 'code' => 'test.perm'], $super);
        $this->assertArrayNotHasKey('error', $done);
        $perm = Permission::where('code', 'test.perm')->firstOrFail();
        $this->assertFalse($perm->is_system);

        $ok = $this->confirm('delete_permission_definition', ['permission_id' => $perm->id, 'confirm_code' => 'test.perm'], $super);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertDatabaseMissing('permissions', ['code' => 'test.perm']);

        $system = Permission::firstOrCreate(['code' => 'users.view'], ['name' => 'x', 'status' => 'active', 'is_system' => true]);
        $this->assertArrayHasKey('error', ToolCatalog::execute('delete_permission_definition', ['permission_id' => $system->id, 'confirm_code' => 'users.view'], $super));
    }

    public function test_roles_guide_is_available(): void
    {
        $this->context();
        $guide = ToolCatalog::execute('get_roles_guide', [], User::factory()->create(['role' => 'employee']));
        $this->assertCount(12, $guide['steps']);
        $this->assertStringContainsString('segregation', implode(' ', $guide['steps']));
    }

    public function test_get_permission_lists_only_visible_holder_roles(): void
    {
        [$actor, $company] = $this->context();
        $perm = Permission::firstOrCreate(['code' => 'sales.view'], ['name' => 'Sales view', 'status' => 'active']);
        $own = $this->role('holder', ['sales.view'], $company->id);
        $foreignCompany = Company::create(['name' => 'Other Co', 'is_active' => true]);
        $this->role('foreign-holder', ['sales.view'], $foreignCompany->id);

        $res = ToolCatalog::execute('get_permission', ['code' => 'sales.view'], $actor);

        $this->assertSame('sales.view', $res['data']['code']);
        $this->assertTrue($res['data']['grantable_by_you']);
        $holders = collect($res['data']['holder_roles'])->pluck('code')->all();
        $this->assertContains('holder', $holders);
        $this->assertNotContains('foreign-holder', $holders);
        $this->assertSame(count($holders), $res['data']['holder_roles_visible_count']);
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_permission', [], $actor));
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_permission', ['code' => 'no.such.code'], $actor));
    }

    public function test_get_permission_veils_platform_reserved_for_tenant(): void
    {
        [$actor] = $this->context();
        Permission::firstOrCreate(['code' => 'backup.download'], ['name' => 'Backup', 'status' => 'active']);

        $this->assertArrayHasKey('error', ToolCatalog::execute('get_permission', ['code' => 'backup.download'], $actor));

        $super = User::factory()->create(['is_superadmin' => true, 'status' => 'active']);
        $this->actingAs($super);
        $res = ToolCatalog::execute('get_permission', ['code' => 'backup.download'], $super);
        $this->assertSame('backup.download', $res['data']['code']);
        $this->assertTrue($res['data']['grantable_by_you']);
    }

    public function test_catalog_status_filter_and_system_flag(): void
    {
        [$actor] = $this->context();
        Permission::firstOrCreate(['code' => 'sales.view'], ['name' => 'Sales view', 'status' => 'active', 'is_system' => true]);
        Permission::firstOrCreate(['code' => 'sales.create'], ['name' => 'Sales create', 'status' => 'active', 'is_system' => true]);
        Permission::where('code', 'sales.view')->update(['status' => 'inactive']);

        $res = ToolCatalog::execute('role_permission_catalog', ['status' => 'inactive', 'module' => 'sales'], $actor);
        $codes = collect($res['table']['rows'])->pluck('code')->all();
        $this->assertContains('sales.view', $codes);
        $this->assertNotContains('sales.create', $codes);

        $res2 = ToolCatalog::execute('role_permission_catalog', ['module' => 'sales'], $actor);
        $row = collect($res2['table']['rows'])->firstWhere('code', 'sales.create');
        $this->assertTrue((bool) $row['is_system']);
        $this->assertArrayHasKey('description', $row);
    }

    public function test_permissions_guide(): void
    {
        [$actor] = $this->context();
        $guide = ToolCatalog::execute('get_permissions_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
        $this->assertSame('Permissions', $guide['action']['label']);
        $this->assertStringContainsString('FULL SYNC', implode(' ', $guide['steps']));
        $this->assertStringContainsString('segregation', mb_strtolower(implode(' ', $guide['steps'])));

        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $noNav = ToolCatalog::execute('get_permissions_guide', [], $plain);
        $this->assertArrayNotHasKey('action', $noNav); // no permissions.list → no nav button offered
    }
}
