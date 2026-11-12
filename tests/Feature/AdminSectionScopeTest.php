<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * AC-series — Account-section company/branch scoping.
 *
 *  AC1  company settings update requires UNRESTRICTED access
 *       (branch-derived membership can't rewrite tenant config)
 *  AC2  branch update is gated to the actor's accessible branches;
 *       is_head_office / is_active are company-level levers
 *  AC3  branch create is company-level (a restricted user's new branch
 *       would land outside their own slice — invisible to them)
 *  AC4  assertUserInScope narrows restricted actors to users sharing
 *       one of their accessible branches
 *  AC5  the employee unlink on user update is company-pinned, not
 *       scope-limited (foreign-branch links must not silently survive)
 */
class AdminSectionScopeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Branch $branchA;
    private Branch $branchB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create(['name' => 'Test Co', 'is_active' => true]);
        $this->branchA = Branch::create(['company_id' => $this->company->id, 'name' => 'A', 'code' => 'A', 'is_active' => true]);
        $this->branchB = Branch::create(['company_id' => $this->company->id, 'name' => 'B', 'code' => 'B', 'is_active' => true]);

        Session::put('current_company_id', $this->company->id);
    }

    private function makeRole(string $code, array $permissionCodes = []): Role
    {
        $role = Role::create([
            'name' => ucfirst($code),
            'code' => $code,
            'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        foreach ($permissionCodes as $permCode) {
            $perm = Permission::firstOrCreate(
                ['code' => $permCode],
                ['name' => $permCode, 'status' => 'active']
            );
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create([
            'password' => bcrypt('S3cr!t12'),
            'status' => 'active',
            ...$attrs,
        ]);
    }

    /** Unrestricted member — company_user row only. */
    private function companyMember(string $role): User
    {
        $user = $this->makeUser(['role' => $role]);
        $user->companies()->attach($this->company);

        return $user;
    }

    /** Branch-restricted member — company row + branch pins. */
    private function branchUser(string $role, Branch ...$branches): User
    {
        $user = $this->makeUser(['role' => $role]);
        $user->companies()->attach($this->company);
        $user->branches()->attach(collect($branches)->pluck('id'));

        return $user;
    }

    // ---------------- AC1: company settings ----------------

    public function test_restricted_user_cannot_update_company_settings(): void
    {
        $this->makeRole('co-edit', ['companies.edit']);
        $restricted = $this->branchUser('co-edit', $this->branchA);

        $this->actingAs($restricted)
            ->putJson("/api/companies/{$this->company->id}", [
                'name' => 'Hijacked Name',
            ])->assertForbidden();

        $this->assertSame('Test Co', $this->company->fresh()->name);
    }

    public function test_unrestricted_member_updates_company_settings(): void
    {
        $this->makeRole('co-edit', ['companies.edit']);
        $admin = $this->companyMember('co-edit');

        $this->actingAs($admin)
            ->putJson("/api/companies/{$this->company->id}", [
                'name' => 'Renamed Co',
            ])->assertOk();

        $this->assertSame('Renamed Co', $this->company->fresh()->name);
    }

    // ---------------- AC2/AC3: branch writes ----------------

    public function test_restricted_user_cannot_edit_foreign_branch(): void
    {
        $this->makeRole('br-edit', ['branches.edit']);
        $restricted = $this->branchUser('br-edit', $this->branchA);

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/branches/{$this->branchB->id}", [
                'name' => 'Hijacked B',
            ])->assertForbidden();

        $this->assertSame('B', $this->branchB->fresh()->name);
    }

    public function test_restricted_user_cannot_flip_branch_lifecycle_flags(): void
    {
        $this->makeRole('br-edit', ['branches.edit']);
        $restricted = $this->branchUser('br-edit', $this->branchA);

        // Deactivating their own accessible branch is still a
        // company-level lever — kills the location for everyone.
        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/branches/{$this->branchA->id}", [
                'name' => 'A',
                'is_active' => false,
            ])->assertForbidden();

        // Head-office flip CAS-clears the flag company-wide.
        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/branches/{$this->branchA->id}", [
                'name' => 'A',
                'is_head_office' => true,
            ])->assertForbidden();

        $this->assertTrue((bool) $this->branchA->fresh()->is_active);
        $this->assertFalse((bool) $this->branchA->fresh()->is_head_office);
    }

    public function test_restricted_user_edits_descriptive_fields_on_own_branch(): void
    {
        $this->makeRole('br-edit', ['branches.edit']);
        $restricted = $this->branchUser('br-edit', $this->branchA);

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/branches/{$this->branchA->id}", [
                'name' => 'A — Downtown',
                'city' => 'Springfield',
            ])->assertOk();

        $this->assertSame('A — Downtown', $this->branchA->fresh()->name);
    }

    public function test_restricted_user_cannot_create_branch(): void
    {
        $this->makeRole('br-crud', ['branches.create', 'branches.edit']);
        $restricted = $this->branchUser('br-crud', $this->branchA);

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->postJson('/api/branches', ['name' => 'Rogue Location'])
            ->assertForbidden();

        $this->assertNull(Branch::where('name', 'Rogue Location')->first());
    }

    // ---------------- AC4: user-scope branch slice ----------------

    private function userPayloadFor(User $target, Role $role): array
    {
        return [
            'name' => $target->name,
            'email' => $target->email,
            'role' => $role->id,
            'status' => 'active',
        ];
    }

    public function test_restricted_manager_cannot_reach_foreign_branch_user(): void
    {
        $this->makeRole('usr-edit', ['users.edit', 'users.view']);
        $mgr = $this->branchUser('usr-edit', $this->branchA);
        $staff = $this->branchUser('usr-edit', $this->branchB); // B-only user

        $this->actingAs($mgr)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->getJson("/api/users/{$staff->id}")
            ->assertForbidden();

        $this->actingAs($mgr)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/users/{$staff->id}", $this->userPayloadFor($staff, Role::where('code', 'usr-edit')->first()))
            ->assertForbidden();

        $this->actingAs($mgr)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->deleteJson("/api/users/{$staff->id}")
            ->assertForbidden();
    }

    public function test_restricted_manager_reaches_shared_branch_user(): void
    {
        $this->makeRole('usr-edit', ['users.edit', 'users.view']);
        $mgr = $this->branchUser('usr-edit', $this->branchA);
        $staff = $this->branchUser('usr-edit', $this->branchA, $this->branchB); // shares A

        $this->actingAs($mgr)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->getJson("/api/users/{$staff->id}")
            ->assertOk();
    }

    public function test_restricted_manager_cannot_reach_company_level_member(): void
    {
        $this->makeRole('usr-edit', ['users.edit', 'users.view']);
        $mgr = $this->branchUser('usr-edit', $this->branchA);
        $companyUser = $this->companyMember('usr-edit'); // no branch rows

        $this->actingAs($mgr)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->getJson("/api/users/{$companyUser->id}")
            ->assertForbidden();
    }

    public function test_unrestricted_manager_reaches_everyone(): void
    {
        $this->makeRole('usr-edit', ['users.edit', 'users.view']);
        $admin = $this->companyMember('usr-edit');
        $foreignStaff = $this->branchUser('usr-edit', $this->branchB);

        $this->actingAs($admin)
            ->getJson("/api/users/{$foreignStaff->id}")
            ->assertOk();
    }

    // ---------------- AC5: employee unlink is company-pinned ----------------

    public function test_employee_unlink_clears_foreign_branch_rows(): void
    {
        $this->makeRole('usr-edit', ['users.edit', 'users.view']);
        $admin = $this->companyMember('usr-edit');

        $target = $this->makeUser(['role' => 'usr-edit']);
        $target->companies()->attach($this->company);

        // Employee at branch B linked to the target; employee at branch A
        // about to be linked. Session pinned to A — a scope-limited unlink
        // would leave the B row attached.
        $empB = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchB->id,
            'employee_number' => 'EB-' . uniqid(),
            'first_name' => 'Emp',
            'last_name' => 'B',
            'email' => 'empb.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
            'user_id' => $target->id,
        ]);
        $empA = Employee::withoutGlobalScopes()->create([
            'company_id' => $this->company->id,
            'branch_id' => $this->branchA->id,
            'employee_number' => 'EA-' . uniqid(),
            'first_name' => 'Emp',
            'last_name' => 'A',
            'email' => 'empa.' . uniqid() . '@x.com',
            'job_title' => 'Clerk',
            'status' => 'active',
            'salary_1' => 1000,
            'currency_1' => 'USD',
        ]);

        $this->actingAs($admin)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/users/{$target->id}", [
                ...$this->userPayloadFor($target, Role::where('code', 'usr-edit')->first()),
                'employee_id' => $empA->id,
            ])->assertOk();

        $this->assertNull($empB->fresh()->user_id, 'foreign-branch employee link must be cleared');
        $this->assertSame($target->id, $empA->fresh()->user_id);
    }

    // ---------------- AC6: pivot topology stays scoped ----------------

    public function test_user_index_hides_foreign_tenant_grants(): void
    {
        $this->makeRole('usr-view', ['users.view']);
        $admin = $this->companyMember('usr-view');

        $foreign = Company::create(['name' => 'Other Tenant', 'is_active' => true]);
        $foreignBranch = Branch::create(['company_id' => $foreign->id, 'name' => 'Other HQ', 'code' => 'OH', 'is_active' => true]);

        $target = $this->makeUser(['role' => 'usr-view']);
        $target->companies()->attach($this->company);
        $target->companies()->attach($foreign);          // foreign tenant membership
        $target->branches()->attach($foreignBranch->id); // foreign branch grant

        $res = $this->actingAs($admin)->getJson('/api/users')->assertOk();

        $row = collect($res->json('data'))->firstWhere('id', $target->id);
        $this->assertNotNull($row);
        $this->assertSame([$this->company->id], collect($row['companies'])->pluck('id')->all());
        $this->assertSame([], $row['branches'] ?? [], 'foreign-tenant branch grants must not leak');
    }

    public function test_restricted_viewer_sees_only_accessible_branch_grants(): void
    {
        $this->makeRole('usr-view', ['users.view']);
        $mgr = $this->branchUser('usr-view', $this->branchA);

        $target = $this->branchUser('usr-view', $this->branchA, $this->branchB); // shares A

        $res = $this->actingAs($mgr)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->getJson("/api/users/{$target->id}")
            ->assertOk();

        $this->assertSame(
            [$this->branchA->id],
            collect($res->json('data.branches'))->pluck('id')->all(),
            'inaccessible same-company branch grants must be hidden'
        );
    }

    // ---------------- AC7: role writes are company-level ----------------

    public function test_restricted_holder_cannot_create_role(): void
    {
        $this->makeRole('role-mgr', ['roles.create', 'roles.edit', 'permissions.assign']);
        $restricted = $this->branchUser('role-mgr', $this->branchA);

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->postJson('/api/roles', [
                'name' => 'Branch Admin',
                'code' => 'branch-admin',
                'status' => 'active',
            ])->assertForbidden();

        $this->assertNull(Role::where('code', 'branch-admin')->first());
    }

    public function test_restricted_holder_cannot_edit_or_delete_company_role(): void
    {
        $role = $this->makeRole('tenant-role', ['users.view']);
        $this->makeRole('role-mgr', ['roles.edit', 'roles.delete']);
        $restricted = $this->branchUser('role-mgr', $this->branchA);

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->putJson("/api/roles/{$role->id}", [
                'name' => 'Renamed',
                'code' => 'tenant-role',
                'status' => 'active',
            ])->assertForbidden();

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->deleteJson("/api/roles/{$role->id}")
            ->assertForbidden();
    }

    public function test_restricted_holder_cannot_assign_permissions(): void
    {
        $role = $this->makeRole('tenant-role', ['users.view']);
        $this->makeRole('role-mgr', ['permissions.assign']);
        $restricted = $this->branchUser('role-mgr', $this->branchA);
        $perm = Permission::where('code', 'users.view')->firstOrFail();

        $this->actingAs($restricted)
            ->withSession(['current_branch_id' => $this->branchA->id])
            ->postJson('/api/permissions/assign', [
                'role_id' => $role->id,
                'permission_ids' => [$perm->id],
            ])->assertForbidden();
    }

    public function test_unrestricted_holder_manages_company_role(): void
    {
        $role = $this->makeRole('tenant-role', ['users.view']);
        $this->makeRole('role-mgr', ['roles.edit']);
        $admin = $this->companyMember('role-mgr');

        $this->actingAs($admin)
            ->putJson("/api/roles/{$role->id}", [
                'name' => 'Renamed Role',
                'code' => 'tenant-role',
                'status' => 'active',
            ])->assertOk();

        $this->assertSame('Renamed Role', $role->fresh()->name);
    }

    public function test_permission_index_count_scoped_to_visible_roles(): void
    {
        $perm = Permission::firstOrCreate(['code' => 'users.view'], ['name' => 'users.view', 'status' => 'active']);

        // Role owned by a foreign tenant also holds the permission.
        $foreign = Company::create(['name' => 'Other', 'is_active' => true]);
        $foreignRole = Role::create(['name' => 'Foreign', 'code' => 'foreign-role', 'status' => 'active', 'company_id' => $foreign->id]);
        $foreignRole->permissions()->attach($perm->id);

        $this->makeRole('perm-list', ['permissions.list']);
        $admin = $this->companyMember('perm-list');

        $res = $this->actingAs($admin)->getJson('/api/permissions')->assertOk();

        $row = collect($res->json('data'))->firstWhere('code', 'users.view');
        $this->assertSame(0, $row['roles_count'], 'foreign-tenant role holders must not count');
    }
}
