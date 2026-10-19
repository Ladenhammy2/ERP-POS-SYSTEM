<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Payslip;
use App\Models\Permission;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * F1–F6 — role/permission privilege-escalation, tenant isolation,
 * permission-catalog integrity, role-status enforcement, segregation of
 * duties, and .manage expansion tightening.
 */
class RolePermissionHardeningTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private Company $otherCompany;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $this->otherCompany = Company::create([
            'name' => 'Other Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        Session::put('current_company_id', $this->company->id);
    }

    private function makeRole(string $code, array $permissionCodes = [], ?int $companyId = null): Role
    {
        $role = Role::create([
            'name' => ucfirst($code) . '-' . ($companyId ?? 'p'),
            'code' => $code,
            'status' => 'active',
            'company_id' => $companyId,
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

    private function makeUser(array $attrs = [], ?Company $company = null): User
    {
        $super = $attrs['is_superadmin'] ?? null;
        unset($attrs['is_superadmin']);

        $user = User::factory()->create([
            'password' => bcrypt('secret-pass-1'),
            'status' => 'active',
            ...$attrs,
        ]);
        if ($super !== null) {
            $user->forceFill(['is_superadmin' => (bool) $super])->save();
        }
        $user->companies()->attach($company ?? $this->company);

        return $user;
    }

    private function makeAdmin(array $attrs = []): User
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);

        return $this->makeUser(['role' => 'admin', ...$attrs]);
    }

    // ---------------------------------------------------------------
    // F1 — admin role is a hierarchy tier, not a permission set
    // ---------------------------------------------------------------

    public function test_user_creator_cannot_assign_admin_role(): void
    {
        $this->makeRole('admin');
        $adminRoleId = Role::where('code', 'admin')->value('id');

        $mgr = $this->makeRole('usr-mgr', ['users.create']);
        $actor = $this->makeUser(['role' => 'usr-mgr']);

        $this->actingAs($actor)->postJson('/api/users', [
            'name' => 'Escalated', 'email' => 'esc@test.com',
            'password' => 'Secret123', 'role' => $adminRoleId, 'status' => 'active',
        ])->assertForbidden();

        $this->assertDatabaseMissing('users', ['email' => 'esc@test.com']);
    }

    public function test_user_editor_cannot_promote_victim_to_admin(): void
    {
        $this->makeRole('admin');
        $adminRoleId = Role::where('code', 'admin')->value('id');

        $this->makeRole('usr-editor', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-editor']);

        $victimRole = $this->makeRole('cashier', [], $this->company->id);
        $victim = $this->makeUser(['role' => 'cashier']);

        $this->actingAs($actor)->putJson("/api/users/{$victim->id}", [
            'name' => $victim->name, 'email' => $victim->email,
            'role' => $adminRoleId, 'status' => 'active',
        ])->assertForbidden();

        $this->assertSame('cashier', $victim->fresh()->role);
    }

    public function test_user_cannot_change_own_role(): void
    {
        $this->makeRole('usr-editor', ['users.edit']);
        $actor = $this->makeUser(['role' => 'usr-editor']);

        $other = $this->makeRole('other-role', ['users.edit'], $this->company->id);

        $this->actingAs($actor)->putJson("/api/users/{$actor->id}", [
            'name' => $actor->name, 'email' => $actor->email,
            'role' => $other->id, 'status' => 'active',
        ])->assertForbidden();

        $this->assertSame('usr-editor', $actor->fresh()->role);
    }

    public function test_admin_role_assignment_queues_for_second_approval(): void
    {
        // F13 — even an admin granting the admin role is a maker, not a
        // checker: the grant lands pending until a different user-editor
        // approves it.
        $this->makeRole('admin');
        $adminRoleId = Role::where('code', 'admin')->value('id');
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'Second Admin', 'email' => 'admin2@test.com',
            'password' => 'Secret123', 'role' => $adminRoleId, 'status' => 'active',
        ])->assertCreated()->assertJsonPath('role_pending_approval', true);

        $target = User::where('email', 'admin2@test.com')->firstOrFail();
        $this->assertSame('__pending__', $target->role);
        $this->assertSame('admin', $target->pending_role);
        $this->assertFalse($target->isAdmin());
    }

    public function test_superadmin_assigns_admin_role_directly(): void
    {
        $this->makeRole('admin');
        $adminRoleId = Role::where('code', 'admin')->value('id');
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($super)->postJson('/api/users', [
            'name' => 'Second Admin', 'email' => 'admin2@test.com',
            'password' => 'Secret123', 'role' => $adminRoleId, 'status' => 'active',
        ])->assertCreated();

        $this->assertSame('admin', User::where('email', 'admin2@test.com')->value('role'));
    }

    // ---------------------------------------------------------------
    // F2 — tenant-scoped roles
    // ---------------------------------------------------------------

    public function test_tenant_admin_cannot_see_other_company_roles(): void
    {
        $this->makeRole('other-co-role', [], $this->otherCompany->id);
        $admin = $this->makeAdmin();

        $codes = $this->actingAs($admin)->getJson('/api/roles')
            ->assertOk()->json('data.*.code');

        $this->assertNotContains('other-co-role', $codes);
    }

    public function test_tenant_admin_cannot_edit_other_company_role(): void
    {
        $foreign = $this->makeRole('foreign-role', [], $this->otherCompany->id);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->putJson("/api/roles/{$foreign->id}", [
            'name' => 'Hijacked', 'code' => 'foreign-role', 'status' => 'active',
        ])->assertForbidden();

        $this->actingAs($admin)->deleteJson("/api/roles/{$foreign->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('roles', ['id' => $foreign->id, 'code' => 'foreign-role']);
    }

    public function test_tenant_admin_cannot_assign_other_company_role_to_user(): void
    {
        $foreign = $this->makeRole('foreign-assign', [], $this->otherCompany->id);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'X', 'email' => 'x2@test.com', 'password' => 'Secret123',
            'role' => $foreign->id, 'status' => 'active',
        ])->assertForbidden();
    }

    public function test_tenant_admin_cannot_sync_permissions_on_other_company_role(): void
    {
        $foreign = $this->makeRole('foreign-sync', [], $this->otherCompany->id);
        $perm = Permission::create(['name' => 'P', 'code' => 'x.perm', 'status' => 'active', 'is_system' => false]);
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/permissions/assign', [
            'role_id' => $foreign->id,
            'permission_ids' => [$perm->id],
        ])->assertForbidden();
    }

    public function test_tenant_admin_cannot_sync_platform_role_but_can_assign_it(): void
    {
        $platform = $this->makeRole('platform-cashier', ['sales.view']); // company_id NULL
        $perm = Permission::create(['name' => 'P', 'code' => 'y.perm', 'status' => 'active', 'is_system' => false]);
        $admin = $this->makeAdmin();

        // Cannot rewrite its grants
        $this->actingAs($admin)->postJson('/api/permissions/assign', [
            'role_id' => $platform->id,
            'permission_ids' => [$perm->id],
        ])->assertForbidden();

        // But CAN assign it to a user (global roles are shared templates)
        $this->actingAs($admin)->postJson('/api/users', [
            'name' => 'Cashier', 'email' => 'cashier@test.com',
            'password' => 'Secret123', 'role' => $platform->id, 'status' => 'active',
        ])->assertCreated();
    }

    public function test_tenant_actor_creates_company_owned_role(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/roles', [
            'name' => 'Tenant Cashier', 'code' => 'tenant-cashier', 'status' => 'active',
        ])->assertCreated();

        $role = Role::where('code', 'tenant-cashier')->first();
        $this->assertSame($this->company->id, $role->company_id);

        // And can edit it (it's theirs)
        $this->actingAs($admin)->putJson("/api/roles/{$role->id}", [
            'name' => 'Tenant Cashier v2', 'code' => 'tenant-cashier', 'status' => 'active',
        ])->assertOk();
    }

    public function test_foreign_tenant_role_grants_no_permissions(): void
    {
        $this->makeRole('foreign-power', ['sales.view'], $this->otherCompany->id);
        $user = $this->makeUser(['role' => 'foreign-power']); // belongs to company A only

        $this->assertFalse($user->fresh()->hasPermission('sales.view'));
        $this->assertSame([], $user->fresh()->permissionCodes());
    }

    public function test_superadmin_manages_platform_roles(): void
    {
        $platform = $this->makeRole('platform-role', []);
        $perm = Permission::create(['name' => 'P', 'code' => 'z.perm', 'status' => 'active', 'is_system' => false]);
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($super)->putJson("/api/roles/{$platform->id}", [
            'name' => 'Platform Role', 'code' => 'platform-role', 'status' => 'active',
        ])->assertOk();

        $this->actingAs($super)->postJson('/api/permissions/assign', [
            'role_id' => $platform->id,
            'permission_ids' => [$perm->id],
        ])->assertOk();
    }

    // ---------------------------------------------------------------
    // F3 — permission catalog integrity
    // ---------------------------------------------------------------

    public function test_permission_code_is_immutable_on_update(): void
    {
        $perm = Permission::create(['name' => 'Orig', 'code' => 'orig.code', 'status' => 'active']);
        // F18 — permission-definition CRUD is platform-reserved; only the
        // superadmin can exercise it at all.
        $admin = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($admin)->putJson("/api/permissions/{$perm->id}", [
            'name' => 'Renamed', 'code' => 'sales.delete', 'status' => 'active',
        ])->assertOk();

        $this->assertSame('orig.code', $perm->fresh()->code);
        $this->assertSame('Renamed', $perm->fresh()->name);
    }

    public function test_system_permission_cannot_be_deleted(): void
    {
        $perm = Permission::create(['name' => 'Sys', 'code' => 'sys.perm', 'status' => 'active', 'is_system' => true]);
        $admin = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($admin)->deleteJson("/api/permissions/{$perm->id}")
            ->assertForbidden();
    }

    public function test_in_use_permission_cannot_be_deleted(): void
    {
        $perm = Permission::create(['name' => 'Custom', 'code' => 'custom.used', 'status' => 'active', 'is_system' => false]);
        $role = $this->makeRole('custom-role', [], $this->company->id);
        $role->permissions()->attach($perm->id);
        $admin = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($admin)->deleteJson("/api/permissions/{$perm->id}")
            ->assertForbidden();
    }

    public function test_unused_custom_permission_can_be_deleted(): void
    {
        $perm = Permission::create(['name' => 'Custom', 'code' => 'custom.free', 'status' => 'active', 'is_system' => false]);
        $admin = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($admin)->deleteJson("/api/permissions/{$perm->id}")
            ->assertOk();

        $this->assertDatabaseMissing('permissions', ['code' => 'custom.free']);
    }

    // ---------------------------------------------------------------
    // F4 — role.status actually revokes
    // ---------------------------------------------------------------

    public function test_inactive_role_grants_no_permissions(): void
    {
        $this->makeRole('dying-role', ['sales.view']);
        $user = $this->makeUser(['role' => 'dying-role']);

        $this->assertTrue($user->fresh()->hasPermission('sales.view'));

        Role::where('code', 'dying-role')->update(['status' => 'inactive']);

        $this->assertFalse($user->fresh()->hasPermission('sales.view'));
        $this->assertSame([], $user->fresh()->permissionCodes());
    }

    // ---------------------------------------------------------------
    // F5 — segregation of duties
    // ---------------------------------------------------------------

    public function test_sod_conflict_pair_blocked_on_assign(): void
    {
        $role = $this->makeRole('finance-role', [], $this->company->id);
        $admin = $this->makeAdmin();

        $ids = Permission::whereIn('code', ['expense.create', 'expense.approve'])
            ->pluck('id')
            ->whenEmpty(fn () => collect([
                Permission::create(['name' => 'a', 'code' => 'expense.create', 'status' => 'active'])->id,
                Permission::create(['name' => 'b', 'code' => 'expense.approve', 'status' => 'active'])->id,
            ]))->all();

        $this->actingAs($admin)->postJson('/api/permissions/assign', [
            'role_id' => $role->id,
            'permission_ids' => $ids,
        ])->assertForbidden();
    }

    public function test_superadmin_can_override_sod_conflicts(): void
    {
        $role = $this->makeRole('small-team', [], $this->company->id);
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $create = Permission::firstOrCreate(['code' => 'expense.create'], ['name' => 'a', 'status' => 'active']);
        $approve = Permission::firstOrCreate(['code' => 'expense.approve'], ['name' => 'b', 'status' => 'active']);

        $this->actingAs($super)->postJson('/api/permissions/assign', [
            'role_id' => $role->id,
            'permission_ids' => [$create->id, $approve->id],
        ])->assertOk();
    }

    public function test_payslip_approver_cannot_be_the_generator(): void
    {
        $this->makeRole('payroll-clerk', ['payslip.approve']);
        $actor = $this->makeUser(['role' => 'payroll-clerk']);

        $employee = Employee::create([
            'employee_number' => 'E1', 'first_name' => 'J', 'last_name' => 'Doe',
            'email' => 'jd@test.com', 'job_title' => 'Staff',
            'salary_1' => 1000, 'currency_1' => 'USD',
            'company_id' => $this->company->id,
        ]);

        $payslip = Payslip::create([
            'company_id' => $this->company->id,
            'employee_id' => $employee->id,
            'payslip_number' => 'PS-1',
            'basic_salary' => 1000,
            'currency_code' => 'USD',
            'status' => 'draft',
            'created_by' => $actor->id,
        ]);

        $this->actingAs($actor)->postJson("/api/payslips/{$payslip->id}/approve")
            ->assertStatus(422);

        $this->assertSame('draft', $payslip->fresh()->status);
    }

    public function test_po_creator_cannot_record_payment_on_own_order(): void
    {
        $this->makeRole('buyer', ['purchases.order.payment', 'purchases.order.create']);
        $actor = $this->makeUser(['role' => 'buyer']);

        $supplier = Supplier::create(['company_id' => $this->company->id, 'name' => 'SupCo']);
        $po = PurchaseOrder::create([
            'company_id' => $this->company->id,
            'supplier_id' => $supplier->id,
            'po_number' => 'PO-1',
            'order_date' => now()->toDateString(),
            'created_by' => $actor->id,
        ]);

        $this->actingAs($actor)->postJson("/api/purchase-orders/{$po->id}/payments", [
            'payment_date' => now()->toDateString(),
            'amount' => 10,
            'payment_method' => 'BANK_TRANSFER',
        ])->assertStatus(422);
    }

    // ---------------------------------------------------------------
    // F6 — .manage expansion does not imply sensitive codes
    // ---------------------------------------------------------------

    public function test_manage_grant_does_not_imply_sensitive_codes(): void
    {
        $this->makeRole('sales-mgr', ['sales.manage']);
        $user = $this->makeUser(['role' => 'sales-mgr']);

        $this->assertTrue($user->fresh()->hasPermission('sales.view'));
        $this->assertTrue($user->fresh()->hasPermission('sales.create'));
        $this->assertFalse($user->fresh()->hasPermission('sales.credit_override'));
        $this->assertFalse($user->fresh()->hasPermission('sales.edit_completed'));
        $this->assertFalse($user->fresh()->hasPermission('sales.backdate'));
    }

    public function test_platform_reserved_grant_is_inert_on_tenant_role(): void
    {
        // F18 — a tenant role may nominally hold permissions.manage, but
        // the grant is filtered out of permissionCodes() entirely: it
        // implies neither .view nor .assign on a non-superadmin account.
        $this->makeRole('perm-admin', ['permissions.manage']);
        $user = $this->makeUser(['role' => 'perm-admin']);

        $this->assertFalse($user->fresh()->hasPermission('permissions.view'));
        $this->assertFalse($user->fresh()->hasPermission('permissions.assign'));
    }

    public function test_explicit_grant_of_sensitive_code_still_works(): void
    {
        $this->makeRole('override-role', ['sales.manage', 'sales.credit_override']);
        $user = $this->makeUser(['role' => 'override-role']);

        $this->assertTrue($user->fresh()->hasPermission('sales.credit_override'));
    }

    // ---------------------------------------------------------------
    // R1 — nested permission payloads obey the F18 veil
    // ---------------------------------------------------------------

    public function test_roles_index_hides_reserved_codes_from_tenant(): void
    {
        $platformRole = $this->makeRole('platform-mgr', ['backup.download', 'users.view']);
        $tenantRole = $this->makeRole('t-role', ['users.view', 'permissions.manage'], $this->company->id);
        $actor = $this->makeAdmin(); // tenant admin — sees platform + own roles

        $roles = collect(
            $this->actingAs($actor)->getJson('/api/roles')->assertOk()->json('data')
        );

        $platformCodes = collect($roles->firstWhere('code', 'platform-mgr')['permissions'])->pluck('code');
        $this->assertTrue($platformCodes->contains('users.view'));
        $this->assertFalse($platformCodes->contains('backup.download'));

        // The veil applies to tenant-owned roles too — a superadmin can
        // nominally attach a reserved code, but tenants never see it.
        $tenantCodes = collect($roles->firstWhere('code', 't-role')['permissions'])->pluck('code');
        $this->assertTrue($tenantCodes->contains('users.view'));
        $this->assertFalse($tenantCodes->contains('permissions.manage'));
    }

    public function test_roles_show_hides_reserved_codes_from_tenant(): void
    {
        $platformRole = $this->makeRole('platform-mgr', ['backup.download', 'users.view']);
        $actor = $this->makeAdmin();

        $data = $this->actingAs($actor)
            ->getJson("/api/roles/{$platformRole->id}")
            ->assertOk()->json('data');

        $codes = collect($data['permissions'])->pluck('code');
        $this->assertTrue($codes->contains('users.view'));
        $this->assertFalse($codes->contains('backup.download'));
    }

    public function test_superadmin_still_sees_reserved_codes_on_roles(): void
    {
        $platformRole = $this->makeRole('platform-mgr', ['backup.download', 'users.view']);
        $actor = $this->makeUser(['is_superadmin' => true]);

        $roles = collect(
            $this->actingAs($actor)->getJson('/api/roles')->assertOk()->json('data')
        );
        $codes = collect($roles->firstWhere('code', 'platform-mgr')['permissions'])->pluck('code');
        $this->assertTrue($codes->contains('backup.download'));

        $data = $this->actingAs($actor)
            ->getJson("/api/roles/{$platformRole->id}")
            ->assertOk()->json('data');
        $this->assertTrue(collect($data['permissions'])->pluck('code')->contains('backup.download'));
    }

    public function test_permission_show_scopes_holding_roles_to_actor(): void
    {
        $perm = Permission::create([
            'name' => 'Scoped', 'code' => 'scoped.test',
            'status' => 'active', 'is_system' => false,
        ]);
        $platform = $this->makeRole('plat', []);
        $own = $this->makeRole('own', [], $this->company->id);
        $foreign = $this->makeRole('foreign', [], $this->otherCompany->id);
        foreach ([$platform, $own, $foreign] as $r) {
            $r->permissions()->attach($perm->id);
        }

        $actor = $this->makeAdmin(); // isAdmin bypass covers permissions.list

        $codes = collect(
            $this->actingAs($actor)
                ->getJson("/api/permissions/{$perm->id}")
                ->assertOk()->json('data.roles')
        )->pluck('code');

        $this->assertTrue($codes->contains('plat'));
        $this->assertTrue($codes->contains('own'));
        $this->assertFalse($codes->contains('foreign'));
    }

    public function test_roles_index_flags_writable_and_system(): void
    {
        $this->makeRole('admin', [], null);
        $this->makeRole('employee', [], null);
        $this->makeRole('platform-tpl', [], null);
        $this->makeRole('own-role', [], $this->company->id);

        $actor = $this->makeAdmin(); // tenant admin — non-superadmin

        $roles = collect(
            $this->actingAs($actor)->getJson('/api/roles')->assertOk()->json('data')
        )->keyBy('code');

        $this->assertFalse($roles['admin']['is_writable']);
        $this->assertTrue($roles['admin']['is_system']);
        $this->assertTrue($roles['employee']['is_system']);
        $this->assertFalse($roles['platform-tpl']['is_writable']);
        $this->assertTrue($roles['own-role']['is_writable']);
        $this->assertFalse($roles['own-role']['is_system']);
        $this->assertSame('Test Company', $roles['own-role']['company']['name']);

        // Superadmin sees every row as writable.
        $super = $this->makeUser(['is_superadmin' => true]);
        $superRows = collect(
            $this->actingAs($super)->getJson('/api/roles')->assertOk()->json('data')
        );
        $this->assertTrue($superRows->every(fn ($r) => $r['is_writable']));
    }

    public function test_assign_response_veils_reserved_codes_and_sync_drops_them(): void
    {
        // A superadmin-attached reserved grant on a tenant role is inert
        // (F18) — when the tenant syncs the role, their submitted set
        // can't include it, so the sync drops the dormant row and the
        // veiled response doesn't leak the code back.
        $reserved = Permission::firstOrCreate(
            ['code' => 'backup.download'],
            ['name' => 'Backup Download', 'status' => 'active']
        );
        $usersView = Permission::firstOrCreate(
            ['code' => 'users.view'],
            ['name' => 'Users View', 'status' => 'active']
        );

        $role = $this->makeRole('t-role', ['users.view'], $this->company->id);
        $role->permissions()->attach($reserved->id); // out-of-band grant

        $this->makeRole('grant-mgr', ['permissions.assign', 'permissions.list', 'users.view']);
        $actor = $this->makeUser(['role' => 'grant-mgr']);

        $data = $this->actingAs($actor)->postJson('/api/permissions/assign', [
            'role_id' => $role->id,
            'permission_ids' => [$usersView->id],
        ])->assertOk()->json('data');

        $codes = collect($data['permissions'])->pluck('code');
        $this->assertTrue($codes->contains('users.view'));
        $this->assertFalse($codes->contains('backup.download'));
        $this->assertDatabaseMissing('permission_role', [
            'role_id' => $role->id,
            'permission_id' => $reserved->id,
        ]);
    }

    // ---------------------------------------------------------------
    // R3 — superadmin role ownership (company_id field)
    // ---------------------------------------------------------------

    public function test_superadmin_creates_company_owned_role(): void
    {
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($super)->postJson('/api/roles', [
            'name' => 'Tenant Role', 'code' => 'tenant-role', 'status' => 'active',
            'company_id' => $this->otherCompany->id,
        ])->assertCreated();

        $this->assertSame(
            $this->otherCompany->id,
            Role::where('code', 'tenant-role')->value('company_id')
        );
    }

    public function test_superadmin_can_reown_role_to_another_company(): void
    {
        $role = $this->makeRole('lead-a', [], $this->company->id);
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($super)->putJson("/api/roles/{$role->id}", [
            'name' => $role->name, 'code' => 'lead-a', 'status' => 'active',
            'company_id' => $this->otherCompany->id,
        ])->assertOk();

        $this->assertSame($this->otherCompany->id, $role->fresh()->company_id);
    }

    public function test_superadmin_can_promote_role_to_platform(): void
    {
        $role = $this->makeRole('lead-b', [], $this->company->id);
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($super)->putJson("/api/roles/{$role->id}", [
            'name' => $role->name, 'code' => 'lead-b', 'status' => 'active',
            'company_id' => null,
        ])->assertOk();

        $this->assertNull($role->fresh()->company_id);
    }

    public function test_reowning_role_checks_name_in_target_company(): void
    {
        // The name-unique rule must run against the scope the role is
        // moving INTO — company B already holds a 'Sales Lead'.
        Role::create([
            'name' => 'Sales Lead', 'code' => 'lead-b2', 'status' => 'active',
            'company_id' => $this->otherCompany->id,
        ]);
        $role = Role::create([
            'name' => 'Sales Lead', 'code' => 'lead-a2', 'status' => 'active',
            'company_id' => $this->company->id,
        ]);
        $super = $this->makeAdmin(['is_superadmin' => true]);

        $this->actingAs($super)->putJson("/api/roles/{$role->id}", [
            'name' => 'Sales Lead', 'code' => 'lead-a2', 'status' => 'active',
            'company_id' => $this->otherCompany->id,
        ])->assertUnprocessable();

        $this->assertSame($this->company->id, $role->fresh()->company_id);
    }

    // ---------------------------------------------------------------
    // P2/P3 — permission list metadata + SoD conflict feed
    // ---------------------------------------------------------------

    public function test_permissions_index_includes_roles_count(): void
    {
        $perm = Permission::firstOrCreate(
            ['code' => 'users.view'],
            ['name' => 'Users View', 'status' => 'active']
        );
        $this->makeRole('holder', ['users.view'], $this->company->id);

        $this->makeRole('reader', ['permissions.list']);
        $actor = $this->makeUser(['role' => 'reader']);

        $data = $this->actingAs($actor)->getJson('/api/permissions')->assertOk()->json('data');
        $row = collect($data)->firstWhere('code', 'users.view');

        $this->assertSame(1, $row['roles_count']);
    }

    public function test_sod_conflicts_endpoint_lists_pairs_for_assign_holder(): void
    {
        $this->makeRole('grant-mgr', ['permissions.assign', 'permissions.list']);
        $actor = $this->makeUser(['role' => 'grant-mgr']);

        $data = $this->actingAs($actor)
            ->getJson('/api/permissions/sod-conflicts')
            ->assertOk()
            ->json('data');

        $this->assertContains(['expense.create', 'expense.approve'], $data);
        $this->assertContains(['roles.manage', 'permissions.assign'], $data);
    }

    public function test_sod_conflicts_endpoint_denies_without_assign(): void
    {
        $this->makeRole('reader', ['permissions.list']);
        $actor = $this->makeUser(['role' => 'reader']);

        $this->actingAs($actor)
            ->getJson('/api/permissions/sod-conflicts')
            ->assertForbidden();
    }

    public function test_tenant_actor_cannot_reown_their_role(): void
    {
        $role = $this->makeRole('lead-c', [], $this->company->id);
        $admin = $this->makeAdmin(); // tenant admin of $this->company

        $this->actingAs($admin)->putJson("/api/roles/{$role->id}", [
            'name' => 'Renamed Lead', 'code' => 'lead-c', 'status' => 'active',
            'company_id' => $this->otherCompany->id,
        ])->assertOk();

        $fresh = $role->fresh();
        $this->assertSame('Renamed Lead', $fresh->name);
        $this->assertSame($this->company->id, $fresh->company_id);
    }
}
