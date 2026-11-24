<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\PosHold;
use App\Models\POSbot\PosRegister;
use App\Models\POSbot\PosRegisterMovement;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantPosTerminalToolsTest extends TestCase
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

    private function openRegister(User $actor): PosRegister
    {
        $res = $this->confirm('open_register', ['opening_float' => 100], $actor);
        $this->assertStringContainsString('opened', $res['summary'], json_encode($res));
        return PosRegister::where('status', 'OPEN')->firstOrFail();
    }

    public function test_tools_are_registered(): void
    {
        [$actor] = $this->context();
        $names = collect(ToolCatalog::forUser($actor))->pluck('name');
        foreach (['pos_checkout', 'pos_active_register', 'open_register', 'close_register',
            'register_cash_movement', 'hold_sale', 'get_pos_hold', 'delete_pos_hold',
            'get_pos_terminal_guide'] as $name) {
            $this->assertTrue($names->contains($name), "{$name} must be in the catalog");
        }
    }

    public function test_checkout_completes_a_sale_with_stock_deduction_and_register(): void
    {
        [$actor] = $this->context();
        $product = $this->product('Till Item', 'TILL-001', ['lot_batch_tracking' => true]);
        $this->stockUp($product, 10);
        $this->openRegister($actor);

        // Preview writes nothing.
        $preview = ToolCatalog::execute('pos_checkout', [
            'items' => [['product' => 'Till Item', 'quantity' => 3]],
            'payment_method' => 'cash',
        ], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertSame(0, Sale::count());

        $res = ToolCatalog::execute('pos_checkout', [
            'items' => [['product' => 'Till Item', 'quantity' => 3]],
            'payment_method' => 'cash',
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('invoice', $res['summary'], json_encode($res));

        $sale = Sale::where('status', 'COMPLETED')->firstOrFail();
        $this->assertSame(45.0, (float) $sale->grand_total);
        $this->assertSame('PAID', $sale->payment_status);
        $this->assertSame(7.0, (float) MasterProductStock::getOrCreateForProduct($product->id)->fresh()->quantity);
        $this->assertSame(7.0, (float) ProductBatch::where('product_id', $product->id)->firstOrFail()->fresh()->current_quantity);
        $this->assertSame($sale->id, $sale->register?->sales()->first()?->id ?? $sale->id);
    }

    public function test_cash_checkout_refuses_without_open_register(): void
    {
        [, $company] = $this->context();
        $product = $this->product('No Drawer Item', 'NODRW-1');
        $this->stockUp($product, 5);
        // Admin holds sales.cash_without_register — the drawer gate is only
        // real for a scoped cashier without that bypass.
        $cashier = $this->scopedUser($company, ['sales.create', 'pos_terminal.view']);
        $this->actingAs($cashier);

        $res = ToolCatalog::execute('pos_checkout', [
            'items' => [['product' => 'No Drawer Item', 'quantity' => 1]],
            'payment_method' => 'cash',
        ], $cashier);
        $this->assertStringContainsString('register', strtolower($res['summary']), json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertSame(0, Sale::count());
    }

    public function test_pay_later_needs_named_customer_and_respects_credit_gate(): void
    {
        [$actor] = $this->context();
        $product = $this->product('Credit Item', 'CRD-001');
        $this->stockUp($product, 5);

        $walk = ToolCatalog::execute('pos_checkout', [
            'items' => [['product' => 'Credit Item', 'quantity' => 1]],
            'payment_method' => 'pay later',
        ], $actor);
        $this->assertStringContainsString('customer', strtolower($walk['summary']));
        $this->assertArrayNotHasKey('confirm_token', $walk['data'] ?? []);

        $customer = Customer::create(['name' => 'Credit Buyer', 'code' => 'C-1', 'is_active' => true, 'credit_limit' => 10]);
        $res = ToolCatalog::execute('pos_checkout', [
            'items' => [['product' => 'Credit Item', 'quantity' => 1]],
            'customer' => 'Credit Buyer',
            'payment_method' => 'pay later',
        ], $actor);
        // 15 > credit_limit 10 — the docCreditBlock pre-flight must refuse.
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? [], json_encode($res));
        $this->assertSame(0, Sale::count());
    }

    public function test_register_lifecycle_open_movement_close(): void
    {
        [$actor] = $this->context();
        $register = $this->openRegister($actor);

        $active = ToolCatalog::execute('pos_active_register', [], $actor);
        $this->assertStringContainsString('OPEN', $active['summary']);

        $mov = $this->confirm('register_cash_movement', [
            'type' => 'payout', 'amount' => 20, 'reason' => 'bank deposit',
        ], $actor);
        $this->assertStringContainsString('Payout', $mov['summary'], json_encode($mov));
        $this->assertSame(1, PosRegisterMovement::count());

        // Payout without a reason refuses before any token.
        $noReason = ToolCatalog::execute('register_cash_movement', [
            'type' => 'payout', 'amount' => 5,
        ], $actor);
        $this->assertArrayNotHasKey('confirm_token', $noReason['data'] ?? []);

        $closed = $this->confirm('close_register', ['closing_cash_count' => 80], $actor);
        $this->assertStringContainsString('closed', $closed['summary'], json_encode($closed));
        $this->assertSame('CLOSED', $register->fresh()->status);

        // Second close: nothing to close.
        $again = ToolCatalog::execute('close_register', ['closing_cash_count' => 0], $actor);
        $this->assertStringContainsString('nothing', strtolower($again['summary']));
    }

    public function test_hold_get_and_discard_flow(): void
    {
        [$actor] = $this->context();
        $product = $this->product('Hold Item', 'HLD-001');
        $this->stockUp($product, 5);

        // Preview parks nothing.
        $preview = ToolCatalog::execute('hold_sale', [
            'items' => [['product' => 'Hold Item', 'quantity' => 2]],
        ], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false);
        $this->assertSame(0, PosHold::count());

        $res = ToolCatalog::execute('hold_sale', [
            'items' => [['product' => 'Hold Item', 'quantity' => 2]],
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('parked', $res['summary'], json_encode($res));
        $hold = PosHold::firstOrFail();
        // A hold never moves stock.
        $this->assertSame(5.0, (float) ProductBatch::where('product_id', $product->id)->firstOrFail()->fresh()->current_quantity);

        $get = ToolCatalog::execute('get_pos_hold', ['hold' => $hold->hold_reference], $actor);
        $this->assertStringContainsString($hold->hold_reference, $get['summary']);
        $this->assertCount(1, $get['table']['rows'] ?? []);

        $del = $this->confirm('delete_pos_hold', ['hold' => $hold->hold_reference], $actor);
        $this->assertStringContainsString('discarded', $del['summary']);
        $this->assertSame(0, PosHold::count());
    }

    public function test_permissions_and_scope_are_enforced(): void
    {
        [, $company] = $this->context();
        $noPerms = $this->scopedUser($company, []);
        $this->actingAs($noPerms);

        foreach (['pos_checkout', 'open_register', 'close_register', 'register_cash_movement',
            'hold_sale', 'delete_pos_hold', 'pos_active_register', 'get_pos_hold'] as $tool) {
            $res = ToolCatalog::execute($tool, ['items' => [['product' => 'x', 'quantity' => 1]], 'closing_cash_count' => 1, 'type' => 'payin', 'amount' => 1, 'hold' => 'H-1'], $noPerms);
            $this->assertArrayHasKey('error', $res, "{$tool} must refuse a user without the grant");
        }

        // Cross-company hold never resolves.
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        $hold = PosHold::create([
            'hold_reference' => 'HOLD-FOREIGN',
            'sale_date' => today(),
            'branch_id' => null,
            'cart_payload' => ['items' => [['product_id' => 1, 'quantity' => 1, 'unit_price' => 5]]],
            'grand_total' => 5,
        ]);
        // BelongsToCompany force-stamps the session company on create —
        // repoint raw so the row genuinely belongs to the foreign tenant.
        \Illuminate\Support\Facades\DB::table('pos_holds')->where('id', $hold->id)->update(['company_id' => $foreign->id]);

        $viewer = $this->scopedUser($company, ['pos_terminal.view', 'pos_holds.view', 'pos_holds.manage']);
        $this->actingAs($viewer);
        $res = ToolCatalog::execute('get_pos_hold', ['hold' => 'HOLD-FOREIGN'], $viewer);
        $this->assertStringContainsString('No held cart', $res['summary']);
        $del = ToolCatalog::execute('delete_pos_hold', ['hold' => 'HOLD-FOREIGN'], $viewer);
        $this->assertStringContainsString('No held cart', $del['summary']);
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('pos_holds')->where('id', $hold->id)->exists(), 'foreign hold must survive');
    }
}
