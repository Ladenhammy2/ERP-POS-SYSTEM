<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\OpeningStockHeader;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductAttribute;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\ProductBrand;
use App\Models\POSbot\ProductCategory;
use App\Models\POSbot\ProductUnit;
use App\Models\POSbot\TaxRate;
use App\Models\POSbot\WarrantyPolicy;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantProductAdminToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Session::forget('current_branch_id');
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    private function scopedUser(Company $company, array $codes): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function product(string $name, string $sku): Product
    {
        return Product::create(['name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true, 'track_stock' => true]);
    }

    public function test_tools_are_registered(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (['list_products', 'get_product', 'update_product',
            'list_product_brands', 'update_product_brand', 'delete_product_brand',
            'list_product_categories', 'update_product_category', 'delete_product_category',
            'list_product_units', 'update_product_unit', 'delete_product_unit',
            'list_product_variations', 'update_product_variation', 'delete_product_variation',
            'list_warranties', 'create_warranty', 'update_warranty', 'delete_warranty',
            'create_tax_rate', 'update_tax_rate', 'delete_tax_rate',
            'list_opening_stock', 'get_opening_stock', 'create_opening_stock',
            'update_opening_stock', 'delete_opening_stock', 'get_products_guide'] as $name) {
            $this->assertTrue($names->contains($name), "{$name} must be in the catalog");
        }
    }

    public function test_product_list_get_and_update_flow(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'AMX-500');

        $list = ToolCatalog::execute('list_products', ['search' => 'Amoxicillin'], $actor);
        $this->assertStringContainsString('Amoxicillin', json_encode($list['table']['rows'] ?? []));

        $get = ToolCatalog::execute('get_product', ['product' => 'AMX-500'], $actor);
        $this->assertStringContainsString('AMX-500', $get['summary']);

        // Preview writes nothing; confirm applies.
        $preview = ToolCatalog::execute('update_product', ['product' => 'AMX-500', 'selling_price' => 20], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertSame(15.0, (float) $p->fresh()->selling_price);

        $res = ToolCatalog::execute('update_product', ['product' => 'AMX-500', 'selling_price' => 20,
            'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertSame(20.0, (float) $p->fresh()->selling_price);
    }

    public function test_catalog_creates_now_preview_then_write(): void
    {
        [$actor] = $this->context();

        // Brand create: preview writes nothing, confirm creates.
        $preview = ToolCatalog::execute('create_product_brand', ['name' => 'GSK'], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertSame(0, ProductBrand::count());
        $res = ToolCatalog::execute('create_product_brand', ['name' => 'GSK',
            'confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertStringContainsString('created', $res['summary']);
        $this->assertSame(1, ProductBrand::count());

        // Category create gated too.
        $catPreview = ToolCatalog::execute('create_product_category', ['name' => 'Antibiotics'], $actor);
        $this->assertSame(0, ProductCategory::count());
        $this->confirm('create_product_category', ['name' => 'Antibiotics'], $actor);
        $this->assertSame(1, ProductCategory::count());

        // The big product create is gated as well.
        $prodPreview = ToolCatalog::execute('create_product', ['name' => 'Test Pill'], $actor);
        $this->assertTrue($prodPreview['data']['awaiting_confirmation'] ?? false, json_encode($prodPreview));
        $this->assertSame(0, Product::count());
        $this->confirm('create_product', ['name' => 'Test Pill'], $actor);
        $this->assertSame(1, Product::count());
    }

    public function test_catalog_update_and_delete_round_trip(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_product_unit', ['name' => 'Box', 'short_name' => 'bx', 'base_unit' => 'Piece', 'conversion_factor' => 12], $actor);
        $unit = ProductUnit::firstOrFail();

        $upd = $this->confirm('update_product_unit', ['unit' => 'Box', 'conversion_factor' => 24], $actor);
        $this->assertArrayNotHasKey('error', $upd, json_encode($upd));
        $this->assertSame(24.0, (float) $unit->fresh()->conversion_factor);

        $del = $this->confirm('delete_product_unit', ['unit' => 'Box'], $actor);
        $this->assertStringContainsString('delet', strtolower($del['summary']));
        $this->assertSame(0, ProductUnit::count());

        // Variation update preserves existing value ids.
        $attr = ProductAttribute::create(['name' => 'Size', 'display_type' => 'buttons', 'is_active' => true]);
        $attr->values()->create(['value' => 'S', 'sort_order' => 0]);
        $res = $this->confirm('update_product_variation', ['variation' => 'Size', 'values' => ['S', 'M']], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $this->assertEqualsCanonicalizing(['S', 'M'], $attr->fresh()->values->pluck('value')->all());
    }

    public function test_warranty_and_tax_rate_crud(): void
    {
        [$actor] = $this->context();

        $w = $this->confirm('create_warranty', [
            'name' => '1 Year Manufacturer', 'type' => 'manufacturer',
            'duration_value' => 1, 'duration_unit' => 'years',
        ], $actor);
        $this->assertStringContainsString('creat', strtolower($w['summary']), json_encode($w));
        $warranty = WarrantyPolicy::firstOrFail();
        $this->assertSame('manufacturer', $warranty->type);

        $del = $this->confirm('delete_warranty', ['warranty' => '1 Year Manufacturer'], $actor);
        $this->assertSame(0, WarrantyPolicy::count());

        $t = $this->confirm('create_tax_rate', ['name' => 'VAT 16%', 'rate' => 16], $actor);
        $this->assertStringContainsString('creat', strtolower($t['summary']), json_encode($t));
        $rate = TaxRate::firstOrFail();
        $this->assertSame(16.0, (float) $rate->rate);

        $upd = $this->confirm('update_tax_rate', ['tax_rate' => 'VAT 16%', 'rate' => 15], $actor);
        $this->assertSame(15.0, (float) $rate->fresh()->rate);
        $this->confirm('delete_tax_rate', ['tax_rate' => 'VAT 16%'], $actor);
        $this->assertSame(0, TaxRate::count());
    }

    public function test_opening_stock_draft_then_post_locks_and_stocks(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Stock Item', 'STK-001');

        // Draft: no stock added.
        $res = $this->confirm('create_opening_stock', [
            'product' => 'Stock Item',
            'items' => [['batch_number' => 'B1', 'quantity' => 50, 'unit_cost' => 8]],
            'status' => 'draft',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $header = OpeningStockHeader::firstOrFail();
        $this->assertSame('draft', $header->status);
        $this->assertNull(MasterProductStock::where('product_id', $p->id)->first(), 'draft must add no stock');

        // Posting via update: stock lands, entry locks.
        $post = $this->confirm('update_opening_stock', ['opening_stock' => $header->reference_no, 'status' => 'posted'], $actor);
        $this->assertArrayNotHasKey('error', $post, json_encode($post));
        $this->assertSame('posted', $header->fresh()->status);
        $this->assertSame(50.0, (float) MasterProductStock::where('product_id', $p->id)->firstOrFail()->quantity);

        // Posted entries refuse edit + delete before any token mints.
        $edit = ToolCatalog::execute('update_opening_stock', ['opening_stock' => $header->reference_no, 'notes' => 'x'], $actor);
        $this->assertStringContainsString('posted', $edit['summary']);
        $this->assertArrayNotHasKey('confirm_token', $edit['data'] ?? []);
        $del = ToolCatalog::execute('delete_opening_stock', ['opening_stock' => $header->reference_no], $actor);
        $this->assertArrayNotHasKey('confirm_token', $del['data'] ?? []);
        $this->assertNotNull($header->fresh());
    }

    public function test_permissions_and_scope_are_enforced(): void
    {
        [, $company] = $this->context();
        $noPerms = $this->scopedUser($company, []);
        $this->actingAs($noPerms);

        foreach (['list_products', 'get_product', 'update_product', 'update_product_brand',
            'delete_product_brand', 'list_warranties', 'create_warranty', 'update_tax_rate',
            'list_opening_stock', 'create_opening_stock', 'delete_opening_stock'] as $tool) {
            $res = ToolCatalog::execute($tool, ['product' => 'x', 'brand' => 'x', 'warranty' => 'x',
                'tax_rate' => 'x', 'opening_stock' => 'x', 'name' => 'x'], $noPerms);
            $this->assertArrayHasKey('error', $res, "{$tool} must refuse a user without the grant");
        }

        // Cross-company resolution flat-misses.
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $admin->companies()->attach($company);
        $this->actingAs($admin);
        $p = $this->product('Scope Item', 'SCP-1');
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        \Illuminate\Support\Facades\DB::table('products')->where('id', $p->id)->update(['company_id' => $foreign->id]);
        $res = ToolCatalog::execute('update_product', ['product' => 'Scope Item', 'selling_price' => 1], $admin);
        $this->assertStringContainsString('No product', $res['summary']);
        $this->assertSame(15.0, (float) \Illuminate\Support\Facades\DB::table('products')->where('id', $p->id)->value('selling_price'));
    }
}
