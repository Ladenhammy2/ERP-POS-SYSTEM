<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\TaxRate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantPurchaseOrderToolsTest extends TestCase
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

    private function supplier(string $name, array $extra = []): Supplier
    {
        return Supplier::create(array_merge(['name' => $name, 'is_active' => true], $extra));
    }

    private function product(string $name, string $sku, array $extra = []): Product
    {
        return Product::create(array_merge([
            'name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true,
        ], $extra));
    }

    private function confirm(string $tool, array $args, User $actor): array
    {
        $preview = ToolCatalog::execute($tool, $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        return ToolCatalog::execute($tool, $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
    }

    /** Seed: 1× PRD-0001 qty 10 @ cost — an ORDERED PO with grand total 100. */
    private function createOrdered(User $actor): PurchaseOrder
    {
        $res = $this->confirm('create_purchase_order', [
            'supplier' => 'abacus',
            'items' => [['product' => 'PRD-0001', 'quantity' => 10]],
            'status' => 'ordered',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        return PurchaseOrder::latest('id')->firstOrFail();
    }

    public function test_search_products_and_suppliers(): void
    {
        [$actor, $company] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->product('Paracetamol 500mg', 'PRD-0002');
        $this->supplier('ABACUS PHARMA (A) LTD', ['code' => 'SUP-001']);
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        Product::withoutGlobalScopes()->create(['company_id' => $foreign->id, 'name' => 'Foreign', 'sku' => 'FRG-1', 'is_active' => true]);

        $res = ToolCatalog::execute('search_products', ['search' => 'PRD-0001'], $actor);
        $this->assertSame(['Amoxicillin 500mg'], collect($res['table']['rows'])->pluck('name')->all());

        $sku = ToolCatalog::execute('search_products', ['search' => 'paracetamol'], $actor);
        $this->assertSame(['PRD-0002'], collect($sku['table']['rows'])->pluck('sku')->all());

        $sup = ToolCatalog::execute('search_suppliers', ['search' => 'abacus'], $actor);
        $this->assertSame(['ABACUS PHARMA (A) LTD'], collect($sup['table']['rows'])->pluck('name')->all());
        $this->assertSame(['SUP-001'], collect($sup['table']['rows'])->pluck('code')->all());

        $none = ToolCatalog::execute('search_products', ['search' => 'zzz-none'], $actor);
        $this->assertStringContainsString('No product', $none['summary']);
    }

    public function test_create_purchase_order_confirm_gated_then_creates(): void
    {
        [$actor, $company] = $this->context();
        $supplier = $this->supplier('ABACUS PHARMA (A) LTD');
        $vat = TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);
        $p1 = $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 12.5]);
        $p2 = $this->product('Paracetamol 500mg', 'PRD-0002', ['cost_price' => 8]);

        $args = [
            'supplier' => 'abacus',
            'items' => [
                ['product' => 'PRD-0001', 'quantity' => 1000],
                ['product' => 'Paracetamol', 'quantity' => 1000, 'unit_cost' => 7.5, 'discount_type' => 'percentage', 'discount_value' => 10, 'tax' => 'VAT 16%'],
            ],
            'status' => 'draft',
            'order_date' => '2026-11-20',
            'shipping_charges' => 50,
        ];

        // First call: preview only — nothing written, confirm token issued.
        $preview = ToolCatalog::execute('create_purchase_order', $args, $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertStringContainsStringIgnoringCase('Preview', $preview['summary']);
        // The preview must be unmistakable — a model must never report it as a completed write.
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false);
        $this->assertStringContainsString('nothing', strtolower($preview['summary']));
        $this->assertSame(0, PurchaseOrder::count());

        // Cost defaults: line 1 uses the product cost (12.5), line 2 explicit 7.5.
        // Line totals: 1000*12.5 = 12500; 1000*7.5 = 7500 −10% = 6750 +16% = 7830.
        $this->assertEqualsWithDelta(20380.0, (float) $preview['data']['grand_total'], 0.001); // 12500 + 7830 + 50 shipping
        $this->assertEqualsWithDelta(1080.0, (float) $preview['data']['line_tax'], 0.001);
        $this->assertEqualsWithDelta(750.0, (float) $preview['data']['line_discounts'], 0.001);

        $done = ToolCatalog::execute('create_purchase_order', $args + ['confirm_token' => $preview['data']['confirm_token']], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertStringContainsString('created', $done['summary']);

        $po = PurchaseOrder::with('items')->firstOrFail();
        $this->assertSame('PENDING', $po->status);
        $this->assertSame($supplier->id, $po->supplier_id);
        $this->assertSame(2, $po->items->count());
        $this->assertEqualsWithDelta(20380.0, (float) $po->grand_total, 0.001);
        $this->assertSame(16.0, (float) $po->items->firstWhere('product_id', $p2->id)->tax_rate);
        $this->assertSame($vat->id, $po->items->firstWhere('product_id', $p2->id)->tax_rate_id);
        $this->assertDatabaseHas('audit_logs', ['module' => 'assistant', 'action' => 'create_purchase_order']);
    }

    public function test_create_purchase_order_ordered_with_invoice_discount_and_order_tax(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 100]);

        $args = [
            'supplier' => 'abacus',
            'items' => [['product' => 'PRD-0001', 'quantity' => 10]],
            'status' => 'ordered',
            'invoice_discount_type' => 'percentage',
            'invoice_discount_value' => 10,
            'order_tax' => 'VAT',
        ];

        $done = $this->confirm('create_purchase_order', $args, $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertStringContainsString('ordered', $done['summary']);

        $po = PurchaseOrder::firstOrFail();
        $this->assertSame('ORDERED', $po->status);
        // 10*100=1000 gross → 10% invoice discount = 900 → +16% order tax = 1044.
        $this->assertEqualsWithDelta(1044.0, (float) $po->grand_total, 0.001);
        $this->assertEqualsWithDelta(100.0, (float) $po->invoice_discount_amount, 0.001);
        $this->assertEqualsWithDelta(144.0, (float) $po->order_tax_amount, 0.001);
    }

    public function test_create_purchase_order_rejects_unresolved_refs(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001');

        $noSupplier = ToolCatalog::execute('create_purchase_order', [
            'supplier' => 'no-such-co', 'items' => [['product' => 'PRD-0001', 'quantity' => 5]],
        ], $actor);
        $this->assertStringContainsString('No supplier', $noSupplier['summary']);

        $badItem = ToolCatalog::execute('create_purchase_order', [
            'supplier' => 'abacus', 'items' => [['product' => 'ZZZ-UNKNOWN', 'quantity' => 5]],
        ], $actor);
        $this->assertStringContainsString('no active product', $badItem['summary']);

        $ambiguous = ToolCatalog::execute('create_purchase_order', [
            'supplier' => 'abacus',
            'items' => [['product' => 'PRD-0001', 'quantity' => 5, 'discount_type' => 'percentage', 'discount_value' => 150]],
        ], $actor);
        $this->assertStringContainsString('0–100', $ambiguous['summary']);

        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_create_purchase_order_defaults_session_branch_and_respects_refs(): void
    {
        [$actor, $company] = $this->context();
        $branch = Branch::create(['company_id' => $company->id, 'name' => 'Nakuru', 'is_active' => true]);
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        Session::put('current_branch_id', $branch->id);

        $done = $this->confirm('create_purchase_order', [
            'supplier' => 'abacus',
            'items' => [['product' => 'PRD-0001', 'quantity' => 3]],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertSame($branch->id, PurchaseOrder::firstOrFail()->branch_id);
    }

    public function test_update_purchase_order_status_flips_draft_to_ordered(): void
    {
        [$actor, $company] = $this->context();
        $supplier = $this->supplier('ABACUS PHARMA (A) LTD');
        $product = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $po = PurchaseOrder::create([
            'po_number' => 'PO-2026-0007', 'supplier_id' => $supplier->id,
            'status' => 'PENDING', 'order_date' => '2026-11-20',
            'grand_total' => 100, 'balance_due' => 100, 'created_by' => $actor->id,
        ]);
        $po->items()->create([
            'product_id' => $product->id, 'ordered_qty' => 4, 'received_qty' => 0,
            'unit_cost' => 25, 'discount_type' => 'NONE', 'discount_value' => 0,
            'discount_amount' => 0, 'tax_rate' => 0, 'tax_amount' => 0,
            'net_cost' => 100, 'line_total' => 100,
        ]);

        $res = ToolCatalog::execute('update_purchase_order_status', ['po' => 'PO-2026-0007', 'status' => 'ordered'], $actor);
        $this->assertArrayHasKey('confirm_token', $res['data'] ?? [], json_encode($res));
        $this->assertSame('PENDING', $po->fresh()->status);

        $done = ToolCatalog::execute('update_purchase_order_status', [
            'po' => 'PO-2026-0007', 'status' => 'ordered', 'confirm_token' => $res['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertSame('ORDERED', $po->fresh()->status);

        $locked = PurchaseOrder::create([
            'po_number' => 'PO-2026-0008', 'supplier_id' => $supplier->id,
            'status' => 'FULLY_RECEIVED', 'order_date' => '2026-11-20',
            'grand_total' => 50, 'balance_due' => 0, 'created_by' => $actor->id,
        ]);
        $refused = ToolCatalog::execute('update_purchase_order_status', ['po' => 'PO-2026-0008', 'status' => 'draft'], $actor);
        $this->assertStringContainsString('locked', $refused['summary']);
    }

    public function test_create_purchase_order_permission_gate(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001');

        $role = Role::create(['name' => 'Scoped', 'code' => 'scoped', 'status' => 'active', 'company_id' => $company->id]);
        $perm = Permission::firstOrCreate(['code' => 'purchases.order.view'], ['name' => 'v', 'status' => 'active']);
        $role->permissions()->attach($perm->id);
        $viewer = User::factory()->create(['role' => 'scoped', 'status' => 'active']);
        $viewer->companies()->attach($company);

        $res = ToolCatalog::execute('create_purchase_order', [
            'supplier' => 'abacus', 'items' => [['product' => 'PRD-0001', 'quantity' => 1]],
        ], $viewer);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_list_and_get_purchase_order(): void
    {
        [$actor, $company] = $this->context();
        $supplier = $this->supplier('ABACUS PHARMA (A) LTD');
        $product = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $po = PurchaseOrder::create([
            'po_number' => 'PO-2026-0009', 'supplier_id' => $supplier->id,
            'status' => 'ORDERED', 'order_date' => '2026-11-20',
            'grand_total' => 250, 'balance_due' => 250, 'created_by' => $actor->id,
        ]);
        $po->items()->create([
            'product_id' => $product->id, 'ordered_qty' => 10, 'received_qty' => 0,
            'unit_cost' => 25, 'discount_type' => 'NONE', 'discount_value' => 0,
            'discount_amount' => 0, 'tax_rate' => 0, 'tax_amount' => 0,
            'net_cost' => 250, 'line_total' => 250,
        ]);

        $list = ToolCatalog::execute('list_purchase_orders', ['status' => 'ORDERED'], $actor);
        $this->assertSame(['PO-2026-0009'], collect($list['table']['rows'])->pluck('po')->all());

        $get = ToolCatalog::execute('get_purchase_order', ['po' => '0009'], $actor);
        $this->assertSame(250.0, (float) $get['data']['grand_total']);
        $this->assertSame('ordered', $get['data']['status']);
        $this->assertSame(1, count($get['table']['rows']));
    }

    public function test_create_purchase_order_replays_instead_of_duplicating(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001');

        $args = [
            'supplier' => 'abacus',
            'items' => [['product' => 'PRD-0001', 'quantity' => 1000]],
            'status' => 'ordered',
        ];

        $first = $this->confirm('create_purchase_order', $args, $actor);
        $this->assertArrayNotHasKey('error', $first, json_encode($first));
        $this->assertSame(1, PurchaseOrder::count());

        // The same request retried (e.g. after a timeout) replays — no second PO.
        $retry = $this->confirm('create_purchase_order', $args, $actor);
        $this->assertArrayNotHasKey('error', $retry, json_encode($retry));
        $this->assertSame(1, PurchaseOrder::count());
        $this->assertStringContainsString('Already existed', $retry['summary']);
    }

    public function test_update_purchase_order_edits_fields_merges_and_preserves(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $this->product('Paracetamol 500mg', 'PRD-0002', ['cost_price' => 5]);
        $po = $this->createOrdered($actor);

        // Edit: swap quantities + notes + invoice discount — items REPLACE the set.
        $done = $this->confirm('update_purchase_order', [
            'po' => $po->po_number,
            'notes' => 'Rush order',
            'invoice_discount_type' => 'percentage', 'invoice_discount_value' => 10,
            'items' => [
                ['product' => 'PRD-0001', 'quantity' => 20],
                ['product' => 'PRD-0002', 'quantity' => 40],
            ],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));

        $po = $po->fresh(['items']);
        $this->assertSame('Rush order', $po->notes);
        $this->assertSame(2, $po->items->count());
        // 20*10 + 40*5 = 400 − 10% = 360
        $this->assertEqualsWithDelta(360.0, (float) $po->grand_total, 0.001);
        $this->assertEqualsWithDelta(40.0, (float) $po->invoice_discount_amount, 0.001);
    }

    public function test_update_purchase_order_refuses_after_receipt(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);
        $this->confirm('receive_purchase_order', ['po' => $po->po_number], $actor);

        $res = ToolCatalog::execute('update_purchase_order', ['po' => $po->po_number, 'notes' => 'x'], $actor);
        $this->assertStringContainsString('received', $res['summary']);
        $this->assertSame('FULLY_RECEIVED', $po->fresh()->status);
    }

    public function test_delete_purchase_order_recycle_bin(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);

        $preview = ToolCatalog::execute('delete_purchase_order', ['po' => $po->po_number], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertSame(1, PurchaseOrder::count());

        $done = ToolCatalog::execute('delete_purchase_order', [
            'po' => $po->po_number, 'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertSame(0, PurchaseOrder::count());                        // scoped hides trashed
        $this->assertSame(1, PurchaseOrder::withTrashed()->count());         // recycle bin keeps it
    }

    public function test_receive_purchase_order_full_and_partial(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $this->product('Paracetamol 500mg', 'PRD-0002', ['cost_price' => 5]);
        $po = $this->createOrdered($actor);

        // Partial receive: only half of line 1.
        $partial = $this->confirm('receive_purchase_order', [
            'po' => $po->po_number,
            'items' => [['product' => 'PRD-0001', 'receiving_now' => 5]],
        ], $actor);
        $this->assertArrayNotHasKey('error', $partial, json_encode($partial));
        $this->assertSame('PARTIALLY_RECEIVED', $po->fresh()->status);
        $this->assertSame(1, \App\Models\POSbot\GoodsReceivedNote::count());

        // Over-receipt is refused.
        $tooMany = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po->po_number,
            'items' => [['product' => 'PRD-0001', 'receiving_now' => 999]],
        ], $actor);
        $this->assertStringContainsString('outstanding', $tooMany['summary']);

        // Receive the rest with no items arg → completes the order.
        $rest = $this->confirm('receive_purchase_order', ['po' => $po->po_number], $actor);
        $this->assertArrayNotHasKey('error', $rest, json_encode($rest));
        $this->assertSame('FULLY_RECEIVED', $po->fresh()->status);
        $this->assertSame(2, \App\Models\POSbot\GoodsReceivedNote::count());

        // Stock landed.
        $product = Product::where('sku', 'PRD-0001')->first();
        $stock = \App\Models\POSbot\MasterProductStock::where('product_id', $product->id)->first();
        $this->assertEqualsWithDelta(10.0, (float) $stock->quantity, 0.001);
    }

    public function test_receive_confirm_with_changed_args_writes_nothing(): void
    {
        // Regression: the assistant claimed "received" after preview calls whose
        // args drifted between preview and confirm — every call re-previewed,
        // no GRN ever landed, and the PO stayed ORDERED.
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);

        // Turn 1: preview with one set of line details.
        $preview = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po->po_number,
            'items' => [['product' => 'PRD-0001', 'receiving_now' => 5, 'batch_no' => 'B001']],
        ], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false);
        $this->assertStringContainsStringIgnoringCase('nothing', $preview['summary']);
        $this->assertSame(0, \App\Models\POSbot\GoodsReceivedNote::count());

        // Turn 2: token resubmitted with DIFFERENT args → rejected, new preview, still nothing.
        $drifted = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po->po_number,
            'items' => [['product' => 'PRD-0001', 'receiving_now' => 5, 'batch_no' => 'B999']],
            'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertTrue($drifted['data']['awaiting_confirmation'] ?? false, json_encode($drifted));
        $this->assertTrue($drifted['data']['token_rejected'] ?? false);
        $this->assertSame(0, \App\Models\POSbot\GoodsReceivedNote::count());
        $this->assertSame('ORDERED', $po->fresh()->status);

        // Turn 3: resubmit the drifted args with the NEW token → actually executes.
        $done = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po->po_number,
            'items' => [['product' => 'PRD-0001', 'receiving_now' => 5, 'batch_no' => 'B999']],
            'confirm_token' => $drifted['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertNotEmpty($done['data']['grn_number'] ?? null, json_encode($done));
        $this->assertSame(1, \App\Models\POSbot\GoodsReceivedNote::count());
        $this->assertSame('PARTIALLY_RECEIVED', $po->fresh()->status);
    }

    public function test_receive_auto_generates_batch_and_expiry(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', [
            'cost_price' => 10, 'expiry_tracking' => true, 'lot_batch_tracking' => true,
        ]);
        $po = $this->createOrdered($actor);

        // Preview: missing batch/expiry get auto-generated and are flagged.
        $preview = ToolCatalog::execute('receive_purchase_order', ['po' => $po->po_number], $actor);
        $this->assertArrayHasKey('confirm_token', $preview['data'] ?? [], json_encode($preview));
        $this->assertTrue($preview['data']['auto_generated_batch_data'] ?? false);
        $this->assertStringContainsString('(auto)', json_encode($preview['table'] ?? []));

        // Same args + token → deterministic values let the scope validate.
        $done = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po->po_number, 'confirm_token' => $preview['data']['confirm_token'],
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertNotEmpty($done['data']['grn_number'] ?? null);
        $this->assertSame('FULLY_RECEIVED', $po->fresh()->status);

        $batch = \App\Models\POSbot\ProductBatch::firstOrFail();
        $this->assertStringStartsWith('B', $batch->batch_number);
        $this->assertNotNull($batch->mfg_date);
        $this->assertNotNull($batch->expiry_date);
        $this->assertTrue($batch->mfg_date->lt($batch->expiry_date));
        $this->assertTrue($batch->expiry_date->gt(now()));

        // auto_fill_batches=false restores strict mode.
        $po2 = $this->createOrdered($actor);
        $strict = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po2->po_number, 'auto_fill_batches' => false,
        ], $actor);
        $this->assertStringContainsString('expiry_date is required', $strict['summary']);
        $this->assertSame(1, \App\Models\POSbot\GoodsReceivedNote::count());
    }

    public function test_delete_grn_reverses_stock_and_status(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);
        $this->confirm('receive_purchase_order', ['po' => $po->po_number], $actor);
        $grn = \App\Models\POSbot\GoodsReceivedNote::firstOrFail();
        $product = Product::where('sku', 'PRD-0001')->first();

        $done = $this->confirm('delete_grn', ['grn' => $grn->grn_number], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $this->assertSame('ORDERED', $po->fresh()->status);
        $stock = \App\Models\POSbot\MasterProductStock::where('product_id', $product->id)->first();
        $this->assertEqualsWithDelta(0.0, (float) $stock->quantity, 0.001);
    }

    public function test_purchase_payment_record_update_delete(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);
        $this->confirm('receive_purchase_order', ['po' => $po->po_number], $actor);

        // Admin holds purchases.manage → SoD bypass allowed.
        $done = $this->confirm('record_purchase_payment', [
            'po' => $po->po_number, 'amount' => 40, 'payment_method' => 'bank transfer',
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));
        $po = $po->fresh();
        $this->assertSame('PARTIALLY_PAID', $po->payment_status);
        $this->assertEqualsWithDelta(60.0, (float) $po->balance_due, 0.001);

        // Overpay is refused.
        $over = ToolCatalog::execute('record_purchase_payment', [
            'po' => $po->po_number, 'amount' => 999, 'payment_method' => 'bank transfer',
        ], $actor);
        $this->assertStringContainsString('exceeds', $over['summary']);

        $payment = \App\Models\POSbot\PurchasePayment::firstOrFail();
        $edited = $this->confirm('update_purchase_payment', [
            'po' => $po->po_number, 'payment' => $payment->payment_no, 'amount' => 30,
        ], $actor);
        $this->assertArrayNotHasKey('error', $edited, json_encode($edited));
        $this->assertEqualsWithDelta(70.0, (float) $po->fresh()->balance_due, 0.001);

        $list = ToolCatalog::execute('list_purchase_payments', ['po' => $po->po_number], $actor);
        $this->assertSame(1, count($list['table']['rows']));

        $deleted = $this->confirm('delete_purchase_payment', [
            'po' => $po->po_number, 'payment' => $payment->payment_no,
        ], $actor);
        $this->assertArrayNotHasKey('error', $deleted, json_encode($deleted));
        $this->assertEqualsWithDelta(100.0, (float) $po->fresh()->balance_due, 0.001);
        $this->assertSame('UNPAID', $po->fresh()->payment_status);
    }

    public function test_receive_purchase_order_with_immediate_payment(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);

        // Full receive + pay for it in the same confirmed call.
        $done = $this->confirm('receive_purchase_order', [
            'po' => $po->po_number,
            'payment_amount' => 100,
            'payment_method' => 'bank transfer',
            'supplier_invoice_no' => 'SUP-INV-88',
        ], $actor);
        $this->assertArrayNotHasKey('error', $done, json_encode($done));

        $po = $po->fresh();
        $this->assertSame('FULLY_RECEIVED', $po->status);
        $this->assertSame('PAID', $po->payment_status);
        $this->assertEqualsWithDelta(0.0, (float) $po->balance_due, 0.001);
        $payment = \App\Models\POSbot\PurchasePayment::firstOrFail();
        $this->assertSame(\App\Models\POSbot\GoodsReceivedNote::firstOrFail()->id, $payment->goods_received_note_id);
        $this->assertSame('BANK_TRANSFER', $payment->payment_method);

        // Payment method required when an amount is set.
        $missing = ToolCatalog::execute('receive_purchase_order', [
            'po' => $po->po_number, 'payment_amount' => 10,
        ], $actor);
        $this->assertStringContainsString('nothing left to receive', $missing['summary']);
    }

    public function test_supplier_price_history_and_grn_reads(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001', ['cost_price' => 10]);
        $po = $this->createOrdered($actor);
        $this->confirm('receive_purchase_order', [
            'po' => $po->po_number,
            'items' => [['product' => 'PRD-0001', 'receiving_now' => 10, 'gross_unit_cost' => 9.5]],
        ], $actor);
        $grn = \App\Models\POSbot\GoodsReceivedNote::firstOrFail();

        $prices = ToolCatalog::execute('supplier_price_history', [
            'supplier' => 'abacus', 'products' => ['PRD-0001'],
        ], $actor);
        $this->assertEqualsWithDelta(9.5, (float) $prices['table']['rows'][0]['cost'], 0.001);
        $this->assertStringContainsString($grn->grn_number, $prices['table']['rows'][0]['source']);

        $list = ToolCatalog::execute('list_grns', ['po' => $po->po_number], $actor);
        $this->assertSame([$grn->grn_number], collect($list['table']['rows'])->pluck('grn')->all());

        $get = ToolCatalog::execute('get_grn', ['grn' => $grn->grn_number], $actor);
        $this->assertSame($po->po_number, $get['data']['po']);
        $this->assertSame(1, count($get['table']['rows']));
    }

    public function test_pending_purchase_confirmation_surfaces(): void
    {
        [$actor, $company] = $this->context();
        $this->supplier('ABACUS PHARMA (A) LTD');
        $this->product('Amoxicillin 500mg', 'PRD-0001');

        $preview = ToolCatalog::execute('create_purchase_order', [
            'supplier' => 'abacus', 'items' => [['product' => 'PRD-0001', 'quantity' => 2]],
        ], $actor);
        $pending = ToolCatalog::pendingPurchaseOrderConfirmation($actor);
        $this->assertSame('create_purchase_order', $pending['tool']);
        $this->assertSame($preview['data']['confirm_token'], $pending['confirm_token']);
    }
}
