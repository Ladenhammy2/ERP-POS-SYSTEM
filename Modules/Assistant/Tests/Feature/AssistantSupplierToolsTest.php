<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\PurchasePayment;
use App\Models\POSbot\Supplier;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSupplierToolsTest extends TestCase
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

    /** A received PO + payment so ledger/transactions have real rows. */
    private function tradedWith(Supplier $supplier, User $actor): PurchaseOrder
    {
        $product = Product::create([
            'name' => 'Widget', 'sku' => 'SKU-' . uniqid(), 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true, 'track_stock' => true,
        ]);
        $po = PurchaseOrder::create([
            'po_number' => 'PO-' . uniqid(), 'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED', 'order_date' => '2026-11-01',
            'grand_total' => 500, 'total_paid' => 200, 'balance_due' => 300, 'created_by' => $actor->id,
        ]);
        $po->items()->create([
            'product_id' => $product->id, 'ordered_qty' => 10, 'received_qty' => 10,
            'unit_cost' => 50, 'discount_type' => 'NONE', 'discount_value' => 0,
            'discount_amount' => 0, 'tax_rate' => 0, 'tax_amount' => 0,
            'net_cost' => 50, 'line_total' => 500,
        ]);
        PurchasePayment::create([
            'payment_no' => 'PP-' . uniqid(), 'purchase_order_id' => $po->id,
            'payment_date' => '2026-11-05', 'amount' => 200, 'payment_method' => 'CASH',
            'created_by' => $actor->id,
        ]);
        return $po;
    }

    // =====================================================================

    public function test_create_list_get_full_detail(): void
    {
        [$actor] = $this->context();

        $preview = ToolCatalog::execute('create_supplier', [
            'name' => 'ABACUS PHARMA (A) LTD', 'type' => 'business',
            'contact_person' => 'Jane Doe', 'email' => 'sales@abacus.test',
            'phone' => '+1234', 'city' => 'Nairobi', 'country' => 'Kenya',
            'payment_terms' => 'Net 30', 'lead_time_days' => 7,
            'tax_number' => 'TAX-99', 'opening_balance' => 1500,
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(0, Supplier::count());

        $done = ToolCatalog::execute('create_supplier', [
            'name' => 'ABACUS PHARMA (A) LTD', 'type' => 'business',
            'contact_person' => 'Jane Doe', 'email' => 'sales@abacus.test',
            'phone' => '+1234', 'city' => 'Nairobi', 'country' => 'Kenya',
            'payment_terms' => 'Net 30', 'lead_time_days' => 7,
            'tax_number' => 'TAX-99', 'opening_balance' => 1500,
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertStringContainsString('Created supplier ABACUS', $done['summary'], json_encode($done));
        $supplier = Supplier::firstOrFail();
        $this->assertMatchesRegularExpression('/^SP-/', $supplier->code);
        $this->assertSame('business', $supplier->type);
        $this->assertSame(1500.0, (float) $supplier->opening_balance);

        $list = ToolCatalog::execute('list_suppliers', ['search' => 'ABACUS'], $actor);
        $this->assertStringContainsString('1 supplier', $list['summary'], json_encode($list));

        $get = ToolCatalog::execute('get_supplier', ['supplier' => 'ABACUS'], $actor);
        $this->assertStringContainsString('ABACUS', $get['summary']);
        $fields = collect($get['table']['rows'])->keyBy('field');
        $this->assertSame('Jane Doe', $fields['Contact person']['value']);
        $this->assertSame('Net 30', $fields['Payment terms']['value']);
        $this->assertSame('7 days', $fields['Lead time']['value']);
        $this->assertSame('TAX-99', $fields['Tax number']['value']);
    }

    public function test_update_merges_and_deactivation_keeps_history_readable(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_supplier', [
            'name' => 'MediSupply Co', 'type' => 'business', 'phone' => '111',
            'payment_terms' => 'Net 15',
        ], $actor);
        $supplier = Supplier::firstOrFail();

        // Merged edit — only phone + terms change, name is resent as-is.
        $done = $this->confirm('update_supplier', [
            'supplier' => 'MediSupply', 'phone' => '222', 'payment_terms' => 'Net 45',
        ], $actor);
        $this->assertStringContainsString('Updated MediSupply', $done['summary'], json_encode($done));
        $supplier = $supplier->fresh();
        $this->assertSame('222', $supplier->phone);
        $this->assertSame('Net 45', $supplier->payment_terms);
        $this->assertSame('MediSupply Co', $supplier->name); // untouched

        // Deactivate — still resolvable for reads, hidden only from pickers.
        $done = $this->confirm('update_supplier', ['supplier' => 'MediSupply', 'active' => false], $actor);
        $this->assertStringContainsString('deactivated', $done['summary'], json_encode($done));
        $get = ToolCatalog::execute('get_supplier', ['supplier' => 'MediSupply'], $actor);
        $this->assertStringContainsString('deactivated', $get['summary'], json_encode($get));
    }

    public function test_delete_unused_supplier_and_usage_checked_refusal(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_supplier', ['name' => 'One-Off Vendor'], $actor);
        $free = Supplier::firstOrFail();

        $done = $this->confirm('delete_supplier', ['supplier' => 'One-Off'], $actor);
        $this->assertStringContainsString('Deleted One-Off', $done['summary'], json_encode($done));
        $this->assertSoftDeleted('suppliers', ['id' => $free->id]);

        // A referenced supplier can never be deleted — the check names the blocker.
        $this->confirm('create_supplier', ['name' => 'Linked Vendor'], $actor);
        $linked = Supplier::where('name', 'Linked Vendor')->firstOrFail();
        Product::create([
            'name' => 'Prod', 'sku' => 'SKU-1', 'supplier_id' => $linked->id,
            'type' => 'physical', 'cost_price' => 1, 'selling_price' => 2, 'is_active' => true,
        ]);
        $res = ToolCatalog::execute('delete_supplier', ['supplier' => 'Linked'], $actor);
        $this->assertStringContainsString("can't be deleted", $res['summary'], json_encode($res));
        $this->assertStringContainsString('products', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertNotNull($linked->fresh()); // still there
    }

    public function test_ledger_transactions_and_report_are_rich(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_supplier', ['name' => 'ABACUS PHARMA'], $actor);
        $supplier = Supplier::firstOrFail();
        $this->tradedWith($supplier, $actor);

        $ledger = ToolCatalog::execute('supplier_ledger', ['supplier' => 'ABACUS'], $actor);
        $this->assertStringContainsString('CLOSING BALANCE', $ledger['summary'], json_encode($ledger));
        $this->assertSame(500.0, (float) $ledger['data']['total_debit']);
        $this->assertSame(200.0, (float) $ledger['data']['total_credit']);
        $entry = collect($ledger['table']['rows'])->firstWhere('type', 'Purchase');
        $this->assertSame(500.0, $entry['debit']);

        $tx = ToolCatalog::execute('supplier_transactions', ['supplier' => 'ABACUS'], $actor);
        $this->assertStringContainsString('1 purchase order', $tx['summary'], json_encode($tx));
        $this->assertStringContainsString('1 payment', $tx['summary']);
        $this->assertSame(300.0, collect($tx['table_orders']['rows'])->first()['due']);
        $this->assertSame(200.0, collect($tx['table_payments']['rows'])->first()['amount']);

        $report = ToolCatalog::execute('suppliers_report', [], $actor);
        $this->assertStringContainsString('1 supplier', $report['summary'], json_encode($report));
        $this->assertSame(500.0, (float) $report['data']['total_spend']);
        $this->assertSame(300.0, (float) $report['data']['total_outstanding']);
    }

    public function test_resolution_ambiguous_and_missing(): void
    {
        [$actor] = $this->context();
        $this->confirm('create_supplier', ['name' => 'Pharma One'], $actor);
        $this->confirm('create_supplier', ['name' => 'Pharma Two'], $actor);

        $miss = ToolCatalog::execute('get_supplier', ['supplier' => 'nonexistent'], $actor);
        $this->assertStringContainsString('No supplier matching', $miss['summary']);

        $amb = ToolCatalog::execute('get_supplier', ['supplier' => 'Pharma'], $actor);
        $this->assertStringContainsString('Several suppliers match', $amb['summary']);
        $this->assertStringContainsString('Pharma One', $amb['summary']);
    }

    public function test_permission_gates_fail_closed(): void
    {
        [$actor, $company] = $this->context();
        $this->confirm('create_supplier', ['name' => 'ABACUS'], $actor);

        $viewer = $this->scopedUser($company, ['suppliers.view']);
        $this->actingAs($viewer);
        // Reads pass…
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('list_suppliers', [], $viewer));
        $this->assertArrayNotHasKey('error', ToolCatalog::execute('get_supplier', ['supplier' => 'ABACUS'], $viewer));
        // …but reports need suppliers.reports and every write is denied.
        $this->assertArrayHasKey('error', ToolCatalog::execute('supplier_ledger', ['supplier' => 'ABACUS'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('suppliers_report', [], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('create_supplier', ['name' => 'X'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('update_supplier', ['supplier' => 'ABACUS', 'phone' => '9'], $viewer));
        $this->assertArrayHasKey('error', ToolCatalog::execute('delete_supplier', ['supplier' => 'ABACUS'], $viewer));
    }

    public function test_pending_replays_verbatim_arguments(): void
    {
        [$actor] = $this->context();

        $preview = ToolCatalog::execute('create_supplier', [
            'name' => 'Pending Co', 'phone' => '555',
        ], $actor);
        $pending = ToolCatalog::pendingSupplierConfirmation($actor);
        $this->assertSame('create_supplier', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
        $this->assertSame('Pending Co', $pending['arguments']['name']);
        $this->assertSame('555', $pending['arguments']['phone']);
        $this->assertSame($preview['data']['confirm_token'], $pending['arguments']['confirm_token']);
    }

    public function test_invalid_input_fails_before_preview(): void
    {
        [$actor] = $this->context();

        $res = ToolCatalog::execute('create_supplier', ['name' => 'Bad Co', 'email' => 'not-an-email'], $actor);
        $this->assertStringContainsString('email', $res['summary'], json_encode($res));
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);

        $res = ToolCatalog::execute('create_supplier', ['name' => 'Bad Co', 'type' => 'alien'], $actor);
        $this->assertStringContainsString('individual or business', $res['summary']);
        $this->assertSame(0, Supplier::count());
    }
}
