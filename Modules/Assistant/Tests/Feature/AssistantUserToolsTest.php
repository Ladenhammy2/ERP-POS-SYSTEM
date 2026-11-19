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

class AssistantUserToolsTest extends TestCase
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

    private function role(string $code, array $permissions = []): Role
    {
        $role = Role::create(['name' => $code, 'code' => $code, 'status' => 'active']);
        foreach ($permissions as $code) {
            $permission = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($permission);
        }
        return $role;
    }

    private function target(Company $company, string $role = 'operator'): User
    {
        Role::firstOrCreate(['code' => $role], ['name' => $role, 'status' => 'active']);
        $target = User::factory()->create(['role' => $role, 'status' => 'active']);
        $target->companies()->attach($company);
        return $target;
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    public function test_user_read_tools_are_scoped_and_allowlist_account_data(): void
    {
        [$actor, $company] = $this->context();
        $target = $this->target($company);
        $other = Company::create(['name' => 'Other', 'is_active' => true]);
        $foreign = $this->target($other);
        $result = ToolCatalog::execute('get_user_account', ['user_id' => $target->id], $actor);
        $this->assertSame($target->email, $result['data']['email']);
        $this->assertArrayNotHasKey('password', $result['data']);
        $this->assertArrayNotHasKey('remember_token', $result['data']);
        $this->assertArrayHasKey('error', ToolCatalog::execute('get_user_account', ['user_id' => $foreign->id], $actor));
        $search = ToolCatalog::execute('users_search', ['search' => $target->email], $actor);
        $this->assertSame(1, $search['data']['total']);
    }

    public function test_users_page_list_hides_users_outside_the_managers_branches(): void
    {
        [$actor, $company] = $this->context();
        $a = Branch::create(['company_id' => $company->id, 'name' => 'A', 'is_active' => true]);
        $b = Branch::create(['company_id' => $company->id, 'name' => 'B', 'is_active' => true]);
        $this->role('manager', ['users.view', 'users.edit']);
        $manager = $this->target($company, 'manager');
        $manager->branches()->attach($a);
        $target = $this->target($company);
        $target->branches()->attach($b);
        $this->actingAs($manager);
        $this->getJson('api/users?page=1')->assertOk()->assertJsonMissing(['email' => $target->email]);
    }

    public function test_user_creation_requires_secure_password_entry_not_chat(): void
    {
        [$actor] = $this->context();
        $role = $this->role('clerk');
        $preview = ToolCatalog::execute('create_user_account', ['name' => 'New Clerk', 'email' => 'new-clerk@example.test', 'role_id' => $role->id], $actor);
        $this->assertSame('user_create', $preview['action']['type']);
        $this->assertDatabaseMissing('users', ['email' => 'new-clerk@example.test']);
        $this->postJson('assistant/api/users/create-confirm', ['creation_token' => $preview['action']['creation_token'], 'password' => 'A-secure-Test12!'])
            ->assertCreated()->assertJsonPath('data.email', 'new-clerk@example.test');
        $this->assertDatabaseHas('users', ['email' => 'new-clerk@example.test', 'role' => 'clerk']);
    }

    public function test_update_and_delete_are_confirmation_gated(): void
    {
        [$actor, $company] = $this->context();
        $target = $this->target($company);
        $blocked = ToolCatalog::execute('update_user_account', ['user_id' => $target->id, 'changes' => ['phone' => '555-0199']], $actor);
        $this->assertArrayHasKey('confirm_token', $blocked['data']);
        $this->assertNull($target->fresh()->phone);
        $done = ToolCatalog::execute('update_user_account', ['user_id' => $target->id, 'changes' => ['phone' => '555-0199'], 'confirm_token' => $blocked['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertSame('555-0199', $target->fresh()->phone);
        $del = ToolCatalog::execute('delete_user_account', ['user_id' => $target->id, 'confirm_email' => 'wrong@example.test'], $actor);
        $this->assertArrayHasKey('error', $del);
        $this->assertNotNull($target->fresh());
        $ok = $this->confirm('delete_user_account', ['user_id' => $target->id, 'confirm_email' => $target->email], $actor);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertNotNull($target->fresh()->deleted_at);
    }

    public function test_assign_user_access_uses_explicit_deltas_within_actor_scope(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'North', 'is_active' => true]);
        $foreign = Company::create(['name' => 'Foreign', 'is_active' => true]);
        $foreignBranch = Branch::create(['company_id' => $foreign->id, 'name' => 'X', 'is_active' => true]);
        $target = $this->target($company);
        $deny = ToolCatalog::execute('assign_user_access', ['user_id' => $target->id, 'add_branch_ids' => [$foreignBranch->id]], $actor);
        $this->assertArrayHasKey('error', $deny);
        $ok = $this->confirm('assign_user_access', ['user_id' => $target->id, 'add_branch_ids' => [$branch->id]], $actor);
        $this->assertArrayNotHasKey('error', $ok);
        $this->assertTrue($target->branches()->whereKey($branch->id)->exists());
        $this->assertTrue($target->companies()->whereKey($company->id)->exists());
        $rev = $this->confirm('assign_user_access', ['user_id' => $target->id, 'remove_branch_ids' => [$branch->id]], $actor);
        $this->assertArrayNotHasKey('error', $rev);
        $this->assertFalse($target->fresh()->branches()->whereKey($branch->id)->exists());
    }

    public function test_privileges_tool_reports_runtime_rules_not_role_name(): void
    {
        [$actor, $company] = $this->context();
        $this->role('viewer', ['products.view', 'sales.manage']);
        foreach (['sales.create', 'products.edit', 'sales.edit_completed'] as $code) {
            Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
        }
        $target = $this->target($company, 'viewer');
        // sales.manage expands inside its namespace…
        $row = collect(ToolCatalog::execute('get_user_privileges', ['user_id' => $target->id, 'permission_code' => 'sales.create'], $actor)['table']['rows'])->firstWhere('code', 'sales.create');
        $this->assertTrue($row['allowed']);
        $this->assertFalse($row['direct_active_grant']);
        // …but not across namespaces…
        $row = collect(ToolCatalog::execute('get_user_privileges', ['user_id' => $target->id, 'permission_code' => 'products.edit'], $actor)['table']['rows'])->firstWhere('code', 'products.edit');
        $this->assertFalse($row['allowed']);
        // …and exact-match codes are never implied by .manage.
        Permission::firstOrCreate(['code' => 'sales.edit_completed'], ['name' => 'x', 'status' => 'active']);
        $row = collect(ToolCatalog::execute('get_user_privileges', ['user_id' => $target->id, 'permission_code' => 'sales.edit_completed'], $actor)['table']['rows'])->firstWhere('code', 'sales.edit_completed');
        $this->assertFalse($row['allowed']);
        $this->assertTrue($row['exact_grant_required']);
    }

    public function test_pending_user_confirmation_surfaces_for_next_turn(): void
    {
        [$actor, $company] = $this->context();
        $target = $this->target($company);
        $target->forceFill(['locked_until' => now()->addHour(), 'failed_login_count' => 5])->save();
        $preview = ToolCatalog::execute('unlock_user_account', ['user_id' => $target->id], $actor);
        $pending = ToolCatalog::pendingUserConfirmation($actor);
        $this->assertSame('unlock_user_account', $pending['tool']);
        $this->assertSame($target->id, $pending['user_id']);
        $done = ToolCatalog::execute('unlock_user_account', ['user_id' => $target->id, 'confirm_token' => $pending['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done);
        $this->assertNull($target->fresh()->locked_until);
    }

    public function test_elevated_role_grant_queues_for_a_different_approver(): void
    {
        [$actor, $company] = $this->context();
        $elevated = $this->role('supervisor', ['users.manage']);
        $target = $this->target($company);
        $ok = $this->confirm('assign_user_role', ['user_id' => $target->id, 'role_id' => $elevated->id], $actor);
        $this->assertTrue($ok['data']['role_pending_approval']);
        $this->assertSame('supervisor', $target->fresh()->pending_role);
        $selfApprove = ToolCatalog::execute('approve_user_role', ['user_id' => $target->id], $actor);
        $this->assertArrayHasKey('error', $selfApprove); // maker != checker
    }

    public function test_users_guide_is_available_without_user_permissions(): void
    {
        $this->context();
        $plain = User::factory()->create(['role' => 'employee', 'status' => 'active']);
        $guide = ToolCatalog::execute('get_users_guide', [], $plain);
        $this->assertCount(12, $guide['steps']);
        $this->assertStringContainsString('Company & Branch', implode(' ', $guide['steps']));
    }
}
