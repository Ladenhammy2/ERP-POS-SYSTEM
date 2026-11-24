<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalesReturn;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantRecycleBinToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Home Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        AssistantSeeder::seedPermissions();
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function product(string $name, string $sku, array $extra = []): Product
    {
        return Product::create(array_merge([
            'name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true,
            'track_stock' => true,
        ], $extra));
    }

    private function stockUp(Product $p, float $qty, ?int $branchId = null): void
    {
        ProductBatch::create([
            'branch_id' => $branchId,
            'product_id' => $p->id,
            'batch_number' => 'B-' . $p->sku,
            'initial_quantity' => $qty,
            'current_quantity' => $qty,
            'unit_cost' => (float) ($p->cost_price ?? 10),
        ]);
        MasterProductStock::getOrCreateForProduct($p->id, $branchId)
            ->update(['quantity' => $qty, 'reserved_quantity' => 0, 'available_quantity' => $qty]);
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    private function scopedUser(Company $company, array $codes, array $branches = []): User
    {
        $role = Role::create(['name' => 'Scoped ' . uniqid(), 'code' => 'scoped-' . uniqid(), 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }
        return $user;
    }

    private function completedSale(User $actor): Sale
    {
        Customer::firstOrCreate(['code' => 'TILL-1'], ['name' => 'Till Customer', 'is_active' => true]);
        $res = ToolCatalog::execute('create_sale_draft', [
            'items' => [['product' => 'PRD-0001', 'quantity' => 4]],
            'customer_name' => 'Till',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $draft = Sale::where('status', 'DRAFT')->latest('id')->firstOrFail();
        $done = $this->confirm('complete_sale', ['sale' => $draft->invoice_no], $actor);
        $this->assertSame('completed', $done['data']['status'] ?? null, json_encode($done));
        return $draft->fresh();
    }

    // =====================================================================

    public function test_delete_sale_confirm_gated_then_lands_in_bin(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $this->assertEquals(96.0, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);

        $preview = ToolCatalog::execute('delete_sale', ['sale' => $sale->invoice_no], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertNull($sale->fresh()->deleted_at, 'a preview must write nothing');

        $res = $this->confirm('delete_sale', ['sale' => $sale->invoice_no], $actor);
        $this->assertStringContainsString('Recycle Bin', $res['summary']);
        $this->assertNotNull($sale->fresh()->deleted_at);
        // Stock returned to the shelf on delete.
        $this->assertEquals(100.0, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);

        // …and the bin lists it.
        $bin = ToolCatalog::execute('recycle_bin', ['type' => 'sales'], $actor);
        $this->assertSame($sale->invoice_no, $bin['table']['rows'][0]['number']);
        $this->assertSame(1, $bin['data']['counts_by_type']['sale']);
    }

    public function test_delete_sale_refused_when_returns_exist(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $this->confirm('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 1, 'condition' => 'resalable']],
            'reason' => 'customer return',
        ], $actor);

        $res = ToolCatalog::execute('delete_sale', ['sale' => $sale->invoice_no], $actor);
        $this->assertStringContainsString('recorded returns', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertNull($sale->fresh()->deleted_at);
    }

    public function test_restore_sale_re_deducts_stock_and_reposts(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $this->confirm('delete_sale', ['sale' => $sale->invoice_no], $actor);
        $this->assertEquals(100.0, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);

        $preview = ToolCatalog::execute('restore_deleted_record', ['type' => 'sale', 'ref' => $sale->invoice_no], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertNotNull($sale->fresh()->deleted_at, 'a preview must restore nothing');

        $res = $this->confirm('restore_deleted_record', ['type' => 'sale', 'ref' => $sale->invoice_no], $actor);
        $this->assertStringContainsString('restored', $res['summary']);
        $this->assertNull($sale->fresh()->deleted_at);
        // Stock re-deducted — the sale is live again with its original draw.
        $this->assertEquals(96.0, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);
    }

    public function test_permanently_delete_needs_name_plus_token(): void
    {
        [$actor] = $this->context();
        $customer = Customer::create(['name' => 'Doomed Client', 'code' => 'CUS-99', 'is_active' => true]);
        $customer->delete();

        // Token alone is not enough — the page's exact-name gate applies.
        $preview = ToolCatalog::execute('permanently_delete_record', ['type' => 'customer', 'ref' => 'CUS-99'], $actor);
        $token = $preview['data']['confirm_token'] ?? null;
        $this->assertNotNull($token, json_encode($preview));

        $res = ToolCatalog::execute('permanently_delete_record', [
            'type' => 'customer', 'ref' => 'CUS-99', 'confirm_token' => $token,
        ], $actor);
        $this->assertStringContainsString('exact record name', $res['summary']);
        $this->assertNotNull(Customer::withTrashed()->find($customer->id));

        $res = ToolCatalog::execute('permanently_delete_record', [
            'type' => 'customer', 'ref' => 'CUS-99',
            'confirm_name' => 'customer Doomed Client [CUS-99]',
        ], $actor);
        // Fresh preview needed — the first token is single-use.
        $preview = ToolCatalog::execute('permanently_delete_record', ['type' => 'customer', 'ref' => 'CUS-99'], $actor);
        $res = ToolCatalog::execute('permanently_delete_record', [
            'type' => 'customer', 'ref' => 'CUS-99',
            'confirm_name' => 'customer Doomed Client [CUS-99]',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('permanently deleted', $res['summary']);
        $this->assertNull(Customer::withTrashed()->find($customer->id));
    }

    public function test_delete_product_and_restore_round_trip(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Unloved Widget', 'PRD-0009');

        $preview = ToolCatalog::execute('delete_product', ['product' => 'PRD-0009'], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertNull($p->fresh()->deleted_at);

        $res = $this->confirm('delete_product', ['product' => 'PRD-0009'], $actor);
        $this->assertStringContainsString('Recycle Bin', $res['summary']);
        $this->assertNotNull($p->fresh()->deleted_at);

        $bin = ToolCatalog::execute('recycle_bin', ['type' => 'product', 'search' => 'PRD-0009'], $actor);
        $this->assertSame(1, $bin['data']['total']);

        $res = $this->confirm('restore_deleted_record', ['type' => 'product', 'ref' => 'PRD-0009'], $actor);
        $this->assertStringContainsString('restored', $res['summary']);
        $this->assertNull($p->fresh()->deleted_at);
    }

    public function test_permissions_and_scope_are_enforced(): void
    {
        [$actor, $company] = $this->context();
        $customer = Customer::create(['name' => 'Gone Client', 'code' => 'CUS-77', 'is_active' => true]);
        $customer->delete();

        // No recycle grants at all — every tool refuses.
        $outsider = $this->scopedUser($company, ['customers.view']);
        foreach (['recycle_bin', 'restore_deleted_record', 'permanently_delete_record', 'delete_sale', 'delete_product'] as $tool) {
            $res = ToolCatalog::execute($tool, ['type' => 'customer', 'ref' => 'CUS-77', 'sale' => 'x', 'product' => 'x'], $outsider);
            $this->assertArrayHasKey('error', $res, "{$tool} must refuse a user without the grant");
        }

        // A view-only holder can list but gets refused on restore/purge.
        $viewer = $this->scopedUser($company, ['recycle_bin.view']);
        $res = ToolCatalog::execute('recycle_bin', ['type' => 'customer'], $viewer);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $res = ToolCatalog::execute('restore_deleted_record', ['type' => 'customer', 'ref' => 'CUS-77'], $viewer);
        $this->assertArrayHasKey('error', $res);

        // Cross-company: the trashed record does not resolve at all.
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);
        Session::put('current_company_id', $other->id);
        $res = ToolCatalog::execute('restore_deleted_record', ['type' => 'customer', 'ref' => 'CUS-77'], $actor);
        $this->assertStringContainsString('No deleted customer', $res['summary']);
        $res = ToolCatalog::execute('recycle_bin', ['type' => 'customer'], $actor);
        $this->assertSame(0, $res['data']['total']);
    }
}
