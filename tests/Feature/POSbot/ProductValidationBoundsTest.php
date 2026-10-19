<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Catalog validation hardening (P6-P10):
 *  - duplicate sku returns a friendly 422 instead of a DB unique-violation 500
 *  - image must be a real http(s) URL — free-form strings are rejected
 *  - price/percent/quantity fields have upper bounds
 *  - description and JSON arrays are size-capped
 *  - getLocations only lists branches the actor can access
 */
class ProductValidationBoundsTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $admin->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$admin, $company];
    }

    public function test_duplicate_sku_returns_422_on_create(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'First',
            'sku' => 'DUP-SKU',
        ])->assertStatus(201);

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Second',
            'sku' => 'DUP-SKU',
        ])->assertStatus(422)->assertJsonValidationErrors('sku');
    }

    public function test_duplicate_sku_returns_422_on_update_but_self_ok(): void
    {
        [$user, $company] = $this->setupScope();

        $a = Product::create(['company_id' => $company->id, 'name' => 'A', 'sku' => 'SKU-1']);
        $b = Product::create(['company_id' => $company->id, 'name' => 'B', 'sku' => 'SKU-2']);

        $this->actingAs($user)->putJson("/api/products/{$b->id}", [
            'name' => 'B',
            'sku' => 'SKU-1',
        ])->assertStatus(422);

        $this->actingAs($user)->putJson("/api/products/{$a->id}", [
            'name' => 'A Renamed',
            'sku' => 'SKU-1',
        ])->assertStatus(200);
    }

    public function test_image_must_be_http_url(): void
    {
        [$user] = $this->setupScope();

        foreach (['javascript:alert(1)', 'data:image/png;base64,AAAA', 'ftp://evil.example/x', 'not a url'] as $bad) {
            $this->actingAs($user)->postJson('/api/products', [
                'name' => 'Img ' . uniqid(),
                'image' => $bad,
            ])->assertStatus(422)->assertJsonValidationErrors('image');
        }

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Good Image',
            'image' => 'https://cdn.example.com/p.png',
        ])->assertStatus(201);
    }

    public function test_price_and_quantity_upper_bounds(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Too Expensive',
            'cost_price' => 999999999999,
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Too Much Reorder',
            'reorder_level' => 999999999999,
        ])->assertStatus(422);

        // Boundary values still pass.
        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Boundary OK',
            'cost_price' => '99999999.9999',
            'selling_price' => '99999999.9999',
        ])->assertStatus(201);
    }

    public function test_description_and_json_fields_are_capped(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Huge Desc',
            'description' => str_repeat('x', 5001),
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Huge Variants',
            'has_variants' => true,
            'variant_data' => array_fill(0, 101, ['sku' => 'V']),
        ])->assertStatus(422);

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Huge Tiers',
            'wholesale_tiers' => array_fill(0, 21, ['min_qty' => 1]),
        ])->assertStatus(422);
    }

    public function test_get_locations_only_lists_accessible_branches(): void
    {
        [, $company] = $this->setupScope();

        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'Alpha', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'Beta', 'is_active' => true]);

        $role = Role::create(['name' => 'Viewer', 'code' => 'viewer_l', 'status' => 'active']);
        $role->permissions()->attach(
            Permission::firstOrCreate(['code' => 'products.view'], ['name' => 'products.view', 'status' => 'active'])
        );
        $restricted = User::factory()->create(['role' => 'viewer_l']);
        $restricted->branches()->attach($branchA); // branch-restricted, no company row

        $response = $this->actingAs($restricted)->getJson('/api/products/locations');

        $response->assertStatus(200);
        $ids = collect($response->json('data'))->pluck('id');
        $this->assertContains($branchA->id, $ids);
        $this->assertNotContains($branchB->id, $ids);
        // Branch-restricted users never see the company-level pseudo-location.
        $this->assertNotContains(0, $ids);
    }
}
