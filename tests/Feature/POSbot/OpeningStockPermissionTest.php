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
 * The opening-stock endpoints all map to the dedicated
 * products.opening_stock grant. Previously writes (POST/PUT/DELETE)
 * required products.manage while reads needed products.opening_stock —
 * a holder of the feature grant could open the page but every save
 * 403'd. products.manage keeps working via the {ns}.manage expansion.
 */
class OpeningStockPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(array $permissionCodes): array
    {
        $role = Role::create(['name' => 'Stock Clerk', 'code' => 'clerk_' . uniqid(), 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $role->code]);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);
        Session::put('current_branch_id', $branch->id);

        return [$user, $company, $branch];
    }

    private function makeProduct(Company $company): Product
    {
        return Product::create([
            'company_id' => $company->id,
            'name' => 'Widget ' . uniqid(),
            'sku' => 'SKU-' . uniqid(),
            'type' => 'physical',
            'cost_price' => 5,
            'selling_price' => 10,
            'track_stock' => true,
            'is_active' => true,
        ]);
    }

    private function storePayload(Product $product, Branch $branch): array
    {
        return [
            'branch_id' => $branch->id,
            'product_id' => $product->id,
            'entry_date' => '2026-10-30',
            'status' => 'draft',
            'items' => [[
                'quantity' => 4,
                'unit_cost' => 5,
            ]],
        ];
    }

    public function test_opening_stock_holder_can_read_and_write(): void
    {
        [$user, $company, $branch] = $this->setupScope(['products.opening_stock']);
        $product = $this->makeProduct($company);

        $this->actingAs($user)->getJson('/api/opening-stock')->assertStatus(200);
        $this->actingAs($user)->getJson('/api/opening-stock/next-reference')->assertStatus(200);

        $this->actingAs($user)
            ->postJson('/api/opening-stock', $this->storePayload($product, $branch))
            ->assertStatus(201);
    }

    public function test_user_without_the_grant_is_denied_everywhere(): void
    {
        [$user, $company, $branch] = $this->setupScope([]);
        $product = $this->makeProduct($company);

        $this->actingAs($user)->getJson('/api/opening-stock')->assertStatus(403);
        $this->actingAs($user)
            ->postJson('/api/opening-stock', $this->storePayload($product, $branch))
            ->assertStatus(403);
    }

    public function test_products_manage_still_covers_opening_stock(): void
    {
        [$user, $company, $branch] = $this->setupScope(['products.manage']);
        $product = $this->makeProduct($company);

        $this->actingAs($user)->getJson('/api/opening-stock')->assertStatus(200);
        $this->actingAs($user)
            ->postJson('/api/opening-stock', $this->storePayload($product, $branch))
            ->assertStatus(201);
    }
}
