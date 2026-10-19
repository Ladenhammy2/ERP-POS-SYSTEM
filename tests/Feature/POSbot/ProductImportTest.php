<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductUnit;
use App\Models\POSbot\MasterProductStock;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

class ProductImportTest extends TestCase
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

    public function test_template_endpoint_returns_csv_download(): void
    {
        [$user] = $this->setupCompanyScope();

        $response = $this->actingAs($user)->get('/api/products/import-template');

        $response->assertStatus(200);
        $response->assertHeader('content-type', 'text/csv;charset=utf-8');
        $response->assertHeader('content-disposition', 'attachment; filename=product-import-template.csv');
    }

    public function test_valid_csv_import_creates_products(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'type', 'cost_price', 'selling_price', 'tax_class', 'is_active'];
        $rows = [
            ['Test Product A', 'SKU-001', 'physical', '10.00', '15.00', 'standard', 'yes'],
            ['Test Product B', 'SKU-002', 'physical', '20.00', '30.00', 'standard', 'yes'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('summary.created', 2);
        $response->assertJsonPath('summary.failed', 0);

        $this->assertDatabaseHas('products', [
            'company_id' => $company->id,
            'sku' => 'SKU-001',
            'name' => 'Test Product A',
        ]);
        $this->assertDatabaseHas('products', [
            'company_id' => $company->id,
            'sku' => 'SKU-002',
            'name' => 'Test Product B',
        ]);
    }

    public function test_import_respects_company_scope(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        // Create a product in a different company with the same SKU.
        $otherCompany = Company::create(['name' => 'Other Co', 'is_active' => true]);
        Product::withoutGlobalScope('company')->create([
            'company_id' => $otherCompany->id,
            'name' => 'Other Product',
            'sku' => 'SHARED-SKU',
        ]);

        $headers = ['name', 'sku'];
        $rows = [
            ['My Product', 'SHARED-SKU'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        // The SKU is unique per company, so importing the same SKU into a
        // different company should succeed.
        $response->assertJsonPath('summary.failed', 0);
        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('products', [
            'company_id' => $company->id,
            'sku' => 'SHARED-SKU',
            'name' => 'My Product',
        ]);
    }

    public function test_duplicate_sku_in_create_only_mode_fails(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        Product::create([
            'company_id' => $company->id,
            'name' => 'Existing Product',
            'sku' => 'DUP-001',
        ]);

        $headers = ['name', 'sku'];
        $rows = [
            ['New Product', 'DUP-001'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.failed', 1);
        $response->assertJsonPath('summary.created', 0);
    }

    public function test_invalid_lookup_value_fails_row(): void
    {
        [$user] = $this->setupCompanyScope();

        // Supplier is not auto-created during import, so a nonexistent
        // supplier should fail the row.
        $headers = ['name', 'sku', 'supplier'];
        $rows = [
            ['Test Product', 'SKU-LOOKUP', 'Nonexistent Supplier'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.failed', 1);
        $response->assertJsonPath('summary.created', 0);
    }

    public function test_invalid_enum_value_fails_validation(): void
    {
        [$user] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'type'];
        $rows = [
            ['Bad Type Product', 'SKU-BADTYPE', 'invalid_type'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.failed', 1);
    }

    public function test_blank_sku_auto_generates(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name'];
        $rows = [
            ['Auto SKU Product'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('products', [
            'company_id' => $company->id,
            'name' => 'Auto SKU Product',
            'sku' => 'PRD-0001',
        ]);
    }

    public function test_category_lookup_resolves_correctly(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $category = ProductCategory::create([
            'company_id' => $company->id,
            'name' => 'Beverages',
            'is_active' => true,
        ]);

        $headers = ['name', 'sku', 'category'];
        $rows = [
            ['Cola', 'SKU-CAT', 'Beverages'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseHas('products', [
            'company_id' => $company->id,
            'sku' => 'SKU-CAT',
            'category_id' => $category->id,
        ]);
    }

    public function test_category_brand_unit_auto_created_when_missing(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'category', 'brand', 'unit'];
        $rows = [
            ['Auto Lookup Product', 'SKU-AUTO', 'New Category', 'New Brand', 'New Unit'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);

        // Category, brand, and unit should have been auto-created.
        $this->assertDatabaseHas('product_categories', [
            'company_id' => $company->id,
            'name' => 'New Category',
        ]);
        $this->assertDatabaseHas('product_brands', [
            'company_id' => $company->id,
            'name' => 'New Brand',
        ]);
        $this->assertDatabaseHas('product_units', [
            'company_id' => $company->id,
            'name' => 'New Unit',
        ]);

        // The product should be linked to the newly created records.
        $category = ProductCategory::where('company_id', $company->id)->where('name', 'New Category')->first();
        $brand = ProductBrand::where('company_id', $company->id)->where('name', 'New Brand')->first();
        $unit = ProductUnit::where('company_id', $company->id)->where('name', 'New Unit')->first();

        $this->assertDatabaseHas('products', [
            'company_id' => $company->id,
            'sku' => 'SKU-AUTO',
            'category_id' => $category->id,
            'brand_id' => $brand->id,
            'unit_id' => $unit->id,
        ]);
    }

    public function test_reused_lookup_not_duplicated_in_batch(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'category'];
        $rows = [
            ['Product A', 'SKU-A', 'Shared Category'],
            ['Product B', 'SKU-B', 'Shared Category'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.created', 2);

        // Only one category record should exist, reused by both products.
        $this->assertEquals(1, ProductCategory::where('company_id', $company->id)->where('name', 'Shared Category')->count());
    }

    public function test_opening_stock_is_not_affected_by_import(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku'];
        $rows = [
            ['Stock Test Product', 'SKU-STOCK'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertJsonPath('summary.created', 1);

        // No master product stock rows should be created by the import.
        $this->assertEquals(0, MasterProductStock::count());
    }

    public function test_import_without_skip_errors_rolls_back_entire_batch(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'type'];
        $rows = [
            ['Valid Product A', 'SKU-OK-1', 'physical'],
            ['Valid Product B', 'SKU-OK-2', 'physical'],
            ['Bad Product', 'SKU-BAD', 'invalid_type'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '0',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('summary.created', 0);
        $response->assertJsonPath('summary.rolled_back', true);

        // The two valid rows before the failure must not have persisted.
        $this->assertDatabaseMissing('products', ['sku' => 'SKU-OK-1']);
        $this->assertDatabaseMissing('products', ['sku' => 'SKU-OK-2']);
        $this->assertEquals(0, Product::where('company_id', $company->id)->count());
    }

    public function test_import_rollback_also_removes_auto_created_taxonomy(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'category', 'type'];
        $rows = [
            ['Valid Product', 'SKU-OK-1', 'Rolled Back Category', 'physical'],
            ['Bad Product', 'SKU-BAD', '', 'invalid_type'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '0',
        ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('products', ['sku' => 'SKU-OK-1']);
        $this->assertDatabaseMissing('product_categories', [
            'company_id' => $company->id,
            'name' => 'Rolled Back Category',
        ]);
    }

    public function test_import_with_skip_errors_keeps_valid_rows_before_failure(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku', 'type'];
        $rows = [
            ['Valid Product A', 'SKU-OK-1', 'physical'],
            ['Bad Product', 'SKU-BAD', 'invalid_type'],
            ['Valid Product B', 'SKU-OK-2', 'physical'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('summary.created', 2);
        $response->assertJsonPath('summary.failed', 1);

        $this->assertDatabaseHas('products', ['company_id' => $company->id, 'sku' => 'SKU-OK-1']);
        $this->assertDatabaseHas('products', ['company_id' => $company->id, 'sku' => 'SKU-OK-2']);
    }

    public function test_preview_does_not_persist_products(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $headers = ['name', 'sku'];
        $rows = [
            ['Preview Product', 'SKU-PREVIEW'],
        ];

        $file = $this->makeCsv($headers, $rows);

        $response = $this->actingAs($user)->post('/api/products/import-preview', [
            'file' => $file,
            'skip_errors' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('summary.created', 1);
        $this->assertDatabaseMissing('products', [
            'sku' => 'SKU-PREVIEW',
        ]);
    }
}
