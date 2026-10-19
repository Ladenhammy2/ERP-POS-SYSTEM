<?php

namespace Modules\Labels\Tests\Feature;

use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Labels\Database\Seeders\LabelsSeeder;
use Modules\Labels\Models\LabelSetting;
use Tests\TestCase;

class LabelsModuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): array
    {
        $user = User::factory()->create(['role' => 'admin']);
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin']);
        LabelsSeeder::seedPermissions();

        return [$user, $company];
    }

    public function test_seeder_creates_label_permissions(): void
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin']);
        LabelsSeeder::seedPermissions();

        $this->assertDatabaseHas('permissions', ['code' => 'label.view']);
        $this->assertDatabaseHas('permissions', ['code' => 'label.manage']);

        $adminRole = Role::where('code', 'admin')->first();
        $this->assertTrue($adminRole->permissions->pluck('code')->contains('label.view'));
    }

    public function test_seed_for_company_creates_default_presets(): void
    {
        [$user, $company] = $this->admin();
        LabelsSeeder::seedForCompany($company->id);

        $presets = LabelSetting::all();
        $this->assertCount(2, $presets);
        $this->assertSame(1, $presets->where('is_default', true)->count());
        $this->assertSame(1, $presets->where('is_continuous', true)->count());

        // Idempotent — a second seed does not duplicate
        LabelsSeeder::seedForCompany($company->id);
        $this->assertCount(2, LabelSetting::all());
    }

    public function test_settings_crud_and_default_exclusivity(): void
    {
        [$admin] = $this->admin();

        $res = $this->actingAs($admin)->postJson('labels/api/settings', [
            'name' => 'Sheet A',
            'width' => 1.5, 'height' => 1,
            'paper_width' => 8.5, 'paper_height' => 11,
            'stickers_in_one_row' => 4,
        ]);
        $res->assertStatus(201);
        $id = $res->json('data.id');

        // Validation
        $this->actingAs($admin)->postJson('labels/api/settings', [
            'name' => 'Bad', 'width' => 0, 'height' => 1,
        ])->assertStatus(422);
        $this->actingAs($admin)->postJson('labels/api/settings', [
            'name' => 'BadType', 'width' => 1, 'height' => 1, 'barcode_type' => 'NOPE',
        ])->assertStatus(422);

        LabelSetting::create([
            'company_id' => session('current_company_id'),
            'name' => 'Sheet B', 'width' => 2, 'height' => 1, 'is_default' => true,
        ]);

        $this->actingAs($admin)->postJson("labels/api/settings/{$id}/default")->assertOk();
        $this->assertSame(1, LabelSetting::where('is_default', true)->count());
        $this->assertTrue((bool) LabelSetting::find($id)->is_default);
    }

    public function test_settings_are_company_scoped(): void
    {
        [$admin, $company] = $this->admin();
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);

        LabelSetting::withoutGlobalScopes()->create([
            'company_id' => $other->id, 'name' => 'Other Preset', 'width' => 1, 'height' => 1,
        ]);
        LabelSetting::create([
            'company_id' => $company->id, 'name' => 'Mine', 'width' => 1, 'height' => 1,
        ]);

        $names = $this->actingAs($admin)->getJson('labels/api/settings')
            ->assertOk()->json('data.*.name');

        $this->assertContains('Mine', $names);
        $this->assertNotContains('Other Preset', $names);
    }

    public function test_products_search_finds_by_barcode_and_scopes_company(): void
    {
        [$admin, $company] = $this->admin();
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);

        Product::create([
            'company_id' => $company->id, 'name' => 'Scan Me', 'sku' => 'SM-1',
            'barcode' => '8901234567890', 'barcode_type' => 'EAN13',
            'selling_price' => 10, 'is_active' => true,
        ]);
        Product::withoutGlobalScopes()->create([
            'company_id' => $other->id, 'name' => 'Foreign', 'sku' => 'FR-1',
            'barcode' => '9998887776665', 'selling_price' => 5, 'is_active' => true,
        ]);

        $data = $this->actingAs($admin)
            ->getJson('labels/api/products/search?query=8901234567890')
            ->assertOk()->json('data');

        $this->assertCount(1, $data);
        $this->assertSame('Scan Me', $data[0]['name']);
        $this->assertSame('EAN13', $data[0]['barcode_type']);

        // Other company's product never leaks
        $data = $this->actingAs($admin)
            ->getJson('labels/api/products/search?query=9998887776665')
            ->assertOk()->json('data');
        $this->assertCount(0, $data);
    }

    public function test_purchase_items_prefills_label_quantities(): void
    {
        [$admin, $company] = $this->admin();

        $supplier = Supplier::create(['company_id' => $company->id, 'name' => 'Sup', 'code' => 'SUP-1']);
        $product = Product::create([
            'company_id' => $company->id, 'name' => 'Widget', 'sku' => 'W-1',
            'barcode' => '1112223334445', 'selling_price' => 9.5, 'is_active' => true,
        ]);
        $po = PurchaseOrder::create([
            'company_id' => $company->id, 'po_number' => 'PO-0001', 'supplier_id' => $supplier->id,
            'status' => 'ORDERED', 'order_date' => '2026-09-24',
        ]);
        PurchaseOrderItem::create([
            'purchase_order_id' => $po->id, 'product_id' => $product->id,
            'ordered_qty' => 12, 'received_qty' => 0, 'unit_cost' => 5, 'line_total' => 60,
        ]);

        $res = $this->actingAs($admin)->getJson("labels/api/purchases/{$po->id}/items")->assertOk();
        $items = $res->json('data.items');

        $this->assertCount(1, $items);
        $this->assertSame(12, $items[0]['qty']);           // falls back to ordered qty
        $this->assertSame('1112223334445', $items[0]['product']['barcode']);
        $this->assertSame('PO-0001', $res->json('data.purchase.po_number'));
    }

    public function test_routes_require_auth_and_permission(): void
    {
        $this->getJson('labels/api/settings')->assertStatus(401);

        [$admin] = $this->admin();
        $this->actingAs($admin)->getJson('labels/api/settings')->assertOk();

        $meta = $this->actingAs($admin)->getJson('labels/api/meta')->assertOk()->json('data');
        $this->assertContains('CODE128', array_column($meta['barcode_types'], 'value'));
        $this->assertSame('CODE128', $meta['default_barcode_type']);

        $plain = User::factory()->create(['role' => 'staff']);
        $this->actingAs($plain)->getJson('labels/api/settings')->assertStatus(403);
        $this->actingAs($plain)->postJson('labels/api/settings', [
            'name' => 'X', 'width' => 1, 'height' => 1,
        ])->assertStatus(403);
    }
}
