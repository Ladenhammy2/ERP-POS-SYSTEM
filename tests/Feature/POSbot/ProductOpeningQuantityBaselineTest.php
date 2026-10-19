<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * products.opening_quantity is the opening-stock baseline maintained by
 * OpeningStockController — it must not be writable through the normal
 * product create/update payload (P2), or stock reconciliation can be
 * silently re-based.
 */
class ProductOpeningQuantityBaselineTest extends TestCase
{
    use RefreshDatabase;

    private function setupCompanyScope(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);

        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    public function test_create_ignores_opening_quantity_payload(): void
    {
        [$user] = $this->setupCompanyScope();

        $response = $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Baseline Product',
            'opening_quantity' => 500,
        ]);

        $response->assertStatus(201);
        $product = Product::where('name', 'Baseline Product')->firstOrFail();
        $this->assertEquals(0, (float) $product->opening_quantity);
    }

    public function test_update_ignores_opening_quantity_payload(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Baseline Edit',
            'sku' => 'SKU-BL',
            'opening_quantity' => 12,
        ]);

        $this->actingAs($user)->putJson("/api/products/{$product->id}", [
            'name' => 'Baseline Edit',
            'opening_quantity' => 9999,
        ])->assertStatus(200);

        $this->assertEquals(12, (float) $product->fresh()->opening_quantity);
    }
}
