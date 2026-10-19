<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Tests\TestCase;

/**
 * Barcodes are unique per company (P1): a duplicated barcode lets one
 * product's scan ring up another at the terminal. Create, update and the
 * CSV importer all enforce it; blank barcodes and cross-company reuse
 * stay allowed.
 */
class ProductBarcodeUniquenessTest extends TestCase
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

    public function test_duplicate_barcode_rejected_on_create(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Product A',
            'barcode' => '111222333',
        ])->assertStatus(201);

        $response = $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Product B',
            'barcode' => '111222333',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('barcode');
    }

    public function test_duplicate_barcode_rejected_on_update_but_self_ok(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $a = Product::create([
            'company_id' => $company->id,
            'name' => 'Product A',
            'sku' => 'SKU-A',
            'barcode' => 'CODE-A',
        ]);
        $b = Product::create([
            'company_id' => $company->id,
            'name' => 'Product B',
            'sku' => 'SKU-B',
            'barcode' => 'CODE-B',
        ]);

        // Taking another product's barcode is refused.
        $this->actingAs($user)->putJson("/api/products/{$b->id}", [
            'name' => 'Product B',
            'barcode' => 'CODE-A',
        ])->assertStatus(422);

        // Keeping your own barcode is fine.
        $this->actingAs($user)->putJson("/api/products/{$a->id}", [
            'name' => 'Product A Renamed',
            'barcode' => 'CODE-A',
        ])->assertStatus(200);

        // Clearing a barcode frees it for another product.
        $this->actingAs($user)->putJson("/api/products/{$a->id}", [
            'name' => 'Product A Renamed',
            'barcode' => null,
        ])->assertStatus(200);
        $this->actingAs($user)->putJson("/api/products/{$b->id}", [
            'name' => 'Product B',
            'barcode' => 'CODE-A',
        ])->assertStatus(200);
    }

    public function test_blank_barcodes_allowed_for_multiple_products(): void
    {
        [$user] = $this->setupCompanyScope();

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'No Barcode 1',
        ])->assertStatus(201);
        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'No Barcode 2',
            'barcode' => '',
        ])->assertStatus(201);
    }

    public function test_same_barcode_allowed_in_other_company(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $otherCompany = Company::create(['name' => 'Other Co', 'is_active' => true]);
        Product::withoutGlobalScope('company')->create([
            'company_id' => $otherCompany->id,
            'name' => 'Foreign Product',
            'sku' => 'FRG-1',
            'barcode' => 'SHARED-BC',
        ]);

        // Another tenant holding the barcode must not block ours.
        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Local Product',
            'barcode' => 'SHARED-BC',
        ])->assertStatus(201);
    }

    public function test_barcode_of_soft_deleted_product_is_reusable(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $a = Product::create([
            'company_id' => $company->id,
            'name' => 'Retired Product',
            'sku' => 'SKU-OLD',
            'barcode' => 'RET-BC',
        ]);
        $a->delete();

        $this->actingAs($user)->postJson('/api/products', [
            'name' => 'New Product',
            'barcode' => 'RET-BC',
        ])->assertStatus(201);
    }

    public function test_import_rejects_barcode_duplicated_in_file(): void
    {
        [$user] = $this->setupCompanyScope();

        $file = $this->makeCsv(
            ['name', 'sku', 'barcode'],
            [
                ['Import A', 'SKU-IA', 'DUP-BC'],
                ['Import B', 'SKU-IB', 'DUP-BC'],
            ],
        );

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('summary.created', 1);
        $response->assertJsonPath('summary.failed', 1);
    }

    public function test_unique_index_blocks_duplicate_barcode_at_db_level(): void
    {
        [, $company] = $this->setupCompanyScope();

        Product::create([
            'company_id' => $company->id,
            'name' => 'First',
            'sku' => 'DB-1',
            'barcode' => 'DB-DUPE',
        ]);

        // Bypasses the controller pre-check entirely — the
        // (company_id, barcode_live) unique index is the final guard.
        $this->expectException(QueryException::class);
        Product::create([
            'company_id' => $company->id,
            'name' => 'Second',
            'sku' => 'DB-2',
            'barcode' => 'DB-DUPE',
        ]);
    }

    public function test_race_between_precheck_and_insert_returns_422(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        // Simulates a concurrent create landing between the controller's
        // exists() pre-check and its INSERT: the `creating` hook sneaks
        // the barcode in first so the real insert hits the unique index.
        Product::creating(function () use ($company) {
            DB::table('products')->insert([
                'company_id' => $company->id,
                'name' => 'Racer',
                'sku' => 'RACE-1',
                'barcode' => 'RACE-BC',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $response = $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Late Product',
            'barcode' => 'RACE-BC',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('barcode');
    }

    public function test_race_between_precheck_and_update_returns_422(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $b = Product::create([
            'company_id' => $company->id,
            'name' => 'Product B',
            'sku' => 'U-B',
            'barcode' => 'BC-B',
        ]);

        // A concurrent create grabs 'BC-STOLEN' after B's pre-check but
        // before B's UPDATE commits.
        Product::updating(function () use ($company) {
            DB::table('products')->insert([
                'company_id' => $company->id,
                'name' => 'Racer',
                'sku' => 'U-RACE',
                'barcode' => 'BC-STOLEN',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $response = $this->actingAs($user)->putJson("/api/products/{$b->id}", [
            'name' => 'Product B',
            'barcode' => 'BC-STOLEN',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('barcode');
    }

    public function test_race_on_sku_returns_422_instead_of_500(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        Product::creating(function () use ($company) {
            DB::table('products')->insert([
                'company_id' => $company->id,
                'name' => 'Racer',
                'sku' => 'RACE-SKU',
                'barcode' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $response = $this->actingAs($user)->postJson('/api/products', [
            'name' => 'Late Product',
            'sku' => 'RACE-SKU',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors('sku');
    }

    public function test_restore_conflict_on_barcode_returns_422(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $a = Product::create([
            'company_id' => $company->id,
            'name' => 'Trashed Product',
            'sku' => 'T-1',
            'barcode' => 'RE-BC',
        ]);
        $a->delete();

        // A live product takes the freed barcode while A sits in the bin.
        Product::create([
            'company_id' => $company->id,
            'name' => 'New Product',
            'sku' => 'T-2',
            'barcode' => 'RE-BC',
        ]);

        $response = $this->actingAs($user)
            ->postJson("/api/trash/products/{$a->id}/restore");

        $response->assertStatus(422)
            ->assertJsonValidationErrors('barcode');
        $a->refresh();
        $this->assertNotNull($a->deleted_at);
    }

    public function test_restore_without_conflict_still_works(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        $a = Product::create([
            'company_id' => $company->id,
            'name' => 'Trashed Product',
            'sku' => 'OK-SKU',
            'barcode' => 'OK-BC',
        ]);
        $a->delete();

        $this->actingAs($user)
            ->postJson("/api/trash/products/{$a->id}/restore")
            ->assertStatus(200);

        $this->assertNull($a->fresh()->deleted_at);
    }

    public function test_import_rejects_barcode_matching_existing_product(): void
    {
        [$user, $company] = $this->setupCompanyScope();

        Product::create([
            'company_id' => $company->id,
            'name' => 'Existing',
            'sku' => 'SKU-EX',
            'barcode' => 'EXIST-BC',
        ]);

        $file = $this->makeCsv(
            ['name', 'sku', 'barcode'],
            [['Imported', 'SKU-NEW', 'EXIST-BC']],
        );

        $response = $this->actingAs($user)->post('/api/products/import', [
            'file' => $file,
            'skip_errors' => '1',
            'has_header' => '1',
        ]);

        $response->assertJsonPath('summary.failed', 1);
        $response->assertJsonPath('summary.created', 0);
    }
}
