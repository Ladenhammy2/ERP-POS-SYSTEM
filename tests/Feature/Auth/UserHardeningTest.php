<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class UserHardeningTest extends TestCase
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

    private function makeRole(string $code, array $permissionCodes = [], ?int $companyId = null): Role
    {
        $role = Role::create([
            'name' => ucfirst($code) . '-' . ($companyId ?? 'p'),
            'code' => $code,
            'status' => 'active',
            'company_id' => $companyId,
        ]);

        foreach ($permissionCodes as $code) {
            $perm = Permission::firstOrCreate(
                ['code' => $code],
                ['name' => $code, 'status' => 'active']
            );
            $role->permissions()->attach($perm->id);
        }

        return $role;
    }

    private function makeUser(array $attrs = []): User
    {
        // is_superadmin is guarded (not fillable) — set it via forceFill.
        $super = $attrs['is_superadmin'] ?? null;
        unset($attrs['is_superadmin']);

        $user = User::factory()->create([
            'password' => bcrypt('SecretPass1'),
            'status' => 'active',
            ...$attrs,
        ]);
        if ($super !== null) {
            $user->forceFill(['is_superadmin' => (bool) $super])->save();
        }
        $user->companies()->attach($this->company);

        return $user;
    }

    private function makeAdmin(): User
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);

        return $this->makeUser(['role' => 'admin']);
    }

    private function fakeSessionFor(User $user, string $id = null): string
    {
        $id ??= 'sess-' . uniqid();
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'x',
            'last_activity' => time(),
        ]);

        return $id;
    }

    // ---------------------------------------------------------------
    // U1 — status enforcement
    // ---------------------------------------------------------------

    public function test_inactive_user_cannot_login(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'status' => 'inactive', 'email' => 'gone@x.com']);

        $response = $this->postJson('/api/login', [
            'email' => 'gone@x.com',
            'password' => 'SecretPass1',
        ]);

        $response->assertStatus(403);
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_denied',
            'user_id' => $user->id,
        ]);
    }

    public function test_active_user_can_login(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $this->makeUser(['role' => 'cashier', 'email' => 'live@x.com']);

        $this->postJson('/api/login', [
            'email' => 'live@x.com',
            'password' => 'SecretPass1',
        ])->assertStatus(200)->assertJsonPath('user.email', 'live@x.com');
    }

    public function test_existing_session_dies_when_account_is_deactivated(): void
    {
        $admin = $this->makeAdmin();
        $this->actingAs($admin);

        $this->getJson('/api/user')->assertOk();

        User::where('id', $admin->id)->update(['status' => 'inactive']);
        // actingAs holds the same User instance in the guard — refresh so
        // it reflects the row change (production re-fetches every request).
        $admin->refresh();

        $this->getJson('/api/user')
            ->assertStatus(403)
            ->assertJsonPath('code', 'account_deactivated');
    }

    public function test_deactivation_via_update_purges_sessions(): void
    {
        $admin = $this->makeAdmin();
        $target = $this->makeUser(['role' => 'cashier']);
        $this->makeRole('cashier', ['sales.view']);
        $this->fakeSessionFor($target);

        $this->actingAs($admin)->putJson("/api/users/{$target->id}", [
            'name' => $target->name,
            'email' => $target->email,
            'role' => $target->resolvedRole()?->id ?? $target->role,
            'status' => 'inactive',
        ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
        $this->assertDatabaseHas('users', ['id' => $target->id, 'status' => 'inactive']);
    }

    // ---------------------------------------------------------------
    // U2 — permission assignment subset checks
    // ---------------------------------------------------------------

    private function makePermissionManager(array $extraPermissions = []): User
    {
        $role = $this->makeRole('perm-manager', array_merge(['permissions.assign'], $extraPermissions));

        return $this->makeUser(['role' => 'perm-manager']);
    }

    public function test_assign_rejects_permissions_actor_does_not_hold(): void
    {
        $actor = $this->makePermissionManager();
        $victimRole = $this->makeRole('clerks', [], $this->company->id);
        $foreign = Permission::firstOrCreate(['code' => 'accounting.manage'], ['name' => 'x', 'status' => 'active']);

        $response = $this->actingAs($actor)->postJson('/api/permissions/assign', [
            'role_id' => $victimRole->id,
            'permission_ids' => [$foreign->id],
        ]);

        $response->assertStatus(403);
        $this->assertCount(0, $victimRole->fresh()->permissions);
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'permission',
            'action' => 'denied',
            'user_id' => $actor->id,
        ]);
    }

    public function test_assign_allows_subset_of_actor_permissions(): void
    {
        $actor = $this->makePermissionManager(['sales.view']);
        $role = $this->makeRole('clerks', [], $this->company->id);
        $perm = Permission::where('code', 'sales.view')->first();

        $this->actingAs($actor)->postJson('/api/permissions/assign', [
            'role_id' => $role->id,
            'permission_ids' => [$perm->id],
        ])->assertOk();

        $this->assertEquals([$perm->id], $role->fresh()->permissions->pluck('id')->all());
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'permission',
            'action' => 'updated',
            'subject_id' => $role->id,
        ]);
    }

    public function test_assign_protects_system_roles_from_non_superadmin(): void
    {
        $this->makeRole('admin');
        $adminRole = Role::where('code', 'admin')->first();
        $actor = $this->makePermissionManager(['sales.view']);
        $perm = Permission::where('code', 'sales.view')->first();

        $this->actingAs($actor)->postJson('/api/permissions/assign', [
            'role_id' => $adminRole->id,
            'permission_ids' => [$perm->id],
        ])->assertStatus(403);
    }

    public function test_admin_actor_can_assign_any_permissions(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('clerks', [], $this->company->id);
        $perm = Permission::firstOrCreate(['code' => 'accounting.manage'], ['name' => 'x', 'status' => 'active']);

        $this->actingAs($admin)->postJson('/api/permissions/assign', [
            'role_id' => $role->id,
            'permission_ids' => [$perm->id],
        ])->assertOk();
    }

    // ---------------------------------------------------------------
    // U3 — system role protection
    // ---------------------------------------------------------------

    public function test_tenant_admin_cannot_edit_system_role(): void
    {
        $admin = $this->makeAdmin();
        $adminRole = Role::where('code', 'admin')->first();

        $this->actingAs($admin)->putJson("/api/roles/{$adminRole->id}", [
            'name' => 'Renamed Admin',
            'code' => 'admin',
            'status' => 'active',
        ])->assertStatus(403);

        $this->assertDatabaseHas('roles', ['id' => $adminRole->id, 'name' => 'Admin']);
    }

    public function test_tenant_admin_cannot_delete_system_role(): void
    {
        $admin = $this->makeAdmin();
        $employee = $this->makeRole('employee');

        $this->actingAs($admin)->deleteJson("/api/roles/{$employee->id}")
            ->assertStatus(403);

        $this->assertDatabaseHas('roles', ['id' => $employee->id]);
    }

    public function test_superadmin_can_edit_system_role_but_not_its_code(): void
    {
        $this->makeRole('admin');
        $super = $this->makeUser(['role' => 'admin', 'is_superadmin' => true]);
        $adminRole = Role::where('code', 'admin')->first();

        $this->actingAs($super)->putJson("/api/roles/{$adminRole->id}", [
            'name' => 'Platform Admin',
            'code' => 'admin',
            'status' => 'active',
        ])->assertOk();

        $this->actingAs($super)->putJson("/api/roles/{$adminRole->id}", [
            'name' => 'Platform Admin',
            'code' => 'notadmin',
            'status' => 'active',
        ])->assertStatus(403);
    }

    public function test_role_in_use_cannot_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('cashier', ['sales.view']);
        $this->makeUser(['role' => 'cashier']);

        $this->actingAs($admin)->deleteJson("/api/roles/{$role->id}")
            ->assertStatus(403);
    }

    // ---------------------------------------------------------------
    // Seeded admin credential
    // ---------------------------------------------------------------

    public function test_reseeding_does_not_overwrite_rotated_admin_password(): void
    {
        $existing = User::factory()->create([
            'email' => 'admin@pay.com',
            'password' => bcrypt('MyRotatedPass1'),
        ]);

        $this->seed(AdminUserSeeder::class);

        $this->assertTrue(Hash::check('MyRotatedPass1', $existing->fresh()->password));
    }

    public function test_change_password_updates_password(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/auth/change-password', [
            'current_password' => 'SecretPass1',
            'new_password' => 'BrandNewPass9',
            'new_password_confirmation' => 'BrandNewPass9',
        ])->assertOk();

        $this->assertTrue(Hash::check('BrandNewPass9', $admin->fresh()->password));
    }

    public function test_wrong_current_password_is_rejected(): void
    {
        $admin = $this->makeAdmin();

        $this->actingAs($admin)->postJson('/api/auth/change-password', [
            'current_password' => 'wrong',
            'new_password' => 'BrandNewPass9',
            'new_password_confirmation' => 'BrandNewPass9',
        ])->assertStatus(422);

        $this->assertTrue(Hash::check('SecretPass1', $admin->fresh()->password));
    }

    public function test_admin_password_reset_kills_sessions(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('cashier', ['sales.view']);
        $target = $this->makeUser(['role' => 'cashier']);
        $this->fakeSessionFor($target, 'victim-session');

        $this->actingAs($admin)->putJson("/api/users/{$target->id}", [
            'name' => $target->name,
            'email' => $target->email,
            'password' => 'AdminSetPass1',
            'role' => $role->id,
            'status' => 'active',
        ])->assertOk();

        $this->assertTrue(Hash::check('AdminSetPass1', $target->fresh()->password));
        $this->assertDatabaseMissing('sessions', ['id' => 'victim-session']);
    }

    // ---------------------------------------------------------------
    // U5 — soft delete / offboarding
    // ---------------------------------------------------------------

    public function test_user_delete_soft_deletes_and_preserves_row(): void
    {
        $admin = $this->makeAdmin();
        $role = $this->makeRole('cashier', ['sales.view']);
        $target = $this->makeUser(['role' => 'cashier']);

        $this->actingAs($admin)->deleteJson("/api/users/{$target->id}")->assertOk();

        $this->assertSoftDeleted('users', ['id' => $target->id]);
        $this->assertNotNull($target->fresh()->deleted_at ?? User::withTrashed()->find($target->id)->deleted_at);
    }

    public function test_soft_deleted_user_cannot_login(): void
    {
        $this->makeRole('cashier', ['sales.view']);
        $user = $this->makeUser(['role' => 'cashier', 'email' => 'soft@x.com']);
        $user->delete();

        $this->postJson('/api/login', [
            'email' => 'soft@x.com',
            'password' => 'SecretPass1',
        ])->assertStatus(401);
    }

    // ---------------------------------------------------------------
    // U6 — session revocation
    // ---------------------------------------------------------------

    public function test_password_change_kills_other_sessions_but_keeps_current(): void
    {
        $admin = $this->makeAdmin();
        $this->fakeSessionFor($admin, 'other-device');

        $this->actingAs($admin)->postJson('/api/auth/change-password', [
            'current_password' => 'SecretPass1',
            'new_password' => 'BrandNewPass9',
            'new_password_confirmation' => 'BrandNewPass9',
        ])->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
        // The request itself still works — the caller stays logged in.
        $this->getJson('/api/user')->assertOk();
    }

    public function test_user_delete_purges_sessions(): void
    {
        $admin = $this->makeAdmin();
        $target = $this->makeUser(['role' => 'cashier']);
        $this->fakeSessionFor($target, 'dead-session');

        $this->actingAs($admin)->deleteJson("/api/users/{$target->id}")->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'dead-session']);
    }

    public function test_bootstrap_admin_editable_only_by_superadmin(): void
    {
        $admin = $this->makeAdmin();
        $bootstrap = $this->makeUser(['email' => 'admin@pay.com', 'role' => 'admin']);
        $role = $this->makeRole('cashier', ['sales.view']);

        // Tenant admin: blocked.
        $this->actingAs($admin)->putJson("/api/users/{$bootstrap->id}", [
            'name' => 'Taken Over',
            'email' => 'admin@pay.com',
            'role' => $role->id,
            'status' => 'active',
        ])->assertStatus(403);

        // Platform owner: allowed.
        $super = $this->makeUser(['role' => 'admin', 'is_superadmin' => true]);
        $this->actingAs($super)->putJson("/api/users/{$bootstrap->id}", [
            'name' => 'Bootstrap Admin',
            'email' => 'admin@pay.com',
            'role' => $role->id,
            'status' => 'inactive',
        ])->assertOk();
    }
}
