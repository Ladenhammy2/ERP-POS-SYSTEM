<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase-3 acceptance for the scoped media gate:
 *  - unauthenticated → 401, cross-tenant → 404, missing → 404
 *  - same-company member streams private-disk bytes with nosniff
 *  - keys resolve the OWNING row (a guessed filename can't cross tenants)
 *  - legacy public files are adopted onto the private disk on first read
 *  - uploads:migrate-public moves files + canonicalizes stored keys
 */
class MediaGateTest extends TestCase
{
    use RefreshDatabase;

    private array $publicFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->publicFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        parent::tearDown();
    }

    private function setupScope(): array
    {
        $company = Company::create([
            'name' => 'Test Co', 'is_active' => true, 'default_currency_code' => 'USD',
        ]);
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        return [$user, $company];
    }

    private function realPng(string $name = 'pic.png'): string
    {
        $gd = imagecreatetruecolor(10, 10);
        $path = sys_get_temp_dir() . '/' . $name;
        imagepng($gd, $path);
        imagedestroy($gd);

        return $path;
    }

    public function test_unauthenticated_hit_is_401(): void
    {
        // XHR guests get a flat 401; browser <img> hits 302 to the login
        // shell — either way no bytes leave the disk.
        $this->getJson('/api/media/logos/whatever.png')->assertUnauthorized();
    }

    public function test_unknown_folder_and_traversal_are_404(): void
    {
        [$user] = $this->setupScope();
        Storage::fake('local');

        $this->actingAs($user)->get('/api/media/../../secret')->assertNotFound();
        $this->actingAs($user)->get('/api/media/evil/x.png')->assertNotFound();
        $this->actingAs($user)->get('/api/media/logos/..%2F..%2Fx')->assertNotFound();
    }

    public function test_member_streams_own_company_logo_with_nosniff(): void
    {
        [$user, $company] = $this->setupScope();
        Storage::fake('local');

        Storage::disk('local')->put('logos/abc.png', file_get_contents($this->realPng('m1.png')));
        $company->forceFill(['logo_path' => 'logos/abc.png'])->save();

        $res = $this->actingAs($user)->get('/api/media/logos/abc.png');
        $res->assertOk();
        $res->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', $res->headers->get('Cache-Control'));
        $this->assertSame('image/png', $res->headers->get('Content-Type'));
    }

    public function test_foreign_company_logo_is_404(): void
    {
        [$user] = $this->setupScope();
        Storage::fake('local');

        $other = Company::create(['name' => 'Other', 'is_active' => true, 'default_currency_code' => 'USD']);
        Storage::disk('local')->put('logos/secret.png', file_get_contents($this->realPng('m2.png')));
        $other->forceFill(['logo_path' => 'logos/secret.png'])->save();

        $this->actingAs($user)->get('/api/media/logos/secret.png')->assertNotFound();
    }

    public function test_superadmin_can_read_any_tenant_logo(): void
    {
        [, $company] = $this->setupScope();
        Storage::fake('local');

        $super = User::factory()->create(['role' => 'admin', 'is_superadmin' => true]);
        Storage::disk('local')->put('logos/sa.png', file_get_contents($this->realPng('m3.png')));
        $company->forceFill(['logo_path' => 'logos/sa.png'])->save();

        $this->actingAs($super)->get('/api/media/logos/sa.png')->assertOk();
    }

    public function test_product_image_serves_to_owning_company_only(): void
    {
        [$user, $company] = $this->setupScope();
        Storage::fake('local');

        Storage::disk('local')->put('product-images/p1.png', file_get_contents($this->realPng('p.png')));
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'P', 'sku' => 'S-1',
            'image' => 'product-images/p1.png',
        ]);

        $this->actingAs($user)->get('/api/media/product-images/p1.png')->assertOk();

        $other = Company::create(['name' => 'O', 'is_active' => true, 'default_currency_code' => 'USD']);
        $outsider = User::factory()->create(['role' => 'admin']);
        $outsider->companies()->attach($other);
        $this->actingAs($outsider)->get('/api/media/product-images/p1.png')->assertNotFound();
    }

    public function test_non_image_content_is_never_served(): void
    {
        [$user, $company] = $this->setupScope();
        Storage::fake('local');

        Storage::disk('local')->put('logos/bad.png', 'plain text, not an image');
        $company->forceFill(['logo_path' => 'logos/bad.png'])->save();

        $this->actingAs($user)->get('/api/media/logos/bad.png')->assertNotFound();
    }

    public function test_legacy_public_file_is_adopted_then_served(): void
    {
        [$user, $company] = $this->setupScope();
        Storage::fake('local');

        // File only exists in the retired public dir — the gate must
        // copy it private and serve it (pre-migration installs still work).
        @mkdir(public_path('logos'), 0777, true);
        $src = public_path('logos/legacy.png');
        copy($this->realPng('leg.png'), $src);
        $this->publicFiles[] = $src;
        $company->forceFill(['logo_path' => 'logos/legacy.png'])->save();

        $this->actingAs($user)->get('/api/media/logos/legacy.png')->assertOk();
        Storage::disk('local')->assertExists('logos/legacy.png');
        $this->assertFileDoesNotExist($src); // public copy was consumed
    }

    public function test_retired_public_routes_are_404_not_the_spa(): void
    {
        [$user] = $this->setupScope();

        foreach (['/product-images/x.png', '/logos/x.png', '/letterheads/x.png'] as $u) {
            $this->actingAs($user)->get($u)->assertNotFound();
        }
    }

    public function test_migrate_command_moves_files_and_rewrites_columns(): void
    {
        [$user, $company] = $this->setupScope();
        Storage::fake('local');

        // Seed the retired public locations with live-referenced files.
        @mkdir(public_path('product-images'), 0777, true);
        $img = public_path('product-images/mig.png');
        copy($this->realPng('mig.png'), $img);
        $this->publicFiles[] = $img;

        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Mig', 'sku' => 'MIG-1',
            'image' => 'http://old-host.example/pay/product-images/mig.png',
        ]);

        // Dry run — nothing changes.
        $this->artisan('uploads:migrate-public')->assertSuccessful();
        $this->assertFileExists($img);

        $this->artisan('uploads:migrate-public', ['--apply' => true])->assertSuccessful();

        Storage::disk('local')->assertExists('product-images/mig.png');
        $this->assertFileDoesNotExist($img);
        $this->assertSame('product-images/mig.png', $product->fresh()->getAttributes()['image']);

        // And the gate now serves it under ownership.
        $this->actingAs($user)->get('/api/media/product-images/mig.png')->assertOk();
    }
}
