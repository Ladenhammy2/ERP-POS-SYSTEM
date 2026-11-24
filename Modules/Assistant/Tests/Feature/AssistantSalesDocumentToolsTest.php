<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\MasterProductStock;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\Proforma;
use App\Models\POSbot\Quotation;
use App\Models\POSbot\Sale;
use App\Models\POSbot\TaxRate;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Database\Seeders\AssistantSeeder;
use Modules\Assistant\Support\ToolCatalog;
use Tests\TestCase;

class AssistantSalesDocumentToolsTest extends TestCase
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

    private function customer(string $name, array $extra = []): Customer
    {
        return Customer::create(array_merge(['name' => $name, 'is_active' => true], $extra));
    }

    private function product(string $name, string $sku, array $extra = []): Product
    {
        return Product::create(array_merge([
            'name' => $name, 'sku' => $sku, 'type' => 'physical',
            'cost_price' => 10, 'selling_price' => 15, 'is_active' => true,
            'track_stock' => true,
        ], $extra));
    }

    /** Seed FEFO-coverable stock: one batch + the master-stock row the availability check reads. */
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

    private function createQuotation(User $actor, array $extra = []): Quotation
    {
        $res = $this->confirm('create_quotation', array_merge([
            'items' => [['product' => 'PRD-0001', 'quantity' => 4]],
        ], $extra), $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        return Quotation::latest('id')->firstOrFail();
    }

    private function createProforma(User $actor, array $extra = []): Proforma
    {
        $res = $this->confirm('create_proforma', array_merge([
            'items' => [['product' => 'PRD-0001', 'quantity' => 4]],
        ], $extra), $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        return Proforma::latest('id')->firstOrFail();
    }

    /** The credit gate requires a customer on any sale that completes unpaid. */
    private function tillCustomer(): Customer
    {
        return Customer::firstOrCreate(['code' => 'TILL-1'], ['name' => 'Till Customer', 'is_active' => true]);
    }

    private function createDraftSale(User $actor): Sale
    {
        $this->tillCustomer();
        $res = ToolCatalog::execute('create_sale_draft', [
            'items' => [['product' => 'PRD-0001', 'quantity' => 4]],
            'customer_name' => 'Till',
        ], $actor);
        $this->assertArrayNotHasKey('error', $res, json_encode($res));
        return Sale::where('status', 'DRAFT')->latest('id')->firstOrFail();
    }

    private function completeSale(User $actor, Sale $draft): Sale
    {
        $res = $this->confirm('complete_sale', ['sale' => $draft->invoice_no], $actor);
        $this->assertSame('completed', $res['data']['status'] ?? null, json_encode($res));
        return $draft->fresh();
    }

    public function test_create_quotation_confirm_gated_then_creates(): void
    {
        [$actor] = $this->context();
        $this->customer('St Mary Pharmacy', ['code' => 'CUS-01']);
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        TaxRate::create(['name' => 'VAT 16%', 'rate' => 16, 'is_active' => true]);

        $args = [
            'customer' => 'st mary',
            'items' => [
                ['product' => 'PRD-0001', 'quantity' => 10, 'unit_price' => 20, 'discount_type' => 'percentage', 'discount_value' => 5, 'tax' => 'VAT 16%'],
            ],
            'status' => 'sent',
            'invoice_discount_type' => 'fixed',
            'invoice_discount_value' => 10,
            'order_tax_rate' => 5,
            'notes' => 'quoted for tender',
        ];
        $preview = ToolCatalog::execute('create_quotation', $args, $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertSame(0, Quotation::count());

        $res = $this->confirm('create_quotation', $args, $actor);
        $q = Quotation::firstOrFail();
        $this->assertSame('SENT', $q->status);
        $this->assertSame('St Mary Pharmacy', $q->customer->name);
        $this->assertSame(1, $q->items()->count());
        $this->assertSame('quoted for tender', $q->notes);
        $this->assertSame($q->quote_number, $res['data']['quote_number'] ?? null);
        // 10 × 20 = 200 − 5% line (10) = 190 + 16% tax (30.4) = 220.4 line total
        // − 10 invoice discount = 210.4 → +5% order tax (10.52) = 220.92
        $this->assertEqualsWithDelta(220.92, (float) $q->grand_total, 0.02);
    }

    public function test_create_quotation_unresolved_and_ambiguous_refs(): void
    {
        [$actor] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->product('Amoxicillin 250mg', 'PRD-0002');

        $miss = ToolCatalog::execute('create_quotation', [
            'items' => [['product' => 'ZZZ-NOTHING', 'quantity' => 1]],
        ], $actor);
        $this->assertStringContainsString('Could not resolve', $miss['summary']);
        $this->assertSame(0, Quotation::count());

        $amb = ToolCatalog::execute('create_quotation', [
            'items' => [['product' => 'Amoxicillin', 'quantity' => 1]],
        ], $actor);
        $this->assertStringContainsString('ambiguous', $amb['summary']);
        $this->assertSame(0, Quotation::count());
    }

    public function test_update_quotation_and_send(): void
    {
        [$actor] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->product('Paracetamol 500mg', 'PRD-0002');
        $q = $this->createQuotation($actor);

        $res = $this->confirm('update_quotation', [
            'quote' => $q->quote_number,
            'items' => [['product' => 'PRD-0002', 'quantity' => 7]],
            'notes' => 'revised',
        ], $actor);
        $q = $q->fresh();
        $this->assertSame('revised', $q->notes);
        $this->assertSame('PRD-0002', $q->items()->first()->product->sku);
        $this->assertSame(7.0, (float) $q->items()->first()->quantity);

        $res = $this->confirm('send_quotation', ['quote' => $q->quote_number], $actor);
        $this->assertSame('sent', $res['data']['status'] ?? null, json_encode($res));
        $this->assertSame('SENT', $q->fresh()->status);
    }

    public function test_convert_quotation_to_sale(): void
    {
        [$actor] = $this->context();
        $this->tillCustomer();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $q = $this->createQuotation($actor, ['status' => 'sent', 'customer' => 'till']);

        $preview = ToolCatalog::execute('convert_quotation_to_sale', ['quote' => $q->quote_number], $actor);
        $this->assertTrue($preview['data']['awaiting_confirmation'] ?? false, json_encode($preview));
        $this->assertSame(0, Sale::count());

        $res = $this->confirm('convert_quotation_to_sale', ['quote' => $q->quote_number], $actor);
        $invoice = $res['data']['invoice_no'] ?? null;
        $this->assertNotNull($invoice, json_encode($res));

        $sale = Sale::firstOrFail();
        $this->assertSame('COMPLETED', $sale->status);
        $this->assertSame($invoice, $sale->invoice_no);
        $this->assertSame('CONVERTED', $q->fresh()->status);
        // Stock actually moved — 50 − 4 = 46 available.
        $this->assertEqualsWithDelta(46.0, (float) MasterProductStock::getOrCreateForProduct($p->id)->available_quantity, 0.001);

        // A second conversion is refused — the quote is already CONVERTED.
        $again = ToolCatalog::execute('convert_quotation_to_sale', ['quote' => $q->quote_number], $actor);
        $this->assertStringContainsString('converted', $again['summary']);
    }

    public function test_proforma_status_flow_then_convert(): void
    {
        [$actor] = $this->context();
        $this->tillCustomer();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $pro = $this->createProforma($actor, ['payment_terms' => 'Net 14', 'customer' => 'till']);

        // DRAFT cannot convert yet.
        $blocked = ToolCatalog::execute('convert_proforma_to_sale', ['proforma' => $pro->proforma_number], $actor);
        $this->assertStringContainsString('sent or accepted', $blocked['summary']);
        $this->assertSame(0, Sale::count());

        // DRAFT → SENT → ACCEPTED, then convert.
        $this->confirm('proforma_status', ['proforma' => $pro->proforma_number, 'status' => 'sent'], $actor);
        $this->assertSame('SENT', $pro->fresh()->status);
        $this->confirm('proforma_status', ['proforma' => $pro->proforma_number, 'status' => 'accepted'], $actor);
        $this->assertSame('ACCEPTED', $pro->fresh()->status);

        $res = $this->confirm('convert_proforma_to_sale', ['proforma' => $pro->proforma_number], $actor);
        $this->assertNotNull($res['data']['invoice_no'] ?? null, json_encode($res));
        $this->assertSame('COMPLETED', Sale::firstOrFail()->status);
        $this->assertSame('CONVERTED', $pro->fresh()->status);
    }

    public function test_proforma_reject_blocks_conversion(): void
    {
        [$actor] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $pro = $this->createProforma($actor);

        $res = $this->confirm('proforma_status', ['proforma' => $pro->proforma_number, 'status' => 'rejected'], $actor);
        $this->assertSame('REJECTED', $pro->fresh()->status);

        $blocked = ToolCatalog::execute('convert_proforma_to_sale', ['proforma' => $pro->proforma_number], $actor);
        $this->assertStringContainsString('rejected', $blocked['summary']);
        $this->assertSame(0, Sale::count());
    }

    public function test_delete_quotation_recycle_bin_and_converted_lock(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $q = $this->createQuotation($actor);

        $res = $this->confirm('delete_quotation', ['quote' => $q->quote_number], $actor);
        $this->assertTrue($res['data']['deleted'] ?? false, json_encode($res));
        $this->assertNotNull($q->fresh()->deleted_at);

        // A converted quote cannot be deleted — the audit trail needs it.
        $this->tillCustomer();
        $q2 = $this->createQuotation($actor, ['customer' => 'till']);
        $this->confirm('convert_quotation_to_sale', ['quote' => $q2->quote_number], $actor);
        $refused = ToolCatalog::execute('delete_quotation', ['quote' => $q2->quote_number], $actor);
        $this->assertStringContainsString('Cannot delete', $refused['summary']);
        $this->assertNull($q2->fresh()->deleted_at);
    }

    public function test_update_locked_once_converted(): void
    {
        [$actor] = $this->context();
        $this->tillCustomer();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $q = $this->createQuotation($actor, ['customer' => 'till']);
        $this->confirm('convert_quotation_to_sale', ['quote' => $q->quote_number], $actor);

        $res = ToolCatalog::execute('update_quotation', [
            'quote' => $q->quote_number, 'notes' => 'too late',
        ], $actor);
        $this->assertStringContainsString('Cannot edit', $res['summary']);
        $this->assertNotSame('too late', $q->fresh()->notes);
    }

    public function test_complete_draft_sale_deducts_stock(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $draft = $this->createDraftSale($actor);
        $draftNo = $draft->invoice_no;

        $sale = $this->completeSale($actor, $draft);
        $this->assertSame('COMPLETED', $sale->status);
        $this->assertNotSame($draftNo, $sale->invoice_no);
        $this->assertStringStartsWith('INV-', $sale->invoice_no);
        $this->assertEqualsWithDelta(46.0, (float) MasterProductStock::getOrCreateForProduct($p->id)->available_quantity, 0.001);
    }

    public function test_complete_sale_refuses_short_stock_before_preview(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 2);
        $draft = $this->createDraftSale($actor); // qty 4 > 2 available

        $res = ToolCatalog::execute('complete_sale', ['sale' => $draft->invoice_no], $actor);
        $this->assertStringContainsString('insufficient stock', $res['summary']);
        $this->assertArrayNotHasKey('confirm_token', $res['data'] ?? []);
        $this->assertSame('DRAFT', $draft->fresh()->status);
    }

    public function test_update_sale_draft(): void
    {
        [$actor] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->product('Paracetamol 500mg', 'PRD-0002');
        $draft = $this->createDraftSale($actor);

        $res = $this->confirm('update_sale', [
            'sale' => $draft->invoice_no,
            'items' => [['product' => 'PRD-0002', 'quantity' => 9]],
            'notes' => 'revised draft',
        ], $actor);
        $draft = $draft->fresh();
        $this->assertSame('DRAFT', $draft->status);
        $this->assertSame('revised draft', $draft->notes);
        $this->assertSame('PRD-0002', $draft->items()->first()->product->sku);
        $this->assertSame(9.0, (float) $draft->items()->first()->quantity);
    }

    public function test_sale_to_draft_restores_stock_and_renumbers(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $sale = $this->completeSale($actor, $this->createDraftSale($actor));
        $invNo = $sale->invoice_no;
        $this->assertEqualsWithDelta(46.0, (float) MasterProductStock::getOrCreateForProduct($p->id)->available_quantity, 0.001);

        $res = $this->confirm('sale_to_draft', ['sale' => $invNo], $actor);
        $this->assertSame('draft', $res['data']['status'] ?? null, json_encode($res));

        $sale = $sale->fresh();
        $this->assertSame('DRAFT', $sale->status);
        $this->assertNotSame($invNo, $sale->invoice_no);
        // Stock restored — back to 50 available.
        $this->assertEqualsWithDelta(50.0, (float) MasterProductStock::getOrCreateForProduct($p->id)->available_quantity, 0.001);
    }

    public function test_sale_to_proforma_creates_draft_proforma(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $sale = $this->completeSale($actor, $this->createDraftSale($actor));
        $invNo = $sale->invoice_no;

        $res = $this->confirm('sale_to_proforma', ['sale' => $invNo], $actor);
        $proNo = $res['data']['proforma_number'] ?? null;
        $this->assertNotNull($proNo, json_encode($res));

        $pro = Proforma::firstOrFail();
        $this->assertSame('DRAFT', $pro->status);
        $this->assertSame($proNo, $pro->proforma_number);
        $this->assertSame('CONVERTED', $sale->fresh()->status);
        // Lines carried over verbatim.
        $this->assertSame(4.0, (float) $pro->items()->first()->quantity);
        $this->assertEqualsWithDelta(50.0, (float) MasterProductStock::getOrCreateForProduct($p->id)->available_quantity, 0.001);
    }

    public function test_sale_to_quotation_creates_draft_quotation(): void
    {
        [$actor] = $this->context();
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $sale = $this->completeSale($actor, $this->createDraftSale($actor));

        $res = $this->confirm('sale_to_quotation', ['sale' => $sale->invoice_no], $actor);
        $qNo = $res['data']['quote_number'] ?? null;
        $this->assertNotNull($qNo, json_encode($res));

        $q = Quotation::firstOrFail();
        $this->assertSame('DRAFT', $q->status);
        $this->assertSame('CONVERTED', $sale->fresh()->status);
    }

    public function test_list_and_get_documents(): void
    {
        [$actor, $company] = $this->context();
        $this->customer('St Mary Pharmacy');
        $this->product('Amoxicillin 500mg', 'PRD-0001');
        $q = $this->createQuotation($actor, ['customer' => 'st mary']);
        $pro = $this->createProforma($actor);

        // Tenant isolation — a foreign quotation never surfaces.
        $foreign = Company::create(['name' => 'Foreign Co', 'is_active' => true]);
        \Illuminate\Support\Facades\DB::table('quotations')->insert([
            'company_id' => $foreign->id, 'quote_number' => 'QUO-FRGN-1',
            'quote_date' => '2026-01-01', 'valid_until' => '2026-02-01',
            'status' => 'DRAFT', 'grand_total' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $list = ToolCatalog::execute('list_quotations', [], $actor);
        $rows = collect($list['table']['rows']);
        $this->assertTrue($rows->contains('quote', $q->quote_number));
        $this->assertFalse($rows->contains('quote', 'QUO-FRGN-1'));

        $get = ToolCatalog::execute('get_quotation', ['quote' => $q->quote_number], $actor);
        $this->assertStringContainsString($q->quote_number, $get['summary']);
        $this->assertCount(1, $get['table']['rows'] ?? []);

        $plist = ToolCatalog::execute('list_proformas', [], $actor);
        $this->assertTrue(collect($plist['table']['rows'])->contains('proforma', $pro->proforma_number));

        $pget = ToolCatalog::execute('get_proforma', ['proforma' => $pro->proforma_number], $actor);
        $this->assertStringContainsString($pro->proforma_number, $pget['summary']);

        // Sales list + get.
        $draft = $this->createDraftSale($actor);
        $slist = ToolCatalog::execute('list_sales', ['status' => 'DRAFT'], $actor);
        $this->assertTrue(collect($slist['table']['rows'])->contains('invoice', $draft->invoice_no));
        $sget = ToolCatalog::execute('get_sale', ['sale' => $draft->invoice_no], $actor);
        $this->assertStringContainsString($draft->invoice_no, $sget['summary']);
    }

    public function test_permission_gate_denies_writes(): void
    {
        [$actor, $company] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');

        $role = Role::create(['name' => 'Scoped', 'code' => 'scoped', 'status' => 'active', 'company_id' => $company->id]);
        $perm = Permission::firstOrCreate(['code' => 'quotations.view'], ['name' => 'v', 'status' => 'active']);
        $role->permissions()->attach($perm->id);
        $viewer = User::factory()->create(['role' => 'scoped', 'status' => 'active']);
        $viewer->companies()->attach($company);

        $res = ToolCatalog::execute('create_quotation', [
            'items' => [['product' => 'PRD-0001', 'quantity' => 1]],
        ], $viewer);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame(0, Quotation::count());
    }

    public function test_pending_sales_document_confirmation_surfaces(): void
    {
        [$actor] = $this->context();
        $this->product('Amoxicillin 500mg', 'PRD-0001');

        ToolCatalog::execute('create_quotation', [
            'items' => [['product' => 'PRD-0001', 'quantity' => 1]],
        ], $actor);

        $pending = ToolCatalog::pendingSalesDocumentConfirmation($actor);
        $this->assertSame('create_quotation', $pending['tool'] ?? null);
        $this->assertNotEmpty($pending['confirm_token'] ?? null);
        // The model gets a verbatim resubmit payload — already carrying the
        // token — so it can never drop confirm_token on the "yes" turn.
        $this->assertSame($pending['confirm_token'], $pending['arguments']['confirm_token'] ?? null);
        $this->assertSame('PRD-0001', $pending['arguments']['items'][0]['product'] ?? null);
    }

    // ------------------------------------------------------------------
    // Payments
    // ------------------------------------------------------------------

    private function unpaidSale(User $actor): Sale
    {
        $p = $this->product('Amoxicillin 500mg', 'PRD-0001');
        $this->stockUp($p, 50);
        $sale = $this->completeSale($actor, $this->createDraftSale($actor));
        $this->assertSame('UNPAID', $sale->payment_status);
        $this->assertGreaterThan(0, (float) $sale->balance_due);
        return $sale;
    }

    public function test_record_sale_payment_confirm_clears_balance(): void
    {
        [$actor] = $this->context();
        $sale = $this->unpaidSale($actor);
        $total = (float) $sale->balance_due;

        $res = $this->confirm('record_sale_payment', [
            'sale' => $sale->invoice_no,
            'amount' => $total,
            'payment_method' => 'cash',
        ], $actor);

        $this->assertSame('paid', $res['data']['payment_status'] ?? null, json_encode($res));
        $this->assertNotEmpty($res['data']['payment_no'] ?? null, 'must return the real payment number');
        $payment = \App\Models\POSbot\SalePayment::firstOrFail();
        $this->assertSame('CASH', $payment->payment_method);
        $this->assertEqualsWithDelta($total, (float) $payment->amount, 0.02);
        $sale = $sale->fresh();
        $this->assertSame('PAID', $sale->payment_status);
        $this->assertEqualsWithDelta(0, (float) $sale->balance_due, 0.01);
    }

    public function test_record_partial_payment_then_list_shows_row(): void
    {
        [$actor] = $this->context();
        $sale = $this->unpaidSale($actor);
        $total = (float) $sale->balance_due;
        $part = round($total / 3, 2);

        $res = $this->confirm('record_sale_payment', [
            'sale' => $sale->invoice_no,
            'amount' => $part,
            'payment_method' => 'bank transfer',
            'reference_no' => 'TRX-77',
        ], $actor);
        $this->assertSame('partially paid', $res['data']['payment_status'] ?? null, json_encode($res));

        $list = ToolCatalog::execute('list_sale_payments', ['sale' => $sale->invoice_no], $actor);
        $this->assertCount(1, $list['data']['payments'] ?? [], json_encode($list));
        $row = $list['data']['payments'][0];
        $this->assertSame('bank transfer', $row['payment_method']);
        $this->assertSame('TRX-77', $row['reference_no']);
        $this->assertEqualsWithDelta($total - $part, (float) ($list['data']['summary']['balance_due'] ?? 0), 0.02);
    }

    public function test_record_payment_noncash_overpay_refused_and_changed_args_token_rejected(): void
    {
        [$actor] = $this->context();
        $sale = $this->unpaidSale($actor);
        $total = (float) $sale->balance_due;

        // Non-cash may not exceed the balance — refused before any preview.
        $over = ToolCatalog::execute('record_sale_payment', [
            'sale' => $sale->invoice_no,
            'amount' => $total + 100,
            'payment_method' => 'bank_transfer',
        ], $actor);
        $this->assertArrayNotHasKey('confirm_token', $over['data'] ?? []);
        $this->assertStringContainsString('exceeds', $over['summary']);

        // Preview at 10, then resubmit with a CHANGED amount — the token is
        // payload-bound, so this is rejected as a new preview, never written.
        $preview = ToolCatalog::execute('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 10, 'payment_method' => 'cheque',
        ], $actor);
        $token = $preview['data']['confirm_token'] ?? null;
        $this->assertNotEmpty($token);
        $rejected = ToolCatalog::execute('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 25, 'payment_method' => 'cheque', 'confirm_token' => $token,
        ], $actor);
        $this->assertTrue($rejected['data']['token_rejected'] ?? false, json_encode($rejected));
        $this->assertSame(0, \App\Models\POSbot\SalePayment::count());

        // The rejected response carries a fresh token bound to the NEW args.
        $ok = ToolCatalog::execute('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 25, 'payment_method' => 'cheque',
            'confirm_token' => $rejected['data']['confirm_token'],
        ], $actor);
        $this->assertNotEmpty($ok['data']['payment_no'] ?? null, json_encode($ok));
        $this->assertSame(1, \App\Models\POSbot\SalePayment::count());
        $this->assertEqualsWithDelta(25, (float) \App\Models\POSbot\SalePayment::firstOrFail()->amount, 0.01);
    }

    public function test_update_sale_payment_recalculates_balance(): void
    {
        [$actor] = $this->context();
        $sale = $this->unpaidSale($actor);
        $total = (float) $sale->balance_due;

        $paid = $this->confirm('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 10, 'payment_method' => 'cash',
        ], $actor);
        $paymentNo = $paid['data']['payment_no'];

        $res = $this->confirm('update_sale_payment', [
            'sale' => $sale->invoice_no, 'payment' => $paymentNo,
            'amount' => $total - 5, 'payment_method' => 'mobile money',
        ], $actor);
        $this->assertNotEmpty($res['data']['payment_no'] ?? null, json_encode($res));

        $payment = \App\Models\POSbot\SalePayment::firstOrFail();
        $this->assertSame('MOBILE_MONEY', $payment->payment_method);
        $this->assertEqualsWithDelta($total - 5, (float) $payment->amount, 0.02);
        $sale = $sale->fresh();
        $this->assertEqualsWithDelta(5, (float) $sale->balance_due, 0.02);
        $this->assertSame('PARTIALLY_PAID', $sale->payment_status);
    }

    public function test_delete_sale_payment_reopens_balance(): void
    {
        [$actor] = $this->context();
        $sale = $this->unpaidSale($actor);
        $total = (float) $sale->balance_due;

        $paid = $this->confirm('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => $total, 'payment_method' => 'cash',
        ], $actor);
        $paymentNo = $paid['data']['payment_no'];
        $this->assertSame('PAID', $sale->fresh()->payment_status);

        $res = $this->confirm('delete_sale_payment', [
            'sale' => $sale->invoice_no, 'payment' => $paymentNo,
        ], $actor);
        $this->assertTrue($res['data']['deleted'] ?? false, json_encode($res));
        $this->assertSame(0, \App\Models\POSbot\SalePayment::count());
        $sale = $sale->fresh();
        $this->assertSame('UNPAID', $sale->payment_status);
        $this->assertEqualsWithDelta($total, (float) $sale->balance_due, 0.02);

        // Re-deleting resolves nothing — naturally idempotent, no double-void.
        $again = ToolCatalog::execute('delete_sale_payment', [
            'sale' => $sale->invoice_no, 'payment' => $paymentNo,
        ], $actor);
        $this->assertStringContainsString('No payment', $again['summary']);
    }

    public function test_sale_payments_report_details_and_customer(): void
    {
        [$actor] = $this->context();
        $sale = $this->unpaidSale($actor);
        $this->confirm('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 12, 'payment_method' => 'cheque',
        ], $actor);

        $byCustomer = ToolCatalog::execute('sale_payments_breakdown', ['dimension' => 'customer'], $actor);
        $this->assertNotEmpty($byCustomer['data'] ?? [], json_encode($byCustomer));
        $this->assertSame('Till Customer', $byCustomer['data'][0]['customer_name'] ?? null);
        $this->assertEqualsWithDelta(12, (float) ($byCustomer['data'][0]['total_paid'] ?? 0), 0.01);

        $details = ToolCatalog::execute('sale_payments_details', [
            'customer' => 'Till Customer',
        ], $actor);
        $this->assertCount(1, $details['table']['rows'] ?? [], json_encode($details));
        $this->assertSame('cheque', $details['table']['rows'][0]['method'] ?? null);
        $this->assertSame($sale->invoice_no, $details['table']['rows'][0]['invoice'] ?? null);

        $outstanding = ToolCatalog::execute('sale_payments_outstanding', [], $actor);
        $this->assertSame($sale->invoice_no, $outstanding['data'][0]['invoice_no'] ?? null, json_encode($outstanding));

        $summary = ToolCatalog::execute('sale_payments_report', [], $actor);
        $this->assertSame(1, $summary['data']['total_payments'] ?? null);
    }

    public function test_record_sale_payment_permission_gate(): void
    {
        [$actor, $company] = $this->context();
        $sale = $this->unpaidSale($actor);

        $role = Role::create(['name' => 'Scoped', 'code' => 'scoped', 'status' => 'active', 'company_id' => $company->id]);
        $perm = Permission::firstOrCreate(['code' => 'sales.view'], ['name' => 'v', 'status' => 'active']);
        $role->permissions()->attach($perm->id);
        $viewer = User::factory()->create(['role' => 'scoped', 'status' => 'active']);
        $viewer->companies()->attach($company);

        $res = ToolCatalog::execute('record_sale_payment', [
            'sale' => $sale->invoice_no, 'amount' => 5,
        ], $viewer);
        $this->assertArrayHasKey('error', $res);
        $this->assertSame(0, \App\Models\POSbot\SalePayment::count());

        $report = ToolCatalog::execute('sale_payments_report', [], $viewer);
        $this->assertArrayHasKey('error', $report);
    }
}
