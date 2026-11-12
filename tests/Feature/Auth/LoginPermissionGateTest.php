<?php

namespace Tests\Feature\Auth;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class LoginPermissionGateTest extends TestCase
{
    use RefreshDatabase;

    private function setupUser(string $roleCode): array
    {
        $role = Role::create([
            'name' => ucfirst($roleCode),
            'code' => $roleCode,
            'status' => 'active',
        ]);

        $user = User::factory()->create([
            'role' => $roleCode,
            'email' => $roleCode . '@example.com',
            'password' => bcrypt('C0r!pw1'),
        ]);

        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $role];
    }

    public function test_login_denied_when_role_has_no_permissions(): void
    {
        [$user] = $this->setupUser('cashier');

        $response = $this->postJson('/api/login', [
            'email' => 'cashier@example.com',
            'password' => 'C0r!pw1',
        ]);

        $response->assertStatus(403);
        $response->assertJsonPath('message', 'Your account has no permissions assigned. Contact an administrator.');
        $this->assertGuest();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'auth',
            'action' => 'login_denied',
            'user_id' => $user->id,
        ]);
    }

    public function test_employee_role_with_no_permissions_can_login(): void
    {
        $this->setupUser('employee');

        $response = $this->postJson('/api/login', [
            'email' => 'employee@example.com',
            'password' => 'C0r!pw1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('message', 'Login successful');
        $response->assertJsonPath('user.is_employee', true);
    }

    public function test_admin_with_no_permissions_can_login(): void
    {
        $this->setupUser('admin');

        $response = $this->postJson('/api/login', [
            'email' => 'admin@example.com',
            'password' => 'C0r!pw1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('user.is_admin', true);
    }

    public function test_user_with_permissions_can_login(): void
    {
        [$user, $role] = $this->setupUser('cashier');

        $permission = Permission::create([
            'name' => 'View Sales',
            'code' => 'sales.view',
            'status' => 'active',
        ]);
        $role->permissions()->attach($permission);

        $response = $this->postJson('/api/login', [
            'email' => 'cashier@example.com',
            'password' => 'C0r!pw1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('user.is_admin', false);
        $response->assertJsonPath('user.permissions.0', 'sales.view');
    }

    public function test_role_with_only_inactive_permissions_is_denied(): void
    {
        [$user, $role] = $this->setupUser('cashier');

        $permission = Permission::create([
            'name' => 'View Sales',
            'code' => 'sales.view',
            'status' => 'inactive',
        ]);
        $role->permissions()->attach($permission);

        $response = $this->postJson('/api/login', [
            'email' => 'cashier@example.com',
            'password' => 'C0r!pw1',
        ]);

        $response->assertStatus(403);
        $this->assertGuest();
    }

    public function test_superadmin_lands_on_attached_company_not_alphabetical_first(): void
    {
        // 'AAA Rentals' sorts before 'ZZZ Seeded' — the attachment must
        // win, so the seeded default tenant stays the landing company
        // even after a rename changes sort order.
        $other = Company::create([
            'name' => 'AAA Rentals', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        $seeded = Company::create([
            'name' => 'ZZZ Seeded', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);

        $super = User::factory()->create([
            'email' => 'owner@example.com',
            'password' => bcrypt('C0r!pw1'),
            'role' => 'admin',
        ]);
        $super->forceFill(['is_superadmin' => true])->save();
        $super->companies()->attach($seeded->id);

        $this->assertSame($seeded->id, $super->accessibleCompanies()->first()->id);

        $response = $this->postJson('/api/login', [
            'email' => 'owner@example.com',
            'password' => 'C0r!pw1',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.current_company_id', $seeded->id);

        // The other tenant is still reachable — attachment only reorders.
        $this->assertContains(
            $other->id,
            collect($response->json('user.companies'))->pluck('id')
        );
    }
}
