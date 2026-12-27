<?php

namespace Tests\Feature\POSbot;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Product image upload:
 *  - create/update accept image_file (multipart), stored on the private
 *    disk and persisted as a scoped /api/media URL usable in <img src>
 *  - non-image / oversized files are rejected (image_file 422)
 *  - an update without a file keeps the stored image
 *  - replacing or clearing deletes only files under this install's own
 *    product-images dir — external URLs are left alone
 *  - route-model binding stays company-scoped (cross-tenant edit = 404)
 */
class ProductImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private array $createdFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->createdFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        parent::tearDown();
    }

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

    private function productImagePath(Product $product): ?string
    {
        // The accessor emits an /api/media/ URL — the file itself lives on
        // the private disk under product-images/.
        $path = parse_url((string) $product->image, PHP_URL_PATH) ?: '';
        $filename = basename($path);
        $key = 'product-images/' . $filename;
        if (Storage::disk('local')->exists($key)) {
            $file = Storage::disk('local')->path($key);
            $this->createdFiles[] = $file;
            return $file;
        }
        return null;
    }

    public function test_create_accepts_image_upload_and_stores_asset_url(): void
    {
        [$user] = $this->setupScope();

        $response = $this->actingAs($user)->post('/api/products', [
            'name' => 'Pictured Product',
            'image_file' => UploadedFile::fake()->image('shoe.png', 200, 200),
        ]);

        $response->assertStatus(201);

        $product = Product::latest('id')->first();
        $this->assertNotNull($product);
        $this->assertStringContainsString('/product-images/', (string) $product->image);
        // Same-origin gated URL — an absolute APP_URL host would strand
        // the session cookie when users browse via another origin (LAN IP).
        $this->assertStringStartsWith('/', (string) $product->image);
        $this->assertStringNotContainsString('://', (string) $product->image);
        $this->assertNotNull($this->productImagePath($product), 'uploaded file should exist on the private disk under product-images');
    }

    public function test_rejects_non_image_and_oversized_files(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->post('/api/products', [
            'name' => 'Bad File',
            'image_file' => UploadedFile::fake()->create('evil.php', 50, 'application/x-php'),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image_file');

        $this->actingAs($user)->post('/api/products', [
            'name' => 'Too Big',
            'image_file' => UploadedFile::fake()->image('huge.png')->size(5000),
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('image_file');
    }

    public function test_update_without_file_preserves_stored_image(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->post('/api/products', [
            'name' => 'Keeper',
            'image_file' => UploadedFile::fake()->image('a.png'),
        ])->assertStatus(201);
        $product = Product::latest('id')->first();
        $original = $product->image;
        $file = $this->productImagePath($product);
        $this->assertNotNull($file);

        // PUT JSON with no image keys at all — the stored image must survive.
        $this->actingAs($user)->putJson("/api/products/{$product->id}", [
            'name' => 'Keeper Renamed',
        ])->assertStatus(200);

        $product->refresh();
        $this->assertSame($original, $product->image);
        $this->assertFileExists($file);
    }

    public function test_update_with_new_file_replaces_and_deletes_old(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->post('/api/products', [
            'name' => 'Swap Me',
            'image_file' => UploadedFile::fake()->image('old.png'),
        ])->assertStatus(201);
        $product = Product::latest('id')->first();
        $oldFile = $this->productImagePath($product);
        $this->assertNotNull($oldFile);

        // Production path: POST + _method=PUT (PHP cannot parse multipart PUT).
        $this->actingAs($user)->post("/api/products/{$product->id}", [
            '_method' => 'PUT',
            'name' => 'Swap Me',
            'image_file' => UploadedFile::fake()->image('new.png'),
        ])->assertStatus(200);

        $product->refresh();
        $this->assertStringContainsString('/product-images/', (string) $product->image);
        $this->assertFileDoesNotExist($oldFile);
        $this->assertNotNull($this->productImagePath($product));
    }

    public function test_clearing_image_deletes_owned_file(): void
    {
        [$user] = $this->setupScope();

        $this->actingAs($user)->post('/api/products', [
            'name' => 'Clear Me',
            'image_file' => UploadedFile::fake()->image('clear.png'),
        ])->assertStatus(201);
        $product = Product::latest('id')->first();
        $file = $this->productImagePath($product);
        $this->assertNotNull($file);

        $this->actingAs($user)->putJson("/api/products/{$product->id}", [
            'name' => 'Clear Me',
            'remove_image' => true,
        ])->assertStatus(200);

        $product->refresh();
        $this->assertNull($product->image);
        $this->assertFileDoesNotExist($file);
    }

    public function test_external_url_image_input_is_ignored_on_update(): void
    {
        [$user, $company] = $this->setupScope();

        $product = Product::create([
            'company_id' => $company->id,
            'name' => 'External',
            'sku' => 'EXT-1',
            'image' => 'https://cdn.example.com/x.png',
        ]);
        // Phase 5 dropped the remote-URL field — a posted URL is ignored,
        // never written, and never touches the filesystem.
        $this->actingAs($user)->putJson("/api/products/{$product->id}", [
            'name' => 'External',
            'image' => 'https://other.example.com/y.png',
        ])->assertStatus(200);

        $product->refresh();
        $this->assertSame('https://cdn.example.com/x.png', $product->getAttributes()['image']);
    }

    public function test_cannot_upload_image_to_another_companys_product(): void
    {
        [$user] = $this->setupScope();

        $other = Company::create(['name' => 'Other Co', 'is_active' => true, 'default_currency_code' => 'USD']);
        $foreign = Product::create([
            'company_id' => $other->id,
            'name' => 'Foreign',
            'sku' => 'FRG-1',
            'image' => 'https://cdn.example.com/foreign.png',
        ]);

        $this->actingAs($user)->post("/api/products/{$foreign->id}", [
            '_method' => 'PUT',
            'name' => 'Hijacked',
            'image_file' => UploadedFile::fake()->image('evil.png'),
        ])->assertStatus(404);

        $foreign->refresh();
        $this->assertSame('Foreign', $foreign->name);
        $this->assertSame('https://cdn.example.com/foreign.png', $foreign->image);
    }
}
