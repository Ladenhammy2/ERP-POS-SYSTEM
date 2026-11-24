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
use App\Models\POSbot\SaleRefund;
use App\Models\POSbot\SalesReturn;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSalesReturnToolsTest extends TestCase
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

    /** A non-admin user holding only the listed permission codes. */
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

    /** Completed, unpaid sale of qty 4 of PRD-0001 for the till customer. */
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

    public function test_returnable_items_lists_what_can_come_back(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);

        $res = ToolCatalog::execute('sale_returnable_items', ['sale' => $sale->invoice_no], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        $row = collect($res['table']['rows'])->firstWhere('returnable', '>', 0);
        $this->assertNotNull($row);
        $this->assertSame(4.0, (float) $row['sold']);
        $this->assertSame(4.0, (float) $row['returnable']);
    }

    public function test_create_return_confirm_gated_then_processes(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $stockBefore = (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity;

        $args = [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 2, 'condition' => 'resalable']],
            'reason' => 'customer return',
        ];
        $preview = ToolCatalog::execute('create_sales_return', $args, $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertSame(0, SalesReturn::count(), 'a preview must write nothing');

        $res = $this->confirm('create_sales_return', $args, $actor);
        $ret = SalesReturn::firstOrFail();
        $this->assertSame('COMPLETED', $ret->status);
        $this->assertStringContainsString($ret->return_number, $res['summary']);
        $this->assertSame($sale->id, $ret->original_sale_id);

        $sale = $sale->fresh();
        $this->assertSame('PARTIALLY_RETURNED', $sale->status);
        $this->assertEquals(30.0, (float) $sale->total_returned_amount); // 2 × 15

        // Resalable stock went back on the shelf.
        $this->assertEquals($stockBefore + 2, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);
    }

    public function test_create_return_refuses_bad_lines_and_never_writes(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->product('Amoxicillin 250mg', 'PRD-0002');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);

        // Over the returnable quantity — refused before a token mints.
        $res = ToolCatalog::execute('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 5, 'condition' => 'resalable']],
            'reason' => 'customer return',
        ], $actor);
        $this->assertStringContainsString('only 4', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertSame(0, SalesReturn::count());

        // A product not on the invoice — refused.
        $res = ToolCatalog::execute('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0002', 'quantity' => 1, 'condition' => 'resalable']],
            'reason' => 'customer return',
        ], $actor);
        $this->assertStringContainsString('not a line', $res['summary']);
        $this->assertSame(0, SalesReturn::count());

        // No reason — refused.
        $res = ToolCatalog::execute('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 1]],
        ], $actor);
        $this->assertStringContainsString('reason', $res['summary']);
        $this->assertSame(0, SalesReturn::count());
    }

    public function test_cancel_return_reverses_stock_and_totals(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $stockAfterSale = (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity;

        $this->confirm('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 2, 'condition' => 'resalable']],
            'reason' => 'customer return',
        ], $actor);
        $ret = SalesReturn::firstOrFail();
        $this->assertEquals($stockAfterSale + 2, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);

        $res = $this->confirm('cancel_sales_return', ['return_ref' => $ret->return_number], $actor);
        $this->assertStringContainsString('cancelled', $res['summary']);
        $this->assertSame('CANCELLED', $ret->fresh()->status);
        $this->assertEquals($stockAfterSale, (float) MasterProductStock::getOrCreateForProduct($p->id, null)->available_quantity);
        $this->assertEquals(0.0, (float) $sale->fresh()->total_returned_amount);
    }

    public function test_mark_refund_paid_settles_pending_refund(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);

        // Pay the invoice in full (non-cash — no register needed), then return.
        $paid = $this->confirm('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 60, 'payment_method' => 'bank transfer',
        ], $actor);
        $this->assertArrayNotHasKey('error', $paid, json_encode($paid));

        $this->confirm('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 2, 'condition' => 'resalable']],
            'reason' => 'customer return',
            'refund_method' => 'bank transfer',
        ], $actor);
        $refund = SaleRefund::firstOrFail();
        $this->assertSame('PENDING', $refund->status);

        $res = $this->confirm('mark_refund_paid', ['refund' => $refund->refund_no], $actor);
        $this->assertStringContainsString('marked paid', $res['summary']);
        $this->assertSame('PAID', $refund->fresh()->status);

        // Second attempt refuses — already settled.
        $res = ToolCatalog::execute('mark_refund_paid', ['refund' => $refund->refund_no], $actor);
        $this->assertStringContainsString('paid', $res['summary']);
    }

    public function test_list_and_get_return_and_guide(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $this->confirm('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 1, 'condition' => 'damaged']],
            'reason' => 'damaged',
        ], $actor);
        $ret = SalesReturn::firstOrFail();

        $list = ToolCatalog::execute('list_sales_returns', [], $actor);
        $this->assertStringContainsString('1 sales return', $list['summary']);
        $this->assertSame($ret->return_number, $list['table']['rows'][0]['return_number']);

        $filtered = ToolCatalog::execute('list_sales_returns', ['sale' => $sale->invoice_no, 'status' => 'completed'], $actor);
        $this->assertCount(1, $filtered['table']['rows']);

        $detail = ToolCatalog::execute('get_sales_return', ['return_ref' => $ret->return_number], $actor);
        $this->assertStringContainsString($ret->return_number, $detail['summary']);
        $this->assertSame('damaged', $detail['table']['rows'][0]['condition']);

        $guide = ToolCatalog::execute('get_sales_returns_guide', [], $actor);
        $this->assertNotEmpty($guide['steps']);
    }

    public function test_permissions_and_scope_are_enforced(): void
    {
        [$actor, $company] = $this->context();
        $p = $this->product('Paracetamol 500mg', 'PRD-0001');
        $this->stockUp($p, 100);
        $sale = $this->completedSale($actor);
        $this->confirm('create_sales_return', [
            'sale' => $sale->invoice_no,
            'items' => [['product' => 'PRD-0001', 'quantity' => 1, 'condition' => 'resalable']],
            'reason' => 'customer return',
        ], $actor);
        $ret = SalesReturn::firstOrFail();

        // A user with no return grants is refused on every tool.
        $outsider = $this->scopedUser($company, ['customers.view']);
        foreach (['list_sales_returns', 'get_sales_return', 'sale_returnable_items',
            'create_sales_return', 'cancel_sales_return', 'mark_refund_paid'] as $tool) {
            $res = ToolCatalog::execute($tool, ['sale' => 'x', 'return_ref' => 'x', 'refund' => 'x'], $outsider);
            $this->assertArrayHasKey('error', $res, "{$tool} must refuse a user without the grant");
        }

        // A sales_returns.manage holder reads within its branch slice only.
        $north = Branch::create(['name' => 'North', 'code' => 'NRTH1', 'company_id' => $company->id, 'is_active' => true]);
        $manager = $this->scopedUser($company, ['sales_returns.manage'], [$north]);
        Session::put('current_branch_id', $north->id);
        $res = ToolCatalog::execute('get_sales_return', ['return_ref' => $ret->return_number], $manager);
        $this->assertStringContainsString('No sales return', $res['summary']);
        $res = ToolCatalog::execute('list_sales_returns', [], $manager);
        $this->assertCount(0, $res['table']['rows']);
        Session::forget('current_branch_id');

        // Cross-company: the return does not resolve at all.
        $other = Company::create(['name' => 'Other Co', 'is_active' => true]);
        Session::put('current_company_id', $other->id);
        $res = ToolCatalog::execute('get_sales_return', ['return_ref' => $ret->return_number], $actor);
        $this->assertStringContainsString('No sales return', $res['summary']);
    }
}
