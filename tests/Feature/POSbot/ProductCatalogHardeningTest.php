<?php

namespace Tests\Feature\POSbot;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductUnit;
use App\Models\POSbot\TaxRate;
use App\Models\POSbot\WarrantyPolicy;
use App\Models\Role;
use App\Models\User;
use App\Services\POSbot\ProductImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Catalog hardening regression tests:
 *  - P5: cost/margin fields are gated behind products.view on the
 *    sale/quotation/proforma product-search endpoints — a cashier holding
 *    only sales.create must not see cost_price or batch unit_cost.
 *  - P4: the product importer may only auto-create taxonomy rows
 *    (category/brand/unit) when the actor holds the matching
 *    *_categories/*.create permission, and imports are row-capped.
 */
class ProductCatalogHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function setupScope(): array
    {
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Main', 'is_active' => true]);

        Session::put('current_company_id', $company->id);

        return [$company, $branch];
    }

    private function makeUser(Company $company, string $roleCode, array $permissionCodes): User
    {
        $role = Role::create(['name' => ucfirst($roleCode), 'code' => $roleCode, 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => $roleCode]);
        $user->companies()->attach($company);

        return $user;
    }

    private function makeCsv(array $headers, array $rows): UploadedFile
    {
        $csv = implode(',', array_map(fn ($h) => '"' . $h . '"', $headers)) . "\n";
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(fn ($v) => '"' . str_replace('"', '""', (string) $v) . '"', $row)) . "\n";
        }

        $tmp = tempnam(sys_get_temp_dir(), 'import_') . '.csv';
        file_put_contents($tmp, $csv);

        return new UploadedFile($tmp, 'products.csv', 'text/csv', null, true);
    }

    // ─── P5: cost data gated behind products.view ────────────────────────

    public function test_sale_search_products_hides_cost_from_cashier(): void
    {
        [$company, $branch] = $this->setupScope();

        $cashier = $this->makeUser($company, 'cashier_a', ['sales.create']);

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Widget Search',
            'sku' => 'SKU-WS',
            'type' => 'physical',
            'cost_price' => 42.50,
            'selling_price' => 99,
            'lot_batch_tracking' => true,
            'is_active' => true,
        ]);
        ProductBatch::create([
            'company_id' => $company->id,
            'product_id' => $product->id,
            'batch_number' => 'B-LEAK',
            'initial_quantity' => 10,
            'current_quantity' => 10,
            'unit_cost' => 37.25,
        ]);

        $response = $this->actingAs($cashier)
            ->getJson('/api/sales/search-products?search=Widget');

        $response->assertStatus(200);
        $row = collect($response->json('data'))->firstWhere('id', $product->id);
        $this->assertNotNull($row);
        $this->assertSame(99.0, (float) $row['selling_price']);
        $this->assertNull($row['cost_price']);
        $this->assertNull($row['batches'][0]['unit_cost']);
    }

    public function test_sale_search_products_shows_cost_to_products_view_holder(): void
    {
        [$company] = $this->setupScope();

        $manager = $this->makeUser($company, 'manager_a', ['sales.create', 'products.view']);

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Widget Cost',
            'sku' => 'SKU-WC',
            'type' => 'physical',
            'cost_price' => 42.50,
            'selling_price' => 99,
            'is_active' => true,
        ]);

        $response = $this->actingAs($manager)
            ->getJson('/api/sales/search-products?search=Widget');

        $row = collect($response->json('data'))->firstWhere('id', $product->id);
        $this->assertEquals(42.50, (float) $row['cost_price']);
    }

    public function test_quotation_and_proforma_search_hide_cost_from_cashier(): void
    {
        [$company] = $this->setupScope();

        $salesClerk = $this->makeUser($company, 'clerk_a', ['quotations.create', 'proforma.create']);

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'Quote Widget',
            'sku' => 'SKU-QW',
            'type' => 'physical',
            'cost_price' => 33.33,
            'selling_price' => 80,
            'is_active' => true,
        ]);

        foreach (['/api/quotations/search-products', '/api/proformas/search-products'] as $endpoint) {
            $response = $this->actingAs($salesClerk)
                ->getJson($endpoint . '?search=Quote');
            $response->assertStatus(200);
            $row = collect($response->json('data'))->firstWhere('id', $product->id);
            $this->assertNull($row['cost_price'], "{$endpoint} leaked cost_price");
        }
    }

    // ─── P4: import taxonomy gate + row cap ──────────────────────────────

    public function test_import_rejects_unknown_taxonomy_without_create_permission(): void
    {
        [$company] = $this->setupScope();

        $importer = $this->makeUser($company, 'importer_a', ['products.import']);

        $file = $this->makeCsv(
            ['name', 'sku', 'category', 'brand'],
            [['Needs Taxonomy', 'SKU-TAX', 'Phantom Category', 'Phantom Brand']],
        );

        $response = $this->actingAs($importer)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 0);
        $response->assertJsonPath('summary.failed', 1);

        // Nothing was minted — the importer lacks product_categories.create.
        $this->assertEquals(0, ProductCategory::count());
        $this->assertDatabaseMissing('products', ['sku' => 'SKU-TAX']);

        $messages = collect($response->json('summary.errors'))->pluck('message')->implode(' ');
        $this->assertStringContainsString('product_categories.create', $messages);
    }

    public function test_import_auto_creates_taxonomy_with_create_permission(): void
    {
        [$company] = $this->setupScope();

        $importer = $this->makeUser($company, 'importer_b', [
            'products.import',
            'product_categories.create',
            'product_brands.create',
            'product_units.create',
        ]);

        $file = $this->makeCsv(
            ['name', 'sku', 'category', 'brand', 'unit'],
            [['Allowed Taxonomy', 'SKU-OK', 'NewCat', 'NewBrand', 'NewUnit']],
        );

        $response = $this->actingAs($importer)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('product_categories', [
            'company_id' => $company->id,
            'name' => 'NewCat',
        ]);
    }

    public function test_import_row_cap_rejects_oversized_batches(): void
    {
        [$company] = $this->setupScope();

        $admin = User::factory()->create(['role' => 'admin']);
        $admin->companies()->attach($company);
        $this->actingAs($admin);

        // 5001 stub rows — the service must refuse before touching the DB.
        $rows = array_fill(0, 5001, ['name' => 'Bulk', 'sku' => '']);

        $summary = app(ProductImportService::class)->import($rows, skipErrors: true);

        $this->assertSame(0, $summary['created']);
        $this->assertStringContainsString('row limit', $summary['errors'][0]['message']);
        $this->assertEquals(0, Product::count());
    }

    // ─── Category parent guards are server-side ────────────────────────

    private function makeCategory(Company $company, string $name, ?int $parentId = null): ProductCategory
    {
        return ProductCategory::create([
            'company_id' => $company->id,
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name),
            'parent_id' => $parentId,
            'is_active' => true,
        ]);
    }

    public function test_category_update_rejects_self_parent(): void
    {
        [$company] = $this->setupScope();
        $editor = $this->makeUser($company, 'editor_a', ['product_categories.edit']);

        $cat = $this->makeCategory($company, 'Beverages');

        $response = $this->actingAs($editor)->putJson("/api/product-categories/{$cat->id}", [
            'name' => 'Beverages',
            'parent_id' => $cat->id,
        ]);

        $response->assertStatus(422);
        $this->assertNull($cat->fresh()->parent_id);
    }

    public function test_category_update_rejects_reparent_under_descendant(): void
    {
        [$company] = $this->setupScope();
        $editor = $this->makeUser($company, 'editor_b', ['product_categories.edit']);

        $a = $this->makeCategory($company, 'Root');
        $b = $this->makeCategory($company, 'Mid', $a->id);
        $c = $this->makeCategory($company, 'Leaf', $b->id);

        // Reparenting Root under its own grandchild would cycle A→B→C→A.
        $response = $this->actingAs($editor)->putJson("/api/product-categories/{$a->id}", [
            'name' => 'Root',
            'parent_id' => $c->id,
        ]);

        $response->assertStatus(422);
        $this->assertNull($a->fresh()->parent_id);
    }

    public function test_category_update_allows_valid_reparent(): void
    {
        [$company] = $this->setupScope();
        $editor = $this->makeUser($company, 'editor_c', ['product_categories.edit']);

        $a = $this->makeCategory($company, 'Soda');
        $b = $this->makeCategory($company, 'Drinks');

        $response = $this->actingAs($editor)->putJson("/api/product-categories/{$a->id}", [
            'name' => 'Soda',
            'parent_id' => $b->id,
        ]);

        $response->assertStatus(200);
        $this->assertSame($b->id, $a->fresh()->parent_id);
    }

    // ─── Lookup deletes are usage-checked (no silent nullOnDelete) ─────

    public function test_lookup_deletes_blocked_when_in_use_by_products(): void
    {
        [$company] = $this->setupScope();
        $deleter = $this->makeUser($company, 'del_all', [
            'product_categories.delete', 'product_brands.delete',
            'product_units.delete', 'product_warranties.delete', 'tax_rates.delete',
        ]);

        $cat = $this->makeCategory($company, 'Used Cat');
        $brand = ProductBrand::create(['company_id' => $company->id, 'name' => 'Used Brand', 'is_active' => true]);
        $unit = ProductUnit::create(['company_id' => $company->id, 'name' => 'Used Unit', 'short_name' => 'UU', 'is_active' => true]);
        $warranty = WarrantyPolicy::create([
            'company_id' => $company->id, 'name' => 'Used Warranty',
            'type' => 'manufacturer', 'duration_value' => 12, 'duration_unit' => 'months',
            'is_active' => true,
        ]);
        $rate = TaxRate::create(['company_id' => $company->id, 'name' => 'Used Rate', 'rate' => 10, 'is_active' => true]);

        Product::create([
            'company_id' => $company->id, 'name' => 'Product', 'sku' => 'P-USE',
            'category_id' => $cat->id, 'brand_id' => $brand->id, 'unit_id' => $unit->id,
            'warranty_policy_id' => $warranty->id, 'tax_rate_id' => $rate->id,
        ]);

        $this->actingAs($deleter)->deleteJson("/api/product-categories/{$cat->id}")->assertStatus(422);
        $this->actingAs($deleter)->deleteJson("/api/product-brands/{$brand->id}")->assertStatus(422);
        $this->actingAs($deleter)->deleteJson("/api/product-units/{$unit->id}")->assertStatus(422);
        $this->actingAs($deleter)->deleteJson("/api/warranty-policies/{$warranty->id}")->assertStatus(422);
        $this->actingAs($deleter)->deleteJson("/api/tax-rates/{$rate->id}")->assertStatus(422);

        // Nothing was deleted — no silent FK nulling happened.
        $product = Product::where('sku', 'P-USE')->first();
        $this->assertSame($cat->id, $product->category_id);
        $this->assertSame($rate->id, $product->tax_rate_id);
    }

    public function test_lookup_delete_blocked_by_trashed_product(): void
    {
        [$company] = $this->setupScope();
        $deleter = $this->makeUser($company, 'del_trash', ['product_categories.delete']);

        $cat = $this->makeCategory($company, 'Bin Cat');
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Trashed P', 'sku' => 'P-TR',
            'category_id' => $cat->id,
        ]);
        $product->delete();

        // A product in the Recycle Bin still carries the FK — deleting the
        // category would silently strip it there too, so it still blocks.
        $this->actingAs($deleter)->deleteJson("/api/product-categories/{$cat->id}")
            ->assertStatus(422);
        $this->assertNotNull($cat->fresh());
    }

    public function test_category_delete_blocked_when_it_has_children(): void
    {
        [$company] = $this->setupScope();
        $deleter = $this->makeUser($company, 'del_kids', ['product_categories.delete']);

        $parent = $this->makeCategory($company, 'Parent');
        $this->makeCategory($company, 'Child', $parent->id);

        $this->actingAs($deleter)->deleteJson("/api/product-categories/{$parent->id}")
            ->assertStatus(422);
        $this->assertNotNull($parent->fresh());
    }

    public function test_unused_lookups_can_still_be_deleted(): void
    {
        [$company] = $this->setupScope();
        $deleter = $this->makeUser($company, 'del_free', [
            'product_categories.delete', 'product_brands.delete', 'tax_rates.delete',
        ]);

        $cat = $this->makeCategory($company, 'Free Cat');
        $brand = ProductBrand::create(['company_id' => $company->id, 'name' => 'Free Brand', 'is_active' => true]);
        $rate = TaxRate::create(['company_id' => $company->id, 'name' => 'Free Rate', 'rate' => 5, 'is_active' => true]);

        $this->actingAs($deleter)->deleteJson("/api/product-categories/{$cat->id}")->assertStatus(200);
        $this->actingAs($deleter)->deleteJson("/api/product-brands/{$brand->id}")->assertStatus(200);
        $this->actingAs($deleter)->deleteJson("/api/tax-rates/{$rate->id}")->assertStatus(200);
    }
}
