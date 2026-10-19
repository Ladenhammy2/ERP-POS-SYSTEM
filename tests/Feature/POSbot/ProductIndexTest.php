<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class ProductIndexTest extends TestCase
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

    private function makeProduct(Company $company, array $attributes): Product
    {
        return Product::create(array_merge([
            'company_id' => $company->id,
            'type' => 'physical',
            'track_stock' => true,
            'is_active' => true,
        ], $attributes));
    }

    public function test_product_index_returns_paginated_products(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $this->makeProduct($company, ['name' => 'Beta Product', 'sku' => 'SKU-002']);
        $this->makeProduct($company, ['name' => 'Alpha Product', 'sku' => 'SKU-001']);
        $this->makeProduct($company, ['name' => 'Gamma Product', 'sku' => 'SKU-003']);

        $response = $this->actingAs($user)->get('/api/products?per_page=2&page=2');

        $response->assertOk()
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('total', 3)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Gamma Product');
    }

    public function test_product_index_filters_and_sorts_server_side(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $this->makeProduct($company, [
            'name' => 'Active Hammer',
            'sku' => 'HAM-001',
            'type' => 'physical',
            'is_active' => true,
        ]);
        $this->makeProduct($company, [
            'name' => 'Inactive Hammer',
            'sku' => 'HAM-002',
            'type' => 'physical',
            'is_active' => false,
        ]);
        $this->makeProduct($company, [
            'name' => 'Consulting Service',
            'sku' => 'SVC-001',
            'type' => 'service',
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)->get('/api/products?search=Hammer&type=physical&is_active=1&sort=sku&dir=desc');

        $response->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.sku', 'HAM-001')
            ->assertJsonPath('data.0.is_active', true);
    }

    public function test_product_index_exports_the_filtered_result_server_side(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $this->makeProduct($company, ['name' => 'Export Product', 'sku' => 'EXP-001']);
        $this->makeProduct($company, ['name' => 'Other Product', 'sku' => 'OTH-001']);

        $response = $this->actingAs($user)->get('/api/products?search=Export&export=json');

        $response->assertOk();
        $payload = json_decode($response->streamedContent(), true);

        $this->assertCount(1, $payload);
        $this->assertSame('EXP-001', $payload[0]['SKU']);
    }

    public function test_product_index_hydrates_only_selected_location_stock(): void
    {
        [$user, $company] = $this->setupCompanyScope();
        $product = $this->makeProduct($company, ['name' => 'Tracked Product', 'sku' => 'TRK-001']);

        MasterProductStock::create([
            'company_id' => $company->id,
            'branch_id' => null,
            'product_id' => $product->id,
            'quantity' => 12,
            'reserved_quantity' => 0,
            'available_quantity' => 12,
        ]);

        $response = $this->actingAs($user)->get('/api/products?branch_id=0&per_page=10');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $product->id)
            ->assertJsonPath('data.0.master_product_stock.quantity', '12.0000');
    }
}
