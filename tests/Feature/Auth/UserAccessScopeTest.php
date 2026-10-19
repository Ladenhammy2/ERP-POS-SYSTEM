<?php

namespace Tests\Feature\Auth;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Department;
use App\Models\HRMbot\Employee;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Access-scope rules on user administration: a scoped manager edits only
 * the slice of company/branch access they themselves can see, can never
 * mint access beyond their own, and pivots outside their reach are
 * preserved on save instead of 403ing or being wiped.
 */
class UserAccessScopeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $this->company->id);
    }

    private function makeRole(string $code, array $permissionCodes = []): Role
    {
        $role = Role::create(['name' => ucfirst($code), 'code' => $code, 'status' => 'active']);
        foreach ($permissionCodes as $permCode) {
            $perm = Permission::firstOrCreate(['code' => $permCode], ['name' => $permCode, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create([
            'password' => bcrypt('secret-pass-1'),
            'status' => 'active',
            ...$attrs,
        ]);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create([
            'company_id' => $company->id,
            'name' => $name,
            'is_active' => true,
        ]);
    }

    /** Actor with users.* grants but only branch-level access to $company. */
    private function makeBranchManager(Branch $branch, array $permissions = ['users.view', 'users.create', 'users.edit']): User
    {
        $this->makeRole('usr-mgr', $permissions);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->branches()->attach($branch);

        return $actor;
    }

    // ---------------------------------------------------------------
    // Company grants require company-level access, not mere reachability
    // ---------------------------------------------------------------

    public function test_branch_restricted_manager_cannot_grant_company_membership(): void
    {
        $branch = $this->makeBranch($this->company, 'Downtown');
        $actor = $this->makeBranchManager($branch);
        $role = $this->makeRole('clerk');

        $this->actingAs($actor)->postJson('/api/users', [
            'name' => 'New', 'email' => 'new@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
            'company_ids' => [$this->company->id],
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'new@x.com']);
    }

    public function test_restricted_manager_store_falls_back_to_own_branches(): void
    {
        $branchA = $this->makeBranch($this->company, 'A');
        $this->makeBranch($this->company, 'B');
        $actor = $this->makeBranchManager($branchA);
        $role = $this->makeRole('clerk');

        // No company/branch ids submitted → the old fallback attached the
        // whole session company; now it must copy the actor's own slice.
        $this->actingAs($actor)->postJson('/api/users', [
            'name' => 'New', 'email' => 'new@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
        ])->assertCreated();

        $created = User::where('email', 'new@x.com')->firstOrFail();
        $this->assertSame([], $created->companies()->pluck('companies.id')->all());
        $this->assertSame([$branchA->id], $created->branches()->pluck('branches.id')->all());
    }

    public function test_company_level_actor_still_gets_company_fallback(): void
    {
        $this->makeRole('usr-mgr', ['users.create']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);
        $role = $this->makeRole('clerk');

        $this->actingAs($actor)->postJson('/api/users', [
            'name' => 'New', 'email' => 'new@x.com', 'password' => 'Secret123',
            'role' => $role->id, 'status' => 'active',
        ])->assertCreated();

        $created = User::where('email', 'new@x.com')->firstOrFail();
        $this->assertSame([$this->company->id], $created->companies()->pluck('companies.id')->all());
    }

    // ---------------------------------------------------------------
    // Update merges pivots — foreign grants preserved, own slice synced
    // ---------------------------------------------------------------

    public function test_scoped_edit_preserves_foreign_company_access(): void
    {
        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $role = $this->makeRole('clerk');

        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser(['role' => 'clerk']);
        $target->companies()->attach([$this->company->id, $other->id]);

        // The scoped manager submits only what they can see; the grant in
        // the foreign company rides through untouched instead of 403ing
        // or being wiped.
        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $role->id, 'status' => 'active',
            'company_ids' => [$this->company->id],
        ])->assertOk();

        $this->assertEqualsCanonicalizing(
            [$this->company->id, $other->id],
            $target->fresh()->companies()->pluck('companies.id')->all()
        );
    }

    public function test_scoped_edit_preserves_foreign_branches_but_syncs_own(): void
    {
        $branchA = $this->makeBranch($this->company, 'A');
        $branchB = $this->makeBranch($this->company, 'B');
        $role = $this->makeRole('clerk');

        $actor = $this->makeBranchManager($branchA);

        $target = $this->makeUser(['role' => 'clerk']);
        $target->branches()->attach([$branchA->id, $branchB->id]);

        // Actor manages branchA only: dropping it works, branchB rides
        // through untouched.
        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $role->id, 'status' => 'active',
            'branch_ids' => [],
        ])->assertOk();

        $this->assertSame([$branchB->id], $target->fresh()->branches()->pluck('branches.id')->all());
    }

    public function test_newly_submitted_foreign_ids_are_still_denied(): void
    {
        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $role = $this->makeRole('clerk');

        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser(['role' => 'clerk']);
        $target->companies()->attach($this->company);

        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $role->id, 'status' => 'active',
            'company_ids' => [$this->company->id, $other->id],
        ])->assertForbidden();

        $this->assertSame([$this->company->id], $target->fresh()->companies()->pluck('companies.id')->all());
    }

    public function test_company_level_actor_can_revoke_entirely(): void
    {
        $role = $this->makeRole('clerk');

        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser(['role' => 'clerk']);
        $target->companies()->attach($this->company);

        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $role->id, 'status' => 'active',
            'company_ids' => [], 'branch_ids' => [],
        ])->assertOk();

        $fresh = $target->fresh();
        $this->assertSame([], $fresh->companies()->pluck('companies.id')->all());
        $this->assertSame([], $fresh->branches()->pluck('branches.id')->all());
    }

    // ---------------------------------------------------------------
    // Picker endpoints behind the user form
    // ---------------------------------------------------------------

    public function test_branches_accessible_all_mode_needs_no_branch_permission(): void
    {
        $branchA = $this->makeBranch($this->company, 'A');
        $this->makeBranch($this->company, 'B');
        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $this->makeBranch($other, 'Foreign');

        // A branch-restricted manager with only users.* permissions —
        // the old api/branches?company_id=all endpoint 403'd without
        // branches.view; the accessible variant must not.
        $actor = $this->makeBranchManager($branchA, ['users.create', 'users.edit']);

        $res = $this->actingAs($actor)->getJson('/api/branches/accessible?company_id=all')
            ->assertOk();

        $ids = collect($res->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($branchA->id));
        $this->assertCount(1, $ids); // restricted actor sees only their branch
    }

    public function test_companies_search_hides_gateway_secrets(): void
    {
        $this->company->forceFill([
            'email_gateway_config' => ['password' => 's3cr3t-pw', 'from_address' => 'ops@x.com'],
            'sms_gateway_config' => ['api_key' => 'k3y-123', 'endpoint' => 'https://gw.example'],
        ])->save();

        $role = $this->makeRole('cashier', ['sales.view']);
        $actor = $this->makeUser(['role' => 'cashier']);
        $actor->companies()->attach($this->company);

        $res = $this->actingAs($actor)->getJson('/api/companies/search')->assertOk();

        $this->assertStringNotContainsString('s3cr3t-pw', $res->getContent());
        $this->assertStringNotContainsString('k3y-123', $res->getContent());
        $this->assertStringContainsString('ops@x.com', $res->getContent());
    }

    // ---------------------------------------------------------------
    // Picker label resolves (F2) — open like the searches they pair with
    // ---------------------------------------------------------------

    private function makeDepartment(): Department
    {
        return Department::create([
            'company_id' => $this->company->id,
            'name' => 'Operations', 'code' => 'OPS', 'status' => 'active',
        ]);
    }

    private function makeEmployee(?int $companyId = null): Employee
    {
        return Employee::create([
            'company_id' => $companyId ?? $this->company->id,
            'employee_number' => 'E-' . uniqid(),
            'first_name' => 'Ann', 'last_name' => 'Lee',
            'email' => 'ann.' . uniqid() . '@x.com',
            'job_title' => 'Clerk', 'status' => 'active',
            'salary_1' => 1000, 'currency_1' => 'USD',
        ]);
    }

    public function test_users_only_manager_resolves_every_form_lookup(): void
    {
        // A users.*-only manager — no roles.view/departments.view/employee.view —
        // must resolve all four pre-selected labels on the edit form.
        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $role = $this->makeRole('clerk');
        $department = $this->makeDepartment();
        $employee = $this->makeEmployee();
        $target = $this->makeUser(['role' => 'clerk']);
        $target->companies()->attach($this->company);

        $this->actingAs($actor)->getJson("/api/departments/{$department->id}/lookup")
            ->assertOk()->assertJsonPath('data.id', $department->id);

        $this->actingAs($actor)->getJson("/api/employees/{$employee->id}/lookup")
            ->assertOk()->assertJsonPath('data.id', $employee->id);

        $this->actingAs($actor)->getJson("/api/users/{$target->id}/lookup")
            ->assertOk()->assertJsonPath('data.email', $target->email);

        $res = $this->actingAs($actor)->getJson("/api/roles/{$role->id}/lookup")
            ->assertOk()->assertJsonPath('data.code', 'clerk');
        $this->assertArrayNotHasKey('permissions', $res->json('data'));
    }

    public function test_users_lookup_strips_email_without_view_grant(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $actor = $this->makeUser(['role' => 'cashier']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser();
        $target->companies()->attach($this->company);

        $res = $this->actingAs($actor)->getJson("/api/users/{$target->id}/lookup")->assertOk();
        $this->assertSame($target->id, $res->json('data.id'));
        $this->assertSame($target->name, $res->json('data.name'));
        $this->assertArrayNotHasKey('email', $res->json('data'));
    }

    public function test_users_lookup_denies_permissionless_session(): void
    {
        $this->makeRole('employee'); // zero permissions, like the seeded self-service role
        $actor = $this->makeUser(['role' => 'employee']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser();
        $target->companies()->attach($this->company);

        $this->actingAs($actor)->getJson("/api/users/{$target->id}/lookup")->assertForbidden();
    }

    public function test_users_lookup_denies_out_of_scope_target(): void
    {
        $other = Company::create(['name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD']);

        $this->makeRole('usr-mgr', ['users.view']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $foreign = $this->makeUser();
        $foreign->companies()->attach($other);

        $this->actingAs($actor)->getJson("/api/users/{$foreign->id}/lookup")->assertForbidden();
    }

    public function test_roles_lookup_keeps_f10_management_gate(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $actor = $this->makeUser(['role' => 'cashier']);
        $actor->companies()->attach($this->company);

        $role = $this->makeRole('clerk');

        $this->actingAs($actor)->getJson("/api/roles/{$role->id}/lookup")->assertForbidden();
    }

    public function test_roles_lookup_hides_foreign_company_role(): void
    {
        $other = Company::create(['name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreignRole = Role::create([
            'name' => 'Foreign', 'code' => 'foreign-r', 'status' => 'active',
            'company_id' => $other->id,
        ]);

        $this->makeRole('usr-mgr', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $this->actingAs($actor)->getJson("/api/roles/{$foreignRole->id}/lookup")->assertNotFound();
    }

    public function test_department_and_employee_lookups_stay_company_scoped(): void
    {
        $other = Company::create(['name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreignDepartment = Department::create([
            'company_id' => $other->id, 'name' => 'F Dept', 'code' => 'FD', 'status' => 'active',
        ]);
        $foreignEmployee = $this->makeEmployee($other->id);

        $this->makeRole('usr-mgr', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $this->actingAs($actor)->getJson("/api/departments/{$foreignDepartment->id}/lookup")->assertNotFound();
        $this->actingAs($actor)->getJson("/api/employees/{$foreignEmployee->id}/lookup")->assertNotFound();
    }

    // ---------------------------------------------------------------
    // Pending-grant edits (F4) — blank role preserves the queue
    // ---------------------------------------------------------------

    private function makePendingUser(string $pendingRole): User
    {
        $user = $this->makeUser(['role' => '__pending__']);
        $user->forceFill([
            'pending_role' => $pendingRole,
            'role_change_requested_at' => now(),
        ])->save();
        $user->companies()->attach($this->company);

        return $user;
    }

    public function test_pending_user_editable_without_role_decision(): void
    {
        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);
        $this->makeRole('admin');

        $target = $this->makePendingUser('admin');

        // Edit an unrelated field, no role submitted → the queued grant
        // rides through untouched.
        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'phone' => '+15551234', 'status' => 'active',
        ])->assertOk();

        $fresh = $target->fresh();
        $this->assertSame('+15551234', $fresh->phone);
        $this->assertSame('__pending__', $fresh->role);
        $this->assertSame('admin', $fresh->pending_role);
    }

    public function test_blank_role_on_decided_user_still_422s(): void
    {
        $role = $this->makeRole('clerk');
        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser(['role' => 'clerk']);
        $target->companies()->attach($this->company);

        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'status' => 'active',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('role');

        $this->assertSame('clerk', $target->fresh()->role);
    }

    public function test_pending_user_explicit_role_choice_still_applies(): void
    {
        $role = $this->makeRole('clerk');
        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);
        $this->makeRole('admin');

        $target = $this->makePendingUser('admin');

        // Deliberately choosing an ordinary role still applies it and
        // clears the queue — that's the escape hatch, not a bug.
        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $role->id, 'status' => 'active',
        ])->assertOk();

        $fresh = $target->fresh();
        $this->assertSame('clerk', $fresh->role);
        $this->assertNull($fresh->pending_role);
    }

    // ---------------------------------------------------------------
    // Login lockout (F5) — reset clears it, /unlock is the affordance
    // ---------------------------------------------------------------

    private function makeLockedUser(array $attrs = []): User
    {
        $user = $this->makeUser($attrs);
        $user->forceFill([
            'failed_login_count' => 15,
            'locked_until' => now()->addMinutes(30),
        ])->save();
        $user->companies()->attach($this->company);

        return $user;
    }

    public function test_admin_password_reset_clears_lockout(): void
    {
        $role = $this->makeRole('clerk');
        $this->makeRole('usr-mgr', ['users.view', 'users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeLockedUser(['role' => 'clerk']);

        $this->actingAs($actor)->putJson("/api/users/{$target->id}", [
            'name' => $target->name, 'email' => $target->email,
            'role' => $role->id, 'status' => 'active',
            'password' => 'BrandNewPass1',
        ])->assertOk();

        $fresh = $target->fresh();
        $this->assertNull($fresh->locked_until);
        $this->assertSame(0, (int) $fresh->failed_login_count);
    }

    public function test_unlock_endpoint_clears_lockout(): void
    {
        $this->makeRole('usr-mgr', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeLockedUser(['role' => 'clerk']);

        $this->actingAs($actor)->postJson("/api/users/{$target->id}/unlock")->assertOk();

        $fresh = $target->fresh();
        $this->assertNull($fresh->locked_until);
        $this->assertSame(0, (int) $fresh->failed_login_count);
    }

    public function test_unlock_422s_when_not_locked(): void
    {
        $this->makeRole('usr-mgr', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeUser(['role' => 'clerk']);
        $target->companies()->attach($this->company);

        $this->actingAs($actor)->postJson("/api/users/{$target->id}/unlock")->assertUnprocessable();
    }

    public function test_unlock_requires_users_edit(): void
    {
        $this->makeRole('viewer', ['users.view']);
        $actor = $this->makeUser(['role' => 'viewer']);
        $actor->companies()->attach($this->company);

        $target = $this->makeLockedUser(['role' => 'clerk']);

        $this->actingAs($actor)->postJson("/api/users/{$target->id}/unlock")->assertForbidden();
        $this->assertNotNull($target->fresh()->locked_until);
    }

    public function test_non_admin_cannot_unlock_admin_target(): void
    {
        $this->makeRole('usr-mgr', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);
        $actor->companies()->attach($this->company);

        $target = $this->makeLockedUser(['role' => 'admin']);

        $this->actingAs($actor)->postJson("/api/users/{$target->id}/unlock")->assertForbidden();
        $this->assertNotNull($target->fresh()->locked_until);
    }

    // ---------------------------------------------------------------
    // Role guards count queued grants (F6)
    // ---------------------------------------------------------------

    public function test_role_code_rename_blocked_by_pending_grant(): void
    {
        $role = Role::create([
            'name' => 'Mgr', 'code' => 'mgr-x', 'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        $this->makeRole('role-mgr', ['roles.edit']);
        $actor = $this->makeUser(['role' => 'role-mgr']);
        $actor->companies()->attach($this->company);

        $this->makePendingUser('mgr-x');

        $this->actingAs($actor)->putJson("/api/roles/{$role->id}", [
            'name' => 'Mgr', 'code' => 'mgr-x2', 'status' => 'active',
        ])->assertForbidden();

        $this->assertSame('mgr-x', $role->fresh()->code);
    }

    public function test_role_delete_blocked_by_pending_grant(): void
    {
        $role = Role::create([
            'name' => 'Mgr', 'code' => 'mgr-y', 'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        $this->makeRole('role-mgr', ['roles.delete']);
        $actor = $this->makeUser(['role' => 'role-mgr']);
        $actor->companies()->attach($this->company);

        $this->makePendingUser('mgr-y');

        $this->actingAs($actor)->deleteJson("/api/roles/{$role->id}")->assertForbidden();
        $this->assertNotNull($role->fresh());
    }

    public function test_role_name_edit_with_same_code_still_allowed(): void
    {
        $role = Role::create([
            'name' => 'Mgr', 'code' => 'mgr-z', 'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        $this->makeRole('role-mgr', ['roles.edit']);
        $actor = $this->makeUser(['role' => 'role-mgr']);
        $actor->companies()->attach($this->company);

        $this->makePendingUser('mgr-z');

        // Queued grants block code renames, not ordinary edits — the
        // pending code still resolves.
        $this->actingAs($actor)->putJson("/api/roles/{$role->id}", [
            'name' => 'Mgr Renamed', 'code' => 'mgr-z', 'status' => 'active',
        ])->assertOk();

        $this->assertSame('Mgr Renamed', $role->fresh()->name);
    }
}
