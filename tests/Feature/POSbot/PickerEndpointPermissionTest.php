<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * api/customers/search and api/suppliers/search expose party names, codes
 * and phone numbers — they are gated to the permissions whose features
 * actually consume the pickers. Permissionless staff (e.g. an employee
 * whose role only covers the self-service portal) use the minimal
 * api/self/customers endpoints, which return id/name/code only.
 */
class PickerEndpointPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function setupUser(array $permCodes): array
    {
        $role = Role::create([
            'name' => 'Test Role ' . implode(',', $permCodes),
            'code' => 'test_role_' . md5(implode(',', $permCodes)),
            'status' => 'active',
        ]);
        foreach ($permCodes as $code) {
            $role->permissions()->attach(
                Permission::create(['name' => $code, 'code' => $code])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    public function test_user_without_party_permissions_cannot_search_customers(): void
    {
        [$user] = $this->setupUser(['weekly_plan.view']);

        $this->actingAs($user)
            ->getJson('/api/customers/search?search=a')
            ->assertStatus(403);
    }

    public function test_user_without_party_permissions_cannot_search_suppliers(): void
    {
        [$user] = $this->setupUser(['weekly_plan.view']);

        $this->actingAs($user)
            ->getJson('/api/suppliers/search?search=a')
            ->assertStatus(403);
    }

    public function test_sales_create_user_can_search_customers(): void
    {
        [$user, $company] = $this->setupUser(['sales.create']);
        Customer::create([
            'company_id' => $company->id,
            'name' => 'Picker Customer',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/customers/search?search=Picker');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Picker Customer');
    }

    public function test_purchase_user_can_search_suppliers(): void
    {
        [$user, $company] = $this->setupUser(['purchases.order.create']);
        Supplier::create([
            'company_id' => $company->id,
            'name' => 'Picker Supplier',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/suppliers/search?search=Picker');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Picker Supplier');
    }

    public function test_self_customer_picker_is_open_but_minimal(): void
    {
        [$user, $company] = $this->setupUser(['weekly_plan.view']);
        Customer::create([
            'company_id' => $company->id,
            'name' => 'Site Customer',
            'phone' => '0777000111',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/self/customers/search?search=Site');

        // Open to any authenticated user, but never leaks phone/email.
        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Site Customer')
            ->assertJsonMissingPath('data.0.phone')
            ->assertJsonMissingPath('data.0.email');
    }

    public function test_self_customer_resolves_by_name_for_stored_values(): void
    {
        [$user, $company] = $this->setupUser(['weekly_plan.view']);
        Customer::create([
            'company_id' => $company->id,
            'name' => 'Stored Customer',
            'code' => 'CU-9',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/self/customers/' . rawurlencode('Stored Customer'));

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Stored Customer')
            ->assertJsonPath('data.code', 'CU-9');
    }
}
