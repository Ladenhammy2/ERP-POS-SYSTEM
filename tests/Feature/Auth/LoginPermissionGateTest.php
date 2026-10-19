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
            'password' => bcrypt('correct-password'),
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
            'password' => 'correct-password',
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
            'password' => 'correct-password',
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
            'password' => 'correct-password',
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
            'password' => 'correct-password',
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
            'password' => 'correct-password',
        ]);

        $response->assertStatus(403);
        $this->assertGuest();
    }
}
